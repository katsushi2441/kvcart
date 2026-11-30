<?php
/**
 * 選び方ガイド（/guide/<slug>・2026-11-19）
 *
 * 型番を知らない人が使う品目の言葉（騒音計・照度計・紫外線強度計・レジまわり など）で検索に出るため、
 * また ChatGPT・Google の AI による概要に引用されやすくするため（AEO・GEO）、品目ごとの選び方を1ページにまとめ、
 * その店で売っている商品へ案内する。
 *
 * 中身は kv_data/guides/<slug>.json（プログラムを触らずに足せる）:
 *   {"slug","title","desc","lead","html","products":[商品ID],"faq":[{"q","a"}],"related_makers":[メーカーID],"checked_at",
 *    "kind": "guide"（選び方ガイド・省略時）| "parts"（機種別の交換部品：UPS の機種ごとの交換用バッテリーなど・2026-11-19）}
 * 本文（html）の中は店の中へのリンクだけ（外部リンクは置かない）。価格は書かない（商品カードが今の価格を出す）。
 */
declare(strict_types=1);

/** ガイドの種類の名前。 */
function kv_guide_kind_label(string $kind): string
{
    return $kind === 'parts' ? '機種別の交換部品' : ($kind === 'blog' ? 'X-Direct ブログ' : '選び方ガイド');
}

/**
 * ブログ記事（kind=blog・2026-11-30）。exbridge.jp/vibeblog/ に書いていた X-Direct 向けの記事（メーカーの驚きの実績・選び方）を、
 * 商品と同じ exdirect.net に置く（ユーザー「exdirect.net/guide/ に /vibeblog/ のようなブログ記事を投稿しよう」。
 * exbridge.jp に置いた51本は2週間で検索の表示177回・クリック3回だった）。
 * 追加の項目: "date"（公開日 YYYY-MM-DD）, "image"（OGP に使う画像の絶対URL）, "keyword"（狙う検索語）, "moved_from"（元の URL）。
 * 本文 html は元の原稿（vwork/blog/*.md）から kvcart-sales/guide_blog_20261130/build_guides.py で作る。
 */
function kv_guide_is_blog(array $d): bool
{
    return ($d['kind'] ?? 'guide') === 'blog';
}

/** すべてのガイド（slug => データ）。 */
function kv_guides(): array
{
    static $g = null;
    if ($g !== null) { return $g; }
    $g = [];
    foreach (glob(KV_DATA . '/guides/*.json') ?: [] as $f) {
        $d = json_decode((string)file_get_contents($f), true);
        if (is_array($d) && !empty($d['slug']) && preg_match('/^[a-z0-9-]+$/', (string)$d['slug']) && !empty($d['title'])) {
            $g[(string)$d['slug']] = $d;
        }
    }
    ksort($g);
    return $g;
}

/** ガイドの一覧ページ（/guide）。 */
function kv_page_guide_index(): void
{
    $g = kv_guides();
    kv_head('ブログ・選び方ガイドと機種別の交換部品', '取り扱いメーカーの知られざる実績や業務用の機械の選び方のブログ、計測機器・店舗機器などの選び方、UPS など機種ごとの交換部品（交換用バッテリーなど）をまとめています。', '/guide');
    echo '<div class="wrap"><nav class="crumb"><a href="' . kv_url('') . '">トップ</a> › ガイド</nav><h1>ブログ・選び方ガイドと機種別の交換部品</h1>';
    foreach (['blog', 'guide', 'parts'] as $kind) {
        $list = array_filter($g, fn($d) => ($d['kind'] ?? 'guide') === $kind);
        if (!$list) { continue; }
        if ($kind === 'blog') {
            uasort($list, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strcmp((string)$a['title'], (string)$b['title']));
            echo '<h2>' . kv_e(kv_guide_kind_label($kind)) . '</h2><p class="src">取り扱っているメーカーの知られざる実績や、業務用の機械の選び方をまとめています。</p><div class="panel"><ul>';
            foreach ($list as $s => $d) {
                echo '<li><a href="' . kv_url('guide/' . $s) . '">' . kv_e($d['title']) . '</a>'
                   . '<div class="src">' . kv_e((string)($d['date'] ?? '')) . (!empty($d['desc']) ? '　' . kv_e(mb_substr((string)$d['desc'], 0, 90)) . '…' : '') . '</div></li>';
            }
            echo '</ul></div>';
            continue;
        }
        echo '<h2>' . kv_e(kv_guide_kind_label($kind)) . '</h2><div class="panel"><ul>';
        foreach ($list as $s => $d) {
            echo '<li><a href="' . kv_url('guide/' . $s) . '">' . kv_e($d['title']) . '</a>'
               . ($kind === 'guide' && !empty($d['desc']) ? '<div class="src">' . kv_e($d['desc']) . '</div>' : '') . '</li>';
        }
        echo '</ul></div>';
    }
    echo '</div>';
    kv_footer();
}

/** ガイド1本（/guide/<slug>）。 */
function kv_page_guide(string $slug): void
{
    $d = kv_guides()[$slug] ?? null;
    $path = '/guide/' . $slug;
    if (!$d) {
        http_response_code(404);
        kv_head('ページが見つかりません', '', $path, ['noindex' => true]);
        echo '<div class="wrap"><h1>ページが見つかりません</h1><p><a class="btn" href="' . kv_url('guide') . '">選び方ガイドの一覧</a></p></div>';
        kv_footer();
        return;
    }
    $o = kv_origin();
    $faq = array_values(array_filter((array)($d['faq'] ?? []), fn($x) => !empty($x['q']) && !empty($x['a'])));
    $prods = [];
    foreach ((array)($d['products'] ?? []) as $pid) { if ($p = kv_product((int)$pid)) { $prods[] = $p; } }
    $date = (string)($d['date'] ?? $d['checked_at'] ?? '');
    $blog = kv_guide_is_blog($d);
    $graph = ['@context' => 'https://schema.org', '@graph' => array_values(array_filter([
        ['@type' => $blog ? 'BlogPosting' : 'Article', 'headline' => (string)$d['title'], 'description' => (string)($d['desc'] ?? ''), 'url' => $o . $path,
         'image' => !empty($d['image']) ? (string)$d['image'] : null, 'keywords' => !empty($d['keyword']) ? (string)$d['keyword'] : null,
         'datePublished' => $date ?: null, 'dateModified' => $date ?: null, 'inLanguage' => 'ja',
         'author' => ['@type' => 'Organization', 'name' => kv_shop('company')],
         'publisher' => ['@type' => 'Organization', 'name' => kv_shop('company')]],
        ['@type' => 'BreadcrumbList', 'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'トップ', 'item' => $o . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => kv_guide_kind_label((string)($d['kind'] ?? 'guide')), 'item' => $o . '/guide'],
            ['@type' => 'ListItem', 'position' => 3, 'name' => (string)$d['title']]]],
        $faq ? ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($x) => ['@type' => 'Question', 'name' => (string)$x['q'],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => (string)$x['a']]], $faq)] : null,
        $prods ? ['@type' => 'ItemList', 'name' => (string)$d['title'] . '：' . kv_shop('name') . 'の取扱商品', 'itemListElement' => array_map(
            fn($p, $k) => ['@type' => 'ListItem', 'position' => $k + 1, 'url' => $o . '/product/' . (int)$p['id'], 'name' => (string)$p['name']],
            $prods, array_keys($prods))] : null,
    ]))];
    array_walk($graph['@graph'], function (&$n) { $n = array_filter($n, fn($v) => $v !== null); });
    kv_head((string)$d['title'], (string)($d['desc'] ?? ''), $path, ['jsonld' => $graph, 'image' => (string)($d['image'] ?? ''), 'og_type' => $blog ? 'article' : 'website']);
    echo '<div class="wrap"><nav class="crumb"><a href="' . kv_url('') . '">トップ</a> › <a href="' . kv_url('guide') . '">' . kv_e(kv_guide_kind_label((string)($d['kind'] ?? 'guide'))) . '</a> › '
       . kv_e($d['title']) . '</nav><h1>' . kv_e($d['title']) . '</h1>'
       . ($blog && $date !== '' ? '<p class="src">' . kv_e(preg_replace('/^(\d{4})-(\d{2})-(\d{2})$/', '$1年$2月$3日', $date)) . '　' . kv_e(kv_shop('company')) . ' 小嶋</p>' : '')
       . (!empty($d['lead']) ? '<p class="lead">' . kv_e($d['lead']) . '</p>' : '')
       . '<div class="panel desc guide">' . (string)($d['html'] ?? '') . '</div>';
    if ($prods) {
        echo '<h2>' . ($blog ? 'この記事で紹介した商品' : kv_e(kv_shop('name')) . 'で扱っている機種') . '</h2><div class="grid">';
        foreach ($prods as $p) { kv_card($p); }
        echo '</div>';
    }
    if ($faq) {
        echo '<h2>よくある質問</h2><div class="faq">';
        foreach ($faq as $x) { echo '<h3>' . kv_e($x['q']) . '</h3><p>' . kv_e($x['a']) . '</p>'; }
        echo '</div>';
    }
    $mk = [];
    foreach ((array)($d['related_makers'] ?? []) as $mid) { if ($m = kv_maker((int)$mid)) { $mk[] = $m; } }
    if ($mk) {
        echo '<p>' . implode('　', array_map(fn($m) => '<a href="' . kv_url('product-group/' . (int)$m['id']) . '">' . kv_e($m['name']) . 'の商品一覧</a>', $mk)) . '</p>';
    }
    if ($blog) {
        $more = array_slice(array_filter(kv_guides(), fn($x, $k) => kv_guide_is_blog($x) && $k !== $slug, ARRAY_FILTER_USE_BOTH), 0, 6, true);
        if ($more) {
            echo '<h2>ほかのブログ記事</h2><div class="panel"><ul>';
            foreach ($more as $s => $x) { echo '<li><a href="' . kv_url('guide/' . $s) . '">' . kv_e($x['title']) . '</a></li>'; }
            echo '</ul><p><a href="' . kv_url('guide') . '">ブログ・ガイドの一覧</a></p></div>';
        }
        echo '</div>';
    } else {
        echo '<p class="src">機種の選び方や在庫・納期は、商品ページのお問い合わせからお気軽にどうぞ。メーカーに確認してご案内します。'
           . ($date !== '' ? '（' . kv_e($date) . ' 時点）' : '') . '</p></div>';
    }
    kv_footer();
}

/** メーカーの一覧ページ・商品ページに出す、関係するガイドへの案内。$mid: メーカーID、$pid: 商品ID（0 なら見ない）。 */
function kv_guide_links(int $mid, int $pid = 0): string
{
    $hit = [];
    foreach (kv_guides() as $s => $d) {
        $byP = $pid > 0 && in_array($pid, array_map('intval', (array)($d['products'] ?? [])), true);
        $byM = $pid === 0 && in_array($mid, array_map('intval', (array)($d['related_makers'] ?? [])), true);
        if ($byP || $byM) { $hit[$s] = $d; }
    }
    if (!$hit) { return ''; }
    $out = '';
    foreach (['blog', 'guide', 'parts'] as $kind) {
        $list = array_filter($hit, fn($d) => ($d['kind'] ?? 'guide') === $kind);
        if (!$list) { continue; }
        $more = count($list) > 8 ? '　ほか' . (count($list) - 8) . '件（<a href="' . kv_url('guide') . '">一覧</a>）' : '';
        $list = array_slice($list, 0, 8, true);
        $out .= '<p class="src">' . kv_e(kv_guide_kind_label($kind)) . '：' . implode('　', array_map(fn($s, $d) => '<a href="' . kv_url('guide/' . $s) . '">' . kv_e($d['title']) . '</a>',
            array_keys($list), $list)) . $more . '</p>';
    }
    return $out;
}
