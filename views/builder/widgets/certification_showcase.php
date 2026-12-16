<?php
/** Certifications: published, verified and unexpired only. @var array $s @var bool $editor */
use App\Cms\Icons;
use App\Cms\Ui;
use App\Services\Manufacturing;

$rows = Manufacturing::published('certifications', $s['items']);
if (!$rows) {
    if ($editor) {
        echo '<div class="bx-note">Certifications — no published, verified, current certificates yet.</div>';
    }
    return;
}
$date = static fn (?string $d) => $d ? date('M Y', strtotime($d) ?: time()) : '';
?>
<section class="mfg mfg-certs">
    <?= Manufacturing::head($s) ?>
    <ul class="mfg-grid cols-<?= max(1, min(4, (int) $s['columns'])) ?>">
        <?php foreach ($rows as $c): ?>
            <li class="mfg-card mfg-cert"><div class="mfg-body">
                <?= $c['image_url'] ? '<div class="mfg-cert-mark">' . Ui::img((string) $c['image_url'], (string) $c['name']) . '</div>' : Icons::svg('award', 'icon mfg-cert-icon', 28) ?>
                <h3><?= e($c['name']) ?></h3>
                <dl class="mfg-facts">
                    <?php if ($s['show_holder']): ?><div><dt>Held by</dt><dd><?= e($c['holder_entity']) ?></dd></div><?php endif; ?>
                    <?php if ($s['show_body'] && $c['issuing_body']): ?><div><dt>Issued by</dt><dd><?= e($c['issuing_body']) ?></dd></div><?php endif; ?>
                    <?php if ($s['show_validity'] && $c['valid_until']): ?><div><dt>Valid until</dt><dd><time datetime="<?= e($c['valid_until']) ?>"><?= e($date($c['valid_until'])) ?></time></dd></div><?php endif; ?>
                    <?php if ($s['show_number'] && $c['certificate_no']): ?><div><dt>Certificate no.</dt><dd><?= e($c['certificate_no']) ?></dd></div><?php endif; ?>
                </dl>
                <?php if ($s['show_scope'] && $c['scope']): ?><p class="mfg-scope"><?= nl2br(e($c['scope'])) ?></p><?php endif; ?>
                <?php if ($s['show_document'] && !empty($c['document_url'])): ?><a class="mfg-link" href="<?= e($c['document_url']) ?>" target="_blank" rel="noopener">View certificate<span class="sr-only"> — <?= e($c['name']) ?></span></a><?php endif; ?>
            </div></li>
        <?php endforeach; ?>
    </ul>
</section>
