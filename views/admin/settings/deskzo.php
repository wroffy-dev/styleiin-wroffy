<?php
use App\Cms\Icons;
use App\Http\Form;

/** @var array $s @var array $counts @var bool $needsUpdate */
$errs = errors();
?>
<?= App\Core\View::partial('admin/partials/page-head', [
    'heading' => 'Deskzo CRM',
    'sub' => 'Send every website enquiry to Deskzo through its Lead Capture API.',
    'crumbs' => [['Website settings', '/admin/settings'], ['Deskzo CRM', null]],
]) ?>

<?php if ($needsUpdate): ?>
    <div class="alert alert-warning"><span>The database needs an update before Deskzo can be used. Go to <a href="/admin/settings#system">Website settings → System</a> and click <strong>Apply updates</strong>.</span></div>
<?php elseif (!$s['is_enabled']): ?>
    <div class="alert alert-info"><span><strong>Deskzo is switched off.</strong> Website leads are not sent to Deskzo until you turn it on below.</span></div>
<?php endif; ?>

<div class="stack" style="max-width:760px">
    <form class="card" method="post" action="/admin/settings/deskzo" data-guard autocomplete="off">
        <?= csrf_field() ?>
        <div class="card-head" style="display:block">
            <h2>Lead Capture API</h2>
            <p class="small muted" style="margin:.25rem 0 0">Leads are sent from this server only. The Secret is encrypted and never shown again.</p>
        </div>
        <div class="card-body stack">
            <?= Form::input('base_url', 'Deskzo address', $s['base_url'], [
                'placeholder' => 'https://crm.example.com', 'maxlength' => 300, 'autocomplete' => 'off', 'spellcheck' => 'false',
                'help' => 'Your Deskzo web address, e.g. https://crm.example.com. Leads go to /api/v1/leads on it.',
            ]) ?>
            <div class="grid grid-2">
                <?= Form::input('key_id', 'Key ID', $s['key_id'], ['maxlength' => 200, 'autocomplete' => 'off', 'spellcheck' => 'false']) ?>
                <?= Form::input('secret', 'Secret', '', [
                    'type' => 'password', 'maxlength' => 500, 'autocomplete' => 'new-password',
                    'placeholder' => $s['has_secret'] ? '••••••••' : '',
                    'help' => $s['has_secret'] ? 'A Secret is stored. Leave blank to keep it.' : 'Shown once in Deskzo when the key is created.',
                ]) ?>
            </div>
            <div class="card" style="padding:.9rem 1rem;margin:0;box-shadow:none">
                <?= Form::toggle('is_enabled', 'Send website leads to Deskzo', $s['is_enabled'], [
                    'help' => 'Every enquiry form that creates a lead is sent as soon as it is submitted.',
                ]) ?>
                <?php if (!empty($errs['is_enabled'])): ?><span class="error-text"><?= e($errs['is_enabled']) ?></span><?php endif; ?>
            </div>
            <?php if ($s['last_test_at'] !== ''): ?>
                <p class="small" style="margin:0;color:var(<?= $s['last_test_ok'] ? '--success' : '--danger' ?>)">
                    Last test <?= e(format_datetime($s['last_test_at'])) ?>: <?= e($s['last_test_message']) ?>
                </p>
            <?php endif; ?>
        </div>
        <div class="card-foot form-actions">
            <button class="btn btn-secondary" type="submit" formaction="/admin/settings/deskzo/test" formnovalidate><?= Icons::svg('zap', 'icon', 16) ?> Test connection</button>
            <button class="btn btn-primary" type="submit">Save Deskzo settings</button>
        </div>
    </form>

    <div class="card">
        <div class="card-head" style="display:block">
            <h2>Delivery</h2>
            <p class="small muted" style="margin:.25rem 0 0">What happened to leads sent to Deskzo.</p>
        </div>
        <div class="card-body stack">
            <div class="grid grid-3">
                <?php foreach (['SENT' => ['Sent', 'green', 'check-circle'], 'FAILED' => ['Failed', 'orange', 'alert'], 'PENDING' => ['Sending', '', 'refresh']] as $k => [$label, $tone, $icon]): ?>
                    <div class="card stat" style="margin:0;box-shadow:none">
                        <div class="stat-icon <?= $tone ?>"><?= Icons::svg($icon) ?></div>
                        <div><div class="stat-label"><?= $label ?></div><div class="stat-value"><?= number_format($counts[$k] ?? 0) ?></div></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="small muted" style="margin:0">A lead that fails because Deskzo is busy or unreachable is retried automatically. Each lead shows its Deskzo status and error on its page in <a href="/admin/leads">Leads</a>.</p>
            <form method="post" action="/admin/settings/deskzo/resend" data-confirm="Resend up to 25 failed leads to Deskzo now? This takes up to about 30 seconds.">
                <?= csrf_field() ?>
                <button class="btn btn-secondary" type="submit"<?= ($counts['FAILED'] ?? 0) === 0 || !$s['is_enabled'] ? ' disabled' : '' ?>><?= Icons::svg('refresh', 'icon', 16) ?> Resend failed leads</button>
            </form>
        </div>
    </div>
</div>
