import re

from web_support import Session, extract, forms


account = "/?page=account"
email = "web-favorites@example.test"
password = "CommerceDemo-2026"
buyer = Session()
buyer.submit(account, "register", email=email, password=password)
page = buyer.load("/?q=V6-FAV-WEB")
product = extract(forms(page, "favorite_save")[0], "product")
detail = f"/?page=product&product={product}"
saved = buyer.submit(detail, "favorite_save", product=product)
assert "已收藏商品" in saved and "V6-FAV-WEB" in saved
grouped = buyer.submit(account, "favorite_group_create", name="卧室")
move_form = forms(grouped, "favorite_move")[0]
favorite = extract(move_form, "favorite")
group = re.search(r'<option value="(\d+)"[^>]*>卧室</option>', move_form)[1]
buyer.submit(account, "favorite_move", favorite=favorite, group=group)

other_device = Session()
other_device.submit(account, "login", email=email, password=password)
on_device = other_device.load(account)
bedroom = on_device.split(f'id="favorite-group-{group}"', 1)[1].split("</section>", 1)[0]
assert f'href="/?page=product&amp;product={product}"' in bedroom and "V6-FAV-WEB" in bedroom
assert "白色测试盖毯" in other_device.load(detail)

cart = other_device.submit(detail, "cart", product=product, quantity=1)
line = next(form for form in forms(cart, "cart") if extract(form, "product") == product)
other_device.submit("/?page=cart", "cart", product=product, revision=extract(line, "revision"), favorite=1)
assert "购物车为空" in other_device.load("/?page=cart")
after_move = other_device.load(account)
assert len(forms(after_move, "favorite_move")) == 1 and "V6-FAV-WEB" in after_move

page = other_device.load("/?q=V6-FAV-STORE")
variant = extract(forms(page, "favorite_save")[0], "product")
from_list = other_device.submit("/?q=V6-FAV-STORE", "favorite_save", product=variant)
assert len(forms(from_list, "favorite_move")) == 1 and "V6-FAV-STORE" in from_list
assert re.search(rf'<option value="{group}" selected>卧室</option>', from_list)
print("Delivery-only favorite, cross-session group link, list favorite and cart move verified over HTTP.")
