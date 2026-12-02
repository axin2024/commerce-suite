"""Exercise review and merchant correction through the regular HTTP forms."""

import re
import sys
from uuid import uuid4

from web_support import BASE, Session, extract, forms


PLATFORM = "/?page=platform"
MERCHANT = "/?page=merchant"
STOREFRONT = "/?page=storefront_manage"


def review_form(markup, marker, action):
    return forms(markup[markup.index(marker):], action)[0]


def note_items(markup):
    notes = markup.split('class="catalog-review-notes">', 1)[1].split("</div>", 1)[0]
    return re.findall(r"<li><strong>(.*?)</strong> · (.*?)</li>", notes)


def check_http():
    token = uuid4().hex[:8]
    category_name = f"审核面料-{token}"
    sku = f"REVIEW-{token}"
    admin, merchant, guest = (Session() for _ in range(3))
    admin.login("admin")
    merchant.login("pond")
    platform = admin.submit(PLATFORM, "catalog_category", name=category_name)
    category = re.search(rf'<option value="(\d+)"[^>]*>{category_name}</option>', platform)[1]
    screen = PLATFORM + "&template_category=" + category
    preview = admin.submit(
        screen, "catalog_template_preview", category=category, base="0",
        **{
            "fields[0][key]": "composition", "fields[0][label]": "成分比例",
            "fields[0][type]": "composition", "fields[0][required]": "1",
            "fields[1][key]": "care", "fields[1][label]": "洗护说明",
            "fields[1][type]": "text", "fields[1][required]": "1",
        },
    )
    template = extract(forms(preview, "catalog_template_publish")[0], "draft")
    assert "类目模板 v1 已发布" in admin.submit(screen, "catalog_template_publish", category=category, draft=template)
    prefix = f"attributes[{category}]"
    fields = {
        "sku": sku, "price": "120.00", "stock": "4", "category": category, "size": "中号",
        "name": f"版本审核盖毯 {token}", "family": f"版本审核系列 {token}", "delivery": "1",
        f"{prefix}[template]": template, f"{prefix}[defaults][composition]": "棉:80, 麻:20",
        f"{prefix}[defaults][care]": "低温轻柔洗涤",
    }
    markup = merchant.submit(MERCHANT, "sku_submit", product="0", revision="0", **fields)
    form = next(form for form in forms(markup, "sku_submit") if f'value="{sku}"' in form)
    product, first = (extract(form, name) for name in ("product", "revision"))
    queue = review_form(admin.load(PLATFORM), f" · {sku} · ", "sku_review")
    assert 'name="review_fields[attr.composition]"' in queue and "各成分比例合计 100%" in queue
    assert "无权" in merchant.submit(MERCHANT, "sku_review", decision="approve", release=first)
    assert "操作已保存" in admin.submit(
        PLATFORM, "sku_review", release=first, decision="reject",
        **{"review_fields[attr.composition]": "请按供应商标签修正成分比例"},
    )
    markup = merchant.load(MERCHANT)
    assert note_items(markup) == [("成分比例", "请按供应商标签修正成分比例")]
    edited = {key: value for key, value in fields.items() if key != f"{prefix}[defaults][care]"}
    edited[f"{prefix}[defaults][composition]"] = "棉:60, 麻:40"
    markup = merchant.submit(MERCHANT, "sku_submit", product=product, revision=first, stage="draft", **edited)
    frozen = forms(markup, "sku_submit_draft")[0]
    later = extract(frozen, "release")
    assert "草稿与当前商品对照" in markup and "低温轻柔洗涤" in markup
    assert "操作已保存" in merchant.submit(MERCHANT, "sku_submit_draft", product=product, release=later)
    assert "操作已保存" in admin.submit(PLATFORM, "sku_review", release=later, decision="approve")
    published = guest.load("/?page=product&product=" + product)
    assert "棉:60%" in published and "麻:40%" in published and "低温轻柔洗涤" in published
    assert "棉:80%" not in published

    live_store = merchant.load(STOREFRONT)
    base = extract(forms(live_store, "storefront_save")[0], "revision")
    slug = f"review-{token}"
    original = "原店介绍"
    modified = "店铺材料待补"
    first_store = merchant.submit(
        STOREFRONT, "storefront_save", revision=base, slug=slug, title="池畔工房", description=original,
    )
    a = extract(forms(first_store, "storefront_submit")[0], "revision")
    merchant.submit(STOREFRONT, "storefront_submit", revision=a)
    admin.submit(PLATFORM, "storefront_review", revision=a, decision="approve")
    second_store = merchant.submit(
        STOREFRONT, "storefront_save", revision=a, slug=slug, title="审核店面 B", description=modified,
    )
    b = extract(forms(second_store, "storefront_submit")[0], "revision")
    merchant.submit(STOREFRONT, "storefront_submit", revision=b)
    proposal = review_form(admin.load(PLATFORM), "审核店面 B", "storefront_review")
    assert f"上次发布 #{a}" in proposal and original in proposal and modified in proposal
    stale = merchant.submit(
        STOREFRONT, "storefront_save", revision=b, slug=slug, title="店面草稿 C", description=modified,
    )
    c = extract(forms(stale, "storefront_submit")[0], "revision")
    assert "操作已保存" in admin.submit(
        PLATFORM, "storefront_review", revision=b, decision="supplement", **{"review_fields[description]": "请补充营业范围"},
    )
    assert note_items(merchant.load(STOREFRONT)) == [("店铺介绍", "请补充营业范围")]
    assert "请刷新审核列表" in admin.submit(PLATFORM, "storefront_review", revision=b, decision="approve")
    assert original in guest.load("/s/" + slug)
    merchant.submit(STOREFRONT, "storefront_submit", revision=c)
    assert "操作已保存" in merchant.submit(STOREFRONT, "storefront_withdraw", revision=c)
    assert "已撤回" in admin.submit(PLATFORM, "storefront_review", revision=c, decision="approve")
    assert original in guest.load("/s/" + slug)
    print("Catalog review HTTP: composition correction, draft submission and storefront supplement/withdrawal passed.")


def check_browser():
    import os

    from playwright.sync_api import expect, sync_playwright

    from storefront_web import create_sku, login, upload

    token = uuid4().hex[:8]
    sku = f"REVIEW-MEDIA-{token}"
    photo_names = ("封面保持", "细节待换", "细节已补")
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("COMMERCE_BROWSER_CHANNEL", "chrome"))
        merchant, reviewer = (browser.new_page() for _ in range(2))
        login(merchant, "north")
        login(reviewer, "admin")
        merchant.goto(BASE + STOREFRONT)
        photos = [upload(merchant, f"north-0{index + 1}-360.webp", f"{token} {alt}")
                  for index, alt in enumerate(photo_names)]
        create_sku(merchant, sku, f"审核图片 {token}", "岩灰", 4, photos[:2])
        reviewer.goto(BASE + PLATFORM)
        proposal = reviewer.locator("#catalog-review .record").filter(has_text=sku)
        expect(proposal.get_by_role("img", name=f"{token} 细节待换")).to_be_visible()
        proposal.get_by_role("textbox", name="商品图片 2审核意见").fill("请换成清晰的缝线细节图")
        proposal.get_by_role("button", name="拒绝", exact=True).click()
        merchant.goto(BASE + MERCHANT)
        item = merchant.locator("details.inventory").filter(has_text=sku)
        item.locator(":scope > summary").click()
        notes = item.locator(".catalog-review-notes li")
        expect(notes).to_have_count(1)
        expect(notes).to_have_text("商品图片 2 · 请换成清晰的缝线细节图")
        expect(item.get_by_label("名称", exact=True)).to_have_value("V4 样例 岩灰")
        expect(item.get_by_label("售价（元）", exact=True)).to_have_value("80.00")
        expect(item.get_by_role("combobox", name="图片 1", exact=True)).to_have_value(photos[0])
        detail_image = item.get_by_role("combobox", name="图片 2", exact=True)
        expect(detail_image).to_have_value(photos[1])
        detail_image.select_option(photos[2])
        item.get_by_role("button", name="保存草稿并预览").click()
        expect(item.get_by_role("table", name="草稿与当前商品对照")).to_be_visible()
        expect(item.get_by_role("img", name=f"{token} 细节已补")).to_be_visible()
        item.get_by_role("button", name="提交已保存草稿").click()
        reviewer.goto(BASE + PLATFORM)
        proposal.get_by_role("button", name="通过并发布").click()
        expect(reviewer.get_by_role("status").filter(has_text="操作已保存")).to_be_visible()
        visitor = browser.new_page(viewport={"width": 390, "height": 844})
        visitor.goto(BASE + f"/?q={sku}")
        visitor.get_by_role("link", name="V4 样例 岩灰").click()
        visitor.wait_for_load_state("load")
        expect(visitor.locator(".product-detail")).to_have_css("display", "grid")
        gallery = visitor.get_by_role("list", name="商品图库")
        expect(visitor.locator(".product-detail-media").get_by_role("img", name=f"{token} 封面保持")).to_be_visible()
        expect(gallery.get_by_role("img", name=f"{token} 细节已补")).to_be_visible()
        expect(gallery.get_by_role("img", name=f"{token} 细节待换")).to_have_count(0)
        assert visitor.evaluate("document.documentElement.scrollWidth === innerWidth")
        browser.close()
    print("Catalog review browser: one gallery field returned, other inputs retained and corrected media public on mobile.")


if __name__ == "__main__":
    check_http()
    if "--browser" in sys.argv[2:]:
        check_browser()
