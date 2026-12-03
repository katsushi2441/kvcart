<?php
/** 公開前の確認用パスワードの試験用ルーター（2026-12-03）。outputs/preview_test/（DB の写し）を使う。
 *   php -S 127.0.0.1:<port> -t public tests/router_preview.php */
define('KV_DATA', __DIR__ . '/../outputs/preview_test');
define('KV_DB', KV_DATA . '/shop.sqlite');
require __DIR__ . '/router.php';
