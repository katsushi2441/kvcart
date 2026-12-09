<?php
declare(strict_types=1);

/** 店内のおすすめ。価格・販売可否は毎回商品台帳から読み、比較価格は固定表示しない。 */
function kv_recommendation_selection(): array
{
    return [
        57209 => ['用途' => '焼き菓子のメニューを増やしたい方へ',
            '説明' => 'プレート交換式の業務用ベーカー。選べるプレート1セット付き。',
            '確認' => '受注生産品です。ご希望のプレートと使用予定日を添えて、納期をご相談ください。',
            '相談' => 'プレート・納期を相談する'],
        1555 => ['用途' => '現場の環境をまとめて測りたい方へ',
            '説明' => '騒音・照度・風速・温度・湿度を1台で測れる環境測定器。',
            '確認' => 'K熱電対センサー、パソコン接続ケーブル・ソフトは別売です。必要な測定方法や記録方法に合わせてお選びください。',
            '相談' => '測定用途・付属品を相談する'],
        68696 => ['用途' => '商用電源とインバーターを切り替えたい方へ',
            '説明' => '商用AC電源とインバーター電源の自動切替ユニット。',
            '確認' => 'インバーター・バッテリー本体ではありません。接続予定の機器・インバーターの型番を添えてご相談いただけます。',
            '相談' => '接続する機器を相談する'],
    ];
}

function kv_recommendations_home(): void
{
    if (!kv_is_xdirect()) { return; }
    $items = [];
    foreach (kv_recommendation_selection() as $id => $guide) {
        $p = kv_product($id);
        if (!$p || kv_price_incl($p) === null || kv_inquiry_only($p) || !kv_stock_orderable($p)) { continue; }
        $items[] = [$p, $guide];
    }
    if (!$items) { return; }
    echo '<section aria-labelledby="recommended-products" style="margin:16px 0 28px">'
       . '<h2 id="recommended-products">用途から選ぶ、おすすめ商品</h2>'
       . '<p class="src">用途と必要な付属品を確認してお選びください。数量・納期のご相談も承ります。</p>'
       . '<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr))">';
    foreach ($items as [$p, $guide]) {
        echo '<div style="min-width:0">';
        kv_card($p, $guide['用途']);
        echo '<p style="margin:10px 0 6px;line-height:1.7">' . kv_e($guide['説明']) . '</p>'
           . '<p class="src">' . kv_e($guide['確認']) . '</p>'
           . '<a href="' . kv_url('product/' . (int)$p['id']) . '">仕様・購入条件を見る →</a></div>';
    }
    echo '</div></section>';
}

function kv_recommendations_product(array $p): void
{
    if (!kv_is_xdirect() || kv_price_incl($p) === null) { return; }
    $guide = kv_recommendation_selection()[(int)$p['id']] ?? null;
    if (!$guide) { return; }
    echo '<aside aria-label="用途と購入前の確認" style="margin:14px 0;padding:14px;border:1px solid #b7dcd8;border-radius:10px;background:#f2fbf9;line-height:1.75">'
       . '<b>' . kv_e($guide['用途']) . '</b><p style="margin:6px 0">' . kv_e($guide['説明']) . '</p>'
       . '<p style="margin:6px 0">' . kv_e($guide['確認']) . '</p>'
       . '<a href="' . kv_e(kv_url('contact?pid=' . (int)$p['id'] . '&quote=1')) . '">' . kv_e($guide['相談']) . ' →</a></aside>';
}
