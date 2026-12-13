<?php
/**
 * Kurage Vibe-Cart — 電子書籍（買った人だけが、透かし付きで、サイト上で読める・2026-12-13）。
 *
 * ユーザー指示（2026-12-13）「電子書籍を『買った人だけが、透かし付きで、サイト上で読める』仕組み」。
 * 最初の本は『AIシステム基盤の作り方』（kbook-ai-kiban）。
 *
 *   - 本の中身は kv_data/books/<slug>/index.html（本文の断片）と kv_data/books/<slug>/images/。kv_data は外から読めないので、
 *     この PHP が読める条件を確かめてから出す。置くのは scripts/ebook_put.py。
 *   - 表 ebooks（slug ⇔ 商品）。この商品が入った注文が読める。管理画面「電子書籍」（admin.php?a=ebooks）で登録する。
 *   - 読むページ /book/<slug>?t=<注文の view_token>。会員がログインしていれば t が無くても、自分の注文から探して読める。
 *   - 読める条件（kv_ebook_access）: 注文にその商品が入っている・キャンセルでない・非表示でない・支払いが済んでいる。
 *       支払い済み = f_paid=1 で、カードの仮売上が「仮売上中・取消・期限切れ」でないこと。
 *       （カードは決済画面を capture_method=manual で作るので、払い終えても仮売上（auth_status=authorized）で f_paid=0 のまま。
 *         管理画面の「売上を確定」（kv_stripe_capture）で auth_status=captured と f_paid=1 が同時に立つ。
 *         2026-11-19 より前の即時決済・請求書払い（invoice.paid）は auth_status が空のまま f_paid=1 になる。
 *         f_paid=1 でも auth_status が authorized／canceled／expired なら、手で入金の印を付けただけでお金は確定していないので読ませない）
 *   - 透かし: 画面全体に、会社名・お名前・受注番号・閲覧日を薄く斜めにくり返す（position:fixed のインラインSVG。印刷でも各ページに出る）。
 *     各章の見出しの下に「◯◯株式会社 ◯◯様がご購入（受注番号 ◯◯）。複製・転載・社外への共有はご遠慮ください」。
 *     画像は GD があれば右下に受注番号を英数字で焼き込む（日本語フォントは使わない）。文字の選択・コピー・印刷は止めない。
 *   - 開くたびに ebook_views に記録する。管理画面で、1つの注文で7日に5つ以上の IP から読まれたものに印を付ける。
 */
declare(strict_types=1);

const KV_EBOOK_SLUG_RE = '/^[a-z0-9][a-z0-9-]{0,59}$/';
const KV_EBOOK_FILE_RE = '/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,99}$/';   // 先頭のドット・スラッシュ・%・空白は通さない
const KV_EBOOK_IP_DAYS = 7;      // 何日の間の IP を数えるか
const KV_EBOOK_IP_WARN = 5;      // いくつ以上の IP で印を付けるか

function kv_ebook_schema(): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    kv_db()->exec("CREATE TABLE IF NOT EXISTS ebooks (
      slug TEXT PRIMARY KEY,            -- /book/<slug> と kv_data/books/<slug>/
      product_id INTEGER NOT NULL,      -- この商品が入った注文が読める
      title TEXT NOT NULL,
      created_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS ix_ebooks_product ON ebooks(product_id);
    CREATE TABLE IF NOT EXISTS ebook_views (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      order_id INTEGER NOT NULL,
      slug TEXT NOT NULL,
      ip TEXT, ua TEXT,
      viewed_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS ix_ebook_views_order ON ebook_views(order_id, viewed_at);
    CREATE INDEX IF NOT EXISTS ix_ebook_views_at ON ebook_views(viewed_at);");
}

function kv_ebook_dir(string $slug): string
{
    return KV_DATA . '/books/' . $slug;
}

function kv_ebook(string $slug): ?array
{
    if (!preg_match(KV_EBOOK_SLUG_RE, $slug)) { return null; }
    kv_ebook_schema();
    $st = kv_db()->prepare('SELECT * FROM ebooks WHERE slug=?');
    $st->execute([$slug]);
    return $st->fetch() ?: null;
}

/** 注文に入っている電子書籍（slug => 行）。表がまだ無いお店では空。 */
function kv_ebooks_of_order(int $oid): array
{
    try {
        $st = kv_db()->prepare('SELECT DISTINCT e.* FROM ebooks e JOIN order_items i ON i.product_id=e.product_id WHERE i.order_id=? ORDER BY e.title');
        $st->execute([$oid]);
    } catch (PDOException $e) {
        return [];
    }
    $out = [];
    foreach ($st->fetchAll() as $b) { $out[$b['slug']] = $b; }
    return $out;
}

/** 支払いが済んでいるか（上の説明を参照）。 */
function kv_ebook_paid(array $o): bool
{
    if ((int)($o['f_paid'] ?? 0) !== 1) { return false; }
    return !in_array((string)($o['auth_status'] ?? ''), ['authorized', 'canceled', 'expired'], true);
}

/**
 * この注文でこの本を読めるか。['ok' => bool, 'code' => 'ok'|'not_in_order'|'cancelled'|'hidden'|'unpaid'|'auth', 'msg' => お客様に出す理由]
 */
function kv_ebook_access(array $o, array $book): array
{
    $in = false;
    foreach (kv_order_items((int)$o['id']) as $it) {
        if ((int)($it['product_id'] ?? 0) === (int)$book['product_id']) { $in = true; break; }
    }
    if (!$in) { return ['ok' => false, 'code' => 'not_in_order', 'msg' => 'このご注文には、この電子書籍が入っていません。']; }
    if ((int)$o['cancelled'] === 1) { return ['ok' => false, 'code' => 'cancelled', 'msg' => 'このご注文はキャンセルされたため、お読みいただけません。']; }
    if ((int)($o['hidden'] ?? 0) === 1) { return ['ok' => false, 'code' => 'hidden', 'msg' => 'このご注文では、お読みいただけません。お手数ですが、受注番号を添えてお問い合わせください。']; }
    if (!kv_ebook_paid($o)) {
        if (($o['payment'] ?? '') === 'stripe') {
            return ['ok' => false, 'code' => (($o['auth_status'] ?? '') === 'authorized' ? 'auth' : 'unpaid'),
                    'msg' => 'カードのお支払いの確定を、店で確かめています。確定したら、ここから読めます。'];
        }
        return ['ok' => false, 'code' => 'unpaid', 'msg' => 'ご入金をまだ確認できていません。ご入金を確認したら、ここから読めます。'];
    }
    return ['ok' => true, 'code' => 'ok', 'msg' => ''];
}

/**
 * /book/<slug> の注文を決める。t があればその注文だけ。無ければログイン中の会員の注文から、読めるもの（無ければ一番新しいもの）。
 * 戻り値: [注文 or null, 会員の注文から探したか]
 */
function kv_ebook_find_order(array $book): array
{
    $t = (string)($_GET['t'] ?? '');
    if ($t !== '') { return [kv_order_by_view_token($t), false]; }
    $m = function_exists('kv_member_current') ? kv_member_current() : null;
    if (!$m) { return [null, false]; }
    $st = kv_db()->prepare('SELECT DISTINCT o.id FROM orders o JOIN order_items i ON i.order_id=o.id
                            WHERE (o.member_id=? OR lower(o.email)=?) AND i.product_id=? AND o.cancelled=0 AND o.hidden=0 ORDER BY o.created_at DESC, o.id DESC');
    $st->execute([(int)$m['id'], kv_member_email((string)$m['email']), (int)$book['product_id']]);
    $first = null;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $o = kv_order((int)$id);
        if (!$o) { continue; }
        $first = $first ?? $o;
        if (kv_ebook_access($o, $book)['ok']) { return [$o, true]; }
    }
    return [$first, true];
}

/** 注文の合言葉（view_token）。無ければ作る（kv_order_view_url が作る）。 */
function kv_ebook_token(array $o): string
{
    $t = (string)($o['view_token'] ?? '');
    if ($t === '') {
        $u = kv_order_view_url((int)$o['id']);
        $t = (string)substr($u, strrpos($u, '=') + 1);
    }
    return $t;
}

function kv_ebook_url(string $slug, string $t): string
{
    return kv_url('book/' . $slug) . '?t=' . rawurlencode($t);
}

/** 透かしに出す名前（会社名 お名前 様）。 */
function kv_ebook_buyer(array $o): string
{
    $co = trim((string)($o['company'] ?? ''));
    $nm = trim((string)($o['name'] ?? ''));
    return trim(($co !== '' ? $co . ' ' : '') . ($nm !== '' ? $nm . '様' : ''));
}

function kv_ebook_code_ascii(array $o): string
{
    return (string)preg_replace('/[^0-9A-Za-z-]/', '', (string)$o['code']);
}

function kv_ebook_nocache(): void
{
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header('Referrer-Policy: no-referrer');
}

/* ------------------------------------------------------------------
 * 読むページ
 * ------------------------------------------------------------------ */

/** 本文を出さないときの画面（理由だけ）。 */
function kv_ebook_deny(int $code, string $title, string $msg, string $extra = ''): void
{
    http_response_code($code);
    kv_head($title, '', '/book', ['noindex' => true]);
    echo '<div class="wrap" style="max-width:760px"><nav class="crumb"><a href="' . kv_url('') . '">ホーム</a> ｜ 電子書籍</nav>'
       . '<h1>' . kv_e($title) . '</h1><div class="panel"><p style="margin:0">' . kv_e($msg) . '</p>' . $extra . '</div></div>';
    kv_footer();
}

/** /book/<slug> */
function kv_page_ebook(string $slug): void
{
    kv_ebook_nocache();
    $book = kv_ebook($slug);
    $file = $book ? kv_ebook_dir($slug) . '/index.html' : '';
    if (!$book || !is_file($file)) {
        kv_ebook_deny(404, '電子書籍', 'この電子書籍は見つかりません。ご注文の確認ページ（ご注文のメールのリンク）から開いてください。');
        return;
    }
    [$o, $byMember] = kv_ebook_find_order($book);
    if (!$o) {
        $t = (string)($_GET['t'] ?? '');
        if ($t !== '') {
            kv_ebook_deny(404, '電子書籍', 'このリンクではご注文が見つかりません。メールのリンクを最後までコピーできているかご確認ください。');
            return;
        }
        $m = function_exists('kv_member_current') ? kv_member_current() : null;
        kv_ebook_deny(403, $book['title'], $m ? 'ログイン中の会員のご注文に、この電子書籍が見つかりません。ご注文のメールの確認ページのリンクから開いてください。'
                                              : 'この電子書籍は、ご購入いただいた方だけがお読みいただけます。ご注文のメールにある、ご注文の確認ページのリンクから開いてください。',
            $m ? '' : '<p style="margin:10px 0 0">会員の方は<a href="' . kv_url('member/login') . '?next=' . rawurlencode('book/' . $slug) . '">ログイン</a>すると、このページから読めます。</p>');
        return;
    }
    $acc = kv_ebook_access($o, $book);
    if (!$acc['ok']) {
        $back = '<p style="margin:10px 0 0"><a class="btn gray" href="' . kv_e(kv_order_view_url((int)$o['id'])) . '">ご注文の確認ページへ</a></p>';
        kv_ebook_deny($acc['code'] === 'not_in_order' ? 404 : 403, $book['title'], $acc['msg'] . '（受注番号 ' . $o['code'] . '）', $back);
        return;
    }
    $t = kv_ebook_token($o);
    // 記録（開くたびに1行）
    kv_ebook_schema();
    kv_db()->prepare('INSERT INTO ebook_views (order_id,slug,ip,ua,viewed_at) VALUES (?,?,?,?,?)')
        ->execute([(int)$o['id'], $slug, (string)($_SERVER['REMOTE_ADDR'] ?? ''), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300), date('Y-m-d H:i:s')]);

    $buyer = kv_ebook_buyer($o);
    $code = (string)$o['code'];
    $day = date('Y-m-d');
    $body = (string)file_get_contents($file);
    // 画像は PHP 経由（同じ条件を確かめてから出す）
    $imgBase = kv_url('book/' . $slug . '/img/');
    $body = (string)preg_replace_callback('/(<img\b[^>]*?\bsrc=")images\/([A-Za-z0-9_-][A-Za-z0-9._-]*)"/i',
        fn($m) => $m[1] . kv_e($imgBase . $m[2] . '?t=' . rawurlencode($t)) . '"', $body);
    // 各章の見出し（h1）の下に、誰が買ったかの1行
    $mark = '<p class="kvbk-mark">' . kv_e($buyer) . 'がご購入（受注番号 ' . kv_e($code) . '）。複製・転載・社外への共有はご遠慮ください。</p>';
    $body = (string)preg_replace('/<\/h1>/i', '</h1>' . $mark, $body);

    // 画面全体の透かし（インラインSVG。position:fixed なので、スクロールしても印刷しても各ページに出る）
    $l1 = kv_e($buyer);
    $l2 = kv_e('受注番号 ' . $code . '　閲覧 ' . $day . '　' . kv_shop('name'));
    // SVG の pattern で敷き詰める（2026-12-13 実測: 文字を数百個並べる形は、Chrome の印刷で2ページ目から描かれなかった。pattern は全ページに出る）
    $wm = '<div class="kvbk-wm" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="100%" height="100%">'
        . '<defs><pattern id="kvbkwm" width="460" height="230" patternUnits="userSpaceOnUse" patternTransform="rotate(-28)">'
        . '<g font-family="Hiragino Sans,Noto Sans JP,Yu Gothic,sans-serif" font-size="15" fill="#1f2933" fill-opacity="0.11">'
        . '<text x="10" y="40">' . $l1 . '</text><text x="10" y="62">' . $l2 . '</text>'
        . '<text x="240" y="155">' . $l1 . '</text><text x="240" y="177">' . $l2 . '</text>'
        . '</g></pattern></defs><rect width="100%" height="100%" fill="url(#kvbkwm)"/></svg></div>';

    $orderUrl = kv_order_view_url((int)$o['id']);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<meta name="robots" content="noindex,nofollow,noarchive">'
       . '<meta name="referrer" content="no-referrer">'
       . '<meta name="color-scheme" content="light">'
       . '<title>' . kv_e($book['title']) . '｜' . kv_e(kv_shop('name')) . '</title>'
       . '<link rel="icon" href="' . kv_e(kv_url('img/brand/favicon.png')) . '" type="image/png">'
       . '<style>'
       . '.kvbk-wm{position:fixed;left:0;top:0;width:100%;height:100%;pointer-events:none;z-index:50;overflow:hidden}'
       . '.kvbk-wm svg{display:block;width:100%;height:100%}'
       . '.kvbk-bar{border-bottom:1px solid #e4e7eb;padding:8px 16px;display:flex;align-items:center;gap:8px 14px;flex-wrap:wrap;font-size:14px;font-family:"Hiragino Sans","Noto Sans JP","Yu Gothic",sans-serif;line-height:1.5}'
       . '.kvbk-bar img{height:30px;width:auto;display:block}'
       . '.kvbk-bar .nm{font-weight:700;color:#1f2933;text-decoration:none}'
       . '.kvbk-bar .who{color:#52606d;flex:1 1 220px;min-width:0;overflow-wrap:anywhere}'
       . '.kvbk-bar a.ord{color:#0b6bcb;white-space:nowrap}'
       . '.kvbk-mark{font-size:13px;line-height:1.6;color:#52606d;background:#f5f8fc;border:1px solid #e4e7eb;border-radius:6px;padding:6px 10px;margin:-12px 0 22px;overflow-wrap:anywhere}'
       . '.kvbk-foot{border-top:1px solid #e4e7eb;color:#52606d;font-size:13px;text-align:center;padding:18px 16px;overflow-wrap:anywhere}'
       . 'main img{max-width:100%;height:auto}main table{display:block;overflow-x:auto}main pre{max-width:100%}'
       . '@media print{.kvbk-wm{position:fixed}.kvbk-bar a.ord{display:none}*{-webkit-print-color-adjust:exact;print-color-adjust:exact}}'
       . '</style></head><body>'
       . '<div class="kvbk-bar"><a href="' . kv_e(kv_url('')) . '"><img src="' . kv_e(kv_url('img/brand/exbridge-logo.svg')) . '" width="140" height="30" alt="株式会社エクスブリッジ"></a>'
       . '<a class="nm" href="' . kv_e(kv_url('')) . '">' . kv_e(kv_shop('name')) . '</a>'
       . '<span class="who">' . kv_e($buyer) . '（受注番号 ' . kv_e($code) . '）がご購入の電子書籍</span>'
       . '<a class="ord" href="' . kv_e($orderUrl) . '">ご注文の確認ページ</a></div>'
       . $body
       . '<div class="kvbk-foot">この電子書籍は、' . kv_e($buyer) . '（受注番号 ' . kv_e($code) . '）がご購入されたものです。'
       . '社内でお読みいただけます。複製・転載・社外への共有はご遠慮ください。<br>© ' . date('Y') . ' 株式会社エクスブリッジ</div>'
       . $wm
       . '</body></html>';
}

/** /book/<slug>/img/<file> */
function kv_page_ebook_img(string $slug, string $name): void
{
    kv_ebook_nocache();
    $book = kv_ebook($slug);
    if (!$book || !preg_match(KV_EBOOK_FILE_RE, $name) || strpos($name, '..') !== false) { http_response_code(404); echo 'not found'; return; }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
    if (!isset($types[$ext])) { http_response_code(404); echo 'not found'; return; }
    $dir = realpath(kv_ebook_dir($slug) . '/images');
    $path = $dir ? realpath($dir . '/' . $name) : false;
    if (!$dir || !$path || strpos($path, $dir . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) { http_response_code(404); echo 'not found'; return; }
    [$o] = kv_ebook_find_order($book);
    if (!$o || !kv_ebook_access($o, $book)['ok']) { http_response_code(403); echo 'forbidden'; return; }
    $out = kv_ebook_stamp($path, $ext, 'X-Direct order ' . kv_ebook_code_ascii($o) . ' ' . date('Y-m-d'));
    if ($out !== null) {
        header('Content-Type: ' . $out[1]);
        header('Content-Length: ' . strlen($out[0]));
        echo $out[0];
        return;
    }
    header('Content-Type: ' . $types[$ext]);   // GD が無い・読めない画像はそのまま
    header('Content-Length: ' . filesize($path));
    readfile($path);
}

/** 画像の右下に英数字の1行を焼き込む（GD の組み込みフォント。日本語フォントは使わない）。できなければ null。 */
function kv_ebook_stamp(string $path, string $ext, string $text): ?array
{
    if (!function_exists('imagecreatetruecolor')) { return null; }
    $im = null;
    if (in_array($ext, ['jpg', 'jpeg'], true) && function_exists('imagecreatefromjpeg')) { $im = @imagecreatefromjpeg($path); }
    elseif ($ext === 'png' && function_exists('imagecreatefrompng')) { $im = @imagecreatefrompng($path); }
    elseif ($ext === 'webp' && function_exists('imagecreatefromwebp')) { $im = @imagecreatefromwebp($path); }
    if (!$im) { return null; }
    $w = imagesx($im); $h = imagesy($im);
    $font = $w >= 600 ? 5 : ($w >= 300 ? 3 : 1);
    $tw = imagefontwidth($font) * strlen($text); $th = imagefontheight($font);
    $pad = 6;
    $x = max(0, $w - $tw - $pad * 2 - 8); $y = max(0, $h - $th - $pad * 2 - 8);
    imagealphablending($im, true);
    imagefilledrectangle($im, $x, $y, $x + $tw + $pad * 2, $y + $th + $pad * 2, imagecolorallocatealpha($im, 255, 255, 255, 40));
    imagestring($im, $font, $x + $pad, $y + $pad, $text, imagecolorallocatealpha($im, 31, 41, 51, 20));
    ob_start();
    if ($ext === 'png') { imagesavealpha($im, true); imagepng($im); $type = 'image/png'; }
    elseif ($ext === 'webp') { imagewebp($im, null, 85); $type = 'image/webp'; }
    else { imagejpeg($im, null, 86); $type = 'image/jpeg'; }
    $bin = (string)ob_get_clean();
    imagedestroy($im);
    return $bin !== '' ? [$bin, $type] : null;
}

/* ------------------------------------------------------------------
 * 注文の確認ページの欄
 * ------------------------------------------------------------------ */

/** 確認ページ（/order?t=…）に出す欄。電子書籍が入っていない・キャンセル・非表示の注文には何も出さない。 */
function kv_ebook_order_section(array $o, string $t): string
{
    if ((int)$o['cancelled'] === 1 || (int)($o['hidden'] ?? 0) === 1) { return ''; }
    $books = kv_ebooks_of_order((int)$o['id']);
    if (!$books) { return ''; }
    $h = '<h2 id="ebook">電子書籍</h2><div class="panel" style="display:flex;flex-direction:column;gap:10px">';
    foreach ($books as $b) {
        $acc = kv_ebook_access($o, $b);
        if ($acc['ok']) {
            $h .= '<div><a class="btn" style="white-space:normal;max-width:100%;box-sizing:border-box" href="' . kv_e(kv_ebook_url($b['slug'], $t)) . '">電子書籍を読む：『' . kv_e($b['title']) . '』</a>'
                . '<p class="src" style="margin:6px 0 0">このページから、いつでもお読みいただけます。画面と印刷には、ご購入の会社名・お名前・受注番号が入ります。社外への共有はご遠慮ください。</p></div>';
        } else {
            $h .= '<div><p style="margin:0;font-weight:700;overflow-wrap:anywhere">『' . kv_e($b['title']) . '』</p>'
                . '<p class="src" style="margin:4px 0 0">ご入金を確認したら、ここから読めます。'
                . (($o['payment'] ?? '') === 'stripe' ? '（カードのお支払いは、店で確定したあとに読めるようになります）' : '') . '</p></div>';
        }
    }
    return $h . '</div>';
}

/* ------------------------------------------------------------------
 * 管理画面（admin.php?a=ebooks）
 * ------------------------------------------------------------------ */

function kv_admin_ebooks(): void
{
    kv_ebook_schema();
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && kv_csrf_ok()) {
        $slug = strtolower(trim((string)($_POST['slug'] ?? '')));
        if (isset($_POST['del'])) {
            kv_db()->prepare('DELETE FROM ebooks WHERE slug=?')->execute([(string)$_POST['del']]);
            header('Location: ?a=ebooks&done=del'); exit;
        }
        $pid = (int)($_POST['product_id'] ?? 0);
        $title = trim((string)($_POST['title'] ?? ''));
        $st = kv_db()->prepare('SELECT id FROM products WHERE id=?');
        $st->execute([$pid]);
        if (!preg_match(KV_EBOOK_SLUG_RE, $slug)) { $msg = 'slug は英小文字・数字・ハイフンで（先頭は英数字・60字まで）。'; }
        elseif (!$st->fetchColumn()) { $msg = '商品ID ' . $pid . ' の商品がありません。'; }
        elseif ($title === '') { $msg = '書名を入れてください。'; }
        else {
            kv_db()->prepare('INSERT INTO ebooks (slug,product_id,title,created_at) VALUES (?,?,?,?)
                              ON CONFLICT(slug) DO UPDATE SET product_id=excluded.product_id, title=excluded.title')
                ->execute([$slug, $pid, $title, date('Y-m-d H:i:s')]);
            header('Location: ?a=ebooks&done=save'); exit;
        }
    }
    $books = kv_db()->query('SELECT e.*, p.name pname FROM ebooks e LEFT JOIN products p ON p.id=e.product_id ORDER BY e.created_at')->fetchAll();
    $since = date('Y-m-d H:i:s', time() - KV_EBOOK_IP_DAYS * 86400);
    // 注文ごとのまとめ（7日の IP の数で印）
    $st = kv_db()->prepare("SELECT v.order_id, v.slug, COUNT(*) n, MAX(v.viewed_at) last_at,
                              COUNT(DISTINCT CASE WHEN v.viewed_at>=? THEN v.ip END) ip7, COUNT(DISTINCT v.ip) ip_all,
                              o.code, o.company, o.name
                            FROM ebook_views v LEFT JOIN orders o ON o.id=v.order_id
                            GROUP BY v.order_id, v.slug ORDER BY last_at DESC LIMIT 200");
    $st->execute([$since]);
    $sum = $st->fetchAll();
    $per = 50; $page = max(1, (int)($_GET['p'] ?? 1));
    $total = (int)kv_db()->query('SELECT COUNT(*) FROM ebook_views')->fetchColumn();
    $rows = kv_db()->query('SELECT v.*, o.code, o.company, o.name FROM ebook_views v LEFT JOIN orders o ON o.id=v.order_id
                            ORDER BY v.viewed_at DESC, v.id DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per))->fetchAll();
    $warn = [];
    foreach ($sum as $s) { if ((int)$s['ip7'] >= KV_EBOOK_IP_WARN) { $warn[(int)$s['order_id']] = true; } }

    kv_head('電子書籍', '', '/admin', ['noindex' => true]);
    echo '<div class="wrap">'; kv_admin_nav('ebooks');
    echo '<h1>電子書籍</h1>';
    if (!empty($_GET['done'])) { echo '<div class="note">' . ($_GET['done'] === 'del' ? '登録を消しました（本のファイルは消していません）。' : '保存しました。') . '</div>'; }
    if ($msg !== '') { echo '<div class="alert">' . kv_e($msg) . '</div>'; }
    echo '<p class="src">登録した商品が入った注文の確認ページに「電子書籍を読む」が出ます。読めるのは、支払いが済んだ（銀行振込は入金の印・カードは売上の確定）、'
       . 'キャンセルでも非表示でもない注文だけです。本の中身は kv_data/books/&lt;slug&gt;/ に scripts/ebook_put.py で置きます。</p>';
    echo '<h2>本</h2><div class="scroll"><table class="t"><tr><th>slug</th><th>商品</th><th>書名</th><th>本のファイル</th><th>登録</th><th></th></tr>';
    if (!$books) { echo '<tr><td colspan="6" class="src">まだありません。</td></tr>'; }
    foreach ($books as $b) {
        $has = is_file(kv_ebook_dir((string)$b['slug']) . '/index.html');
        echo '<tr><td style="white-space:nowrap">' . kv_e($b['slug']) . '</td>'
           . '<td style="max-width:300px;font-size:13px"><a href="?a=product&amp;id=' . (int)$b['product_id'] . '">' . (int)$b['product_id'] . '</a> ' . kv_e((string)($b['pname'] ?? '（商品がありません）')) . '</td>'
           . '<td>' . kv_e($b['title']) . '</td>'
           . '<td>' . ($has ? '置いてあります' : '<span style="color:#b3261e">ありません</span>') . '</td>'
           . '<td class="src" style="white-space:nowrap">' . kv_e(substr((string)$b['created_at'], 0, 16)) . '</td>'
           . '<td><form method="post" onsubmit="return confirm(\'登録を消しますか？（本のファイルと閲覧の記録は残ります）\')"><input type="hidden" name="csrf" value="' . kv_e(kv_csrf()) . '">'
           . '<button class="btn gray" type="submit" name="del" value="' . kv_e($b['slug']) . '">登録を消す</button></form></td></tr>';
    }
    echo '</table></div>';
    $in = 'padding:6px;border:2px solid #cfdae4;border-radius:8px';
    echo '<form method="post" class="panel" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end"><input type="hidden" name="csrf" value="' . kv_e(kv_csrf()) . '">'
       . '<label class="src">slug<br><input name="slug" required pattern="[a-z0-9][a-z0-9\-]{0,59}" placeholder="ai-kiban" style="' . $in . '"></label>'
       . '<label class="src">商品ID<br><input name="product_id" required inputmode="numeric" style="' . $in . ';width:120px"></label>'
       . '<label class="src">書名<br><input name="title" required style="' . $in . ';width:320px;max-width:100%"></label>'
       . '<button class="btn" type="submit">登録する（同じ slug は上書き）</button></form>';

    echo '<h2>注文ごとの閲覧</h2><p class="src">' . KV_EBOOK_IP_DAYS . '日の間に ' . KV_EBOOK_IP_WARN . 'つ以上の IP から読まれた注文に印を付けます（社外に共有されているかもしれません）。</p>'
       . '<div class="scroll"><table class="t"><tr><th>受注番号</th><th>会社名・お名前</th><th>本</th><th>閲覧</th><th>IP（' . KV_EBOOK_IP_DAYS . '日）</th><th>IP（全期間）</th><th>最後に読んだ日時</th></tr>';
    if (!$sum) { echo '<tr><td colspan="7" class="src">まだありません。</td></tr>'; }
    foreach ($sum as $s) {
        $w = (int)$s['ip7'] >= KV_EBOOK_IP_WARN;
        echo '<tr' . ($w ? ' style="background:#fde8e7"' : '') . '><td style="white-space:nowrap"><a href="?a=order&amp;id=' . (int)$s['order_id'] . '">' . kv_e((string)($s['code'] ?? $s['order_id'])) . '</a>'
           . ($w ? ' <span style="display:inline-block;font-size:12px;padding:1px 8px;border-radius:9px;background:#b3261e;color:#fff">IPが多い</span>' : '') . '</td>'
           . '<td style="font-size:13px">' . kv_e(trim((string)$s['company'] . ' ' . (string)$s['name'])) . '</td>'
           . '<td>' . kv_e($s['slug']) . '</td><td>' . (int)$s['n'] . '</td><td><b>' . (int)$s['ip7'] . '</b></td><td>' . (int)$s['ip_all'] . '</td>'
           . '<td class="src" style="white-space:nowrap">' . kv_e(substr((string)$s['last_at'], 0, 16)) . '</td></tr>';
    }
    echo '</table></div>';

    echo '<h2>閲覧の記録</h2><div class="scroll"><table class="t"><tr><th>日時</th><th>受注番号</th><th>会社名・お名前</th><th>本</th><th>IP</th><th>ブラウザ</th></tr>';
    if (!$rows) { echo '<tr><td colspan="6" class="src">まだありません。</td></tr>'; }
    foreach ($rows as $r) {
        echo '<tr' . (isset($warn[(int)$r['order_id']]) ? ' style="background:#fde8e7"' : '') . '><td class="src" style="white-space:nowrap">' . kv_e(substr((string)$r['viewed_at'], 0, 16)) . '</td>'
           . '<td style="white-space:nowrap"><a href="?a=order&amp;id=' . (int)$r['order_id'] . '">' . kv_e((string)($r['code'] ?? $r['order_id'])) . '</a></td>'
           . '<td style="font-size:13px">' . kv_e(trim((string)$r['company'] . ' ' . (string)$r['name'])) . '</td>'
           . '<td>' . kv_e($r['slug']) . '</td><td style="white-space:nowrap">' . kv_e((string)$r['ip']) . '</td>'
           . '<td class="src" style="max-width:320px;font-size:12px;overflow-wrap:anywhere">' . kv_e(mb_substr((string)$r['ua'], 0, 120)) . '</td></tr>';
    }
    echo '</table></div>';
    kv_pager(['page' => $page, 'pages' => (int)ceil($total / $per), 'total' => $total], '?a=ebooks');
    echo '</div>'; kv_footer();
}
