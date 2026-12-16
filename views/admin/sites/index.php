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
<?php if ($multi): ?>
<div class="card"><div class="card-body stack">
    <p class="small muted">Staff accounts, roles and site access are kept in the primary site's database and copied to the others automatically whenever they change. If a copy ever falls behind (for example after restoring a backup of another site), copy them again.</p>
    <div class="row"><?= Form::action('/admin/sites/sync', 'Copy staff to every site', 'btn btn-secondary') ?></div>
</div></div>
<?php endif; ?>
