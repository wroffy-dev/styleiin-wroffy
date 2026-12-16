<?php
/**
 * Video hero. The video is not loaded by the page itself: site.js adds it
 * only when the visitor has not asked for reduced motion, so the poster is
 * the fallback for reduced motion, no JavaScript and slow connections.
 *
 * @var array $s @var bool $editor
 */
use App\Cms\Ui;
use App\Core\Sanitizer;

$video = Sanitizer::url((string) $s['video'], true);
if ($video !== '' && !preg_match('/\.(mp4|webm)(\?.*)?$/i', $video)) {
    $video = '';
}
$poster = (string) $s['poster'];
if ($video === '' && $poster === '' && trim((string) $s['title']) === '') {
    return;
}
$tag = $s['h1'] ? 'h1' : 'h2';
$overlay = max(0, min(90, (int) $s['overlay'])) / 100;
$type = preg_match('/\.webm(\?|$)/i', $video) ? 'video/webm' : 'video/mp4';
?>
<section class="mfg-hero align-<?= $s['align'] === 'center' ? 'center' : 'left' ?>">
    <div class="mfg-hero-media">
        <?= $poster !== '' ? Ui::img($poster, (string) $s['poster_alt'], 'mfg-hero-poster', false) : '' ?>
        <?php if ($video !== '' && !$editor): ?>
            <video class="mfg-hero-video" muted loop playsinline preload="none" aria-hidden="true" data-mfg-video="<?= e($video) ?>" data-type="<?= e($type) ?>"<?= $poster !== '' ? ' poster="' . e(Sanitizer::url($poster, true)) . '"' : '' ?>></video>
            <button class="mfg-hero-toggle" type="button" hidden data-mfg-video-toggle aria-label="Pause background video">Pause</button>
        <?php endif; ?>
        <span class="mfg-hero-shade" style="opacity:<?= e((string) $overlay) ?>"></span>
    </div>
    <div class="mfg-hero-body">
        <?php if ($s['eyebrow'] !== ''): ?><p class="eyebrow"><?= e($s['eyebrow']) ?></p><?php endif; ?>
        <?php if (trim((string) $s['title']) !== ''): ?><<?= $tag ?> class="mfg-hero-title"><?= nl2br(e($s['title'])) ?></<?= $tag ?>><?php endif; ?>
        <?php if ($s['text'] !== ''): ?><p class="mfg-hero-text"><?= nl2br(e($s['text'])) ?></p><?php endif; ?>
        <?php $btns = Ui::button((string) $s['button'], (string) $s['link'], 'primary', 'btn-lg') . Ui::button((string) $s['button2'], (string) $s['link2'], 'secondary', 'btn-lg'); ?>
        <?php if ($btns !== ''): ?><div class="btn-row"><?= $btns ?></div><?php endif; ?>
    </div>
</section>
