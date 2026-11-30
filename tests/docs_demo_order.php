<?php
/** 紹介記事・動画の画面用に、試験の DB（outputs/docs_test）に架空の会社の注文を作り、書類をそろえる（2026-11-30）。本番には触らない。
 *   php -d sendmail_path="tee -a outputs/docs_test/mail.log >/dev/null" tests/docs_demo_order.php [invoice]  → 確認ページの URL を出す
 *   invoice を付けると、振込先を案内した直後（請求書だけ）で止める */
define('KV_DATA', __DIR__ . '/../outputs/docs_test'); define('KV_DB', KV_DATA . '/shop.sqlite'); define('KV_ORIGIN', 'https://www.exdirect.net');   // 書類と案内の文に出る店のアドレスを本番と同じに（画面は手元のサーバーで開く）
require __DIR__ . '/../public/kv_shop.php';
// 手元の kv_config.php には振込先・登録番号が無い。画面写真で本番と同じ請求書にするときは、リポジトリの外の JSON（KV_DEMO_SHOP）から入れる
if (getenv('KV_DEMO_SHOP') && is_file(getenv('KV_DEMO_SHOP'))) {
    foreach ((json_decode((string)file_get_contents(getenv('KV_DEMO_SHOP')), true) ?: []) as $k => $v) { $KV_SHOP[$k] = (string)$v; }
}
require __DIR__ . '/../public/kv_lib.php'; require __DIR__ . '/../public/kv_ui.php';
require __DIR__ . '/../public/kv_order.php'; require_once __DIR__ . '/../public/kv_purchase.php';
if (defined('KV_SMTP')) { exit("KV_SMTP があるので止める\n"); }
$d = kv_db();
$p = $d->query("SELECT * FROM products WHERE id=5275")->fetch();   // CP-20L-122H キャッチパレットトラック（表示用）
$code = 'DEMO-' . date('His');
$unit = (int)$p['price']; $qty = 1; $amt = $unit * $qty; $tax = (int)round($amt * 0.1);
$d->prepare("INSERT INTO orders (code,created_at,name,company,department,email,zip,address,payment,subtotal,tax,shipping,total,f_received,received_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1,?)")
  ->execute([$code, date('Y-m-d H:i:s', strtotime('-2 days')), '海月 花子', 'くらげ工業株式会社', '総務部', 'demo@example.invalid', '460-0000', '愛知県名古屋市', 'bank', $amt, $tax, 0, $amt + $tax, date('Y-m-d H:i:s')]);
$id = (int)$d->lastInsertId();
$d->prepare('INSERT INTO order_items (order_id,product_id,name,model_number,unit,qty,amount,tax) VALUES (?,?,?,?,?,?,?,?)')->execute([$id, $p['id'], $p['name'], $p['model_number'], $unit, $qty, $amt, $tax]);
[$s, $b] = kv_mail_render($id, 'stock_ok');
$b = str_replace('〇', '3', $b);
kv_mail_send_text($id, 'demo@example.invalid', '', $s, $b, 'received');
if (($argv[1] ?? '') === 'invoice') { kv_docs_sync($id); echo kv_order_view_url($id), "\n"; exit; }
kv_order_flag($id, 'paid', true, false);
kv_purchase_schema();
$d->prepare('INSERT INTO purchase_orders (order_id,supplier,po_no,created_at,sent_at,sent_to,cc,subject,body,lines,comment,total,ok) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1)')
  ->execute([$id, 'DEMO', 'DEMO' . $id, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), 'x@example.invalid', '', 's', 'b', '[]', '', 1]);
kv_docs_sync($id);
echo kv_order_view_url($id), "\n";
foreach (kv_docs_issued($id) as $t => $r) { echo $t, ' ', KV_DATA . '/docs/' . $r['file'], "\n"; }
