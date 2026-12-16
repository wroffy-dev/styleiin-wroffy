<?php
/**
 * Joint-venture shareholding. Shown only when complete: named holders, a
 * source, and shares adding up to exactly 100%. Otherwise the editor lists
 * what is missing and the site shows nothing.
 *
 * @var array $s @var bool $editor
 */
use App\Services\Manufacturing;

$jv = Manufacturing::shares($s['holders'], (string) $s['source']);
if (!$jv['ok']) {
    if ($editor) {
        echo '<div class="bx-note">Joint venture — not shown on the site until fixed: ' . e(implode(' ', $jv['problems'])) . '</div>';
    }
    return;
}
?>
<section class="mfg mfg-jv">
    <?= Manufacturing::head($s) ?>
    <?php if ($s['company'] !== ''): ?><p class="mfg-entity"><?= e($s['company']) ?></p><?php endif; ?>
    <div class="mfg-jv-bar" aria-hidden="true"><?php foreach ($jv['rows'] as $i => $r): ?><span class="seg-<?= $i % 4 ?>" style="flex-grow:<?= (int) $r['hundredths'] ?>"></span><?php endforeach; ?></div>
    <table class="mfg-jv-table">
        <caption class="sr-only">Shareholding<?= $s['company'] !== '' ? ' of ' . e($s['company']) : '' ?></caption>
        <thead><tr><th scope="col">Shareholder</th><th scope="col">Country</th><th scope="col">Share</th></tr></thead>
        <tbody><?php foreach ($jv['rows'] as $i => $r): ?><tr><th scope="row"><span class="mfg-key seg-<?= $i % 4 ?>" aria-hidden="true"></span><?= e($r['name']) ?></th><td><?= e($r['country']) ?></td><td><?= e($r['percent']) ?>%</td></tr><?php endforeach; ?></tbody>
    </table>
    <p class="mfg-source">Source: <?= e($s['source']) ?></p>
</section>
