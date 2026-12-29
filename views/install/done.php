<?php /** @var string $key @var bool $existing @var string $login_path @var string $url @var string $content */ ?>
<h1 class="auth-title">✓ <?= $existing ? 'Site reconnected' : 'Website installed' ?></h1>

<div class="alert alert-warning"><span><strong>Save your encryption key</strong> somewhere safe (a password manager). You need it only if you move the site to another server. It is also in Admin → Website settings → System.</span></div>
<?php if ($content === 'loaded'): ?>
<div class="alert alert-success"><span>The website's pages, photos, forms and menus are live. Units, partners and certificates are waiting as drafts: check them against company records and publish them in Admin → Manufacturing.</span></div>
<?php elseif ($content === 'failed'): ?>
<div class="alert alert-error"><span>The website is installed, but its content could not be loaded. Sign in and load it in Admin → Sites.</span></div>
<?php endif; ?>
<label class="field"><span class="label">Encryption key</span>
    <input class="input code" type="text" value="<?= e($key) ?>" readonly>
</label>

<dl class="dl small">
    <dt>Website</dt><dd><a href="<?= e($url) ?>/"><?= e($url) ?></a></dd>
    <dt>Admin sign-in</dt><dd><?= e($url . $login_path) ?></dd>
</dl>
<p class="muted small">Next: sign in with your email and password, then set up the cron job shown in Admin → Website settings → System. The same screen can also ask for an authenticator code at every sign-in.</p>
<a class="btn btn-primary btn-block" href="<?= e($login_path) ?>">Go to sign-in</a>
