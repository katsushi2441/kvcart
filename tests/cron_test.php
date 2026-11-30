<?php
/** 試験用: 本番 DB の写し（outputs/docs_test）で kv_cron.php を流す（2026-11-30）。 */
define('KV_DATA', __DIR__ . '/../outputs/docs_test'); define('KV_DB', KV_DATA . '/shop.sqlite'); define('KV_ORIGIN', 'http://127.0.0.1:18998/exdirect');
$argv = $argv ?? []; require __DIR__ . '/../public/kv_cron.php';
