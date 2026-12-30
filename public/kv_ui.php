<?php
/**
 * Kurage Vibe-Cart — 共通のガワとCSS。
 *
 * ライトテーマ固定（白＋ティール #0a9a8f ＋濃紺 #12202f）。
 * スマホ幅で崩れないよう、グリッドは minmax(0,…)、表は横スクロール箱に入れる。
 */
declare(strict_types=1);

/** 正本の起点（https://www.exdirect.net）。KV_ORIGIN が無ければ開かれたドメイン＋KV_BASE。 */
function kv_base_url(): string
{
    return defined('KV_ORIGIN') ? rtrim(KV_ORIGIN, '/')
                                : 'https://' . ($_SERVER['HTTP_HOST'] ?? 'exbridge.jp') . KV_BASE;
}

/** OGP・構造化データ用の絶対URL（img/… の相対パスは X や検索エンジンが読めない）。 */
function kv_abs(string $u): string
{
    if ($u === '') { return ''; }
    if (preg_match('#^https?://#', $u)) { return $u; }
    return kv_base_url() . '/' . ltrim($u, '/');
}

/** 代引きはやっていない（2026-11-15 ユーザー確認）。おちゃのこ時代の説明に残る【代引可】【代引不可】は出さない
 *  （2026-12-20 ユーザー指示「【代引可】って書いてあるのは全部消したい」。DB の説明からも消した。取り込み直しで戻っても出ないように表示でも消す） */
function kv_clean_desc(string $html): string
{
    return str_replace(['【代引可】', '【代引不可】'], '', $html);
}

/** 商品ページの OGP の画像。紙の本（<slug>_paper_cover.jpg は縦長）は、横長の <slug>_paper_ogp.jpg があればそれを使う
 *  （2026-12-25 ユーザー指示「紙の本のOGPも横長にして」。画像は scripts/make_paperbook_ogp.py が作る）。無ければ今までどおり商品の写真 */
function kv_product_og(string $image): string
{
    if (!preg_match('#([a-z0-9-]+)_paper_cover\.jpg$#', $image, $m)) { return $image; }
    $og = 'img/' . $m[1] . '_paper_ogp.jpg';
    return is_file(__DIR__ . '/' . $og) ? $og : $image;
}

function kv_head(string $title, string $desc = '', string $path = '/', array $extra = []): void
{
    // 管理画面（admin.php は KV_ADMIN を定義する）は、お店の見た目を使わない（2026-11-17 ユーザー指示
    // 「管理画面にお店のヘッダー・安さの理由・会社概要はいらない。表と裏は使う人が違うので、まったく違う画面に」）
    if (defined('KV_ADMIN')) { kv_admin_head($title); return; }
    // canonical の置き場所。kv_config.php で KV_ORIGIN（例 https://www.exdirect.net）を決めていれば、
    // どのドメイン（www無し・デモのサブパス）で開いても正本のURLを指す（2026-11-15）
    $url = defined('KV_ORIGIN') ? rtrim(KV_ORIGIN, '/') . $path
                                : 'https://' . ($_SERVER['HTTP_HOST'] ?? 'exbridge.jp') . KV_BASE . $path;
    $site = kv_shop('name');
    $og = kv_abs((string)($extra['image'] ?? '')) ?: kv_abs('img/brand/og-default.png');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . kv_e($title) . '｜' . kv_e($site) . '</title>'
       . '<meta name="description" content="' . kv_e($desc) . '">'
       . '<link rel="canonical" href="' . kv_e($url) . '">'
       . '<link rel="icon" href="' . kv_e(kv_url('img/brand/favicon.png')) . '" type="image/png">'
       . '<link rel="apple-touch-icon" href="' . kv_e(kv_url('img/brand/favicon.png')) . '">'
       . '<meta property="og:type" content="' . ($extra['og_type'] ?? 'website') . '">'
       . '<meta property="og:site_name" content="' . kv_e($site) . '">'
       . '<meta property="og:title" content="' . kv_e($title) . '">'
       . '<meta property="og:description" content="' . kv_e($desc) . '">'
       . '<meta property="og:url" content="' . kv_e($url) . '">'
       . ($og ? '<meta property="og:image" content="' . kv_e($og) . '">' : '')
       . '<meta name="twitter:card" content="summary_large_image">';
    if (!empty($extra['jsonld'])) {
        // JSON_HEX_TAG: < > を \u003C \u003E にする。お客様が書いた文（商品の評価・2026-12-13）に </script> があっても、ここで閉じないように
        echo '<script type="application/ld+json">'
           . json_encode($extra['jsonld'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG)
           . '</script>';
    }
    if (!empty($extra['noindex'])) { echo '<meta name="robots" content="noindex">'; }
    // Google の所有権確認（Merchant Center・Search Console）。kv_config.php の shop.google_site_verification（カンマ区切りで複数可）
    foreach (array_filter(array_map('trim', explode(',', kv_shop('google_site_verification')))) as $gv) {
        echo '<meta name="google-site-verification" content="' . kv_e($gv) . '">';
    }
    // Google 広告のタグ（2026-11-18）。kv_config.php の shop.google_ads_id（AW-…）があるときだけ全ページに置く。
    // 広告から来た人のクリック情報（gclid）を保存するため、購入の計測（注文完了ページ）とは別に全ページで必要
    $aw = trim((string)kv_shop('google_ads_id'));
    if ($aw !== '' && preg_match('/^AW-\d+$/', $aw)) {
        echo '<script async src="https://www.googletagmanager.com/gtag/js?id=' . kv_e($aw) . '"></script>'
           . '<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag("js",new Date());gtag("config",' . json_encode($aw) . ');</script>';
    }
    // アクセス記録（2026-11-16）。人は JavaScript で simpletrack.php に知らせる（ほかのサイトと同じ形）。X-Direct のときだけ
    if (kv_is_xdirect()) {
        echo '<script>(function(){var s=document.createElement("script");s.src="' . kv_url('simpletrack.php')
           . '?url="+encodeURIComponent(location.href)+"&ref="+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s);})();</script>';
    }
    echo kv_css() . '</head><body>';
    kv_header();
}

function kv_css(): string
{
    return '<style>
:root{color-scheme:light}
*{box-sizing:border-box}
body{margin:0;background:#f7f9fc;color:#12202f;font-family:-apple-system,"Segoe UI","Hiragino Sans","Noto Sans JP",sans-serif;line-height:1.7}
a{color:#0a7d75}
.wrap{max-width:1080px;margin:0 auto;padding:18px 16px 64px}
header.site{background:#fff;border-bottom:1px solid #e5ebf1}
header.site .inner{max-width:1080px;margin:0 auto;padding:12px 16px;display:flex;gap:14px;align-items:center;flex-wrap:wrap}
.migrated{margin:18px 0 26px;padding:22px 24px;border-radius:16px;background:linear-gradient(135deg,#0a9a8f,#0b6fa8);color:#fff}.migrated .badge{display:inline-block;margin:0 0 10px;padding:4px 12px;border-radius:999px;background:#fff;color:#0b6fa8;font-weight:800;font-size:13px}.migrated h1{margin:0 0 12px;font-size:28px;line-height:1.4;color:#fff;word-break:keep-all;overflow-wrap:anywhere}.migrated .lead{margin:0 0 14px;font-size:15px;line-height:1.8;text-wrap:pretty}.migrated .lead a{color:#fff;font-weight:800;text-decoration:underline}.migrated .points{margin:0;padding:0;list-style:none;display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px}.migrated .points li{background:rgba(255,255,255,.14);border-radius:10px;padding:12px 14px;font-size:13.5px;line-height:1.6;word-break:keep-all;overflow-wrap:anywhere}.migrated .points b{display:block;font-size:16px;margin-bottom:2px}.migrated .points li span{display:block}.valuebar .ph{display:inline-block}.aiteam{margin:0 0 26px;padding:20px 22px;border-radius:16px;background:#fff;border:1px solid #d8e4ec}.aiteam h2{margin:0 0 14px;font-size:20px;color:#0b6fa8;text-align:center;word-break:keep-all}.aiteam-row{display:grid;grid-template-columns:1fr 64px 1fr 64px 1fr;align-items:stretch;gap:0}.aiteam-card{display:flex;flex-direction:column;align-items:center;text-align:center;padding:16px 12px;border-radius:12px;background:#f3f8fb;border:1px solid #dbe8f0;word-break:keep-all;overflow-wrap:anywhere}.aiteam-card img{display:block;width:120px;height:120px;margin:0 auto 10px}.aiteam-card img.face{border-radius:50%;object-fit:cover;border:3px solid #0b6fa8}.aiteam-card img.mascot{object-fit:contain;background:#fff;border-radius:50%;border:3px solid #0a9a8f;padding:6px;box-sizing:border-box}.aiteam-card .sysname{display:flex;align-items:center;justify-content:center;width:120px;height:120px;margin:0 auto 10px;border-radius:50%;background:linear-gradient(135deg,#0a9a8f,#0b6fa8);color:#fff;font-weight:800;font-size:17px;line-height:1.3;box-sizing:border-box;border:3px solid #fff;box-shadow:0 0 0 3px #0b6fa8}.aiteam-card .role{margin:0;font-size:12.5px;font-weight:800;color:#0a7d74}.aiteam-card .who{margin:2px 0 6px;font-size:18px;font-weight:800;color:#12202f}.aiteam-card .what{margin:0 0 8px;font-size:13.5px;line-height:1.6;color:#3a4a5a}.aiteam-card .what span{display:block}.aiteam-card .xlink{margin-top:auto;font-size:13px;font-weight:800;color:#0b6fa8}.aiteam-card .xlink.none{visibility:hidden}.aiteam-arrow{display:flex;align-items:center;justify-content:center;position:relative}.aiteam-arrow span{position:relative;z-index:1;padding:2px 6px;border-radius:999px;background:#0b6fa8;color:#fff;font-size:12px;font-weight:800}.aiteam-arrow:before{content:"";position:absolute;left:4px;right:10px;top:50%;border-top:3px solid #0b6fa8}.aiteam-arrow:after{content:"";position:absolute;right:2px;top:50%;margin-top:-7px;border:7px solid transparent;border-left:10px solid #0b6fa8;border-right:0}.aiteam-arrow.rev:before{left:10px;right:4px}.aiteam-arrow.rev:after{right:auto;left:2px;border-left:0;border-right:10px solid #0a9a8f}.aiteam-arrow.rev:before{border-color:#0a9a8f}.aiteam-arrow.rev span{background:#0a9a8f}@media (max-width:760px){.aiteam{padding:16px 14px}.aiteam-row{grid-template-columns:1fr}.aiteam-arrow{height:46px}.aiteam-arrow:before,.aiteam-arrow.rev:before{left:50%;right:auto;top:4px;bottom:10px;border-top:0;border-left:3px solid #0b6fa8;margin-left:-1.5px}.aiteam-arrow.rev:before{top:10px;bottom:4px;border-left-color:#0a9a8f}.aiteam-arrow:after{left:50%;right:auto;top:auto;bottom:0;margin:0 0 0 -7px;border:7px solid transparent;border-top:10px solid #0b6fa8;border-bottom:0}.aiteam-arrow.rev:after{left:50%;right:auto;top:0;bottom:auto;margin:0 0 0 -7px;border:7px solid transparent;border-bottom:10px solid #0a9a8f;border-top:0}.aiteam-card{padding:14px 12px}.aiteam-card img,.aiteam-card .sysname{width:96px;height:96px}.aiteam-card .sysname{font-size:14px}}.aicost{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:10px;margin:0 0 14px}.aicost .panel{word-break:keep-all;overflow-wrap:anywhere}.aicost .panel b{display:block;font-size:16px;margin-bottom:4px}.aicost .panel span{display:block;font-size:13.5px;line-height:1.6;color:#4a5a6a}.migrated .ph{display:inline-block}.migrated .oldshop .t{display:block}.migrated .oldshop{margin:14px 0 0;padding:12px 14px;border-radius:10px;background:#fff;color:#12202f;font-size:14px;line-height:1.7}.migrated .oldshop b{display:block;color:#0b6fa8}.migrated .oldshop a{display:inline-block;margin-top:4px;color:#0a7d74;font-weight:800}@media (max-width:640px){.migrated{padding:18px 16px}.migrated h1{font-size:21px}.migrated h1 br{display:none}}
.cfaq{margin-top:28px;background:#f6f9fb;border-top:1px solid #e3eaef}.cfaq .inner{max-width:1100px;margin:0 auto;padding:18px 16px}.cfaq h2{font-size:17px;margin:0 0 10px}.cfaq details{background:#fff;border:1px solid #e3eaef;border-radius:10px;margin:0 0 8px;padding:10px 14px}.cfaq summary{cursor:pointer;font-weight:700;font-size:14.5px}.cfaq details p{margin:8px 0 0;line-height:1.8;font-size:14px}.blogs{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:14px;margin:8px 0 24px}.blog{display:block;background:#fff;border:1px solid #e3eaef;border-radius:12px;overflow:hidden;text-decoration:none;color:#17242b}.blog img{display:block;width:100%;height:auto;aspect-ratio:1200/630;object-fit:cover}.blog .d{display:block;padding:8px 12px 0;font-size:12px;color:#5b6b78}.blog .t{display:block;padding:2px 12px 12px;font-size:14px;font-weight:700;line-height:1.6}.wrap>.lead{font-size:15px;line-height:1.9;margin:6px 0 14px;max-width:900px}.faq h3{font-size:15px;margin:18px 0 4px}.faq p{margin:0 0 6px;line-height:1.8}.card{position:relative}.card .sold{position:absolute;top:8px;left:8px;z-index:1;background:#0a9a8f;color:#fff;font-size:12px;font-weight:700;padding:2px 8px;border-radius:999px}
.campbar{background:#c62828;color:#fff;font-size:14px;line-height:1.6}.campbar .inner{max-width:1080px;margin:0 auto;padding:9px 16px;display:flex;gap:12px;align-items:center}.campbar .inner>b{flex:0 0 auto;background:#fff;color:#c62828;border-radius:999px;padding:2px 12px;font-size:13px}.campbar span{flex:1}.campbar span b{color:#fff3c4}.campbar small{display:block;font-size:12px;opacity:.9}.campbar .campbtn{flex:0 0 auto;background:#ffd54f;color:#3b2a00;font-weight:800;border-radius:8px;padding:8px 14px;text-decoration:none;white-space:nowrap}.campbar .campbtn:hover{background:#ffe082}@media (max-width:640px){.campbar .inner{flex-direction:column;align-items:flex-start;gap:6px;font-size:13px}.campbar .campbtn{align-self:stretch;text-align:center}}.pbadge{display:inline-block;margin:6px 0 2px;padding:3px 12px;background:#c62828;color:#fff;font-weight:800;font-size:14px;border-radius:6px}.descnote{margin:8px 0 0;padding:8px 12px;background:#fff8e1;border:1px solid #f1dfa6;border-radius:6px;font-size:13px;line-height:1.7;color:#4a3b00}.whybuy{display:flex;flex-wrap:wrap;gap:6px;margin:8px 0 4px;padding:0;list-style:none}.whybuy li{background:#eef6f5;border:1px solid #b9ddd8;color:#064e48;border-radius:999px;padding:2px 10px;font-size:12.5px;line-height:1.6}.ordrec{margin:4px 0 6px;font-size:13.5px;color:#064e48}.ordrec b{color:#0a9a8f}.offpct{margin:2px 0 4px;color:#c62828;font-weight:800;font-size:14px}.whyshop{margin:18px 0;padding:16px;border:2px solid #e09a00;border-radius:14px;background:#fffaf0}.whyshop h1{margin:0 0 10px;font-size:19px}.whyshop .g{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:8px}.whyshop .c{background:#fff;border:1px solid #f1dfa6;border-radius:10px;padding:10px 12px;line-height:1.7}.whyshop .c b{display:block;color:#8a5a00;font-size:15px}.whyshop .c span{font-size:13.5px}.whyshop p{margin:10px 0 0;font-size:13.5px}.mindbar{background:#eef8f6;border-bottom:1px solid #cfe8e3;color:#16323a;font-size:13.5px;line-height:1.6}.mindbar .inner{max-width:1080px;margin:0 auto;padding:8px 16px;display:flex;gap:12px;align-items:center}.mindbar .cv{flex:0 0 auto}.mindbar .cv img{display:block;width:54px;height:auto;border-radius:3px;box-shadow:0 1px 4px rgba(0,0,0,.2)}.mindbar .tx{flex:1;min-width:0}.mindbar .lb{background:#0a9a8f;color:#fff;border-radius:999px;padding:1px 10px;font-size:12.5px}.mindbar .bk{display:block;font-weight:700}.mindbar a{color:#0a7d74}.mindbar .go{flex:0 0 auto;background:#0a9a8f;color:#fff;font-weight:800;border-radius:8px;padding:8px 14px;text-decoration:none;white-space:nowrap}.mindbar .go:hover{background:#0b8a80}.mindbar .gos{flex:0 0 auto;display:flex;flex-direction:column;gap:6px}.mindbar .gos .go{text-align:center}.mindbar .go.od{background:#e07a00}.mindbar .go.od:hover{background:#c96d00}@media (max-width:640px){.mindbar .inner{flex-wrap:wrap;font-size:12.5px;gap:8px}.mindbar .cv img{width:44px}.mindbar .tx{flex:1 1 200px}.mindbar .gos{flex:1 1 100%}.mindbar .go{flex:1 1 100%;text-align:center}}.mindpanel .mp{display:flex;gap:16px;align-items:flex-start}.mindpanel .cv{flex:0 0 auto}.mindpanel .cv img{display:block;width:120px;height:auto;border-radius:4px;box-shadow:0 2px 8px rgba(0,0,0,.2)}.mindpanel .tx{flex:1;min-width:0;line-height:1.8}.mindpanel .tx p{margin:0 0 10px}.mindpanel .btn{white-space:normal;max-width:100%;box-sizing:border-box}@media (max-width:640px){.mindpanel .cv img{width:72px}.mindpanel .mp{gap:12px}}.valuebar{background:#fff7e0;border-bottom:1px solid #f1dfa6;color:#4a3b00;font-size:13.5px;line-height:1.6}.valuebar .inner{max-width:1080px;margin:0 auto;padding:8px 16px;display:flex;gap:10px;align-items:baseline}.valuebar .inner>b{flex:0 0 auto;background:#e09a00;color:#fff;border-radius:999px;padding:1px 10px;font-size:12.5px}.valuebar span b{color:#8a5a00}@media (max-width:640px){.valuebar .inner{flex-direction:column;gap:4px;font-size:12.5px}}
.logo{display:flex;align-items:center;flex:0 0 auto}
.logo img{height:36px;width:auto;max-width:100%;object-fit:contain;display:block}
header.site .mascot{height:48px;width:auto;object-fit:contain;flex:0 0 auto}
header.site .inner{gap:10px}header.site .inner>.btn.ghost{padding:8px 8px;font-size:14px}header.site .search{flex-basis:220px}
@media (max-width:960px){header.site .inner{gap:8px 10px;padding:10px 16px}.logo{order:1}.logo img{height:30px}header.site .brand{order:2;flex:1 1 0;min-width:0;font-size:17px;white-space:normal}header.site .brand small{font-size:10px}header.site .mascot{order:3;height:40px}header.site .search{order:4;flex:1 1 100%}header.site .inner>.btn.ghost{order:5;flex:0 0 auto}}
.eta{margin:10px 0;padding:9px 12px;background:#eef8f6;border:1px solid #bfe3dd;border-radius:10px;font-size:14px;line-height:1.7;color:#12202f}.eta>b:first-child{display:inline-block;margin-right:8px;padding:1px 9px;border-radius:99px;background:#0a9a8f;color:#fff;font-size:12px}
.brand{font-weight:900;font-size:19px;color:#12202f;text-decoration:none;white-space:nowrap}
.brand small{display:block;font-weight:500;font-size:11px;color:#6b7a86}
.search{flex:1 1 260px;min-width:0;display:flex;gap:6px}
.search input{flex:1 1 auto;min-width:0;padding:9px 12px;font-size:16px;border:2px solid #cfdae4;border-radius:9px}
.search input:focus{outline:none;border-color:#0a9a8f}
.btn{display:inline-block;padding:10px 18px;font-size:15px;font-weight:800;color:#fff;background:#0a9a8f;border:0;border-radius:9px;cursor:pointer;text-decoration:none;white-space:nowrap}
.btn.ghost{background:#fff;color:#0a7d75;border:2px solid #0a9a8f}
.btn.gray{background:#e7edf2;color:#3c4a55}
.btn[disabled]{opacity:.5;cursor:default}
nav.crumb{font-size:12.5px;color:#6b7a86;margin-bottom:10px}
h1{font-size:22px;margin:0 0 8px}
h2{font-size:17px;margin:24px 0 8px}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,208px),1fr));gap:14px}
.card{background:#fff;border:1px solid #e5ebf1;border-radius:12px;overflow:hidden;display:flex;flex-direction:column;min-width:0}
.card a.thumb{display:block;aspect-ratio:1/1;background:#fff;overflow:hidden}
.card a.thumb img{width:100%;height:100%;object-fit:contain;display:block}
.card .b{padding:10px 12px 12px;display:flex;flex-direction:column;gap:5px;flex:1}
.card .nm{font-size:13px;line-height:1.45;color:#12202f;text-decoration:none;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.card .mn{font-size:11.5px;color:#6b7a86}
.card .pr{font-size:16px;font-weight:800;margin-top:auto}
.card .pr small{font-size:11px;font-weight:500;color:#6b7a86}
.panel{background:#fff;border:1px solid #e5ebf1;border-radius:12px;padding:18px;margin-bottom:16px}
.note{background:#fffdf5;border:1px solid #e6d3a3;border-radius:10px;padding:14px;font-size:14px;margin:14px 0}
.heavy{background:#fff6e6;border:2px solid #e8a33d;border-left-width:6px;border-radius:10px;padding:12px 14px;margin:14px 0;font-size:14px;line-height:1.7;color:#4a3410}.heavy b{display:block;font-size:15px;color:#9a5a00}.heavy p{margin:4px 0 0}
.alert{background:#fdf6f6;border:1px solid #e0b4b4;border-radius:10px;padding:14px;font-size:14px;margin:14px 0}
.src{font-size:12.5px;color:#6b7a86}
.pager{display:flex;gap:6px;flex-wrap:wrap;margin:20px 0;font-size:14px}
.pager a,.pager span{padding:7px 12px;border-radius:8px;border:1px solid #dfe8ee;background:#fff;text-decoration:none}
.pager .now{background:#0a9a8f;color:#fff;border-color:#0a9a8f;font-weight:700}
table.t{width:100%;border-collapse:collapse;font-size:14px}
table.t th,table.t td{border:1px solid #e3e9ec;padding:8px;text-align:left;vertical-align:top}
table.t th{background:#f5f8f9;white-space:nowrap}
.scroll{overflow-x:auto}
.pd{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:24px}
@media(max-width:720px){.pd{grid-template-columns:minmax(0,1fr)}}
.pd .img{background:#fff;border:1px solid #e5ebf1;border-radius:12px;aspect-ratio:1/1;display:flex;align-items:center;justify-content:center;overflow:hidden}
.pd .img img{max-width:100%;max-height:100%;object-fit:contain}
.price-big{font-size:28px;font-weight:900;color:#12202f}
.price-big small{font-size:13px;font-weight:500;color:#6b7a86}
.strike{color:#8a95a0;text-decoration:line-through;font-size:14px}
.desc{font-size:14.5px;overflow-wrap:anywhere}
.desc img{max-width:100%;height:auto}
.desc table{max-width:100%}
footer.site{border-top:1px solid #e5ebf1;background:#fff;margin-top:40px}
footer.site .inner{max-width:1080px;margin:0 auto;padding:20px 16px;font-size:13px;color:#5b6b76}
.bizcal{display:flex;flex-wrap:wrap;gap:18px 28px;align-items:flex-start;margin:0 0 18px}
.bizcal h2{width:100%;margin:0;font-size:15px;color:#24323b}
.bizcal table{border-collapse:collapse;font-size:12.5px;text-align:center}
.bizcal caption{font-weight:700;color:#24323b;padding:0 0 4px;text-align:left}
.bizcal th,.bizcal td{width:32px;height:26px;padding:0;border:1px solid #e5ebf1}
.bizcal th{background:#f5f8f9;font-weight:600}
.bizcal th.sun{color:#bf0000}.bizcal th.sat{color:#1f5fbf}
.bizcal td.off{background:#fde8e8;color:#bf0000;font-weight:600}
.bizcal td.today{outline:2px solid #0a9a8f;outline-offset:-2px}
.bizcal .note{flex:1 1 220px;min-width:0;max-width:100%;box-sizing:border-box;margin:0;font-size:12.5px;line-height:1.7}
.bizcal .note i{display:inline-block;width:12px;height:12px;background:#fde8e8;border:1px solid #f3c4c4;vertical-align:-1px;margin-right:4px}
.makers{display:flex;flex-wrap:wrap;gap:8px;font-size:13.5px}
.makers a{background:#fff;border:1px solid #dfe8ee;border-radius:99px;padding:6px 13px;text-decoration:none}

/* おちゃのこネットと同じ購入手続きのステップ帯（STEP1 購入者 → 2 お届け先・お支払い → 3 確認 → 4 完了） */
.steps{display:flex;gap:0;margin:0 0 22px;font-size:13px;overflow-x:auto}
.steps .s{flex:1 1 0;min-width:120px;text-align:center;padding:10px 6px;background:#eef3f6;color:#6b7a86;border-right:2px solid #fff;position:relative}
.steps .s b{display:block;font-size:11.5px;letter-spacing:.06em}
.steps .s.now{background:#0a9a8f;color:#fff}
.steps .s.done{background:#d7ece9;color:#0a726b}
.steps .s:last-child{border-right:0}
/* 必須マーク（おちゃのこネットは「！」マーク） */
.req{display:inline-block;background:#bf0000;color:#fff;font-size:11px;font-weight:700;border-radius:3px;padding:1px 6px;margin-left:6px;vertical-align:middle}
.formtbl{width:100%;border-collapse:collapse;font-size:14px}
.formtbl th{background:#f5f8f9;border:1px solid #e3e9ec;padding:12px;text-align:left;width:34%;white-space:nowrap;vertical-align:top}
.formtbl td{border:1px solid #e3e9ec;padding:10px 12px}
.formtbl input[type=text],.formtbl input[type=email],.formtbl input[type=tel],.formtbl select,.formtbl textarea{width:100%;padding:9px 10px;font-size:16px;border:2px solid #cfdae4;border-radius:8px}
.formtbl .hint{font-size:12px;color:#6b7a86;margin-top:4px}
@media(max-width:640px){.formtbl th,.formtbl td{display:block;width:auto;border-bottom:0}.formtbl tr:last-child td{border-bottom:1px solid #e3e9ec}}

/* --- おちゃのこネットの固定ページと同じ見え方にする ---
   /info /help は現行 exdirect.net の link_shop_table / help_page_N の作りに合わせる。
   色も向こうの値をそのまま使う（見出し帯 #1b7890・項目列 #BFE0F0 に文字 #336699・
   囲み #FFFFF0）。移行してもお客様が「同じ店」と分かるようにするため。 */
h1.ptitle{font-size:15px;margin:0}
.ptitle{background:#1b7890;color:#fff;font-size:15px;font-weight:700;padding:11px 18px;border-radius:8px 8px 0 0}
.pmiddle{background:#fff;border:1px solid #e5ebf1;border-top:0;border-radius:0 0 8px 8px;padding:8px 0 16px;font-size:14px;line-height:1.9}
.pmiddle a{color:#1b6fa8}
/* /info の2列表（左=項目・右=内容） */
.shoptbl{width:calc(100% - 28px);border-collapse:collapse;margin:10px 14px}
.shoptbl th::before{content:"❯";margin-right:4px}
.shoptbl th{width:180px;background:#BFE0F0;color:#336699;font-size:14px;font-weight:700;text-align:left;vertical-align:top;padding:14px 12px;border-bottom:2px solid #fff;border-right:2px solid #fff}
.shoptbl td{background:#F5F5F5;padding:14px;border-bottom:2px solid #fff;vertical-align:top}
.shoptbl ul{margin:0;padding-left:1.2em}
@media(max-width:640px){.shoptbl{width:auto;margin:10px}.shoptbl thead,.shoptbl tbody,.shoptbl tr,.shoptbl th,.shoptbl td{display:block;width:auto}.shoptbl th{border-right:0;border-bottom:0}}
/* /help のセクション（見出し帯 → 中身 → 区切り） */
.sechead{color:#336699;font-size:15px;font-weight:700;margin:16px 20px 0;padding:8px 5px 6px 15px}
.secbody{margin:0 20px;padding:10px 10px 0}
.secfoot{height:10px;background:#f9f7f4;margin:0 20px}
.subhead{font-size:14px;font-weight:700;border-bottom:1px solid #b5ccd2;margin:14px 0 6px;padding:8px 0 6px 12px}
.guide{padding:0 10px 8px}
.guide>b{display:block;margin-bottom:4px}
.pbox{background:#FFFFF0;border:1px solid #D4D0C8;margin:6px 6px 10px 0;padding:12px}
.pbox b{color:#336699}
.colon{padding:0 6px}
.warn{color:#d0021b;font-weight:700}
.taxtbl{border-collapse:collapse;margin:6px 10px 10px}
.taxtbl td{background:#FFFFF0;border:1px solid #D4D0C8;padding:8px 18px}
@media(max-width:640px){.sechead,.secbody,.secfoot{margin-left:10px;margin-right:10px}.secbody{padding:10px 0 0}}
</style>';
}

/**
 * キャンペーンの帯（2026-11-19 ユーザー指示「期間未定のキャンペーンで、合計金額税別10万円以上、お支払方法銀行振り込みで、
 * 特別値引きした見積書を提案しますので、お問合せください。サイトの全ページ目立つところに」）。ヘッダーの直下・安さの理由の上に出す。
 * 終わるときはこの関数の中身を return '' にする。
 */
function kv_campaign_bar(): string
{
    if (!kv_is_xdirect()) { return ''; }
    return '<div class="campbar"><div class="inner">'
         . '<b>キャンペーン実施中</b>'
         . '<span>ご注文の合計金額が<b>税別10万円以上</b>で、お支払い方法が<b>銀行振込</b>のお客様に、'
         . '<b>特別値引きをしたお見積書</b>をご提案します。お気軽にお問い合わせください。'
         // X のフォローで値引きを上乗せ（2026-11-22 ユーザー指示）。条件は「詳しく」の記事に任せて1行にする
         // （2026-12-01 ユーザー指示「AI に読ませなくてよいものを減らす」。ChatGPT がページを読んだとき、店の答えに要らない長い条件で埋もれないように）
         . '<br>X の当社アカウント <a href="https://x.com/xb_bittensor" target="_blank" rel="noopener" style="color:#fff3c4;font-weight:800">@xb_bittensor</a> のフォローで、さらに値引きします。'
         . '<a href="https://exbridge.jp/vibeblog/2026-11-22-x-direct-x-follow-nebiki-campaign.html#ref=campaign-bar" target="_blank" rel="noopener" style="color:#fff3c4;font-weight:800;margin-left:4px;white-space:nowrap">詳しく</a>'
         . '<small>（終了日は未定です。銀行振込のみの特別価格の商品などは対象外の場合があります。）</small></span>'
         . '<a class="campbtn" href="' . kv_url('contact') . '#ref=campaign-bar">見積もりを相談する</a></div></div>';
}

/**
 * 値引きの幅（2026-12-01 ユーザー指示「値引きの幅を数字で書く」）。メーカー希望小売価格と、税込の販売価格を比べる。
 * 取り込み元によって定価が税別か税込か分からないので、税込価格と比べて控えめな数字にする。5%未満は出さない。
 * 返り値 [割合(整数%), 差額(円)] か null。
 */
function kv_off_vs_list(array $p): ?array
{
    $lp = (int)($p['list_price'] ?? 0); $in = kv_price_incl($p);
    if ($lp <= 0 || $in === null || $in <= 0 || $in >= $lp) { return null; }
    $pct = (int)floor(($lp - $in) * 100 / $lp);
    return $pct >= 5 ? [$pct, $lp - $in] : null;
}

/**
 * 店全体の値引きの目安（トップと llms.txt）。メーカー希望小売価格のある販売中の商品で、価格が下回る商品の割合の中央値。
 * 数字は手で書かず毎回 DB から出す（変わる数字は手で書かない）。1時間だけ kv_data に控える。
 */
function kv_off_stats(): array
{
    $f = KV_DATA . '/off_stats.json';
    if (is_file($f) && filemtime($f) > time() - 3600 && ($c = json_decode((string)file_get_contents($f), true))) { return $c; }
    // 商品ページと同じく税込価格（本体×1.1 の切り捨て）と比べる。5%以上安い商品だけ数える
    $r = kv_db()->query('SELECT (list_price - CAST(price * 1.1 AS INTEGER)) * 1.0 / list_price AS o FROM products WHERE hidden=0 AND price > 0 AND list_price > 0 AND (list_price - CAST(price * 1.1 AS INTEGER)) * 1.0 / list_price >= 0.05 ORDER BY o')->fetchAll(PDO::FETCH_COLUMN);
    $n = count($r);
    $c = ['n' => $n, 'median' => $n ? (int)floor($r[intdiv($n, 2)] * 100) : 0,
          'p25' => $n ? (int)floor($r[intdiv($n, 4)] * 100) : 0, 'p75' => $n ? (int)floor($r[intdiv($n * 3, 4)] * 100) : 0];
    @file_put_contents($f, json_encode($c));
    return $c;
}

/**
 * 選ばれる理由の短い一覧（2026-12-01 ユーザー指示「価格の近くに、選ばれる理由を短く並べる」）。商品ページの価格の下・トップ・llms.txt で同じ言葉を使う。
 * 宣伝の言葉（最安・おすすめ）は使わず、確かめられる事実だけ。
 */
function kv_why_points(?array $p = null): array
{
    if (!kv_is_xdirect()) { return []; }
    // 商品ごとのお支払い方法（銀行振込のみ・カードのみ）に合わせて、使えない方法の言葉は出さない
    $pr = ($p && function_exists('kv_payment_rule')) ? kv_payment_rule($p) : 'all';
    // 送料の文が商品ごとに決まっている品（設置先で送料が変わる品）には「送料は原則無料」を出さない（2026-12-09）
    $free = ($p && function_exists('kv_product_text') && kv_product_text($p, 'ship') !== '') ? '' : '送料は原則無料';
    return array_values(array_filter([$free, 'メーカー・仕入先から直送の新品正規品',
            $pr !== 'card' ? '銀行振込は在庫と納期を確かめてからのお振込み' : '',
            $pr !== 'bank' ? 'カードは Stripe の決済画面（当店はカード番号を持ちません）' : '',
            'インボイス対応・請求書と領収書をPDFで', '見積書の発行・大学や研究機関の後払い']));
}

/**
 * トップの「X-Direct で買う理由」（2026-12-01 ユーザー指示「AI がいちばん読むページを整える」。ChatGPT が開くのはトップが最多で、
 * これまでトップの見出しはシステム移行のお知らせ・AIの紹介だけだった）。事実だけ。数字は DB から。
 */
function kv_whyshop_html(): string
{
    if (!kv_is_xdirect()) { return ''; }
    $o = kv_off_stats();
    $c = [];
    if ($o['n'] > 0) {
        $c[] = ['定価より安く', 'メーカー希望小売価格のある商品 ' . number_format($o['n']) . '点では、税込の販売価格が定価より中央値で ' . $o['median'] . '% 安くなっています（毎時の集計）。'];
    }
    $c[] = ['送料は原則無料', '北海道・沖縄・離島や、約30kgを超える重量物などは別に送料がかかる場合があります。'];
    // 発送の実績（2026-12-13 ユーザー指示「全部やって」・ChatGPT がトップと会社のページを開いて店を確かめているため）。受注の記録から毎回数える
    $sr = function_exists('kv_ship_record') ? kv_ship_record() : ['n' => 0, 'in5' => 0];
    if ($sr['n'] >= 5) {
        $c[] = ['発送の実績', '最近60日に発送したご注文は ' . $sr['n'] . '件で、そのうち ' . $sr['in5'] . '件はご注文から5日以内に発送しました（受注の記録から毎回数えています）。'];
    }
    $c[] = ['新品の正規品を直送', 'メーカー・仕入先からご注文ごとに直送します。メーカー保証のある商品は、メーカーの保証が受けられます。'];
    $c[] = ['振込は在庫を確かめてから', '銀行振込は、在庫と納期を確かめてから振込先をご案内します。カードは Stripe の決済画面で、当店はカード番号を持ちません。'];
    $c[] = ['書類と法人のお支払い', '見積書・請求書・納品書・領収書を発行し、インボイスに対応しています。大学・研究機関の後払いにも対応しています。'];
    $c[] = ['掲載外もお見積もり', '型番・数量・送り先を書いてお問い合わせください。税別10万円以上の銀行振込は、特別値引きの見積書をご提案します。'];
    return '<section class="whyshop"><h1>X-Direct で買う理由</h1><div class="g">'
         . implode('', array_map(fn($x) => '<div class="c"><b>' . kv_e($x[0]) . '</b><span>' . kv_e($x[1]) . '</span></div>', $c))
         . '</div><p>運営は名古屋市の株式会社エクスブリッジ（2004年設立）です。東京大学・京都大学などの大学や研究機関にも納入しています。'
         . '<a href="' . kv_url('why-low-price') . '">安くできる理由</a>・<a href="' . kv_url('help') . '">ご利用案内</a>・<a href="' . kv_url('contact') . '">お見積もり・お問い合わせ</a></p></section>';
}

/** トップの OnlineStore の説明文（構造化データ）。AI と検索エンジン向けに、事実を1つの文にまとめる */
function kv_shop_desc_text(): string
{
    $o = kv_off_stats();
    return 'X-Direct は名古屋市の株式会社エクスブリッジ（2004年設立）が運営する、工具・機械・計測機器・厨房機器・業務用品の通販サイトです。'
         . 'メーカー・仕入先から新品の正規品を直送し、送料は原則無料です。'
         . (($sr = function_exists('kv_ship_record') ? kv_ship_record() : ['n' => 0])['n'] >= 5 ? '最近60日に発送したご注文は' . $sr['n'] . '件で、そのうち' . $sr['in5'] . '件はご注文から5日以内に発送しました。' : '')
         . ($o['n'] > 0 ? 'メーカー希望小売価格のある商品では、税込の販売価格が定価より中央値で' . $o['median'] . '%安くなっています。' : '')
         . 'モールに出店せず自社開発のシステムで運営しているため、モールの手数料がかかりません。'
         . '銀行振込は在庫と納期を確かめてからのお振込み、カードは Stripe の決済画面です。見積書・請求書・領収書の発行とインボイスに対応し、大学・研究機関の後払いもできます。'
         . '掲載していない商品もお見積もりします。';
}

/**
 * X-Direct（exdirect.net・デモ）で動いているか。店ごとの売り文句は、配布版を使う店には出さない。 */
function kv_is_xdirect(): bool
{
    return defined('KV_ORIGIN') && strpos(KV_ORIGIN, 'exdirect.net') !== false;
}

/**
 * 安さの理由の帯（2026-11-16 ユーザー指示: 全ページで「モールの出品手数料も、ネットショップサービスの利用料も
 * かからないから安い」を伝える）。ヘッダーの直下に出す。
 */
function kv_value_strip(): string
{
    if (!kv_is_xdirect()) { return ''; }
    return '<div class="valuebar"><div class="inner">'
         . '<b>安さの理由</b>'
         // AIが運営するから安い、を先頭に（2026-11-23 ユーザー指示）。語句（.ph）の途中では改行しない
         . '<span>' . implode('', array_map(static fn($t) => '<span class="ph">' . $t . '</span>', [
               'ネット通販の運用を', '人ではなく<b>AIが行う</b>ので', '人件費を、', '<b>AIのマーケティング</b>で', '広告宣伝費を', '大幅に削減。',
               'モールの出品手数料も、', 'ネットショップの', '月額利用料もかからない', '自社開発のシステムで', '運営しています。',
               'その分を価格に回して、', 'メーカー直送で', 'お安くお届けします。',
               '<b>送料も原則無料</b>', '（北海道・沖縄・離島・', '約30kgを超える', '重量物などを除く）。']))
         . ' <a href="' . kv_url('why-low-price') . '">くわしく</a></span></div></div>';
}

/** X-Direct Kurage Mind（同じドキュメントルートの mind/）で公開している本。読むだけ。mind が無い・読めないときは空 */
function kv_mind_books(): array
{
    static $c = null;
    if ($c !== null) { return $c; }
    $c = [];
    $f = __DIR__ . '/mind/data/mind.sqlite';
    if (!is_file($f)) { return $c; }
    try {
        $db = new PDO('sqlite:' . $f, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        $q = $db->query("SELECT b.*, (SELECT MAX(v.published_at) FROM versions v WHERE v.book_slug = b.slug) AS pub
                         FROM books b WHERE b.status = 'public' AND EXISTS (SELECT 1 FROM versions v WHERE v.book_slug = b.slug) ORDER BY b.created_at");
        foreach ($q as $r) {
            $c[] = ['slug' => (string)$r['slug'], 'title' => (string)$r['title'], 'subtitle' => (string)($r['subtitle'] ?? ''),
                    'description' => (string)$r['description'], 'lastmod' => min(date('Y-m-d'), substr((string)($r['pub'] ?: $r['created_at']), 0, 10)),   // 2026-12-20: 版の公開日が 9999-12-31 の本（mind-vision）でサイトマップの日付が 9999 になっていた。未来の日付は今日に抑える
                    'pagemod' => max(min(date('Y-m-d'), substr((string)($r['pub'] ?: $r['created_at']), 0, 10)), date('Y-m-d', (int)@filemtime(__DIR__ . '/mind/inc/books/' . $r['slug'] . '.json'))),   // 2026-12-30: 紹介ページだけの更新日。題名・説明・FAQ（inc/books/<slug>.json）を直しても版の日付のままで、Google に伝わっていなかった
                    'invite_open' => (int)($r['invite_open'] ?? 1) === 1];   // 招待を閉じた本は /mind/invite/ を載せない（404 になる）
        }
    } catch (Throwable $e) { $c = []; }
    return $c;
}   // 2026-12-20: 全ページの帯（kv_mind_strip）でも使うので index.php から移した

/**
 * X-Direct Kurage Mind の紹介と、ビジョンの本（mind-vision）の表紙つきの帯。安さの理由の帯の下に全ページで出す
 * （2026-12-20 ユーザー指示「安さの理由の下に、共通ヘッダ部として全ページに出して」）。mind の本が読めないときは出さない。
 */
function kv_mind_strip(): string
{
    if (!kv_is_xdirect()) { return ''; }
    $books = kv_mind_books();
    $vision = null;
    foreach ($books as $mb) { if ($mb['slug'] === 'mind-vision') { $vision = $mb; } }
    if (!$vision) { return ''; }
    $u = kv_e(kv_url('mind/mind-vision')) . '#ref=xdirect-header';
    $od = is_file(__DIR__ . '/mind/inc/ondemand.php');
    $o = kv_e(kv_url('mind/ondemand')) . '#ref=xdirect-header';
    return '<div class="mindbar"><div class="inner">'
         . '<a class="cv" href="' . $u . '"><img src="' . kv_e(kv_url('mind/pub/mind-vision/cover.jpg')) . '" width="54" height="76" alt="電子書籍『' . kv_e($vision['title']) . '』の表紙"></a>'
         . '<div class="tx"><b class="lb">電子書籍</b> '
         . '<span><a href="' . kv_e(kv_url('mind/')) . '#ref=xdirect-header"><b>X-Direct Kurage Mind（クラゲ マインド）</b></a>：' . kv_mind_lead() . '</span>'   // 2026-12-20 ユーザー指示「読む側のメリットを簡潔に」「前のと融合して」
         . '<span class="bk">ビジョンの本 <a href="' . $u . '">『' . kv_e($vision['title']) . '』</a></span>'
         // Kurage Mind On Demand への入口（kmind の inc/ondemand.php があるときだけ。2026-12-30 ユーザー指示「X-Direct の通販サイトのヘッダーにも入れて」）
         . ($od ? '<span class="bk">Kurage Mind On Demand <a href="' . $o . '">作って欲しい本を依頼すると電子書籍に。売れたら税別価格の50%をお礼に</a></span>' : '')
         . '</div>'
         . '<div class="gos"><a class="go" href="' . $u . '">この本を見る</a>'
         . ($od ? '<a class="go od" href="' . $o . '">作って欲しい本を依頼する</a>' : '') . '</div>'
         . '</div></div>';
}

/** X-Direct Kurage Mind の紹介の一文。全ページの帯と、問い合わせフォームの下の紹介で同じ文を出す */
function kv_mind_lead(): string
{
    // 2026-12-21 ユーザー指示: 冊数は書かない
    return 'エクスブリッジが経営者の思い（Mind）を電子書籍にして届けるストア。下書きの版から応援価格で購入でき、AI が本を読みながら、システム導入の手順の解説から実行まで一緒に進めます。';
}

/**
 * 問い合わせフォームの下に出す X-Direct Kurage Mind の紹介（2026-12-21 ユーザー指示「メール・FAXで送る場合 いらない。mind の紹介エリアにして」）。
 * 文は全ページの帯（kv_mind_strip）と同じ。mind の本が読めないときは出さない。
 */
function kv_mind_panel(string $ref): string
{
    if (!kv_is_xdirect()) { return ''; }
    $books = kv_mind_books();
    $vision = null;
    foreach ($books as $mb) { if ($mb['slug'] === 'mind-vision') { $vision = $mb; } }
    if (!$vision) { return ''; }
    $r = '#ref=' . kv_e($ref);
    $u = kv_e(kv_url('mind/mind-vision')) . $r;
    return '<div class="panel desc mindpanel"><h2>電子書籍のストア「X-Direct Kurage Mind」</h2>'
         . '<div class="mp"><a class="cv" href="' . $u . '"><img src="' . kv_e(kv_url('mind/pub/mind-vision/cover.jpg')) . '" width="120" height="192" loading="lazy" alt="電子書籍『' . kv_e($vision['title']) . '』の表紙"></a>'
         . '<div class="tx"><p>' . kv_mind_lead() . '</p>'
         . '<p>ビジョンの本 <a href="' . $u . '"><b>『' . kv_e($vision['title']) . '』</b></a></p>'
         . '<p><a class="btn" href="' . kv_e(kv_url('mind/')) . $r . '">電子書籍の一覧を見る</a></p></div></div></div>';
}

/**
 * AIシステム基盤の説明資料（PDF）の紹介。トップと、問い合わせフォームの下で同じものを出す
 * （2026-11-28 ユーザー指示「exdirect.net にも AIシステム基盤の PDF を」・2026-12-21「問い合わせの下にも」）。価格は書かない。
 */
function kv_kiban_section(string $ref): string
{
    if (!kv_is_xdirect()) { return ''; }
    $r = '#ref=' . kv_e($ref);
    return '<section class="aikiban" style="display:flex;flex-wrap:wrap;gap:18px;align-items:flex-start;margin:18px 0;padding:16px;border:2px solid #0a8f85;border-radius:14px;background:#f2fbf9">'
       . '<a href="https://exbridge.jp/pdf/ai-system-kiban.pdf' . $r . '" target="_blank" rel="noopener" style="flex:0 0 140px;display:block;border:1px solid #d5dee8;border-radius:8px;overflow:hidden;background:#fff">'
       . '<img src="https://exbridge.jp/pdf/ai-system-kiban.png" alt="AIシステム基盤の説明資料（A4・1枚）" width="992" height="1404" loading="lazy" style="width:100%;height:auto;display:block"></a>'
       . '<div style="flex:1 1 280px;min-width:0">'
       . '<p style="margin:0 0 4px;font-size:12px;font-weight:800;letter-spacing:.08em;color:#0a8f85">業務のAI化をお考えの会社さまへ</p>'
       . '<h2 style="margin:0 0 8px;font-size:19px;line-height:1.45">このお店は「AIシステム基盤」で動いています</h2>'
       . '<p style="margin:0 0 12px;line-height:1.85">X-Direct の受注・仕入先への発注・お客様へのご連絡・商品登録は、AIが業務システムを直接操作して進めています。Copilot・Gemini・ChatGPT を入れただけでは、ここまでの自動化はできません。同じ土台を、AI-IT顧問契約の中で、御社の業務に合わせて作れます。</p>'
       . '<p style="margin:0"><a href="https://exbridge.jp/pdf/ai-system-kiban.pdf' . $r . '" target="_blank" rel="noopener" style="display:inline-block;margin:0 8px 8px 0;padding:10px 14px;border-radius:10px;background:#0a8f85;color:#fff;font-weight:700;text-decoration:none">資料をPDFで開く（A4・1枚）</a>'
       . '<a href="https://exbridge.jp/ai-it-komon.html' . $r . '" target="_blank" rel="noopener" style="display:inline-block;margin:0 8px 8px 0;padding:8px 12px;border-radius:10px;border:2px solid #0a8f85;color:#0a8f85;background:#fff;font-weight:700;text-decoration:none">AI-IT顧問契約を見る</a><a href="https://kappstore.exbridge.jp/ai-2days' . $r . '" target="_blank" rel="noopener" style="display:inline-block;margin:0 8px 8px 0;padding:8px 12px;border-radius:10px;border:2px solid #0a8f85;color:#0a8f85;background:#fff;font-weight:700;text-decoration:none">まず2日(8時間)で一緒につくる</a></p>'
       . '</div>'
       . '</section>';
}

/** 業務システムのストア Kurage App Store の紹介の一文。/business-systems の冒頭と、問い合わせフォームの下で同じ文を出す */
function kv_kappstore_lead(): string
{
    return kv_shop('name') . 'を運営する株式会社エクスブリッジは、業務システムの開発もしています。受発注・EC・グループウェアなどの業務システムを、月額の利用料も保守契約もない買い切りで、自社のサーバーやレンタルサーバーに置いて使えます。ソースコードも付きます。';
}

/** 問い合わせフォームの下に出す Kurage App Store の紹介（2026-12-21 ユーザー指示「その下に kappstore と AIシステム基盤の PDF の紹介」） */
function kv_kappstore_panel(string $ref): string
{
    if (!kv_is_xdirect()) { return ''; }
    $r = '#ref=' . kv_e($ref);
    return '<div class="panel desc"><h2>業務システムのストア「Kurage App Store」</h2>'
         . '<p style="line-height:1.8;margin:0 0 10px">' . kv_e(kv_kappstore_lead()) . '</p>'
         . '<p style="margin:0"><a class="btn" style="white-space:normal;max-width:100%" href="https://kappstore.exbridge.jp/' . $r . '">Kurage App Store で業務システムを見る</a></p></div>';
}

/**
 * 業務システムの相談の欄（2026-12-23 ユーザー指示「exdirect.net からも相談への導線を強くして」）。X-Direct のときだけ出す。
 * 商品やブログを見に来た人に、この店を運営しているのがシステム開発の会社で、店の受注・在庫・見積の仕組みも自社開発だと知らせて、
 * exbridge.jp の相談（topic=consult）へつなぐ。$where は置いた場所（product / guide）で ref は consult-exdirect-<where>、$name は相談に渡す題名
 */
function kv_consult_box(string $where, string $name): string
{
    if (!kv_is_xdirect()) { return ''; }
    $from = kv_origin() . strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '?');
    $u = 'https://exbridge.jp/contact.php?topic=consult&p=' . rawurlencode(mb_strimwidth($name, 0, 60, '', 'UTF-8'))
       . '#ref=consult-exdirect-' . rawurlencode($where) . '&from=' . rawurlencode($from);   // ?ref= は Google が別URLとして拾うので # で付ける
    return '<aside class="xb-consult" aria-label="業務システムの相談" style="box-sizing:border-box;margin:24px 0;padding:14px 16px;border:1px solid #bfe0cb;'
         . 'border-radius:12px;background:#f2faf5;font-size:14px;line-height:1.75;color:#12202f;overflow-wrap:anywhere">'
         . '<p style="margin:0 0 6px;font-weight:900;font-size:15px;color:#1f6b42">' . kv_e(kv_shop('name')) . 'は、名古屋のシステム開発会社・株式会社エクスブリッジが運営しています</p>'
         . '<p style="margin:0">この通販サイトの受注・在庫・見積・メールの仕組みも、当社が自社で開発したシステムです。'
         . '御社の受発注や在庫、見積の業務をシステムにしたい・AI で手間を減らしたいときは、そのままご相談ください。</p>'
         . '<p style="margin:10px 0 0"><a class="btn" style="white-space:normal;max-width:100%;background:#2f8f5b;border-color:#2f8f5b;color:#fff" href="' . kv_e($u) . '">業務システムの相談をする</a></p></aside>';
}

function kv_header(): void
{
    $q = kv_e($_GET['q'] ?? '');
    echo '<header class="site"><div class="inner">'
       . '<a class="logo" href="' . kv_url('') . '"><img src="' . kv_url('img/brand/exbridge-logo.svg') . '" width="205" height="44" alt="株式会社エクスブリッジ"></a>'
       . '<a class="brand" href="' . kv_url('') . '">' . kv_e(kv_shop('name'))
       . '<small>' . kv_e(kv_shop('tagline')) . '</small></a>'
       . '<form class="search" method="get" action="' . kv_url('search') . '">'
       . '<input type="text" name="q" value="' . $q . '" placeholder="商品名・型番・JANで検索" aria-label="商品検索">'
       . '<button class="btn" type="submit">検索</button></form>'
       . '<a class="btn ghost" href="' . kv_url('help') . '">ご利用案内</a>'
       // お問い合わせ（見積の依頼もここから）をヘッダーに常に出す（2026-12-08 ユーザー指示）
       . '<a class="btn ghost" href="' . kv_url('contact') . '">問合せ</a>'
       . (function_exists('kv_member_current') && kv_member_current()
          ? '<a class="btn ghost" href="' . kv_url('member') . '">マイページ</a>'
          : (!empty($GLOBALS['kv_hide_login']) ? '' : '<a class="btn ghost" href="' . kv_url('member/login') . '">ログイン</a>'))
       . '<a class="btn ghost" href="' . kv_url('cart') . '">カート</a>'
       . '<img class="mascot" src="' . kv_url('img/brand/kurage-mascot.webp') . '" width="265" height="300" alt="Kurage">'
       . '</div></header>' . (function_exists('kv_member_campaign_bar') && empty($GLOBALS['kv_hide_login']) ? kv_member_campaign_bar() : '') . (empty($GLOBALS['kv_fold_bars']) ? kv_campaign_bar() . kv_value_strip() . kv_mind_strip()
            // 空のカートでは、キャンペーンと安さの理由の帯を畳む（スマホでカートの中身が画面2枚分下がるため。2026-12-03 ユーザー指示）
            : '<details class="foldbars"><summary>キャンペーン実施中・安さの理由（タップで開く）</summary>' . kv_campaign_bar() . kv_value_strip() . kv_mind_strip() . '</details>'
              . '<style>.foldbars>summary{cursor:pointer;background:#c62828;color:#fff;font-weight:800;font-size:14px;padding:8px 16px;list-style:none}.foldbars>summary::-webkit-details-marker{display:none}.foldbars>summary::before{content:"▶ ";font-size:11px}.foldbars[open]>summary::before{content:"▼ "}</style>');
}

/**
 * 「エクスブリッジについて」の欄（2026-11-16 ユーザー指示: 国会トラッカーと同じ会社概要を © の上に）。
 * 正本は /home/kojima/work/kurage_web/exbridge-about.html（{REF} は exb-about-exdirect）。
 * 売っている製品なので、当社の店（exdirect.net・exbridge.jp のデモ）で動いているときだけ出す。
 */
function kv_exb_about(): string
{
    $h = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (!preg_match('/(^|\\.)exdirect\\.net$/', $h) && $h !== 'exbridge.jp') { return ''; }
    return '<section class="exb-about" style="max-width:1080px;margin:32px auto 0;padding:18px 16px 8px;border-top:1px solid #d6dde3;font-size:13.5px;line-height:1.75;color:#33414d;background:transparent;box-sizing:border-box;text-align:left"><h2 style="font-size:15px;line-height:1.5;margin:0 0 6px;color:#1f2d38;font-weight:700">エクスブリッジについて</h2><p style="margin:0 0 8px">このページは、名古屋のシステム開発会社・株式会社エクスブリッジが運営しています。AIを使って中小企業の業務システムを作り、保守契約・月額のシステム利用料・要件定義なしで使える買い切りの業務システムを <a href="https://kappstore.exbridge.jp/#ref=exb-about-exdirect">Kurage App Store</a> で販売しています。</p><dl style="display:grid;grid-template-columns:auto 1fr;gap:2px 12px;margin:0 0 8px"><dt style="font-weight:700">会社名</dt><dd style="margin:0">株式会社エクスブリッジ（EXBRIDGE, Inc.）</dd><dt style="font-weight:700">所在地</dt><dd style="margin:0">愛知県名古屋市瑞穂区内浜町34-9 305</dd><dt style="font-weight:700">設立</dt><dd style="margin:0">2004年4月</dd><dt style="font-weight:700">資本金</dt><dd style="margin:0">1億250万円</dd><dt style="font-weight:700">代表取締役</dt><dd style="margin:0">小嶋 篤</dd><dt style="font-weight:700">法人番号</dt><dd style="margin:0">4180001056508</dd><dt style="font-weight:700">事業</dt><dd style="margin:0">AIを使った業務システムの開発、Kurage App Store の運営、AI-IT顧問</dd></dl><p style="margin:0"><a href="https://exbridge.jp/profile.html#ref=exb-about-exdirect">会社概要</a>　<a href="https://exbridge.jp/vibeblog/2026-11-03-exbridge-yameta-3tsu-hoshu-getsugaku-youken.html#ref=exb-about-exdirect">エクスブリッジがやめた3つ</a>　<a href="https://exbridge.jp/system-kaihatsu-nagoya.html#ref=exb-about-exdirect">システム開発 名古屋</a>　<a href="https://exbridge.jp/homepage-seisaku-nagoya.html#ref=exb-about-exdirect">ホームページ制作 名古屋</a>　<a href="https://exbridge.jp/ai-it-komon.html#ref=exb-about-exdirect">AI-IT顧問</a>　<a href="https://exbridge.jp/contact.php#ref=exb-about-exdirect">お問い合わせ</a></p></section>';
}

/**
 * 全ページ共通のよくある質問（2026-11-17 ユーザー指示「安心安全な理由」「重要なことだけ」）。AEO/GEO 向け。
 * 事実だけを書く: カードは Stripe の画面で決済（当店はカード番号を受け取らない）・振込は在庫確認後・書類は PDF で発行・運営会社・正規品。
 * 会社の資本金はフッターにあるので、ここには書かない（二重にしない）。
 */
function kv_common_faq(): array
{
    if (!kv_is_xdirect()) { return []; }
    $soc = function_exists('kv_supplier_social') ? kv_supplier_social() : [];
    return [
        ['クレジットカードの情報は安全ですか？', 'カード決済は、決済会社Stripe（ストライプ）の決済画面で行います。当店はカード番号を受け取らず、持ちません。カード情報は Stripe が保管し、送料の追加などで金額を訂正するときは、金額をご連絡したうえで、お預かりしたカードで当店からお支払いを処理する場合があります。通信はSSLで暗号化しています。'],
        ['先に代金を振り込む必要がありますか？', 'いいえ。ご注文のあと、メーカー・仕入先に在庫と納期を確認してから振込先をご案内します。在庫・納期をご確認いただいてからのお振込みです。'],
        ['領収書・見積書・請求書・納品書は発行できますか？', '発行できます。インボイス（適格請求書）に対応しています。請求書・納品書・領収書は、ご注文ごとの「ご注文の確認」ページ（ご注文のメールに載っているリンク、会員様はマイページのご注文の履歴）から、PDFでダウンロードできます。ログインは要りません。見積書や、宛名・但し書きのご指定は、お問い合わせいただければPDFでお送りします。大学・研究機関などの後払いにも対応しています。'],
        ['重い商品は、どのように届きますか？', '重量物は車上渡しです。' . kv_heavy_text()],
        ['どんな会社が運営していますか？', '名古屋市の株式会社エクスブリッジ（2004年設立）が運営しています。東京大学・京都大学などの大学や研究機関にも納入しています。' . kv_common_faq_social(), $soc ? $soc['portal'] . '#ref=exdirect-faq' : ''],
        ['返品・返金・交換はできますか？', 'お客様のご都合による返品・返金・交換、開封後の返品・交換はお受けできません。商品は当店の在庫ではなく、メーカー・仕入先からご注文ごとに直送するためです。'
            . '商品画像や商品説明の記載間違いの場合もお受けできませんので、メーカーのホームページやカタログで仕様をご確認のうえご注文ください。'
            . '届いた商品が違う・数が違う・破損していた場合は、商品到着後7日以内に、受注番号・型番・お名前を書いてメールでご連絡ください。良品と交換します（返品・返金には対応できません）。'],
        ['商品は正規品ですか？', 'メーカー・仕入先から直送する新品の正規品です。メーカー保証のある商品は、メーカーの保証が受けられます。'],
    ];
}

/**
 * 「どんな会社が」の答えに足す、X公式アカウントの信用（2026-11-17 ユーザー指示: 商材募集ページのように国会議員のフォロワー・フォロワーポータル）。
 * 数字は商材募集ページと同じ kv_data/supplier_social.json から。無ければ何も足さない。
 */
function kv_common_faq_social(): string
{
    $soc = function_exists('kv_supplier_social') ? kv_supplier_social() : [];
    if (!$soc) { return ''; }
    $c = $soc['counts'];
    return '信頼されているX公式アカウント @' . $soc['account']['handle'] . ' も運用しています。' . (int)$soc['account']['since'] . '年から運用し、フォロワーは'
         . number_format((int)$soc['account']['followers']) . '人。党首・大臣を含む国会議員' . (int)$c['giin'] . '人、首長' . (int)$c['shucho'] . '人、'
         . 'フォロワー1万人を超えるインフルエンサー' . (int)$c['influencers'] . '人、企業' . (int)$c['companies'] . '社にフォローされています（'
         . date('Y年n月', strtotime($soc['built'])) . '時点）。フォローしてくださっている方々は「Kurage フォロワーポータル」で紹介しています。';
}

/**
 * 重量物は車上渡し（2026-11-17 ユーザー指示「おちゃのこでは明記している。kvcartも目立つように」）。
 * 文言はご利用案内・特商法表示の「重量物は、車上渡し(荷降し機が必要)」と同じ意味。商品ページ・カート・注文確認に出す。
 */
function kv_heavy_text(): string
{
    return '重い商品・大きな商品は、運送会社のトラックの荷台の上でのお渡し（車上渡し）になります。運転手は荷台から降ろしませんので、'
         . 'お受け取りの場所で、フォークリフトなどの荷降ろし機（荷揚げ機）をご用意ください。';
}

/** 商品説明に書いてある重さ（kg）。書いていなければ null。いくつかあれば一番重い値（梱包・総質量を拾うため）。 */
function kv_product_weight(array $p): ?float
{
    $d = mb_convert_kana(strip_tags((string)($p['description'] ?? '')), 'a');
    if (!preg_match_all('/(?:質量|重量|重さ|自重)[^。\n]{0,40}?([0-9][0-9,]*(?:\.[0-9]+)?)\s*(kg|ｋｇ|㎏|t(?![a-z])|g(?![a-z]))/iu', $d, $m, PREG_SET_ORDER)) { return null; }
    $w = 0.0;
    foreach ($m as $x) {
        $v = (float)str_replace(',', '', $x[1]);
        $u = strtolower($x[2]);
        $w = max($w, $u === 'g' ? $v / 1000 : ($u === 't' ? $v * 1000 : $v));
    }
    return $w;
}

/**
 * 車上渡しの注意を出す商品か（2026-12-08 ユーザー指示「車上渡しの注意も重い商品だけにして」。全商品に出ていて、洗浄ガンや水平器のページにも出ていた）。
 * 説明に重さがあれば 30kg 以上（送料の決まり「約30kgを超える重量物」と同じ線）。重さが書いていない商品は、税抜10万円以上か、品名が重い機械なら出す。
 */
function kv_is_heavy(array $p): bool
{
    $w = kv_product_weight($p);
    if ($w !== null) { return $w >= 30; }
    if ((int)($p['price'] ?? 0) >= 100000) { return true; }
    return (bool)preg_match('/発電機|溶接機|コンプレッサ|圧縮機|洗浄機|清掃機|ポリッシャー|スイーパー|バッテリー|蓄電池|トランス|変圧器|リフター|リフト|台車|運搬車|ボール盤|旋盤|切断機|チェーンブロック|ウインチ|ジャッキ|タンク|オーブン|冷蔵|冷凍|スライサー|ミキサー|焼却|プラ池|キャビネット|作業台|定盤|金庫|ボンベ|エンジン/u', (string)($p['name'] ?? ''));
}

/** 車上渡しの注意。$products（商品の行の並び）を渡すと、その中に重い商品があるときだけ出す。 */
function kv_heavy_note(?array $products = null): string
{
    if (!kv_is_xdirect()) { return ''; }
    if ($products !== null && !array_filter($products, 'kv_is_heavy')) { return ''; }
    return '<div class="heavy"><b>重量物は「車上渡し」です（荷降ろし機が必要）</b><p>' . kv_e(kv_heavy_text()) . '</p></div>';
}

/** 共通のよくある質問の FAQPage 用の要素（トップ・メーカーページの構造化データに入れる）。 */
function kv_common_faq_ld(): array
{
    return array_map(fn($x) => ['@type' => 'Question', 'name' => $x[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $x[1]]], kv_common_faq());
}

/** 管理画面の頭（お店のヘッダー・安さの理由・アクセス記録・OGPは出さない）。 */
function kv_admin_head(string $title): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<meta name="robots" content="noindex,nofollow"><title>' . kv_e($title) . '｜管理画面｜' . kv_e(kv_shop('name')) . '</title>'
       . kv_css()
       . '<style>body.adm{background:#eef1f5;color:#1b2733}'
       . '.admbar{background:#1f2d3d;color:#fff}.admbar .inner{max-width:1320px;margin:0 auto;padding:10px 16px;display:flex;gap:14px;align-items:center;flex-wrap:wrap}'
       . '.admbar .ttl{font-weight:800;font-size:16px;letter-spacing:.02em}.admbar .ttl small{font-weight:600;color:#9fb3c8;margin-left:8px;font-size:12px}'
       . '.admbar .sp{flex:1}.admbar a{color:#cfe0f1;text-decoration:none;font-size:13px}.admbar a:hover{color:#fff;text-decoration:underline}'
       . '.admnav{background:#fff;border-bottom:1px solid #d5dde6}.admnav .inner{max-width:1320px;margin:0 auto;padding:6px 16px;display:flex;flex-wrap:wrap;gap:4px 18px}'
       . '.admnav .grp{display:flex;align-items:center;flex-wrap:wrap;gap:2px}.admnav .gl{font-size:11px;color:#6b7c8d;font-weight:700;margin-right:4px}'
       . '.admnav a{display:inline-block;padding:6px 10px;border-radius:6px;color:#22384d;text-decoration:none;font-size:13.5px}'
       . '.admnav a:hover{background:#eef3f8}.admnav a.now{background:#1f6fa8;color:#fff;font-weight:700}'
       . 'body.adm .wrap{max-width:1320px}body.adm .panel{background:#fff}body.adm h1{font-size:22px;margin:6px 0 12px}body.adm .wrap:empty{display:none}</style>'
       . '</head><body class="adm"><div class="admbar"><div class="inner"><span class="ttl">管理画面<small>' . kv_e(kv_shop('name')) . '</small></span>'
       . '<span class="sp"></span>' . ((function_exists('kv_is_admin') && kv_is_admin()) ? '<a href="' . kv_e(kv_url('')) . '" target="_blank" rel="noopener">お店を見る ↗</a>'
       . '<a href="?a=manual">運営マニュアル</a><a href="?logout=1">ログアウト</a>' : '') . '</div></div>';
}

/** 日本の祝日（祝日法・2020年以降の日付。振替休日・国民の休日を含む）。返り値は ['Y-m-d' => 名前] */
function kv_jp_holidays(int $y): array
{
    $nth = function (int $m, int $n) use ($y): int {   // その月の第n月曜日
        $w = (int)date('w', mktime(0, 0, 0, $m, 1, $y));
        return 1 + (8 - $w) % 7 + 7 * ($n - 1);
    };
    $k = $y - 1980;
    $d = [
        [1, 1, '元日'], [1, $nth(1, 2), '成人の日'], [2, 11, '建国記念の日'], [2, 23, '天皇誕生日'],
        [3, (int)floor(20.8431 + 0.242194 * $k - floor($k / 4)), '春分の日'],
        [4, 29, '昭和の日'], [5, 3, '憲法記念日'], [5, 4, 'みどりの日'], [5, 5, 'こどもの日'],
        [7, $nth(7, 3), '海の日'], [8, 11, '山の日'], [9, $nth(9, 3), '敬老の日'],
        [9, (int)floor(23.2488 + 0.242194 * $k - floor($k / 4)), '秋分の日'],
        [10, $nth(10, 2), 'スポーツの日'], [11, 3, '文化の日'], [11, 23, '勤労感謝の日'],
    ];
    $h = [];
    foreach ($d as [$m, $day, $name]) $h[sprintf('%04d-%02d-%02d', $y, $m, $day)] = $name;
    ksort($h);
    $out = $h;
    foreach ($h as $ymd => $name) {
        $t = strtotime($ymd);
        if (date('w', $t) === '0') {            // 日曜の祝日 → 次の祝日でない日が振替休日
            do { $t += 86400; } while (isset($h[date('Y-m-d', $t)]));
            $out[date('Y-m-d', $t)] = '振替休日';
        }
        $next = date('Y-m-d', $t2 = strtotime($ymd) + 2 * 86400);   // 祝日にはさまれた平日 → 国民の休日
        $mid = date('Y-m-d', $t2 - 86400);
        if (isset($h[$next]) && !isset($h[$mid]) && date('w', $t2 - 86400) !== '0') $out[$mid] = '国民の休日';
    }
    ksort($out);
    return $out;
}

/** 営業カレンダー（当月と来月）。休業日は日本の暦どおり＝土日・祝日と、毎年の年末年始休暇 12/29〜1/3（2026-12-12 ユーザー指示）。日付は日本時間で決める。
 *  このほかに休む日は、設定の closed_days に 2026-12-28 の形でカンマ区切りで書く（臨時休業。2026-12-22） */
function kv_bizcal_html(): string
{
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
    $today = $now->format('Y-m-d');
    $first = $now->modify('first day of this month');
    $html = '<section class="bizcal" aria-label="営業カレンダー"><h2>営業カレンダー</h2>';
    $extra = array_flip(array_filter(array_map('trim', explode(',', kv_shop('closed_days')))));
    $extraShown = [];
    foreach ([$first, $first->modify('+1 month')] as $m) {
        $y = (int)$m->format('Y'); $mo = (int)$m->format('n');
        $hol = kv_jp_holidays($y);
        $html .= '<table><caption>' . $y . '年' . $mo . '月</caption><tr>';
        foreach (['日', '月', '火', '水', '木', '金', '土'] as $i => $w)
            $html .= '<th' . ($i === 0 ? ' class="sun"' : ($i === 6 ? ' class="sat"' : '')) . '>' . $w . '</th>';
        $html .= '</tr><tr>';
        $lead = (int)$m->format('w');
        $html .= str_repeat('<td></td>', $lead);
        $days = (int)$m->format('t');
        for ($d = 1; $d <= $days; $d++) {
            $ymd = sprintf('%04d-%02d-%02d', $y, $mo, $d);
            $col = ($lead + $d - 1) % 7;
            $nenmatsu = ($mo === 12 && $d >= 29) || ($mo === 1 && $d <= 3);
            $rinji = isset($extra[$ymd]) && !($col === 0 || $col === 6 || isset($hol[$ymd]) || $nenmatsu);
            if ($rinji) $extraShown[] = $mo . '月' . $d . '日';
            $off = $col === 0 || $col === 6 || isset($hol[$ymd]) || $nenmatsu || $rinji;
            $cls = trim(($off ? 'off' : '') . ($ymd === $today ? ' today' : ''));
            $ttl = trim((isset($hol[$ymd]) ? $hol[$ymd] : '') . ($nenmatsu ? ' 年末年始休暇' : '')) ?: ($rinji ? '臨時休業' : ($off ? '休業日' : ''));
            $html .= '<td' . ($cls ? ' class="' . $cls . '"' : '') . ($ttl ? ' title="' . kv_e($ttl) . '"' : '') . '>' . $d . '</td>';
            if ($col === 6 && $d < $days) $html .= '</tr><tr>';
        }
        $rest = (7 - ($lead + $days) % 7) % 7;
        $html .= str_repeat('<td></td>', $rest) . '</tr></table>';
    }
    $html .= '<p class="note"><i></i>は休業日です。土曜・日曜・祝日と、年末年始（12月29日〜1月3日）をお休みにしています。'
           . ($extraShown ? kv_e(implode('・', $extraShown)) . 'は臨時休業です。' : '') . '<br>'
           . 'ご注文はWebサイトから24時間受け付けています。休業日にいただいたご注文・お問い合わせは、翌営業日から順に対応いたします。</p></section>';
    return $html;
}

function kv_footer(): void
{
    if (defined('KV_ADMIN')) { echo '</body></html>'; return; }
    $cf = kv_common_faq();
    if ($cf) {
        // 開閉式で全ページに出す（ページを長くしない。中身は検索エンジン・AI も読める）
        echo '<section class="cfaq"><div class="inner"><h2>安心してご利用いただくために</h2>';
        foreach ($cf as $x) {
            echo '<details><summary>' . kv_e($x[0]) . '</summary><p>' . kv_e($x[1])
               . (!empty($x[2]) ? ' <a href="' . kv_e($x[2]) . '">Kurage フォロワーポータルを見る</a>' : '') . '</p></details>';
        }
        echo '<p class="src"><a href="' . kv_url('page/16') . '">よくあるご質問をもっと見る</a> ・ <a href="' . kv_url('info') . '">特定商取引法表示</a></p></div></section>';
    }
    // 規約・プライバシーポリシーは **全ページから1クリックで開ける**ようにする
    echo '<footer class="site"><div class="inner">' . kv_bizcal_html()
       . '<p><a href="' . kv_url('info') . '">特定商取引法表示</a>'
       . ' ・ <a href="' . kv_url('help') . '">ご利用案内</a>'
       . ' ・ <a href="' . kv_url('terms') . '">ご利用規約</a>'
       . ' ・ <a href="' . kv_url('privacy') . '">プライバシーポリシー</a>'
       . ' ・ <a href="' . kv_url('page/16') . '">よくあるご質問</a>'
       . ' ・ <a href="' . kv_url('contact') . '">お問い合わせ</a></p>'
       . '<p><a href="' . kv_url('page/1') . '">' . kv_e(kv_shop('name')) . 'について</a>'
       . ' ・ <a href="' . kv_url('makers') . '">メーカー一覧</a>'
       . (function_exists('kv_guides') && kv_guides() ? ' ・ <a href="' . kv_url('guide') . '">ブログ・選び方ガイド</a>' : '')
       . (kv_is_xdirect() ? ' ・ <a href="' . kv_url('supplier') . '">商材募集（メーカー・問屋さまへ）</a>'
                          . ' ・ <a href="' . kv_url('why-low-price') . '">Amazon・楽天より安くできる理由</a>'
                          . (function_exists('kv_systems') && kv_systems() ? ' ・ <a href="' . kv_url('business-systems') . '">業務システム（買い切り）</a>' : '')
                          . ' ・ <a href="/business/">非エンジニアのAI活用（頼み方・よくある疑問・在宅の仕事）</a>' : '') . '</p>'
       . kv_exb_about()
       . '<p>&copy; ' . date('Y') . ' ' . kv_e(kv_shop('company')) . '</p>'
       . ((($_SERVER['HTTP_HOST'] ?? '') === 'exbridge.jp') ? '<p style="font-size:13px">この店は Kurage Vibe-Cart のデモです。<a href="https://kappstore.exbridge.jp/app.php?id=754c7ddb5f1c8f26&amp;ref=exdirect" target="_blank" rel="noopener">PHPだけで動くECをオンプレミスで（商品ページ）</a></p>' : '')
       . '</div></footer></body></html>';
}

/** 商品カード1枚。一覧のどこでも同じ見た目にする。 */
function kv_card(array $p, string $note = ''): void
{
    $incl = kv_price_incl($p);
    echo '<div class="card">'
       . ($note !== '' ? '<div class="sold">' . kv_e($note) . '</div>' : '')
       . '<a class="thumb" href="' . kv_url('product/' . (int)$p['id']) . '">'
       . ($p['image_url'] ? '<img src="' . kv_e(kv_img($p['image_url'])) . '" alt="' . kv_e($p['name']) . '" loading="lazy">' : '')
       . '</a><div class="b">'
       . '<a class="nm" href="' . kv_url('product/' . (int)$p['id']) . '">' . kv_e($p['name']) . '</a>'
       . (($mdl = kv_model_display($p['model_number'], $p['name'])) !== '' ? '<div class="mn">' . kv_e($mdl) . '</div>' : '')
       . '<div class="pr">' . ($incl === null ? '<small>価格・納期はお問い合わせください</small>'
            : number_format($incl) . '円<small> 税込</small>') . '</div>'
       . '</div></div>';
}

function kv_pager(array $r, string $base): void
{
    if ($r['pages'] <= 1) { return; }
    $sep = strpos($base, '?') === false ? '?' : '&';
    echo '<div class="pager">';
    for ($i = max(1, $r['page'] - 3); $i <= min($r['pages'], $r['page'] + 3); $i++) {
        echo $i === $r['page'] ? '<span class="now">' . $i . '</span>'
                               : '<a href="' . kv_e($base . $sep . 'p=' . $i) . '">' . $i . '</a>';
    }
    echo '<span class="src" style="border:0;background:none">全' . number_format($r['total']) . '件</span>';
    echo '</div>';
}

/**
 * 購入手続きのステップ帯。**おちゃのこネットと同じ4段**にする。
 *   STEP 1 購入者 → STEP 2 お届け先・お支払い → STEP 3 確認 → STEP 4 完了
 * （www.exdirect.net の cart_step_table を実測して合わせた。2026-09-14）
 */
function kv_steps(int $now): void
{
    $steps = [1 => '購入者', 2 => 'お届け先・お支払い', 3 => '確認', 4 => '完了'];
    echo '<div class="steps">';
    foreach ($steps as $i => $label) {
        $cls = $i === $now ? ' now' : ($i < $now ? ' done' : '');
        echo '<div class="s' . $cls . '"><b>STEP ' . $i . '</b>' . kv_e($label) . '</div>';
    }
    echo '</div>';
}

/** 都道府県。おちゃのこネットと同じくプルダウンで選ばせる。 */
function kv_prefs(): array
{
    return ['北海道','青森県','岩手県','宮城県','秋田県','山形県','福島県','茨城県','栃木県','群馬県',
            '埼玉県','千葉県','東京都','神奈川県','新潟県','富山県','石川県','福井県','山梨県','長野県',
            '岐阜県','静岡県','愛知県','三重県','滋賀県','京都府','大阪府','兵庫県','奈良県','和歌山県',
            '鳥取県','島根県','岡山県','広島県','山口県','徳島県','香川県','愛媛県','高知県','福岡県',
            '佐賀県','長崎県','熊本県','大分県','宮崎県','鹿児島県','沖縄県'];
}
