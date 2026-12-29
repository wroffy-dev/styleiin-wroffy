<?php
use App\Cms\Icons;
use App\Cms\Ui;
use App\Services\Forms;

$layout = $c['layout'];
$form = $layout === 'contentForm' ? Forms::bySlug($c['form_slug']) : null;
$hasImage = $layout === 'contentImage' && $c['image'] !== '';
$twoCol = $form || $hasImage;
$split = (int) $c['split'];
$isBg = $layout === 'backgroundImage' && $c['image'] !== '';
// Slideshow: the hero itself is the first slide. Without JavaScript only that one shows.
$slides = $hasImage ? array_values(array_filter((array) ($c['slides'] ?? []), static fn ($s) => (string) ($s['image'] ?? '') !== '')) : [];
$total = count($slides) + 1;
$clear = ($hasImage || $isBg) && ($c['look'] ?? '') === 'clear' ? ' hero-clear' : '';
$clear .= ($hasImage || $isBg) && in_array($c['photo_height'] ?? '', ['medium', 'low'], true) ? ' hero-' . $c['photo_height'] : '';
$whole = $hasImage ? (string) ($c['photo_fit'] ?? '') : '';
?>
<?php if ($slides): ?><div class="hero-slider" data-hero-slider data-autoplay="<?= (int) ($c['slide_seconds'] ?? 6) * 1000 ?>" role="group" aria-roledescription="carousel" aria-label="Highlights"><?php endif; ?>
<div class="hero<?= $slides ? ' hero-slide is-active' : '' ?><?= $isBg ? ' hero-bg' : '' ?><?= $clear ?><?= $whole === 'all' ? ' hero-whole' : '' ?><?= $twoCol ? ' hero-split' : '' ?><?= $hasImage && $c['image_side'] === 'left' ? ' image-left' : '' ?> align-<?= e($twoCol ? 'left' : $c['align']) ?>"<?= $twoCol ? ' style="--split:' . $split . '%"' : '' ?>>
    <?php if ($isBg): ?><div class="hero-bg-image"><?= Ui::img($c['image'], '', '', false) ?></div><?php endif; ?>
    <div class="container hero-inner">
        <div class="hero-content">
            <?php if ($c['eyebrow']): ?><p class="eyebrow"><?= e($c['eyebrow']) ?></p><?php endif; ?>
            <<?= $h ?> class="hero-title"<?= $c['heading_motion'] === 'words' ? ' data-reveal' : '' ?>><?= Ui::motionHeading((string) $c['heading'], $c['heading_motion'] === 'words', (string) $c['moving_word']) ?></<?= $h ?>>
            <?php if ($c['description']): ?><p class="hero-text"><?= nl2br(e($c['description'])) ?></p><?php endif; ?>
            <?php if ($c['bullets']): ?>
                <ul class="check-list">
                    <?php foreach ($c['bullets'] as $b): ?><li><?= Icons::svg('check-circle', 'icon', 20) ?><span><?= e($b) ?></span></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?= Ui::buttons($c) ?>
            <?php if ($c['badges']): ?>
                <ul class="badges">
                    <?php foreach ($c['badges'] as $badge): ?><?php if ($badge['label']): ?><li><?= Icons::svg($badge['icon'], 'icon', 16) ?><?= e($badge['label']) ?></li><?php endif; ?><?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <?php if ($hasImage): ?>
            <div class="hero-media"><?= Ui::img($c['image'], $c['image_alt'], 'rounded shadow', !$isFirst) ?></div>
        <?php elseif ($form): ?>
            <div class="hero-form card" id="form">
                <?php if ($c['form_heading']): ?><h2 class="form-heading"><?= e($c['form_heading']) ?></h2><?php endif; ?>
                <?php if ($c['form_description']): ?><p class="muted"><?= e($c['form_description']) ?></p><?php endif; ?>
                <?= App\Core\View::partial('site/partials/form', ['form' => $form, 'ctaLocation' => $c['cta_location'] ?: 'Hero']) ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php if ($slides): ?>
    <?php foreach ($slides as $i => $s): ?>
        <div class="hero hero-slide<?= $clear ?><?= $whole !== '' ? ' hero-whole' : '' ?> hero-split<?= $c['image_side'] === 'left' ? ' image-left' : '' ?> align-left" style="--split:<?= $split ?>%">
            <div class="container hero-inner">
                <div class="hero-content">
                    <?php if ((string) ($s['eyebrow'] ?? '') !== ''): ?><p class="eyebrow"><?= e($s['eyebrow']) ?></p><?php endif; ?>
                    <?php if ((string) ($s['heading'] ?? '') !== ''): ?><h2 class="hero-title"><?= e($s['heading']) ?></h2><?php endif; ?>
                    <?php if ((string) ($s['text'] ?? '') !== ''): ?><p class="hero-text"><?= nl2br(e($s['text'])) ?></p><?php endif; ?>
                    <?php if ((string) ($s['link_label'] ?? '') !== '' && (string) ($s['link_url'] ?? '') !== ''): ?>
                        <?= Ui::buttons(['primary_label' => $s['link_label'], 'primary_url' => $s['link_url'], 'secondary_label' => '', 'secondary_url' => '', 'heading' => (string) ($s['heading'] ?? '')]) ?>
                    <?php endif; ?>
                </div>
                <div class="hero-media"><?= Ui::img((string) $s['image'], (string) ($s['image_alt'] ?? ''), 'rounded shadow') ?></div>
            </div>
        </div>
    <?php endforeach; ?>
    <div class="hero-controls" hidden>
        <button type="button" class="hero-arrow" data-hero-step="-1" aria-label="Previous slide"><?= Icons::svg('arrow-left', 'icon', 20) ?></button>
        <div class="hero-dots">
            <?php for ($n = 0; $n < $total; $n++): ?><button type="button" data-hero-goto="<?= $n ?>" aria-label="Slide <?= $n + 1 ?> of <?= $total ?>"<?= $n === 0 ? ' aria-current="true"' : '' ?>><span></span></button><?php endfor; ?>
        </div>
        <button type="button" class="hero-arrow" data-hero-step="1" aria-label="Next slide"><?= Icons::svg('arrow-right', 'icon', 20) ?></button>
        <button type="button" class="hero-arrow hero-pause" data-hero-pause aria-label="Pause slideshow" aria-pressed="false" hidden></button>
    </div>
</div>
<?php endif; ?>
