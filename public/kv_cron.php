<?php
/**
 * Kurage Vibe-Cart — 定期の処理（コマンドラインだけ・2026-11-30）。kdeck のゴール kvcart-cart-abandon が SSH で1時間ごとに流す。
 *   php kv_cron.php            … 入力途中で止まったお客様への案内（kv_data/cart_abandon_mail.on があるときだけ送る）
 *   php kv_cron.php --dry      … 送る予定の一覧を出すだけ
 * 結果は1行の JSON（最後の行）。
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(__DIR__);
require __DIR__ . '/kv_shop.php';
require __DIR__ . '/kv_lib.php';
require_once __DIR__ . '/kv_session.php';
require_once __DIR__ . '/kv_ui.php';
require __DIR__ . '/kv_order.php';
require __DIR__ . '/kv_stripe.php';
require_once __DIR__ . '/kv_cart.php';
$dry = in_array('--dry', $argv, true);
$res = kv_cart_draft_run(!$dry);
$sum = [];
foreach ($res as $r) { $sum[$r['result']] = ($sum[$r['result']] ?? 0) + 1; }
if ($dry || !is_file(KV_DATA . '/cart_abandon_mail.on')) {
    foreach ($res as $r) { if ($r['result'] === 'would send') { echo "---- #{$r['id']} {$r['at']} {$r['total']}円\n{$r['subject']}\n\n{$r['body']}\n"; } }
}
echo json_encode(['ok' => true, 'mail_on' => is_file(KV_DATA . '/cart_abandon_mail.on'), 'dry' => $dry, 'count' => $sum], JSON_UNESCAPED_UNICODE), "\n";
