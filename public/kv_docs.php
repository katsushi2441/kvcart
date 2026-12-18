<?php
/**
 * Kurage Vibe-Cart — お客様が注文の確認ページから、請求書・納品書・領収書の PDF をダウンロードする（2026-11-30）。
 *
 * ユーザー指示（2026-11-30）「サナダさんとかみたいな人が、請求書、納品書、領収書を自動でダウンロードできるように」
 * 「請求書のタイミングを『振込先の案内の時点』、それで作って」。
 *
 *   - 注文ごとの確認ページ /order?t=<推測できない32文字>。会員でなくてもログインなしで開ける。
 *     注文のメール（kv_mail_render_text を通るもの）の末尾と、マイページの注文履歴にリンクを出す。
 *   - 書類は、出せるようになった時点で PDF を作り、kv_data/docs/ に保存する（発行日と中身が後から変わらない）。
 *       請求書: 銀行振込は、振込先（口座番号）を書いたメールを送った時点。カードは、仕入先に発注した時点（発注済）。
 *       納品書: 仕入先に発注した時点（発注済）。
 *       領収書: 入金済み（銀行振込は入金の印・カードは売上の確定。kv_stripe_capture が入金の印も付ける）。
 *     発行日は、上の出来事が起きた日。後から作っても同じ日付になる。
 *     管理画面などから書類をメールに添付して送ったときは、その PDF をそのまま保存する（お客様の手元と同じもの）。
 *   - キャンセルした注文と、隠した注文は書類を出さない。
 *   - 宛名は 会社名 御中（無ければ お名前 様）。宛名・但し書きを変えたいお客様は、今までどおり管理画面から作って送る。
 */
declare(strict_types=1);

require_once __DIR__ . '/kv_ops.php';
require_once __DIR__ . '/kv_review.php';   // 購入者の商品の評価（発送済みの注文の確認ページから書く・2026-12-13）
require_once __DIR__ . '/kv_ebook.php';    // 電子書籍（買った人だけが透かし付きで読む・2026-12-13）
if (!function_exists('kv_base_url')) { require_once __DIR__ . '/kv_ui.php'; }

const KV_DOCS_ORDER = ['invoice', 'delivery', 'receipt'];

function kv_docs_schema(): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    kv_order_schema();
    kv_db()->exec("CREATE TABLE IF NOT EXISTS order_docs (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      order_id INTEGER NOT NULL, type TEXT NOT NULL,
      issued_at TEXT NOT NULL,      -- 発行日（出来事の日時）
      created_at TEXT NOT NULL,     -- PDF を作った日時
      file TEXT NOT NULL,           -- kv_data/docs/ のファイル名
      source TEXT,                  -- auto（出来事から作った）/ mail（送ったメールの添付をそのまま保存）
      UNIQUE(order_id, type)
    )");
    $cols = array_column(kv_db()->query('PRAGMA table_info(orders)')->fetchAll(), 'name');
    if (!in_array('view_token', $cols, true)) {
        kv_db()->exec('ALTER TABLE orders ADD COLUMN view_token TEXT');
        kv_db()->exec('CREATE UNIQUE INDEX IF NOT EXISTS ix_orders_view_token ON orders(view_token)');
    }
}

function kv_docs_dir(): string
{
    $d = KV_DATA . '/docs';
    if (!is_dir($d)) { @mkdir($d, 0700, true); }
    return $d;
}

/** 注文の確認ページの URL（無ければ合言葉を作る）。メールにそのまま書ける絶対 URL。 */
function kv_order_view_url(int $oid): string
{
    kv_docs_schema();
    $st = kv_db()->prepare('SELECT view_token FROM orders WHERE id=?');
    $st->execute([$oid]);
    $t = (string)$st->fetchColumn();
    if ($t === '') {
        $t = bin2hex(random_bytes(16));
        kv_db()->prepare("UPDATE orders SET view_token=? WHERE id=? AND (view_token IS NULL OR view_token='')")->execute([$t, $oid]);
        $st->execute([$oid]);
        $t = (string)$st->fetchColumn();
    }
    return kv_base_url() . '/order?t=' . $t;
}

function kv_order_by_view_token(string $t): ?array
{
    if (!preg_match('/^[0-9a-f]{32}$/', $t)) { return null; }
    kv_docs_schema();
    $st = kv_db()->prepare('SELECT id FROM orders WHERE view_token=?');
    $st->execute([$t]);
    $id = (int)$st->fetchColumn();
    return $id ? (kv_order($id) ?: null) : null;
}

/** 送ったメールの本文に、店の口座番号（または【お振込先】）があるか。振込先を案内したメールを見分ける。 */
function kv_docs_mail_has_bank(string $body): bool
{
    $acct = kv_shop('bank_account') !== '' ? kv_shop('bank_account') : kv_shop('bank');
    if (preg_match('/\d{7}/', $acct, $m) && strpos($body, $m[0]) !== false) { return true; }
    return strpos($body, '【お振込先】') !== false && strpos($body, '口座') !== false;
}

/** 銀行振込の注文に、振込先を案内するメール（在庫と納期を確かめたあとの案内）を最初に送った日時。まだなら ''。 */
function kv_bank_guided_at(int $oid): string
{
    $st = kv_db()->prepare('SELECT at, body FROM order_mails WHERE order_id=? AND ok=1 ORDER BY at');
    $st->execute([$oid]);
    foreach ($st->fetchAll() as $m) { if (kv_docs_mail_has_bank((string)$m['body'])) { return (string)$m['at']; } }
    // kvcart の外（kojima@ からのメールのやりとり）で振込先を案内した注文は、order_logs に kind=bank_guided を残す
    // （2026-12-18 ユーザー「023812 メールでやりとりしてすでに入金待ちだよ。在庫確認中じゃない」）
    $lg = kv_db()->prepare("SELECT at FROM order_logs WHERE order_id=? AND kind='bank_guided' ORDER BY at LIMIT 1");
    $lg->execute([$oid]);
    $at = $lg->fetchColumn();
    if ($at) { return (string)$at; }
    return '';
}

/**
 * 受注一覧・明細に出す印（2026-12-04 ユーザー指示「在庫未確認なのか、確認してメールしたのか、わかるようにしたい」）。
 * 銀行振込・未入金・キャンセル以外の注文で、振込先の案内を送る前は「在庫確認中」（2026-12-14「在庫未確認」から変更）、送ったあとは「振込先 案内済」と日付。
 */
function kv_bank_guide_badge(array $o): string
{
    if (($o['payment'] ?? '') !== 'bank' || (int)($o['f_paid'] ?? 0) === 1 || (int)($o['cancelled'] ?? 0) === 1) { return ''; }
    $at = kv_bank_guided_at((int)$o['id']);
    if ($at === '') {
        return '<div><span class="tag" style="background:#fde8e7;color:#b3261e;white-space:nowrap" title="仕入先に在庫と納期を確認中で、振込先を案内するメールはまだ送っていません">在庫確認中</span></div>';
    }
    return '<div><span class="tag" style="background:#e9f7ef;color:#14632f;white-space:nowrap" title="振込先を案内 ' . kv_e(substr($at, 0, 16)) . '・入金待ち">振込先 案内済 '
         . kv_e(date('n/j', strtotime($at))) . '</span></div>';
}

/**
 * 書類ごとに「出せるか・発行日」を決める。戻り値: type => 発行日時（Y-m-d H:i:s）。出せない書類は入らない。
 * 書類をメールに添付して送ったことがあれば、その送った日を発行日にする（お客様の手元の書類と同じ日付）。
 */
function kv_docs_due(array $o): array
{
    if ((int)$o['cancelled'] === 1 || (int)$o['hidden'] === 1) { return []; }
    $oid = (int)$o['id'];
    $mails = kv_db()->prepare('SELECT at, body FROM order_mails WHERE order_id=? AND ok=1 ORDER BY at');
    $mails->execute([$oid]);
    $mails = $mails->fetchAll();
    $po = '';
    try {
        $st = kv_db()->prepare('SELECT MIN(COALESCE(sent_at, created_at)) FROM purchase_orders WHERE order_id=? AND ok=1');
        $st->execute([$oid]);
        $po = (string)$st->fetchColumn();
    } catch (Throwable $e) { $po = ''; }   // 発注書の表がまだ無いお店
    $due = [];
    // 請求書
    $inv = [];
    if ($o['payment'] === 'bank') {
        foreach ($mails as $m) { if (kv_docs_mail_has_bank((string)$m['body'])) { $inv[] = $m['at']; break; } }
        if ((int)$o['f_paid'] === 1 && !empty($o['paid_at'])) { $inv[] = $o['paid_at']; }   // 案内のメールの記録が無い古い注文
    }
    if ($po !== '') { $inv[] = $po; }
    if ($inv) { $due['invoice'] = min($inv); }
    // 納品書
    if ($po !== '') { $due['delivery'] = $po; }
    // 領収書
    if ((int)$o['f_paid'] === 1) {
        $due['receipt'] = (string)($o['paid_at'] ?: ($o['auth_done_at'] ?? '') ?: $o['created_at']);
    }
    // 添付して送った書類は、送った日を発行日に
    foreach ($due as $type => $at) {
        $fn = kv_doc_filename($oid, $type);
        foreach ($mails as $m) {
            if (strpos((string)$m['body'], '（添付: ') !== false && strpos((string)$m['body'], $fn) !== false) { $due[$type] = $m['at']; break; }
        }
    }
    return $due;
}

/** 発行済みの書類: type => 行。 */
function kv_docs_issued(int $oid): array
{
    kv_docs_schema();
    $st = kv_db()->prepare('SELECT * FROM order_docs WHERE order_id=?');
    $st->execute([$oid]);
    $out = [];
    foreach ($st->fetchAll() as $r) { $out[$r['type']] = $r; }
    return $out;
}

/** PDF を保存して記録する（同じ書類がもうあれば何もしない）。 */
function kv_docs_store(int $oid, string $type, string $pdf, string $issued_at, string $source): bool
{
    kv_docs_schema();
    if ($pdf === '' || strncmp($pdf, '%PDF', 4) !== 0 || !isset(KV_DOC_TYPES[$type])) { return false; }
    $st = kv_db()->prepare('SELECT COUNT(*) FROM order_docs WHERE order_id=? AND type=?');
    $st->execute([$oid, $type]);
    if ((int)$st->fetchColumn() > 0) { return false; }
    $file = $oid . '_' . $type . '_' . bin2hex(random_bytes(4)) . '.pdf';
    if (@file_put_contents(kv_docs_dir() . '/' . $file, $pdf) !== strlen($pdf)) { return false; }
    @chmod(kv_docs_dir() . '/' . $file, 0600);
    $ins = kv_db()->prepare('INSERT OR IGNORE INTO order_docs (order_id,type,issued_at,created_at,file,source) VALUES (?,?,?,?,?,?)');
    $ins->execute([$oid, $type, $issued_at, date('Y-m-d H:i:s'), $file, $source]);
    if ($ins->rowCount() === 0) { @unlink(kv_docs_dir() . '/' . $file); return false; }
    kv_log($oid, 'doc', KV_DOC_TYPES[$type] . 'を発行しました（発行日 ' . substr($issued_at, 0, 10) . '・お客様の確認ページからダウンロードできます）');
    return true;
}

/** 出せるようになった書類を作る。何度呼んでも同じ（失敗しても注文は壊さない）。 */
function kv_docs_sync(int $oid): void
{
    try {
        kv_docs_schema();
        $o = kv_order($oid);
        if (!$o) { return; }
        $have = kv_docs_issued($oid);
        foreach (kv_docs_due($o) as $type => $at) {
            if (isset($have[$type])) { continue; }
            $pdf = kv_doc_pdf($oid, $type, ['date' => substr($at, 0, 10)]);
            kv_docs_store($oid, $type, $pdf, $at, 'auto');
        }
    } catch (Throwable $e) {
        error_log('kvcart docs sync: ' . $e->getMessage());
    }
}

/** メールに添付して送った書類を、そのまま発行済みとして保存する（kv_mail_send_text から呼ぶ）。 */
function kv_docs_from_attachments(int $oid, array $attach): void
{
    try {
        foreach (KV_DOC_TYPES as $type => $label) {
            $fn = kv_doc_filename($oid, $type);
            if (isset($attach[$fn])) { kv_docs_store($oid, $type, (string)$attach[$fn], date('Y-m-d H:i:s'), 'mail'); }
        }
    } catch (Throwable $e) {
        error_log('kvcart docs attach: ' . $e->getMessage());
    }
}

/** メール本文の末尾に付ける、確認ページの案内。 */
function kv_docs_mail_line(int $oid): string
{
    return "ご注文の内容と、請求書・納品書・領収書（発行したもの）は、こちらから確認・ダウンロードできます。\n" . kv_order_view_url($oid);
}

/* ------------------------------------------------------------------
 * お客様の画面
 * ------------------------------------------------------------------ */

function kv_docs_status_text(array $o, string $type): string
{
    if ($type === 'invoice') {
        return $o['payment'] === 'bank' ? '納期とお振込先をご案内したときに発行します' : '商品をメーカーに手配したときに発行します';
    }
    if ($type === 'delivery') { return '商品をメーカーに手配したときに発行します'; }
    return $o['payment'] === 'bank' ? 'ご入金を確認したときに発行します' : 'カードのお支払いを確定したとき（商品の出荷のとき）に発行します';
}

/** /order?t=… 注文の確認ページ。 */
function kv_page_order_view(): void
{
    $t = (string)($_GET['t'] ?? '');
    $o = kv_order_by_view_token($t);
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    if (!$o) {
        http_response_code(404);
        kv_head('ご注文の確認', '', '/order', ['noindex' => true]);
        echo '<div class="wrap"><h1>ご注文の確認</h1><div class="panel">このリンクではご注文が見つかりません。'
           . 'メールのリンクを最後までコピーできているかご確認ください。わからないときは、<a href="' . kv_url('contact') . '">お問い合わせ</a>ください。</div></div>';
        kv_footer();
        return;
    }
    $oid = (int)$o['id'];
    // 商品の評価の書き込み（kv_review.php）。うまくいけば確認ページへ戻して終わる
    $rvpost = (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['review_pid'])) ? kv_review_post($o, $t) : [];
    kv_docs_sync($oid);
    $o = kv_order($oid);
    $issued = kv_docs_issued($oid);
    kv_head('ご注文の確認（' . $o['code'] . '）', '', '/order', ['noindex' => true]);
    echo '<div class="wrap"><nav class="crumb"><a href="' . kv_url('') . '">ホーム</a> ｜ ご注文の確認</nav>'
       . '<h1>ご注文の確認</h1>';
    $state = (int)$o['cancelled'] === 1 ? 'キャンセル'
           : ((int)$o['f_shipped'] === 1 ? '発送済み' : ((int)$o['f_paid'] === 1 ? ($o['payment'] === 'bank' ? 'ご入金を確認しました・手配中' : 'お支払いを確認しました・手配中')
           : ($o['payment'] === 'bank' ? 'ご注文を承りました' : 'ご注文を承りました（カードは仮売上）')));
    echo '<div class="panel"><table class="formtbl">'
       . '<tr><th>受注番号</th><td><b>' . kv_e($o['code']) . '</b></td></tr>'
       . '<tr><th>ご注文日</th><td>' . kv_e(date('Y年n月j日', strtotime((string)$o['created_at']))) . '</td></tr>'
       . '<tr><th>ご注文者</th><td>' . kv_e(trim(($o['company'] ? $o['company'] . ' ' : '') . $o['name'])) . ' 様</td></tr>'
       . '<tr><th>お支払い方法</th><td>' . ($o['payment'] === 'stripe' ? 'クレジットカード' : '銀行振込（前払い）') . '</td></tr>'
       . '<tr><th>状況</th><td>' . kv_e($state) . '</td></tr>'
       . ((int)$o['f_shipped'] === 1 && !empty($o['tracking']) ? '<tr><th>送り状番号</th><td>' . kv_e((string)$o['tracking']) . '</td></tr>' : '')
       . '</table></div>';
    // 商品と金額（スマホでも崩れないように表ではなく行で並べる）
    $row = fn(string $l, string $r, bool $b = false) => '<div style="display:flex;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid #e3e9ec' . ($b ? ';font-weight:700' : '') . '">'
        . '<span style="min-width:0;overflow-wrap:anywhere">' . $l . '</span><span style="white-space:nowrap">' . $r . '</span></div>';
    echo '<h2>ご注文の商品</h2><div class="panel">';
    foreach (kv_order_items($oid) as $it) {
        echo $row(kv_e((string)$it['name']) . ' <span class="src">× ' . (int)$it['qty'] . '</span>', number_format((int)$it['amount']) . '円');
    }
    $disc = (int)($o['discount'] ?? 0);
    echo $row('小計（税別）', number_format((int)$o['subtotal']) . '円')
       . ($disc > 0 ? $row('値引き', '-' . number_format($disc) . '円') : '')
       . $row('消費税', number_format((int)$o['tax']) . '円')
       . ((int)$o['shipping'] > 0 ? $row('送料', number_format((int)$o['shipping']) . '円') : '')
       . $row('合計（税込）', number_format((int)$o['total']) . '円', true)
       . '</div>';
    echo kv_ebook_order_section($o, $t);   // 電子書籍の入った注文だけ（kv_ebook.php）。未入金なら「ご入金を確認したら、ここから読めます」
    echo kv_review_order_section($o, $t, $rvpost);   // 発送済みの注文だけ（kv_review.php）
    echo '<h2>請求書・納品書・領収書</h2><div class="panel">';
    if ((int)$o['cancelled'] === 1) {
        echo '<p>このご注文はキャンセルされたため、書類は発行していません。</p>';
    } else {
        echo '<p class="src">発行した書類は、PDF でダウンロードできます。宛名は「' . kv_e($o['company'] ? $o['company'] . ' 御中' : $o['name'] . ' 様')
           . '」です。宛名や但し書きを変えたいときは、このページの受注番号を添えて<a href="' . kv_url('contact') . '">お問い合わせ</a>ください。</p>'
           . '<div style="display:flex;flex-direction:column;gap:10px">';
        foreach (KV_DOCS_ORDER as $type) {
            $label = KV_DOC_TYPES[$type];
            if (isset($issued[$type])) {
                echo '<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">'
                   . '<a class="btn" href="' . kv_url('order/doc') . '?t=' . kv_e($t) . '&amp;type=' . $type . '">' . $label . '（PDF）をダウンロード</a>'
                   . '<span class="src">発行日 ' . kv_e(date('Y年n月j日', strtotime((string)$issued[$type]['issued_at']))) . '</span></div>';
            } else {
                echo '<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><span class="btn gray" style="opacity:.55;cursor:default">' . $label . '</span>'
                   . '<span class="src">' . kv_e(kv_docs_status_text($o, $type)) . '</span></div>';
            }
        }
        echo '</div>';
    }
    echo '</div>';
    echo '<p class="src">このページのアドレスを知っている人は、このご注文の内容を見ることができます。ほかの方には知らせないでください。'
       . '会員の方は<a href="' . kv_url('member') . '">マイページ</a>のご注文の履歴からも開けます。</p></div>';
    kv_footer();
}

/** /order/doc?t=…&type=… 書類の PDF。 */
function kv_page_order_doc(): void
{
    $o = kv_order_by_view_token((string)($_GET['t'] ?? ''));
    $type = (string)($_GET['type'] ?? '');
    header('X-Robots-Tag: noindex, nofollow');
    if (!$o || !isset(KV_DOC_TYPES[$type])) { http_response_code(404); echo 'not found'; return; }
    kv_docs_sync((int)$o['id']);
    $d = kv_docs_issued((int)$o['id'])[$type] ?? null;
    $path = $d ? kv_docs_dir() . '/' . basename((string)$d['file']) : '';
    if (!$d || !is_file($path)) { http_response_code(404); echo 'まだ発行していません'; return; }
    $fn = kv_doc_filename((int)$o['id'], $type);
    header('Content-Type: application/pdf');
    header('Content-Length: ' . filesize($path));
    // filename= は英数字だけ（古いブラウザ向け）、filename*= で日本語の名前（請求書_023790.pdf）
    header('Content-Disposition: attachment; filename="' . $type . '_' . preg_replace('/[^0-9A-Za-z_-]/', '', (string)$o['code']) . ".pdf\"; filename*=UTF-8''" . rawurlencode($fn));
    header('Cache-Control: private, no-store');
    readfile($path);
}

/** 管理画面の受注明細に出す欄（確認ページの URL と、発行済みの書類）。 */
function kv_admin_docs_panel(array $o): string
{
    $oid = (int)$o['id'];
    kv_docs_sync($oid);
    $issued = kv_docs_issued($oid);
    $url = kv_order_view_url($oid);
    $h = '<div class="panel"><b>お客様の確認ページ</b><p class="src">注文の内容と、発行した請求書・納品書・領収書をお客様がダウンロードできます（ログイン不要）。注文のメールの末尾にも載ります。</p>'
       . '<p><input readonly value="' . kv_e($url) . '" style="width:100%;max-width:640px;padding:6px;border:2px solid #cfdae4;border-radius:8px" onclick="this.select()"> '
       . '<a class="btn gray" target="_blank" rel="noopener" href="' . kv_e($url) . '">開く</a></p><p class="src">';
    foreach (KV_DOCS_ORDER as $type) {
        $h .= KV_DOC_TYPES[$type] . '：' . (isset($issued[$type]) ? '発行済み（' . kv_e(substr((string)$issued[$type]['issued_at'], 0, 10)) . ($issued[$type]['source'] === 'mail' ? '・送った添付' : '') . '）' : 'まだ') . '　';
    }
    return $h . '</p></div>';
}
