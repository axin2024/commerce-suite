"""Verify editing, publication, enlargement and withdrawal on a local demo."""

import os
import re
from uuid import uuid4

from playwright.sync_api import expect, sync_playwright

from storefront_web import MANAGE, PLATFORM, PRODUCTS, login, media_status, upload
from web_support import BASE, Session, delivery_fields, extract, forms


def open_editor(page):
    page.goto(BASE + PRODUCTS)
    editor = page.locator("#products > details").filter(
        has=page.get_by_text("新增商品", exact=True)
    )
    editor.locator(":scope > summary").click()
    return editor


def read_order(region):
    return region.locator("[data-detail-position] img").evaluate_all(
        "(images) => images.map(image => image.alt)"
    )


def save_buyer_order(product, token):
    buyer = Session()
    buyer.submit("/?page=account", "register", email=f"detail-browser-{token}@example.test", password="CommerceDemo-2026")
    address = delivery_fields("图文说明订单测试地址", "图文测试买家")
    buyer.submit("/?page=account", "address_save", **(address | {"address": ""}))
    checkout = buyer.submit(f"/?page=product&product={product}", "direct_start", product=product, quantity=1)
    draft = extract(forms(checkout, "direct_quote")[0], "draft")
    route = "/?page=direct_checkout&draft=" + draft
    quote = buyer.submit(route, "direct_quote", draft=draft, channel="web")
    quote_token = extract(forms(quote, "direct_place")[0], "token")
    order = buyer.submit(route, "direct_place", draft=draft, token=quote_token)
    assert "下单时的图文说明" in order and "洗标正反面的图文说明" in order
    return buyer


def check():
    token = uuid4().hex[:8]
    sku = f"MEDIA-DETAIL-{token}"
    title = f"手机查图盖毯 {token}"
    alt_labels = ("织纹近景", "洗标正反面", "自然垂坠")
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("COMMERCE_BROWSER_CHANNEL", "chrome"))
        merchant, reviewer = (browser.new_page() for _ in range(2))
        reader = browser.new_page(viewport={"width": 390, "height": 844}, is_mobile=True, has_touch=True)
        for page in (merchant, reviewer, reader):
            page.set_default_timeout(8000)
        login(merchant, "north")
        login(reviewer, "admin")
        merchant.goto(BASE + MANAGE)
        assets = [upload(merchant, f"north-0{index + 1}-360.webp", f"{token} 原图 {index + 1}")
                  for index in range(4)]
        editor = open_editor(merchant)
        editor.get_by_role("textbox", name="SKU", exact=True).fill(sku)
        editor.get_by_role("textbox", name="名称", exact=True).fill(title)
        editor.get_by_role("textbox", name="系列", exact=True).fill(title)
        editor.get_by_role("textbox", name="售价（元）", exact=True).fill("69.00")
        editor.get_by_role("spinbutton", name="主仓初始在库").fill("5")
        editor.get_by_role("combobox", name="分类").select_option(label="家居")
        editor.get_by_text("规格图片", exact=True).click()
        editor.get_by_role("combobox", name="图片 1", exact=True).select_option(assets[3])
        editor.get_by_text("图文详情正文", exact=True).click()
        blocks = editor.locator("[data-detail-block]")
        add = editor.get_by_role("button", name="添加图文内容")
        for index, (asset, alt) in enumerate(zip(assets[:3], (alt_labels[0], alt_labels[2], alt_labels[1]))):
            if index:
                add.click()
            block = blocks.nth(index)
            block.get_by_role("combobox", name="详情图片").select_option(asset)
            block.get_by_role("textbox", name="图片替代说明").fill(alt)
            block.get_by_role("textbox", name="正文说明").fill(f"{alt}的图文说明")
        drag_handle = blocks.nth(2).locator("[data-detail-drag]")
        target_legend = blocks.nth(1).locator("[data-detail-legend]")
        target_legend.evaluate("legend => legend.scrollIntoView({block: 'center'})")
        source = drag_handle.bounding_box()
        target = target_legend.bounding_box()
        assert source and target and 0 < target["y"] < source["y"] < merchant.viewport_size["height"], (source, target)
        merchant.mouse.move(source["x"] + source["width"] / 2, source["y"] + source["height"] / 2)
        merchant.mouse.down()
        merchant.mouse.move(target["x"] + 20, target["y"] + 8, steps=12)
        merchant.mouse.move(target["x"] + 22, target["y"] + 8)
        merchant.mouse.up()
        expect(blocks.nth(1).get_by_role("textbox", name="图片替代说明")).to_have_value(alt_labels[1])
        add.click()
        blocks.nth(3).get_by_role("textbox", name="正文说明").fill("常温水洗\n请平铺晾干")
        blocks.nth(3).get_by_role("button", name="上移").click()
        expect(blocks.nth(2).get_by_role("textbox", name="正文说明")).to_have_value("常温水洗\n请平铺晾干")
        blocks.nth(2).get_by_role("button", name="下移").click()
        add.click()
        blocks.nth(4).get_by_role("button", name="移除").click()
        expect(blocks).to_have_count(4)
        editor.get_by_role("button", name="保存草稿并预览").click()

        item = merchant.locator("details.inventory").filter(has_text=sku)
        preview = item.get_by_role("region", name="图文详情预览")
        expect(preview.get_by_role("img", name=alt_labels[1])).to_be_visible()
        assert read_order(preview) == list(alt_labels)
        product = item.locator('input[name="product"]').first.input_value()
        product_url = BASE + f"/?page=product&product={product}"
        assert media_status(reader, assets[2]).status == 404
        item.get_by_role("button", name="提交已保存草稿").click()
        assert media_status(reviewer, assets[2], True).ok
        assert media_status(reader, assets[2]).status == 404

        reviewer.goto(BASE + PLATFORM)
        row = reviewer.locator("#catalog-review .record").filter(has_text=sku)
        expect(row.get_by_role("textbox", name="商品正文第 2 项审核意见")).to_be_visible()
        row.get_by_role("button", name="通过并发布").click()
        expect(reviewer.get_by_role("status").filter(has_text="操作已保存")).to_be_visible()

        reader.goto(product_url)
        body = reader.get_by_role("region", name="图文详情")
        assert read_order(body) == list(alt_labels)
        expect(body.get_by_text("请平铺晾干", exact=False)).to_be_visible()
        expect(reader.locator(".product-detail-media img")).to_have_attribute("alt", f"{token} 原图 4")
        link = body.get_by_role("link", name="放大 洗标正反面")
        link.scroll_into_view_if_needed()
        previous_scroll = reader.evaluate("scrollY")
        link.click()
        enlarged = reader.get_by_role("dialog", name="查看商品图片")
        expect(enlarged.get_by_role("img", name=alt_labels[1])).to_be_visible()
        enlarged.get_by_role("button", name="关闭大图").click()
        expect(enlarged).to_be_hidden()
        expect(link).to_be_focused()
        assert reader.evaluate("scrollY") == previous_scroll
        assert reader.evaluate("document.documentElement.scrollWidth === innerWidth")

        buyer = save_buyer_order(product, token)
        broken = re.compile(r"[?]page=store_media&media=" + assets[0] + r"$")
        reader.route(broken, lambda route: route.abort())
        reader.reload()
        body.locator("[data-detail-position]").first.scroll_into_view_if_needed()
        expect(body.get_by_text(alt_labels[0], exact=True)).to_be_visible()
        expect(body.get_by_text("织纹近景的图文说明")).to_be_visible()
        reader.unroute(broken)
        reader.reload()

        merchant.goto(BASE + MANAGE)
        merchant.get_by_role("button", name=f"撤回图片 {token} 原图 3").click()
        expect(merchant.locator("#storefront-media")).to_contain_text(f"{token} 原图 3 · #{assets[2]} · 已撤回")
        assert media_status(reader, assets[2]).status == 404
        assert media_status(merchant, assets[2], True).status == 404
        assert media_status(reader, assets[1]).ok
        reader.reload()
        assert read_order(body) == [alt_labels[0], alt_labels[2]]
        expect(body.get_by_text("洗标正反面（图片已撤回）")).to_be_visible()
        expect(body.get_by_text("洗标正反面的图文说明")).to_be_visible()
        reader.get_by_role("button", name="加入购物车").click()
        reader.goto(BASE + "/?page=cart")
        expect(reader.get_by_text(sku, exact=False).first).to_be_visible()
        history = buyer.load("/?page=orders")
        assert "下单时的图文说明" in history and "洗标正反面的图文说明" in history
        browser.close()
    print("Mobile detail: drag-order and preview parity, zoom focus and scroll, failed-image fallback, selective withdrawal and cart passed.")


if __name__ == "__main__":
    check()
