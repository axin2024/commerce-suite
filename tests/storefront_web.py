"""Verify storefront release and image permissions against a freshly seeded local demo."""

import os
import re
from pathlib import Path
from uuid import uuid4

from playwright.sync_api import expect, sync_playwright

from web_support import BASE


IMAGES = Path(__file__).resolve().parents[1] / "public" / "images"
MANAGE = "/?page=storefront_manage"
PLATFORM = "/?page=platform"
PRODUCTS = "/?page=merchant#products"


def login(page, role):
    page.goto(BASE + "/?page=account")
    form = page.locator("form").filter(has=page.get_by_role("button", name="登录", exact=True))
    form.get_by_label("邮箱").fill(f"{role}@example.test")
    form.get_by_label("密码").fill("CommerceDemo-2026")
    form.get_by_role("button", name="登录", exact=True).click()
    page.goto(BASE + "/?page=account")
    expect(page.get_by_role("heading", name=f"{role}@example.test")).to_be_visible()


def media_status(page, media_id, preview=False):
    return page.request.get(f"{BASE}/?page=store_media&media={media_id}" + ("&preview=1" if preview else ""))


def upload(page, name, alt):
    page.get_by_label("图片（2 MiB 内）").set_input_files(IMAGES / name)
    page.get_by_label("替代文字").fill(alt)
    page.get_by_role("button", name="上传到素材库").click()
    option = page.get_by_label("封面图片").get_by_role("option", name=alt, exact=False)
    return option.get_attribute("value")


def create_sku(page, sku, family, color, stock, gallery):
    page.goto(BASE + PRODUCTS)
    editor = page.locator("#products details").filter(has=page.get_by_text("新增商品", exact=True)).first
    editor.get_by_text("新增商品", exact=True).click()
    editor.get_by_label("SKU", exact=True).fill(sku)
    editor.get_by_label("主仓初始在库").fill(str(stock))
    editor.get_by_label("名称", exact=True).fill(f"V4 样例 {color}")
    editor.get_by_label("系列").fill(family)
    editor.get_by_label("颜色").fill(color)
    editor.get_by_label("售价（元）", exact=True).fill("80.00")
    editor.get_by_label("分类").select_option(label="箱包")
    editor.get_by_text("规格图片", exact=True).click()
    for index, media_id in enumerate(gallery, start=1):
        editor.locator('select[name="gallery[]"]').nth(index - 1).select_option(media_id)
    editor.get_by_role("button", name="提交发布审核").click()
    expect(page.get_by_role("status").filter(has_text="操作已保存")).to_be_visible()


def approve_sku(page, sku):
    page.goto(BASE + PLATFORM)
    row = page.locator("#catalog-review .record").filter(has_text=sku)
    row.locator('button[name="decision"][value="approve"]').click()
    expect(page.get_by_role("status").filter(has_text="操作已保存")).to_be_visible()


def mobile_checkout(merchant, pond, buyer):
    def main_warehouse_balance():
        merchant.goto(BASE + PRODUCTS)
        merchant.reload()
        inventory = merchant.locator("details.inventory").filter(has_text="NORTH-01")
        if inventory.get_attribute("open") is None:
            inventory.locator(":scope > summary").click()
        warehouse = inventory.locator("label").filter(has_text=re.compile(r"^\s*主仓\s*·"))
        balance = re.search(r"在库\s+(\d+)\s+·\s+预占\s+(\d+)\s+·\s+可售\s+(\d+)", warehouse.inner_text())
        assert balance, "Main warehouse displays on-hand, reserved and available units"
        return tuple(map(int, balance.groups()))

    merchant.goto(BASE + "/?page=merchant#freight")
    merchant.get_by_label("基础运费（元）").fill("10.00")
    merchant.get_by_role("button", name="发布运费规则").click()
    expect(merchant.get_by_role("status").filter(has_text="操作已保存")).to_be_visible()

    login(buyer, "buyer")
    buyer.goto(BASE + "/")
    buyer.get_by_role("button", name="领券", exact=True).click()
    buyer.goto(BASE + "/#catalog")
    catalog = buyer.locator("#catalog")
    catalog.get_by_text("更多筛选").click()
    catalog.locator('select[name="shop"]').select_option(label="池畔工房")
    catalog.locator('select[name="pickup_location"]').select_option(label="池畔工房 · 池畔工房集市店")
    catalog.get_by_role("button", name="搜索").click()
    expect(catalog.get_by_role("link", name="山形帆布托特包")).to_have_count(0)
    catalog.get_by_role("link", name="湖蓝陶瓷早餐杯").click()
    buyer.get_by_role("button", name="加入购物车").click()
    buyer.goto(BASE + "/?q=NORTH-01#catalog")
    catalog.get_by_role("link", name="山形帆布托特包").click()
    buyer.get_by_role("button", name="加入购物车").click()
    buyer.goto(BASE + "/?page=cart#checkout")

    buyer.locator('select[name="channel"]').select_option("mixed")
    buyer.get_by_label("收件人姓名").fill("移动端收件人")
    buyer.get_by_label("收件地区").select_option("31")
    buyer.get_by_label("配送详细地址").fill("混合履约移动端测试地址")
    buyer.get_by_label("湖蓝陶瓷早餐杯 · POND-01").select_option("store")
    buyer.get_by_label("池畔工房自提门店").select_option(index=1)
    buyer.locator('select[name="coupon"]').select_option(label="跨店满 200 减 20")
    buyer.get_by_role("button", name="计算费用").click()
    phone = buyer.get_by_label("配送联系电话")
    expect(phone).to_have_attribute("aria-invalid", "true")
    expect(phone).to_be_focused()
    expect(buyer.locator('select[name="channel"]')).to_have_value("mixed")
    expect(buyer.get_by_label("配送详细地址")).to_have_value("混合履约移动端测试地址")
    phone.fill("13812345678")
    buyer.get_by_role("button", name="计算费用").click()
    costs = buyer.locator(".shop-cost")
    expect(costs.filter(has_text="北仓选物 · 配送")).to_contain_text("¥118.00")
    expect(costs.filter(has_text="北仓选物 · 配送")).to_contain_text("配送地址 上海市 混合履约移动端测试地址")
    expect(costs.filter(has_text="池畔工房 · 自提")).to_contain_text("¥72.00")
    expect(costs.filter(has_text="池畔工房 · 自提")).to_contain_text("营业时间 周一至周日 10:00–20:00")
    expect(buyer.locator("dd.checkout-total")).to_have_text("¥190.00")
    allocation = buyer.get_by_role("region", name="逐件优惠与实付")
    expect(allocation.get_by_role("row").filter(has_text="POND-01")).to_contain_text("¥8.00")
    expect(allocation.get_by_role("row").filter(has_text="NORTH-01")).to_contain_text("¥12.00")
    assert buyer.evaluate("document.documentElement.scrollWidth === innerWidth")

    def accept_pickup(enabled):
        pond.goto(BASE + "/?page=merchant#pickup")
        edit = pond.locator("#pickup details").filter(has_text="池畔工房集市店")
        edit.locator("summary").click()
        edit.get_by_label("接受新自提订单").set_checked(enabled)
        edit.get_by_role("button", name="保存门店").click()
        expect(pond.get_by_role("status").filter(has_text="操作已保存")).to_be_visible()

    location = buyer.get_by_label("池畔工房自提门店").input_value()
    accept_pickup(False)
    buyer.get_by_role("button", name="确认订单", exact=True).click()
    expect(buyer.get_by_role("alert")).to_contain_text("请重新选择")
    expect(buyer.get_by_label("池畔工房自提门店")).to_have_attribute("aria-invalid", "true")
    expect(buyer.get_by_label("配送详细地址")).to_have_value("混合履约移动端测试地址")
    expect(buyer.get_by_label("湖蓝陶瓷早餐杯 · POND-01")).to_have_value("store")
    expect(buyer.locator("dd.checkout-total")).to_have_count(0)
    accept_pickup(True)
    buyer.reload()
    buyer.get_by_label("池畔工房自提门店").select_option(location)
    buyer.get_by_role("button", name="计算费用").click()
    expect(buyer.locator("dd.checkout-total")).to_have_text("¥190.00")
    on_hand, reserved, available = main_warehouse_balance()
    buyer.get_by_role("button", name="确认订单", exact=True).click()

    order = buyer.locator("article.order").filter(has_text="混合履约移动端测试地址")
    expect(order.locator(".amount")).to_have_text("¥190.00")
    expect(order.locator(".suborder")).to_have_count(2)
    expect(order.locator(".suborder").filter(has_text="北仓选物")).to_contain_text("配送地址 上海市 混合履约移动端测试地址")
    expect(order.locator(".suborder").filter(has_text="池畔工房")).to_contain_text("池畔工房集市店")
    expect(order.locator(".suborder").filter(has_text="池畔工房")).to_contain_text("营业时间 周一至周日 10:00–20:00")
    countdown = order.locator("[data-payment-countdown]")
    expect(countdown).to_contain_text("付款剩余")
    expect(countdown).not_to_have_text(countdown.inner_text(), timeout=4000)
    expect(order.locator("time[datetime]")).to_have_attribute("datetime", re.compile(r"T\d{2}:\d{2}:\d{2}Z$"))

    assert main_warehouse_balance() == (on_hand, reserved + 1, available - 1)
    expect(order.get_by_role("button", name="模拟支付")).to_have_count(1)
    order.get_by_role("button", name="模拟支付").click()
    expect(order.get_by_role("heading", level=2)).to_contain_text("已付款")
    expect(order.locator("[data-payment-countdown]")).to_have_count(0)
    expect(buyer.get_by_role("region", name="物流配送")).to_contain_text("北仓选物")
    expect(buyer.get_by_role("region", name="门店自提")).to_contain_text("池畔工房")


def check():
    unique = uuid4().hex[:8]
    slug = f"north-{unique}"
    store_url = BASE + "/s/" + slug
    family = f"V4 帆布包 {unique}"
    skus = [f"V4-{unique}-A", f"V4-{unique}-B"]
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("COMMERCE_BROWSER_CHANNEL", "chrome"))
        merchant = browser.new_page()
        reviewer = browser.new_page()
        other = browser.new_page()
        public = browser.new_page(viewport={"width": 390, "height": 844})
        login(merchant, "north")
        login(reviewer, "admin")
        login(other, "pond")

        merchant.goto(BASE + "/?page=merchant")
        merchant.get_by_role("link", name="店面与素材").click()
        assets = [upload(merchant, f"north-0{index}-360.webp", f"{unique} 样例图片 {index}") for index in range(1, 4)]
        assert media_status(merchant, assets[0], True).ok
        assert media_status(other, assets[0], True).status == 404
        assert media_status(public, assets[0]).status == 404
        assert media_status(public, assets[0], True).status == 404

        create_sku(merchant, skus[0], family, "砖红", 3, [assets[1], assets[0]])
        create_sku(merchant, skus[1], family, "青蓝", 7, [assets[2]])
        assert media_status(public, assets[1]).status == 404
        approve_sku(reviewer, skus[0])
        approve_sku(reviewer, skus[1])

        merchant.goto(BASE + MANAGE)
        merchant.get_by_label("店面标题").fill("北仓 V4 店面")
        merchant.get_by_label("店面短地址").fill(slug)
        merchant.get_by_label("封面图片").select_option(assets[0])
        merchant.get_by_label("店面介绍").fill("北仓本周试样与现货目录。")
        section = merchant.get_by_role("group", name="分组 1", exact=True)
        section.get_by_label("分组名").fill("本周推荐")
        section.get_by_label("分组商品").select_option(label=f"{skus[0]} · V4 样例 砖红")
        merchant.get_by_role("button", name="保存新草稿").click()
        merchant.get_by_role("link", name="预览该版本").click()
        expect(merchant.get_by_role("heading", name="本周推荐")).to_be_visible()
        assert public.goto(store_url).status == 404
        merchant.get_by_role("link", name="返回编辑").click()
        merchant.get_by_role("button", name="提交版本审核").click()

        reviewer.goto(BASE + PLATFORM)
        approval = reviewer.locator("#storefront-review .record").filter(has_text=slug)
        expect(approval.get_by_role("img")).to_be_visible()
        approval.get_by_role("button", name="审核并发布").click()
        expect(reviewer.get_by_role("status").filter(has_text="操作已保存")).to_be_visible()

        assert public.goto(store_url).status == 200
        expect(public.get_by_role("heading", name="北仓 V4 店面")).to_be_visible()
        expect(public.get_by_role("heading", name="本周推荐")).to_be_visible()
        cover = media_status(public, assets[0])
        assert cover.headers["content-type"] == "image/webp"
        assert cover.body() == (IMAGES / "north-01-360.webp").read_bytes()
        assert public.evaluate("document.documentElement.scrollWidth === innerWidth")
        catalog = public.locator("#store-catalog")
        catalog.get_by_text("更多筛选").click()
        catalog.get_by_label("最高价格（元）").fill("80.00")
        catalog.get_by_label("仅看现货").check()
        catalog.get_by_role("button", name="搜索").click()
        expect(catalog.get_by_role("link", name="V4 样例 砖红")).to_be_visible()
        catalog.get_by_role("link", name="V4 样例 砖红").click()
        expect(public.locator(".product-detail-media img")).to_have_attribute("src", f"/?page=store_media&media={assets[1]}")
        expect(public.locator(".product-price")).to_contain_text("可售 3 件")
        public.get_by_role("group", name="选择规格").get_by_role("link", name=skus[1], exact=False).click()
        expect(public.locator(".product-detail-media img")).to_have_attribute("src", f"/?page=store_media&media={assets[2]}")
        expect(public.locator(".product-price")).to_contain_text("可售 7 件")
        expect(public.get_by_role("link", name="北仓 V4 店面")).to_have_attribute("href", "/s/" + slug)
        assert public.evaluate("document.documentElement.scrollWidth === innerWidth")
        mobile_checkout(merchant, other, public)
        browser.close()


if __name__ == "__main__":
    check()
    print("Storefront browser: release, permissions, mobile filters, SKU galleries and 190 CNY mixed checkout passed.")
