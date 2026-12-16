<?php
/**
 * Product showcase: a grid of current OR future products, never both, and
 * never prices (corporate sites present products, they do not sell them).
 *
 * @var array $s @var bool $editor
 */
use App\Cms\Ui;
use App\Services\Content;
use App\Services\Countries;
use App\Services\Manufacturing;

$country = Countries::current();
$products = $s['products'] ? Content::productsById($country, $s['products']) : Content::productsForBlock($country, ['source' => 'all', 'limit' => 24]);
$future = $s['lifecycle'] === 'FUTURE';
$products = array_values(array_filter($products, static fn ($p) => ($p['lifecycle'] ?? 'CURRENT') === ($future ? 'FUTURE' : 'CURRENT')));
if (!$products) {
    if ($editor) {
        echo '<div class="bx-note">Product showcase — no published ' . ($future ? 'future' : 'current') . ' products to show.</div>';
    }
    return;
}
?>
<section class="mfg mfg-products<?= $future ? ' is-future' : '' ?>">
    <?= Manufacturing::head($s) ?>
    <div class="mfg-grid cols-<?= max(2, min(4, (int) $s['columns'])) ?>">
        <?php foreach ($products as $i => $p): ?>
            <article class="mfg-card mfg-product">
                <?php if ($p['image_url']): ?><div class="mfg-media"><?= Ui::img((string) $p['image_url'], (string) ($p['image_alt'] ?: $p['name']), '', $i > 2) ?></div><?php endif; ?>
                <div class="mfg-body">
                    <?php if ($future && $s['future_label'] !== ''): ?><span class="mfg-badge"><?= e($s['future_label']) ?></span><?php endif; ?>
                    <h3><?= e($p['name']) ?></h3>
                    <?php if ($s['show_text'] && $p['short_description']): ?><p><?= e(mb_strimwidth(strip_tags((string) $p['short_description']), 0, 220, '…')) ?></p><?php endif; ?>
                    <?php if ($s['link_text'] !== ''): ?><a class="mfg-link" href="<?= e($p['url']) ?>"><?= e($s['link_text']) ?><span class="sr-only"> — <?= e($p['name']) ?></span></a><?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</section>
