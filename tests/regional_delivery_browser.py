"""Exercise freight publication, mobile quote choices and historical order terms."""

import json
import os
import sys
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

from web_support import BASE


def log_in(page, email, button):
    form = page.locator("form").filter(has=page.get_by_role("button", name=button, exact=True))
    form.get_by_label("邮箱").fill(email)
    form.get_by_label("密码").fill("CommerceDemo-2026")
    form.get_by_role("button", name=button, exact=True).click()


def publish(editor, minimum, maximum, terms):
    editor.get_by_label("付款后最早发货（天）").fill(str(minimum))
    editor.get_by_label("付款后最晚发货（天）").fill(str(maximum))
    editor.get_by_label("退换条件").fill(terms)
    editor.get_by_role("button", name="发布运费规则").click()
    expect(editor.get_by_label("退换条件")).to_have_value(terms)
    return editor.locator('input[name="revision"]').input_value()


def check(fixture):
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("COMMERCE_BROWSER_CHANNEL", "chrome"))
        merchant = browser.new_page()
        buyer = browser.new_page(viewport={"width": 390, "height": 844}, is_mobile=True, has_touch=True)
        merchant.goto(BASE + "/?page=account")
        log_in(merchant, "north@example.test", "登录")
        merchant.goto(BASE + "/?page=merchant#freight")
        editor = merchant.locator("#freight")
        add = editor.get_by_role("button", name="添加区域规则")
        remove = editor.get_by_role("button", name="移除区域规则")
        while remove.count():
            remove.first.click()
        add.click()
        shanghai = editor.get_by_role("group", name="区域规则").first
        shanghai.get_by_label("配送地区").select_option("31")
        shanghai.get_by_label("发货仓").select_option(str(fixture["warehouse"]))
        shanghai.get_by_label("优先级").fill("8")
        shanghai.get_by_label("运费（元）").fill("12")
        shanghai.get_by_label("包邮门槛（元）").fill("300")
        add.click()
        beijing = editor.get_by_role("group", name="区域规则").nth(1)
        beijing.get_by_label("配送地区").select_option("11")
        beijing.get_by_label("配送规则").select_option("blocked")
        expect(beijing.get_by_label("运费（元）")).to_be_disabled()
        old = publish(editor, 2, 5, "浏览器原退换条件")
        expect(editor.get_by_role("group", name="区域规则")).to_have_count(2)

        product = BASE + f"/?page=product&product={fixture['product']}"
        buyer.goto(product, wait_until="load")
        estimator = buyer.get_by_role("region", name="配送与服务")
        expect(estimator.get_by_text("请选择地区查看运费与预计发货时间。")).to_be_visible()
        estimator.get_by_label("送至").select_option("11")
        estimator.get_by_role("button", name="试算配送").click()
        expect(estimator.get_by_role("status")).to_contain_text("暂不配送")
        expect(estimator.get_by_text("可配送 · 运费")).to_have_count(0)
        expect(estimator.get_by_text(f"可到 {fixture['pickup']} 自提 · 免运费", exact=False)).to_be_visible()
        estimator.get_by_label("送至").select_option("31")
        estimator.get_by_role("button", name="试算配送").click()
        expect(estimator.get_by_role("status")).to_contain_text("上海市可配送 · 运费 ¥12.00")
        expect(estimator.get_by_text("预计付款后 2 至 5 天发货")).to_be_visible()
        estimator.get_by_text(f"运费明细 · 运费模板 #{old}").click()
        expect(estimator.get_by_text("按一件商品原价试算", exact=False)).to_be_visible()
        assert buyer.evaluate("document.documentElement.scrollWidth === innerWidth")

        buyer.get_by_role("button", name="立即购买").click()
        log_in(buyer, f"freight-browser-{fixture['tag']}@example.test", "创建账号")
        expect(buyer.get_by_role("heading", name="确认购买")).to_be_visible()
        buyer.get_by_label("收件人姓名").fill("区域验收")
        buyer.get_by_label("配送联系电话").fill("13800138000")
        buyer.get_by_label("收件地区").select_option("11")
        buyer.get_by_label("配送详细地址").fill("配送路 18 号")
        buyer.get_by_role("button", name="计算费用").click()
        expect(buyer.get_by_role("alert")).to_contain_text("暂不配送")
        expect(buyer.get_by_role("button", name="提交订单")).to_have_count(0)
        buyer.get_by_label("收件地区").select_option("31")
        buyer.get_by_role("button", name="计算费用").click()
        expect(buyer.get_by_text("预计付款后 2 至 5 天发货")).to_be_visible()
        buyer.get_by_role("button", name="提交订单").click()
        order = buyer.locator("article.order")
        expect(order).to_have_count(1)
        expect(order.get_by_text(f"退换条件 浏览器原退换条件 · 服务版本 #{old}")).to_be_visible()

        new = publish(editor, 0, 1, "浏览器新退换条件")
        assert new != old
        buyer.reload()
        expect(order.get_by_text("预计付款后 2 至 5 天发货")).to_be_visible()
        expect(order.get_by_text(f"退换条件 浏览器原退换条件 · 服务版本 #{old}")).to_be_visible()
        expect(order.get_by_text("浏览器新退换条件", exact=False)).to_have_count(0)
        merchant.goto(BASE + "/?page=merchant_orders")
        historical_row = merchant.get_by_role("row").filter(has_text="浏览器原退换条件")
        expect(historical_row.get_by_text("预计付款后 2 至 5 天发货")).to_be_visible()
        buyer.goto(product + "&region=31")
        expect(estimator.get_by_text("预计付款后 0 至 1 天发货")).to_be_visible()
        expect(estimator.get_by_text(f"退换条件 浏览器新退换条件 · 服务版本 #{new}")).to_be_visible()
        browser.close()
    print("Chrome merchant freight editor, 390px buyer quote, prohibited checkout and immutable order promise passed.")


if __name__ == "__main__":
    check(json.loads(Path(sys.argv[2]).read_text(encoding="utf-8-sig")))
