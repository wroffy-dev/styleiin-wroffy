<?php
/**
 * Filterable gallery. Without JavaScript every image shows; site.js turns the
 * group buttons into filters.
 *
 * @var array $s @var bool $editor
 */
use App\Cms\Ui;
use App\Services\Manufacturing;

$items = [];
foreach ($s['images'] as $img) {
    if ((string) $img['image'] === '') {
        continue;
    }
    $items[] = $img + ['slug' => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $img['group'])), '-')];
}
if (!$items) {
    if ($editor) {
        echo '<div class="bx-note">Gallery — add images in the panel on the left.</div>';
    }
    return;
}
$groups = [];
foreach ($items as $it) {
    if ($it['slug'] !== '') {
        $groups[$it['slug']] = (string) $it['group'];
    }
}
$filters = $s['filters'] && count($groups) > 1;
$first = (int) ($s['show_first'] ?? 0);
$fold = !$editor && $first > 0 && count($items) > $first;
?>
<section class="mfg mfg-gallery"<?= $filters ? ' data-mfg-filter' : '' ?><?= $fold ? ' data-mfg-first="' . $first . '"' : '' ?>>
    <?= Manufacturing::head($s) ?>
    <?php if ($filters): ?>
        <div class="mfg-filters" role="group" aria-label="Filter images" hidden>
            <button type="button" class="is-active" aria-pressed="true" data-filter=""><?= e($s['all_label'] ?: 'All') ?></button>
            <?php foreach ($groups as $slug => $label): ?><button type="button" aria-pressed="false" data-filter="<?= e($slug) ?>"><?= e($label) ?></button><?php endforeach; ?>
        </div>
    <?php endif; ?>
    <ul class="mfg-grid cols-<?= max(2, min(4, (int) $s['columns'])) ?> mfg-gallery-grid">
        <?php foreach ($items as $i => $it): ?>
            <li data-group="<?= e($it['slug']) ?>"><figure>
                <?= Ui::img((string) $it['image'], (string) ($it['alt'] ?: $it['caption']), '', $i > 3) ?>
                <?php if ($it['caption'] !== ''): ?><figcaption><?= e($it['caption']) ?></figcaption><?php endif; ?>
                <?php if (($s['enquiry_label'] ?? '') !== ''): ?><div class="mfg-enquire"><?= Ui::enquiryButton((string) $s['enquiry_label'], (string) ($s['enquiry_form'] ?? ''), (string) ($it['caption'] ?: $it['alt'])) ?></div><?php endif; ?>
            </figure></li>
        <?php endforeach; ?>
    </ul>
    <?php if ($fold): ?><p class="mfg-more" hidden><button class="btn btn-secondary" type="button"></button></p><?php endif; ?>
</section>
