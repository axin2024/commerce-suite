"""Follow one marketplace purchase from a published venue and restock notice to its exchange ledger."""
import hashlib
import hmac
import json
import os
import re
import time
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright
from market_exchanges_web import complete_exchange
from storefront_web import login
from web_support import BASE


def stock(page, count):
    page.goto(BASE + "/?page=merchant")
    product = page.locator("details.inventory").filter(has=page.locator("summary").filter(has_text="NORTH-01"))
    product.locator("summary").first.click()
    label = re.compile(r"^主仓.*在库.*预占.*可售")
    form = product.locator("form").filter(has=page.get_by_label(label))
    form.get_by_label(label).fill(str(count))
    form.get_by_role("button", name="调整库存").click()
    expect(page.get_by_role("status")).to_contain_text("操作已保存")


def deliver(page, tracking):
    payload = json.dumps({"carrier": "demo", "tracking": tracking, "event_reference": "arrival-" + tracking}).encode()
    stamp = str(int(time.time()))
    secret = os.environ["COMMERCE_SANDBOX_SHIPPING_SECRET"].encode()
    signature = hmac.new(secret, stamp.encode() + b"." + payload, hashlib.sha256).hexdigest()
    response = page.request.post(BASE + "/shipping-webhook.php", data=payload, headers={
        "Content-Type": "application/json", "X-Commerce-Timestamp": stamp, "X-Commerce-Signature": signature
    })
    assert response.ok and response.json()["status"] == "delivered"


def run():
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("COMMERCE_BROWSER_CHANNEL", "chrome"))
        buyer = browser.new_page(viewport={"width": 390, "height": 844})
        north = browser.new_page()
        admin = browser.new_page()
        pond = browser.new_page()
        for page, account in [(buyer, "buyer"), (north, "north"), (admin, "admin"), (pond, "pond")]:
            login(page, account)
        stock(north, 0)
        buyer.goto(BASE)
        expect(buyer.get_by_role("heading", name="周末搭配")).to_be_visible()
        buyer.locator("#venue-shelves").get_by_role("link", name=re.compile("NORTH-01")).click()
        restock = buyer.locator("#restock")
        if restock.get_attribute("open") is None:
            restock.locator("summary").click()
        restock.get_by_label("订阅渠道").select_option(label="北仓河畔店")
        restock.get_by_role("button", name="订阅到货").click()
        wish = buyer.locator("#wishes article").filter(has_text="NORTH-01")
        previous = re.search(r"共 (\d+) 次",wish.inner_text())
        count = int(previous[1]) if previous else 0
        stock(north, 5)
        buyer.reload()
        expect(wish).to_contain_text(f"共 {count + 1} 次")
        wish.get_by_role("link", name="查看当前价格和库存").click()
        buyer.get_by_role("button", name="加入购物车").click()
        buyer.goto(BASE)
        buyer.locator("#venue-shelves").get_by_role("link", name=re.compile("POND-02")).click()
        buyer.get_by_role("button", name="加入购物车").click()
        buyer.get_by_label("收件人姓名").fill("会场收件人")
        buyer.get_by_label("配送联系电话").fill("13812345678")
        buyer.get_by_label("收件地区").select_option("31")
        buyer.get_by_label("配送详细地址").fill("会场联合验收地址")
        buyer.get_by_role("button", name="计算费用").click()
        buyer.get_by_role("button", name="确认订单", exact=True).click()
        notice = buyer.get_by_text(re.compile(r"^订单 #\d+ 已创建"))
        number = re.search(r"#(\d+)", notice.inner_text())[1]
        buyer.goto(BASE + "/?page=orders&order_number=" + number)
        order = buyer.locator("article.order").filter(has=buyer.get_by_role("heading", name=re.compile(rf"^订单 #{number}\b")))
        expect(order.locator(".suborder")).to_have_count(2)
        sub = order.locator(".suborder").filter(has_text="NORTH-01").get_attribute("id").removeprefix("suborder-")
        order.get_by_role("button", name="模拟支付").click()
        north.goto(BASE + "/?page=merchant")
        shipment = north.locator("#fulfillment .record").filter(has=north.locator(f'input[name="merchant_order"][value="{sub}"]'))
        shipment.locator("summary").filter(has_text="新建包裹").click()
        shipment.get_by_label("承运商代码").fill("demo")
        tracking = "JOURNEY-" + number
        shipment.get_by_label("运单号").fill(tracking)
        shipment.get_by_role("button", name="登记发货").click()
        deliver(north, tracking)
        buyer.reload()
        order.locator("#suborder-" + sub).get_by_role("link", name="申请或查看售后").click()
        buyer.get_by_role("link", name="换货并查看替换规格和差价").click()
        exchange = parse_qs(urlsplit(complete_exchange(buyer, north)).query)["exchange"][0]
        north.goto(BASE + "/?page=merchant")
        ledger = north.locator("#finance tr").filter(has_text="换货差价 #" + exchange)
        expect(ledger).to_contain_text("#" + sub)
        expect(ledger).to_contain_text("¥15.00")
        admin.goto(BASE + "/?page=platform")
        admin.get_by_role("link", name="会场经营漏斗").click()
        grouped = admin.locator("article").filter(has=admin.get_by_role("heading", name=re.compile(rf"订单 #{number} ·")))
        expect(grouped).to_have_count(2)
        expect(grouped.filter(has_text="北仓选物")).to_contain_text("换货差价 ¥15.00")
        expect(grouped.filter(has_text="池畔工房")).to_contain_text("换货差价 ¥0.00")
        shop = admin.locator('select[name="shop"] option').filter(has_text="北仓选物").get_attribute("value",timeout=5000)
        assert pond.goto(BASE + "/?page=funnel&shop=" + shop).status == 403
        print(f"Published venue, restock, mobile cross-shop order #{number}, north suborder #{sub}, exchange #{exchange}, scoped report and ledger verified.")
        browser.close()


if __name__ == "__main__":
    run()
