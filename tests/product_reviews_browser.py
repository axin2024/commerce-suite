"""Run the buyer, store and platform review flow against a local seeded server."""

import json
import os
import sys
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

from web_support import BASE


def login(page, email):
    page.goto(BASE + "/?page=account")
    form = page.locator("form").filter(has=page.get_by_role("button", name="登录", exact=True))
    form.get_by_label("邮箱").fill(email)
    form.get_by_label("密码").fill("CommerceDemo-2026")
    form.get_by_role("button", name="登录", exact=True).click()
    page.goto(BASE + "/?page=account")
    expect(page.get_by_text(email, exact=True)).to_be_visible()


def submit(page, action, **fields):
    token = page.locator('input[name="csrf"]').first.input_value()
    result = page.request.post(BASE + "/", form={"csrf": token, "action": action, **fields})
    assert result.ok, (action, result.status, result.text()[:250])
    return result.text()


def moderate(section, state, reason):
    section.get_by_label("处置结果").select_option(state)
    section.get_by_label("处置原因").fill(reason)
    section.get_by_role("button", name="记录处置").click()
    expect(section.get_by_role("heading")).to_be_visible()


def check(fixture):
    images = Path(__file__).resolve().parents[1] / "public" / "images"
    product = BASE + f"/?page=product&product={fixture['white']}"
    receipt = BASE + f"/?page=orders&order_number={fixture['delivery']}"
    pickup_orders = BASE + f"/?page=orders&order_number={fixture['pickup']}"
    author_url = BASE + f"/?page=write_review&item={fixture['item']}"
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("COMMERCE_BROWSER_CHANNEL", "chrome"))
        buyer = browser.new_page(viewport={"width": 390, "height": 844}, is_mobile=True, has_touch=True)
        reporter = browser.new_page()
        merchant = browser.new_page()
        terminal = browser.new_page()
        foreign = browser.new_page()
        admin = browser.new_page()
        guest = browser.new_page(viewport={"width": 390, "height": 844}, is_mobile=True, has_touch=True)
        problems = []
        for page in (buyer, reporter, merchant, terminal, foreign, admin, guest):
            page.on("pageerror", lambda error: problems.append(str(error)))
            page.on("response", lambda response: problems.append(f"{response.status} {response.url}")
                    if response.status >= 500 else None)

        login(buyer, fixture["buyer"])
        login(reporter, fixture["otherBuyer"])
        login(merchant, "north@example.test")
        login(terminal, "north@example.test")
        login(foreign, "pond@example.test")
        login(admin, "admin@example.test")

        buyer.goto(receipt)
        row = buyer.locator(f"#suborder-{fixture['delivery']}")
        buttons = row.get_by_role("button", name="确认收到此包裹")
        counts = row.locator(f"[data-received-item='{fixture['item']}']")
        expect(buttons).to_have_count(2)
        expect(counts).to_have_text("已收 0 件 · 待收 2 件")
        buttons.first.click()
        expect(counts).to_have_text("已收 1 件 · 待收 1 件")
        expect(row.get_by_text("部分收货")).to_be_visible()
        expect(row.get_by_role("link", name="评价已购商品")).to_have_count(0)
        buyer.goto(author_url)
        expect(buyer.get_by_text("这个订单行全部收货或门店核销后即可评价。")).to_be_visible()
        buyer.goto(receipt)
        expect(buttons).to_have_count(1)
        buttons.click()
        expect(counts).to_have_text("已收 2 件 · 待收 0 件")
        row.get_by_role("link", name="评价已购商品").click()
        expect(buyer.get_by_role("heading", name="评价已购商品")).to_be_visible()
        buyer.get_by_label("评分").select_option("2")
        buyer.get_by_label("评价内容").fill("分包签收后提交的浏览器评价")
        buyer.locator('input[type="file"]').set_input_files([images / "north-01-360.webp", images / "north-02-360.webp"])
        buyer.get_by_role("button", name="提交评价").click()
        expect(buyer.get_by_role("alert")).to_contain_text("请确认同意公开")
        buyer.get_by_label("评分").select_option("2")
        buyer.get_by_label("评价内容").fill("分包签收后提交的浏览器评价")
        buyer.locator('input[type="file"]').set_input_files([images / "north-01-360.webp", images / "north-02-360.webp"])
        buyer.get_by_label("同意公开通过审核的晒单图片").check()
        buyer.get_by_role("button", name="提交评价").click()
        expect(buyer.get_by_role("heading", name="我的已购评价")).to_be_visible()
        expect(buyer.get_by_text("待审核", exact=True)).to_have_count(2)
        private_src = buyer.get_by_role("img", name="晒单图片 1").get_attribute("src")
        assert buyer.request.get(BASE + private_src).ok
        assert guest.request.get(BASE + private_src).status == 404
        assert reporter.request.get(BASE + private_src).status == 404
        assert merchant.request.get(BASE + private_src).status == 404
        image_id = int(private_src.split("image=")[-1])
        public_image = BASE + f"/?page=review_image&image={image_id}"
        assert guest.request.get(public_image).status == 404

        reporter.goto(pickup_orders)
        pickup_row = reporter.locator(f"#suborder-{fixture['pickup']}")
        expect(pickup_row.get_by_role("link", name="评价已购商品")).to_have_count(0)
        code = {"merchant_order": str(fixture["pickup"]), "code": fixture["code"]}
        assert "已完成提货核销。" not in submit(foreign, "pickup_redeem", **code, pickup_location=str(fixture["otherLocation"]))
        assert "已完成提货核销。" in submit(merchant, "pickup_redeem", **code, pickup_location=str(fixture["location"]))
        assert "该提货码已核销。" in submit(terminal, "pickup_redeem", **code, pickup_location=str(fixture["location"]))
        reporter.reload()
        expect(pickup_row.get_by_role("link", name="评价已购商品")).to_have_count(2)
        reporter.goto(BASE + f"/?page=write_review&item={fixture['pickupItem']}")
        expect(reporter.get_by_role("button", name="提交评价")).to_be_visible()

        guest.goto(product)
        public = guest.get_by_role("region", name="已购评价")
        expect(public.locator("[data-public-review-totals]")).to_have_text("共 1 条 · 有图 0 条")
        entry = public.get_by_role("article")
        review = int(entry.get_attribute("id").split("-")[-1])
        expect(entry.get_by_text("匿名买家 · 2 星")).to_be_visible()
        expect(public.get_by_text("收件隐私姓名")).to_have_count(0)
        expect(public.get_by_text("13800138000")).to_have_count(0)
        assert fixture["buyer"] not in public.inner_text()

        merchant.get_by_role("link", name="店铺评价").click()
        reply_form = merchant.locator(f"#review-{review}")
        reply_form.get_by_label("店铺回复").fill("店铺回复测试")
        reply_form.get_by_role("button", name="发布回复").click()
        expect(reply_form.get_by_role("button", name="更新回复")).to_be_visible()
        guest.reload()
        public.get_by_role("combobox", name="评分").select_option("low")
        public.get_by_role("button", name="筛选评价").click()
        expect(public.get_by_text("店铺回复测试")).to_be_visible()
        assert guest.evaluate("document.documentElement.scrollWidth === innerWidth")

        admin.get_by_role("link", name="评价治理").click()
        admin.get_by_role("link", name=f"#{review} ·", exact=False).click()
        case = admin.locator("#moderation-case")
        slots = case.locator("article[id^=moderate-image-]")
        expect(slots).to_have_count(2)
        moderate(slots.first, "public", "确认第一张可以公开")
        moderate(slots.nth(1), "public", "确认第二张可以公开")
        image_response = guest.request.get(public_image)
        assert image_response.ok
        assert image_response.headers["content-type"] == "image/webp"
        assert "no-store" in image_response.headers["cache-control"]

        reporter.goto(product)
        reporting = reporter.locator(f"#review-{review} .review-photos li").first
        reporting.get_by_text("举报这张图片", exact=True).click()
        reporting.get_by_label("举报原因").fill("疑似快递面单样例")
        reporting.get_by_role("button", name="提交举报").click()
        expect(reporter.locator('.flash[role="status"]')).to_contain_text("操作已保存")
        admin.reload()
        expect(case.get_by_text("疑似快递面单样例")).to_be_visible()
        moderate(slots.first, "hidden", "先隐藏有争议的第一张")
        assert guest.request.get(public_image).status == 404
        guest.reload()
        expect(public.get_by_text("分包签收后提交的浏览器评价")).to_be_visible()
        expect(public.get_by_role("img", name="晒单图片 1")).to_have_count(0)
        expect(public.get_by_role("img", name="晒单图片 2")).to_be_visible()
        expect(public.locator("[data-public-review-totals]")).to_have_text("共 1 条 · 有图 1 条")

        buyer.goto(BASE + "/?page=account")
        buyer.get_by_role("link", name="评价处置与申诉通知").click()
        hidden = buyer.get_by_role("article").filter(has_text="先隐藏有争议的第一张")
        hidden.get_by_role("link").click()
        record = buyer.get_by_role("article").filter(has_text="先隐藏有争议的第一张")
        record.get_by_text("申诉这项决定", exact=True).click()
        record.get_by_label("申诉说明").fill("请求审核原图")
        record.get_by_role("button", name="提交申诉").click()
        expect(record.get_by_text("申诉处理中")).to_be_visible()
        admin.reload()
        decision = case.get_by_role("article").filter(has_text="请求审核原图")
        decision.get_by_label("申诉结果").select_option("restored")
        decision.get_by_label("答复作者").fill("复核通过，恢复第一张图片")
        decision.get_by_role("button", name="提交申诉结果").click()
        expect(decision.get_by_text("恢复公开", exact=False)).to_be_visible()
        buyer.reload()
        expect(record.get_by_text("复核通过，恢复第一张图片")).to_be_visible()
        assert guest.request.get(public_image).ok
        guest.reload()
        expect(public.get_by_role("img", name="晒单图片 1")).to_be_visible()
        expect(public.get_by_role("img", name="晒单图片 2")).to_be_visible()
        assert buyer.evaluate("document.documentElement.scrollWidth === innerWidth")
        assert not problems, problems
        browser.close()
    print("Chrome 390px parcel receipt, two pickup terminals, purchased review, store reply, report and appeal passed.")


if __name__ == "__main__":
    check(json.loads(Path(sys.argv[2]).read_text(encoding="utf-8-sig")))
