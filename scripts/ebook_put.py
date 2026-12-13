#!/usr/bin/env python3
"""電子書籍の中身を、kvcart の kv_data/books/<slug>/ に置く形に整える（kv_ebook.php が読んで出す・2026-12-13）。

  cd /home/kojima/work/kvcart
  # 手元（public/kv_data/books/<slug>/）へ
  /usr/bin/python3 scripts/ebook_put.py --slug ai-kiban --local
  # 試験の写し（outputs/docs_test/books/<slug>/）へ
  /usr/bin/python3 scripts/ebook_put.py --slug ai-kiban --dest outputs/docs_test/books
  # 本番（heteml /web/exbridge_jp/exdirect/kv_data/books/<slug>/）へ。--go が無ければ置くものを並べるだけ
  cd /home/kojima/work && set -a; . aixec/.env; set +a
  /usr/bin/python3 kvcart/scripts/ebook_put.py --slug ai-kiban --ftp [--go]

元は kbook-ai-kiban の scripts/build_html.py が作る outputs/index.html と outputs/images/（--src で変えられる）。
  - 本文は <main>…</main> だけを取り、<head> の <style> を先頭に付ける。<main> の外（exbridge.jp のロゴのリンク・
    「原稿（確認用）」のフッター）は入れない。<head> の og:url（ログイン無しで読める下書きのページ）も入れない。
  - 画像は本文が使っている images/<名前> だけを写す（kv_ebook.php が /book/<slug>/img/<名前>?t=… に書き換えて出す）。
  - 本文に残ってはいけないもの（script・iframe・form・on〜= の属性・javascript:・外のサーバーの画像・下書きのページへのリンク）が
    あれば止める。外へのリンク（http…）は並べて知らせる（kv_ebook.php のページは Referrer-Policy: no-referrer なので、
    リンク先に注文の合言葉は渡らない）。
kv_data/books/ は公開リポジトリに入れない（.gitignore）。
"""
import argparse, ftplib, hashlib, html, io, os, re, shutil, sys
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
FTP_ROOT = "/web/exbridge_jp/exdirect/kv_data/books"
FILE_RE = re.compile(r"^[A-Za-z0-9_-][A-Za-z0-9._-]{0,99}$")
SLUG_RE = re.compile(r"^[a-z0-9][a-z0-9-]{0,59}$")

ap = argparse.ArgumentParser()
ap.add_argument("--slug", required=True)
ap.add_argument("--src", default="/home/kojima/work/kbook-ai-kiban/outputs", help="index.html と images/ がある場所")
g = ap.add_mutually_exclusive_group(required=True)
g.add_argument("--local", action="store_true", help="public/kv_data/books/<slug>/ へ")
g.add_argument("--dest", help="この下の <slug>/ へ（試験の写しなど）")
g.add_argument("--ftp", action="store_true", help="本番の kv_data/books/<slug>/ へ（--go が無ければ並べるだけ）")
ap.add_argument("--go", action="store_true", help="--ftp で本当に置く")
ap.add_argument("--leak", action="append", default=[], help="本文に残ってはいけない文字列（下書きの公開フォルダ名など）。.publish_dir は自動で入る")
a = ap.parse_args()

if not SLUG_RE.match(a.slug):
    sys.exit("slug は英小文字・数字・ハイフンで（先頭は英数字・60字まで）")
src = Path(a.src)
page = (src / "index.html").read_text(encoding="utf-8")

# 下書きをログイン無しで読める公開フォルダ名（kbook-ai-kiban/.publish_dir）。本文に出てきたら止める
leaks = list(a.leak)
pd = src.parent / ".publish_dir"
if pd.exists() and pd.read_text().strip():
    leaks.append(pd.read_text().strip())

m_style = re.search(r"<style>(.*?)</style>", page, re.S)
m_main = re.search(r"<main\b[^>]*>.*?</main>", page, re.S)
if not m_main:
    sys.exit("index.html に <main> が見つからない")
main = m_main.group(0)
css = m_style.group(1) if m_style else ""

errors, notes = [], []
for pat, what in [(r"<script\b", "script"), (r"<iframe\b", "iframe"), (r"<form\b", "form"), (r"<object\b|<embed\b", "object/embed"),
                  (r"<link\b", "link 要素"), (r"<meta\b", "meta 要素"), (r"\son[a-z]+\s*=", "on〜= の属性"), (r"javascript:", "javascript:")]:
    n = len(re.findall(pat, main, re.I))
    if n:
        errors.append(f"本文に {what} が {n} 個ある")
for lk in leaks:
    if lk in main or lk in css:
        errors.append(f"本文に下書きの公開ページ（{lk}）が残っている")
if re.search(r"url\(\s*['\"]?(https?:)?//", css):
    notes.append("CSS に外のサーバーの url() がある（読み込みは外へ出る）")

srcs = re.findall(r"<img\b[^>]*?\bsrc=\"([^\"]*)\"", main, re.I)
imgs = []
for s in srcs:
    mm = re.fullmatch(r"images/([^/\"]+)", s)
    if not mm or not FILE_RE.match(mm.group(1)) or ".." in mm.group(1):
        errors.append(f"本文の画像のパスが images/<名前> の形でない: {s}")
        continue
    if not (src / "images" / mm.group(1)).is_file():
        errors.append(f"画像が無い: images/{mm.group(1)}")
        continue
    if mm.group(1) not in imgs:
        imgs.append(mm.group(1))
other_src = re.findall(r"\b(?:srcset|poster|data)=\"([^\"]*)\"", main, re.I)
if other_src:
    errors.append(f"img の src 以外の読み込み（srcset など）がある: {other_src[:3]}")

hrefs = re.findall(r"\bhref=\"([^\"]*)\"", main, re.I)
ext = sorted({h for h in hrefs if not h.startswith("#")})
ids = set(re.findall(r"\bid=\"([^\"]+)\"", main))
broken = sorted({h[1:] for h in hrefs if h.startswith("#") and h[1:] not in ids})
if broken:
    notes.append(f"本の中のリンク先が見つからないもの {len(broken)} 個: {broken[:5]}")
for h in ext:
    notes.append(f"外へのリンクがある（残す）: {h}")
# 本文の文字の中の URL（リンクではないもの）。読み用の下書きページを指していないか
for u in sorted(set(re.findall(r"https?://[A-Za-z0-9./_#?=&%-]+", html.unescape(re.sub(r"<[^>]+>", " ", main))))):
    notes.append(f"本文の文字の中の URL: {u}")
dropped = []
if re.search(r"<header\b", page[:m_main.start()]):
    dropped.append("<main> の前の <header>（exbridge.jp のロゴのリンク）")
if re.search(r"<footer\b", page[m_main.end():]):
    dropped.append("<main> の後の <footer>（原稿（確認用））")
if re.search(r'property="og:url"', page):
    dropped.append("<head> の og:url（下書きの公開ページ）など head 全体")

unused = sorted(p.name for p in (src / "images").glob("*") if p.is_file() and p.name not in imgs)
n_h1 = len(re.findall(r"<h1\b", main))
out_html = "<style>" + css + "</style>\n" + main + "\n"

print(f"元: {src / 'index.html'}（{len(page.encode('utf-8')):,} バイト）")
print(f"本文: {len(out_html.encode('utf-8')):,} バイト・見出し(h1) {n_h1} 個（kv_ebook.php がこの下に購入者の1行を入れる）・画像 {len(imgs)} 枚")
for d in dropped:
    print(f"入れないもの: {d}")
if unused:
    print(f"本文が使っていない画像（写さない）: {', '.join(unused)}")
for n in notes:
    print("気になる点: " + n)
if errors:
    for e in errors:
        print("止める: " + e)
    sys.exit(2)

files = {"index.html": out_html.encode("utf-8")}
for name in imgs:
    files["images/" + name] = (src / "images" / name).read_bytes()

if a.ftp:
    print(f"本番の置き場所: {FTP_ROOT}/{a.slug}/（{len(files)} ファイル・{sum(len(b) for b in files.values()):,} バイト）")
    if not a.go:
        for k, b in files.items():
            print(f"  {k} {len(b):,}")
        print("--go が無いので置いていない")
        sys.exit(0)
    md5 = lambda b: hashlib.md5(b).hexdigest()
    f = ftplib.FTP(); f.encoding = "utf-8"
    f.connect(os.environ["FTP_HOST"], 21, timeout=60); f.login(os.environ["FTP_USER"], os.environ["FTP_PASS"])
    f.voidcmd("TYPE I")
    f.cwd("/web/exbridge_jp/exdirect/kv_data")   # 外から読めない場所（.htaccess で Require all denied）
    for d in ("books", "books/" + a.slug, "books/" + a.slug + "/images"):
        try:
            f.mkd(d)
        except ftplib.error_perm:
            pass
    f.cwd(FTP_ROOT + "/" + a.slug)
    for k, b in files.items():
        f.storbinary("STOR " + k, io.BytesIO(b))
        back = bytearray(); f.retrbinary("RETR " + k, back.extend)
        print(f"置いた {k}: md5 {'一致' if md5(bytes(back)) == md5(b) else '不一致'}")
    f.quit()
    sys.exit(0)

base = (REPO / "public/kv_data/books") if a.local else Path(a.dest)
if not base.is_absolute():
    base = REPO / base
dst = base / a.slug
if dst.exists():
    shutil.rmtree(dst)
(dst / "images").mkdir(parents=True)
for k, b in files.items():
    (dst / k).write_bytes(b)
os.chmod(dst, 0o700)
print(f"置いた: {dst}（{len(files)} ファイル）")
