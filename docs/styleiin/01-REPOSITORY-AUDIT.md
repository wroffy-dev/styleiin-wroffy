# 01 — Repository audit (Phase 1)

Repository: `vishalmahtoiics/DropboxPHP`, branch `claude/sweet-tesla-3ng1uz` at `d5061e4`
(61 commits). Working branch for this project: `styleiin/corporate-sites`.
Backup: `../DropboxPHP-backup-d5061e4-2026-12-08.bundle` (all refs, verified with `git bundle verify`).

Audit date: 2026-12-08.

---

## 1. What the application is

A white-label **CMS + CRM written in plain PHP 8.1+ / MySQL 8 (MariaDB 10.6)**.
No Composer, no Node, no build step. 327 files, 292 PHP files. It was originally a
reseller website (multi-country markets, products with per-market pricing, CRM),
but the brand is a setting, not code.

| Area | Implementation | Files |
|---|---|---|
| Bootstrap | `public/index.php` → `app/bootstrap.php` (PSR-4-style autoloader for `App\`, helpers, error handler). No session or DB until needed. | 3 |
| Request pipeline | `App\Core\Kernel`: installer gate → canonical-host 308 → session (admin only) → CSRF → router → error mapping → security headers → `{brand}` token replacement → attribution cookies | `app/Core/Kernel.php` |
| Router | Explicit, registration order, `{param}` / `{path*}`; public catch-all registered last | `app/Core/Router.php`, `app/routes.php` |
| MVC | Controllers in `app/Http/Controllers/{Admin,Auth,Site}`, base `Controller` / `AdminController`; views are plain PHP templates in `views/` rendered by `App\Core\View` | 40 controllers, ~170 views |
| Database layer | `App\Core\DB` — PDO, native prepared statements (emulation off), identifier allow-list, helpers `all/one/value/column/insert/update/upsert/transaction` | `app/Core/DB.php` |
| Migrations | `App\Core\Migrator` applies `database/migrations/*.sql` once each, in order; never drops. Run from Admin → System → *Apply updates* or `php bin/console migrate` | 8 migrations |
| Per-install config | `storage/installed.php` (0600, git-ignored, never web-served): site URL, DB credentials, encryption key, cron secret, login path, timezone. Everything else is a DB setting. | `app/Core/Installation.php`, `Config.php` |
| Installer | Browser installer at `/install`: server checks, DB details, admin account, secret login path, timezone, optional demo content. Generates the encryption key and cron token. Detects an existing DB and asks for the key instead. | `app/Services/Installer.php`, `views/install/*` |
| Authentication | Secret sign-in URL (default `/auth-control-panel/admin`), `/admin` 404s when signed out, Argon2id, constant-time login, rate limiting, server-side revocable sessions | `app/Core/Auth.php`, `Session.php`, `RateLimiter.php` |
| MFA | Mandatory TOTP for every staff user, replay protection, hashed recovery codes, built-in QR generator | `Totp.php`, `QrCode.php`, `Services/Mfa.php` |
| Permissions | 52 permission keys (`App\Core\Permissions::ALL`), 4 system roles with ranks, custom roles in DB, nobody can grant above own rank | `app/Core/Permissions.php` |
| Admin | Sidebar from `App\Services\AdminNav` (permission-filtered), dashboard, global search, bulk actions on every list | `views/layouts/admin.php` |
| Classic page editor | 25 CMS block types with a per-section design panel | `app/Cms/*`, `views/blocks/*` |
| Visual builder | Elementor-style: containers + 26 builder widgets + 13 product widgets + every CMS block as a "ready-made section". Content/Style/Advanced tabs, per-device settings, hide on desktop/tablet/mobile, entrance animation, sticky, custom CSS (permission-gated), revisions (30), drafts + autosave, templates, header/footer builder, JSON import/export | `app/Builder/*`, `views/builder/widgets/*`, `public/assets/js/builder*.js` |
| Site import | Whole-site package (.zip): builder pages, media, forms, header/footer, menus, redirects, blog posts. Draft-by-default or "Replace everything". Hidden route `/admin/site-import`. | `app/Services/SiteImport.php` |
| Pages | Categories, scheduled publishing, preview, duplicate, copy to market, recycle bin | `PageController` |
| Products | Categories, brands, features/benefits/specs (JSON), gallery, per-market pricing, comparison tables, product templates | `ProductController` |
| Blog | Categories, tags, authors, scheduling, design settings | `BlogController` |
| Forms | Form builder (fields, validation, captcha, notifications) → lead creation with UTM attribution and consent records | `FormController`, `LeadCapture` |
| CRM | Leads, notes, activities, pipeline kanban, customers, reports, CSV export (formula-injection safe), Deskzo CRM push | `LeadController`, `Deskzo` |
| Media | Upload (magic-byte type check, SVG script scan), folders, readable file addresses with reference rewriting, unused-file finder; local disk / S3 / R2 (SigV4, no SDK) | `MediaController`, `Uploads`, `Storage` |
| SEO | Per-entity meta title/description/canonical/noindex/OG; site JSON-LD graph (Organization/WebSite), Product, Article, FAQ, BreadcrumbList; sitemap.xml, robots.txt; SEO/AEO/GEO scoring; redirects with loop refusal; 404 log | `Seo`, `SeoAnalysis`, `Redirects`, `SeoController` |
| Navigation | Menus per market at HEADER, FOOTER, FOOTER_SECONDARY, LEGAL, MOBILE | `NavigationController` |
| Settings | Groups (website/brand/colours/fonts, seo, email, storage, backups, marketing, deskzo…), secrets encrypted with XChaCha20-Poly1305 | `Services/Settings.php` |
| Audit log | Every admin change, secrets scrubbed | `Core/Audit.php` |
| Backups | DB + media ZIP, scheduled, restore with automatic safety backup, upload a backup | `Services/Backups.php` |
| Cron | CLI `php bin/console cron` or `GET /cron/run?token=…`: scheduled publishing, cleanup, scheduled backups, Deskzo retries | `Services/Cron.php` |
| Tests | Dependency-free runner `php tests/run.php [unit]`; 5 unit + 8 integration suites (~110 tests); CI lints every file on PHP 8.1 and 8.3 against MySQL 8.4 | `tests/`, `.github/workflows/ci.yml` |

**Isolation model — the most important finding.** Everything that makes a site *a site*
(URL, DB, key, admin login path, cron token, uploads, backups, sessions) is per-installation:
`storage/installed.php` + its own database + its own `storage/` folder. Three copies of the
same code on three document roots are three fully independent websites. **No code change is
needed to achieve the required isolation**, and no code change should introduce shared state.

---

## 2. Classification

### 2.1 Reuse directly (no change)

Kernel, router, DB layer, migrator, installer, `installed.php` model, auth, MFA, sessions,
CSRF, rate limiting, sanitiser, crypto, security headers/CSP, audit log, backups/restore,
cron, media library + storage drivers, upload validation, redirects + 404 log,
sitemap/robots, blog, forms + submissions, page management, navigation manager,
header/footer builder, builder templates, revisions, JSON import/export, site import,
staff/roles/permissions, recycle bin, email (SMTP) + templates, consent banner and
marketing tags (GA4/GTM), maintenance mode, `/health` and `/ready`.

### 2.2 Reuse with modification

| Feature | Why it must change |
|---|---|
| Admin sidebar (`AdminNav`) | Reseller modules must be hideable per installation; "Leads" should read **Contact enquiries**; new modules (Capabilities, Manufacturing units, Technology partners, Certifications, Milestones) must appear. |
| Admin branding (`layouts/admin.php`, `layouts/auth.php`) | Already shows the brand name; needs logo, admin accent colour and sign-in screen branding from settings. |
| Products | Built for SaaS reselling: monthly/annual price, users, storage, billing period, per-market price rows. For manufacturing these must be hidden (showcase mode) and a **lifecycle** (In production / Future product) added so future products stay separate. |
| Brand style (`BrandStyle`, `site.css`) | Token-based already (CSS variables from settings). Needs a **site theme** setting (`group` / `india` / `shypl`) that loads a distinct theme layer so the three sites do not share one look. Font list lacks a few premium faces. |
| Builder widget registry (`Builder\Elements`) | Extended with a *Manufacturing* category of 12 widgets (Phase 4). Same renderer, same `Layout` cleaning, same `Controls::clean`. |
| SEO per page | Pages have title/description/canonical/noindex/OG title/description/image. **Missing:** nofollow per page (supported by `Seo::meta`, not stored), Twitter title/description/image, explicit schema-type choice, OG image alt output. |
| Seeder | Seeds India + UAE markets and SaaS demo content. Needs a corporate profile option: India market only, no SaaS demo content. |
| Countries | 66 files depend on the current market (pages, menus, blog, products are market-scoped). **Keep it**, run a single default market (`/`) per installation, hide the admin module. |
| Dashboard | Shows CRM/pipeline widgets; should lead with enquiries, content status and SEO health. |

### 2.3 New functionality required

1. Site theme setting + three theme layers (Group / India / SHYPL).
2. Module visibility switches (per installation, in Website settings).
3. Manufacturing content modules (new tables + admin CRUD + permissions):
   Capabilities, Manufacturing units, Technology partners, Certifications (with a
   *verified* flag that blocks publishing), Company milestones.
4. Product lifecycle (`CURRENT` / `FUTURE`) and showcase mode (no prices).
5. 12 manufacturing builder widgets (listed in the modification plan).
6. Page SEO fields: nofollow, Twitter title/description/image, schema type; OG image alt.
7. Image optimisation path for large source photos (see §2.5).
8. Three site packages (content, images, menus, header/footer, forms) — one per domain.

### 2.4 Irrelevant to a corporate manufacturing website (hide, do not delete)

| Module | Coupling | Action |
|---|---|---|
| Deskzo CRM push | 11 files, hooked in `LeadCapture` and `Cron`; inert unless configured | Hide from nav |
| Countries / markets admin | 66 files | Single market, hide admin |
| City page generator | 8 files | Hide (thin-page risk) |
| Pipeline (kanban), Customers, Reports | 14+ files | Hide by default; keep for later |
| Popups, Lead magnets | 7 / 4 files | Hide by default |
| Product pricing, per-market prices, comparison table | 13 files (`Money`) | Hidden in showcase mode |
| Site import menu | already unlisted | Unchanged |

Nothing is deleted: shared services (LeadCapture, Countries, Money, Content) are used by
modules we keep. Hiding is a nav + route guard driven by settings, so any installation
can switch a module back on.

### 2.5 Shared-hosting compatibility issues

| # | Issue | Severity | Mitigation |
|---|---|---|---|
| 1 | No image resizing. Uploads are stored as-is; the supplied photos are 0.7–3.1 MB PNG/JPG. Pages would be heavy. | High | Optimise images before upload (WebP/JPEG, ≤ 2560 px, ≤ 400 KB) in Phase 8; optionally add GD-based derivatives later (GD is common but not in the required-extension list). |
| 2 | `php_value` lines in `public/.htaccess` | Low | Already wrapped in `<IfModule mod_php.c>`; `.user.ini` covers PHP-FPM. |
| 3 | Document root may not be changeable to `public/` | Low | Root `.htaccess` rewrites into `public/` and refuses `app/`, `storage/`, `docs/`… Prefer pointing the docroot to `public/`. |
| 4 | Required extensions: `pdo_mysql sodium mbstring fileinfo curl zip dom openssl` | Medium | Installer checks them; `sodium` and `zip` occasionally need enabling in cPanel *Select PHP Version*. |
| 5 | Cron | Low | CLI cron or HTTP token URL; each installation has its own token. |
| 6 | Google Fonts loaded from Google | Low | Allowed by CSP; self-hosting optional for privacy. |
| 7 | JSON columns | Low | MySQL 8 native; MariaDB 10.6 aliases JSON → LONGTEXT with a CHECK, works. |
| 8 | Backups of large media to ZIP within `max_execution_time=300` | Medium | Fine for this content volume; offload media to R2 if it grows. |
| 9 | Same hosting account for all three domains | Medium | Separate document roots, separate DB users with access to only their DB, separate cron lines. Never symlink `storage/`. |
| 10 | `intl` extension is optional but used by `Slugs::make` to transliterate accents | Low | Without it, "Café" becomes `caf` in URLs. Enable `intl` in the hosting panel (common on cPanel/Plesk), or type slugs by hand. |

---

## 3. Environment observations (this workstation)

* **PHP 8.3.37** (official NTS x64 build from downloads.php.net, SHA-256 verified) is installed at
  `C:\Users\HimanshuVerma\tools\php-8.3\php.exe` (not on PATH). Enabled: curl, fileinfo, gd,
  intl, mbstring, mysqli, openssl, pdo_mysql, sodium, zip.
* Baseline on the untouched branch (2026-12-08): `php -l` on all 292 PHP files + `bin/console`:
  **0 errors**. `php tests/run.php unit`: **41 passed, 0 failed** (6,334 assertions).
* **MySQL/MariaDB is not installed**, so the integration suites (installer, builder, site import,
  lead capture, authorization) cannot run locally yet. GitHub CLI is not installed either.
* A `CLAUDE.md` exists in `C:\Users\HimanshuVerma\Downloads\` describing an unrelated
  Next.js/Prisma agency platform. It contradicts this project's explicit requirements
  (PHP/MySQL, no Next.js/Prisma) and is treated as **not applicable** to this repository.

---

## 4. Content source findings (from the supplied presentations)

See `04-CONTENT-INVENTORY.md`. Several facts conflict between the brief and the
presentations, or would be sensitive to publish (turnover figures, OEM customer names,
which legal entity holds which certificate, shared Ghiloth plot). These are listed as
**open questions** and will be shown as placeholders until the client confirms them.
