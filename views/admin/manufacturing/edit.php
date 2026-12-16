<?php
use App\Http\Form;
use App\Services\Manufacturing;

$v = $row ?? [];
$base = '/admin/manufacturing/' . $type;
$text = static function (string $kind, mixed $value): string {
    if (!is_array($value)) {
        return (string) ($value ?? '');
    }
    if ($kind === 'steps') {
        return implode("\n", array_map(static fn ($s) => trim(($s['title'] ?? '') . (($s['text'] ?? '') !== '' ? ' | ' . $s['text'] : '')), $value));
    }
    return implode("\n", array_map('strval', $value));
};
?>
<?= App\Core\View::partial('admin/partials/page-head', ['heading' => $title,
    'crumbs' => [['Manufacturing', '/admin/manufacturing'], [$meta['label'], $base], [$row ? 'Edit' : 'New', null]]]) ?>
<?php if ($meta['verify']): ?>
<div class="alert <?= !empty($v['verified']) ? 'alert-success' : 'alert-warning' ?>">
    <?php if (!empty($v['verified'])): ?>
        Verified<?= !empty($v['verified_at']) ? ' on ' . e(substr((string) $v['verified_at'], 0, 10)) : '' ?>. <?= $canVerify ? '' : 'Changing the facts below sends it back for verification.' ?>
    <?php else: ?>
        Not verified yet. Check every figure, name and date against company records before it is verified — only verified records can be published.
    <?php endif; ?>
</div>
<?php endif; ?>
<form class="card" method="post" action="<?= $row ? $base . '/' . (int) $row['id'] : $base ?>"><div class="card-body stack">
    <?= csrf_field() ?>
    <?php foreach ($fields as $key => $def): [$kind, $label] = $def; $o = $def[2] ?? []; $help = ['help' => $o['help'] ?? null, 'required' => !empty($o['required'])]; $val = $v[$key] ?? ''; ?>
        <?php switch ($kind):
            case 'textarea': ?><?= Form::textarea($key, $label, $val, $help + ['rows' => ($o['max'] ?? 0) > 2000 ? 8 : 3]) ?><?php break;
            case 'list': case 'steps': ?><?= Form::textarea($key, $label, $text($kind, $val), $help + ['rows' => 6]) ?><?php break;
            case 'select': ?><?= Form::select($key, $label, $o['choices'], $val === '' ? array_key_first($o['choices']) : $val, $help) ?><?php break;
            case 'image': ?><?= Form::media($key, $label, $val, $help + ['kind' => $o['kind'] ?? 'IMAGE']) ?><?php break;
            case 'icon': ?><?= Form::iconPicker($key, $label, (string) $val) ?><?php break;
            case 'date': ?><?= Form::input($key, $label, $val, $help + ['type' => 'date']) ?><?php break;
            case 'int': case 'year': case 'month': case 'decimal': ?><?= Form::input($key, $label, $val === null ? '' : (string) $val, $help + ['inputmode' => $kind === 'decimal' ? 'decimal' : 'numeric']) ?><?php break;
            case 'url': ?><?= Form::input($key, $label, $val, $help + ['type' => 'url', 'placeholder' => 'https://']) ?><?php break;
            default: ?><?= Form::input($key, $label, $val, $help) ?>
        <?php endswitch; ?>
    <?php endforeach; ?>
    <div class="grid grid-2">
        <?= Form::select('status', 'Status', Manufacturing::STATUSES, $v['status'] ?? 'DRAFT', $meta['verify'] ? ['help' => 'Published needs a verified record.'] : []) ?>
        <?= Form::input('sort_order', 'Order', (string) ($v['sort_order'] ?? 0), ['inputmode' => 'numeric', 'help' => 'Lower numbers come first.']) ?>
    </div>
    <?php if ($meta['verify'] && $canVerify): ?>
        <?= Form::toggle('verified', 'Verified against company records', $v['verified'] ?? 0, ['help' => 'Confirms every fact above was checked. Your name and the date are recorded.']) ?>
    <?php endif; ?>
</div><div class="card-foot form-actions"><a class="btn btn-ghost" href="<?= e($base) ?>">Cancel</a><?php if ($canEdit): ?><button class="btn btn-primary" type="submit">Save</button><?php endif; ?></div></form>
