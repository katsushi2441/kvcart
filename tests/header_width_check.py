"""ヘッダーのボタンが折り返さず・はみ出さず、検索欄の幅が残っているかを実測する。
使い方: python3 tests/header_width_check.py [URL]"""
import sys
from playwright.sync_api import sync_playwright
url = sys.argv[1] if len(sys.argv) > 1 else "https://www.exdirect.net/"
with sync_playwright() as pw:
    b = pw.chromium.launch(headless=True)
    for w in (1440, 1100, 820, 390, 360):
        pg = b.new_page(viewport={"width": w, "height": 900}); pg.goto(url, wait_until="domcontentloaded")
        r = pg.evaluate("""() => { const h=document.querySelector('header.site'); const bs=[...h.querySelectorAll('a.btn')].map(a=>{const r=a.getBoundingClientRect();return [a.textContent, Math.round(r.width), Math.round(r.height), Math.round(r.top)]});
          const i=h.querySelector('input[name=q]').getBoundingClientRect();
          return {headerH: Math.round(h.getBoundingClientRect().height), search: Math.round(i.width), over: document.documentElement.scrollWidth - innerWidth, btns: bs}; }""")
        print(w, r)
        pg.screenshot(path=f"/home/kojima/work/kvcart/outputs/header-{w}.png", clip={"x": 0, "y": 0, "width": w, "height": 220})
    b.close()
