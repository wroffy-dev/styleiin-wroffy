<?php
use App\Cms\Icons;
use App\Core\Auth;
use App\Http\Form;
use App\Services\Manufacturing;

$detail = static function (array $r) use ($type): string {
    return match ($type) {
        'facilities' => trim(implode(' · ', array_filter([$r['legal_entity'] ?? '', implode(', ', array_filter([$r['city'] ?? '', $r['state'] ?? '']))]))),
        'capabilities' => Manufacturing::LIFECYCLES[$r['lifecycle']] ?? '',
        'partners' => implode(' · ', array_filter([$r['country'] ?? '', $r['process_area'] ?? ''])),
        'certifications' => implode(' · ', array_filter([$r['holder_entity'] ?? '', $r['valid_until'] ? 'valid until ' . $r['valid_until'] : ''])),
        'milestones' => (string) $r['year'] . ($r['month'] ? '-' . str_pad((string) $r['month'], 2, '0', STR_PAD_LEFT) : ''),
        default => '',
    };
};
$canEdit = Auth::can('manufacturing.edit');
$today = date('Y-m-d');
?>
<?= App\Core\View::partial('admin/partials/page-head', ['heading' => $meta['label'], 'sub' => $meta['help'],
    'crumbs' => [['Manufacturing', '/admin/manufacturing'], [$meta['label'], null]],
    'actions' => $canEdit ? '<a class="btn btn-primary" href="/admin/manufacturing/' . e($type) . '/new">' . Icons::svg('plus', 'icon', 16) . ' New ' . e($meta['one']) . '</a>' : '']) ?>
<div class="card">
    <?php if (!$rows): ?><div class="empty"><?= Icons::svg($meta['icon'], 'icon', 32) ?><p>No <?= e(strtolower($meta['label'])) ?> yet.</p></div><?php else: ?>
    <div class="table-wrap"><table class="table"><thead><tr><th>Name</th><th>Details</th><th>Status</th><?php if ($meta['verify']): ?><th>Verified</th><?php endif; ?><th></th></tr></thead><tbody>
        <?php foreach ($rows as $r): ?><tr>
            <td><a class="row-title" href="/admin/manufacturing/<?= e($type) ?>/<?= (int) $r['id'] ?>"><?= e($r[$meta['title']]) ?></a><div class="small muted"><?= e($r['slug']) ?></div></td>
            <td class="small"><?= e($detail($r)) ?><?php if ($type === 'certifications' && $r['valid_until'] && $r['valid_until'] < $today): ?> <span class="badge FAILED">Expired</span><?php endif; ?></td>
            <td><?= Form::badge($r['status'], Manufacturing::STATUSES[$r['status']] ?? $r['status']) ?></td>
            <?php if ($meta['verify']): ?><td><?= (int) $r['verified'] ? Form::badge('ACTIVE', 'Verified') : Form::badge('DRAFT', 'Not verified') ?></td><?php endif; ?>
            <td class="actions"><?php if (Auth::can('manufacturing.delete')): ?><?= Form::action('/admin/manufacturing/' . $type . '/' . $r['id'] . '/delete', 'Delete', 'btn btn-danger-ghost btn-sm', 'Move this ' . $meta['one'] . ' to the recycle bin?') ?><?php endif; ?></td>
        </tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
</div>
