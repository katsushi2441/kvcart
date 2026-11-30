<?php
/** 書類（請求書・納品書・領収書）とお客様の確認ページの試験用ルーター（2026-11-30）。本番の DB の写し（outputs/docs_test/shop.sqlite）を使う。
 *   php -d sendmail_path="tee -a outputs/docs_test/mail.log >/dev/null" -S 127.0.0.1:<port> -t public tests/router_docs.php
 * メールは送らずに mail.log へ書き出す（kv_config.php に KV_SMTP が無いときだけ）。 */
define('KV_DATA', __DIR__ . '/../outputs/docs_test');
define('KV_DB', KV_DATA . '/shop.sqlite');
define('KV_ORIGIN', getenv('KV_TEST_ORIGIN') ?: 'http://127.0.0.1:18998');
require __DIR__ . '/router.php';
