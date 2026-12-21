#!/usr/bin/env python3
"""terms.txt から public/kv_hinmei.php（品名ページ /hinmei/<番号> の定義）を作る。2026-12-21
  /usr/bin/python3 kvcart/scripts/hinmei/build.py [本番DBの写し shop.sqlite]
DB を渡すと、品名ごとの一致点数（表示中の商品）と例を出して、3点未満の品名を知らせる（ページは3点以上だけ出る・判定は PHP 側でも毎回する）。
番号は terms.txt の行の順（「-」で始まる行も番号を使う）。DB は読むだけ。"""
import sys, re, sqlite3, unicodedata, json, os
H = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.join(H, '..', '..', 'public', 'kv_hinmei.php')
terms = []
for l in open(os.path.join(H, 'terms.txt'), encoding='utf-8'):
    if l.startswith('#') or not l.strip(): continue
    f = l.rstrip('\n').split('\t')
    name, spec = f[0], f[1]
    grp = f[2] if len(f) > 2 else ''   # 一覧の見出しの上書き（任意）
    off = name.startswith('-')
    groups = [g.split('|') for g in spec.split('+')]
    terms.append((name.lstrip('-'), groups, off, grp))
def sq(s):
    s = unicodedata.normalize('NFKC', s).lower()
    return s.replace(' ', '').replace('-', '')
def hit(n, groups):
    for g in groups:
        neg = [a[1:] for a in g if a.startswith('!')]
        pos = [a for a in g if not a.startswith('!')]
        if neg and any(sq(x) in n for x in neg): return False
        if pos and not any(sq(x) in n for x in pos): return False
    return True
if len(sys.argv) > 1:
    db = sqlite3.connect('file:' + sys.argv[1] + '?mode=ro', uri=True)
    rows = [(sq(n), n) for (n,) in db.execute('SELECT name FROM products WHERE hidden=0')]
    for i, (name, groups, off, _g) in enumerate(terms, 1):
        m = [o for s, o in rows if hit(s, groups)]
        print(f"{i:3d} {'OFF ' if off else ''}{name}: {len(m)}{'  ←3点未満' if len(m) < 3 else ''}  例: {' / '.join(x[:30] for x in m[:2])}")
php = ['<?php', '/**', ' * 品名ページ（/hinmei/<番号>・2026-12-21）の定義。scripts/hinmei/build.py が terms.txt から作る。手で直さない。',
       ' * 番号 => [品名, 当てる語（[[OR の語…], …] を AND・頭に ! で除く）, 出すか, 一覧の見出しの上書き（空なら分類）]', ' */', 'declare(strict_types=1);',
       'function kv_hinmei_list(): array', '{', '    return ' + json.dumps({str(i): [n, g, not off, grp] for i, (n, g, off, grp) in enumerate(terms, 1)}, ensure_ascii=False)
       .replace('{', '[').replace('}', ']').replace('":', '" =>').replace('true', 'true').replace('false', 'false') + ';', '}', '']
open(OUT, 'w', encoding='utf-8').write('\n'.join(php))
print('wrote', os.path.normpath(OUT), len(terms))
