<?php
use App\Cms\Icons;
use App\Cms\Ui;

$enquire = static fn (array $item): string => Ui::enquiryButton((string) ($c['enquiry_label'] ?? ''), (string) ($c['enquiry_form'] ?? ''), (string) $item['title'], 'btn-secondary btn-sm feature-enquire');
?>
<div class="container">
    <?= Ui::head($c, $h, $c['align']) ?>
    <?php if ($c['style'] === 'spotlight' && $c['items']): $sid = 'spot-' . bin2hex(random_bytes(3)); ?>
        <?php /* Without JavaScript (and on small screens) every item shows; site.js turns the titles into buttons that show one item at a time. */ ?>
        <div class="spotlight" data-spotlight style="--n:<?= count($c['items']) ?>">
            <?php foreach ($c['items'] as $i => $item): ?>
                <h3 class="spot-title" id="<?= $sid ?>-t<?= $i ?>"><span><?= e($item['title']) ?></span></h3>
                <div class="spot-body" id="<?= $sid ?>-p<?= $i ?>">
                    <?php if ($item['icon']): ?><span class="feature-icon"><?= Icons::svg($item['icon'], 'icon', 24) ?></span><?php endif; ?>
                    <?php if ($item['text']): ?><p><?= nl2br(e($item['text'])) ?></p><?php endif; ?>
                    <?php if ($item['link_label'] && $item['link_url']): ?><a class="text-link" href="<?= e(Ui::href($item['link_url'])) ?>"><?= e($item['link_label']) ?> <?= Icons::svg('arrow-right', 'icon', 14) ?></a><?php endif; ?>
                    <?= $enquire($item) ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php elseif ($c['style'] === 'accordion' && $c['items']): $aid = 'acc-' . bin2hex(random_bytes(3)); ?>
        <?php /* Without JavaScript every item shows; site.js turns the titles into buttons that open one item at a time. */ ?>
        <div class="accordion-list" data-accordion>
            <?php foreach ($c['items'] as $i => $item): ?>
                <div class="acc-item">
                    <h3 class="acc-title" id="<?= $aid ?>-t<?= $i ?>"><span class="acc-num" aria-hidden="true"><?= sprintf('%02d', $i + 1) ?></span><span class="acc-label"><?= e($item['title']) ?></span></h3>
                    <div class="acc-panel" id="<?= $aid ?>-p<?= $i ?>" role="region" aria-labelledby="<?= $aid ?>-t<?= $i ?>"><div class="acc-inner">
                        <?php if ($item['icon']): ?><span class="feature-icon"><?= Icons::svg($item['icon'], 'icon', 24) ?></span><?php endif; ?>
                        <?php if ($item['text']): ?><p><?= nl2br(e($item['text'])) ?></p><?php endif; ?>
                        <?php if ($item['link_label'] && $item['link_url']): ?><a class="text-link" href="<?= e(Ui::href($item['link_url'])) ?>"><?= e($item['link_label']) ?> <?= Icons::svg('arrow-right', 'icon', 14) ?></a><?php endif; ?>
                        <?= $enquire($item) ?>
                    </div></div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php elseif ($c['style'] === 'media'): $anyPhoto = array_filter($c['items'], fn ($it) => (string) ($it['image'] ?? '') !== ''); ?>
    <?php /* Each card opens with its photo, or with its icon large on a tinted panel, so a row reads evenly. */ ?>
    <div class="grid cols-<?= (int) $c['columns'] ?> features style-media<?= ($c['media_fit'] ?? '') === 'cover' ? ' fit-cover' : '' ?><?= $anyPhoto ? '' : ' no-photos' ?>">
        <?php foreach ($c['items'] as $item): $photo = (string) ($item['image'] ?? ''); ?>
            <article class="feature">
                <div class="feature-media<?= $photo === '' ? ' is-icon' : '' ?>">
                    <?php if ($photo !== ''): ?><?= Ui::img($photo, (string) ($item['image_alt'] ?? '')) ?><?php else: ?><span aria-hidden="true"><?= Icons::svg($item['icon'] ?: 'grid', 'icon', 44) ?></span><?php endif; ?>
                </div>
                <div class="feature-body">
                    <h3><?= e($item['title']) ?></h3>
                    <?php if ($item['text']): ?><p><?= nl2br(e($item['text'])) ?></p><?php endif; ?>
                    <?php if ($item['link_label'] && $item['link_url']): ?><a class="text-link stretched" href="<?= e(Ui::href($item['link_url'])) ?>"><?= e($item['link_label']) ?> <?= Icons::svg('arrow-right', 'icon', 14) ?></a><?php endif; ?>
                    <?= $enquire($item) ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="grid cols-<?= (int) $c['columns'] ?> features style-<?= e($c['style']) ?>">
        <?php foreach ($c['items'] as $item): ?>
            <article class="feature">
                <?php if ($item['icon']): ?><span class="feature-icon"><?= Icons::svg($item['icon'], 'icon', 24) ?></span><?php endif; ?>
                <h3><?= e($item['title']) ?></h3>
                <?php if ($item['text']): ?><p><?= nl2br(e($item['text'])) ?></p><?php endif; ?>
                <?php if ($item['link_label'] && $item['link_url']): ?><a class="text-link" href="<?= e(Ui::href($item['link_url'])) ?>"><?= e($item['link_label']) ?> <?= Icons::svg('arrow-right', 'icon', 14) ?></a><?php endif; ?>
                <?= $enquire($item) ?>
            </article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($c['more_label'] !== '' && $c['more_url'] !== ''): ?>
        <p class="grid-more"><a class="text-link" href="<?= e(Ui::href($c['more_url'])) ?>"><?= e($c['more_label']) ?> <?= Icons::svg('arrow-right', 'icon', 14) ?></a></p>
    <?php endif; ?>
</div>
