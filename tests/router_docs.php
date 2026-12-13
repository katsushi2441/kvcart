<?php
/** 書類（請求書・納品書・領収書）とお客様の確認ページの試験用ルーター（2026-11-30）。本番の DB の写し（outputs/docs_test/shop.sqlite）を使う。
 *   php -d sendmail_path="tee -a outputs/docs_test/mail.log >/dev/null" -S 127.0.0.1:<port> -t public tests/router_docs.php
 * メールは送らずに mail.log へ書き出す（kv_config.php に KV_SMTP が無いときだけ）。 */
define('KV_DATA', __DIR__ . '/../outputs/docs_test');
define('KV_DB', KV_DATA . '/shop.sqlite');
define('KV_ORIGIN', getenv('KV_TEST_ORIGIN') ?: 'http://127.0.0.1:18998');
// 画面を撮るとき、サブパス（/exdirect/img/…）の画像もそのまま出す（ロゴ・マスコットが欠けないように）
$sp = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
if (preg_match('#^/exdirect(/img/.+)$#', $sp, $m) && is_file(__DIR__ . '/../public' . $m[1])) {
    $f = __DIR__ . '/../public' . $m[1];
    $types = ['svg' => 'image/svg+xml', 'webp' => 'image/webp', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'ico' => 'image/x-icon'];
    header('Content-Type: ' . ($types[strtolower(pathinfo($f, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
    readfile($f);
    return true;
}
// 管理画面も写しの DB で開く（2026-12-13 商品の評価の試験）。router.php は実在ファイルに false を返すが、
// ここから require しただけでは false が組み込みサーバーに届かず空のページになるので、この中で読み込む（KV_DATA・KV_DB は上の写しのまま）
if ($sp === '/admin.php' || $sp === '/exdirect/admin.php') {
    require __DIR__ . '/../public/admin.php';
    return true;
}
require __DIR__ . '/router.php';
