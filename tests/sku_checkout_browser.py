"""Verify the selected SKU, store and last-unit checkout on a 390px mobile viewport."""

import json
import os
import sys
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

from web_support import BASE


def start_as_guest(page, token, index, sku):
    page.get_by_role("button", name="立即购买").click()
    registration = page.locator("form").filter(has=page.get_by_role("button", name="创建账号", exact=True))
    registration.get_by_label("邮箱").fill(f"sku-browser-{token}-{index}@example.test")
    registration.get_by_label("密码").fill("CommerceDemo-2026")
    registration.get_by_role("button", name="创建账号", exact=True).click()
    expect(page.get_by_role("heading", name="确认购买")).to_be_visible()
    expect(page.get_by_text(sku, exact=False)).to_be_visible()


def check(fixture):
    white, gray, empty = (fixture[key] for key in ("white", "gray", "empty"))
    main = fixture["main"]
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("COMMERCE_BROWSER_CHANNEL", "chrome"))
        winner, loser = [browser.new_page(viewport={"width": 390, "height": 844}, is_mobile=True, has_touch=True) for _ in range(2)]
        winner.goto(BASE + f"/?page=product&product={gray['id']}")
        methods = winner.get_by_role("group", name="选择履约与门店")
        methods.get_by_role("link", name=main["name"] + "自提", exact=True).click()
        variants = winner.get_by_role("group", name="选择规格")
        expect(variants.locator('[aria-disabled="true"]').filter(has_text=gray["sku"])).to_contain_text("当前履约方式不可购")
        expect(variants.locator('[aria-disabled="true"]').filter(has_text=empty["sku"])).to_be_visible()
        expect(variants.get_by_role("link", name=gray["sku"], exact=False)).to_have_count(0)
        expect(variants.get_by_text("白色 · 180×220", exact=False)).to_have_count(0)
        variants.get_by_role("link", name=white["sku"], exact=False).click()
        expect(winner.locator(".product-price")).to_contain_text("¥69.90")
        expect(winner.locator(".product-price")).to_contain_text("可售 1 件")
        expect(winner.locator(".product-detail-media img")).to_have_attribute("alt", white["alt"])
        assert winner.evaluate("document.documentElement.scrollWidth === innerWidth")
        product_url = winner.url

        loser.goto(product_url)
        for index, buyer in enumerate((winner, loser)):
            start_as_guest(buyer, fixture["tag"], index, white["sku"])
            expect(buyer.locator(".direct-sku-picture img")).to_have_attribute("src", f"/?page=store_media&media={white['media']}")
            expect(buyer.locator(".direct-sku-picture img")).to_have_attribute("alt", white["alt"])
            expect(buyer.get_by_text("¥69.90 × 1", exact=True)).to_be_visible()
            expect(buyer.get_by_label("履约方式")).to_have_value("store")
            expect(buyer.get_by_label("自提门店")).to_have_value(str(main["id"]))
            buyer.get_by_role("button", name="计算费用").click()
            expect(buyer.get_by_role("button", name="提交订单")).to_be_visible()

        winner.get_by_role("button", name="提交订单").click()
        expect(winner.get_by_role("status").filter(has_text="已创建")).to_be_visible()
        expect(winner.locator("article.order")).to_have_count(1)
        loser.get_by_role("button", name="提交订单").click()
        expect(loser.get_by_role("alert")).to_contain_text("库存不足")
        expect(loser.get_by_role("status").filter(has_text="保留原规格和数量")).to_be_visible()
        expect(loser.get_by_text(white["sku"], exact=False)).to_be_visible()
        expect(loser.get_by_label("自提门店")).to_have_value(str(main["id"]))
        expect(loser.get_by_role("button", name="提交订单")).to_have_count(0)
        loser.reload()
        expect(loser.get_by_role("button", name="提交订单")).to_have_count(0)
        expect(loser.get_by_label("自提门店")).to_have_value(str(main["id"]))
        expect(loser.get_by_text("¥69.90 × 1", exact=True)).to_be_visible()
        loser.get_by_role("link", name="到货提醒", exact=True).click()
        expect(loser.get_by_label("订阅渠道")).to_have_value(str(main["id"]))
        loser.get_by_role("button", name="订阅到货").click()
        expect(loser.get_by_role("status").filter(has_text="已保存到货订阅")).to_be_visible()
        loser.goto(product_url)
        loser.get_by_role("group", name="选择履约与门店").get_by_role("link", name=fixture["secondary_name"] + "自提").click()
        loser.get_by_role("group", name="选择规格").get_by_role("link", name=gray["sku"], exact=False).click()
        expect(loser.locator(".product-price")).to_contain_text("¥82.90")
        expect(loser.locator(".product-price")).to_contain_text("可售 4 件")
        expect(loser.locator(".product-detail-media img")).to_have_attribute("alt", gray["alt"])
        loser.goto(BASE + "/?page=orders")
        expect(loser.locator("article.order")).to_have_count(0)
        browser.close()
    print("Mobile stock by SKU and store, guest checkout continuation, retained selection, restock, and one last-unit order passed.")


if __name__ == "__main__":
    check(json.loads(Path(sys.argv[2]).read_text(encoding="utf-8-sig")))
