"""Run against a newly seeded, local Commerce Suite demo."""
from datetime import datetime, timedelta, timezone
import os
from playwright.sync_api import expect, sync_playwright
from storefront_web import login
from web_support import BASE


def run():
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("COMMERCE_BROWSER_CHANNEL", "chrome"))
        admin = browser.new_page(viewport={"width": 1366, "height": 900})
        buyer = browser.new_page(viewport={"width": 390, "height": 844})
        login(admin, "admin")
        admin.goto(BASE + "/?page=platform")
        admin.get_by_role("link", name="会场编排与排期").click()
        admin.get_by_label("会场名称").fill("周末搭配")
        admin.get_by_label("活动介绍").fill("两家店的出行商品")
        admin.get_by_label("排期时区").fill("UTC")
        now = datetime.now(timezone.utc)
        admin.get_by_label("开始", exact=True).fill((now - timedelta(minutes=2)).strftime("%Y-%m-%dT%H:%M"))
        admin.get_by_label("结束", exact=True).fill((now + timedelta(hours=2)).strftime("%Y-%m-%dT%H:%M"))
        cover = admin.get_by_label("首图来源商品")
        ids = [cover.get_by_role("option").filter(has_text=sku).get_attribute("value") for sku in ["NORTH-01", "POND-02"]]
        cover.select_option(ids[0])
        first = admin.get_by_role("group", name="主题货架 1", exact=True)
        first.get_by_label("选购用途").fill("外出野餐")
        first.get_by_label("商品（可多选）").select_option(ids)
        admin.get_by_role("button", name="保存并预览").click()
        expect(admin.get_by_role("heading", name="周末搭配")).to_be_visible()
        buyer.goto(BASE)
        expect(buyer.get_by_role("heading", name="周末搭配")).to_have_count(0)
        admin.get_by_role("button", name="确认发布此排期").click()
        buyer.reload()
        expect(buyer.get_by_role("heading", name="周末搭配")).to_be_visible()
        buyer.goto(BASE + "/?purpose=外出野餐&size=M")
        expect(buyer.locator("article.product")).to_have_count(2)
        for sku in ids:
            buyer.locator(f'input[form="compare-products"][value="{sku}"]').check()
        buyer.get_by_role("button", name="对比勾选商品", exact=False).click()
        expect(buyer.locator(".comparison-grid article")).to_have_count(2)
        assert buyer.evaluate("document.documentElement.scrollWidth === innerWidth")
        buyer.goto(BASE + "/?q=周末外套&size=L&channel=store")
        buyer.locator('input[form="compare-products"]').check()
        buyer.get_by_role("button", name="对比勾选商品", exact=False).click()
        card = buyer.locator(".comparison-grid article")
        expect(card.get_by_role("listitem")).to_contain_text("东门店")
        medium = card.get_by_role("option").filter(has_text="COAT-M").get_attribute("value")
        card.get_by_label("规格").select_option(medium)
        card.get_by_role("button", name="更新规格").click()
        expect(card.get_by_role("listitem")).to_have_count(1)
        expect(card.get_by_role("listitem")).not_to_contain_text("东门店")
        expect(card.get_by_role("link", name="查看商品并选购")).to_have_attribute("href", "/?page=product&product=" + medium)
        assert buyer.request.get(BASE + "/?page=venues").status == 403
        browser.close()


if __name__ == "__main__":
    run()
    print("Desktop draft and publish, mobile venue, filtered SKU comparison and admin isolation passed.")
