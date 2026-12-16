<?php
/** Technology partners: published, verified partners. @var array $s @var bool $editor */
use App\Cms\Ui;
use App\Services\Manufacturing;

$rows = Manufacturing::published('partners', $s['items']);
if (!$rows) {
    if ($editor) {
        echo '<div class="bx-note">Technology partners — no published, verified partners yet.</div>';
    }
    return;
}
?>
<section class="mfg mfg-partners<?= $s['grayscale'] ? ' is-grey' : '' ?>">
    <?= Manufacturing::head($s) ?>
    <ul class="mfg-grid cols-<?= max(3, min(6, (int) $s['columns'])) ?>">
        <?php foreach ($rows as $p):
            $logo = $p['image_url'] ? Ui::img((string) $p['image_url'], (string) $p['name'] . ' logo') : '<span class="mfg-partner-name">' . e($p['name']) . '</span>';
            $href = $s['links'] && $p['website_url'] ? (string) $p['website_url'] : ''; ?>
            <li class="mfg-partner">
                <?php if ($href !== ''): ?><a href="<?= e($href) ?>" target="_blank" rel="noopener"><?= $logo ?></a><?php else: ?><?= $logo ?><?php endif; ?>
                <?php if ($s['names']): ?><div class="mfg-partner-meta"><?php if ($p['image_url']): ?><strong><?= e($p['name']) ?></strong><?php endif; ?><?php $sub = implode(' · ', array_filter([$p['process_area'], $p['country']])); if ($sub !== ''): ?><span><?= e($sub) ?></span><?php endif; ?></div><?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
