<?php
use App\Core\View;
use App\Services\BrandStyle;
use App\Services\Seo;
use App\Services\Tracking;

$seo ??= Seo::meta(['title' => $title ?? '']);
$graph ??= [];
$showHeader = !isset($page) || (int) ($page['show_header'] ?? 1) === 1;
$showFooter = !isset($page) || (int) ($page['show_footer'] ?? 1) === 1;
$lang = substr((string) ($country['locale'] ?? 'en'), 0, 2);
// Inside the builder's canvas: no tracking or popups.
$canvas = !empty($builderCanvas);
?><!doctype html>
<html lang="<?= e($country['locale'] ?? 'en') ?>" data-site-theme="<?= e(App\Services\Themes::current()) ?>"<?= !$canvas && App\Services\Settings::get('website', 'smooth_scroll') ? ' data-smooth-scroll' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= $canvas ? '' : Tracking::headTop($tracking) ?>
    <title><?= e($seo['title']) ?></title>
    <meta name="description" content="<?= e($seo['description']) ?>">
    <meta name="robots" content="<?= e($seo['robots']) ?>">
    <?php if ($seo['canonical']): ?><link rel="canonical" href="<?= e($seo['canonical']) ?>"><?php endif; ?>
    <?php foreach ($seo['alternates'] as $hreflang => $href): ?><link rel="alternate" hreflang="<?= e($hreflang) ?>" href="<?= e($href) ?>"><?php endforeach; ?>
    <meta property="og:type" content="<?= e($seo['og_type']) ?>">
    <meta property="og:title" content="<?= e($seo['og_title']) ?>">
    <meta property="og:description" content="<?= e($seo['og_description']) ?>">
    <meta property="og:site_name" content="<?= e($site['site_name']) ?>">
    <meta property="og:locale" content="<?= e($seo['locale']) ?>">
    <?php if ($seo['canonical']): ?><meta property="og:url" content="<?= e($seo['canonical']) ?>"><?php endif; ?>
    <?php if ($seo['image']): ?><meta property="og:image" content="<?= e($seo['image']) ?>"><?php endif; ?>
    <?php if ($seo['image'] && ($seo['image_alt'] ?? '') !== ''): ?><meta property="og:image:alt" content="<?= e($seo['image_alt']) ?>"><?php endif; ?>
    <?php $twImage = $seo['twitter_image'] ?? $seo['image']; ?>
    <meta name="twitter:card" content="<?= $twImage ? 'summary_large_image' : 'summary' ?>">
    <?php if ($seo['twitter_handle']): ?><meta name="twitter:site" content="<?= e('@' . ltrim($seo['twitter_handle'], '@')) ?>"><?php endif; ?>
    <meta name="twitter:title" content="<?= e($seo['twitter_title'] ?? $seo['og_title']) ?>">
    <meta name="twitter:description" content="<?= e($seo['twitter_description'] ?? $seo['og_description']) ?>">
    <?php if ($twImage): ?><meta name="twitter:image" content="<?= e($twImage) ?>"><?php if (($seo['twitter_image_alt'] ?? '') !== ''): ?><meta name="twitter:image:alt" content="<?= e($seo['twitter_image_alt']) ?>"><?php endif; ?><?php endif; ?>
    <?php if ($seo['published']): ?><meta property="article:published_time" content="<?= e(date('c', strtotime((string) $seo['published']))) ?>"><?php endif; ?>
    <?php if ($seo['modified']): ?><meta property="article:modified_time" content="<?= e(date('c', strtotime((string) $seo['modified']))) ?>"><?php endif; ?>
    <?php if ($seo['google']): ?><meta name="google-site-verification" content="<?= e($seo['google']) ?>"><?php endif; ?>
    <?php if ($seo['bing']): ?><meta name="msvalidate.01" content="<?= e($seo['bing']) ?>"><?php endif; ?>
    <?php if ($site['favicon_url']): ?><link rel="icon" href="<?= e($site['favicon_url']) ?>"><?php endif; ?>
    <?= BrandStyle::fontLinks($site) ?>
    <link rel="stylesheet" href="<?= e(asset('css/site.css')) ?>">
    <?php if ($themeCss = App\Services\Themes::stylesheet()): ?><link rel="stylesheet" href="<?= e(asset($themeCss)) ?>"><?php endif; ?>
    <?php foreach (App\Services\Themes::styles() as $themeStyle): ?><link rel="stylesheet" href="<?= e(asset($themeStyle)) ?>"><?php endforeach; ?>
    <?php if (!$canvas && App\Services\Themes::scripts()): ?><script nonce="<?= e(nonce()) ?>">/* the theme animates content in: hide it only when that will run (reduced motion: never) */ if (!matchMedia('(prefers-reduced-motion: reduce)').matches) document.documentElement.classList.add('has-motion');</script><?php endif; ?>
    <style nonce="<?= e(nonce()) ?>"><?= BrandStyle::css($site) ?></style>
    <?php foreach (Seo::siteGraph() as $item): ?><?= Seo::jsonLd($item) ?><?php endforeach; ?>
    <?php foreach ($graph as $item): ?><?= Seo::jsonLd($item) ?><?php endforeach; ?>
    <?php if ($canvas): ?><link rel="stylesheet" href="<?= e(asset('css/builder-canvas.css')) ?>"><?php else: ?><?= Tracking::head($tracking) ?><?php endif; ?>
</head>
<body class="site">
<?= $canvas ? '' : Tracking::bodyStart($tracking) ?>
<a class="skip-link" href="#content">Skip to content</a>
<?php if ($showHeader): ?><?= App\Builder\Chrome::header($page ?? null) ?? View::partial('site/partials/header') ?><?php endif; ?>
<main id="content">
    <?= $content ?>
</main>
<?php if ($showFooter): ?><?= App\Builder\Chrome::footer($page ?? null) ?? View::partial('site/partials/footer') ?><?php endif; ?>
<?php if (!$canvas): ?>
<?= View::partial('site/partials/popups') ?>
<?php endif; ?>
<dialog class="form-dialog" id="cta-dialog" aria-labelledby="cta-dialog-title">
    <button class="dialog-close" type="button" data-close-dialog aria-label="Close">&times;</button>
    <div class="cta-aside">
        <div class="cta-photo" hidden><img alt="" decoding="async"></div>
        <div class="cta-aside-text">
            <p class="cta-kicker"></p>
            <h2 id="cta-dialog-title">Enquiry</h2>
            <p class="cta-lead">Fill in the form and we will get back to you.</p>
        </div>
    </div>
    <div class="cta-body" data-cta-dialog-body></div>
</dialog>
<?php if ($canvas): ?>
<script nonce="<?= e(nonce()) ?>" src="<?= e(asset('js/builder-canvas.js')) ?>"></script>
<?php else: ?>
<?php foreach (App\Services\Themes::scripts() as $themeScript): ?><script nonce="<?= e(nonce()) ?>" src="<?= e(asset($themeScript)) ?>" defer></script>
<?php endforeach; ?>
<script nonce="<?= e(nonce()) ?>" src="<?= e(asset('js/site.js')) ?>" defer></script>
<?= Tracking::bodyEnd($tracking) ?>
<?php endif; ?>
</body>
</html>
