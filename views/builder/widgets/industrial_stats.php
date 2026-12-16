<?php
/**
 * Verified figures: every figure carries its source. A figure without one is
 * left off the site (the editor says which).
 *
 * @var array $s @var bool $editor
 */
use App\Services\Manufacturing;

$f = Manufacturing::figures($s['stats']);
if ($editor && $f['held']) {
    echo '<div class="bx-note">Not shown on the site: ' . e(implode('; ', $f['held'])) . '.</div>';
}
if (!$f['shown']) {
    if ($editor && !$f['held']) {
        echo '<div class="bx-note">Verified figures — add figures, each with its source.</div>';
    }
    return;
}
?>
<section class="mfg mfg-stats">
    <?= Manufacturing::head($s) ?>
    <dl class="mfg-grid cols-<?= max(2, min(4, (int) $s['columns'])) ?>">
        <?php foreach ($f['shown'] as $st):
            $plain = str_replace(',', '', $st['value']);
            $count = $s['animate'] && preg_match('/^\d{1,12}$/', $plain); ?>
            <div class="mfg-stat">
                <dt><?= e($st['label']) ?></dt>
                <dd class="mfg-stat-value"><span<?= $count ? ' data-count-to="' . e($plain) . '"' : '' ?>><?= e($st['value']) ?></span><?= e($st['suffix']) ?></dd>
                <?php if ($s['show_source']): ?><dd class="mfg-source">Source: <?= e($st['source']) ?></dd><?php endif; ?>
            </div>
        <?php endforeach; ?>
    </dl>
</section>
