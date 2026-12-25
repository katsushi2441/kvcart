#!/usr/bin/env python3
"""紙の本の商品ページの OGP（横長 1200×630）を作って、本番の exdirect/img/ に置く（2026-12-25 ユーザー指示「紙の本のOGPも横長にして」）。
表紙 <slug>_paper_cover.jpg（縦長）から <slug>_paper_ogp.jpg を作る。商品ページは、この名前の画像があれば OGP に使う（public/index.php の kv_product_og）。
価格・残り・版は入れない（変わる数を画像に焼き込まない）。
  /usr/bin/python3 kvcart/scripts/make_paperbook_ogp.py                      本番のフィードにある紙の本のうち、まだ作っていないもの全部
  … --products <paperbook_*/catalog/products.json>                          これから載せる本（upload_images.sh の最後で呼ぶ）
  … --only <slug,slug>   … --redo（作り直す）   … --go（本番に置く。無ければ作るだけ）
出力: kvcart/outputs/paperbook_ogp/"""
import argparse, base64, glob, html, io, json, os, re, subprocess, sys, tarfile, urllib.request
from pathlib import Path
from PIL import Image
from playwright.sync_api import sync_playwright

W = Path("/home/kojima/work")
OUT = W / "kvcart/outputs/paperbook_ogp"; OUT.mkdir(parents=True, exist_ok=True)
ap = argparse.ArgumentParser()
ap.add_argument("--products"); ap.add_argument("--only", default=""); ap.add_argument("--redo", action="store_true"); ap.add_argument("--go", action="store_true")
a = ap.parse_args()

def ua(u): return urllib.request.Request(u, headers={"User-Agent": "kvcart-tools"})

books = []   # (slug, 商品名)
if a.products:
    for p in json.loads(Path(a.products).read_text()):
        m = re.search(r"([a-z0-9-]+)_paper_cover\.jpg", p["image"])
        if m: books.append((m[1], p["name"]))
else:
    x = urllib.request.urlopen(ua("https://www.exdirect.net/google-shopping.xml"), timeout=120).read().decode()
    for it in re.findall(r"<item>.*?</item>", x, re.S):
        m = re.search(r"/img/([a-z0-9-]+)_paper_cover\.jpg", it)
        t = re.search(r"<(?:g:)?title>(.*?)</", it, re.S)
        if m and t: books.append((m[1], html.unescape(t[1].replace("<![CDATA[", "").replace("]]>", ""))))
if a.only: books = [b for b in books if b[0] in a.only.split(",")]
if not a.redo: books = [b for b in books if not (OUT / f"{b[0]}_paper_ogp.jpg").exists()]

def split(name):
    n = re.sub(r"(^|\s)エクスブリッジ(?=\s)", " ", re.sub(r"【[^】]*】", "", name)).strip()
    t, _, s = re.split(r"(紙の本\s*[（(]受注生産[）)])", n, maxsplit=1) if re.search(r"紙の本\s*[（(]受注生産", n) else (n, "", "")
    return re.sub(r"\s+", " ", t).strip(), re.sub(r"\s*A5判.*$", "", s).strip()

CSS = """*{box-sizing:border-box;margin:0;padding:0}html,body{width:1200px;height:630px;overflow:hidden}
body{font-family:"Noto Sans CJK JP","Noto Sans JP",sans-serif;color:#13233a;position:relative;background:linear-gradient(120deg,#eaf3fd 0%,#f7fbff 55%,#e6f4f1 100%)}
.left{position:absolute;left:60px;top:50px;width:700px;height:470px;display:flex;flex-direction:column}
.badge{align-self:flex-start;background:#0a7f76;color:#fff;font-size:30px;font-weight:900;border-radius:999px;padding:6px 26px;margin-bottom:26px}
.t{flex:1;min-height:0;display:flex;flex-direction:column;justify-content:center;overflow:hidden}
h1{font-weight:900;line-height:1.2;color:#0b4f9e;word-break:auto-phrase;text-wrap:balance}
.sub{margin-top:20px;font-weight:700;line-height:1.5;color:#334e68;word-break:auto-phrase;text-wrap:balance}
.foot{position:absolute;left:60px;bottom:38px;display:flex;align-items:center;gap:16px;font-size:24px;font-weight:700;color:#334e68}.foot img{height:44px}
.cover{position:absolute;right:62px;top:36px;height:558px;border-radius:6px;box-shadow:0 18px 40px rgba(11,60,120,.28)}"""
# 入りきる一番大きい字を選ぶ。単語の途中（カタカナ・漢字・英数字の続き）で折れる大きさは避け、どうしても無ければ折れが一番少ないもの
FIT = r"""()=>{const t=document.querySelector('.t'),h=document.querySelector('h1'),s=document.querySelector('.sub');
const K=c=>/[ァ-ヶー]/.test(c)?1:/[一-龠々]/.test(c)?2:/[A-Za-z0-9]/.test(c)?3:0;
const bad=()=>{let n=0,pc='',pt=null;const w=document.createTreeWalker(h,NodeFilter.SHOW_TEXT);while(w.nextNode()){const x=w.currentNode;for(let i=0;i<x.length;i++){const r=document.createRange();r.setStart(x,i);r.setEnd(x,i+1);const q=r.getClientRects();const c=x.data[i];if(!q.length||c===' '){pc=' ';continue}const y=q[q.length-1].top;if(pt!==null&&y-pt>10&&K(c)&&K(c)===K(pc))n++;pt=y;pc=c}}return n};
const set=f=>{h.style.fontSize=f+'px';s.style.fontSize=Math.max(24,Math.min(30,Math.round(f*.42)))+'px'};let best=0,bn=99;
for(let f=84;f>=46;f-=2){set(f);
 if(t.scrollHeight<=t.clientHeight&&h.scrollWidth<=h.clientWidth&&s.scrollWidth<=s.clientWidth&&h.getBoundingClientRect().height/(f*1.2)<=4.2){const n=bad();if(n<bn){bn=n;best=f}if(!n)break}}
if(best)set(best);return [best,bn]}"""
# 折ってはいけない言葉（英数字のつながり・かなをはさむ言葉）
def h1(t): return re.sub(r"([A-Za-z0-9][A-Za-z0-9.+@_-]*[A-Za-z0-9]|切り抜き|見守り|見張り|見回り)", r'<span style="white-space:nowrap">\1</span>', html.escape(t))
b64 = lambda b, m: f"data:{m};base64," + base64.b64encode(b).decode()
logo = b64((W / "exbridge_jp/images/logo.svg").read_bytes(), "image/svg+xml")
made, bad = [], []
with sync_playwright() as p:
    b = p.chromium.launch(); pg = b.new_page(viewport={"width": 1200, "height": 630})
    for slug, name in books:
        c = glob.glob(str(W / f"kvcart-sales/paperbook_*/img/{slug}_paper_cover.jpg")) + glob.glob(str(W / f"kmind-sales/print_pod/img/{slug}_paper_cover.jpg"))
        if not c: bad.append((slug, "表紙が無い")); continue
        t, s = split(name)
        pg.set_content(f'<!doctype html><html lang="ja"><meta charset="utf-8"><style>{CSS}</style><div class="left"><div class="badge">紙の本</div><div class="t"><h1>{h1(t)}</h1><div class="sub">{html.escape(s)}</div></div></div>'
                       f'<div class="foot"><img src="{logo}">小嶋 篤</div><img class="cover" src="{b64(Path(sorted(c, key=os.path.getmtime)[-1]).read_bytes(), "image/jpeg")}">')
        pg.evaluate("()=>Promise.all([...document.images].map(i=>i.decode()))")
        f, n = pg.evaluate(FIT)
        if not f: bad.append((slug, "字が入りきらない")); continue
        im = Image.open(io.BytesIO(pg.screenshot())).convert("RGB")
        im.save(OUT / f"{slug}_paper_ogp.jpg", quality=90, optimize=True); made.append(slug); print(slug, f, "★折れ" + str(n) if n else "", t, "／", s)
    b.close()
print("作った", len(made), "・作れなかった", bad)
if a.go:
    # --only / --products のときはその本だけ、指定が無ければ手元にある全部を置く（同じ中身の上書き）
    names = [f"{s}_paper_ogp.jpg" for s in made] if (a.only or a.products) else sorted(x.name for x in OUT.glob("*_paper_ogp.jpg"))
    if names:
        e = os.environ; buf = io.BytesIO()
        with tarfile.open(fileobj=buf, mode="w") as tf:
            for n in names: tf.add(OUT / n, n)
        r = subprocess.run(["sshpass", "-e", "ssh", "-o", "StrictHostKeyChecking=no", "-o", "LogLevel=ERROR", "-p", e["HETEML_SSH_PORT"], f'{e["HETEML_SSH_USER"]}@{e["HETEML_SSH_HOST"]}',
                            "cd /home/users/1/exbridge/web/exbridge_jp/exdirect/img && tar -xf - && ls *_paper_ogp.jpg | wc -l"],
                           input=buf.getvalue(), env={**e, "SSHPASS": e["HETEML_SSH_PASS"]}, capture_output=True)
        print("置いた", len(names), "・本番にある横長", r.stdout.decode().strip(), r.stderr.decode()[-300:]); sys.exit(r.returncode or bool(bad))
sys.exit(1 if bad else 0)
