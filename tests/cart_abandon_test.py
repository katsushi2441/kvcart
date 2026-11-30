#!/usr/bin/env python3
"""入力途中で止まったお客様への案内の通し試験（2026-11-30）。tests/router_docs.php の試験サーバー（本番 DB の写し outputs/docs_test/）に対して流す。
メールは mail.log に書き出すだけ。試験のお客様は架空のアドレス。
  /usr/bin/python3 tests/cart_abandon_test.py http://127.0.0.1:18998/exdirect
"""
import os, re, sqlite3, subprocess, sys, time
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import member_e2e
from member_e2e import Browser
BASE = sys.argv[1].rstrip("/"); member_e2e.BASE = BASE
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DATA = os.path.join(ROOT, "outputs/docs_test"); DB = os.path.join(DATA, "shop.sqlite"); ON = os.path.join(DATA, "cart_abandon_mail.on")
OK = []
def check(c, m): print(("OK  " if c else "NG  ") + m); OK.append(bool(c))
db = sqlite3.connect(DB); db.row_factory = sqlite3.Row
p = db.execute("SELECT id FROM products WHERE hidden=0 AND price>0 AND COALESCE(price_unspecified,0)=0 ORDER BY id LIMIT 1").fetchone()
run = time.strftime("%H%M%S")
def step1(email, name):
    b = Browser()
    _, pg = b.req("/product/%d" % p["id"])
    b.req("/cart", {"csrf": b.csrf(pg), "add": p["id"], "qty": 1})
    _, pg = b.req("/cart/customer")
    _, pg = b.req("/cart/customer", {"csrf": b.csrf(pg), "name": name, "name_kana": "テスト", "company": "", "department": "", "zip": "460-0001",
                                     "pref": "愛知県", "address1": "名古屋市中区", "address2": "1-1", "address3": "", "email": email, "tel": "052-000-0000", "fax": "", "dm": "0"})
    return b, pg
a_mail = f"kv-abandon-a-{run}@example.invalid"; b_mail = f"kv-abandon-b-{run}@example.invalid"
ba, pg = step1(a_mail, "途中 一郎")
check("お届け先" in pg or "お支払い" in pg, "STEP1 を送るとお届け先・お支払いの画面へ進む")
# 同じ人が入力し直しても記録は1つ
_, pg2 = ba.req("/cart/customer")
ba.req("/cart/customer", {"csrf": ba.csrf(pg2), "name": "途中 一郎", "name_kana": "テスト", "company": "直し商事", "department": "", "zip": "460-0001",
                          "pref": "愛知県", "address1": "名古屋市中区", "address2": "1-1", "address3": "", "email": a_mail, "tel": "052-000-0000", "fax": "", "dm": "0"})
db = sqlite3.connect(DB); db.row_factory = sqlite3.Row
ra = db.execute("SELECT * FROM pending_checkouts WHERE post LIKE ? AND status='draft'", (f"%{a_mail}%",)).fetchall()
check(len(ra) == 1 and "直し商事" in ra[0]["post"], "入力途中が1行で記録され、入力し直しで中身が更新される")
bb, pg = step1(b_mail, "注文 二郎")
_, pg = bb.req("/cart/delivery", {"csrf": bb.csrf(pg), "ship_to": "same", "payment": "bank", "note": ""})
bb.req("/cart/confirm", {"csrf": bb.csrf(pg)})
db = sqlite3.connect(DB); db.row_factory = sqlite3.Row
check(db.execute("SELECT COUNT(*) FROM orders WHERE email=?", (b_mail,)).fetchone()[0] == 1, "もう1人は銀行振込で注文まで進む")
# 4時間前に書き換えて、案内の処理を流す
db.execute("UPDATE pending_checkouts SET created_at=datetime(created_at,'-4 hours') WHERE status='draft' AND (post LIKE ? OR post LIKE ?)", (f"%{a_mail}%", f"%{b_mail}%"))
db.execute("UPDATE orders SET created_at=datetime(created_at,'-1 hours') WHERE email=?", (b_mail,)); db.commit()
php = ["php", "-d", f"sendmail_path=tee -a {DATA}/mail.log >/dev/null", os.path.join(ROOT, "tests/cron_test.php")]
if os.path.exists(ON): os.remove(ON)
out = subprocess.run(php, capture_output=True, text=True).stdout
check(a_mail not in open(f"{DATA}/mail.log").read() and "would send" in out and "ご注文のお手続きが途中になっています" in out, "on のファイルが無いときは送らず、送る予定の文面だけ出す")
open(ON, "w").close()
before = open(f"{DATA}/mail.log").read().count(a_mail)
out = subprocess.run(php, capture_output=True, text=True).stdout
log = open(f"{DATA}/mail.log").read()
check(log.count(a_mail) > before, "on にすると、注文しなかった人に案内が届く")
check(b_mail not in log.split("ご注文のお手続きが途中")[-1] if "ご注文のお手続きが途中" in log else True, "注文した人には送らない")
db = sqlite3.connect(DB); db.row_factory = sqlite3.Row
st = {r["post"].split(run)[0][-12:]: (r["status"], r["mail_note"]) for r in db.execute("SELECT post,status,mail_note FROM pending_checkouts WHERE post LIKE ?", (f"%{run}%",))}
print(st)
check(any(v == ("expired", "sent") for v in st.values()) and any(v == ("expired", "ordered") for v in st.values()), "送った記録・注文済みで閉じた記録が残る")
out = subprocess.run(php, capture_output=True, text=True).stdout
check(open(f"{DATA}/mail.log").read().count(a_mail) == log.count(a_mail), "2回目の処理では同じ人に送らない")
m = re.findall(r"/cart/resume\?pc=([0-9a-f]{24})", open(f"{DATA}/mail.log").read())
r = Browser(); url, pg = r.req("/cart/resume?pc=" + m[-1])
check("cart/customer" in url and "途中 一郎" in pg, "案内のリンクから、入力した内容のまま再開できる")
os.remove(ON)
print("すべて OK" if all(OK) else "失敗あり", len(OK))
