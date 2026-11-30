#!/usr/bin/env python3
"""お客様の確認ページ（/order?t=…）を幅ごとに撮って、横にはみ出していないかを数える（2026-11-30）。
試験サーバー（tests/router_docs.php）と、tests/docs_flow_test.php が書き出す outputs/docs_test/urls.txt を使う。
  /usr/bin/python3 tests/docs_shots.py http://127.0.0.1:18998/exdirect
出力: outputs/docs_test/shots/order<n>-<幅>.png
"""
import base64, json, os, shutil, subprocess, sys, tempfile, time, urllib.request
import websocket

BASE = sys.argv[1].rstrip("/")
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(ROOT, "outputs/docs_test/shots")
URLS = [u.split("?", 1)[1] for u in open(os.path.join(ROOT, "outputs/docs_test/urls.txt")).read().split()]

os.makedirs(OUT, exist_ok=True)
prof = tempfile.mkdtemp(prefix="kv-shot-")
proc = subprocess.Popen(["google-chrome", "--headless=new", "--no-sandbox", "--hide-scrollbars", f"--user-data-dir={prof}",
                         "--remote-debugging-port=0", "about:blank"], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
try:
    for _ in range(100):
        f = os.path.join(prof, "DevToolsActivePort")
        if os.path.exists(f):
            port = open(f).read().split()[0]; break
        time.sleep(0.2)
    page = next(t for t in json.load(urllib.request.urlopen(f"http://127.0.0.1:{port}/json")) if t["type"] == "page")
    ws = websocket.create_connection(page["webSocketDebuggerUrl"], timeout=60, suppress_origin=True)
    n = [0]
    def cmd(m, p=None):
        n[0] += 1
        ws.send(json.dumps({"id": n[0], "method": m, "params": p or {}}))
        while True:
            r = json.loads(ws.recv())
            if r.get("id") == n[0]:
                return r.get("result", {})
    bad = 0
    for i, q in enumerate(URLS, 1):
        for w in (320, 390, 1280):
            cmd("Emulation.setDeviceMetricsOverride", {"width": w, "height": 900, "deviceScaleFactor": 1, "mobile": w < 800})
            cmd("Page.navigate", {"url": BASE + "/order?" + q}); time.sleep(2)
            sw = cmd("Runtime.evaluate", {"expression": "document.documentElement.scrollWidth", "returnByValue": True})["result"]["value"]
            h = cmd("Runtime.evaluate", {"expression": "Math.min(document.documentElement.scrollHeight, 3200)", "returnByValue": True})["result"]["value"]
            cmd("Emulation.setDeviceMetricsOverride", {"width": w, "height": h, "deviceScaleFactor": 1, "mobile": w < 800}); time.sleep(0.4)
            open(os.path.join(OUT, f"order{i}-{w}.png"), "wb").write(base64.b64decode(cmd("Page.captureScreenshot", {"format": "png"})["data"]))
            bad += sw > w
            print(("OK" if sw <= w else "はみ出し"), f"order{i} 幅{w}: scrollWidth={sw}")
    print("はみ出し", bad)
finally:
    proc.terminate(); proc.wait(timeout=10); shutil.rmtree(prof, ignore_errors=True)
