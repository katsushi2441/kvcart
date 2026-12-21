<?php
/**
 * 品名ページ（/hinmei/<番号>）と品名の一覧（/hinmei/）。2026-12-21 ユーザー了承「その名前で2つとも作って」。
 *
 * なぜ作るか: X-Direct の検索語（Search Console 90日）には「ベルトグラインダー」「コンターマシン」「背圧弁」のような
 * 品名だけの語が多く、いまは商品ページ1枚が10〜50位で受けている。分類（product-list）は「洗浄機付属品」のように粗く、
 * メーカー×分類は1社に限られる。品名でメーカーをまたいで並べるページを受け皿にする。
 *
 * - 品名と当てる語は kv_hinmei.php（scripts/hinmei/terms.txt から build.py が作る）。番号は変えない。
 * - 並べるのは表示中（hidden=0）の商品のうち、商品名に当てる語が入っているものだけ。3点未満の品名は出さない（404・サイトマップにも載せない）。
 * - 紹介文に価格（税込の幅）は書かない（メーカー品の紹介に税込価格を並べない決まり）。商品カードの価格は今の一覧と同じ。
 * - DB は読むだけ。品名ごとの一致は1日1回まとめて数えて kv_data/hinmei_cache.json に置く（一覧・サイトマップ・関連の品名に使う）。
 */
declare(strict_types=1);
require_once __DIR__ . '/kv_hinmei.php';

const KV_HINMEI_MIN = 3;

/** 当てる語を kv_sq でそろえる（[[OR の語…], …] を AND・頭に ! で除く）。 */
function kv_hinmei_norm_groups(array $groups): array
{
    return array_map(static fn(array $alts) => array_map(
        static fn(string $a) => ($a !== '' && $a[0] === '!') ? '!' . kv_sq(substr($a, 1)) : kv_sq($a), $alts), $groups);
}

/** そろえた商品名 $s が品名に当たるか。 */
function kv_hinmei_hit(string $s, array $groups): bool
{
    foreach ($groups as $alts) {
        $pos = false; $hasPos = false;
        foreach ($alts as $a) {
            if ($a[0] === '!') { if (strpos($s, substr($a, 1)) !== false) { return false; } continue; }
            $hasPos = true;
            if (!$pos && strpos($s, $a) !== false) { $pos = true; }
        }
        if ($hasPos && !$pos) { return false; }
    }
    return true;
}

/** 品名ごとの一致（ids・メーカー別・分類別の点数・最終更新）。1日と kv_hinmei.php の更新で数え直す。 */
function kv_hinmei_index(): array
{
    static $memo = null;
    if ($memo !== null) { return $memo; }
    $f = KV_DATA . '/hinmei_cache.json';
    $src = (int)@filemtime(__DIR__ . '/kv_hinmei.php');
    if (is_file($f) && filemtime($f) > time() - 86400 && filemtime($f) >= $src) {
        $j = json_decode((string)file_get_contents($f), true);
        if (is_array($j)) { return $memo = $j; }
    }
    $norm = []; $acc = [];
    foreach (kv_hinmei_list() as $id => $t) {
        if (empty($t[2])) { continue; }
        $norm[$id] = kv_hinmei_norm_groups($t[1]);
        $acc[$id] = ['ids' => [], 'mk' => [], 'cat' => [], 'upd' => ''];
    }
    foreach (kv_db()->query('SELECT id, name, maker_id, category_id, updated_at FROM products WHERE hidden=0') as $r) {
        $s = kv_sq((string)$r['name']);
        foreach ($norm as $id => $g) {
            if (!kv_hinmei_hit($s, $g)) { continue; }
            $acc[$id]['ids'][] = (int)$r['id'];
            if ($m = (int)$r['maker_id']) { $acc[$id]['mk'][$m] = ($acc[$id]['mk'][$m] ?? 0) + 1; }
            if ($c = (int)$r['category_id']) { $acc[$id]['cat'][$c] = ($acc[$id]['cat'][$c] ?? 0) + 1; }
            if ((string)$r['updated_at'] > $acc[$id]['upd']) { $acc[$id]['upd'] = (string)$r['updated_at']; }
        }
    }
    foreach ($acc as $id => $a) {
        arsort($a['mk']); arsort($a['cat']);
        $a['n'] = count($a['ids']);
        $acc[$id] = $a;
    }
    $tmp = $f . '.tmp' . getmypid();
    if (@file_put_contents($tmp, json_encode($acc)) !== false) { @rename($tmp, $f); }
    // JSON を通したときと同じ形（キーが数字の文字列→数）にそろえる
    return $memo = json_decode(json_encode($acc), true);
}

/** 出す品名（3点以上）。番号 => [名前, 点数, 一致の情報]。 */
function kv_hinmei_visible(): array
{
    static $v = null;
    if ($v !== null) { return $v; }
    $v = [];
    $list = kv_hinmei_list();
    foreach (kv_hinmei_index() as $id => $a) {
        if (isset($list[(string)$id]) && !empty($list[(string)$id][2]) && (int)$a['n'] >= KV_HINMEI_MIN) {
            $v[(int)$id] = ['name' => (string)$list[(string)$id][0], 'n' => (int)$a['n'], 'a' => $a, 'grp' => (string)($list[(string)$id][3] ?? '')];
        }
    }
    return $v;
}

/** 分類のページから品名へつなぐ（その分類がいちばん多い品名）。 */
function kv_hinmei_for_category(int $cid): array
{
    $out = [];
    foreach (kv_hinmei_visible() as $id => $h) {
        $top = array_key_first($h['a']['cat']);
        if ((int)$top === $cid) { $out[$id] = $h; }
    }
    return $out;
}

function kv_hinmei_url(int $id): string { return kv_url('hinmei/' . $id); }

/** 品名ごとの点数を数えた日（hinmei_cache.json を作った日・Y-m-d）。 */
function kv_hinmei_counted_at(): string
{
    $t = @filemtime(KV_DATA . '/hinmei_cache.json');
    return date('Y-m-d', $t ?: time());
}

/** 2026-12-21 → 2026年12月21日 */
function kv_hinmei_ymd(string $d): string
{
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $m) ? $m[1] . '年' . (int)$m[2] . '月' . (int)$m[3] . '日' : $d;
}

/** 見出しの下に出す「数え方・数えた日・件数」の1行（品名ページと一覧で共通）。 */
function kv_hinmei_meta_line(string $what, string $counted, string $upd = ''): string
{
    return '<p class="src">出典：' . kv_e(kv_shop('name')) . 'に表示中の商品（メーカー・仕入先の価格表から登録）のうち、商品名に品名を含むものを数えています。'
        . '集計日：<time datetime="' . kv_e($counted) . '">' . kv_e(kv_hinmei_ymd($counted)) . '</time>'
        . ($upd !== '' ? '／掲載商品の最終更新日：<time datetime="' . kv_e(substr($upd, 0, 10)) . '">' . kv_e(kv_hinmei_ymd($upd)) . '</time>' : '')
        . '／' . kv_e($what) . '</p>';
}

function kv_page_hinmei(int $id, int $page): void
{
    $vis = kv_hinmei_visible();
    if (!isset($vis[$id])) {
        http_response_code(404);
        kv_head('この品名のページは現在ご覧いただけません', '', '/hinmei/' . $id, ['noindex' => true]);
        echo '<div class="wrap"><h1>この品名のページは現在ご覧いただけません</h1>'
           . '<p><a class="btn" href="' . kv_url('hinmei/') . '">品名から探す</a> <a class="btn" href="' . kv_url('makers') . '">メーカーから探す</a></p></div>';
        kv_footer();
        return;
    }
    $h = $vis[$id];
    $name = $h['name'];
    $a = $h['a'];
    $n = $h['n'];
    $shop = kv_shop('name');
    $per = 24;
    $pages = (int)ceil($n / $per);
    $page = min(max(1, $page), max(1, $pages));
    $ids = array_map('intval', $a['ids']);
    $in = implode(',', $ids);
    $items = kv_db()->query('SELECT id,name,model_number,price,list_price,stock,stock_unlimited,image_url,maker_id,category_id,tax_reduce'
        . ' FROM products WHERE hidden=0 AND id IN (' . $in . ') ORDER BY ' . kv_sold_order() . 'id DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per))->fetchAll();
    $r = ['items' => $items, 'total' => $n, 'page' => $page, 'per' => $per, 'pages' => $pages];

    $makers = [];
    foreach ($a['mk'] as $mid => $c) { if ($mk = kv_maker((int)$mid)) { $makers[] = ['id' => (int)$mid, 'name' => (string)$mk['name'], 'n' => (int)$c]; } }
    $cats = [];
    foreach ($a['cat'] as $cid => $c) { if ($ct = kv_category((int)$cid)) { $cats[] = ['id' => (int)$cid, 'name' => (string)$ct['name'], 'n' => (int)$c]; } }
    $mkTop = array_slice($makers, 0, 3);
    $mkText = implode('・', array_map(static fn($m) => $m['name'] . '（' . number_format($m['n']) . '点）', $mkTop));
    // 型番の例（1ページ目の先頭から。説明文で型番の検索にも当たるようにする）
    $models = [];
    foreach ($items as $q) {
        $mdl = kv_model_display($q['model_number'], $q['name']);
        if ($mdl !== '' && !in_array($mdl, $models, true)) { $models[] = $mdl; }
        if (count($models) >= 5) { break; }
    }
    $lead = $shop . 'では、' . kv_hinmei_ymd(kv_hinmei_counted_at()) . '時点で' . $name . 'を' . number_format($n) . '点取り扱っています。'
          . ($makers ? 'メーカーは' . $mkText . (count($makers) > 3 ? 'など' . count($makers) . '社' : '') . 'です。' : '')
          . ($cats ? '分類は' . implode('・', array_map(static fn($c) => $c['name'], array_slice($cats, 0, 3))) . (count($cats) > 3 ? 'など' : '') . 'に入っています。' : '')
          . 'メーカー・仕入先からの直送で、送料は原則無料です。';
    $title = $name . 'の通販 ' . number_format($n) . '点' . ($makers ? '（' . implode('・', array_map(static fn($m) => $m['name'], array_slice($makers, 0, 2))) . '）' : '')
           . ($page > 1 ? '・' . $page . 'ページ目' : '');
    $desc = mb_substr($lead . ($models ? '型番の例: ' . implode('、', $models) . '。' : ''), 0, 160);
    $path = '/hinmei/' . $id . ($page > 1 ? '?p=' . $page : '');

    // 関連する品名: 同じ商品が入っている品名（重なりの多い順）と、名前に同じ語を含む品名
    $mine = array_flip($ids);
    $rel = [];
    foreach ($vis as $oid => $o) {
        if ($oid === $id) { continue; }
        $ov = 0;
        foreach ($o['a']['ids'] as $x) { if (isset($mine[(int)$x])) { $ov++; } }
        $nameRel = (mb_strpos($o['name'], $name) !== false || mb_strpos($name, $o['name']) !== false);
        if ($ov > 0 || $nameRel) { $rel[$oid] = $ov + ($nameRel ? 1000 : 0); }
    }
    arsort($rel);
    $rel = array_slice($rel, 0, 12, true);

    $faq = [
        [$name . 'はどこで買えますか？', $shop . '（' . kv_origin() . '）で' . $name . 'を' . number_format($n) . '点取り扱っています。'
            . ($makers ? implode('・', array_map(static fn($m) => $m['name'], $mkTop)) . 'などのメーカーの商品があります。' : '') . '商品ページからご注文・お問い合わせいただけます。'],
        ['送料はかかりますか？', kv_shop('ship_note')],
        ['納期はどのくらいですか？', 'ご注文・お問い合わせのあと、メーカー・仕入先に在庫と納期を確認してメールでご連絡します。'],
        ['掲載されていない' . $name . 'も買えますか？', '掲載していない型番も、お問い合わせいただければお見積もりします。'],
    ];
    $o = kv_origin();
    $jsonld = ['@context' => 'https://schema.org', '@graph' => [
        ['@type' => 'CollectionPage', 'name' => $name . 'の商品一覧', 'url' => $o . $path, 'description' => $desc,
         'dateModified' => substr((string)($a['upd'] ?: kv_hinmei_counted_at()), 0, 10), 'about' => ['@type' => 'Thing', 'name' => $name],
         'mainEntity' => ['@id' => $o . $path . '#items'],
         'isPartOf' => ['@type' => 'WebSite', 'name' => $shop, 'url' => $o . '/']],
        ['@type' => 'BreadcrumbList', 'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'トップ', 'item' => $o . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => '品名から探す', 'item' => $o . '/hinmei/'],
            ['@type' => 'ListItem', 'position' => 3, 'name' => $name, 'item' => $o . '/hinmei/' . $id]]],
        ['@type' => 'ItemList', '@id' => $o . $path . '#items', 'name' => $name . 'の商品', 'numberOfItems' => $n, 'itemListElement' => array_values(array_map(
            static fn($q, $k) => ['@type' => 'ListItem', 'position' => ($page - 1) * $per + $k + 1, 'url' => $o . '/product/' . (int)$q['id'], 'name' => (string)$q['name']],
            $items, array_keys($items)))],
        ['@type' => 'FAQPage', 'mainEntity' => array_merge(array_map(static fn($x) => ['@type' => 'Question', 'name' => $x[0],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => $x[1]]], $faq), kv_common_faq_ld())],
    ]];
    kv_head($title, $desc, $path, ['jsonld' => $jsonld]);
    echo '<div class="wrap"><nav class="crumb"><a href="' . kv_url('') . '">トップ</a> › <a href="' . kv_url('hinmei/') . '">品名から探す</a> › ' . kv_e($name) . '</nav>'
       . '<h1>' . kv_e($name) . 'の商品一覧</h1>';
    if ($page === 1) {
        echo '<p class="lead">' . kv_e($lead) . '</p>'
           . kv_hinmei_meta_line('掲載：' . number_format($n) . '点・' . count($makers) . 'メーカー', kv_hinmei_counted_at(), (string)$a['upd']);
        if ($makers) {
            echo '<h2>' . kv_e($name) . 'のメーカー</h2><div class="makers">';
            foreach ($makers as $m) {
                echo '<a href="' . kv_url('product-group/' . $m['id']) . '">' . kv_e($m['name']) . ' <span class="src">' . number_format($m['n']) . '</span></a>';
            }
            echo '</div>';
        }
    }
    echo '<h2>' . kv_e($name) . 'の全商品</h2><p class="src">' . number_format($n) . '点' . ($page > 1 ? '（' . $page . 'ページ目）' : '') . '</p><div class="grid">';
    foreach ($items as $q) { kv_card($q); }
    echo '</div>';
    kv_pager($r, kv_url('hinmei/' . $id));
    if ($page === 1) {
        if ($cats) {
            echo '<h2>' . kv_e($name) . 'が入っている分類</h2><div class="makers">';
            foreach ($cats as $c) {
                echo '<a href="' . kv_url('product-list/' . $c['id']) . '">' . kv_e($c['name']) . ' <span class="src">' . number_format($c['n']) . '</span></a>';
            }
            echo '</div>';
        }
        if ($rel) {
            echo '<h2>関連する品名</h2><div class="makers">';
            foreach (array_keys($rel) as $oid) {
                echo '<a href="' . kv_hinmei_url((int)$oid) . '">' . kv_e($vis[$oid]['name']) . ' <span class="src">' . number_format($vis[$oid]['n']) . '</span></a>';
            }
            echo '<a href="' . kv_url('hinmei/') . '">品名の一覧 <span class="src">' . count($vis) . '</span></a></div>';
        }
        echo '<h2>' . kv_e($name) . 'についてよくある質問</h2><div class="faq">';
        foreach ($faq as $x) { echo '<h3>' . kv_e($x[0]) . '</h3><p>' . kv_e($x[1]) . '</p>'; }
        echo '</div>';
    }
    echo '</div>';
    kv_footer();
}

/** 品名の一覧（/hinmei/）。いちばん多い分類ごとにまとめる。 */
function kv_page_hinmei_list(): void
{
    $vis = kv_hinmei_visible();
    $shop = kv_shop('name');
    // 見出しは terms.txt の3列目（あれば）、無ければいちばん多い分類の名前。同じ名前は1つの見出しにまとめる
    $groups = []; $cname = [];
    foreach ($vis as $id => $h) {
        $g = $h['grp'];
        if ($g === '') {
            $cid = (int)(array_key_first($h['a']['cat']) ?? 0);
            if (!isset($cname[$cid])) { $c = $cid ? kv_category($cid) : null; $cname[$cid] = $c ? (string)$c['name'] : 'そのほか'; }
            $g = $cname[$cid];
        }
        $groups[$g][$id] = $h;
    }
    $gname = array_combine(array_keys($groups), array_map('strval', array_keys($groups)));
    uksort($groups, static fn($x, $y) => count($groups[$y]) <=> count($groups[$x]) ?: strcmp((string)$x, (string)$y));
    $total = count($vis);
    $title = '品名から探す｜業務用の機械・工具・計測器の品名一覧 ' . $total . '品名';
    $desc = $shop . 'の取扱商品を品名ごとにまとめた一覧です。ベルトグラインダー・コンターマシン・背圧弁・定量ポンプ・リングブロワなど' . $total . 'の品名から、メーカーをまたいで商品を探せます。';
    $o = kv_origin();
    $jsonld = ['@context' => 'https://schema.org', '@graph' => [
        ['@type' => 'CollectionPage', 'name' => '品名から探す', 'url' => $o . '/hinmei/', 'description' => $desc,
         'dateModified' => kv_hinmei_counted_at(),
         'isPartOf' => ['@type' => 'WebSite', 'name' => $shop, 'url' => $o . '/']],
        ['@type' => 'BreadcrumbList', 'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'トップ', 'item' => $o . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => '品名から探す', 'item' => $o . '/hinmei/']]],
        ['@type' => 'ItemList', 'numberOfItems' => $total, 'itemListElement' => array_values(array_map(
            static fn($id, $k) => ['@type' => 'ListItem', 'position' => $k + 1, 'url' => $o . '/hinmei/' . $id, 'name' => $vis[$id]['name']],
            array_keys($vis), array_keys(array_keys($vis))))],
    ]];
    kv_head($title, $desc, '/hinmei/', ['jsonld' => $jsonld]);
    echo '<div class="wrap"><nav class="crumb"><a href="' . kv_url('') . '">トップ</a> › 品名から探す</nav>'
       . '<h1>品名から探す</h1>'
       . '<p class="lead">' . kv_e($shop . 'の取扱商品を、品名ごとにまとめました（' . $total . '品名）。品名を選ぶと、メーカーをまたいでその品名の商品が並びます。数字は表示している商品の点数です。メーカーから探すときは')
       . '<a href="' . kv_url('makers') . '">メーカー一覧</a>、分類から探すときは<a href="' . kv_url('category') . '">分類の一覧</a>へ。</p>'
       . kv_hinmei_meta_line('掲載：' . $total . '品名・' . number_format(array_sum(array_map(static fn($h) => $h['n'], $vis))) . '点（品名をまたいで重なる商品を含む）', kv_hinmei_counted_at());
    foreach ($groups as $cid => $hs) {
        echo '<h2>' . kv_e($gname[$cid]) . '</h2><div class="makers">';
        foreach ($hs as $id => $h) {
            echo '<a href="' . kv_hinmei_url((int)$id) . '">' . kv_e($h['name']) . ' <span class="src">' . number_format($h['n']) . '</span></a>';
        }
        echo '</div>';
    }
    echo '</div>';
    kv_footer();
}
