"""Complete an exchange with two independent browser sessions on a seeded local demo."""
import os
from playwright.sync_api import expect, sync_playwright
from storefront_web import login
from web_support import BASE


def complete_exchange(buyer, merchant):
    choice = buyer.locator("form").filter(has_text="EX-13500")
    expect(choice).to_contain_text("15.00")
    choice.get_by_role("button").click()
    exchange_url = buyer.url
    expect(buyer.locator("article")).to_contain_text("待寄回")
    buyer.get_by_label("寄回承运商及运单号").fill("浏览器寄回 001")
    buyer.get_by_role("button", name="登记寄回").click()
    merchant.goto(exchange_url)
    merchant.get_by_label("验收说明").fill("衣物吊牌完好")
    merchant.get_by_role("button", name="验收合格").click()
    buyer.reload()
    buyer.get_by_role("button", name="办理补款").click()
    expect(buyer.locator("article")).to_contain_text("差价流水")
    merchant.reload()
    merchant.get_by_label("替换件承运商及运单号").fill("浏览器发出 002")
    merchant.get_by_role("button", name="登记发货").click()
    buyer.reload()
    expect(buyer.locator("article")).to_contain_text("替换件已寄出")
    expect(buyer.locator("article")).to_contain_text("浏览器寄回 001")
    expect(buyer.locator("article")).to_contain_text("浏览器发出 002")
    assert buyer.evaluate("document.documentElement.scrollWidth === innerWidth")
    return exchange_url


def run():
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("COMMERCE_BROWSER_CHANNEL", "chrome"))
        buyer = browser.new_page(viewport={"width": 390, "height": 844})
        merchant = browser.new_page(viewport={"width": 1366, "height": 900})
        login(buyer, "buyer")
        login(merchant, "north")
        buyer.goto(BASE + "/?page=orders")
        buyer.locator(".record").filter(has_text="EX-ORIG").get_by_role("link", name="选择替换商品").click()
        exchange_url = complete_exchange(buyer, merchant)
        other = browser.new_page()
        login(other, "pond")
        response = other.goto(exchange_url)
        assert response.status == 404
        expect(other.locator("main")).not_to_contain_text("浏览器寄回 001")
        browser.close()


if __name__ == "__main__":
    run()
    print("390px exchange application, merchant inspection, difference collection, shipment history and shop isolation passed.")
