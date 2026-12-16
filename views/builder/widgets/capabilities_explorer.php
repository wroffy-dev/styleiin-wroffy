<?php
/**
 * Capabilities explorer. Without JavaScript: a list of links and every
 * capability below it. site.js turns it into tabs.
 *
 * @var array $s @var array $el @var bool $editor
 */
use App\Cms\Icons;
use App\Cms\Ui;
use App\Services\Manufacturing;

$future = $s['lifecycle'] === 'FUTURE';
$rows = Manufacturing::published('capabilities', $s['items'], ['lifecycle' => $future ? 'FUTURE' : 'CURRENT']);
if (!$rows) {
    if ($editor) {
        echo '<div class="bx-note">Capabilities explorer — no published ' . ($future ? 'planned' : 'current') . ' capabilities yet.</div>';
    }
    return;
}
$base = 'cap-' . preg_replace('/[^a-z0-9]/i', '', (string) ($el['id'] ?? 'x'));
?>
<section class="mfg mfg-explorer<?= $future ? ' is-future' : '' ?><?= ($s['nav_style'] ?? '') === 'list' ? ' is-list' . (!empty($s['links']) ? ' is-linked' : '') : '' ?>"<?= $editor ? '' : ' data-mfg-tabs' ?>>
    <?= Manufacturing::head($s) ?>
    <div class="mfg-explorer-wrap">
        <nav class="mfg-explorer-nav" aria-label="<?= e($s['heading'] ?: 'Capabilities') ?>"><ul>
            <?php foreach ($rows as $i => $c): ?><li><a href="#<?= e($base . '-' . $c['slug']) ?>" data-tab="<?= e($base . '-' . $c['slug']) ?>"><?= $c['icon'] ? Icons::svg((string) $c['icon'], 'icon', 18) : '' ?><span><?= e($c['name']) ?></span></a></li><?php endforeach; ?>
        </ul></nav>
        <div class="mfg-explorer-panels">
            <?php foreach ($rows as $i => $c): ?>
                <article class="mfg-panel" id="<?= e($base . '-' . $c['slug']) ?>">
                    <?php if ($future && $s['future_label'] !== ''): ?><span class="mfg-badge"><?= e($s['future_label']) ?></span><?php endif; ?>
                    <?php if ($c['image_url']): ?>
                        <div class="mfg-panel-media"><?= Ui::img((string) $c['image_url'], (string) ($c['image_alt'] ?: $c['name']), 'mfg-panel-img', $i > 0) ?></div>
                    <?php elseif ($c['icon']): ?>
                        <div class="mfg-panel-media is-icon" aria-hidden="true"><?= Icons::svg((string) $c['icon'], 'icon', 40) ?></div>
                    <?php endif; ?>
                    <h3><?= e($c['name']) ?></h3>
                    <?php if ($c['summary']): ?><p class="mfg-lead"><?= nl2br(e($c['summary'])) ?></p><?php endif; ?>
                    <?php
                    // Each line of the description is one point; a single line stays a paragraph.
                    $points = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $c['description']) ?: []), 'strlen'));
                    ?>
                    <?php if (count($points) > 1): ?>
                        <ul class="mfg-points"><?php foreach ($points as $point): ?><li><?= e($point) ?></li><?php endforeach; ?></ul>
                    <?php elseif ($points): ?>
                        <div class="mfg-text"><?= e($points[0]) ?></div>
                    <?php endif; ?>
                    <?php if ($s['steps'] && $c['process_steps']): ?>
                        <ol class="mfg-steps is-numbered is-compact"><?php foreach ($c['process_steps'] as $st): ?><li><h4><?= e($st['title']) ?></h4><?php if ($st['text'] !== ''): ?><p><?= e($st['text']) ?></p><?php endif; ?></li><?php endforeach; ?></ol>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>
