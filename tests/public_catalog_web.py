from html import unescape
import re

from web_support import Session


def link(page, relation):
    return unescape(re.search(r'rel="' + relation + r'" href="([^"]+)"', page)[1])


session = Session()
first = session.load("/?q=V6-PAGE&sort=price-asc")
assert first.count('id="catalog-family-') == 24
second_url = link(first, "next")
second = session.load(second_url)
assert second.count('id="catalog-family-') == 24
assert set(re.findall(r'id="(catalog-family-[^"]+)"', first)).isdisjoint(
    re.findall(r'id="(catalog-family-[^"]+)"', second)
)
restored = session.load(link(second, "prev"))
assert re.findall(r'id="(catalog-family-[^"]+)"', first) == re.findall(r'id="(catalog-family-[^"]+)"', restored)
assert "当前没有符合条件的商品" in session.load("/?q=V6-PAGE&color=%E7%99%BD&size=L")
print("Public catalog and page links verified over HTTP.")
