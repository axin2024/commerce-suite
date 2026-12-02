"""Exercise the order after-sales UI and signed refund endpoint in Chromium."""

import hashlib
import hmac
import json
import os
import sys
import time
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

from product_reviews_browser import login
from web_support import BASE


def check(fixture):
    secret = os.environ["COMMERCE_BRIDGE_WEBHOOK_SECRET"].encode()
    item_url = BASE + "/?page=after_sales&item="
    photo = Path(__file__).resolve().parents[1] / "public" / "images" / "north-01-360.webp"

    def event(page, token, kind, reference, *, signed=True):
        body = json.dumps({"type": kind, "token": token, "reference": reference,
                           "payment_reference": fixture["paidRef"], "amount": 10000, "currency": "CNY"})
        timestamp = str(int(time.time()))
        signature = hmac.new(secret, f"{timestamp}.{body}".encode(), hashlib.sha256).hexdigest()
        return page.request.post(BASE + "/channel-webhook.php?provider=bridge_v1", data=body,
                                 headers={"Content-Type": "application/json", "X-Bridge-Timestamp": timestamp,
                                          "X-Bridge-Signature": signature if signed else "invalid"})

    def apply(page, reason, kind="return", proof=None):
        page.get_by_label("售后类型").select_option(kind)
        page.get_by_label("申请原因").fill(reason)
        if proof:
            page.locator("input[type=file]").set_input_files(proof)
        page.get_by_role("button", name="提交售后申请").click()

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("COMMERCE_BROWSER_CHANNEL", "chrome"))
        buyer = browser.new_page(viewport={"width": 390, "height": 844}, is_mobile=True, has_touch=True)
        terminal = browser.new_page()
        merchant = browser.new_page()
        finance = browser.new_page()
        foreign = browser.new_page()
        guest = browser.new_page()
        problems = []
        for page in (buyer, terminal, merchant, finance, foreign, guest):
            page.on("pageerror", lambda error: problems.append(str(error)))
            page.on("response", lambda reply: problems.append(f"{reply.status} {reply.url}") if reply.status >= 500 else None)
        login(buyer, fixture["email"])
        login(terminal, fixture["email"])
        login(merchant, "north@example.test")
        login(finance, "finance@example.test")
        login(foreign, fixture["otherEmail"])

        buyer.goto(BASE + "/?page=orders")
        buyer.get_by_role("link", name="申请或查看售后").and_(
            buyer.locator(f'a[href="/?page=after_sales&item={fixture["item"]}"]')
        ).click()
        expect(buyer.get_by_text("剩余可申请 2 件", exact=True)).to_be_visible()
        expect(buyer.get_by_label("数量及预计可退货款")).to_contain_text("1 件 · 预计 ¥100.00")
        apply(buyer, "其中一件申请退款", proof=photo)
        expect(buyer.get_by_text("等待商家审核", exact=True)).to_be_visible()
        proof_path = buyer.get_by_role("link", name="查看凭证 1").get_attribute("href")
        proof_url = BASE + proof_path
        for allowed in (buyer, merchant):
            payload = allowed.request.get(proof_url)
            assert payload.ok and payload.headers["content-type"] == "image/webp" and payload.body().startswith(b"RIFF")
        for blocked in (foreign, guest):
            assert blocked.request.get(proof_url).status == 404
        buyer.get_by_role("link", name="查看同商品的售后").click()
        expect(buyer.get_by_text("剩余可申请 1 件", exact=True)).to_be_visible()
        buyer.get_by_role("link", name="等待商家审核").click()
        buyer.get_by_role("button", name="撤销售后申请").click()
        expect(buyer.get_by_text("申请已撤销", exact=True)).to_be_visible()
        buyer.get_by_role("link", name="查看同商品的售后").click()
        expect(buyer.get_by_text("剩余可申请 2 件", exact=True)).to_be_visible()

        last_line = item_url + str(fixture["lastItem"])
        buyer.goto(last_line)
        terminal.goto(last_line)
        apply(buyer, "末件先提交")
        apply(terminal, "另一终端的过期申请")
        expect(terminal.get_by_text("当前可申请的数量不足。", exact=True)).to_be_visible()
        expect(terminal.get_by_text("剩余可申请 0 件", exact=True)).to_be_visible()
        terminal.get_by_role("link", name="等待商家审核").click()
        expect(terminal.get_by_text("申请原因 末件先提交", exact=True)).to_be_visible()

        buyer.goto(item_url + str(fixture["paidItem"]))
        apply(buyer, "只需原路退款", "refund_only")
        refund_url = buyer.url
        refund_id = refund_url.rsplit("=", 1)[-1]
        merchant.goto(BASE + "/?page=merchant")
        work = merchant.locator(f"#refund-{refund_id}")
        expect(work.get_by_text("仅退款", exact=True)).to_be_visible()
        work.get_by_label("审核备注").fill("原付款确认")
        work.get_by_role("button", name="同意仅退款").click()
        buyer.reload()
        expect(buyer.get_by_text("退款处理中", exact=True)).to_be_visible()
        expect(buyer.get_by_text("实付 ¥169.00")).to_be_visible()
        expect(buyer.get_by_text("待原路退回 ¥100.00。")).to_be_visible()
        finance.goto(BASE + f"/?page=platform&return_receipt={refund_id}")
        row = finance.locator(f"#return-receipt-{refund_id}")
        token = row.locator(".return-token").inner_text()
        assert token not in buyer.locator("body").inner_text()
        assert event(buyer, token, "return_refund", f"ok-{refund_id}", signed=False).status == 401
        pending = event(buyer, token, "return_refund_processing", f"pending-{refund_id}")
        assert pending.ok and pending.json()["status"] == "processing"
        buyer.reload()
        expect(buyer.get_by_text("渠道受理处理中")).to_be_visible()
        expect(buyer.get_by_text("退款处理中", exact=True)).to_be_visible()
        done = event(buyer, token, "return_refund", f"ok-{refund_id}")
        assert done.ok and done.json()["status"] == "refunded"
        assert event(buyer, token, "return_refund", f"ok-{refund_id}").json() == done.json()
        assert event(buyer, token, "return_refund_processing", f"late-{refund_id}").json()["status"] == "refunded"
        buyer.reload()
        expect(buyer.get_by_text("已到账 ¥100.00", exact=True)).to_be_visible()
        expect(buyer.get_by_text("原支付渠道确认到账")).to_be_visible()
        expect(buyer.get_by_text(f"退款回执 ok-{refund_id}", exact=True)).to_be_visible()
        assert buyer.evaluate("document.documentElement.scrollWidth === window.innerWidth")
        assert not problems, problems
        browser.close()


if __name__ == "__main__":
    check(json.loads(Path(sys.argv[2]).read_text(encoding="utf-8-sig")))
    print("After-sales browser passed: 390px, private evidence, cancel, conflict, finance and signed receipt.")
