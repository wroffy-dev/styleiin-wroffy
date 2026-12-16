<?php
use App\Cms\Icons;
use App\Core\View;
use App\Services\Forms;

$form = Forms::bySlug($c['form_slug']);
if (!$form) {
    return;
}
$layout = $c['layout'];
// Contact details get matching icons rather than ticks, which would read as "confirmed".
$bulletIcon = static function (string $line) use ($c): string {
    if ($c['bullet_style'] === 'none') {
        return '';
    }
    if ($c['bullet_style'] !== 'contact') {
        return Icons::svg('check-circle', 'icon', 20);
    }
    $name = match (true) {
        (bool) preg_match('/^\s*(phone|tel|mobile|call)\b/i', $line) => 'phone',
        (bool) preg_match('/^\s*e-?mail\b/i', $line) => 'mail',
        (bool) preg_match('/^\s*whatsapp\b/i', $line) => 'message',
        default => 'map-pin',
    };
    return Icons::svg($name, 'icon', 20);
};
?>
<div class="container form-block layout-<?= e($layout) ?>" id="form">
    <?php if ($c['heading'] || $c['text'] || $c['bullets']): ?>
        <div class="form-block-text">
            <?php if ($c['eyebrow']): ?><p class="eyebrow"><?= e($c['eyebrow']) ?></p><?php endif; ?>
            <?php if ($c['heading']): ?><<?= $h ?> class="section-title"><?= e($c['heading']) ?></<?= $h ?>><?php endif; ?>
            <?php if ($c['text']): ?><p class="section-intro"><?= nl2br(e($c['text'])) ?></p><?php endif; ?>
            <?php if ($c['bullets']): ?><ul class="check-list"><?php foreach ($c['bullets'] as $b): ?><li><?= $bulletIcon($b) ?><span><?= e($b) ?></span></li><?php endforeach; ?></ul><?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="form-block-form card">
        <?= View::partial('site/partials/form', ['form' => $form, 'ctaLocation' => $c['cta_location'] ?: 'Form section']) ?>
    </div>
</div>
