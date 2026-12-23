<?php
/**
 * 注文の経路（2026-12-04 ユーザー指示「メーカー別の受注などの受注のデータのところに、注文の経路を表示してほしい」）。
 *
 * 外から来たとき（参照元が外のサイト・広告やメールの印が付いた URL）に、入口をクッキー kv_ent に覚える（30日）。
 * 注文のとき、そのクッキーから経路を決めて orders.channel・orders.channel_detail に書く。Kurage BI Base が読む。
 * 経路の分け方は Kurage BI Base の「来た人」（kbibase/collectors/site_traffic.py の channel()）と同じ。
 *  - 入口は「最後に外から来たとき」。サイトの中を回っているあいだ・参照元なしで開き直したときは書き換えない
 *    （30日たっていれば、参照元なしの開き直しを「直接」として入れ直す）。
 *  - セッション（サーバーのファイル）ではなくクッキーに持つ。来た人ごとにファイルが増えないように（heteml はファイル数に上限がある）。
 *  - クッキーには URL の印（gclid 等の有無・ref=）と参照元のホスト名だけを入れ、個人の分かるものは入れない。
 */
declare(strict_types=1);

const KV_ENT_COOKIE = 'kv_ent';
// メールの画面・アプリ（Gmail・Yahoo!メール・Outlook）の参照元。kbibase/collectors/site_traffic.py の MAIL_HOSTS と同じ
const KV_MAIL_HOSTS = '/^(mail\.google\.com|inbox\.google\.com|com\.google\.android\.gm|([a-z0-9-]+\.)*mail\.yahoo\.co\.jp|jp\.co\.yahoo\.android\.ymail|outlook\.(live|office|office365)\.com|com\.microsoft\.office\.outlook)$/';
const KV_ENT_DAYS = 30;

function kv_ent_hosts(): array
{
    $h = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    return array_values(array_unique(array_filter([$h, preg_replace('/^www\./', '', $h), 'www.' . preg_replace('/^www\./', '', $h)])));
}

/** 店のページを開くたびに呼ぶ（出力より前）。外から来たときだけ入口を覚え直す */
function kv_entry_touch(): void
{
    if (PHP_SAPI === 'cli' || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || (function_exists('kv_is_admin') && kv_is_admin())) { return; }
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua === '' || preg_match('/bot|crawl|spider|slurp|mediapartners|curl|wget|python|httpclient|scrapy|headless|phantom|selenium|playwright|puppeteer|facebookexternalhit|monitoring|uptime|Google-|Storebot|AdsBot|claude|anthropic|perplexity/i', $ua)) { return; }
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    $rh = strtolower((string)parse_url($ref, PHP_URL_HOST));
    $marked = (bool)preg_match('/[?&#](gclid|gbraid|wbraid|gad_source|srsltid|ref|utm_source)=/i', $uri);
    $external = $rh !== '' && !in_array($rh, kv_ent_hosts(), true);
    $old = kv_entry_get();
    $stale = !$old || (time() - (int)($old['t'] ?? 0)) > KV_ENT_DAYS * 86400;
    if ($marked && $rh !== '' && !$external) { $marked = false; }   // サイトの中のリンクに付けた印（?ref=guide-… 等）は入口にしない
    if (!$marked && !$external && !$stale) { return; }
    if (!$marked && !$external && $old && $rh !== '') { return; }   // サイトの中を回っているだけ
    // URL は印だけ残す（gclid の値・その他の引数は捨てる）
    $keep = [];
    if (preg_match_all('/[?&#](gclid|gbraid|wbraid|gad_source|srsltid|utm_source|ref)=([^&#]*)/i', $uri, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $k = strtolower($x[1]);
            $keep[] = $k . '=' . (in_array($k, ['ref', 'utm_source'], true) ? substr(rawurldecode($x[2]), 0, 60) : '1');
        }
    }
    $v = ['u' => implode('&', $keep), 'h' => substr($rh, 0, 80), 't' => time()];
    $raw = rtrim(strtr(base64_encode((string)json_encode($v, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    if (!headers_sent()) {
        setcookie(KV_ENT_COOKIE, $raw, ['expires' => time() + KV_ENT_DAYS * 86400,
            'path' => (defined('KV_BASE') && KV_BASE !== '') ? KV_BASE : '/',
            'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
    }
    $_COOKIE[KV_ENT_COOKIE] = $raw;
}

function kv_entry_get(): ?array
{
    $raw = (string)($_COOKIE[KV_ENT_COOKIE] ?? '');
    if ($raw === '' || strlen($raw) > 600) { return null; }
    $j = json_decode((string)base64_decode(strtr($raw, '-_', '+/')), true);
    return is_array($j) ? $j : null;
}

/**
 * 入口から経路を決める。[経路, くわしく]。kbibase/collectors/site_traffic.py の channel() と同じ順番・同じ名前。
 */
function kv_channel_of(?array $e): array
{
    if (!$e) { return ['（記録なし）', '']; }
    $q = '&' . strtolower((string)($e['u'] ?? ''));
    $h = strtolower((string)($e['h'] ?? ''));
    $refv = preg_match('/&ref=([^&]*)/', $q, $m) ? $m[1] : '';
    $site = in_array($h, kv_ent_hosts(), true);
    $AI = ['chatgpt.com', 'chat.openai.com', 'perplexity.ai', 'www.perplexity.ai', 'gemini.google.com', 'copilot.microsoft.com', 'copilot.com', 'claude.ai', 'duck.ai'];
    $X = ['t.co', 'x.com', 'twitter.com', 'mobile.twitter.com'];
    $OWN = ['exbridge.jp', 'www.exbridge.jp', 'kurage.exbridge.jp', 'kappstore.exbridge.jp', 'xb4g.com', 'www.xb4g.com', 'proto.exbridge.jp', 'exdirect.net', 'www.exdirect.net', 'katsushi2441.github.io', 'xdirect.ocnk.net'];
    $osearch = '/search|duckduckgo|ecosia|nifty|biglobe|docomo|goo\.ne\.jp|naver|baidu/';
    if (preg_match('/&(gclid|gbraid|wbraid|gad_source)=/', $q)) { return ['Google 広告', '']; }
    if (strpos($q, '&srsltid=') !== false) {
        if (strpos($h, 'yahoo') !== false) { return ['Yahoo 検索', '']; }
        if (strpos($h, 'bing.com') !== false) { return ['Bing 検索', '']; }
        if ($site) { return ['サイトの中（続き）', '']; }
        if ($h !== '' && !preg_match('/(^|\.)google\./', $h) && preg_match('/search|duckduckgo|ecosia|nifty|biglobe|docomo|goo\.ne\.jp|naver|baidu|rakuten/', $h)) { return ['その他の検索', $h]; }
        return ['Google 商品の無料掲載', ''];
    }
    // メールの画面・アプリから開いたリンク（Gmail は mail.google.com・Android の Gmail は android-app://com.google.android.gm）は
    // 「.google.」を含むので Google 検索に数えていた（2026-12-13 注文35: 会員メールのログインリンクから来た常連が Google 検索になった）
    if (preg_match(KV_MAIL_HOSTS, $h)) { return ['メール', $refv !== '' ? $refv : $h]; }
    if (in_array($h, $AI, true) || strpos($q, 'utm_source=chatgpt.com') !== false || strpos($q, 'utm_source=openai') !== false) { return ['AI（ChatGPT など）', $h ?: 'utm_source']; }
    if (preg_match('/(^|\.)google\./', $h)) { return ['Google 検索', '']; }
    if (strpos($h, 'yahoo') !== false) { return ['Yahoo 検索', '']; }
    if (strpos($h, 'bing.com') !== false) { return ['Bing 検索', '']; }
    if (in_array($h, $X, true)) { return ['X', $refv]; }
    if (strpos($refv, 'mail-') === 0) { return ['メール', $refv]; }
    if ($site) { return ['サイトの中（続き）', '']; }
    if (in_array($h, $OWN, true)) { return ['自社サイトから', $h . ($refv !== '' ? ' ref=' . $refv : '')]; }
    if ($h !== '' && preg_match($osearch, $h)) { return ['その他の検索', $h]; }
    if ($h !== '') { return ['その他のサイト', $h]; }
    if ($refv !== '') { return ['ref 付きリンク', $refv]; }
    return ['直接（参照元なし）', ''];
}
