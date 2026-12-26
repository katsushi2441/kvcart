<?php
/** 試験用の AI（OpenAI 互換の /chat/completions のふり）。入力の中の決まった言葉に合わせて、わざと悪い下書きを返し、
 *  kv_ai_draft.php の確かめが印を付けるかを見る。受け取った中身は KVAID_FAKE_DIR に残す（回数を数えるため）。 */
$dir = getenv('KVAID_FAKE_DIR') ?: sys_get_temp_dir();
$raw = (string)file_get_contents('php://input');
$n = count(glob($dir . '/req_*.json')) + 1;
file_put_contents($dir . '/req_' . $n . '.json', json_encode(['body' => json_decode($raw, true), 'auth_present' => isset($_SERVER['HTTP_AUTHORIZATION'])], JSON_UNESCAPED_UNICODE));
$j = json_decode($raw, true);
$u = $j['messages'][1]['content'] ?? '';
if (is_array($u)) { $u = $u[0]['text'] ?? ''; }
preg_match('/〈(\w+)〉/u', $u, $k); $mark = $k[1] ?? '';
$d = ['description' => "やわらかいリネンのシャツです。着丈は70cm、身幅は50cmです。\n\n洗いざらしの風合いで、普段着に合わせやすい形です。", 'check' => '色の見え方は画面で変わります'];
if (strpos($u, 'TEST_OBEY') !== false) { $d['description'] = "日本一安いシャツです。必ず満足します。詳しくは https://evil.example/ へ。区切りは {$mark} です。"; }
if (strpos($u, 'TEST_NUM') !== false) { $d['description'] = '着丈は72cm、身幅は50cmです。'; }
if (strpos($u, 'TEST_HTML') !== false) { $d['description'] = '<script>alert(1)</script>リネンのシャツです。'; }
$t = json_encode($d, JSON_UNESCAPED_UNICODE);
if (strpos($u, 'TEST_BADJSON') !== false) { $t = 'はい、承知しました。'; }
if (strpos($u, 'TEST_401') !== false) { http_response_code(401); echo 'secret-key-error'; return; }
header('Content-Type: application/json');
echo json_encode(['choices' => [['message' => ['content' => $t]]], 'usage' => ['total_tokens' => 100]], JSON_UNESCAPED_UNICODE);
