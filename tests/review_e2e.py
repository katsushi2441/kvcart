#!/usr/bin/env python3
"""購入者の商品の評価（kv_review.php・2026-12-13）の通しの試験。本番 DB の写し（outputs/docs_test/shop.sqlite）に対して流す。

  cd /home/kojima/work/kvcart
  KV_TEST_ORIGIN=http://127.0.0.1:<port> php -d sendmail_path="tee -a outputs/docs_test/mail.log >/dev/null" -S 127.0.0.1:<port> -t public tests/router_docs.php &
  /usr/bin/python3 tests/review_e2e.py http://127.0.0.1:<port>

確かめること:
  1. 未発送の注文の確認ページに「商品の評価」欄が出ない
  2. 発送済みの注文の確認ページに欄が出て、書ける（確認待ち）。確認待ちのうちは商品ページに何も出ない・aggregateRating も出ない
  3. 管理画面で「公開する」→ 商品ページに「購入者の評価」と aggregateRating・review が出る
  4. 「公開しない」→ 出なくなる
  5. 書き直すと確認待ちに戻る／星なし・501字はエラー／管理画面にログイン中は書けない
終わったら、試験で入れた評価・合言葉（view_token）・管理のセッションを元に戻す（評価は試験の写しにも残さない）。
"""
import http.cookiejar, json, os, re, secrets, sqlite3, sys, urllib.parse, urllib.request

BASE = (sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:18345").rstrip("/") + "/exdirect"
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DB = os.path.join(ROOT, "outputs/docs_test/shop.sqlite")
ADMIN = (sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:18345").rstrip("/") + "/admin.php?a=reviews"   # 試験サーバーでは管理画面は /admin.php（/exdirect/ の下ではない）
SESS = os.path.join(ROOT, "outputs/docs_test/sessions")

db = sqlite3.connect(DB)
db.row_factory = sqlite3.Row
fails = []


def check(name, ok, extra=""):
    print(("OK  " if ok else "NG  ") + name + (f"  {extra}" if extra else ""))
    if not ok:
        fails.append(name)


def opener():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def get(op, url):
    with op.open(url) as r:
        return r.read().decode("utf-8")


def post(op, url, data):
    try:
        with op.open(urllib.request.Request(url, data=urllib.parse.urlencode(data).encode())) as r:
            return r.geturl(), r.read().decode("utf-8")
    except urllib.error.HTTPError as e:
        return url, e.read().decode("utf-8")


def csrf(html):
    m = re.search(r'name="csrf" value="([0-9a-f]+)"', html)
    return m.group(1) if m else ""


def product_ld(html):
    for blk in re.findall(r'<script type="application/ld\+json">(.*?)</script>', html, re.S):
        d = json.loads(blk)
        for g in d.get("@graph", [d]):
            if g.get("@type") == "Product":
                return g
    return {}


def shots(u_ship, u_prod, admin_sid):
    """REVIEW_SHOTS=1 のとき、公開した直後の画面を 390px と 1280px で撮り、横にはみ出していないかを見る。
    Playwright の新しいヘッドレス（既存の Chrome のプロファイルは開かない）。出力: outputs/review_test/shots/"""
    from playwright.sync_api import sync_playwright
    out = os.path.join(ROOT, "outputs/review_test/shots")
    os.makedirs(out, exist_ok=True)
    host = urllib.parse.urlparse(u_ship).hostname
    with sync_playwright() as p:
        br = p.chromium.launch(headless=True)
        for w in (390, 1280):
            for name, url, admin in (("order", u_ship + "#review", False), ("product", u_prod + "#reviews", False), ("admin", ADMIN + "&status=all", True)):
                ctx = br.new_context(viewport={"width": w, "height": 900}, device_scale_factor=1)
                if admin:
                    ctx.add_cookies([{"name": "PHPSESSID", "value": admin_sid, "domain": host, "path": "/"}])
                pg = ctx.new_page()
                pg.goto(url, wait_until="load")
                over = pg.evaluate("document.documentElement.scrollWidth - window.innerWidth")
                sel = {"order": "#review", "product": "#reviews", "admin": "table.t"}[name]
                el = pg.query_selector(sel)
                if el:
                    el.scroll_into_view_if_needed()
                pg.screenshot(path=os.path.join(out, f"{name}-{w}.png"), full_page=False)
                if name != "admin" or w == 1280:   # 管理画面は PC で使う（表は .scroll の中で横に流れる）
                    check(f"{name} {w}px 横にはみ出さない", over <= 0, f"はみ出し {over}px")
                ctx.close()
        br.close()


# 発送済み（キャンセル・非表示でない）注文と、未発送の注文を1つずつ選ぶ。合言葉が無ければ試験の間だけ付ける
shipped = db.execute("""SELECT o.id, o.code, o.view_token, i.product_id FROM orders o JOIN order_items i ON i.order_id=o.id
                        JOIN products p ON p.id=i.product_id
                        WHERE o.f_shipped=1 AND o.cancelled=0 AND o.hidden=0 AND i.product_id>0 ORDER BY o.id DESC LIMIT 1""").fetchone()
unshipped = db.execute("""SELECT o.id, o.code, o.view_token FROM orders o JOIN order_items i ON i.order_id=o.id
                          WHERE o.f_shipped=0 AND o.cancelled=0 AND o.hidden=0 AND i.product_id>0 ORDER BY o.id DESC LIMIT 1""").fetchone()
assert shipped and unshipped, "試験に使う注文が写しに無い"
pid = int(shipped["product_id"])
had_review_table = bool(db.execute("SELECT 1 FROM sqlite_master WHERE name='product_reviews'").fetchone())
pre = db.execute("SELECT COUNT(*) FROM product_reviews WHERE product_id=? AND status='approved'", (pid,)).fetchone()[0] if had_review_table else 0
assert pre == 0, "この商品にはもう公開した評価がある（試験の前提が合わない）"
restore_tokens = {}
for o in (shipped, unshipped):
    if not o["view_token"]:
        restore_tokens[o["id"]] = None
        db.execute("UPDATE orders SET view_token=? WHERE id=?", (secrets.token_hex(16), o["id"]))
db.commit()
# 確認ページを開くと、出せる書類の PDF が作られる（kv_docs_sync）。試験で増えた分は最後に消す
mx_doc = db.execute("SELECT IFNULL(MAX(id),0) FROM order_docs").fetchone()[0] if db.execute("SELECT 1 FROM sqlite_master WHERE name='order_docs'").fetchone() else 0
mx_log = db.execute("SELECT IFNULL(MAX(id),0) FROM order_logs").fetchone()[0]
tok = {o["id"]: db.execute("SELECT view_token FROM orders WHERE id=?", (o["id"],)).fetchone()[0] for o in (shipped, unshipped)}
print(f"発送済み {shipped['code']}（商品 {pid}）／未発送 {unshipped['code']}")

# 管理のセッション（試験の写しの sessions に置き、終わったら消す）
admin_sid = "kvreviewtest" + secrets.token_hex(8)
admin_csrf = secrets.token_hex(16)
with open(os.path.join(SESS, "sess_" + admin_sid), "w") as f:
    f.write(f'csrf|s:32:"{admin_csrf}";kv_admin|b:1;')
adm = urllib.request.build_opener()
adm.addheaders = [("Cookie", "PHPSESSID=" + admin_sid)]

try:
    cust = opener()
    u_ship = f"{BASE}/order?t={tok[shipped['id']]}"
    u_un = f"{BASE}/order?t={tok[unshipped['id']]}"
    u_prod = f"{BASE}/product/{pid}"

    h = get(cust, u_un)
    check("未発送の注文には評価の欄が出ない", "商品の評価" not in h and 'name="review_pid"' not in h)
    h = get(cust, u_ship)
    check("発送済みの注文に評価の欄が出る", 'id="review"' in h and f'name="review_pid" value="{pid}"' in h)
    tk = csrf(h)

    # 未発送の注文へ無理に送っても入らない
    post(cust, u_un, {"csrf": tk, "review_pid": pid, "rating": 5})
    n = db.execute("SELECT COUNT(*) FROM product_reviews WHERE order_id=?", (unshipped["id"],)).fetchone()[0]
    check("未発送の注文へ送っても入らない", n == 0)

    # エラー: 星なし・501字・CSRF違い
    _, h = post(cust, u_ship, {"csrf": tk, "review_pid": pid, "body": "テスト"})
    check("星なしはエラー", "星を1〜5から選んでください" in h)
    _, h = post(cust, u_ship, {"csrf": tk, "review_pid": pid, "rating": 4, "body": "あ" * 501})
    check("501字はエラー", "500字までです" in h)
    _, h = post(cust, u_ship, {"csrf": "x" * 32, "review_pid": pid, "rating": 4})
    check("CSRF違いはエラー", "画面の有効期限が切れました" in h)
    check("エラーでは何も入らない", db.execute("SELECT COUNT(*) FROM product_reviews WHERE order_id=?", (shipped["id"],)).fetchone()[0] == 0)

    # 書く
    body = "【試験】音が静かで使いやすい。<b>タグ</b>はそのまま文字で出る</script><script>alert(1)</script>"
    url, h = post(cust, u_ship, {"csrf": tk, "review_pid": pid, "rating": 4, "body": body, "display_name": "試験の名前"})
    r = db.execute("SELECT * FROM product_reviews WHERE order_id=? AND product_id=?", (shipped["id"], pid)).fetchone()
    check("書いた評価が確認待ちで入る", r is not None and r["status"] == "pending" and r["rating"] == 4, url)
    check("書いたあとお礼が出る", "ありがとうございます" in h and "店で確認しています" in h)
    h = get(cust, u_prod)
    check("確認待ちのうちは商品ページに出ない", "購入者の評価" not in h and "aggregateRating" not in json.dumps(product_ld(h)))

    # 管理画面で公開
    ha = get(adm, ADMIN)
    check("管理画面の確認待ちに出る", "試験の名前" in ha and f'value="{r["id"]}:approved"' in ha)
    check("管理画面でも本文はエスケープ", "&lt;b&gt;タグ&lt;/b&gt;" in ha)
    post(adm, ADMIN, {"csrf": admin_csrf, "decide": f"{r['id']}:approved"})
    check("公開すると approved", db.execute("SELECT status FROM product_reviews WHERE id=?", (r["id"],)).fetchone()[0] == "approved")
    h = get(cust, u_prod)
    ld = product_ld(h)
    ar = ld.get("aggregateRating", {})
    check("商品ページに「購入者の評価」が出る", "購入者の評価" in h and "ご購入済みのお客様の評価です" in h and "試験の名前" in h)
    check("本文はエスケープされる（本文と構造化データの両方）", "&lt;b&gt;タグ&lt;/b&gt;" in h and "<b>タグ</b>" not in h and "<script>alert(1)" not in h)
    check("構造化データの reviewBody は元の文のまま読める", ld.get("review", [{}])[0].get("reviewBody", "").endswith("alert(1)</script>"))
    check("aggregateRating が出る", float(ar.get("ratingValue", 0)) == 4.0 and ar.get("reviewCount") == 1, json.dumps(ar, ensure_ascii=False))
    check("review が出る", len(ld.get("review", [])) == 1 and ld["review"][0]["reviewRating"]["ratingValue"] == "4", json.dumps(ld.get("review"), ensure_ascii=False)[:200])

    if os.environ.get("REVIEW_SHOTS"):
        shots(u_ship, u_prod, admin_sid)

    # 書き直すと確認待ちに戻り、商品ページから消える
    h = get(cust, u_ship)
    check("確認ページで公開済みと出る", "商品ページに載せました" in h and "評価を書き直す" in h)
    post(cust, u_ship, {"csrf": csrf(h), "review_pid": pid, "rating": 5, "body": "【試験】書き直し", "display_name": ""})
    r2 = db.execute("SELECT * FROM product_reviews WHERE order_id=? AND product_id=?", (shipped["id"], pid)).fetchone()
    cnt = db.execute("SELECT COUNT(*) FROM product_reviews WHERE order_id=? AND product_id=?", (shipped["id"], pid)).fetchone()[0]
    check("書き直しは同じ行を上書きして確認待ちに戻る", cnt == 1 and r2["id"] == r["id"] and r2["status"] == "pending" and r2["rating"] == 5)
    h = get(cust, u_prod)
    check("書き直し後（確認待ち）は商品ページに出ない", "購入者の評価" not in h and "aggregateRating" not in json.dumps(product_ld(h)))

    # 公開しない
    post(adm, ADMIN, {"csrf": admin_csrf, "decide": f"{r['id']}:rejected"})
    check("公開しないと rejected", db.execute("SELECT status FROM product_reviews WHERE id=?", (r["id"],)).fetchone()[0] == "rejected")
    h = get(cust, u_prod)
    check("公開しない評価は商品ページに出ない", "購入者の評価" not in h and "aggregateRating" not in json.dumps(product_ld(h)))
    # 公開する → 表示名が空なら「購入者」
    post(adm, ADMIN, {"csrf": admin_csrf, "decide": f"{r['id']}:approved"})
    h = get(cust, u_prod)
    ld = product_ld(h)
    check("表示名が空なら「購入者」", "購入者・" in h and ld.get("review", [{}])[0].get("author", {}).get("name") == "購入者")

    # 管理画面にログイン中は書けない（同じセッションで確認ページを開く）
    h = get(adm, u_ship)
    check("管理ログイン中は欄に注意だけ出てフォームが無い", "管理画面にログインしている間は、評価を書けません" in h and 'name="review_pid"' not in h)
    _, h = post(adm, u_ship, {"csrf": admin_csrf, "review_pid": pid, "rating": 1})
    check("管理ログイン中に送っても入らない", db.execute("SELECT rating FROM product_reviews WHERE id=?", (r["id"],)).fetchone()[0] == 5)
finally:
    # 後片付け: 試験の評価・注文の記録・合言葉・管理のセッション
    db.execute("DELETE FROM product_reviews WHERE order_id IN (?,?)", (shipped["id"], unshipped["id"]))
    db.execute("DELETE FROM order_logs WHERE order_id IN (?,?) AND id>?", (shipped["id"], unshipped["id"], mx_log))
    for (fn,) in db.execute("SELECT file FROM order_docs WHERE order_id IN (?,?) AND id>?", (shipped["id"], unshipped["id"], mx_doc)).fetchall():
        try:
            os.remove(os.path.join(ROOT, "outputs/docs_test/docs", os.path.basename(fn)))
        except FileNotFoundError:
            pass
    db.execute("DELETE FROM order_docs WHERE order_id IN (?,?) AND id>?", (shipped["id"], unshipped["id"], mx_doc))
    for oid in restore_tokens:
        db.execute("UPDATE orders SET view_token=NULL WHERE id=?", (oid,))
    if not had_review_table:
        db.execute("DROP TABLE IF EXISTS product_reviews")
    db.commit()
    try:
        os.remove(os.path.join(SESS, "sess_" + admin_sid))
    except FileNotFoundError:
        pass
    left = db.execute("SELECT COUNT(*) FROM sqlite_master WHERE name='product_reviews'").fetchone()[0]
    left = db.execute("SELECT COUNT(*) FROM product_reviews").fetchone()[0] if left else 0
    print(f"後片付け: 写しに残った評価 {left} 件")

print("NG: " + ", ".join(fails) if fails else "すべて OK")
sys.exit(1 if fails else 0)
