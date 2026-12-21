<?php
/**
 * ブログ・選び方ガイド（/guide）を、お客様の AI が読むための MCP の入口（/guide/mcp・2026-12-22）。
 *
 *   POST /guide/mcp   MCP（Streamable HTTP・JSON-RPC 2.0）。読むだけ・鍵なし。道具は blog_search・blog_read・blog_steps
 *   GET  /guide/mcp   ブラウザ向けの案内（つなぎ方・AI ができること）
 *
 * 記事は kv_data/guides/<slug>.json（kv_guide.php と同じ台帳）。本文の html を Markdown ふうの文にして返す。
 * blog_steps が返すのは、原稿に <!-- ai-steps --> 〜 <!-- /ai-steps --> の印を付けた部分だけ。
 * 機械からの要求は、index.php がセッションを始める前に kv_guide_mcp_machine() で応える（セッションのファイルを増やさない）。
 */
declare(strict_types=1);

require_once __DIR__ . '/kv_blog_mcp_core.php';

/** AI に登録する名前。店ごとに kv_config.php の KV_GUIDE_MCP_NAME で変えられる。 */
function kv_guide_mcp_name(): string
{
    if (defined('KV_GUIDE_MCP_NAME') && preg_match('/^[a-z0-9][a-z0-9-]{1,40}$/', (string)KV_GUIDE_MCP_NAME)) { return (string)KV_GUIDE_MCP_NAME; }
    return kv_is_xdirect() ? 'xdirect-guide' : 'shop-guide';
}

/** 「◯◯ のブログ」。ブログの名前に店の名前が入っているとき（X-Direct ブログ）は重ねない。 */
function kv_guide_mcp_blog_name(): string
{
    $blog = kv_guide_kind_label('blog'); $shop = kv_shop('name');
    return ($shop === '' || mb_strpos($blog, $shop) !== false) ? $blog : $shop . ' の' . $blog;
}

/** 記事に AI 向けの手順（印）があるか。 */
function kv_guide_has_steps(array $d): bool
{
    return (bool)preg_match('~<!--\s*ai-steps\s*-->~', (string)($d['html'] ?? ''));
}

/** 窓口に渡す記事の出どころ。 */
function kv_guide_mcp_source(): array
{
    $o = kv_origin();
    $blog = kv_guide_mcp_blog_name();
    return [
        'name'  => kv_guide_mcp_name(),
        'title' => $blog . '・選び方ガイド',
        'about' => kv_shop('company') . 'が運営する ' . kv_shop('name') . ' の、ブログと品目ごとの選び方ガイドです。',
        'list'  => function () use ($o) {
            static $rows = null;
            if ($rows !== null) { return $rows; }
            $g = kv_guides();
            // 新しい順。置いた日時（published_at）、無ければ公開日（date）、それも無い選び方ガイドは確かめた日（checked_at）
            $key = fn($d) => (string)($d['published_at'] ?? '') !== '' ? (string)$d['published_at'] : ((string)($d['date'] ?? $d['checked_at'] ?? '') . 'T00:00:00+09:00');
            uasort($g, fn($a, $b) => strcmp($key($b), $key($a)));
            $rows = [];
            foreach ($g as $s => $d) {
                $kind = (string)($d['kind'] ?? 'guide');
                $tags = array_values(array_unique(array_filter(array_merge(
                    [kv_guide_kind_label($kind)], !empty($d['category']) ? [(string)$d['category']] : [], array_map('strval', (array)($d['tags'] ?? []))))));
                preg_match_all('~<h[23][^>]*>(.*?)</h[23]>~is', (string)($d['html'] ?? ''), $m);
                $rows[] = [
                    'slug' => (string)$s, 'title' => (string)$d['title'], 'description' => (string)($d['desc'] ?? ''),
                    'date' => (string)($d['date'] ?? $d['checked_at'] ?? ''), 'url' => $o . '/guide/' . $s,
                    'keyword' => (string)($d['keyword'] ?? ''), 'tags' => $tags,
                    'headings' => array_slice(array_values(array_filter(array_map(fn($x) => trim(html_entity_decode(strip_tags($x), ENT_QUOTES | ENT_HTML5, 'UTF-8')), $m[1]))), 0, 24),
                    'has_steps' => kv_guide_has_steps($d),
                ];
            }
            return $rows;
        },
        'read'  => function ($slug) {
            $d = kv_guides()[(string)$slug] ?? null;
            if (!$d) { return null; }
            $html = (string)($d['html'] ?? '');
            $md = (!empty($d['lead']) ? (string)$d['lead'] . "\n\n" : '') . bmcp_html_to_md($html);
            foreach ((array)($d['faq'] ?? []) as $x) {
                if (!empty($x['q']) && !empty($x['a'])) { $md .= "\n\n### " . $x['q'] . "\n\n" . $x['a']; }
            }
            return ['markdown' => trim($md), 'steps' => bmcp_steps_from_html($html)];
        },
    ];
}

/** /guide/mcp への機械（MCP のクライアント）からの要求なら、応えて true。ブラウザの GET やほかの住所なら false。 */
function kv_guide_mcp_machine(): bool
{
    $p = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
    if ($p === '' && isset($_SERVER['PATH_INFO'])) { $p = (string)$_SERVER['PATH_INFO']; }
    if (!preg_match('#/guide/mcp/?$#', $p)) { return false; }
    return bmcp_serve(kv_guide_mcp_source());
}

/** 記事の下に出す「この記事を AI に読ませる」の箱。 */
function kv_guide_ai_box(string $slug, array $d): string
{
    $steps = kv_guide_has_steps($d);
    $url = kv_origin() . '/guide/mcp';
    $ask = $steps ? $slug . ' の手順を読んで、私の環境で進めて' : $slug . ' を読んで、うちの場合はどれを選べばよいか教えて';
    return '<section class="kvai" style="min-width:0;max-width:100%;box-sizing:border-box;margin:22px 0;padding:14px 18px;border:1px solid #d9e2ec;border-radius:10px;background:#f7fafc">'
         . '<h2 style="margin:0 0 6px;font-size:17px">この記事を、お使いの AI に読ませる</h2>'
         . '<p style="margin:6px 0;font-size:14px">' . ($steps
              ? 'この記事には、AI 向けの手順があります。お使いの AI（Claude Code など）をつなぐと、AI が手順を読み、確認を取りながらお手元で進めます。'
              : 'お使いの AI（Claude Code など）をつなぐと、AI が記事を探して本文を読み、質問に答えられます。') . '</p>'
         . '<pre style="margin:8px 0;padding:10px 12px;white-space:pre-wrap;word-break:break-all;background:#12232e;color:#e8f1f5;border-radius:8px;font-size:13px"><code>'
         . kv_e('claude mcp add --transport http ' . kv_guide_mcp_name() . ' ' . $url) . '</code></pre>'
         . '<p style="margin:6px 0;font-size:14px">つないだあとの頼み方の例：「' . kv_e($ask) . '」　<a href="' . kv_url('guide/mcp') . '">つなぎ方のくわしい説明</a></p></section>';
}

/** 案内のページ（/guide/mcp をブラウザで開いたとき）。 */
function kv_page_guide_mcp(): void
{
    $o = kv_origin(); $url = $o . '/guide/mcp'; $name = kv_guide_mcp_name();
    $blog = kv_guide_kind_label('blog');
    $title = $blog . 'を AI に読ませる（MCP）';
    $desc = kv_guide_mcp_blog_name() . 'と選び方ガイドは、お使いの AI（Claude Code など）から読めます。AI が記事を探して本文を読み、記事に書いた手順を、確認を取りながらお手元で進めます。つなぎ方と、AI ができることをまとめました。';
    $ld = ['@context' => 'https://schema.org', '@graph' => [
        ['@type' => 'WebPage', 'name' => $title, 'description' => $desc, 'url' => $url, 'inLanguage' => 'ja',
         'publisher' => ['@type' => 'Organization', 'name' => kv_shop('company')]],
        ['@type' => 'BreadcrumbList', 'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'トップ', 'item' => $o . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => $blog, 'item' => $o . '/guide'],
            ['@type' => 'ListItem', 'position' => 3, 'name' => $title]]]]];
    kv_head($title, $desc, '/guide/mcp', ['jsonld' => $ld]);
    $add = 'claude mcp add --transport http ' . $name . ' ' . $url;
    $copy = $title . '｜' . kv_shop('name') . "\n" . $url;
    $xurl = 'https://x.com/intent/post?text=' . rawurlencode('【' . kv_shop('name') . '】' . $title) . '&url=' . rawurlencode($url);
    $pre = 'margin:8px 0;padding:10px 12px;white-space:pre-wrap;word-break:break-all;background:#12232e;color:#e8f1f5;border-radius:8px;font-size:13px';
    $with = array_filter(kv_guides(), 'kv_guide_has_steps');
    echo kv_guide_blog_css() . '<div class="wrap"><nav class="crumb"><a href="' . kv_url('') . '">トップ</a> › <a href="' . kv_url('guide') . '">' . kv_e($blog) . '</a> › ' . kv_e($title) . '</nav>'
       . '<h1>' . kv_e($title) . '</h1>'
       . '<div class="xbshare"><button type="button" data-copy="' . kv_e($copy) . '" onclick="var b=this,t=b.dataset.copy;(navigator.clipboard?navigator.clipboard.writeText(t):Promise.reject()).then(function(){b.textContent=\'コピーしました\'},function(){window.prompt(\'コピーしてください\',t)})">タイトルとURLをコピー</button>'
       . '<a class="x" href="' . kv_e($xurl) . '" target="_blank" rel="noopener">Xで共有</a></div>'
       . '<p class="lead">' . kv_e($desc) . '</p>'
       . '<div class="panel desc guide">'
       . '<h2>つなぎ方</h2><p>つなぐ先は次の URL です。MCP（Streamable HTTP）で、鍵は要りません。</p>'
       . '<pre style="' . $pre . '"><code>' . kv_e($url) . '</code></pre>'
       . '<p>Claude Code なら、次の1行でつながります。</p><pre style="' . $pre . '"><code>' . kv_e($add) . '</code></pre>'
       . '<p>ほかの AI でも、MCP のサーバーを URL で足せるものなら、同じ URL を登録すれば使えます。</p>'
       . '<h2>AI ができること</h2><ul>'
       . '<li><code>blog_search</code> … 言葉・タグ・日付で記事を探す</li>'
       . '<li><code>blog_read</code> … 記事1本の本文を読む</li>'
       . '<li><code>blog_steps</code> … 記事に書いた手順（コマンド・設定・確かめ方）だけを読む</li></ul>'
       . '<p>読むだけの窓口です。この窓口が、あなたの機械で何かを実行することも、注文を入れることもありません。</p>'
       . '<h2>頼み方の例</h2><ul>'
       . '<li>「ブログから、うちの用途に合う機種の選び方の記事を探して、要点を教えて」</li>'
       . '<li>「この記事を読んで、うちの場合はどれを選べばよいか考えて」</li>'
       . '<li>「この記事の手順を読んで、私の環境で進めて」</li></ul>'
       . '<h2>記事の手順を AI に進めてもらう</h2>'
       . '<p>手順として返すのは、書き手が「AI 向けの手順」として印を付けた記事だけです。印の無い記事は、読むだけにしています。</p>'
       . '<p>手順には、何をするか、どこが変わるか、どう確かめるかを書いています。AI は進める前に内容を示して確認を取ります。進めるのはあなたの手元の AI で、決めるのはあなたです。</p>';
    if ($with) {
        echo '<h2>AI 向けの手順がある記事</h2><ul>';
        foreach (array_slice($with, 0, 30, true) as $s => $d) { echo '<li><a href="' . kv_url('guide/' . $s) . '">' . kv_e((string)$d['title']) . '</a></li>'; }
        echo '</ul>';
    }
    echo '</div><p><a class="btn ghost" href="' . kv_url('guide') . '">' . kv_e($blog) . 'の一覧へ</a></p></div>';
    kv_footer();
}
