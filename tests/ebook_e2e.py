#!/usr/bin/env python3
"""電子書籍（kv_ebook.php・2026-12-13）の通しの試験。本番 DB の写し（outputs/docs_test/shop.sqlite）に対して流す。

  cd /home/kojima/work/kvcart
  /usr/bin/python3 scripts/ebook_put.py --slug ai-kiban --dest outputs/docs_test/books   # 本を試験の写しに置く
  KV_TEST_ORIGIN=http://127.0.0.1:<port> php -d sendmail_path="tee -a outputs/docs_test/mail.log >/dev/null" -S 127.0.0.1:<port> -t public tests/router_docs.php &
  /usr/bin/python3 tests/ebook_e2e.py http://127.0.0.1:<port>      # EBOOK_SHOTS=1 で 390/1280px の画面と印刷の PDF も

写しの DB の中に、試験用の商品・ebooks の行・注文（試験商事株式会社）・会員を作り、終わったら全部消す。
確かめること:
  - 確認ページ: 入金済みにだけ「電子書籍を読む」、未入金は「ご入金を確認したら、ここから読めます」、電子書籍の無い注文・キャンセルには何も出ない
  - 読むページ: 入金済み（銀行・カードの売上確定）だけ本文が出る。未入金・カードの仮売上・仮売上なのに入金の印だけ・キャンセル・非表示・
    別の注文の t・t なしでは本文が出ない。会員はログインすれば t なしで読める
  - 透かし（会社名・受注番号・閲覧日）・各章の1行・noindex・Cache-Control・開いた記録
  - 画像も同じ条件・受注番号の焼き込み・パスを抜ける名前は 404
  - 管理画面に本と記録が出る・7日に5つ以上の IP に印
"""
import hashlib, http.client, http.cookiejar, os, re, secrets, sqlite3, subprocess, sys, urllib.parse, urllib.request

ORIGIN = (sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:18345").rstrip("/")
BASE = ORIGIN + "/exdirect"
ADMIN = ORIGIN + "/admin.php?a=ebooks"
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DATA = os.path.join(ROOT, "outputs/docs_test")
DB = os.path.join(DATA, "shop.sqlite")
SESS = os.path.join(DATA, "sessions")
SLUG = "ai-kiban"
TITLE = "AIシステム基盤の作り方"
PHRASE = "AIの活用には、4つの段階がある"   # 本文にしかない見出し
CO, NM = "試験商事株式会社", "試験 太郎"
BOOK_DIR = os.path.join(DATA, "books", SLUG)
assert os.path.isfile(os.path.join(BOOK_DIR, "index.html")), "先に scripts/ebook_put.py --dest outputs/docs_test/books で本を置く"

db = sqlite3.connect(DB)
db.row_factory = sqlite3.Row
fails = []


def check(name, ok, extra=""):
    print(("OK  " if ok else "NG  ") + name + (f"  {extra}" if extra else ""))
    if not ok:
        fails.append(name)


def req(url, cookie=None):
    r = urllib.request.Request(url)
    if cookie:
        r.add_header("Cookie", cookie)
    try:
        with urllib.request.urlopen(r) as res:
            return res.status, dict(res.headers), res.read()
    except urllib.error.HTTPError as e:
        return e.code, dict(e.headers), e.read()


def raw(path):
    """パスを整えずにそのまま送る（../ を潰させない）。"""
    u = urllib.parse.urlparse(ORIGIN)
    c = http.client.HTTPConnection(u.hostname, u.port, timeout=20)
    c.putrequest("GET", path, skip_accept_encoding=True)
    c.endheaders()
    r = c.getresponse()
    b = r.read()
    c.close()
    return r.status, b


had = {t: bool(db.execute("SELECT 1 FROM sqlite_master WHERE name=?", (t,)).fetchone()) for t in ("ebooks", "ebook_views")}
db.executescript("""CREATE TABLE IF NOT EXISTS ebooks (slug TEXT PRIMARY KEY, product_id INTEGER NOT NULL, title TEXT NOT NULL, created_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS ebook_views (id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER NOT NULL, slug TEXT NOT NULL, ip TEXT, ua TEXT, viewed_at TEXT NOT NULL);""")
assert not db.execute("SELECT 1 FROM ebooks WHERE slug=?", (SLUG,)).fetchone(), "写しにもう ai-kiban の行がある（試験の前提が合わない）"
pid = db.execute("SELECT MAX(id) FROM products").fetchone()[0] + 900001
other_pid = db.execute("SELECT id FROM products WHERE hidden=0 ORDER BY id LIMIT 1").fetchone()[0]
db.execute("INSERT INTO products (id,name,price,stock_unlimited,hidden,updated_at) VALUES (?,?,?,?,1,datetime('now'))", (pid, "【試験】電子書籍 " + TITLE, 100000, 1))
db.execute("INSERT INTO ebooks (slug,product_id,title,created_at) VALUES (?,?,?,datetime('now'))", (SLUG, pid, TITLE))
email = f"ebook-test-{secrets.token_hex(4)}@example.invalid"
db.execute("INSERT INTO members (email,name,company,source,created_at) VALUES (?,?,?,'kvcart',datetime('now'))", (email, NM, CO))
mid = db.execute("SELECT id FROM members WHERE email=?", (email,)).fetchone()[0]
mx_log = db.execute("SELECT IFNULL(MAX(id),0) FROM order_logs").fetchone()[0]
has_docs = bool(db.execute("SELECT 1 FROM sqlite_master WHERE name='order_docs'").fetchone())

# 注文: 名前 => (payment, f_paid, auth_status, cancelled, hidden, 電子書籍を入れるか, 会員の注文か)
spec = {
    "bank_unpaid": ("bank", 0, None, 0, 0, True, False),
    "bank_paid": ("bank", 1, None, 0, 0, True, True),
    "no_book": ("bank", 1, None, 0, 0, False, False),
    "cancelled": ("bank", 1, None, 1, 0, True, False),
    "hidden": ("bank", 1, None, 0, 1, True, False),
    "card_auth": ("stripe", 0, "authorized", 0, 0, True, False),
    "card_auth_marked": ("stripe", 1, "authorized", 0, 0, True, False),   # 仮売上なのに入金の印だけ付いた
    "card_captured": ("stripe", 1, "captured", 0, 0, True, False),
}
O = {}
for i, (k, (pay, paid, auth, cxl, hid, book, mem)) in enumerate(spec.items()):
    code = f"EBT{secrets.token_hex(2).upper()}{i}"
    tok = secrets.token_hex(16)
    db.execute("""INSERT INTO orders (code,created_at,name,company,email,payment,subtotal,tax,shipping,total,f_received,f_paid,paid_at,
                  cancelled,hidden,auth_status,view_token,member_id) VALUES (?,datetime('now'),?,?,?,?,100000,10000,0,110000,1,?,?,?,?,?,?,?)""",
               (code, NM, CO, email if mem else "other-" + email, pay, paid, "2026-12-13 10:00:00" if paid else None, cxl, hid, auth, tok, mid if mem else None))
    oid = db.execute("SELECT id FROM orders WHERE code=?", (code,)).fetchone()[0]
    db.execute("INSERT INTO order_items (order_id,product_id,name,unit,qty,amount,tax) VALUES (?,?,?,?,1,?,?)",
               (oid, pid if book else other_pid, ("【試験】電子書籍 " + TITLE) if book else "【試験】ほかの商品", 100000, 100000, 10000))
    O[k] = {"id": oid, "code": code, "t": tok}
db.commit()
ids = [o["id"] for o in O.values()]
qs = ",".join("?" * len(ids))
print("試験の注文: " + ", ".join(f"{k}={v['code']}" for k, v in O.items()))

admin_sid = "kvebooktest" + secrets.token_hex(8)
member_sid = "kvebookmem" + secrets.token_hex(8)
with open(os.path.join(SESS, "sess_" + admin_sid), "w") as f:
    f.write(f'csrf|s:32:"{secrets.token_hex(16)}";kv_admin|b:1;')
with open(os.path.join(SESS, "sess_" + member_sid), "w") as f:
    f.write(f"member_id|i:{mid};")

book = lambda k, extra="": f"{BASE}/book/{SLUG}?t={O[k]['t']}{extra}"
order = lambda k: f"{BASE}/order?t={O[k]['t']}"
views = lambda k: db.execute("SELECT COUNT(*) FROM ebook_views WHERE order_id=?", (O[k]["id"],)).fetchone()[0]
orig_img = open(os.path.join(BOOK_DIR, "images", "cover.jpg"), "rb").read()

try:
    # ---- 確認ページ ----
    _, _, h = req(order("bank_paid")); h = h.decode()
    check("入金済みの確認ページに「電子書籍を読む」", f"電子書籍を読む：『{TITLE}』" in h and f"/book/{SLUG}?t={O['bank_paid']['t']}" in h)
    _, _, h = req(order("bank_unpaid")); h = h.decode()
    check("未入金の確認ページは「ご入金を確認したら、ここから読めます」だけ", "ご入金を確認したら、ここから読めます" in h and "電子書籍を読む" not in h and f"/book/{SLUG}" not in h)
    _, _, h = req(order("no_book")); h = h.decode()
    check("電子書籍の無い注文には何も出ない", 'id="ebook"' not in h and "電子書籍" not in h)
    _, _, h = req(order("cancelled")); h = h.decode()
    check("キャンセルの確認ページには何も出ない", 'id="ebook"' not in h and "電子書籍を読む" not in h)
    _, _, h = req(order("card_auth")); h = h.decode()
    check("カードの仮売上は読むボタンが出ない", "電子書籍を読む" not in h and "ご入金を確認したら" in h)

    # ---- 読むページ ----
    st, hd, b = req(book("bank_paid")); h = b.decode()
    today = __import__("datetime").date.today().isoformat()
    check("入金済みは本文が出る", st == 200 and PHRASE in h, f"HTTP {st}")
    check("X-Robots-Tag noindex", "noindex" in hd.get("X-Robots-Tag", ""), hd.get("X-Robots-Tag", ""))
    check("Cache-Control private, no-store", "private" in hd.get("Cache-Control", "") and "no-store" in hd.get("Cache-Control", ""), hd.get("Cache-Control", ""))
    check("meta robots noindex", '<meta name="robots" content="noindex' in h)
    wm = re.search(r'<div class="kvbk-wm".*?</svg></div>', h, re.S)
    wmt = wm.group(0) if wm else ""
    check("透かしに会社名・お名前・受注番号・閲覧日", CO in wmt and NM + "様" in wmt and O["bank_paid"]["code"] in wmt and today in wmt)
    marks = h.count(f'<p class="kvbk-mark">{CO} {NM}様がご購入（受注番号 {O["bank_paid"]["code"]}）。複製・転載・社外への共有はご遠慮ください。</p>')
    check("各章の見出しの下に購入者の1行（h1 の数だけ）", marks == len(re.findall(r"<h1\b", h)) and marks >= 10, f"{marks} 個")
    check("本文に script が無い（読むページ自体も）", "<script" not in h)
    check("画像は PHP 経由（images/ の直リンクが無い）", 'src="images/' not in h and f"/book/{SLUG}/img/cover.jpg?t={O['bank_paid']['t']}" in h)
    check("下書きの公開ページへのリンクが無い", "7ad8167add3e224d" not in h)
    check("開くと記録される", views("bank_paid") == 1, str(views("bank_paid")))
    st, _, b = req(book("card_captured"))
    check("カードの売上確定は読める", st == 200 and PHRASE in b.decode(), f"HTTP {st}")

    for k, code, msg in [("bank_unpaid", 403, "ご入金をまだ確認できていません"), ("card_auth", 403, "カードのお支払いの確定"),
                         ("card_auth_marked", 403, "カードのお支払いの確定"), ("cancelled", 403, "キャンセルされた"),
                         ("hidden", 403, "お読みいただけません"), ("no_book", 404, "この電子書籍が入っていません")]:
        st, _, b = req(book(k)); h = b.decode()
        check(f"{k}: 本文が出ず理由だけ（HTTP {code}）", st == code and PHRASE not in h and msg in h and "kvbk-wm" not in h, f"HTTP {st}")
        check(f"{k}: 記録しない", views(k) == 0)
    st, _, b = req(f"{BASE}/book/{SLUG}")
    check("t なし・ログインなしは本文が出ない", st == 403 and PHRASE not in b.decode() and "ログイン" in b.decode(), f"HTTP {st}")
    st, _, b = req(f"{BASE}/book/{SLUG}?t=" + "0" * 32)
    check("知らない t は 404", st == 404 and PHRASE not in b.decode())
    st, _, b = req(f"{BASE}/book/{SLUG}?t=" + O["bank_paid"]["t"] + "x")
    check("形の違う t は 404", st == 404 and PHRASE not in b.decode())
    st, _, b = req(f"{BASE}/book/no-such-book?t=" + O["bank_paid"]["t"])
    check("登録の無い slug は 404", st == 404 and PHRASE not in b.decode())

    # 会員（ログイン中なら t なしで自分の注文から）
    st, _, b = req(f"{BASE}/book/{SLUG}", "PHPSESSID=" + member_sid); h = b.decode()
    check("会員はログインすれば t なしで読める", st == 200 and PHRASE in h and O["bank_paid"]["code"] in h, f"HTTP {st}")
    st, _, b = req(book("no_book"), "PHPSESSID=" + member_sid)
    check("会員でも、t を付けたらその注文の条件で決まる（別の注文の t では読めない）", st == 404 and PHRASE not in b.decode())

    # ---- 画像 ----
    st, hd, b = req(f"{BASE}/book/{SLUG}/img/cover.jpg?t={O['bank_paid']['t']}")
    check("入金済みは画像が出る（JPEG）", st == 200 and b[:3] == b"\xff\xd8\xff" and hd.get("Content-Type") == "image/jpeg", f"HTTP {st}")
    check("画像は受注番号を焼き込んである（元と違う）", hashlib.md5(b).hexdigest() != hashlib.md5(orig_img).hexdigest())
    check("画像も Cache-Control: private, no-store", "no-store" in hd.get("Cache-Control", ""))
    stamped = os.path.join(DATA, "ebook_shots")
    os.makedirs(stamped, exist_ok=True)
    open(os.path.join(stamped, "img-stamped-cover.jpg"), "wb").write(b)
    for k in ("bank_unpaid", "card_auth", "cancelled", "no_book", "hidden"):
        st, _, b = req(f"{BASE}/book/{SLUG}/img/cover.jpg?t={O[k]['t']}")
        check(f"{k}: 画像も出ない", st == 403 and b[:3] != b"\xff\xd8\xff", f"HTTP {st}")
    st, _, b = req(f"{BASE}/book/{SLUG}/img/cover.jpg")
    check("t なしは画像も出ない", st == 403)
    st, _, b = req(f"{BASE}/book/{SLUG}/img/cover.jpg", "PHPSESSID=" + member_sid)
    check("会員は t なしでも画像が出る", st == 200 and b[:3] == b"\xff\xd8\xff")
    tq = "?t=" + O["bank_paid"]["t"]
    for p in ["../index.html", "..%2Findex.html", "..%2F..%2F..%2Fshop.sqlite", "%2e%2e%2f%2e%2e%2f%2e%2e%2fshop.sqlite",
              "../../../shop.sqlite", ".htaccess", "index.html", ".", "cover.jpg%00.png", "x%2Fcover.jpg", "..%5C..%5Cshop.sqlite"]:
        st, b = raw(f"/exdirect/book/{SLUG}/img/{p}{tq}")
        check(f"パスを抜ける名前ははじく: {p}", st in (403, 404) and b[:6] != b"SQLite" and PHRASE.encode() not in b and not b.startswith(b"\xff\xd8"), f"HTTP {st}")
    # img/.. と img/cover.jpg/ は、サーバーが正規の住所（/book/<slug> と画像そのもの）に丸めるだけ。本と画像のほかは出ない
    for p in ("%2E%2E", ".%2E"):
        st, b = raw(f"/exdirect/book/{SLUG}/img/{p}{tq}")
        check(f"img/{p} は本のページに丸まるだけ（同じ t の条件）", st in (200, 404) and b[:6] != b"SQLite" and not b.startswith(b"\xff\xd8"), f"HTTP {st}")
    st, b = raw(f"/exdirect/book/{SLUG}/img/..{tq}")
    check("img/.. は本のページに丸まるだけ（同じ t の条件）", st in (200, 404) and b[:6] != b"SQLite" and not b.startswith(b"\xff\xd8"), f"HTTP {st}")
    st, b = raw(f"/exdirect/book/{SLUG}/img/cover.jpg/{tq}")
    check("img/cover.jpg/ は同じ画像に丸まるだけ", st in (200, 404) and (st == 404 or b.startswith(b"\xff\xd8")), f"HTTP {st}")
    st, b = raw(f"/exdirect/book/{SLUG}/../../kv_data/shop.sqlite")
    check("本のパスから kv_data を読めない", b[:6] != b"SQLite", f"HTTP {st}")

    # ---- 管理画面 ----
    for i in range(5):
        db.execute("INSERT INTO ebook_views (order_id,slug,ip,ua,viewed_at) VALUES (?,?,?,?,datetime('now','localtime','-1 day'))",
                   (O["card_captured"]["id"], SLUG, f"203.0.113.{10 + i}", "test"))
    db.commit()
    st, _, b = req(ADMIN, "PHPSESSID=" + admin_sid); h = b.decode()
    check("管理画面に本（slug・商品・書名）", st == 200 and SLUG in h and str(pid) in h and TITLE in h and "置いてあります" in h)
    check("管理画面に閲覧の記録（受注番号・会社名・IP）", O["bank_paid"]["code"] in h and CO in h and "127.0.0.1" in h)
    row = re.search(r"<tr[^>]*>(?:(?!</tr>).)*" + O["card_captured"]["code"] + r"(?:(?!</tr>).)*</tr>", h, re.S)
    check("7日に5つ以上の IP の注文に印", bool(row) and "IPが多い" in row.group(0))
    row = re.search(r"<tr[^>]*>(?:(?!</tr>).)*" + O["bank_paid"]["code"] + r"(?:(?!</tr>).)*</tr>", h, re.S)
    check("IP が少ない注文には印が無い", bool(row) and "IPが多い" not in row.group(0))
    check("メニュー（商品管理）に「電子書籍」", 'href="?a=ebooks"' in h)

    if os.environ.get("EBOOK_SHOTS"):
        from playwright.sync_api import sync_playwright
        out = stamped
        with sync_playwright() as p:
            br = p.chromium.launch(headless=True)   # 新しいヘッドレス。既存の Chrome のプロファイルは開かない
            for w in (390, 1280):
                for name, url in (("book", book("bank_paid")), ("order", order("bank_paid") + "#ebook"), ("order-unpaid", order("bank_unpaid") + "#ebook")):
                    ctx = br.new_context(viewport={"width": w, "height": 900}, device_scale_factor=1)
                    pg = ctx.new_page()
                    pg.goto(url, wait_until="load")
                    over = pg.evaluate("document.documentElement.scrollWidth - window.innerWidth")
                    if name == "book":
                        pg.evaluate("window.scrollTo(0, document.body.scrollHeight * 0.4)")
                        pg.wait_for_timeout(300)
                    else:
                        el = pg.query_selector("#ebook")
                        if el:
                            el.scroll_into_view_if_needed()
                    pg.screenshot(path=os.path.join(out, f"{name}-{w}.png"))
                    check(f"{name} {w}px 横にはみ出さない", over <= 0, f"はみ出し {over}px")
                    if name == "book" and w == 1280:
                        pg.emulate_media(media="print")
                        pdf = os.path.join(out, "book-print.pdf")
                        pg.pdf(path=pdf, format="A4", print_background=False)   # 「背景のグラフィック」を切った印刷でも出るか
                        # 同じページを透かしだけ消して印刷し、ページごとに画を比べる（透かしがあるページは違いが出る）。
                        # Chrome は fixed の要素を各ページに描くが、2ページ目からは文字として取り出せない形になるので、pdftotext ではなく画で見る
                        pg.add_style_tag(content=".kvbk-wm{display:none!important}")
                        pdf0 = os.path.join(out, "book-print-nowm.pdf")
                        pg.pdf(path=pdf0, format="A4", print_background=False)
                        from PIL import Image, ImageChops
                        import glob, tempfile
                        with tempfile.TemporaryDirectory(dir=out) as td:
                            subprocess.run(["pdftoppm", "-gray", "-r", "30", pdf, os.path.join(td, "a")], check=True)
                            subprocess.run(["pdftoppm", "-gray", "-r", "30", pdf0, os.path.join(td, "b")], check=True)
                            A = sorted(glob.glob(os.path.join(td, "a-*.pgm"))); B = sorted(glob.glob(os.path.join(td, "b-*.pgm")))
                            diff = []
                            for fa, fb in zip(A, B):
                                d = ImageChops.difference(Image.open(fa), Image.open(fb))
                                diff.append(sum(1 for v in d.getdata() if v > 6))
                        with_wm = sum(1 for n in diff if n > 200)
                        check("印刷（PDF）の全ページに透かし", len(A) == len(B) and len(A) > 5 and with_wm == len(A), f"{with_wm}/{len(A)} ページ（違う画素の最少 {min(diff) if diff else 0}）")
                        subprocess.run(["pdftoppm", "-png", "-r", "60", "-f", "3", "-l", "3", pdf, os.path.join(out, "book-print-p")], check=False)
                    ctx.close()
            br.close()
finally:
    # 後片付け: 試験の注文・明細・記録・書類・閲覧の記録・ebooks の行・商品・会員・セッション
    if has_docs:
        for (fn,) in db.execute(f"SELECT file FROM order_docs WHERE order_id IN ({qs})", ids).fetchall():
            try:
                os.remove(os.path.join(DATA, "docs", os.path.basename(fn)))
            except FileNotFoundError:
                pass
        db.execute(f"DELETE FROM order_docs WHERE order_id IN ({qs})", ids)
    db.execute(f"DELETE FROM ebook_views WHERE order_id IN ({qs})", ids)
    db.execute(f"DELETE FROM order_items WHERE order_id IN ({qs})", ids)
    db.execute(f"DELETE FROM order_logs WHERE order_id IN ({qs})", ids)
    db.execute(f"DELETE FROM order_mails WHERE order_id IN ({qs})", ids)
    db.execute(f"DELETE FROM orders WHERE id IN ({qs})", ids)
    db.execute("DELETE FROM ebooks WHERE slug=?", (SLUG,))
    db.execute("DELETE FROM products WHERE id=?", (pid,))
    db.execute("DELETE FROM members WHERE id=?", (mid,))
    for t in ("ebook_views", "ebooks"):
        if not had[t]:
            db.execute(f"DROP TABLE IF EXISTS {t}")
    db.commit()
    for s in (admin_sid, member_sid):
        try:
            os.remove(os.path.join(SESS, "sess_" + s))
        except FileNotFoundError:
            pass
    left = db.execute(f"SELECT COUNT(*) FROM orders WHERE id IN ({qs})", ids).fetchone()[0] + db.execute("SELECT COUNT(*) FROM products WHERE id=?", (pid,)).fetchone()[0]
    tables = [r[0] for r in db.execute("SELECT name FROM sqlite_master WHERE name LIKE 'ebook%'")]
    print(f"後片付け: 写しに残った試験の注文・商品 {left} 件・ebook の表 {tables}")

print("NG: " + ", ".join(fails) if fails else "すべて OK")
sys.exit(1 if fails else 0)
