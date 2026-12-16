<?php
/** Process timeline: a capability's steps, or steps typed here. @var array $s @var bool $editor */
use App\Services\Manufacturing;

$steps = [];
$future = false;
if ($s['capability']) {
    $cap = Manufacturing::published('capabilities', [(int) $s['capability'][0]])[0] ?? null;
    if ($cap) {
        $steps = $cap['process_steps'];
        $future = $cap['lifecycle'] === 'FUTURE';
    }
}
if (!$steps) {
    $steps = array_values(array_filter($s['steps'], static fn ($st) => trim((string) $st['title']) !== ''));
}
if (!$steps) {
    if ($editor) {
        echo '<div class="bx-note">Process timeline — choose a published capability with steps, or type the steps.</div>';
    }
    return;
}
$dir = $s['direction'] === 'vertical' ? 'vertical' : 'horizontal';
?>
<section class="mfg mfg-process is-<?= $dir ?>">
    <?= Manufacturing::head($s) ?>
    <?php if ($future): ?><p class="mfg-badge">Planned capability</p><?php endif; ?>
    <ol class="mfg-steps<?= $s['numbers'] ? ' is-numbered' : '' ?>">
        <?php foreach ($steps as $st): ?>
            <li><h3><?= e($st['title']) ?></h3><?php if (($st['text'] ?? '') !== ''): ?><p><?= nl2br(e($st['text'])) ?></p><?php endif; ?></li>
        <?php endforeach; ?>
    </ol>
</section>
