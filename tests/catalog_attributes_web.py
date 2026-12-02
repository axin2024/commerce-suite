from html import unescape
import os
import re
import sys
from urllib.parse import urlencode

from web_support import BASE, Session, extract, forms


admin, merchant, buyer, guest = (Session() for _ in range(4))
admin.login("admin")
merchant.login("north")
buyer.login("catalog-snapshot")
platform = "/?page=platform"
workbench = "/?page=merchant"
admin.submit(platform, "catalog_category", name="家纺")
markup = admin.load(platform)
category = re.search(r'<option value="(\d+)"[^>]*>家纺</option>', markup)[1]
template = platform + "&template_category=" + category
assert "主要材质" in admin.load(template)
definitions = [
    {"key": "length", "label": "长度", "type": "length", "unit": "cm", "required": "1", "search": "1", "compare": "1"},
    {"key": "width", "label": "宽度", "type": "length", "unit": "cm", "required": "1", "compare": "1"},
    {"key": "composition", "label": "成分比例", "type": "composition", "required": "1"},
    {"key": "material", "label": "主要材质", "type": "enum", "options": "棉，麻", "search": "1"},
    {"key": "care", "label": "洗护说明", "type": "text", "required": "1", "compare": "1"},
]
payload = {f"fields[{index}][{key}]": value for index, row in enumerate(definitions) for key, value in row.items()}
preview = admin.submit(template, "catalog_template_preview", category=category, base="0", **payload)
assert "受影响在售规格 0 个" in preview
publish = forms(preview, "catalog_template_publish")[0]
draft = extract(publish, "draft")
assert "类目模板 v1 已发布" in admin.submit(template, "catalog_template_publish", category=category, draft=draft)
assert "无权" in merchant.submit(workbench, "catalog_template_publish", category=category, draft=draft)


def create(sku, color, size, defaults=None, overrides=None):
    prefix = f"attributes[{category}]"
    request = {f"{prefix}[template]": draft}
    for group, data in (("defaults", defaults or {}), ("overrides", overrides or {})):
        request.update({f"{prefix}[{group}][{key}]": value for key, value in data.items()})
    return merchant.submit(
        workbench, "sku_submit", product="0", revision="0", sku=sku, price="129.00", stock="5", category=category,
        name="V6-WEB-ATTR 双层盖毯", family="V6-WEB-ATTR 双层盖毯", color=color, size=size, delivery="1", **request,
    )


def approve(sku):
    markup = admin.load(platform)
    start = markup.index(" · " + sku + " · ")
    approval = forms(markup[start:], "sku_review")[0]
    release = extract(approval, "release")
    assert "操作已保存" in admin.submit(platform, "sku_review", release=release, decision="approve")


defaults = {"length": "150", "width": "200", "composition": "棉:80, 麻:20", "material": "棉", "care": "低温水洗"}
invalid = create("V6-WEB-ATTR-S", "象牙白", "小号", {**defaults, "composition": "棉:80, 麻:30"})
assert "合计须为 100%" in invalid and 'value="V6-WEB-ATTR-S"' in invalid
assert re.search(r'\[defaults\]\[composition\]"[^>]*aria-invalid="true"', invalid)
assert "操作已保存" in create("V6-WEB-ATTR-S", "象牙白", "小号", defaults)
approve("V6-WEB-ATTR-S")
assert "操作已保存" in create("V6-WEB-ATTR-L", "深灰", "大号", overrides={"length": "180", "width": "220", "material": "麻"})
approve("V6-WEB-ATTR-L")

listing = "/?" + urlencode({"q": "V6-WEB-ATTR", "category": category})
small_markup = guest.load(listing + "&" + urlencode({"size[]": "小号"}))
small_url = unescape(re.search(r'class="product-link" href="([^"]+)"', small_markup)[1])
small_details = guest.load(small_url)
assert "150 cm" in small_details and "200 cm" in small_details and "低温水洗" in small_details
large_links = re.findall(r'<a href="([^"]+)"[^>]*>深灰 · 大号 · V6-WEB-ATTR-L</a>', small_details)
large_details = guest.load(unescape(large_links[0]))
assert "180 cm" in large_details and "220 cm" in large_details and "低温水洗" in large_details
assert "150 cm" not in large_details
zero = guest.load(listing + "&" + urlencode({"size[]": "大号", "color[]": "象牙白"}))
assert "共 0 款商品" in zero
remove_color = unescape(re.search(r'href="([^"]+)">移除 颜色 象牙白</a>', zero)[1])
restored = guest.load(remove_color)
assert "共 1 款商品" in restored and "麻（1）" in restored and "棉（1）" not in restored
assert "共 0 款商品" in guest.load(listing + "&" + urlencode({"attrs[material][]": "棉", "size[]": "大号"}))
assert "共 1 款商品" in guest.load(listing + "&" + urlencode({"attribute_input[length]": "180"}))
history = buyer.load("/?page=orders")
assert "下单时的商品参数" in history and "150 cm" in history and "1.5 m" not in history

print("Template preview, attribute validation, SKU changes and facet removal passed over HTTP.")

if "--browser" in sys.argv[2:]:
    from playwright.sync_api import expect, sync_playwright
    from storefront_web import login

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel=os.getenv("COMMERCE_BROWSER_CHANNEL", "chrome"))
        desk = browser.new_page()
        desk.set_default_timeout(8000)
        login(desk, "north")
        desk.goto(BASE + workbench)
        editor = desk.locator("#products > details").filter(has=desk.get_by_text("新增商品", exact=True))
        editor.locator(":scope > summary").click()
        picker = editor.locator('select[name="category"]')
        fields = editor.get_by_role("group", name="家纺参数 · v1")
        expect(fields).to_be_hidden()
        picker.select_option(category)
        expect(fields.get_by_label("长度（cm） · 此规格覆盖")).to_be_visible()
        picker.select_option("")
        expect(fields).to_be_hidden()

        mobile = browser.new_page(viewport={"width": 390, "height": 844})
        mobile.goto(BASE + small_url)
        parameters = mobile.get_by_role("region", name="商品参数和尺寸")
        expect(parameters).to_contain_text("150 cm")
        mobile.get_by_role("link", name="深灰 · 大号 · V6-WEB-ATTR-L").click()
        expect(parameters).to_contain_text("180 cm")
        expect(parameters).to_contain_text("220 cm")
        mobile.goto(BASE + listing + "&" + urlencode({"size[]": "大号", "color[]": "象牙白"}))
        expect(mobile.get_by_text("共 0 款商品", exact=False)).to_be_visible()
        mobile.get_by_role("link", name="移除 颜色 象牙白").click()
        expect(mobile.get_by_text("共 1 款商品", exact=False)).to_be_visible()
        browser.close()
    print("Desktop attribute editor and mobile SKU changes and filters passed in Chromium.")
