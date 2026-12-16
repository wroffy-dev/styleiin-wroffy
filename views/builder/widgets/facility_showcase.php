<?php
/** Facility showcase: published, verified facilities. @var array $s @var bool $editor */
use App\Cms\Icons;
use App\Cms\Ui;
use App\Services\Manufacturing;

$rows = Manufacturing::published('facilities', $s['items']);
if (!$rows) {
    if ($editor) {
        echo '<div class="bx-note">Facility showcase — no published, verified facilities yet (Admin → Manufacturing → Facilities).</div>';
    }
    return;
}
$cols = $s['layout'] === 'rows' ? 1 : max(1, min(3, (int) $s['columns']));
?>
<section class="mfg mfg-facilities layout-<?= e($s['layout']) ?>">
    <?= Manufacturing::head($s) ?>
    <div class="mfg-grid cols-<?= $cols ?>">
        <?php foreach ($rows as $i => $f):
            $area = Manufacturing::area($f['built_up_area'], (string) $f['area_unit']);
            $site = Manufacturing::area($f['site_area'], (string) $f['area_unit']);
            $place = implode(', ', array_filter([$f['city'], $f['state'], $f['country']])); ?>
            <article class="mfg-card mfg-facility">
                <?php if ($f['image_url']): ?><div class="mfg-media"><?= Ui::img((string) $f['image_url'], (string) ($f['image_alt'] ?: $f['name']), '', $i > 0) ?></div><?php endif; ?>
                <div class="mfg-body">
                    <h3><?= e($f['name']) ?></h3>
                    <?php if ($s['show_entity'] && $f['legal_entity']): ?><p class="mfg-entity"><?= e($f['legal_entity']) ?></p><?php endif; ?>
                    <?php if ($f['summary']): ?><p><?= nl2br(e($f['summary'])) ?></p><?php endif; ?>
                    <dl class="mfg-facts">
                        <?php if ($s['show_address'] && ($f['address'] || $place)): ?><div><dt><?= Icons::svg('map-pin', 'icon', 16) ?> Location</dt><dd><?= $f['address'] ? nl2br(e($f['address'])) . '<br>' : '' ?><?= e(trim($place . ($f['pincode'] ? ' ' . $f['pincode'] : ''))) ?></dd></div><?php endif; ?>
                        <?php if ($s['show_area'] && $site !== ''): ?><div><dt>Site area</dt><dd><?= e($site) ?></dd></div><?php endif; ?>
                        <?php if ($s['show_area'] && $area !== ''): ?><div><dt>Built-up area</dt><dd><?= e($area) ?></dd></div><?php endif; ?>
                        <?php if ($s['show_workforce'] && $f['workforce'] !== null): ?><div><dt>Workforce</dt><dd><?= e(number_format((int) $f['workforce'])) ?></dd></div><?php endif; ?>
                    </dl>
                    <?php if ($s['show_processes'] && $f['processes']): ?><ul class="mfg-chips" aria-label="Processes"><?php foreach ($f['processes'] as $p): ?><li><?= e($p) ?></li><?php endforeach; ?></ul><?php endif; ?>
                    <?php if ($s['show_map'] && $f['map_url']): ?><a class="mfg-link" href="<?= e($f['map_url']) ?>" target="_blank" rel="noopener">View on map <?= Icons::svg('external', 'icon', 14) ?></a><?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</section>
