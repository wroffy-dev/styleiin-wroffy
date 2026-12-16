<?php
/** @var array $report @var bool $replace */
$labels = ['created' => ['green', 'New draft'], 'published' => ['green', 'New, published'], 'replaced' => ['blue', 'Replaced, published'], 'draft' => ['orange', 'Builder draft'], 'skipped' => ['gray', 'Skipped']];
$counts = array_count_values(array_column($report['pages'], 'action'));
?>
<?= App\Core\View::partial('admin/partials/page-head', ['heading' => 'Site imported', 'sub' => !empty($replace)
    ? sprintf('Replaced the live site: %d new pages and %d replaced pages published, %d skipped · %d images · %d redirects.',
        $counts['published'] ?? 0, $counts['replaced'] ?? 0, $counts['skipped'] ?? 0, $report['media'], $report['redirects'])
    : sprintf('%d new pages, %d existing pages with a new draft, %d skipped · %d images · %d redirects.',
        $counts['created'] ?? 0, $counts['draft'] ?? 0, $counts['skipped'] ?? 0, $report['media'], $report['redirects'])]) ?>
<?php if ($report['warnings']): ?>
    <div class="card mb-2"><div class="card-head"><h2>Notes</h2></div><div class="card-body"><ul class="small">
        <?php foreach (array_slice($report['warnings'], 0, 100) as $w): ?><li><?= e($w) ?></li><?php endforeach; ?>
        <?php if (count($report['warnings']) > 100): ?><li>… and <?= count($report['warnings']) - 100 ?> more.</li><?php endif; ?>
    </ul></div></div>
<?php endif; ?>
<div class="card mb-2">
    <div class="card-head"><h2>Pages</h2></div>
    <table class="table">
        <thead><tr><th>Page</th><th>Address</th><th>Result</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($report['pages'] as $p): [$tone, $label] = $labels[$p['action']]; ?>
            <tr>
                <td><strong><?= e($p['title']) ?></strong><?php if ($p['note']): ?><br><span class="small muted"><?= e($p['note']) ?></span><?php endif; ?></td>
                <td class="small">/<?= e($p['slug']) ?></td>
                <td><span class="badge <?= $tone ?>"><?= $label ?></span></td>
                <td class="row" style="justify-content:flex-end;gap:.25rem">
                    <?php if ($p['id'] && $p['action'] !== 'skipped'): ?>
                        <a class="btn btn-primary btn-sm" href="/admin/builder/page/<?= (int) $p['id'] ?>">Open in builder</a>
                        <a class="btn btn-ghost btn-sm" href="/preview/page/<?= (int) $p['id'] ?>" target="_blank" rel="noopener">Preview</a>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php if (!empty($report['posts'])): ?>
    <div class="card mb-2">
        <div class="card-head"><h2>Blog articles</h2></div>
        <table class="table">
            <thead><tr><th>Article</th><th>Address</th><th>Result</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($report['posts'] as $p): [$tone, $label] = $labels[$p['action']]; ?>
                <tr>
                    <td><strong><?= e($p['title']) ?></strong><?php if ($p['note']): ?><br><span class="small muted"><?= e($p['note']) ?></span><?php endif; ?></td>
                    <td class="small"><?= e($report['blog_base'] ?? '/blog') ?>/<?= e($p['slug']) ?></td>
                    <td><span class="badge <?= $tone ?>"><?= $label ?></span></td>
                    <td class="row" style="justify-content:flex-end;gap:.25rem">
                        <?php if ($p['id'] && $p['action'] !== 'skipped'): ?><a class="btn btn-primary btn-sm" href="/admin/blog/<?= (int) $p['id'] ?>">Edit</a><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<?php if (!empty($report['manufacturing'])): ?>
    <div class="card mb-2">
        <div class="card-head"><h2>Manufacturing records</h2><a class="btn btn-ghost btn-sm" href="/admin/manufacturing">Open Manufacturing</a></div>
        <div class="card-body small"><p class="muted">Imported records are drafts and not verified. Someone with permission to verify must check each one against company records before it can be published.</p></div>
        <table class="table">
            <thead><tr><th>Record</th><th>Type</th><th>Result</th></tr></thead>
            <tbody>
            <?php foreach ($report['manufacturing'] as $r): ?>
                <tr>
                    <td><strong><?= e($r['title']) ?></strong></td>
                    <td class="small"><?= e(App\Services\Manufacturing::TYPES[$r['type']]['label'] ?? $r['type']) ?></td>
                    <td><span class="badge <?= ['created' => 'green', 'replaced' => 'blue'][$r['action']] ?? 'gray' ?>"><?= e(['created' => 'New draft', 'replaced' => 'Replaced, needs verifying'][$r['action']] ?? 'Already existed, kept') ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<?php if (!empty($report['images'])): ?>
    <details class="card mb-2">
        <summary class="card-head"><h2>Image addresses (<?= count($report['images']) ?>)</h2></summary>
        <table class="table">
            <thead><tr><th>In the package</th><th>Address on this site</th></tr></thead>
            <tbody>
            <?php foreach ($report['images'] as $img): ?>
                <tr><td class="small"><?= e($img['path']) ?></td><td class="small"><a href="<?= e($img['url']) ?>" target="_blank" rel="noopener"><?= e($img['url']) ?></a><?= $img['reused'] ? ' <span class="muted">(already here, reused)</span>' : '' ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </details>
<?php endif; ?>
<div class="grid grid-3">
    <div class="card"><div class="card-head"><h2>Templates</h2></div><div class="card-body small">
        <?php if (!$report['templates']): ?><p class="muted">None.</p><?php endif; ?>
        <?php foreach ($report['templates'] as $t): ?><p><a href="/admin/builder/template/<?= (int) $t['id'] ?>"><?= e($t['name']) ?></a> <span class="muted">(<?= e($t['kind']) ?><?= ($t['action'] ?? '') === 'replaced' ? ', replaced' : '' ?><?= !empty($t['active']) ? ', now active' : '' ?>)</span></p><?php endforeach; ?>
        <?php if ($report['templates'] && empty($replace)): ?><p><a href="/admin/builder/templates">Make them active in Builder templates →</a></p><?php endif; ?>
    </div></div>
    <div class="card"><div class="card-head"><h2>Forms</h2></div><div class="card-body small">
        <?php if (!$report['forms']): ?><p class="muted">None.</p><?php endif; ?>
        <?php foreach ($report['forms'] as $f): ?><p><?= e($f['name']) ?> <span class="muted">(<?= ['created' => 'created', 'replaced' => 'replaced'][$f['action']] ?? 'already existed, kept' ?>)</span></p><?php endforeach; ?>
    </div></div>
    <div class="card"><div class="card-head"><h2>Menus</h2></div><div class="card-body small">
        <?php if (!$report['menus']): ?><p class="muted">Not changed.</p><?php else: ?><p>Replaced: <?= e(implode(', ', $report['menus'])) ?>. <a href="/admin/navigation">Review in Navigation →</a></p><?php endif; ?>
    </div></div>
</div>
