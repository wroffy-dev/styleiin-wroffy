# 02 — Module dependency map

Arrows read "depends on". Only dependencies that matter for this project are shown.

```
public/index.php
  └─ app/bootstrap.php ── helpers.php, ErrorHandler, autoloader
       └─ Core\Kernel
            ├─ Core\Installation ── storage/installed.php   (per-install: URL, DB, key, login path, cron token)
            ├─ Core\Config ─────── Installation
            ├─ Core\Session / Csrf / Security (headers, CSP nonce)
            ├─ Core\Router ─────── app/routes.php
            └─ Services\Attribution, Services\Brand ({brand} replacement)

Core\DB (PDO) ◄── everything that touches data
Core\Migrator ◄── Installer, SettingsController::migrate, bin/console migrate
Core\Auth ◄── AdminController (every admin action), Permissions, Session
Core\Audit ◄── every admin mutation
Core\Crypto ◄── Settings (encrypted secrets), Mfa, Installation (key check)
```

## Content and rendering

```
Site\PageController::route (catch-all)
  ├─ Services\Redirects            (DB redirects, slug history)
  ├─ Services\Countries::resolve   (market from URL prefix — single market "/" for us)
  ├─ Services\Content              (pages, products, posts; published/scheduled rules)
  ├─ Cms\SectionRenderer ─ Cms\Blocks ─ views/blocks/*           (classic editor)
  ├─ Builder\Renderer ─ Builder\Elements ─ views/builder/widgets/* (visual builder)
  │      ├─ Builder\Layout   (cleaning, defaults)  ─ Builder\Controls::clean
  │      ├─ Builder\Style    (per-element scoped CSS)
  │      └─ Builder\Chrome   (active header/footer templates)
  ├─ Services\Seo / SeoAnalysis    (meta, JSON-LD)
  └─ views/layouts/site.php ─ BrandStyle (CSS variables) ─ Navigation ─ Popups ─ Tracking
```

## Builder (where Phase 4 plugs in)

```
Admin\BuilderController
  ├─ Builder\Store     (pages.builder_layout/draft, products.*, builder_templates, builder_revisions)
  ├─ Builder\Layout    (validate every element against Elements + Controls)
  ├─ Builder\Transfer  (JSON import/export)  ◄── SiteImport
  ├─ Builder\Code      (custom HTML/CSS, needs builder.code)
  └─ Builder\Elements::forEditor() ──► public/assets/js/builder.js (panel, controls UI)
```

A new widget = **one definition in `Elements` + one view `views/builder/widgets/<type>.php`
+ CSS in `site.css` (or the theme layer)**. Advanced tab (spacing, motion, custom CSS,
hide on desktop/tablet/mobile) is added automatically to every widget by `Elements::all()`.
Data-driven widgets read through a service (never SQL in the view).

## Leads / enquiries

```
Site\FormController::submit
  └─ Services\LeadCapture ─ Forms ─ Attribution ─ Captcha ─ RateLimiter
        ├─ leads, form_submissions, consent_records, lead_activities
        ├─ Mailer + EmailTemplates (notifications, deferred after response)
        └─ Deskzo (only when configured)  ◄── Cron retries
```

## Countries (why it stays)

`Countries` is read by Content, Navigation, Seo, Blog, Products, Pages, Cities, Forms,
LeadCapture, Settings, the admin market switcher and 50+ other files. Every page, menu,
post and product row has a `country_id`. Removing it would be a rewrite; running one
default market per installation costs nothing.

## Settings consumers relevant to branding

```
Settings('website')  → Brand::name, BrandStyle (colours, fonts, radii, spacing),
                        header/footer CTAs, logo, favicon, contact info, socials
Settings('seo')      → title template, defaults, default OG image, verification, noindex_site
Settings('backups')  → schedule ; Settings('email') → SMTP ; Settings('storage') → disk/S3/R2
```

## Safe-to-hide modules and what still calls them

| Module | Still referenced by | Hiding approach |
|---|---|---|
| Deskzo | LeadCapture (guarded by "configured"), Cron | Nav + route guard |
| Countries admin | — (service stays) | Nav + route guard |
| Cities generator | PageController (city pages) | Nav + route guard; no city pages created |
| Pipeline / Customers / Reports | LeadController (convert → customer) | Nav + route guard; hide "Convert" button |
| Popups / Lead magnets | site layout (renders active popups only) | Nav + route guard; none active |
| Pricing | product views, Money | Showcase-mode setting |
