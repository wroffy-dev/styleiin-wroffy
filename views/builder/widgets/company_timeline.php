<?php
/** Company timeline: published, verified milestones. @var array $s @var bool $editor */
use App\Cms\Ui;
use App\Services\Manufacturing;

$rows = Manufacturing::published('milestones', $s['items']);
if (!$rows) {
    if ($editor) {
        echo '<div class="bx-note">Company timeline — no published, verified milestones yet.</div>';
    }
    return;
}
if (!$s['items']) {
    usort($rows, static fn ($a, $b) => [(int) $a['year'], (int) $a['month'], (int) $a['sort_order']] <=> [(int) $b['year'], (int) $b['month'], (int) $b['sort_order']]);
    if ($s['order'] === 'desc') {
        $rows = array_reverse($rows);
    }
}
?>
<?php $scroll = !empty($s['scroll_highlight']); $head = Manufacturing::head($s); ?>
<section class="mfg mfg-timeline is-<?= $s['layout'] === 'line' ? 'line' : 'alternate' ?><?= $scroll ? ' is-scroll' : '' ?><?= $head !== '' ? ' has-head' : '' ?>"<?= $scroll && !$editor ? ' data-mfg-scroll' : '' ?>>
    <?= $head ?>
    <ol class="mfg-milestones">
        <?php foreach ($rows as $i => $r):
            $when = $r['month'] ? date('F', mktime(0, 0, 0, (int) $r['month'], 1)) . ' ' . $r['year'] : (string) $r['year']; ?>
            <li class="mfg-milestone">
                <time class="mfg-year" datetime="<?= e($r['year'] . ($r['month'] ? '-' . str_pad((string) $r['month'], 2, '0', STR_PAD_LEFT) : '')) ?>"><?= e($when) ?></time>
                <div class="mfg-card"><div class="mfg-body">
                    <h3><?= e($r['title']) ?></h3>
                    <?php if ($r['description']): ?><p><?= nl2br(e($r['description'])) ?></p><?php endif; ?>
                    <?php if ($r['image_url']): ?><?= Ui::img((string) $r['image_url'], (string) ($r['image_alt'] ?: $r['title']), 'mfg-milestone-img', $i > 1) ?><?php endif; ?>
                </div></div>
            </li>
        <?php endforeach; ?>
    </ol>
</section>
