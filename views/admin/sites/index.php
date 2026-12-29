<?php
use App\Cms\Icons;
use App\Core\Sites;
use App\Http\Form;
?>
<?= App\Core\View::partial('admin/partials/page-head', ['heading' => 'Sites', 'sub' => 'Every website this installation serves. Each has its own domain and its own database; staff, roles and sign-in are shared.', 'actions' => '<a class="btn btn-primary" href="/admin/sites/new">' . Icons::svg('plus', 'icon', 16) . ' Add a site</a>']) ?>
<div class="card"><div class="table-wrap"><table class="table">
    <thead><tr><th>Site</th><th>Address</th><th class="hide-sm">Other domains</th><th class="hide-sm">Database</th><th></th></tr></thead>
    <tbody><?php foreach ($sites as $s): ?>
        <tr>
            <td><a class="row-title" href="/admin/sites/<?= e($s['key']) ?>"><?= e(Sites::label($s)) ?></a><?= $s['primary'] ? ' <span class="badge blue">Primary · runs the admin</span>' : '' ?><div class="small muted"><?= e($s['key']) ?></div></td>
            <td><?php if ($s['url'] !== ''): ?><a href="<?= e($s['url']) ?>/" target="_blank" rel="noopener"><?= e($s['url']) ?></a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
            <td class="hide-sm small"><?= e(implode(', ', $s['hosts']) ?: '—') ?></td>
            <td class="hide-sm small muted"><?= e(($s['database']['database'] ?? '') ?: '—') ?></td>
            <td class="text-right"><a class="btn btn-ghost btn-sm" href="/admin/sites/<?= e($s['key']) ?>">Edit</a></td>
        </tr>
    <?php endforeach; ?></tbody>
</table></div></div>
<?php if ($content): $packages = App\Services\SitePackages::options('Choose…'); ?>
<div class="card"><div class="card-head"><h2>Website content in this version</h2></div>
<div class="card-body"><p class="small muted">The pages, photos, forms and menus that came with the code. Loading puts them live at once and replaces the pages with the same address, the menus, forms, logo and colours; changes made to those in the admin are lost. A database backup is taken first. Units, partners and certificates go back to drafts and stay hidden until they are checked and published in Manufacturing.</p></div>
<div class="table-wrap"><table class="table">
    <thead><tr><th>Site</th><th>Status</th><th>Content</th></tr></thead>
    <tbody><?php foreach ($sites as $s): $c = $content[$s['key']] ?? null; ?>
        <tr>
            <td><?= e(Sites::label($s)) ?></td>
            <?php if ($c === null): ?>
                <td colspan="2"><span class="badge red">Database not reachable</span></td>
            <?php else: ?>
                <td><?= ['none' => '<span class="badge gray">Not loaded here yet</span>', 'current' => '<span class="badge green">Up to date</span>', 'update' => '<span class="badge orange">New content available</span>'][$c['status']] ?><?php if ($c['loaded_at'] !== ''): ?><div class="small muted">Loaded <?= e($c['loaded_at']) ?></div><?php endif; ?></td>
                <td><form method="post" action="/admin/sites/<?= e($s['key']) ?>/content" class="row" data-confirm="Load this content into <?= e(Sites::label($s)) ?>? The live pages, menus and forms it holds are replaced at once. A database backup is taken first.">
                    <?= csrf_field() ?>
                    <select class="select" style="width:auto" name="package" required aria-label="Content for <?= e(Sites::label($s)) ?>"><?php foreach ($packages as $value => $label): ?><option value="<?= e((string) $value) ?>"<?= (string) $value === $c['package'] ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
                    <button class="btn btn-<?= $c['status'] === 'current' ? 'secondary' : 'primary' ?> btn-sm" type="submit">Load content</button>
                </form></td>
            <?php endif; ?>
        </tr>
    <?php endforeach; ?></tbody>
</table></div></div>
<?php endif; ?>
<?php if ($multi): ?>
<div class="card"><div class="card-body stack">
    <p class="small muted">Staff accounts, roles and site access are kept in the primary site's database and copied to the others automatically whenever they change. If a copy ever falls behind (for example after restoring a backup of another site), copy them again.</p>
    <div class="row"><?= Form::action('/admin/sites/sync', 'Copy staff to every site', 'btn btn-secondary') ?></div>
</div></div>
<?php endif; ?>
