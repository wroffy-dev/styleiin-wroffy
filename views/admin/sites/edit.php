<?php
use App\Core\Sites;
use App\Http\Form;

$s = $site ?? null;
$primary = (bool) ($s['primary'] ?? false);
$db = $s['database'] ?? [];
?>
<?= App\Core\View::partial('admin/partials/page-head', ['heading' => $s ? Sites::label($s) : 'Add a site', 'crumbs' => [['Sites', '/admin/sites'], [$s ? 'Edit' : 'New', null]], 'sub' => $s ? $s['url'] : 'A new website on its own domain, with its own empty database.']) ?>
<form class="card" method="post" action="<?= $s ? '/admin/sites/' . e($s['key']) : '/admin/sites' ?>"><div class="card-body stack">
    <?= csrf_field() ?>
    <div class="grid grid-2">
        <?php if (!$s): ?>
            <?= Form::input('key', 'Key', '', ['required' => true, 'help' => 'A short internal name such as india or shypl. It cannot be changed later.', 'maxlength' => 31]) ?>
        <?php endif; ?>
        <?= Form::input('name', 'Site name', $s['name'] ?? '', ['required' => true, 'help' => 'Shown in the admin site switcher.']) ?>
        <?php if ($primary): ?>
            <div class="field"><span class="label">Address</span><p><?= e($s['url']) ?></p><p class="help">The primary site's address is changed in Website settings → System.</p></div>
        <?php else: ?>
            <?= Form::input('url', 'Address', $s['url'] ?? '', ['required' => true, 'type' => 'url', 'placeholder' => 'https://www.example.com', 'help' => 'The canonical address. Its www / non-www twin is accepted and redirected automatically.']) ?>
        <?php endif; ?>
    </div>
    <?php if (!$s): ?>
        <?php if (App\Services\SitePackages::names()): ?>
            <?= Form::select('content', 'Website content', App\Services\SitePackages::options('Start empty'), '', ['help' => 'The websites that come with this code. Choose one and its pages, photos, forms, menus and theme are live as soon as the site is added. This can take a minute.']) ?>
        <?php endif; ?>
        <?= Form::select('theme', 'Theme', App\Services\Themes::options(), 'default', ['help' => 'The new site starts as a corporate website: one market, no sample content, no invented contact details, sales CRM and city pages off. Theme, modules and brand can all be changed later in its Website settings.']) ?>
    <?php endif; ?>
    <?= Form::textarea('hosts', 'Other domains (optional)', implode("\n", $s['hosts'] ?? []), ['rows' => 3, 'help' => 'One host name per line, such as staging.example.com. Requests for these names are served this site.']) ?>
    <?php if (!$primary): ?>
        <hr><h3>Database</h3>
        <p class="help"><?= $s ? 'Change these only if the site\'s database was moved. The new details must point at the same site\'s data.' : 'Create a new, empty MySQL / MariaDB database and user for this site in your hosting panel and enter them here. Every site needs its own database.' ?></p>
        <div class="grid grid-2">
            <?= Form::input('db_host', 'Database host', $db['host'] ?? 'localhost', ['required' => true]) ?>
            <?= Form::input('db_port', 'Port', (string) ($db['port'] ?? 3306), ['type' => 'number']) ?>
            <?= Form::input('db_name', 'Database name', $db['database'] ?? '', ['required' => true]) ?>
            <?= Form::input('db_user', 'Database user', $db['username'] ?? '', ['required' => true, 'autocomplete' => 'off']) ?>
            <?= Form::input('db_pass', 'Database password', '', ['type' => 'password', 'autocomplete' => 'new-password', 'help' => $s ? 'Leave blank to keep the current password.' : '']) ?>
        </div>
    <?php endif; ?>
</div>
<div class="card-foot form-actions"><a class="btn btn-ghost" href="/admin/sites">Cancel</a><button class="btn btn-primary" type="submit"><?= $s ? 'Save' : 'Add site' ?></button></div>
</form>
<?php if ($s && !$primary): ?>
<div class="card"><div class="card-head"><h2>Remove</h2></div><div class="card-body stack">
    <p>Removing takes the site out of this installation: its domain stops answering and staff can no longer switch to it. The database and uploaded files are <strong>not</strong> deleted, so the site can be added back later with the same database.</p>
    <div class="row"><?= Form::action('/admin/sites/' . e($s['key']) . '/delete', 'Remove site', 'btn btn-danger-ghost', 'Remove ' . Sites::label($s) . ' from this installation? Its database and files are kept.') ?></div>
</div></div>
<?php endif; ?>
