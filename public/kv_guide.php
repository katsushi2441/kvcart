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
/** 記事の本文の2つ目の h2 の前に業務システムの相談の欄を入れる（2026-12-23）。見出しが2つ未満なら何もしない（記事の終わりの欄だけになる） */
function kv_guide_consult_mid(string $html, string $title): string
{
    $box = kv_consult_box('guide-mid', $title);
    if ($box === '' || preg_match_all('/<h2[\s>]/i', $html, $m, PREG_OFFSET_CAPTURE) < 2) { return $html; }
    $at = $m[0][1][1];
    return substr($html, 0, $at) . $box . substr($html, $at);
}

/**
 * 検索結果に出す題名と説明（2026-12-30）。記事の JSON に "seo_title"・"seo_desc" があればそれを、無ければ title・desc を使う。
 * 本文の見出し（h1）と一覧の題名は title のまま。表示が多いのに押されない記事の題名を、本文を変えずに検索の言葉に合わせるため。
 */
function kv_guide_seo(array $d): array
{
    return [(string)(($d['seo_title'] ?? '') !== '' ? $d['seo_title'] : ($d['title'] ?? '')),
            (string)(($d['seo_desc'] ?? '') !== '' ? $d['seo_desc'] : ($d['desc'] ?? ''))];
}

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
            // 並べる日時: published_at（置いたときの日時・2026-12-17 から）。無ければ日付の0時（2026-12-17 ユーザー「/guide/も日時順がいい」）
            $d['_sort'] = (string)($d['published_at'] ?? '') !== '' ? (string)$d['published_at'] : ((string)($d['date'] ?? '') . 'T00:00:00+09:00');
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
    $blogs = kv_guide_blogs();
    $o = kv_origin();
    $ld = ['@context' => 'https://schema.org', '@graph' => [
        ['@type' => 'Blog', 'name' => 'X-Direct ブログ', 'url' => $o . '/guide', 'inLanguage' => 'ja',
         'publisher' => ['@type' => 'Organization', 'name' => kv_shop('company')],
         'blogPost' => array_values(array_map(fn($s, $d) => ['@type' => 'BlogPosting', 'headline' => (string)$d['title'], 'url' => $o . '/guide/' . $s,
             'datePublished' => (string)($d['date'] ?? ''), 'image' => (string)($d['image'] ?? '')], array_keys(array_slice($blogs, 0, 30, true)), array_slice($blogs, 0, 30, true)))],
        ['@type' => 'BreadcrumbList', 'itemListElement' => [['@type' => 'ListItem', 'position' => 1, 'name' => 'トップ', 'item' => $o . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'X-Direct ブログ']]]]];
    kv_head('X-Direct ブログ｜取り扱いメーカーの実績と、業務用の機械の選び方', 'AIだけが仕事する会社で、もう一度、株式上場を目指す、工具・機械・厨房機器の通販 X-Direct のブログです。取り扱っているメーカーの知られざる実績（はやぶさの電池・国際宇宙ステーション・省エネ大賞など）や、業務用の機械の選び方、計測機器の選び方、UPS など機種ごとの交換部品をまとめています。', '/guide',
        ['jsonld' => $ld, 'image' => $blogs ? (string)(reset($blogs)['image'] ?? '') : '']);
    echo kv_guide_blog_css() . '<div class="wrap">' . kv_guide_blog_index_html($blogs);
    foreach (['blog', 'guide', 'parts'] as $kind) {
        $list = array_filter($g, fn($d) => ($d['kind'] ?? 'guide') === $kind);
        if (!$list) { continue; }
        if ($kind === 'blog') { continue; }   // ブログは上の kv_guide_blog_index_html() で出す
        echo '<h2 class="xbh2" id="' . $kind . '">' . ($kind === 'guide' ? '品目別の選び方ガイド' : '機種別の交換部品') . '</h2><div class="panel"><ul>';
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
    if (kv_guide_is_blog($d)) { kv_page_guide_blog($slug, $d); return; }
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
    [$st, $sd] = kv_guide_seo($d);
    kv_head($st, $sd, $path, ['jsonld' => $graph, 'image' => (string)($d['image'] ?? ''), 'og_type' => $blog ? 'article' : 'website']);
    echo '<div class="wrap"><nav class="crumb"><a href="' . kv_url('') . '">トップ</a> › <a href="' . kv_url('guide') . '">' . kv_e(kv_guide_kind_label((string)($d['kind'] ?? 'guide'))) . '</a> › '
       . kv_e($d['title']) . '</nav><h1>' . kv_e($d['title']) . '</h1>'
       . ($blog && $date !== '' ? '<p class="src">' . kv_e(preg_replace('/^(\d{4})-(\d{2})-(\d{2})$/', '$1年$2月$3日', $date)) . '　' . kv_e(kv_shop('company')) . ' 小嶋</p>' : '')
       . (!empty($d['lead']) ? '<p class="lead">' . kv_e($d['lead']) . '</p>' : '')
       . '<div class="panel desc guide">' . kv_guide_consult_mid((string)($d['html'] ?? ''), (string)($d['title'] ?? '')) . kv_guide_book_line($d) . '</div>' . kv_guide_ai_box($slug, $d);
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
    echo kv_consult_box('guide', (string)($d['title'] ?? ''));   // 業務システムの相談（2026-12-23）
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
    $hit = []; $sameMaker = [];
    foreach (kv_guides() as $s => $d) {
        $inM = $mid > 0 && in_array($mid, array_map('intval', (array)($d['related_makers'] ?? [])), true);
        $byP = $pid > 0 && in_array($pid, array_map('intval', (array)($d['products'] ?? [])), true);
        if ($byP || ($pid === 0 && $inM)) { $hit[$s] = $d; }
        elseif ($pid > 0 && $inM) { $sameMaker[$s] = $d; }
    }
    // 商品ページで、その商品を紹介した記事が無いときは、同じメーカーの記事を3本まで案内する（2026-12-13）。
    // ChatGPT から商品ページに来た人の大半が1ページで帰っていたため、選び方・メーカーの話の記事へ進めるようにする。
    if (!$hit && $sameMaker) {
        uasort($sameMaker, fn($a, $b) => strcmp((string)($b['date'] ?? $b['checked_at'] ?? ''), (string)($a['date'] ?? $a['checked_at'] ?? '')));   // 新しい順
        $sameMaker = array_slice($sameMaker, 0, 3, true);
        return '<p class="src">' . kv_e('このメーカーの記事') . '：' . implode('　', array_map(fn($s, $d) => '<a href="' . kv_url('guide/' . $s) . '">' . kv_e($d['title']) . '</a>',
            array_keys($sameMaker), $sameMaker)) . '</p>';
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

/* ---------------------------------------------------------------- X-Direct ブログ（kind=blog）の見た目（2026-11-30）
 * ユーザー「vibeblogみたいに、一覧ページも、記事ページもちゃんとデザインして」。exbridge.jp/vibeblog/ と同じ組み立て:
 *   一覧 = 小見出し・題・本数・記事を探す・種類で絞る・見出し画像つきのカード／記事 = 見出し画像・題・日付と読む時間・書いた人・
 *   要約の箱・共有（タイトルとURLをコピー・Xで共有）・この記事の答え・本文・紹介した商品・ほかの記事・書いた人。
 * コピーの文面は題＋概要＋URL（2026-12-01 ユーザー指示で【X-Direct ブログ】は付けない。vibeblog と同じ）。 */

/** ブログ記事だけ（新しい順）。 */
function kv_guide_blogs(): array
{
    $b = array_filter(kv_guides(), fn($d) => kv_guide_is_blog($d));
    // 公開日時（published_at）の新しい順（題名の文字順にすると「AI駆動…」が先・漢字の題が最後に沈んだ。2026-12-17 ユーザー「ソートがおかしい？」「日時順がいい」）
    uasort($b, fn($x, $y) => strcmp((string)($y['_sort'] ?? ''), (string)($x['_sort'] ?? '')) ?: strcmp((string)$x['title'], (string)$y['title']));
    return $b;
}

/** ブログの種類（表示の順）。 */
function kv_guide_blog_cats(): array
{
    return ['メーカーの話', '選び方', '取り扱いメーカー', 'ニュースと備え', 'お知らせ'];
}

function kv_guide_date_ja(string $d): string
{
    return preg_replace('/^(\d{4})-0?(\d{1,2})-0?(\d{1,2})$/', '$1年$2月$3日', $d) ?? $d;
}

function kv_guide_blog_css(): string
{
    return '<style>
.xbh{margin:8px 0 18px}.xbh .k{font-size:12px;font-weight:800;color:#0a7f78;letter-spacing:.08em}
.xbh h1{font-size:clamp(26px,4.6vw,40px);margin:6px 0 8px;line-height:1.3}.xbh p{margin:0;color:#475569;line-height:1.8}
.xbtop{display:grid;gap:18px}@media(min-width:980px){.xbtop{grid-template-columns:1fr 320px;align-items:start}}
.xbsearch{width:100%;box-sizing:border-box;padding:13px 16px;border:2px solid #f59e0b;border-radius:12px;font-size:16px;margin:12px 0 10px;background:#fff}
.xbchips{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 18px}.xbchips button{border:1px solid #cfe3e1;background:#fff;color:#0f3d3a;border-radius:999px;padding:7px 14px;font-size:14px;cursor:pointer}
.xbchips button.on{background:#0a7f78;color:#fff;border-color:#0a7f78}
.xbh2{font-size:21px;border-left:5px solid #0a7f78;padding-left:10px;margin:26px 0 14px}
.xbgrid{display:grid;gap:16px;grid-template-columns:repeat(auto-fill,minmax(min(100%,300px),1fr))}
.xbcard{display:flex;flex-direction:column;background:#fff;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden;color:inherit;text-decoration:none;transition:box-shadow .15s,transform .15s}
.xbcard:hover{box-shadow:0 8px 24px rgba(15,61,58,.12);transform:translateY(-2px)}
.xbcard img{width:100%;height:auto;aspect-ratio:1200/630;object-fit:cover;display:block;background:#eef5f4}
.xbcard .b{padding:12px 14px 16px}.xbcard .m{font-size:12px;color:#0a7f78;font-weight:700;margin-bottom:6px}
.xbcard .m span{display:inline-block;background:#e6f4f2;border-radius:6px;padding:1px 7px;margin-right:6px}
.xbcard b{display:block;font-size:16px;line-height:1.55;color:#0f172a}.xbcard .d{font-size:13px;color:#64748b;line-height:1.7;margin-top:6px;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.xbside{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:16px}
.xbme{display:flex;gap:12px;align-items:center}.xbme img{width:64px;height:64px;border-radius:12px;object-fit:cover;background:#f1f5f9}
.xbme b{font-size:16px}.xbme small{display:block;color:#64748b;font-size:12px}
.xbside p{font-size:13px;line-height:1.8;color:#475569;margin:10px 0}.xbside a.l{display:flex;justify-content:space-between;border:1.5px solid #0f172a;border-radius:10px;padding:9px 12px;margin-top:8px;font-weight:700;font-size:14px;color:#0f172a;text-decoration:none}
.xbside a.l span{color:#f59e0b}.xbside ul{margin:6px 0 0;padding-left:18px;font-size:14px;line-height:1.7}
.xbart{display:grid;gap:24px}@media(min-width:1000px){.xbart{grid-template-columns:minmax(0,1fr) 300px;align-items:start}.xbart aside{position:sticky;top:12px}}
.xbeye{width:100%;height:auto;border-radius:14px;display:block;border:1px solid #e2e8f0}
.xbtitle{font-size:clamp(22px,3.6vw,32px);line-height:1.45;margin:18px 0 10px}
.xbmeta{font-size:13px;color:#64748b;display:flex;flex-wrap:wrap;gap:6px 14px}.xbmeta a{color:#0a7f78}
.xbby{display:flex;align-items:center;gap:8px;font-size:13px;color:#475569;margin:10px 0}.xbby img{width:28px;height:28px;border-radius:50%;flex:none}
.xbdesc{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px 16px;color:#475569;line-height:1.85;font-size:15px}
.xbshare{display:flex;flex-wrap:wrap;gap:8px;margin:14px 0}.xbshare button,.xbshare a{display:inline-flex;align-items:center;gap:6px;border:1.5px solid #0a7f78;background:#fff;color:#0a7f78;border-radius:999px;padding:9px 16px;font-weight:700;font-size:14px;cursor:pointer;text-decoration:none}
.xbshare a.x{border-color:#0f172a;color:#0f172a}
.xbans{border-left:5px solid #0a7f78;background:#effaf8;border-radius:10px;padding:14px 18px;margin:18px 0}.xbans .k{font-size:12px;font-weight:800;color:#0a7f78}.xbans h2{font-size:18px;margin:4px 0 6px;border:0;padding:0}.xbans p{margin:0;line-height:1.85}
.xbbody{font-size:16px;line-height:1.95;color:#1e293b}.xbbody h2{font-size:21px;border-left:5px solid #0a7f78;padding:2px 0 2px 12px;margin:36px 0 14px;line-height:1.5}
.xbbody h3{font-size:18px;margin:26px 0 10px}.xbbody p{margin:0 0 16px}.xbbody ul,.xbbody ol{padding-left:22px;margin:0 0 16px}.xbbody li{margin:4px 0}
.xbbody img{max-width:100%;height:auto;border-radius:10px}.xbbody blockquote{margin:16px 0;padding:12px 16px;background:#f8fafc;border-left:4px solid #94a3b8;color:#334155}
.xbbody table{border-collapse:collapse;width:100%;margin:0 0 16px;font-size:14px}.xbbody th,.xbbody td{border:1px solid #e2e8f0;padding:6px 8px;text-align:left}
.xbbody a{color:#0a7f78;word-break:break-word}
.xbbook{margin-top:14px;padding-top:12px;border-top:1px dashed #e2e8f0}.xbbook .k{display:block;font-size:12px;font-weight:800;letter-spacing:.08em;color:#0a7f78;margin-bottom:8px}
.xbbook a.bk{display:flex;gap:12px;align-items:flex-start;text-decoration:none;color:#0f172a}.xbbook img{width:84px;height:auto;flex:none;border:1px solid #e2e8f0;border-radius:4px;box-shadow:0 3px 10px rgba(15,23,42,.15);background:#fff}
.xbbook .bb{display:flex;flex-direction:column;gap:4px;min-width:0}.xbbook b{font-size:15px;line-height:1.45}.xbbook .bp{font-size:12.5px;line-height:1.7;color:#475569}.xbbook .bl{font-size:13px;font-weight:700;color:#b35c00}
.xbmbook{display:none}@media(max-width:999px){.xbmbook{display:block;background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:12px 14px;margin:6px 0 14px}.xbmbook .xbbook{margin-top:0;padding-top:0;border-top:0}.xbmbook .xbbook img{width:72px}.xbart aside .xbbook{display:none}}
</style>';
}

/** おすすめ書籍（2026-12-16 ユーザー指示「exdirect.net/guide/ にも同じようにおすすめ書籍を載せて」。vibeblog の右の欄と同じ）。 */
function kv_guide_book_pick(string $ref, ?array $d = null): string
{
    $b = $d ? kv_guide_book_of($d) : null;
    if ($b) {
        return '<div class="xbbook"><span class="k">おすすめ書籍</span>' . ($b['subject'] !== '' ? '<p class="bp" style="margin:0 0 8px;font-size:12px;line-height:1.7;color:#475569">' . kv_e($b['subject']) . '</p>' : '')
             . '<a class="bk" href="https://www.exdirect.net/mind/' . kv_e($b['slug']) . '#ref=' . kv_e($ref . '-' . $b['slug']) . '">'
             . '<img src="https://www.exdirect.net/mind/pub/' . kv_e($b['slug']) . '/cover.jpg" width="960" height="1536" alt="' . kv_e('電子書籍『' . $b['title'] . '』の表紙') . '" loading="lazy">'
             . '<span class="bb"><b>' . kv_e($b['title']) . '</b>' . ($b['feature'] !== '' ? '<span class="bp">' . kv_e($b['feature']) . '</span>' : '') . '<span class="bl">本のページを見る →</span></span></a></div>';
    }
    return '<div class="xbbook"><span class="k">おすすめ書籍</span><a class="bk" href="https://www.exdirect.net/mind/ai-kiban#ref=' . kv_e($ref) . '">'
         . '<img src="https://www.exdirect.net/mind/pub/ai-kiban/cover.jpg" width="960" height="1536" alt="電子書籍『AIシステム基盤の作り方』の表紙" loading="lazy">'
         . '<span class="bb"><b>AIシステム基盤の作り方</b><span class="bp">AIが受注・メール・会計などの業務システムを直接操作できる土台の作り方を、当社の実例で書いた電子書籍です。</span><span class="bl">本のページを見る →</span></span></a></div>';
}

/**
 * 記事の本（2026-12-30。全記事が『AIシステム基盤』のままだった。vibeblog の build-vibeblog.ts の bookOf と同じ決まり）。
 * 記事の JSON に "book"（本の slug）があればその本、無ければ本文でいちばん多く紹介している本（同じ数なら先に出た本）。公開の本だけ。無ければ null（欄は既定の本）。
 */
function kv_guide_book_of(array $d): ?array
{
    $pub = [];
    foreach (kv_mind_books() as $m) { $pub[$m['slug']] = $m; }
    $s = (string)($d['book'] ?? '');
    if (!isset($pub[$s])) {
        preg_match_all('~(?:exdirect\.net|href=")/mind/([a-z0-9-]+)~', (string)($d['html'] ?? ''), $m);
        $n = [];
        foreach ($m[1] as $x) { if (isset($pub[$x]) && !in_array($x, ['ai-kiban', 'mind-vision'], true)) { $n[$x] = ($n[$x] ?? 0) + 1; } }
        if (!$n) { return null; }
        $s = (string)array_search(max($n), $n, true);
    }
    $j = json_decode((string)@file_get_contents(__DIR__ . '/mind/inc/books/' . $s . '.json'), true) ?: [];
    $sj = $j['subject'] ?? null;
    $names = is_array($sj) ? implode('・', array_map(fn($x) => $x . 'さん', (array)($sj['names'] ?? []))) : '';
    // 実在の方の本の一文は kmind の mind_subject_short_text と同じ文
    $subj = $names === '' ? '' : (!empty($sj['consent']) ? '※ この本は、' . $names . 'の了承をいただいて出版しています。'
        : '※ この本は、' . $names . 'の公開された発信をもとに、Kurage 出版の責任で書いたもので、ご本人の公認や監修を受けたものではありません。');
    return ['slug' => $s, 'title' => $pub[$s]['title'], 'feature' => (string)($j['feature']['title'] ?? ''), 'seo' => (string)($j['seo']['title'] ?? ''), 'subject' => $subj];
}

/** 本文の最後に、本のページへの文字のリンクを1行。本文に同じ本のリンクがあれば出さない */
function kv_guide_book_line(array $d): string
{
    $b = kv_guide_book_of($d);
    if (!$b || preg_match('~/mind/' . preg_quote($b['slug'], '~') . '(?![a-z0-9-])~', (string)($d['html'] ?? ''))) { return ''; }
    return ($b['subject'] !== '' ? '<p>' . kv_e($b['subject']) . '</p>' : '') . '<p>この話題の電子書籍：<a href="https://www.exdirect.net/mind/' . kv_e($b['slug']) . '#ref=guide-body-book-' . kv_e($b['slug']) . '">' . kv_e($b['seo'] !== '' ? $b['seo'] : $b['title']) . '</a></p>';
}

/** 書いた人の欄（一覧・記事の右）。 */
function kv_guide_blog_author(?array $d = null): string
{
    return '<div class="xbside"><div class="xbme"><img src="https://kurage.exbridge.jp/images/bittensorman.webp" width="64" height="64" alt="小嶋 篤"><div><small>書いている人</small><b>小嶋 篤</b><small>' . kv_e(kv_shop('company')) . ' 代表取締役</small></div></div>'
         . '<p>名古屋で、工具・機械・厨房機器の通販 ' . kv_e(kv_shop('name')) . ' を運営しています。メーカー・仕入先から直送する新品の正規品を、AIで運営する自社のシステムで扱っています。AIだけが仕事する会社で、もう一度、株式上場を目指しています。このブログでは、取り扱っているメーカーの話や、業務用の機械の選び方を書いています。</p>'
         . '<a class="l" href="' . kv_url('why-low-price') . '">' . kv_e(kv_shop('name')) . 'が安くできる理由<span>→</span></a>'
         . '<a class="l" href="' . kv_url('makers') . '">メーカーから商品を探す<span>→</span></a>'
         . '<a class="l" href="' . kv_url('contact') . '">型番が分からないときは相談<span>→</span></a>'
         . kv_guide_book_pick('guide-side-book', $d) . '</div>';
}

/** カード1枚。 */
function kv_guide_blog_card(string $s, array $d): string
{
    $img = (string)($d['image'] ?? '');
    return '<a class="xbcard" href="' . kv_url('guide/' . $s) . '" data-cat="' . kv_e((string)($d['category'] ?? '')) . '" data-q="' . kv_e(mb_strtolower((string)$d['title'] . ' ' . (string)($d['desc'] ?? '') . ' ' . implode(' ', (array)($d['tags'] ?? [])))) . '">'
         . ($img !== '' ? '<img src="' . kv_e($img) . '" width="1200" height="630" alt="' . kv_e((string)$d['title']) . '" loading="lazy" decoding="async">' : '')
         . '<div class="b"><div class="m">' . (!empty($d['category']) ? '<span>' . kv_e((string)$d['category']) . '</span>' : '') . kv_e(kv_guide_date_ja((string)($d['date'] ?? ''))) . '</div>'
         . '<b>' . kv_e((string)$d['title']) . '</b><div class="d">' . kv_e((string)($d['desc'] ?? '')) . '</div></div></a>';
}

/** 一覧の上の部分（ブログ）。 */
function kv_guide_blog_index_html(array $blogs): string
{
    $h = '<nav class="crumb"><a href="' . kv_url('') . '">トップ</a> › X-Direct ブログ</nav>'
       . '<div class="xbtop"><div><div class="xbh"><div class="k">X-Direct ブログ ・ ' . kv_e(kv_shop('company')) . '（名古屋）</div>'
       . '<h1>X-Direct ブログ</h1><p class="sub" style="font-size:19px;font-weight:800;line-height:1.5;margin:0 0 10px">AIだけが仕事する会社で、もう一度、株式上場を目指す</p><p>取り扱っているメーカーの知られざる実績や、業務用の機械の選び方を書いています。現在 <b>' . count($blogs) . '本</b>。'
       . '品目ごとの選び方は<a href="#guide">選び方ガイド</a>、UPS などの交換用バッテリーは<a href="#parts">機種別の交換部品</a>へ。</p></div>'
       . '<input class="xbsearch" id="xbq" type="search" placeholder="キーワードで記事を探す（例：はやぶさ、高圧洗浄機、インバーター）" aria-label="記事を探す">'
       . '<div class="xbchips" id="xbcat"><button type="button" class="on" data-c="">すべて</button>';
    $have = array_count_values(array_map(fn($d) => (string)($d['category'] ?? ''), $blogs));
    foreach (kv_guide_blog_cats() as $c) { if (!empty($have[$c])) { $h .= '<button type="button" data-c="' . kv_e($c) . '">' . kv_e($c) . '（' . $have[$c] . '）</button>'; } }
    $h .= '</div></div>' . kv_guide_blog_author() . '</div><h2 class="xbh2">新しい記事</h2><div class="xbgrid" id="xbgrid">';
    foreach ($blogs as $s => $d) { $h .= kv_guide_blog_card((string)$s, $d); }
    $h .= '</div><p id="xbnone" class="src" style="display:none">当てはまる記事がありません。</p>'
        . '<script>(function(){var q=document.getElementById("xbq"),c="",cs=document.querySelectorAll("#xbcat button"),cards=document.querySelectorAll("#xbgrid .xbcard"),no=document.getElementById("xbnone");'
        . 'function f(){var w=(q.value||"").toLowerCase().split(/\\s+/).filter(Boolean),n=0;cards.forEach(function(e){var ok=(!c||e.dataset.cat===c)&&w.every(function(x){return e.dataset.q.indexOf(x)>=0});e.style.display=ok?"":"none";if(ok)n++});no.style.display=n?"none":""}'
        . 'q.addEventListener("input",f);cs.forEach(function(b){b.addEventListener("click",function(){cs.forEach(function(x){x.classList.remove("on")});b.classList.add("on");c=b.dataset.c;f()})})})();</script>';
    return $h;
}

/** ブログ記事1本（/guide/<slug>）。 */
function kv_page_guide_blog(string $slug, array $d): void
{
    $o = kv_origin(); $path = '/guide/' . $slug; $url = $o . $path;
    $date = (string)($d['date'] ?? ''); $img = (string)($d['image'] ?? ''); $title = (string)$d['title']; $desc = (string)($d['desc'] ?? '');
    $prods = [];
    foreach ((array)($d['products'] ?? []) as $pid) { if ($p = kv_product((int)$pid)) { $prods[] = $p; } }
    $ans = is_array($d['answer'] ?? null) && !empty($d['answer']['q']) ? $d['answer'] : null;
    $graph = ['@context' => 'https://schema.org', '@graph' => array_values(array_filter([
        array_filter(['@type' => 'BlogPosting', 'headline' => $title, 'description' => $desc, 'url' => $url, 'mainEntityOfPage' => $url,
         'image' => $img ?: null, 'datePublished' => $date ?: null, 'dateModified' => $date ?: null, 'inLanguage' => 'ja',
         'keywords' => !empty($d['keyword']) ? (string)$d['keyword'] : null,
         'author' => ['@type' => 'Person', 'name' => '小嶋 篤', 'jobTitle' => '代表取締役', 'worksFor' => ['@type' => 'Organization', 'name' => kv_shop('company')]],
         'publisher' => ['@type' => 'Organization', 'name' => kv_shop('company'), 'logo' => ['@type' => 'ImageObject', 'url' => kv_abs('img/brand/favicon.png')]],
         'isPartOf' => ['@type' => 'Blog', 'name' => 'X-Direct ブログ', 'url' => $o . '/guide']], fn($v) => $v !== null),
        ['@type' => 'BreadcrumbList', 'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'トップ', 'item' => $o . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'X-Direct ブログ', 'item' => $o . '/guide'],
            ['@type' => 'ListItem', 'position' => 3, 'name' => $title]]],
        $ans ? ['@type' => 'FAQPage', 'mainEntity' => [['@type' => 'Question', 'name' => (string)$ans['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => (string)$ans['a']]]]] : null,
    ]))];
    [$st, $sd] = kv_guide_seo($d);
    kv_head($st, $sd, $path, ['jsonld' => $graph, 'image' => $img, 'og_type' => 'article']);
    $copy = $title . "\n" . mb_substr($desc, 0, 80) . (mb_strlen($desc) > 80 ? '…' : '') . "\n" . $url;
    $xurl = 'https://x.com/intent/post?text=' . rawurlencode('【X-Direct ブログ】' . $title) . '&url=' . rawurlencode($url);
    echo kv_guide_blog_css() . '<div class="wrap"><nav class="crumb"><a href="' . kv_url('') . '">トップ</a> › <a href="' . kv_url('guide') . '">X-Direct ブログ</a> › ' . kv_e(mb_strimwidth($title, 0, 60, '…')) . '</nav>'
       . '<div class="xbart"><article>'
       . ($img !== '' ? '<img class="xbeye" src="' . kv_e($img) . '" width="1200" height="630" alt="' . kv_e($title) . '" fetchpriority="high">' : '')
       . '<h1 class="xbtitle">' . kv_e($title) . '</h1>'
       . '<div class="xbmeta"><span>' . kv_e(kv_guide_date_ja($date)) . '</span><span>約' . (int)($d['minutes'] ?? 5) . '分で読めます</span>'
       . (!empty($d['category']) ? '<span>' . kv_e((string)$d['category']) . '</span>' : '') . (!empty($d['keyword']) ? '<span>' . kv_e((string)$d['keyword']) . '</span>' : '') . '</div>'
       . '<div class="xbby"><img src="https://kurage.exbridge.jp/images/bittensorman.webp" width="28" height="28" alt=""><span>書いた人 <b>小嶋 篤</b>・' . kv_e(kv_shop('company')) . ' 代表取締役</span></div>'
       . ($desc !== '' ? '<div class="xbdesc">' . kv_e($desc) . '</div>' : '')
       . '<div class="xbshare"><button type="button" data-copy="' . kv_e($copy) . '" onclick="var b=this,t=b.dataset.copy;(navigator.clipboard?navigator.clipboard.writeText(t):Promise.reject()).then(function(){b.textContent=\'コピーしました\'},function(){var a=document.createElement(\'textarea\');a.value=t;document.body.appendChild(a);a.select();document.execCommand(\'copy\');a.remove();b.textContent=\'コピーしました\'})">タイトルとURLをコピー</button>'
       . '<a class="x" href="' . kv_e($xurl) . '" target="_blank" rel="noopener">Xで共有</a></div>'
       . '<div class="xbmbook">' . kv_guide_book_pick('guide-side-book', $d) . '</div>'
       . ($ans ? '<section class="xbans"><div class="k">この記事の答え</div><h2>' . kv_e((string)$ans['q']) . '</h2><p>' . kv_e((string)$ans['a']) . '</p></section>' : '')
       . '<div class="xbbody">' . kv_guide_consult_mid((string)($d['html'] ?? ''), (string)($d['title'] ?? '')) . kv_guide_book_line($d) . '</div>' . kv_guide_ai_box($slug, $d);
    if ($prods) {
        echo '<h2 class="xbh2">この記事で紹介した商品</h2><div class="grid">';
        foreach ($prods as $p) { kv_card($p); }
        echo '</div>';
    }
    echo kv_consult_box('guide', (string)($d['title'] ?? ''));   // 業務システムの相談（2026-12-23）
    $mk = [];
    foreach ((array)($d['related_makers'] ?? []) as $mid) { if ($m = kv_maker((int)$mid)) { $mk[] = $m; } }
    if ($mk) {
        echo '<p>' . implode('　', array_map(fn($m) => '<a class="btn ghost" href="' . kv_url('product-group/' . (int)$m['id']) . '">' . kv_e($m['name']) . 'の商品一覧</a>', $mk)) . '</p>';
    }
    // ほかの記事: 同じ種類を先に、そのあと新しい順で6本
    $all = kv_guide_blogs(); unset($all[$slug]);
    $cat = (string)($d['category'] ?? '');
    uasort($all, fn($x, $y) => (((string)($y['category'] ?? '') === $cat) <=> ((string)($x['category'] ?? '') === $cat)) ?: strcmp((string)($y['date'] ?? ''), (string)($x['date'] ?? '')));
    if ($all) {
        echo '<h2 class="xbh2">ほかの記事</h2><div class="xbgrid">';
        foreach (array_slice($all, 0, 6, true) as $s => $x) { echo kv_guide_blog_card((string)$s, $x); }
        echo '</div><p style="margin-top:14px"><a class="btn" href="' . kv_url('guide') . '">X-Direct ブログの記事一覧</a></p>';
    }
    echo '</article><aside>' . kv_guide_blog_author($d);
    $recent = array_slice(kv_guide_blogs(), 0, 6, true);
    echo '<div class="xbside" style="margin-top:14px"><b>新しい記事</b><ul>';
    foreach ($recent as $s => $x) { echo '<li><a href="' . kv_url('guide/' . $s) . '">' . kv_e(mb_strimwidth((string)$x['title'], 0, 64, '…')) . '</a></li>'; }
    echo '</ul></div></aside></div></div>';
    kv_footer();
}
