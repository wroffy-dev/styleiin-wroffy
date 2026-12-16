<?php
use App\Cms\Icons;

// A scrolling strip of short points. The list is drawn twice and the track slides by half its width,
// so the loop has no seam; the second copy is hidden from screen readers.
$items = array_values(array_filter($c['items'], static fn ($i) => trim((string) $i['text']) !== ''));
if (!$items) {
    return;
}
$list = static function (array $items): string {
    $out = '';
    foreach ($items as $item) {
        $out .= '<li class="marquee-item">'
            . ($item['icon'] ? '<span class="marquee-icon" aria-hidden="true">' . Icons::svg($item['icon'], 'icon', 14) . '</span>' : '')
            . e($item['text']) . '</li>';
    }
    return $out;
};
?>
<div class="marquee marquee-<?= e($c['speed']) ?>" role="region" aria-label="<?= e($c['label'] !== '' ? $c['label'] : 'Highlights') ?>">
    <div class="marquee-track">
        <ul class="marquee-list"><?= $list($items) ?></ul>
        <ul class="marquee-list" aria-hidden="true"><?= $list($items) ?></ul>
    </div>
</div>
