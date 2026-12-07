<?php
// 管理画面の検索の試験（読むだけ）。 php tests/admin_search_test.php [公開フォルダ]
// 全角・半角、空白、ハイフンの違い、数字だけの型番、受注の商品名・型番・送り状番号で探せるかを見る。
chdir($argv[1] ?? __DIR__ . '/../public');
require 'kv_shop.php'; require 'kv_lib.php'; require 'kv_order.php'; require_once 'kv_member.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
foreach (glob('kv_admin_*.php') as $f) require_once $f;
$d = kv_db(); $ng = 0;
$cnt = function (string $sql, array $a) use ($d) { $st = $d->prepare($sql); $st->execute($a); return (int)$st->fetchColumn(); };
$say = function (string $label, int $n, bool $ok) use (&$ng) { if (!$ok) $ng++; echo ($ok ? 'OK ' : 'NG ') . "$label → {$n}件\n"; };
// 商品（一覧・在庫・CSV・価格改定で共通）
$p = $d->query("SELECT id,name,model_number FROM products WHERE model_number LIKE 'SWA-______' AND name GLOB '[0-9][0-9][0-9][0-9][0-9][0-9] *' LIMIT 1")->fetch();
if ($p) {
  $num = substr($p['model_number'], 4);
  foreach ([$num, mb_convert_kana($num, 'N'), $p['model_number'], strtolower(str_replace('-', '', $p['model_number'])), (string)$p['id'], '精和 ' . $num] as $q) {
    [$w, $a] = kv_admin_pfilter(['q' => $q]);
    $n = $cnt("SELECT COUNT(*) FROM products WHERE $w", $a);
    $hit = $cnt("SELECT COUNT(*) FROM products WHERE $w AND id=" . (int)$p['id'], $a);
    $say("商品 q=$q", $n, $hit === 1 || $q === '精和 ' . $num);
  }
}
// 受注
$o = $d->query("SELECT o.id,o.code,o.name,o.tel,o.tracking,(SELECT name FROM order_items i WHERE i.order_id=o.id LIMIT 1) item FROM orders o WHERE o.hidden=0 AND o.name LIKE '%　%' ORDER BY o.id DESC LIMIT 1")->fetch();
if ($o) {
  $qs = [$o['code'], str_replace('　', '', $o['name']), str_replace('　', ' ', $o['name']), mb_substr((string)$o['item'], 0, 6)];
  if ($o['tel']) { $qs[] = preg_replace('/\D/', '', $o['tel']); }
  if ($o['tracking']) { $qs[] = preg_replace('/\D/', '', $o['tracking']); }
  foreach ($qs as $q) { $r = kv_orders(['q' => $q, 'show_hidden' => 1], 1, 500); $hit = in_array((int)$o['id'], array_map(fn($x) => (int)$x['id'], $r['items'] ?? $r['rows'] ?? []), true); $say("受注 q=$q", (int)($r['total'] ?? 0), $hit); }
}
// 会員・顧客・お問い合わせ・ブラックリスト・在庫の履歴・再入荷（SQL が通るかと件数）
$m = $d->query("SELECT name,tel FROM members WHERE name LIKE '%　%' AND tel LIKE '%-%' LIMIT 1")->fetch();
if ($m) foreach ([str_replace('　', '', $m['name']), str_replace('-', '', $m['tel'])] as $q) { [$w, $a] = kv_like_where($q, ['name', 'name_kana', 'company', 'email', 'tel', 'address1']); $n = $cnt("SELECT COUNT(*) FROM members WHERE $w", $a); $say("会員 q=(氏名/電話を詰めた形)", $n, $n >= 1); }
[$w, $a] = kv_like_where('平塚', ['name', 'name_kana', 'company', 'email', 'tel', 'address']); $say('顧客 q=平塚', $cnt("SELECT COUNT(*) FROM orders WHERE email<>'' AND $w", $a), true);
[$w, $a] = kv_admin_inq_filter(['q' => '見積 価格']); $say('お問い合わせ q=見積 価格', $cnt("SELECT COUNT(*) FROM inquiries WHERE $w", $a), true);
[$w, $a] = kv_like_where('test', ['email', 'name', 'tel', 'address', 'ip', 'memo']); $say('ブラックリスト q=test', $cnt("SELECT COUNT(*) FROM blacklist WHERE $w", $a), true);
[$w, $a] = kv_admin_stocklog_filter(['q' => '220400']); $say('在庫の履歴 q=220400', $cnt("SELECT COUNT(*) FROM stock_log WHERE $w", $a), true);
[$w, $a] = kv_like_where('220400', ['r.email', 'p.name', 'p.model_number']); $say('再入荷 q=220400', $cnt("SELECT COUNT(*) FROM restock_requests r JOIN products p ON p.id=r.product_id WHERE $w", $a), true);
echo $ng ? "NG {$ng}件\n" : "全部OK\n"; exit($ng ? 1 : 0);
