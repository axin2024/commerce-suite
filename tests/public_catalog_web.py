from html import unescape
import re

from web_support import Session


def link(page, relation):
    return unescape(re.search(r'rel="' + relation + r'" href="([^"]+)"', page)[1])


session = Session()
first = session.load("/?q=V6-PAGE&sort=price-asc")
assert first.count('id="catalog-family-') == 24
assert "共 120 款商品" in first
second_url = link(first, "next")
second = session.load(second_url)
assert second.count('id="catalog-family-') == 24
assert "共 120 款商品" in second
assert set(re.findall(r'id="(catalog-family-[^"]+)"', first)).isdisjoint(
    re.findall(r'id="(catalog-family-[^"]+)"', second)
)
restored = session.load(link(second, "prev"))
assert re.findall(r'id="(catalog-family-[^"]+)"', first) == re.findall(r'id="(catalog-family-[^"]+)"', restored)
empty = session.load("/?q=V6-PAGE&color=%E7%99%BD&size=L")
assert "当前没有符合条件的商品" in empty and "共 0 款商品" in empty
remove_color = unescape(re.search(r'href="([^"]+)">移除 颜色 白</a>', empty)[1])
assert "共 118 款商品" in session.load(remove_color)
print("Public catalog and page links verified over HTTP.")
