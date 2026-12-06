<?php
/**
 * Google Merchant Center の商品フィード（/google-shopping.xml・2026-11-17）
 *
 * おちゃのこネット時代の Merchant Center は https://www.exdirect.net/gfeed.xml を取得していた。同じ URL でもこのフィードを出す（商品IDは同じ）。
 * Google ショッピング（無料リスティング・ショッピング タブ）に載せるため、Merchant Center にこの URL を
 * 「スケジュールされた取得」で登録する。形式は RSS 2.0 + g: 名前空間（Google の商品データ仕様）。
 *
 * - 載せるのは、表示中・価格あり・お問い合わせ品でない・画像のある商品（画像は Google の必須項目）
 * - 価格は税込（日本の表示の決まり）。送料は全国0円（北海道・沖縄・離島は Merchant Center の送料設定で別に決める）
 * - 在庫: 在庫数を管理しない直送品と在庫ありは in_stock。在庫切れでも受ける商品も、メーカーから取り寄せて直送するので
 *   in_stock＋発送までの日数（min/max_handling_time。メーカーの納期か3〜14日）。受注生産だけ backorder（入荷予定日は14日後）。
 *   受けない在庫切れは out_of_stock（kv_stock.php の設定に合わせる）。2026-12-01 変更（backorder は表示が92%減っていた）
 * - 画像（2026-11-17 追記）: Google は 500×500 未満の画像を 2027-01-31 から表示しない。小さい画像は白地 800×800 に拡大した
 *   写しを gimg/<元の名前>.jpg に置き（kvcart-sales/gshop/img500/make500.py）、フィードだけそちらを使う。店の商品ページの画像は変えない。
 *   「画像はありません」「NO IMAGE」などの仮画像やメーカーロゴは Google が商品画像と認めない（不承認）ので、
 *   kv_data/gshop_noimage.json（ファイル名 => 理由）に載った画像の商品はフィードに入れない
 * - 1万点を超えるので、kv_data/gshop_feed.xml に作り置きし、商品が更新されたか6時間たったら作り直す
 */
declare(strict_types=1);

function kv_gshop_text(string $s, int $max): string
{
    $s = html_entity_decode(strip_tags(str_replace(['<br>', '<br />', '<br/>', '</p>'], "\n", $s)), ENT_QUOTES, 'UTF-8');
    $s = preg_replace('/【[^】]*】/u', ' ', $s);
    // 旧サイトから引き継いだ定型文で、直送の X-Direct には当てはまらないもの（「国内の倉庫から宅配便で…」）は外す
    $s = preg_replace('/[^\n。]*国内の倉庫から宅配便で[^\n。]*。?/u', '', $s);
    $s = trim(preg_replace('/[ \t\x{3000}]+/u', ' ', preg_replace('/\s*\n\s*/u', "\n", $s)));
    // 制御文字は XML に入れられない
    $s = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $s);
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
}

/**
 * フィード用の題名（2026-12-03 ユーザー指示「無料のショッピング検索からのアクセスを増やす」）。
 * 「型番 → メーカー → 品名・特徴」の順に並べ、全角の英数字・空白を半角にそろえる。
 * 型番は必ず先頭（2026-12-04 ユーザー指示「型式で検索する人に一番アピールして売りたい。型式先頭にしろ」。
 * 12/3 は型番を最後にしていて、ショッピング検索の一覧で後ろが省かれ型番が出なかった）。
 * 商品ページの題名（kv_product_title）は変えない。フィードの題名だけ。JAN は g:gtin で渡すので題名から外す。
 * 例: 「SXMA1-014-STS-FW 定量ポンプＳシリーズ MＡタイプ タクミナ」→「SXMA1-014-STS-FW タクミナ 定量ポンプSシリーズ MAタイプ」
 */
function kv_gshop_title(array $p, string $mk): string
{
    $t = preg_replace('/ JAN \d{8,13}$/', '', kv_product_title($p, $mk));
    $t = mb_convert_kana($t, 'as', 'UTF-8');
    $mdl = mb_convert_kana(kv_model_display($p['model_number'], $p['name']), 'as', 'UTF-8');
    $mkh = mb_convert_kana($mk, 'as', 'UTF-8');
    $jan = kv_jan($p);
    $norm = static fn(string $s): string => preg_replace('/[^0-9a-z\p{Han}\p{Hiragana}\p{Katakana}ー]/u', '', mb_strtolower($s));
    $rest = []; $brand = $mkh; $nm = $norm($mkh);
    foreach (preg_split('/\s+/u', trim($t)) as $w) {
        if ($w === '') { continue; }
        if ($mdl !== '' && $norm($w) === $norm($mdl)) { continue; }        // 型番は先頭に1回
        // メーカー名は先頭に1回。商品名の中の「電菱(DENRYO)」「理研機器(リケン)」のような書き方のほうが詳しいので、それを先頭に使う
        if ($nm !== '' && ($norm($w) === $nm || (mb_strlen($nm) >= 2 && strpos($norm($w), $nm) === 0 && preg_match('/[(（]/u', $w)))) {
            if (mb_strlen($w) > mb_strlen($brand)) { $brand = $w; }
            continue;
        }
        if (preg_match('/^\d{13}$/', $w) && ($jan === '' || $w === $jan)) { continue; }   // 商品名に入っている JAN
        $rest[] = $w;
    }
    $body = implode(' ', $rest);
    $head = '';
    if ($mdl !== '' && preg_match('/[0-9A-Za-z]/', $mdl) && !preg_match('/^[A-Z]{4}\d{4}$/', $mdl)) {   // 岸保の商品コード（EHSL2301）は型式ではない
        // 空白を含む型番（「KEW 5204BT」など）は1語ずつでは見つからず本文に残るので、本文から抜いて先頭に置く
        $at = mb_stripos($body, $mdl);
        if ($at !== false) { $body = trim(preg_replace('/\s+/u', ' ', mb_substr($body, 0, $at) . ' ' . mb_substr($body, $at + mb_strlen($mdl)))); }
        $head = $mdl . ' ';
    } else {
        // 型番の欄が仕入先の品番や JAN の商品（「KYS-EGTK1101」「PAO-4975846031388」）は、商品名の中の型式らしい語（英字で始まり数字を含む
        // 「KNB-2」「DCC-600」「PK2120」）を先頭に出す。材質・電源・規格（SUS304・AC100V・IP65）と「〜用」の付いた対応機種は型式として扱わない
        foreach ($rest as $i => $w) {
            // 鋼材（VG10・AUS10・SKD11）と、岸保の商品コード（英字4＋数字4の EPIN0202）も型式ではない（2026-12-04 村斗の牛刀が「VG10 下村工業 …」になっていた）
            if (preg_match('/^(SUS|AC|DC|JIS|ISO|IP|USB|LED|PS|No|VG|AUS|SKD?|SCM)-?\d/i', $w) || preg_match('/^[A-Z]{4}\d{4}$/', $w)) { continue; }
            if (preg_match('/^[A-Za-z][0-9A-Za-z]*(?:-[0-9A-Za-z]+)+$/', $w) && preg_match('/\d/', $w) || preg_match('/^[A-Z]{2,}\d{2,}[0-9A-Za-z]*$/', $w)) {
                unset($rest[$i]); $body = implode(' ', $rest); $head = $w . ' '; break;
            }
        }
        // それも無ければ、メーカーの品番らしい語（数字が3つ以上の英数字・記号だけの語。「1001-5161」「04635」「4519L/50976A」）を後ろから探して先頭に出す。
        // 寸法・容量・電源（480mm・29cm・6L・100V）、材質の 18-8、JAN は品番として扱わない（2026-12-04「全商品だよね？」）
        if ($head === '') {
            foreach (array_reverse($rest, true) as $i => $w) {
                if (!preg_match('/^[0-9A-Za-z][0-9A-Za-z\-\.\/]*[0-9A-Za-z]$/', $w) || preg_match_all('/\d/', $w) < 3) { continue; }
                if (preg_match('/^\d+(\.\d+)?(mm|cm|m|l|ml|cc|kg|g|w|kw|v|a|hz|p|t|rpm)$/i', $w) || preg_match('/^(\d{13}|18-\d+)$/', $w)) { continue; }
                unset($rest[$i]); $body = implode(' ', $rest); $head = $w . ' '; break;
            }
        }
    }
    $out = trim($head . ($brand !== '' ? $brand . ' ' : '') . $body);
    return kv_gshop_text($out !== '' ? $out : $t, 150);
}

/**
 * 商品の仕様（g:product_detail）。商品説明の「仕様」の表（1行に見出しと値の2つのマス）と、「容量：2L」のような行から取る（2026-12-03）。
 * 細かい条件（容量・電圧・材質など）で検索した人に出やすくするため。型式・製品名など題名と同じものは入れない。1商品25項目まで。
 */
function kv_gshop_details(string $desc): array
{
    $out = []; $seen = [];
    $clean = static fn(string $s): string => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br>', '<br />', '<br/>'], ' ', $s)), ENT_QUOTES, 'UTF-8')));
    $skip = '/^(型式|型番|品番|製品名|品名|商品名|メーカー|メーカー名|ブランド|JAN|JANコード|価格|定価|備考|注意|その他)$/u';
    $add = static function (string $k, string $v) use (&$out, &$seen, $skip) {
        $k = mb_convert_kana($k, 'as', 'UTF-8'); $v = mb_convert_kana($v, 'as', 'UTF-8');
        if ($k === '' || $v === '' || mb_strlen($k) > 40 || mb_strlen($v) > 300 || preg_match($skip, $k) || isset($seen[$k]) || count($out) >= 25) { return; }
        $seen[$k] = true; $out[] = [$k, $v];
    };
    if (preg_match_all('#<tr[^>]*>(.*?)</tr>#is', $desc, $rows)) {
        foreach ($rows[1] as $r) {
            if (preg_match_all('#<t[hd][^>]*>(.*?)</t[hd]>#is', $r, $c) && count($c[1]) === 2) { $add($clean($c[1][0]), $clean($c[1][1])); }
        }
    }
    if (!$out) {
        $txt = html_entity_decode(strip_tags(str_replace(['<br>', '<br />', '<br/>', '</p>', '</li>'], "\n", $desc)), ENT_QUOTES, 'UTF-8');
        if (preg_match_all('/^[\s・■●]*(容量|電圧|電源|出力|定格[^：:\n]{0,8}|消費電力|周波数|寸法|外形寸法|本体寸法|サイズ|重量|質量|本体質量|材質|入数|吐出量|最大吐出量|流量|揚程|全揚程|口径|吸込口径|吐出口径|圧力|最高圧力|使用圧力|回転数|能力|使用温度[^：:\n]{0,6}|適用[^：:\n]{0,8}|色|カラー|長さ|全長|幅|高さ|規格)\s*[：:]\s*([^\n]{1,120})$/mu', $txt, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) { $add(trim($x[1]), trim($x[2])); }
        }
    }
    return $out;
}

/**
 * 商品の要点（g:product_highlight）。商品説明の「特長」の見出しの下の箇条書きから取る（2026-12-03 ユーザー「２，３，４，５やって」の4）。
 * Google の決まり: 1つ150字まで・10個まで。150字を超える項目は途中で切らずに外す（文が途中で切れた要点を出さない）。
 */
function kv_gshop_highlights(string $desc): array
{
    if (!preg_match('#<h3[^>]*>\s*特長\s*</h3>\s*<ul[^>]*>(.*?)</ul>#isu', $desc, $m)) { return []; }
    $out = [];
    if (preg_match_all('#<li[^>]*>(.*?)</li>#isu', $m[1], $li)) {
        foreach ($li[1] as $x) {
            $t = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($x), ENT_QUOTES, 'UTF-8')));
            if ($t === '' || mb_strlen($t) > 150) { continue; }
            $out[] = $t;
            if (count($out) >= 10) { break; }
        }
    }
    return $out;
}

function kv_gshop_build(string $path): array
{
    $db = kv_db();
    $makers = []; foreach ($db->query('SELECT id,name FROM makers') as $m) { $makers[(int)$m['id']] = $m['name']; }
    // Google の商品カテゴリ。おちゃのこネット時代のフィード（gfeed.xml）で商品ごとに付けていたものを引き継ぐ（kv_data/gshop_gpc.json: 商品ID => カテゴリ）
    $gpc = is_file(KV_DATA . '/gshop_gpc.json') ? (json_decode((string)file_get_contents(KV_DATA . '/gshop_gpc.json'), true) ?: []) : [];
    // 店のカテゴリ（product_type）→ Google の商品カテゴリの番号（2026-12-03）。引き継いだ商品ごとのカテゴリは4,022点が「発電機関連用品」など
    // 付け間違いが多く、約1万2千点は無かったため、店のカテゴリごとに Google の公式の一覧（taxonomy-with-ids.ja-JP）から選んだ番号を優先する。
    // kv_data/gshop_gpc_map.json = {"親 > 子": 番号}（作り方: kvcart-sales/gshop_improve_20261203/）
    $gpcMap = is_file(KV_DATA . '/gshop_gpc_map.json') ? (json_decode((string)file_get_contents(KV_DATA . '/gshop_gpc_map.json'), true) ?: []) : [];
    $cats = []; foreach ($db->query('SELECT id,name,parent_name FROM categories') as $c) { $cats[(int)$c['id']] = trim(($c['parent_name'] ? $c['parent_name'] . ' > ' : '') . $c['name']); }
    // これまでに売れた商品（custom_label_0 = sold）。広告をこの印の商品だけに絞るため（2026-11-18）。
    // 移行前のショップの受注は kv_data/sold_products.json（{"商品ID": 回数}）、移行後はこのシステムの受注（キャンセル除く）
    $sold = is_file(KV_DATA . '/sold_products.json') ? (json_decode((string)file_get_contents(KV_DATA . '/sold_products.json'), true) ?: []) : [];
    try {
        foreach ($db->query('SELECT DISTINCT i.product_id FROM order_items i JOIN orders o ON o.id=i.order_id WHERE o.cancelled=0') as $r) { $sold[(string)$r['product_id']] = 1; }
    } catch (Throwable $e) { /* 受注の表がまだ無いショップ */ }
    $noimg = is_file(KV_DATA . '/gshop_noimage.json') ? (json_decode((string)file_get_contents(KV_DATA . '/gshop_noimage.json'), true) ?: []) : [];
    // 商品ごとの上書き（2026-11-19）: kv_data/gshop_override.json = {"商品ID": {"image": "gimg/p123.jpg", "color": "ブラック"}}
    // image は Merchant Center で「汎用的な画像」「画像に宣伝文」「画像が小さい」と不承認になった商品に、メーカー公式の大きい写真を使うため（店の商品ページの画像は変えない）
    // カートで買えない商品（kv_inquiry_only：納期お問い合わせなど）は、必ず有料広告から外す（2026-12-06 ユーザー指示「買えないやつは有料広告だすなよ」）。
    // 広告に出さないメーカー（custom_label_1 = noad）。在庫0・納期お問い合わせで移したメーカーは、無料掲載には載せて広告からは外す（2026-11-20 ユーザー指示）
    // kv_data/gshop_noad_makers.json = {"メーカーID": "メーカー名"}
    $noad = is_file(KV_DATA . '/gshop_noad_makers.json') ? (json_decode((string)file_get_contents(KV_DATA . '/gshop_noad_makers.json'), true) ?: []) : [];
    // 商品ごとに広告から外す指定（2026-11-20）。kv_data/gshop_noad_products.json = {"商品ID": "メモ"}
    $noadP = is_file(KV_DATA . '/gshop_noad_products.json') ? (json_decode((string)file_get_contents(KV_DATA . '/gshop_noad_products.json'), true) ?: []) : [];
    // 広告に出さないメーカーでも、この商品だけは広告に出す（2026-12-03）。kv_data/gshop_ad_products.json = {"商品ID": "メモ"}
    $adP = is_file(KV_DATA . '/gshop_ad_products.json') ? (json_decode((string)file_get_contents(KV_DATA . '/gshop_ad_products.json'), true) ?: []) : [];
    // 土日だけの広告に入れるメーカー（custom_label_2 = weekend）。広告に出す商品にだけ付ける（2026-12-06 土日専用ショッピング）
    // kv_data/gshop_weekend_makers.json = {"メーカーID": "メーカー名"}
    $wkM = is_file(KV_DATA . '/gshop_weekend_makers.json') ? (json_decode((string)file_get_contents(KV_DATA . '/gshop_weekend_makers.json'), true) ?: []) : [];
    $ovr = is_file(KV_DATA . '/gshop_override.json') ? (json_decode((string)file_get_contents(KV_DATA . '/gshop_override.json'), true) ?: []) : [];
    // お届け日数が分かっているメーカー（2026-12-03 ユーザー「精和産業は2-4日程度…有光、アールジェイ、電菱、未来舎、蔵王産業、タカラ工業、日動工業、タジマ、平野製作所、ジェフコム」）。
    // kv_data/gshop_delivery_makers.json = {"メーカーID": {"name": "…", "handling": [最短, 最長], "transit": [最短, 最長]}}（営業日）。
    // フィードだけに使う（店の商品ページの納期表示は変えない）。商品やメーカーの納期（受注生産など）が決まっていればそちらを優先し、配送日数だけ足す。
    $deliv = is_file(KV_DATA . '/gshop_delivery_makers.json') ? (json_decode((string)file_get_contents(KV_DATA . '/gshop_delivery_makers.json'), true) ?: []) : [];
    $base = rtrim(defined('KV_ORIGIN') ? KV_ORIGIN : kv_site_url(''), '/');
    $tmp = $path . '.tmp';
    $fh = fopen($tmp, 'w');
    $x = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    fwrite($fh, '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>'
        . '<title>' . $x(kv_shop('name')) . '</title><link>' . $x($base . '/') . '</link><description>' . $x(kv_shop('tagline')) . "</description>\n");
    $n = 0; $skip = ['画像なし' => 0, '仮画像' => 0, '拡大画像を使用' => 0, '売れた商品' => 0];
    $bo = date('Y-m-d', strtotime('+14 days')) . 'T00:00+0900';
    $st = $db->query("SELECT * FROM products WHERE hidden=0 AND price>0 AND COALESCE(price_unspecified,0)=0 ORDER BY id");
    while ($p = $st->fetch()) {
        if ((string)$p['image_url'] === '') { $skip['画像なし']++; continue; }
        $imgName = basename((string)parse_url((string)$p['image_url'], PHP_URL_PATH));
        if (isset($noimg[$imgName])) { $skip['仮画像']++; continue; }
        $big = 'gimg/' . pathinfo($imgName, PATHINFO_FILENAME) . '.jpg';
        $img = is_file(__DIR__ . '/' . $big) ? $base . '/' . $big : kv_abs((string)$p['image_url']);
        $ov = $ovr[(string)$p['id']] ?? [];
        if (!empty($ov['image']) && is_file(__DIR__ . '/' . $ov['image'])) { $img = $base . '/' . $ov['image']; }
        if ($img !== kv_abs((string)$p['image_url'])) { $skip['拡大画像を使用']++; }
        $mk = $makers[(int)$p['maker_id']] ?? '';
        // 商品ページの題名と同じ形（型番を先頭に1回・繰り返しを外す・メーカー名を足す）。JAN は g:gtin で渡すので題名からは外す（2026-11-27）
        $title = kv_gshop_title($p, $mk);
        $mdl = kv_model_display($p['model_number'], $p['name']);
        $desc = kv_gshop_text((string)$p['description'], 4000);
        if (mb_strlen($desc) < 30) {
            $desc = trim($mk . 'の' . ($cats[(int)$p['category_id']] ?? '商品') . '「' . $title . '」' . ($mdl !== '' ? '（型番 ' . $mdl . '）' : '')
                  . '。メーカー・仕入先から直送の新品正規品です。送料は原則無料。' . ($desc !== '' ? ' ' . $desc : ''));
        }
        $st2 = kv_stock_state($p);
        $lt = kv_product_leadtime($p);
        $dl = $deliv[(string)(int)$p['maker_id']] ?? null;
        if ($dl && !$lt) { $lt = ['min' => (int)$dl['handling'][0], 'max' => (int)$dl['handling'][1]]; }
        // 在庫0でも注文を受ける直送品は「在庫あり＋発送までの日数」（2026-12-01 ユーザー指示「直して」）。
        // backorder にしていた品は、切り替えの前後で無料の掲載の表示が92%減った（1日453回→34回）。メーカーから取り寄せて送れる品なので
        // 在庫あり＋handling time が事実どおり。受注生産（納期の note に「受注生産」）だけは backorder のまま。日数が決まっていない品は3〜14日。
        $made = $lt && mb_strpos((string)($lt['note'] ?? ''), '受注生産') !== false;
        if ($st2 === 'out') {
            $avail = !kv_stock_orderable($p) ? 'out_of_stock' : ($made ? 'backorder' : 'in_stock');
            if ($avail === 'in_stock' && !$lt) { $lt = ['min' => 3, 'max' => 14]; }
        } else {
            $avail = 'in_stock';
        }
        $jan = kv_jan($p);
        $incl = kv_price_incl($p);
        $item = '<item><g:id>' . (int)$p['id'] . '</g:id><title>' . $x($title) . '</title><description>' . $x($desc) . '</description>'
              . '<link>' . $x($base . '/product/' . (int)$p['id']) . '</link><g:image_link>' . $x($img) . '</g:image_link>'
              . '<g:availability>' . $avail . '</g:availability>' . ($avail === 'backorder' ? '<g:availability_date>' . $bo . '</g:availability_date>' : '')
              . '<g:price>' . (int)$incl . ' JPY</g:price><g:condition>new</g:condition>'
              . ($mk !== '' ? '<g:brand>' . $x($mk) . '</g:brand>' : '')
              . ($jan !== '' ? '<g:gtin>' . $jan . '</g:gtin>' : '')
              . ($mdl !== '' ? '<g:mpn>' . $x($mdl) . '</g:mpn>' : '')
              . ($jan === '' && ($mdl === '' || $mk === '') ? '<g:identifier_exists>no</g:identifier_exists>' : '')
              . (($gc = $gpcMap[$cats[(int)$p['category_id']] ?? ''] ?? ($gpc[(string)$p['id']] ?? '')) !== '' && $gc !== null ? '<g:google_product_category>' . $x($gc) . '</g:google_product_category>' : '')
              . implode('', array_map(fn($d) => '<g:product_detail><g:section_name>仕様</g:section_name><g:attribute_name>' . $x($d[0]) . '</g:attribute_name><g:attribute_value>' . $x($d[1]) . '</g:attribute_value></g:product_detail>', kv_gshop_details((string)$p['description'])))
              . implode('', array_map(fn($h) => '<g:product_highlight>' . $x($h) . '</g:product_highlight>', kv_gshop_highlights((string)$p['description'])))
              . (!empty($ov['color']) ? '<g:color>' . $x($ov['color']) . '</g:color>' : '')
              . (isset($cats[(int)$p['category_id']]) ? '<g:product_type>' . $x(($mk !== '' ? '' : '') . $cats[(int)$p['category_id']]) . '</g:product_type>' : '')
              . (isset($sold[(string)$p['id']]) ? '<g:custom_label_0>sold</g:custom_label_0>' : '<g:custom_label_0>unsold</g:custom_label_0>')
              . (($isNoad = ((isset($noad[(string)(int)$p['maker_id']]) && !isset($adP[(string)(int)$p['id']])) || isset($noadP[(string)(int)$p['id']]) || kv_inquiry_only($p))) ? '<g:custom_label_1>noad</g:custom_label_1>' : '<g:custom_label_1>ad</g:custom_label_1>')
              . (!$isNoad && isset($wkM[(string)(int)$p['maker_id']]) ? '<g:custom_label_2>weekend</g:custom_label_2>' : '')
              // メーカーごとの納期（受注生産など）。Merchant Center の配送設定の準備日数より優先される
              . ($lt ? '<g:min_handling_time>' . (int)($lt['min'] ?? $lt['max']) . '</g:min_handling_time><g:max_handling_time>' . (int)$lt['max'] . '</g:max_handling_time>' : '')
              . '<g:shipping><g:country>JP</g:country><g:price>0 JPY</g:price>'
              . ($dl ? '<g:min_transit_time>' . (int)$dl['transit'][0] . '</g:min_transit_time><g:max_transit_time>' . (int)$dl['transit'][1] . '</g:max_transit_time>' : '')
              . '</g:shipping>'
              . "</item>\n";
        if (isset($sold[(string)$p['id']])) { $skip['売れた商品']++; }
        fwrite($fh, $item);
        $n++;
    }
    fwrite($fh, "</channel></rss>\n");
    fclose($fh);
    rename($tmp, $path);
    @file_put_contents($path . '.json', json_encode(['built' => date('c'), 'items' => $n, 'skipped' => $skip], JSON_UNESCAPED_UNICODE));
    return ['items' => $n, 'skipped' => $skip];
}

/**
 * Bing（Microsoft Merchant Center）用のフィード（/bing-shopping.xml・2026-12-02）。中身は Google 用と同じで、商品名だけ Bing の決まりに合わせる。
 * Bing は商品名の「α」「半角カナ」「半角の中黒（･）」を Disallowed Special Characters で不承認にする（12/2 シェフメイト α-7000 など144点）。
 * Google ではそのままで通っているので、Google 用のフィードは変えない。
 */
function kv_bing_title(string $t): string
{
    $t = strtr($t, ['α' => 'アルファ', 'β' => 'ベータ', 'γ' => 'ガンマ', 'Α' => 'アルファ', 'Β' => 'ベータ', '･' => '・']);
    return mb_convert_kana($t, 'KV', 'UTF-8');   // 半角カナ → 全角カナ
}

function kv_page_bing_feed(): void
{
    $src = kv_gshop_ensure();
    $path = KV_DATA . '/bing_feed.xml';
    if (!is_file($path) || filemtime($path) < filemtime($src)) {
        $in = fopen($src, 'r'); $tmp = $path . '.tmp'; $out = fopen($tmp, 'w');
        while (($line = fgets($in)) !== false) {
            fwrite($out, preg_replace_callback('#<title>(.*?)</title>#u', fn($m) => '<title>' . kv_bing_title($m[1]) . '</title>', $line));
        }
        fclose($in); fclose($out); rename($tmp, $path);
    }
    header('Content-Type: application/xml; charset=UTF-8');
    header('Cache-Control: public, max-age=3600');
    readfile($path);
}

function kv_page_gshop_feed(): void
{
    $path = kv_gshop_ensure();
    header('Content-Type: application/xml; charset=UTF-8');
    header('Cache-Control: public, max-age=3600');
    readfile($path);
}

/** Google 用のフィード（kv_data/gshop_feed.xml）を、古ければ作り直して、その場所を返す */
function kv_gshop_ensure(): string
{
    $path = KV_DATA . '/gshop_feed.xml';
    $last = (string)kv_db()->query('SELECT MAX(updated_at) FROM products')->fetchColumn();
    $age = is_file($path) ? time() - filemtime($path) : PHP_INT_MAX;
    // 取り扱い終了（商品の削除）は updated_at を動かさないので、商品の変更記録の更新でも作り直す（2026-11-21）
    $plog = KV_DATA . '/product_log.jsonl';
    // 広告から外す指定（メーカー・商品）を変えたときも作り直す（2026-11-26 指定を足してもフィードが6時間変わらなかった）
    $newer = false;
    // 写真の上書き（gshop_override.json）・仮画像の指定を変えたときも（2026-11-30 画像エラーの写真を差し替えてもフィードが変わらなかった）
    foreach ([$plog, KV_DATA . '/gshop_noad_makers.json', KV_DATA . '/gshop_noad_products.json', KV_DATA . '/gshop_ad_products.json', KV_DATA . '/gshop_override.json', KV_DATA . '/gshop_noimage.json', KV_DATA . '/gshop_gpc_map.json', KV_DATA . '/gshop_delivery_makers.json', KV_DATA . '/gshop_weekend_makers.json'] as $f) {
        if (is_file($f) && is_file($path) && filemtime($f) > filemtime($path)) { $newer = true; }
    }
    if ($age > 6 * 3600 || ($last !== '' && strtotime($last) > filemtime($path)) || $newer) {
        @set_time_limit(120);
        kv_gshop_build($path);
    }
    return $path;
}
