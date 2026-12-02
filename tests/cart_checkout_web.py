import re

from web_support import Session, delivery_fields, extract, forms


account = "/?page=account"
cart_page = "/?page=cart"
email = "cart-merge-web@example.test"
password = "CommerceDemo-2026"
buyer = Session()
buyer.submit(account, "register", email=email, password=password)


def product_code(code):
    return re.search(r'href="/\?page=product&amp;product=(\d+)"', buyer.load(f"/?q={code}"))[1]


def product_page(product):
    return f"/?page=product&product={product}"


def line_form(html, product, preference):
    return next(form for form in forms(html, "cart") if extract(form, "product") == product
                and f'<option value="{preference}" selected>' in form)


shared = product_code("D01-SHARED")
other = product_code("POND-02")
buyer.submit(product_page(shared), "cart", product=shared, quantity=3, preference="web")
buyer.submit(account, "logout")
buyer.submit(product_page(shared), "cart", product=shared, quantity=3, preference="web")
guest = buyer.submit(product_page(shared), "cart", product=shared, quantity=1, preference="store")
assert len(forms(guest, "cart")) == 2
guest = buyer.submit(cart_page, "cart", product=shared, quantity=1, preference="store", old_preference="store")
assert 'value="1" checked' not in line_form(guest, shared, "store")

merged = buyer.submit(account, "login", email=email, password=password)
assert "游客购物车已合并" in merged
assert "需求 6 件，当前最多可购 5 件" in merged
assert len(forms(merged, "cart")) == 2
assert 'value="1" checked' not in line_form(merged, shared, "store")
assert 'name="quantity" value="6"' in line_form(merged, shared, "web")
first_quote = buyer.submit(cart_page, "quote", channel="web", **delivery_fields("样例验收路 5 号"))
assert "最多可购 5 件" in first_quote and not forms(first_quote, "place")
assert "还没有订单" in buyer.load("/?page=orders")

revision = extract(line_form(first_quote, shared, "web"), "revision")
buyer.submit(cart_page, "cart", product=shared, quantity=2, selected=1, preference="web", revision=revision)
with_three = buyer.submit(product_page(other), "cart", product=other, quantity=1)
assert len(forms(with_three, "cart")) == 3
assert "已选 3 件 · 2 家店铺" in with_three
quoted = buyer.submit(cart_page, "quote", channel="web", **delivery_fields("样例验收路 5 号"))
allocations = quoted.split('aria-label="逐件优惠与实付"', 1)[1].split("</table>", 1)[0]
assert allocations.count('scope="row"') == 2
assert "D01-SHARED × 2" in allocations and "POND-02 × 1" in allocations
place = forms(quoted, "place")[0]
ordered = buyer.submit(cart_page, "place", token=extract(place, "token"))
assert re.search(r"订单 #\d+ 已创建", ordered) and "POND-02" in ordered and "D01-SHARED" in ordered
remaining = buyer.load(cart_page)
assert len(forms(remaining, "cart")) == 1 and line_form(remaining, shared, "store")
print("Guest merge keeps demand and selection, rejects overstock, and places only the chosen cross-shop lines over HTTP.")
