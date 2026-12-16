<?php
use App\Cms\Icons;
use App\Core\Auth;
use App\Services\Manufacturing;
?>
<?= App\Core\View::partial('admin/partials/page-head', ['heading' => 'Manufacturing', 'sub' => 'Facilities, capabilities, partners, certifications and the company timeline. Only published, verified records appear on the website.']) ?>
<div class="grid grid-3 mfg-overview">
    <?php foreach (Manufacturing::TYPES as $type => $m): $c = $counts[$type]; ?>
    <a class="card mfg-card" href="/admin/manufacturing/<?= e($type) ?>"><div class="card-body stack-sm">
        <div class="row"><?= Icons::svg($m['icon'], 'icon', 20) ?><strong><?= e($m['label']) ?></strong></div>
        <p class="small muted"><?= e($m['help']) ?></p>
        <div class="small"><?= $c['total'] ?> total · <?= $c['published'] ?> published<?php if ($m['verify'] && $c['unverified']): ?> · <span class="badge SCHEDULED"><?= $c['unverified'] ?> to verify</span><?php endif; ?></div>
    </div></a>
    <?php endforeach; ?>
</div>
<?php if (!Auth::can('manufacturing.verify')): ?><p class="small muted">You can prepare records; someone with permission to verify checks them before they can be published.</p><?php endif; ?>
