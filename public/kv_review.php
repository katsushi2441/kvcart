<?php
/**
 * Kurage Vibe-Cart — 購入者の商品の評価（2026-12-13）。
 *
 * ユーザー指示（2026-12-13）「本当に買ったお客様だけが商品の評価を書ける仕組み」。
 * ChatGPT などの AI が商品を薦めるときに評価の有無を見るため。**偽の評価・店が書いた評価は作らない・入れない（見本データも）。**
 *
 *   - 書けるのは、注文の確認ページ（/order?t=…・kv_docs.php）を開いた人だけ。発送済み（f_shipped=1）で、キャンセル・非表示でない注文の、
 *     注文した商品ごとに1件（同じ注文・同じ商品は上書き）。星1〜5（必須）・ひとこと（任意・500字まで）・表示名（任意・空なら「購入者」）。
 *   - 書かれた評価は status=pending。店の者が管理画面「商品の評価」（admin.php?a=reviews）で「公開する／公開しない」を押して決める。
 *     書き直すと、もう一度 pending に戻る（公開した内容と違うものが出ないように）。
 *   - 商品ページは approved が1件以上ある商品だけ「購入者の評価」を出し、構造化データ Product に aggregateRating と review を足す。
 *     0件の商品には何も出さない。
 *   - 店の者が管理画面にログインしている間（$_SESSION['kv_admin']）は書けない。
 *   - 評価をお願いするメールは作らない（送るかどうかはユーザーが決める）。
 */
declare(strict_types=1);

const KV_REVIEW_STATUS = ['pending' => '確認待ち', 'approved' => '公開中', 'rejected' => '公開しない'];
const KV_REVIEW_BODY_MAX = 500;
const KV_REVIEW_NAME_MAX = 30;

function kv_review_schema(): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    kv_db()->exec("CREATE TABLE IF NOT EXISTS product_reviews (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      order_id INTEGER NOT NULL,
      product_id INTEGER NOT NULL,
      rating INTEGER NOT NULL,          -- 1〜5
      body TEXT,                        -- ひとこと（500字まで・空でもよい）
      display_name TEXT,                -- 表示名（空なら「購入者」と出す）
      created_at TEXT NOT NULL,         -- 書いた日時（書き直したらその日時）
      status TEXT NOT NULL DEFAULT 'pending',   -- pending / approved / rejected
      decided_at TEXT,                  -- 店が公開する／公開しないを決めた日時
      UNIQUE(order_id, product_id)
    );
    CREATE INDEX IF NOT EXISTS ix_reviews_product ON product_reviews(product_id, status);
    CREATE INDEX IF NOT EXISTS ix_reviews_status ON product_reviews(status, created_at);");
}

/** 表示名（空なら「購入者」）。 */
function kv_review_name(array $r): string
{
    $n = trim((string)($r['display_name'] ?? ''));
    return $n !== '' ? $n : '購入者';
}

/** ★の並び（例: ★★★★☆）。 */
function kv_review_stars(int $n): string
{
    $n = max(0, min(5, $n));
    return str_repeat('★', $n) . str_repeat('☆', 5 - $n);
}

/** 1行の入力を整える（制御文字を除き、前後の空白を落とす）。 */
function kv_review_clean(string $s, bool $multiline): string
{
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = preg_replace($multiline ? '/[\x00-\x09\x0B-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $s) ?? '';
    if ($multiline) { $s = preg_replace("/\n{3,}/", "\n\n", $s) ?? $s; }
    return trim($s);
}

/** この注文で評価を書けるか（発送済み・キャンセルでない・非表示でない）。 */
function kv_review_order_ok(array $o): bool
{
    return (int)$o['f_shipped'] === 1 && (int)$o['cancelled'] === 0 && (int)($o['hidden'] ?? 0) === 0;
}

/** 注文の中で評価を書ける商品: product_id => 商品名（今も商品の行がある商品だけ・同じ商品は1つにまとめる）。 */
function kv_review_order_products(int $oid): array
{
    $out = [];
    $st = kv_db()->prepare('SELECT 1 FROM products WHERE id=?');
    foreach (kv_order_items($oid) as $it) {
        $pid = (int)($it['product_id'] ?? 0);
        if ($pid <= 0 || isset($out[$pid])) { continue; }
        $st->execute([$pid]);
        if (!$st->fetchColumn()) { continue; }
        $out[$pid] = (string)$it['name'];
    }
    return $out;
}

/** この注文で書いた評価: product_id => 行。 */
function kv_review_by_order(int $oid): array
{
    kv_review_schema();
    $st = kv_db()->prepare('SELECT * FROM product_reviews WHERE order_id=?');
    $st->execute([$oid]);
    $out = [];
    foreach ($st->fetchAll() as $r) { $out[(int)$r['product_id']] = $r; }
    return $out;
}

/**
 * 確認ページからの書き込み。うまくいったら確認ページへ戻して終わる（303）。
 * うまくいかなければ ['pid' => 商品, 'err' => 文] を返す（入力はそのまま画面に戻す）。
 */
function kv_review_post(array $o, string $t): array
{
    $pid = (int)($_POST['review_pid'] ?? 0);
    if (function_exists('kv_is_admin') && kv_is_admin()) { return ['pid' => $pid, 'err' => '管理画面にログインしている間は、評価を書けません。']; }
    if (!kv_csrf_ok()) { return ['pid' => $pid, 'err' => '画面の有効期限が切れました。もう一度入力してください。']; }
    if (!kv_review_order_ok($o)) { return ['pid' => $pid, 'err' => '評価は、商品を発送したあとのご注文で書けます。']; }
    $items = kv_review_order_products((int)$o['id']);
    if (!isset($items[$pid])) { return ['pid' => $pid, 'err' => 'このご注文の商品ではありません。']; }
    $rating = (int)($_POST['rating'] ?? 0);
    if ($rating < 1 || $rating > 5) { return ['pid' => $pid, 'err' => '星を1〜5から選んでください。']; }
    $body = kv_review_clean((string)($_POST['body'] ?? ''), true);
    if (mb_strlen($body) > KV_REVIEW_BODY_MAX) { return ['pid' => $pid, 'err' => 'ひとことは' . KV_REVIEW_BODY_MAX . '字までです（いま' . mb_strlen($body) . '字）。']; }
    $name = kv_review_clean((string)($_POST['display_name'] ?? ''), false);
    if (mb_strlen($name) > KV_REVIEW_NAME_MAX) { return ['pid' => $pid, 'err' => '表示名は' . KV_REVIEW_NAME_MAX . '字までです。']; }
    kv_review_schema();
    // 1つの注文の1商品につき1件。書き直しは同じ行を上書きして、もう一度店の確認を待つ
    kv_db()->prepare("INSERT INTO product_reviews (order_id,product_id,rating,body,display_name,created_at,status,decided_at)
                      VALUES (?,?,?,?,?,?,'pending',NULL)
                      ON CONFLICT(order_id, product_id) DO UPDATE SET rating=excluded.rating, body=excluded.body,
                        display_name=excluded.display_name, created_at=excluded.created_at, status='pending', decided_at=NULL")
        ->execute([(int)$o['id'], $pid, $rating, $body, $name, date('Y-m-d H:i:s')]);
    kv_log((int)$o['id'], 'review', '商品の評価が書かれました（商品 ' . $pid . '・星' . $rating . '・確認待ち）');
    header('Location: ' . kv_url('order') . '?t=' . rawurlencode($t) . '&reviewed=' . $pid . '#review-' . $pid, true, 303);
    exit;
}

/** 確認ページの「商品の評価」欄。発送済みの注文でなければ何も出さない。 */
function kv_review_order_section(array $o, string $t, array $post = []): string
{
    if (!kv_review_order_ok($o)) { return ''; }
    $items = kv_review_order_products((int)$o['id']);
    if (!$items) { return ''; }
    $mine = kv_review_by_order((int)$o['id']);
    $in = 'width:100%;max-width:100%;box-sizing:border-box;padding:8px;border:2px solid #cfdae4;border-radius:8px;font:inherit';
    $h = '<h2 id="review">商品の評価</h2><div class="panel">'
       . '<p class="src" style="margin-top:0">お届けした商品の使い心地を、ほかのお客様のために教えてください。いただいた評価は、店で内容を確かめてから商品ページに載せます。'
       . 'お名前・ご住所・お電話番号など、個人がわかることは書かないでください。</p>';
    if (function_exists('kv_is_admin') && kv_is_admin()) {
        return $h . '<div class="note">管理画面にログインしている間は、評価を書けません（お客様だけが書けます）。</div></div>';
    }
    foreach ($items as $pid => $pname) {
        $r = $mine[$pid] ?? null;
        $err = ((int)($post['pid'] ?? 0) === $pid) ? (string)($post['err'] ?? '') : '';
        // 入力を戻す（エラーのとき）／書いた評価（書き直すとき）
        $v = $err !== '' ? ['rating' => (int)($_POST['rating'] ?? 0), 'body' => (string)($_POST['body'] ?? ''), 'display_name' => (string)($_POST['display_name'] ?? '')]
                         : ['rating' => (int)($r['rating'] ?? 0), 'body' => (string)($r['body'] ?? ''), 'display_name' => (string)($r['display_name'] ?? '')];
        $h .= '<div id="review-' . $pid . '" style="padding:12px 0;border-top:1px solid #e3e9ec">'
            . '<p style="margin:0 0 6px;font-weight:700;overflow-wrap:anywhere">' . kv_e($pname) . '</p>';
        if ((int)($_GET['reviewed'] ?? 0) === $pid && $r) {
            $h .= '<div class="note" style="margin:6px 0">評価をお送りいただき、ありがとうございます。店で内容を確かめてから、商品ページに載せます。</div>';
        }
        if ($r) {
            $state = ['pending' => '店で確認しています', 'approved' => '商品ページに載せました', 'rejected' => '商品ページへの掲載は見送りました'][$r['status']] ?? '';
            $h .= '<p class="src" style="margin:0 0 6px">' . kv_e(date('Y年n月j日', strtotime((string)$r['created_at']))) . 'にお送りいただいた評価（' . kv_e($state)
                . '）。書き直すと、もう一度店で確かめてから載せます。</p>';
        }
        if ($err !== '') { $h .= '<div class="alert" style="margin:6px 0">' . kv_e($err) . '</div>'; }
        $h .= '<form method="post" action="' . kv_url('order') . '?t=' . kv_e(rawurlencode($t)) . '#review-' . $pid . '">'
            . '<input type="hidden" name="csrf" value="' . kv_e(kv_csrf()) . '"><input type="hidden" name="review_pid" value="' . $pid . '">'
            . '<fieldset style="border:0;margin:0 0 8px;padding:0;min-width:0"><legend class="src" style="padding:0">星の数（必須）</legend>'
            . '<div style="display:flex;flex-wrap:wrap;gap:6px 14px">';
        for ($n = 5; $n >= 1; $n--) {
            $h .= '<label style="white-space:nowrap;cursor:pointer"><input type="radio" name="rating" value="' . $n . '" required' . ($v['rating'] === $n ? ' checked' : '') . '> '
                . '<span style="color:#e0a100;letter-spacing:1px">' . kv_review_stars($n) . '</span> ' . $n . '</label>';
        }
        $h .= '</div></fieldset>'
            . '<label class="src" style="display:block;margin:0 0 8px">ひとこと（任意・' . KV_REVIEW_BODY_MAX . '字まで）'
            . '<textarea name="body" rows="3" maxlength="' . KV_REVIEW_BODY_MAX . '" style="' . $in . ';display:block;margin-top:4px">' . kv_e($v['body']) . '</textarea></label>'
            . '<label class="src" style="display:block;margin:0 0 10px">表示名（任意・空なら「購入者」と表示します）'
            . '<input name="display_name" maxlength="' . KV_REVIEW_NAME_MAX . '" value="' . kv_e($v['display_name']) . '" placeholder="購入者" style="' . $in . ';display:block;margin-top:4px;max-width:320px"></label>'
            . '<button class="btn" type="submit">' . ($r ? '評価を書き直す' : '評価を送る') . '</button></form></div>';
    }
    return $h . '</div>';
}

/* ------------------------------------------------------------------
 * 商品ページ
 * ------------------------------------------------------------------ */

/** 商品の公開中の評価（新しい順）と平均・件数。表がまだ無い・0件なら n=0。 */
function kv_review_summary(int $pid, int $limit = 20): array
{
    try {
        $st = kv_db()->prepare("SELECT COUNT(*) n, AVG(rating) avg FROM product_reviews WHERE product_id=? AND status='approved'");
        $st->execute([$pid]);
        $s = $st->fetch();
        if (!$s || (int)$s['n'] === 0) { return ['n' => 0, 'avg' => 0.0, 'rows' => []]; }
        $st = kv_db()->prepare("SELECT * FROM product_reviews WHERE product_id=? AND status='approved' ORDER BY created_at DESC, id DESC LIMIT " . max(1, $limit));
        $st->execute([$pid]);
        return ['n' => (int)$s['n'], 'avg' => round((float)$s['avg'], 1), 'rows' => $st->fetchAll()];
    } catch (PDOException $e) {
        return ['n' => 0, 'avg' => 0.0, 'rows' => []];   // 表がまだ無いお店
    }
}

/** 構造化データ Product に足す aggregateRating と review。0件なら空（何も足さない）。 */
function kv_review_jsonld(array $sum): array
{
    if ($sum['n'] < 1) { return []; }
    return [
        'aggregateRating' => ['@type' => 'AggregateRating', 'ratingValue' => (string)$sum['avg'], 'reviewCount' => $sum['n'],
                              'bestRating' => '5', 'worstRating' => '1'],
        'review' => array_map(fn($r) => array_filter([
            '@type' => 'Review',
            'reviewRating' => ['@type' => 'Rating', 'ratingValue' => (string)(int)$r['rating'], 'bestRating' => '5', 'worstRating' => '1'],
            'author' => ['@type' => 'Person', 'name' => kv_review_name($r)],
            'datePublished' => substr((string)($r['decided_at'] ?: $r['created_at']), 0, 10),
            'reviewBody' => trim((string)$r['body']) !== '' ? (string)$r['body'] : null,
        ], fn($x) => $x !== null), array_slice($sum['rows'], 0, 10)),
    ];
}

/** 商品ページの「購入者の評価」欄。0件なら空。 */
function kv_review_product_section(array $sum): string
{
    if ($sum['n'] < 1) { return ''; }
    $h = '<h2 id="reviews">購入者の評価</h2><div class="panel">'
       . '<p style="margin:0 0 4px;font-size:18px"><span style="color:#e0a100;letter-spacing:1px">' . kv_review_stars((int)round($sum['avg'])) . '</span> '
       . '<b>' . kv_e(number_format($sum['avg'], 1)) . '</b> <span class="src">（5段階・' . (int)$sum['n'] . '件）</span></p>'
       . '<p class="src" style="margin:0 0 6px">ご購入済みのお客様の評価です。</p>';
    foreach ($sum['rows'] as $r) {
        $h .= '<div style="padding:10px 0;border-top:1px solid #e3e9ec">'
            . '<p style="margin:0 0 4px"><span style="color:#e0a100;letter-spacing:1px" aria-label="星' . (int)$r['rating'] . '">' . kv_review_stars((int)$r['rating']) . '</span> '
            . '<span class="src">' . kv_e(kv_review_name($r)) . '・' . kv_e(date('Y年n月', strtotime((string)$r['created_at']))) . '</span></p>'
            . (trim((string)$r['body']) !== '' ? '<p style="margin:0;white-space:pre-line;overflow-wrap:anywhere">' . kv_e((string)$r['body']) . '</p>' : '')
            . '</div>';
    }
    if ($sum['n'] > count($sum['rows'])) { $h .= '<p class="src" style="margin:6px 0 0">新しい' . count($sum['rows']) . '件を表示しています。</p>'; }
    return $h . '</div>';
}

/* ------------------------------------------------------------------
 * 管理画面（admin.php?a=reviews）
 * ------------------------------------------------------------------ */

function kv_review_pending_count(): int
{
    try { return (int)kv_db()->query("SELECT COUNT(*) FROM product_reviews WHERE status='pending'")->fetchColumn(); }
    catch (PDOException $e) { return 0; }
}

function kv_admin_reviews(): void
{
    kv_review_schema();
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && kv_csrf_ok() && isset($_POST['decide'])) {
        [$id, $to] = explode(':', (string)$_POST['decide'] . ':');
        if (in_array($to, ['approved', 'rejected'], true)) {
            $st = kv_db()->prepare('SELECT * FROM product_reviews WHERE id=?');
            $st->execute([(int)$id]);
            if ($r = $st->fetch()) {
                kv_db()->prepare('UPDATE product_reviews SET status=?, decided_at=? WHERE id=?')->execute([$to, date('Y-m-d H:i:s'), (int)$id]);
                kv_log((int)$r['order_id'], 'review', '商品の評価（商品 ' . (int)$r['product_id'] . '）を' . ($to === 'approved' ? '公開しました' : '公開しないことにしました'));
            }
        }
        header('Location: ?' . preg_replace('/(^|&)done=\d+/', '', (string)$_SERVER['QUERY_STRING']) . '&done=1'); exit;
    }
    $status = (string)($_GET['status'] ?? 'pending');
    if ($status !== 'all' && !isset(KV_REVIEW_STATUS[$status])) { $status = 'pending'; }
    $w = $status === 'all' ? '1=1' : 'r.status=?';
    $a = $status === 'all' ? [] : [$status];
    $per = 30; $page = max(1, (int)($_GET['p'] ?? 1));
    $st = kv_db()->prepare("SELECT COUNT(*) FROM product_reviews r WHERE $w"); $st->execute($a); $total = (int)$st->fetchColumn();
    $st = kv_db()->prepare("SELECT r.*, o.code, p.name pname FROM product_reviews r LEFT JOIN orders o ON o.id=r.order_id LEFT JOIN products p ON p.id=r.product_id
                            WHERE $w ORDER BY r.created_at DESC, r.id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
    $st->execute($a);
    $rows = $st->fetchAll();
    kv_head('商品の評価', '', '/admin', ['noindex' => true]);
    echo '<div class="wrap">'; kv_admin_nav('reviews');
    echo '<h1>商品の評価</h1>';
    if (!empty($_GET['done'])) { echo '<div class="note">更新しました。</div>'; }
    echo '<p class="src">発送済みのご注文の確認ページから、お客様が書いた評価です。「公開する」を押すまで商品ページには出ません（「公開しない」で出さない）。'
       . 'お客様が書き直すと、もう一度「確認待ち」に戻ります。商品ページに評価が出るのは、公開した評価が1件以上ある商品だけです。</p>';
    echo '<p style="display:flex;gap:6px;flex-wrap:wrap">';
    foreach (['pending' => '確認待ち', 'approved' => '公開中', 'rejected' => '公開しない', 'all' => 'すべて'] as $k => $lb) {
        echo '<a class="btn' . ($k === $status ? '' : ' gray') . '" href="?a=reviews&amp;status=' . $k . '">' . kv_e($lb) . ($k === 'pending' ? '（' . kv_review_pending_count() . '）' : '') . '</a>';
    }
    echo '</p>';
    echo '<form method="post"><input type="hidden" name="csrf" value="' . kv_e(kv_csrf()) . '"><p class="src">' . $total . '件</p>'
       . '<div class="scroll"><table class="t"><tr><th>書いた日時</th><th>商品</th><th>受注</th><th>評価</th><th>ひとこと・表示名</th><th>状態</th><th></th></tr>';
    if (!$rows) { echo '<tr><td colspan="7" class="src">ありません。</td></tr>'; }
    foreach ($rows as $r) {
        // 管理画面のこの画面には .tag の色の CSS が無いので、色はここで付ける
        $tag = ['pending' => 'background:#fff1d6;color:#8a5200', 'approved' => 'background:#def5e6;color:#14632f', 'rejected' => 'background:#e8eef3;color:#33414d'][$r['status']] ?? '';
        echo '<tr><td class="src" style="white-space:nowrap">' . kv_e(substr((string)$r['created_at'], 0, 16)) . '</td>'
           . '<td style="max-width:280px;font-size:13px"><a href="' . kv_e(kv_url('product/' . (int)$r['product_id'])) . '" target="_blank" rel="noopener">' . kv_e((string)($r['pname'] ?? ('商品 ' . (int)$r['product_id']))) . '</a></td>'
           . '<td style="white-space:nowrap"><a href="?a=order&amp;id=' . (int)$r['order_id'] . '">' . kv_e((string)($r['code'] ?? $r['order_id'])) . '</a></td>'
           . '<td style="white-space:nowrap;color:#e0a100">' . kv_review_stars((int)$r['rating']) . ' <span class="src">' . (int)$r['rating'] . '</span></td>'
           . '<td style="max-width:420px;font-size:13px;white-space:pre-line;overflow-wrap:anywhere">' . (trim((string)$r['body']) !== '' ? kv_e((string)$r['body']) : '<span class="src">（ひとことなし）</span>')
           . '<div class="src">表示名：' . kv_e(kv_review_name($r)) . '</div></td>'
           . '<td style="white-space:nowrap"><span style="display:inline-block;font-size:12px;padding:1px 8px;border-radius:9px;' . $tag . '">' . kv_e(KV_REVIEW_STATUS[$r['status']] ?? $r['status']) . '</span>'
           . ($r['decided_at'] ? '<div class="src">' . kv_e(substr((string)$r['decided_at'], 0, 16)) . '</div>' : '') . '</td>'
           . '<td style="white-space:nowrap">'
           . ($r['status'] !== 'approved' ? '<button class="btn" type="submit" name="decide" value="' . (int)$r['id'] . ':approved">公開する</button> ' : '')
           . ($r['status'] !== 'rejected' ? '<button class="btn gray" type="submit" name="decide" value="' . (int)$r['id'] . ':rejected">公開しない</button>' : '')
           . '</td></tr>';
    }
    echo '</table></div></form>';
    kv_pager(['page' => $page, 'pages' => (int)ceil($total / $per), 'total' => $total], '?' . http_build_query(array_diff_key($_GET, ['p' => 1, 'done' => 1])));
    echo '</div>'; kv_footer();
}
