<?php
// kvcart の軽いセッション（csrf・kv_seen・kv_form_time_* だけ）を消す（2026-12-07）。
// 12/3 に kv_seen（最近見た商品）を入れてから、クローラーのセッションが 70〜79 バイトになり、
// 46バイト未満だけを消す掃除にかからず 1日5〜6万個たまって heteml のファイル数上限（約100万）に達した。
// カート・ログイン・注文・決済途中など、ほかのキーが1つでもあるものは残す。
// php sweep_light_sessions.php <sessions dir> <何時間より古い> [--delete]
$dir = $argv[1]; $hours = (float)$argv[2]; $del = in_array('--delete', $argv, true);
$old = time() - (int)($hours * 3600); $light = 0; $kept = 0; $gone = 0;
$h = opendir($dir);
while (($f = readdir($h)) !== false) {
    if (strncmp($f, 'sess_', 5) !== 0) { continue; }
    $p = "$dir/$f"; $st = @stat($p);
    if (!$st || $st['mtime'] >= $old) { continue; }
    if ($st['size'] > 400) { $kept++; continue; }
    $s = (string)@file_get_contents($p);
    preg_match_all('/(?:^|[;}])([A-Za-z0-9_]+)\|/', $s, $m);
    $ok = true;
    foreach ($m[1] as $k) {
        if ($k !== 'csrf' && $k !== 'kv_seen' && strncmp($k, 'kv_form_time_', 13) !== 0) { $ok = false; break; }
    }
    if (!$ok) { $kept++; continue; }
    $light++;
    if ($del && @unlink($p)) { $gone++; }
}
echo "軽いセッション $light 個（削除 {$gone}）・残す {$kept} 個\n";
