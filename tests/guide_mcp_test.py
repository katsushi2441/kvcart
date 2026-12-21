#!/usr/bin/env python3
"""ブログ・選び方ガイドを AI が読む窓口（/guide/mcp・kv_guide_mcp.php）の試験。

  /usr/bin/python3 tests/guide_mcp_test.py                       → 見本の記事3本で、手元に PHP の内蔵サーバーを立てて流す
  /usr/bin/python3 tests/guide_mcp_test.py https://www.exdirect.net   → 公開側（通信と道具の形だけ。記事の中身は店ごとに違う）

手元の試験は DB に本番の写し（outputs/docs_test/shop.sqlite）を読むだけで使う。記事は一時フォルダに作って、終わったら消す。
"""
import glob, json, os, shutil, socket, subprocess, sys, tempfile, time, urllib.error, urllib.request

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
ok = ng = 0


def check(name, cond, note=""):
    global ok, ng
    if cond: ok += 1
    else: ng += 1
    print(("OK  " if cond else "NG  ") + name + (f"  … {note}" if note and not cond else ""))


def http(url, body=None, method=None, headers=None, raw=None):
    data = raw if raw is not None else (json.dumps(body).encode() if body is not None else None)
    req = urllib.request.Request(url, data=data, method=method, headers={"Content-Type": "application/json", "Accept": "application/json, text/event-stream", "User-Agent": "guide-mcp-test", **(headers or {})})
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            return r.status, dict(r.headers), r.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        return e.code, dict(e.headers), e.read().decode("utf-8", "replace")


def call(url, name, args):
    _, _, tx = http(url, {"jsonrpc": "2.0", "id": 9, "method": "tools/call", "params": {"name": name, "arguments": args}})
    d = json.loads(tx)["result"]
    t = d["content"][0]["text"]
    try: return d["isError"], json.loads(t)
    except ValueError: return d["isError"], t


FIX = [
    {"slug": "mihon-tejun", "kind": "blog", "title": "見本：窓口につなぐ手順", "desc": "見本の記事。AI 向けの手順つき。", "keyword": "見本 手順", "date": "2026-12-22",
     "published_at": "2026-12-22T10:00:00+09:00", "category": "お知らせ", "tags": ["見本", "MCP"],
     "html": "<p>はじめの段落です。<a href=\"/product/1\">商品</a>と<strong>強調</strong>。</p><h2>しくみ</h2><ul><li>ひとつ</li><li>ふたつ</li></ul>"
             "<table><tr><th>名前</th><th>中身</th></tr><tr><td>A</td><td>B</td></tr></table>"
             "<!-- ai-steps -->\n<h3>AI に進めてもらう手順</h3><ol><li>すること</li></ol><pre><code class=\"language-bash\">echo &quot;mihon&quot;\n</code></pre><p>確かめ方：<code>mihon</code> と出ること。</p>\n<!-- /ai-steps -->"
             "<h2>おわりに</h2><p>以上です。</p><script>alert(1)</script>"},
    {"slug": "mihon-erabikata", "title": "見本：騒音計の選び方", "desc": "見本の選び方ガイド。", "lead": "まず規格を見ます。", "checked_at": "2026-12-01",
     "html": "<h2>規格</h2><p>クラス1とクラス2があります。</p>", "faq": [{"q": "校正は要りますか", "a": "用途によります。"}]},
    {"slug": "mihon-furui", "kind": "blog", "title": "見本：古い記事", "desc": "古い記事。", "date": "2026-11-01", "html": "<p>" + "あ" * 3000 + "</p>"},
]


def run(base, local):
    url = base + "/guide/mcp"
    st, hd, tx = http(url, {"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {}})
    d = json.loads(tx) if st == 200 and tx[:1] == "{" else {}
    name = d.get("result", {}).get("serverInfo", {}).get("name", "")
    check("initialize が 200 で名前が返る", st == 200 and name in ("xdirect-guide", "shop-guide"), f"{st} {tx[:160]}")
    check("機械への応答にセッションのクッキーを出さない", not any(k.lower() == "set-cookie" for k in hd), str(hd))
    check("機械への応答は検索に出さない", "noindex" in (hd.get("X-Robots-Tag") or hd.get("x-robots-tag") or ""))
    _, _, tx = http(url, {"jsonrpc": "2.0", "id": 2, "method": "tools/list"})
    check("道具は3つ", [t["name"] for t in json.loads(tx)["result"]["tools"]] == ["blog_search", "blog_read", "blog_steps"])
    st, _, tx = http(url, {"jsonrpc": "2.0", "method": "notifications/initialized"})
    check("通知には 202 で本文なし", st == 202 and tx == "", f"{st}")
    st, _, _ = http(url, raw=b"{kowareta", method="POST")
    check("こわれた JSON は 400", st == 400, str(st))
    st, _, _ = http(url, None, "GET", {"Accept": "text/event-stream"})
    check("SSE の待ち受け（GET）は 405", st == 405, str(st))
    st, hd, tx = http(url, None, "GET", {"Accept": "text/html", "User-Agent": "Mozilla/5.0"})
    check("ブラウザの GET は案内のページ", st == 200 and "を AI に読ませる（MCP）" in tx and f"claude mcp add --transport http {name} " in tx and "blog_steps" in tx, f"{st} {tx[:120]}")
    check("案内のページは検索に出す・PHP の警告が無い", "noindex" not in tx.lower() and "Warning" not in tx and "Fatal error" not in tx and "Deprecated" not in tx)
    err, r = call(url, "blog_search", {"limit": 50})
    check("一覧が新しい順で返る", not err and r["returned"] >= 1 and [p["date"] for p in r["posts"]] == sorted([p["date"] for p in r["posts"]], reverse=True), str([p["date"] for p in r.get("posts", [])])[:300])
    if not r.get("posts"):
        return
    first = r["posts"][0]
    err, rr = call(url, "blog_read", {"slug": first["url"], "max_chars": 600})
    check("先頭の記事を URL で読める", not err and rr["slug"] == first["slug"] and rr["returned_chars"] > 0 and "<p>" not in rr["markdown"], str(rr)[:200])
    err, rr = call(url, "blog_read", {"slug": "nai-kiji-zzz"})
    check("無い記事はエラー", err)
    err, rr = call(url, "blog_read", {"slug": "mcp"})
    check("案内の住所（mcp）は記事として読めない", err)
    st, _, tx = http(base + "/sitemap.xml", None, "GET")
    if "<sitemapindex" in tx:
        tx = "".join(http(u, None, "GET")[2] for u in __import__("re").findall(r"<loc>([^<]+)</loc>", tx))
    check("サイトマップに /guide/mcp", "/guide/mcp</loc>" in tx)
    st, _, tx = http(base + "/llms.txt", None, "GET")
    check("llms.txt に窓口の案内", "/guide/mcp" in tx)
    st, _, tx = http(first["url"] if not local else base + "/guide/" + first["slug"], None, "GET", {"Accept": "text/html", "User-Agent": "Mozilla/5.0"})
    check("記事の下に AI に読ませる箱", st == 200 and "この記事を、お使いの AI に読ませる" in tx and "Warning" not in tx, str(st))
    if not local:
        return

    check("見本は3本", r["total"] == 3 and [p["slug"] for p in r["posts"]] == ["mihon-tejun", "mihon-erabikata", "mihon-furui"], str([p["slug"] for p in r["posts"]]))
    p0 = r["posts"][0]
    check("手順つきの印・タグ・見出しが一覧に出る", p0["has_steps"] and "お知らせ" in p0["tags"] and "見本" in p0["tags"] and "しくみ" in p0.get("headings", []), str(p0))
    check("選び方ガイドは種類がタグに入り、手順なし", "選び方ガイド" in r["posts"][1]["tags"] and not r["posts"][1]["has_steps"])
    err, r = call(url, "blog_search", {"q": "騒音計"})
    check("言葉で探せる", not err and [p["slug"] for p in r["posts"]] == ["mihon-erabikata"])
    err, r = call(url, "blog_search", {"with_steps": True})
    check("手順つきだけにしぼれる", not err and [p["slug"] for p in r["posts"]] == ["mihon-tejun"])
    err, r = call(url, "blog_search", {"since": "2026-12-10"})
    check("日付でしぼれる", not err and [p["slug"] for p in r["posts"]] == ["mihon-tejun"])
    err, r = call(url, "blog_read", {"slug": "mihon-tejun"})
    md = r.get("markdown", "") if not err else ""
    check("本文が Markdown ふうになる（見出し・箇条書き・リンク・強調・表・コード）",
          "## しくみ" in md and "- ひとつ" in md and "[商品](/product/1)" in md and "**強調**" in md and "名前 | 中身" in md and '```bash\necho "mihon"\n```' in md, md)
    check("script とコメントは本文に残らない", "alert" not in md and "ai-steps" not in md and "<" not in md.replace("<取", ""))
    err, r = call(url, "blog_read", {"slug": "mihon-erabikata"})
    check("リードとよくある質問も読める", not err and r["markdown"].startswith("まず規格を見ます。") and "### 校正は要りますか" in r["markdown"])
    err, a = call(url, "blog_read", {"slug": "mihon-furui", "max_chars": 1000})
    err2, b = call(url, "blog_read", {"slug": "mihon-furui", "max_chars": 1000, "offset": a.get("next_offset", 0)})
    check("長い記事は分かれて、続きが読める", not err and not err2 and a["chars_total"] == 3000 and a["next_offset"] == 1000 and b["offset"] == 1000 and b["returned_chars"] == 1000)
    err, r = call(url, "blog_steps", {"slug": "mihon-tejun"})
    check("印の中だけが手順として返る", not err and r["steps"] and "AI に進めてもらう手順" in r["steps"] and 'echo "mihon"' in r["steps"] and "おわりに" not in r["steps"] and "はじめの段落" not in r["steps"], str(r)[:300])
    err, r = call(url, "blog_steps", {"slug": "mihon-furui"})
    check("印の無い記事は手順なし（エラーにしない）", not err and r["steps"] is None)
    st, _, tx = http(base + "/guide/mihon-erabikata", None, "GET", {"Accept": "text/html", "User-Agent": "Mozilla/5.0"})
    check("選び方ガイドのページにも箱が出る", st == 200 and "この記事を、お使いの AI に読ませる" in tx and "AI 向けの手順があります" not in tx)
    st, _, tx = http(base + "/guide/mihon-tejun", None, "GET", {"Accept": "text/html", "User-Agent": "Mozilla/5.0"})
    check("手順つきの記事は、箱の文が手順ありになる", st == 200 and "AI 向けの手順があります" in tx)


def main():
    if len(sys.argv) > 1:
        run(sys.argv[1].rstrip("/"), False)
    else:
        port = next(p for p in range(18300, 18500) if socket.socket().connect_ex(("127.0.0.1", p)) != 0)
        data = tempfile.mkdtemp(prefix="kv_guide_mcp_")
        os.makedirs(os.path.join(data, "guides")); os.makedirs(os.path.join(data, "sessions"))
        for d in FIX:
            json.dump(d, open(os.path.join(data, "guides", d["slug"] + ".json"), "w"), ensure_ascii=False)
        origin = f"http://127.0.0.1:{port}"
        srv = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", os.path.join(ROOT, "public"), os.path.join(ROOT, "tests", "router_guide_mcp.php")],
                               env={**os.environ, "KV_TEST_DATA": data, "KV_TEST_ORIGIN": origin}, stdout=subprocess.DEVNULL, stderr=open(os.path.join(data, "server.log"), "w"))
        try:
            time.sleep(1.2)
            base = origin
            for pre in ("", "/exdirect"):
                if http(origin + pre + "/guide", None, "GET", {"Accept": "text/html"})[0] == 200: base = origin + pre; break
            run(base, True)
            n = len(glob.glob(os.path.join(data, "sessions", "*")))
            before = n
            for _ in range(3): http(base + "/guide/mcp", {"jsonrpc": "2.0", "id": 1, "method": "ping"})
            check("機械の要求ではセッションのファイルが増えない", len(glob.glob(os.path.join(data, "sessions", "*"))) == before, f"{before} → {len(glob.glob(os.path.join(data, 'sessions', '*')))}")
            log = open(os.path.join(data, "server.log")).read()
            check("サーバーの記録に PHP の警告・エラーが無い", not any(w in log for w in ("Warning", "Fatal", "Deprecated", "Notice")), log[-400:])
        finally:
            srv.terminate(); shutil.rmtree(data, ignore_errors=True)
    print(f"\n{ok} 件 OK / {ng} 件 NG")
    sys.exit(1 if ng else 0)


main()
