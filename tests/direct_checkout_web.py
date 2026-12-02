import re

from web_support import Session, extract, forms


buyer = Session()
home = buyer.load("/?q=NORTH-01")
product = re.search(r'href="/\?page=product&amp;product=(\d+)"', home)[1]
other = re.search(r'href="/\?page=product&amp;product=(\d+)"', buyer.load("/?q=POND-01"))[1]
buyer.submit(f"/?page=product&product={other}", "cart", product=other, quantity=1)
intent = buyer.submit(f"/?page=product&product={product}", "cart", product=product, quantity=1, direct=1)
assert "确认购买" not in intent

checkout = buyer.submit("/?page=account", "login", email="buyer@example.test", password="CommerceDemo-2026")
draft = extract(forms(checkout, "direct_quote")[0], "draft")
route = "/?page=direct_checkout&draft=" + draft
assert "NORTH-01" in checkout

quoted = buyer.submit(route, "direct_quote", draft=draft, channel="web", destination="上海市徐汇区测试路 1 号")
token = extract(forms(quoted, "direct_place")[0], "token")
csrf = extract(forms(quoted, "direct_place")[0], "csrf")
ordered = buyer.submit(route, "direct_place", csrf=csrf, draft=draft, token=token)
order = re.search(r'订单 #(\d+) 已创建', ordered)[1]
replayed = buyer.submit(route, "direct_place", csrf=csrf, draft=draft, token=token)
assert re.search(r'订单 #(\d+) 已创建', replayed)[1] == order

cart = buyer.load("/?page=cart")
assert "POND-01" in cart and "NORTH-01" not in cart
print("Guest intent, direct quote, idempotent order and independent cart verified over HTTP.")
