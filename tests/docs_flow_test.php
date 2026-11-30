<?php
/** 書類の発行の通し試験（2026-11-30）。本番 DB の写し outputs/docs_test/shop.sqlite で、架空の注文を作って流れを確かめる。
 *   php -d sendmail_path="tee -a outputs/docs_test/mail.log >/dev/null" tests/docs_flow_test.php
 * メールは mail.log に書き出すだけ（kv_config.php に KV_SMTP が無いこと）。 */
define('KV_DATA', __DIR__ . '/../outputs/docs_test');
define('KV_DB', KV_DATA . '/shop.sqlite');
define('KV_ORIGIN', 'http://127.0.0.1:18998');
$_SERVER['HTTP_HOST'] = '127.0.0.1:18998';
require __DIR__ . '/../public/kv_shop.php';
require __DIR__ . '/../public/kv_lib.php';
require __DIR__ . '/../public/kv_ui.php';
require __DIR__ . '/../public/kv_order.php';
require_once __DIR__ . '/../public/kv_purchase.php';
if (defined('KV_SMTP')) { exit("KV_SMTP があるので止める（本物のメールが出る）\n"); }
$ok = []; $chk = function ($c, $m) use (&$ok) { echo ($c ? 'OK  ' : 'NG  ') . $m . "\n"; $ok[] = (bool)$c; };
$d = kv_db();
$docs = fn($oid) => array_map(fn($r) => substr($r['issued_at'], 0, 10) . '/' . $r['source'], kv_docs_issued($oid));

// 1. 既存の注文（本番の写し）: 023790 銀行振込・振込先の案内・請求書を添付して送った・入金・発注済
$o90 = (int)$d->query("SELECT id FROM orders WHERE code='023790'")->fetchColumn();
kv_docs_sync($o90); $x = $docs($o90); print_r($x);
$chk(isset($x['invoice'], $x['delivery'], $x['receipt']), '023790: 請求書・納品書・領収書がそろう');
$chk(($x['invoice'] ?? '') === '2026-11-30/auto', '023790: 請求書の発行日は、請求書を添付して送った 11/30');
// 023792 カード・仮売上・発注済
$o92 = (int)$d->query("SELECT id FROM orders WHERE code='023792'")->fetchColumn();
kv_docs_sync($o92); $x = $docs($o92); print_r($x);
$chk(isset($x['invoice'], $x['delivery']) && !isset($x['receipt']), '023792: カードは発注済で請求書・納品書、売上確定前は領収書なし');

// 2. 架空の銀行振込の注文を作る
$run = date('His');
$mk = function (string $code, string $pay) use ($d, $run) {
    $code .= '-' . $run;
    $d->prepare("INSERT INTO orders (code,created_at,name,company,email,payment,subtotal,tax,shipping,total,f_received,received_at) VALUES (?,?,?,?,?,?,?,?,?,?,1,?)")
      ->execute([$code, date('Y-m-d H:i:s'), '試験 太郎', '試験商事株式会社', 'docs-test@example.invalid', $pay, 10000, 1000, 0, 11000, date('Y-m-d H:i:s')]);
    $id = (int)$d->lastInsertId();
    $d->prepare('INSERT INTO order_items (order_id,product_id,name,model_number,unit,qty,amount,tax) VALUES (?,?,?,?,?,?,?,?)')->execute([$id, 0, '試験の商品 ABC-1', 'TST-ABC-1', 10000, 1, 10000, 1000]);
    return $id;
};
$b = $mk('TDOC-B1', 'bank');
kv_mail_send($b, 'order_received');
$chk(kv_docs_issued($b) === [], '銀行振込: 注文の受付メールだけでは書類は出ない');
$log = (string)@file_get_contents(KV_DATA . '/mail.log');
$chk(strpos($log, '/order?t=') !== false, '受付メールに確認ページの URL が入る');
[$s, $bd] = kv_mail_render($b, 'stock_ok');
// 手元の kv_config.php には口座が無い（本番は shop.bank_account に口座番号）。本番と同じ形の口座の行に差し替える
$bd = str_replace('振込先は、在庫と納期を確認したあとメールでご案内します。', "銀行名：試験銀行\n口座種別：普通\n口座番号：1234567", $bd);
kv_mail_send_text($b, 'docs-test@example.invalid', '', $s, str_replace('〇', '3', $bd), 'received');
$x = $docs($b);
$chk(isset($x['invoice']) && !isset($x['delivery']) && !isset($x['receipt']), '銀行振込: 振込先の案内を送ると請求書だけ出る');
kv_order_flag($b, 'paid', true, false);
$x = $docs($b);
$chk(isset($x['receipt']) && !isset($x['delivery']), '銀行振込: 入金の印で領収書が出る（発注前は納品書なし）');
kv_purchase_schema();
$d->prepare('INSERT INTO purchase_orders (order_id,supplier,po_no,created_at,sent_at,sent_to,cc,subject,body,lines,comment,total,ok) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1)')
  ->execute([$b, 'TST', 'TSTB1-' . $run, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), 'x@example.invalid', '', 's', 'b', '[]', '', 1, ]);
kv_docs_sync($b);
$x = $docs($b);
$chk(isset($x['delivery']), '銀行振込: 発注済で納品書が出る');
// 発行済みは変わらない（2回目の同期で作り直さない）
$f1 = kv_docs_issued($b)['invoice']['file']; kv_docs_sync($b); $chk(kv_docs_issued($b)['invoice']['file'] === $f1, '同期を繰り返しても発行済みの PDF は作り直さない');
$pdf = file_get_contents(KV_DATA . '/docs/' . $f1);
$chk(strncmp($pdf, '%PDF', 4) === 0 && strlen($pdf) > 2000, '請求書は PDF として保存されている（' . strlen($pdf) . ' バイト）');

// 3. 架空のカードの注文（仮売上）
$c = $mk('TDOC-C1', 'stripe');
$d->prepare("UPDATE orders SET auth_status='authorized', auth_amount=11000 WHERE id=?")->execute([$c]);
kv_docs_sync($c);
$chk(kv_docs_issued($c) === [], 'カード: 発注前は書類なし');
$d->prepare('INSERT INTO purchase_orders (order_id,supplier,po_no,created_at,sent_at,sent_to,cc,subject,body,lines,comment,total,ok) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1)')
  ->execute([$c, 'TST', 'TSTC1-' . $run, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), 'x@example.invalid', '', 's', 'b', '[]', '', 1]);
kv_docs_sync($c); $x = $docs($c);
$chk(isset($x['invoice'], $x['delivery']) && !isset($x['receipt']), 'カード: 発注済で請求書・納品書（領収書はまだ）');
$d->prepare("UPDATE orders SET auth_status='captured', auth_done_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $c]);
kv_order_flag($c, 'paid', true, false);   // kv_stripe_capture と同じ
$chk(isset($docs($c)['receipt']), 'カード: 売上の確定（入金の印）で領収書');

// 4. 添付して送った書類はそのまま保存（宛名を変えた領収書）
$a = $mk('TDOC-A1', 'bank');
$d->prepare("UPDATE orders SET f_paid=1, paid_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $a]);
$rc = kv_doc_pdf($a, 'receipt', ['atena' => '別の宛名株式会社']);
kv_mail_send_text($a, 'docs-test@example.invalid', '', '領収書', '領収書を添付します。', 'other', [kv_doc_filename($a, 'receipt') => $rc]);
$r = kv_docs_issued($a)['receipt'] ?? null;
$chk($r && $r['source'] === 'mail' && file_get_contents(KV_DATA . '/docs/' . $r['file']) === $rc, '添付して送った領収書を、そのまま発行済みとして保存');

// 5. キャンセル
$k = $mk('TDOC-K1', 'bank');
$d->prepare("UPDATE orders SET cancelled=1, f_paid=1, paid_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $k]);
kv_docs_sync($k);
$chk(kv_docs_issued($k) === [], 'キャンセルした注文は書類を出さない');

file_put_contents(KV_DATA . '/urls.txt', implode("\n", [kv_order_view_url($b), kv_order_view_url($c), kv_order_view_url($o92), kv_order_view_url($k)]) . "\n");
echo "\n" . (in_array(false, $ok, true) ? '失敗あり' : 'すべて OK') . '（' . count($ok) . '件）' . "\n";
