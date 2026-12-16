<?php
/** Product comparison: 2–4 products side by side on their specifications. @var array $s @var bool $editor */
use App\Cms\Ui;
use App\Services\Content;
use App\Services\Countries;
use App\Services\Manufacturing;

$products = array_slice(Content::productsById(Countries::current(), $s['products']), 0, 4);
if (count($products) < 2) {
    if ($editor) {
        echo '<div class="bx-note">Product comparison — choose two to four published products.</div>';
    }
    return;
}
$labels = [];
$values = [];
foreach ($products as $i => $p) {
    foreach ($p['specs'] as $sp) {
        $label = trim((string) ($sp['label'] ?? ''));
        if ($label === '') {
            continue;
        }
        $key = mb_strtolower($label);
        $labels[$key] ??= $label;
        $values[$key][$i] = (string) ($sp['value'] ?? '');
    }
}
if (!$labels) {
    if ($editor) {
        echo '<div class="bx-note">Product comparison — these products have no specifications to compare yet.</div>';
    }
    return;
}
?>
<section class="mfg mfg-compare">
    <?= Manufacturing::head($s) ?>
    <div class="mfg-table-wrap" tabindex="0" role="region" aria-label="<?= e($s['heading'] ?: 'Product comparison') ?>">
        <table class="mfg-compare-table">
            <thead><tr><td></td><?php foreach ($products as $p): ?><th scope="col">
                <?php if ($s['images'] && $p['image_url']): ?><?= Ui::img((string) $p['image_url'], '', 'mfg-compare-img') ?><?php endif; ?>
                <a href="<?= e($p['url']) ?>"><?= e($p['name']) ?></a>
                <?php if (($p['lifecycle'] ?? 'CURRENT') === 'FUTURE'): ?><span class="mfg-badge">In development</span><?php endif; ?>
            </th><?php endforeach; ?></tr></thead>
            <tbody><?php foreach ($labels as $key => $label): ?><tr><th scope="row"><?= e($label) ?></th><?php foreach ($products as $i => $p): ?><td><?= e(($values[$key][$i] ?? '') !== '' ? $values[$key][$i] : $s['missing']) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
        </table>
    </div>
</section>
