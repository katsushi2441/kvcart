<?php
/** ブログ・ガイドを AI が読む窓口（/guide/mcp）の試験用ルーター（2026-12-22）。
 *  記事は KV_TEST_DATA（試験が作る一時フォルダ）の guides/、DB は本番の写し（outputs/docs_test/shop.sqlite）を読むだけ。 */
define('KV_DATA', getenv('KV_TEST_DATA'));
define('KV_DB', __DIR__ . '/../outputs/docs_test/shop.sqlite');
define('KV_ORIGIN', getenv('KV_TEST_ORIGIN') ?: 'http://127.0.0.1:18998');
require __DIR__ . '/router.php';
