# 05 — Centralised admin: one installation, three domains, a database per site

**Decision (2026-12-08, client):** the admin panel is centralised.
* One installation (one copy of the code) serves `styleiingroup.com`, `styleiin.com` and `shypl.in`.
* One admin panel and one staff login, with a **site switcher**.
* **Each website keeps its own MySQL database.**
* Staff can be limited to particular sites; Super Admin sees all three.

This replaces the "three independent installations / no centralised admin" model in the
original brief and in documents 01–03. Where those documents say "per installation",
read "per site". Everything else in them (modules, widgets, themes, SEO, content rules)
still applies, per site.

---

## 1. How it works

```
                       ┌──────────── one code folder (public/ = docroot of all 3 domains) ─────────────┐
 styleiingroup.com ──► │ Kernel: host → site "group"  → DB styleiin_group   + storage/sites/group/     │
 styleiin.com      ──► │ Kernel: host → site "india"  → DB styleiin_india   + storage/sites/india/     │
 shypl.in          ──► │ Kernel: host → site "shypl"  → DB styleiin_shypl   + storage/sites/shypl/     │
                       │                                                                              │
 admin (on the primary domain only)                                                                   │
   sign-in, MFA, sessions ──► primary DB (staff accounts are authoritative here)                      │
   site switcher         ──► content work runs against the chosen site's DB                           │
                       └──────────────────────────────────────────────────────────────────────────────┘
```

### Sites registry
`storage/installed.php` (still written only by the installer and the admin, still 0600 and
never web-served) gains:

```php
'primary' => 'group',
'sites' => [
  'group' => ['name' => 'Styleiin Group', 'url' => 'https://styleiingroup.com',
              'hosts' => ['styleiingroup.com', 'www.styleiingroup.com'],
              'database' => ['host' => 'localhost', 'port' => 3306, 'database' => '…', 'username' => '…', 'password' => '…']],
  'india' => [...], 'shypl' => [...],
],
```
One encryption key, one cron token and one sign-in address for the installation.
An existing single-site `installed.php` keeps working: it is read as one site called `main`.

### Public requests
`Kernel` resolves the host to a site **before anything touches the database**, points the
connection, `app.url`, upload and backup folders at that site, then runs exactly as today.
An unknown host gets a 404. The canonical-host redirect (bare ↔ www) works per site.

### Admin requests
1. Admin, sign-in, MFA and preview addresses answer **only on the primary domain**
   (on the other two domains they are 404, like any unknown address).
2. Session, sign-in, MFA, recovery codes and login rate limits use the **primary** database.
3. The user's permissions are resolved there and cached for the request.
4. The chosen site (switcher, remembered in the session) is checked against the user's site
   access; then the connection switches to that site's database for the rest of the request.
5. Staff, roles, profile and site-management screens always run on the primary database.

### Staff accounts across databases
Content tables reference `users` (14 foreign keys, ~20 files that join `users` for author
and owner names), so every site database keeps a **read-only replica** of the identity tables
(`users`, `roles`, `permissions`, `role_permissions`) with identical ids. The primary copy is
the only one ever edited; one function `Sites::replicateIdentity()` copies it to every site
after any staff/role/profile/MFA change, after *Apply updates*, and when a site is added.
Password hashes and MFA secrets are **not** copied into the replicas (blanked), so a leaked
site database does not expose staff credentials.

Site access lives in a new primary-only table `user_sites (user_id, site_key)`.
Super Admin always has every site.

### Per-site things
| Thing | Where it lives |
|---|---|
| Pages, builder layouts, templates, menus, blog, products, forms, enquiries, popups, redirects, SEO, settings (brand, theme, modules), email templates, audit log of content changes | That site's database |
| Media files | `storage/sites/<site>/uploads` |
| Backups (database + that site's media) | `storage/sites/<site>/backups`, created and restored per site |
| Cron | One cron line; it runs publishing, cleanup and scheduled backups for each site in turn |
| Database updates | *Apply updates* migrates every site database |

### Media in the admin
Pages store media as `/media/…`. The admin and builder run on the primary domain, so while
a non-primary site is selected, `/media/…` on the primary domain is served from the selected
site's folder for signed-in staff only (decided from the session, `Cache-Control: private`).
Visitors always get the primary site's own media.

---

## 2. Hosting (cPanel / Plesk)

* One hosting account. The code is uploaded **once**; all three domains use the same
  document root (`…/public`): cPanel *Addon Domains* / *Aliases*, Plesk *Domain aliases* or
  each domain's docroot pointed at the same folder.
* SSL certificate for each domain (AutoSSL / Let's Encrypt).
* Three MySQL databases. One database user with ALL PRIVILEGES on all three is simplest;
  three separate users also work (each site stores its own credentials).
* One cron job.

---

## 3. Trade-offs to accept

| | One install, DB per site (chosen) |
|---|---|
| Data separation | Each site's content, enquiries and settings in its own database |
| Failure isolation | A code or PHP problem affects all three sites at once; a database problem affects one site (the primary also takes the admin down) |
| Security | One admin compromise reaches all three sites; mitigated by MFA (mandatory), per-site access, audit log |
| Upgrades | Upload once, *Apply updates* once |
| Build effort | Larger: Kernel, Auth, Session, Backups, Cron, Installer, Media serving and tests all change |

---

## 4. Revised phases

| Phase | Work |
|---|---|
| **3A (new)** | Multi-site core: sites registry, host resolution, DB switching, primary-only auth, site switcher, `user_sites`, identity replication, per-site storage/backups/cron, *Apply updates* for all sites, Admin → Sites (add a site: name, domains, database → test, migrate, seed profile, replicate staff), installer for the first (primary) site |
| 3B | What was Phase 3: modules, branding, site themes, site profiles (now chosen per site) |
| 4–12 | Unchanged, applied per site |

### Files (Phase 3A)
| File | Change |
|---|---|
| `app/Core/Sites.php` *(new)* | Registry, `resolve(host)`, `use(site)`, `primary()`, `forUser()`, `replicateIdentity()` |
| `app/Core/Installation.php`, `Config.php` | Read/write `sites` + `primary`; legacy single-site fallback |
| `app/Core/Kernel.php` | Resolve site before DB; admin only on primary host; switch after auth |
| `app/Core/Auth.php`, `Session.php`, `RateLimiter.php` | Run on the primary connection |
| `database/migrations/0009_sites.sql` *(new)* | `user_sites` (primary only; harmless elsewhere) |
| `app/Http/Controllers/Admin/SiteController.php` + views *(new)* | Sites list, add/edit site, switcher endpoint |
| `views/layouts/admin.php` | Site switcher in the top bar |
| `StaffController`, `RoleController`, `ProfileController`, `MfaController` | Primary connection + replicate after writes; site access on the staff form |
| `app/Services/Backups.php`, `Cron.php`, `Storage.php`, `Uploads.php`, `Site\MediaController` | Per-site folders; cron loops sites |
| `app/Services/Installer.php`, `views/install/*` | Install the primary site; others added from the admin |
| `bin/console` | `--site=<key>` option; `migrate` runs all sites |
| `tests/integration/MultiSiteTest.php` *(new)* | Host routing, isolation (no site reads another's rows), access limits, replication, media serving |

Test setup needs three databases (`site_test`, `site_test_b`, `site_test_c`); the CI
workflow is updated to create them.

---

## Phase 3A — status (2026-12-08)

Implemented and tested (`tests/integration/MultiSiteTest.php`, `tests/unit/MultiSiteUnitTest.php`):

| Piece | Where |
|---|---|
| Site registry, host → site routing, per-site DB/storage switching, identity replication | `app/Core/Sites.php` |
| Add / edit / remove sites, site access for staff | `app/Services/SiteManager.php` |
| Admin → Team → Sites (Super Admin only, permission `sites.manage`) | `app/Http/Controllers/Admin/SiteController.php`, `views/admin/sites/*` |
| Site switcher in the admin top bar; "View site" opens the selected site | `views/layouts/admin.php` |
| "Websites" checkboxes on the staff form | `StaffController`, `views/admin/staff/edit.php` |
| `user_sites` table | `database/migrations/0009_sites.sql` |
| Cron for every site (`/cron/run` and `bin/console cron`) | `Cron::runAll()` |
| "Apply updates" and `bin/console migrate` update every site database | `Sites::migrateAll()` |
| `bin/console sites`, `--site=<key>` on any command | `bin/console` |
| Restoring a backup re-copies staff accounts; restoring a non-primary site does not sign you out | `BackupController::restore` |
| System tab always edits the primary site's address | `views/admin/settings/index.php` |
| CI creates `site_test_b` / `site_test_c` | `.github/workflows/ci.yml` |

Behaviour to know:

- A single-site installation is unchanged until the first extra site is added. At that moment every existing staff member is given access to the original site only.
- A new site needs an **empty** database (or one previously created by this installation). Two sites can never share a database or a domain.
- New sites get one market (India) with **no** phone, email or address. Verified details are entered later — nothing is invented.
- Removing a site only takes it out of the registry; its database and `storage/sites/<key>/` files are kept.
- Unknown domains get a bare 404. The admin and sign-in answer on the primary site's domains only.

Test result: 107 passed, 1 failed. The failure is the pre-existing Windows-only file-permission check (`0600` vs `0666`) and passes on Linux hosting.

Not yet done (Phase 3B): module/theme settings screen, admin accent per site, per-site theme CSS, a corporate profile in the installer/seeder (`db:seed` still creates the original IN + AE markets with sample contacts, so don't run it against a Styleiin site database).

---

## Phase 3B — status (2026-12-08)

Implemented and tested (`tests/integration/ThemeModulesTest.php`, the corporate-install test in `InstallerTest.php`, theme checks in `tests/unit/MultiSiteUnitTest.php`). Everything below is **per site**: each site's settings live in its own database.

| Piece | Where |
|---|---|
| Theme registry: `default`, `corporate-group`, `industrial-india`, `tech-shypl` | `app/Services/Themes.php` |
| Theme layers (component styling only; colours and fonts stay in Brand & design) | `public/assets/css/themes/*.css` |
| Website settings → **Theme**: theme picker with swatches, "apply the theme's colours, fonts and corners", exact legal name, admin accent colour | `views/admin/settings/index.php`, `SettingsController::save` |
| Website settings → **Modules**: Sales CRM, Products, City pages, Popups & lead magnets, Countries & markets, Deskzo | same; guard in `Modules` / `AdminController` |
| Site layout loads the layer and sets `data-site-theme` | `views/layouts/site.php` |
| Admin tinted with the site's accent colour | `BrandStyle::adminAccent()`, `views/layouts/admin.php` |
| `legalName` in Organization JSON-LD; `{legal}` token in footer copyright and the Copyright widget | `Seo::siteGraph`, footer partial, copyright widget |
| Fonts added: Inter Tight, Sora | `BrandStyle::FONTS` |
| Corporate profile: India market with no contact details, no demo content, CRM / city pages / markets / Deskzo off, chosen theme | `app/Services/SiteProfile.php` |
| Installer: "Kind of website" (corporate is the default) and theme | `views/install/form.php`, `Installer` |
| `db:seed --profile=corporate --theme=… --name=…`; the demo seed refuses to run on a themed site without `--force` | `bin/console`, `database/Seeder.php` |
| Admin → Sites → Add: theme choice; new sites start with the corporate profile | `SiteManager`, `views/admin/sites/edit.php` |
| CRM-only links and actions hidden when the module is off (dashboard, enquiries list, enquiry page, Deskzo card) | admin views |
| Popups switched off are not shown on the public site either | `views/site/partials/popups.php` |

Theme presets (starting brand values, editable afterwards):

| Theme | Primary / secondary | Accents | Headings / body | Corners |
|---|---|---|---|---|
| corporate-group | #12284C / #0A1A33 navy | #8A94A6, #C5CBD3 metallic | Playfair Display 500 / Manrope | square |
| industrial-india | #1B3A6B / #0D1F3C navy | #6E7681, #A9B0BA metallic | Inter Tight 700 / Inter | 2px |
| tech-shypl | #0F7C7A teal / #1E2226 charcoal | #B8BEC6 silver, #3A4148 | Sora 600 / Inter | 4–8px |

The colour values are proposals that match the brief's palette descriptions. Replace them with the official brand codes when the logo files arrive (open question in 04-CONTENT-INVENTORY).

Test result: 114 passed, 1 failed. The failure is the same Windows-only `0600` file-permission check.

Not covered yet: a browser check of the three theme layers on real pages. That happens in Phases 5–7, when each site's pages are built at 1440 / 1024 / 390 px.

## Phase 4 — status (2026-12-08)

Implemented and tested (`tests/integration/ManufacturingTest.php`, `tests/integration/ManufacturingWidgetsTest.php`, `tests/unit/ManufacturingUnitTest.php`, the corporate-install test in `InstallerTest.php`). Everything is **per site**: each site keeps its own facilities, partners, certificates and milestones in its own database.

| Piece | Where |
|---|---|
| Tables `manufacturing_units`, `capabilities`, `technology_partners`, `certifications`, `milestones`; `products.lifecycle` (CURRENT / FUTURE) | `database/migrations/0010_manufacturing.sql` |
| Permissions `manufacturing.view / edit / delete / verify` (Content & Marketing: view, edit, delete; Admin: all four) | `app/Core/Permissions.php` |
| Module switch **Manufacturing** (on by default) | `Modules`, `Settings` |
| Admin → **Manufacturing**: overview with counts and "to verify", list and edit screens for the five types, delete to the recycle bin | `ManufacturingController`, `views/admin/manufacturing/*`, `AdminNav`, `TrashController` |
| Accuracy rules in one place: only verified records publish; a non-verifier editing a fact of a verified record sends it back to *not verified* (and a published one back to draft); who verified and when is stored; certificates need the holder's exact legal name, sane dates, and disappear after expiry | `app/Services/Manufacturing.php` |
| Builder category **Manufacturing** with 12 widgets and a `records` picker (labels drafts and unverified rows) | `Elements`, `Controls`, `BuilderController`, `builder.js`, `views/builder/widgets/*` |
| Widget styles built from theme variables only; filters, tabs and video added by script, every widget usable without it | `site.css`, `site.js` |
| Product lifecycle in the product editor; future products labelled "In development" and never mixed with current ones in showcases | `ProductController`, product views |
| **Showcase mode** (Products → Settings): hides every price, billing switch and the price in structured data; on for corporate sites | `Ui::showPrices`, product views, `Seo`, `SiteProfile` |

Safeguards for the content rules:

- **Verified figures**: a figure without a source is not shown on the site; the editor names it.
- **Joint venture**: shown only when every holder is named, a source is given and the shares add up to exactly 100% (checked in hundredths, no rounding). Otherwise the editor says what is wrong and the site shows nothing.
- **Facilities**: each carries the company that operates it, so one entity's figures are not shown as another's.
- **Corporate installs** start with no facilities, partners, certificates or milestones; nothing is invented.

Different from the plan in 03-MODIFICATION-PLAN:

- One generic `ManufacturingController` driven by field lists, not five controllers. No bulk actions on these lists yet.
- The migration is `0010_manufacturing.sql` (0009 was already taken).
- Gallery: filter buttons, no lightbox. Partners: grid only, no marquee. Facility showcase reads facilities only (no hand-typed mode). Capabilities explorer: tabs (with arrow keys), no hover-reveal. JV: bar and table, no donut.

Test result: 133 passed, 1 failed. The failure is the same Windows-only `0600` file-permission check.

Not covered yet: a browser check of the widgets on real pages at 1440 / 1024 / 390 px, and a check of the editor pickers by hand. Both belong to Phases 5–7, when the sites' pages are built with real (verified) content.

## Phase 5 — status (2026-12-08)

The Styleiin Group site (styleiingroup.com) now exists as an **import package**: a folder of source files that builds a zip for Admin → Site import. Content follows the agreed rule: **only facts confirmed in the decks**. Everything else appears as a visible `[To be confirmed: …]` placeholder.

| Piece | Where |
|---|---|
| Package source: 8 pages, enquiry form, header and footer menus, 4 facilities, 4 partners, 5 milestones, 4 facility photos | `deploy/site-packages/styleiingroup.com/package.php`, `media/` |
| Build script: `php deploy/site-packages/build.php styleiingroup.com` → `deploy/site-packages/dist/styleiingroup.com.zip` (ignored by git). It refuses to build if an element type, setting key, icon, media name or `pkg:media/…` reference is invalid, and warns about images over 400 KB and unused media | `deploy/site-packages/build.php` |
| Site import now accepts a `manufacturing` section. Records always arrive as **unverified drafts**: a package can never publish or verify a fact. Records are matched by name; a plain re-import keeps them, while *replace* overwrites them and sends them back to unverified | `app/Services/SiteImport.php`, `views/admin/site-import/report.php` |
| Package test: builds the real package, imports it, checks pages, drafts, facilities and form labels | `tests/integration/SitePackagesTest.php`, `SiteImportTest.php` |

Pages: Home, About, Our companies (with the 55 / 45 JV, source "SHYPL company profile"), Our journey, Manufacturing presence, Technology partnerships, Quality & innovation (certificates section empty until verified records exist; 4 future products listed separately), Contact.

Design decision: the package uses the **built-in header and footer**, which the corporate-group theme already styles. It ships no builder header or footer templates.

Fixes made along the way (they apply to all three sites):

- **Footer grid**: the old rule was invalid CSS, so footer columns stacked on every site. Fixed in `site.css`.
- **Empty sections**: on the live site, a section whose widgets have nothing to show (e.g. no verified certificates yet) is now left out, so it leaves no blank padded band. The editor still shows it. (`Renderer.php`)
- **Form labels**: imported form fields without a placeholder now keep their label.
- **Corporate profile**: header button "Contact us", no default tagline (`SiteProfile.php`).
- **Theme tweaks** (corporate-group): left-aligned narrow text sections, card padding, square feature icons.
- **Tests**: the runner now uses a single-site copy of the install file, so a multi-site dev install no longer breaks the suite. The `0600` file-mode check is skipped on Windows.

Test result: **137 passed, 0 failed**. PHP lint: 325 files, no errors. Browser check: all 8 pages at 1440 px. No horizontal overflow at 1024 or 390 px. Mobile menu, hero and facility cards checked at 390 px.

Local review: http://group.localhost:8000. **On this local copy only**, the records were marked verified and published by hand, so that the widgets show. An import on the server leaves them as unverified drafts.

Before going live, the client must:

1. **Verify every manufacturing record** in Admin → Manufacturing. Until they do, nothing about facilities, partners or milestones appears on the site.
2. **Replace each `[To be confirmed: …]` placeholder.** These cover the Group's legal entity, contact phone, email and office, Ghiloth site area and workforce, partner start dates, and certifications (holder, number, issuing body, expiry).
3. **Publish the pages.** They import as drafts, except the home page.
4. **Answer the photo questions:**
   - The Ghiloth gate sign reads "STYLEIN INDIA PVT. LTD." (single "i"), and its address text is garbled. These images appear digitally edited, so we need an original photo.
   - The Kirti Nagar photo showed customer vehicles with brand names. It was cropped to remove them.
5. **Confirm SHYPL's legal name.** We used "Styleiin Hon Yu Private Limited", taken from Deck B slide 3.

Not checked: whether analytics is configured on the Group site (a cookie banner about analytics cookies appears there).

### Motion (added 2026-12-08, after reviewing premotio.com)

Four opt-in effects. All are built from theme variables, work without JavaScript, and respect reduced motion. There are no new libraries and no Node.

| Effect | Where it is set | Notes |
|---|---|---|
| Headline reveals word by word, plus an optional **highlighted word** in the brand colour | Hero block → *Headline animation*, *Highlighted word* | The headline text stays as written. The word used to scroll inside its own space; since the UI/UX review it stays still, because it was cut off mid-word and could not be paused (WCAG 2.2.2). (`Ui::motionHeading`) |
| **Spotlight list**: large titles, one item's text shown at a time (hover, focus or click) | Feature grid → *Card style* → Spotlight list | Below 900 px, and without JavaScript, every item shows. |
| **Large list** menu for the capabilities explorer | Capabilities explorer → *Menu style* | Same look as the spotlight list. Pointing at a name shows it. |
| Timeline **highlights as you scroll**: the line fills and milestones light up; with "One side" the heading stays in view | Company timeline → *Highlight milestones as visitors scroll* | The editor always shows every milestone at full strength. |
| **Smooth scrolling** (mouse wheel only) | Settings → Theme → *Smooth scrolling* (off by default) | Touch, keyboard, scrollbar, inner scroll boxes, Ctrl + wheel zoom and reduced-motion visitors keep the browser's own scrolling. |

The Group package now uses all of these except the capabilities explorer, which has no records yet:

- Every page hero reveals word by word.
- On the home page, "precision" is the highlighted word.
- The journey timeline uses "One side" with scroll highlighting.
- "What each partner brings" uses the spotlight list.

Smooth scrolling is a site setting that packages cannot carry, so turn it on by hand after importing. It is on in the local Group copy.

Not copied from premotio: the WebGL 3D card scenes, image distortion and the 50,000 px scroll-driven story. They are heavy on mobile and delay the content a manufacturing site needs to show.

Tests: `tests/integration/MotionTest.php`. Result: **142 passed, 0 failed**. PHP lint is clean and `site.js` passes a syntax check. Browser check at 1440 and 375 px: no horizontal overflow, and the spotlight shows every item on mobile.

## Phase 6 — status (2026-12-08): Styleiin India (styleiin.com)

Package: `deploy/site-packages/styleiin.com/package.php`. Build it with `php deploy/site-packages/build.php styleiin.com` and import it in Admin → Site import. It was designed on the **Industrial India** theme. It now sets **Showcase** with those brand values (see "Showcase theme" below).

**10 pages:**

- Home
- About us
- Products
- Capabilities
- Manufacturing processes
- Manufacturing units
- Research & development
- Technology partners
- Future products
- Contact us

**Also in the package:**

- The `enquiry` form, whose "Your enquiry is about" field routes enquiries.
- The header and footer menus.
- 3 unit photos.
- 22 manufacturing records:
  - 3 Styleiin India units (SI-U1 to SI-U3)
  - 4 technology partners
  - 5 milestones
  - 10 current capabilities

**Content rules applied:**

- **Only Styleiin India's own units.** SHYPL's facility is not in this package.
- **No figures for Unit 1.** The Ghiloth site area and workforce are left empty, because Styleiin Hon Yu Private Limited also operates at that address.
- **Joint-venture shares exactly as given:** SI 55%, Hon Yu 45%, established on 1 April 2026.
- **Future products** (SS Window Frame Kit, Body Side Molding with Metal Insert, Vacuum Formed Aero Parts, Leather Wrapped Interior Stick-on Parts):
  - They sit on their own page, labelled "In development".
  - They are not among the current products or capabilities.
- **Left out on purpose:**
  - Customers and OEMs, and vehicle names.
  - Turnover, PPM and zero-complaint claims.
  - Certifications.
  - Ghiloth equipment counts. It is unclear which company owns them.
  - Supplier names.
  - The "1908 / inks" line about D C Katsuya, because its attribution is unclear.
- **Product names are as they appear in the deck,** including "Speaker & Twitter Grill Garnish" (see question 1 below).

**Platform changes made during this phase:**

| Change | File | Why |
|---|---|---|
| A builder page may live at the bare product base (`/products`). Addresses below it (`/products/<slug>`) still belong to products. | `app/Services/Slugs.php` | The import skipped the Products page as "reserved". The bare base never had a page of its own. |
| The horizontal process timeline wraps onto new rows instead of scrolling sideways. | `public/assets/css/site.css` | In the 9-step door sill guard flow, steps 7–9 were hidden off to the side. |
| A portrait photo no longer stretches a facility row. | `site.css` | The Narela photo made its row very tall. |
| The left-aligned narrow text rule moved from the Group theme into the base CSS. | `site.css`, `themes/corporate-group.css` | It indented the text on the India theme. |

The feature grid block falls back to the heading "Why teams choose {brand}" when none is set. Every grid in the package now sets its own heading, and the package test fails if the default appears.

**After importing on the server:**

1. Verify and publish the manufacturing records.
2. Publish the pages.
3. Turn on Settings → Theme → *Smooth scrolling* if wanted. Packages cannot carry this setting.

**Questions for the client:**

1. "Speaker & **Twitter** Grill Garnish": should it be "Tweeter"?
2. Ghiloth equipment lists and process flows: which belong to Styleiin India, and which to SHYPL?
3. Unit 1: land area, built-up area and workforce. Is wheel cover vacuum forming done at Unit 1?
4. The 3D chrome stick-on process: a description for its capability.
5. Future products: descriptions and finishes.
6. The NPD testing lab: which tests it carries out.
7. The year each technology collaboration began.
8. Product photographs: which may be used, and do we have the rights?
9. Contact phone, enquiry email, registered office and CIN.

**Checks:**

- Tests: `tests/integration/SitePackagesTest.php` now includes a Styleiin India test. It covers the build, the import, own facilities only, the joint-venture shares, current capabilities only, the form, and the `/products` slug rule. Result: **143 passed, 0 failed**.
- PHP lint: 327 files, no errors.
- Browser check:
  - All 10 pages return 200 and were reviewed at 1440 px.
  - No horizontal overflow at 375 px on any page.
  - All Group pages still return 200 after the CSS move.

Local review: http://india.localhost:8000. As on the Group copy, the records there were verified and published by hand.

## Phase 7 — status (2026-12-09): SHYPL (shypl.in)

Package: `deploy/site-packages/shypl.in/package.php`. Build it with `php deploy/site-packages/build.php shypl.in`. It was designed on the **Technology — SHYPL** theme (`tech-shypl`). It now sets **Showcase** with those brand values (see "Showcase theme" below).

**9 pages, as the brief lists them:**

- Home
- About SHYPL
- Joint venture
- Solutions
- Products
- Manufacturing capabilities
- Manufacturing facility
- Quality & certifications
- Contact us

**Also in the package:**

- The `enquiry` form, with "Your enquiry is about": Ambient lighting, Etched and formed parts, Laser peeling, Decorative components, Something else.
- The header and footer menus.
- 2 photos:
  - The building entrance (the same file the Group site uses).
  - The reception, cropped (see question 1 below).
- 14 manufacturing records:
  - 1 facility (SHYPL-1)
  - Hon Yu Auto Parts as partner
  - 2 milestones
  - The 8 capabilities from Deck B, all current (see "SHYPL capabilities: 10 became 8")

**Content rules applied:**

- **Joint-venture shares exactly as given:** Styleiin India Private Limited 55%, Hon Yu Auto Parts Co., Ltd. 45%.
  - Shown with the `jv_ownership` widget on Home and Joint venture, with the source.
  - Association from 26 March 2020 (royalty-based); SHYPL established on 1 April 2026.
- **No certificate records.** Deck B lists ISO 9001:2015, IATF 16949:2016, ISO 14001:2015 and a fire safety audit by LCS.
  - The legal entity named on each certificate is still an open question, since SHYPL was only established in April 2026.
  - These certificates are named only inside the `[To be confirmed: …]` placeholder on the Quality page.
  - The Certifications widget on that page stays empty until verified records exist.
  - The Dojo training concept is shown as a training practice, not a certificate.
- **No customer names** (slide 4) and **no vehicle models** (slide 12). The package test fails if any appear.
- **Ghiloth land area (10,000 sq m), built-up area (10,443 sq m) and workforce (175) are held back,** and so are the machine counts and tonnages:
  - Styleiin India Unit 1 is at the same plot (inventory questions 1 and 2).
  - The facility page lists production areas and equipment types without numbers.
- **Process flows from Deck B slides 16–19** appear as process timelines. The painting and peeling slide shows "curing" twice without a clear order, so the flow gives one curing step after painting (question 2).

**Platform change in this phase:**

| Change | File | Why |
|---|---|---|
| The footer background follows the theme's secondary colour. The default is now empty, and applying a theme's brand preset clears it. A colour someone picks afterwards is kept. | `app/Services/Settings.php`, `app/Services/Themes.php`, `views/admin/settings/index.php` | Every site had the old default `#0B1B34` saved, so the SHYPL footer was navy under a charcoal theme. |

Existing installs keep their saved footer colour until a theme preset is applied again, or the field is cleared in Settings → Footer. This was cleared by hand on the local Group, India and SHYPL copies.

**Questions for the client:**

1. **The reception photo appears digitally generated.** The wall sign reads "STYLEIN | H?AP". Please send an original photograph. (15 Dec 2026: the photo is no longer used. Neither are the other building photos, which show the same signs; see "Real photographs only" at the end.)
2. The speaker grill painting and peeling process: what is the exact order of the steps, including both curing steps?
3. The Ghiloth figures and machines: do the land area, built-up area, workforce and equipment in Deck B belong to SHYPL alone? (Same as inventory questions 1 and 2.)
4. Certificates: which legal entity is named on each one, and what are the issuing body, number and validity?
5. What does each shareholder contribute to SHYPL: technology, people, equipment or premises?
6. Contact phone, enquiry email, registered office and CIN.
7. Product photographs cleared for publication. (Deck B photos show vehicles and brands, so they cannot be used as they are.)
8. "Speaker & **Twitter** Grill Garnish": should it be "Tweeter"? (As for Styleiin India.)

**Checks:**

- Tests: `SitePackagesTest.php` adds a SHYPL test. It covers:
  - The nine pages.
  - No customer or vehicle names.
  - Certificates only inside placeholders, and no certificate records.
  - Its own facility only, without the disputed figures.
  - 55/45 in the widget and the milestone.
  - The eight capabilities.
  - The import, and the form.
- `ThemeModulesTest.php` checks that the footer follows the theme.
- Result: **144 passed, 0 failed**. PHP lint: 328 files, no errors.
- Browser check:
  - All 9 pages return 200 and were reviewed at 1440 px.
  - No horizontal overflow at 375 px.
  - Group and India pages still return 200.

Local review: http://shypl.localhost:8000. As on the other copies, the records there were verified and published by hand.

**All three sites are now built:**

| Site | Local | Pages |
|---|---|---|
| Styleiin Group | http://group.localhost:8000 | 8 |
| Styleiin India | http://india.localhost:8000 | 10 |
| SHYPL | http://shypl.localhost:8000 | 9 |

## Phase 8 — status (2026-12-09): product photographs

**What was done:**

- Every product and process photo in both company profiles was reviewed slide by slide.
- Only photos the companies took of their own parts were kept: parts on a table or a white background, with no vehicle, badge, brand logo or customer name in view.
- The photos were optimised into each package's `media/products/` folder:
  - 4:3 JPEG, at most 1200 px wide and 400 KB.
  - White-background shots padded to 4:3 on white.
  - No part was retouched.
- Each **Products** page now has a filterable photo gallery (`automotive_gallery`). It replaces the "Product photographs" placeholder block.

| Site | Photos | Filter groups | Source (company profile) |
|---|---|---|---|
| Styleiin India | 11 | Hydrographic printing (3), 3D stick-on (8) | Deck A: hydrographic slides 35–36, 3D stick-on slide 46 |
| SHYPL | 5 | Speaker grills (3), Door sill guards (2) | Deck B: slides 9–10 (the same photos also appear in Deck A) |
| Styleiin Group | none | | No products page |

- Every photo has alt text and a plain caption that describes only what is visible.
- Each gallery intro carries a "[To be confirmed: …]" note on publication rights.

**Left out on purpose:**

- Photos showing vehicles, badges or brand names, for example Swift, Nexa, Hyryder, Altis, Mitsubishi, Ford/Pilkington glass, Burmester and Bowers & Wilkins grills, and the Suzuki spare-wheel cover.
- Screenshots of PDFs and WhatsApp.
- Photos of vehicle interiors. (Changed on 28 Dec 2026: the SHYPL Products page now shows ambient light photos from slides 12, 14 and 15 of its profile, and, on the client's request, the vehicle names given in that profile. Publication rights for the photos and names are still to be confirmed. Left out: photos with another website's or seller's watermark, and WhatsApp screenshots.)
- Photos of the factory floor with handwriting or people.
- The stainless steel and ambient light photos are shown only on SHYPL. Both decks contain them, so who makes these parts needs confirming (question 2 below).

**Not done (on purpose):** Products were not added as individual catalogue records with their own pages. The built-in product page is designed for priced plans ("Plans" breadcrumb, price box), and the products have no confirmed part numbers or specifications. The galleries and the existing product lists cover the brief. A catalogue can be added later if the client wants a page per product.

**Questions for the client:**

1. May these photos be published on the web?
2. Are the 3D stick-on and hydrographic parts in the photos made by Styleiin India? Are the stainless steel parts made by SHYPL, by Styleiin India, or by both?
3. Photos of the lighting parts, flocked parts and window garnish that show no vehicle or brand.

**Checks:**

- Before importing, a FULL backup of both sites was taken with the app's own backup service. They are in `storage/sites/india/backups/` and `storage/sites/shypl/backups/`.
- `SitePackagesTest.php` adds a gallery test. It checks:
  - The number of photos and the filter groups.
  - Each site uses only its own photo files.
  - Every photo has alt text and a caption.
  - No vehicle or audio brand names.
  - Each file is a 4:3 JPEG of at most 400 KB.
  - The photo-rights placeholder is present.
- Result: **145 passed, 0 failed**. PHP lint: 328 files, no errors.
- Browser check:
  - Both Products pages were reviewed at 1440 px.
  - The filters work.
  - No horizontal overflow at 375 px.

## Phase 9 — status (2026-12-09): SEO, structured data, sitemap and responsive QA

**Before:** a FULL backup of the India and SHYPL sites (Phase 8), plus a DATABASE backup of all four sites (main, group, india, shypl) before migration `0011`.

**Code changes:**

| File | Change |
|---|---|
| `database/migrations/0011_page_seo.sql` *(new)* | `pages`: `twitter_title`, `twitter_description`, `twitter_image_id` (FK to media, `ON DELETE SET NULL`), `schema_type`. All nullable. Applied to all four sites. |
| `app/Services/Seo.php` | `PAGE_TYPES` (WebPage, AboutPage, ContactPage, CollectionPage). `meta()` now returns the share image alt text and the X/Twitter title, description and image, falling back to the Open Graph values. New `webPage()` (the page's own JSON-LD) and `mediaAlt()`. The WebSite `SearchAction` only appears when the blog has published posts. |
| `views/layouts/site.php` | `og:image:alt`, `twitter:title`, `twitter:description`, `twitter:image`, `twitter:image:alt` |
| `app/Http/Controllers/Site/PageController.php` | Each page outputs its WebPage / AboutPage / ContactPage / CollectionPage item, linked to `#website`. The homepage and About pages also link to `#organization`. |
| `app/Http/Controllers/Admin/PageController.php`, `views/admin/pages/edit.php` | SEO tab: an "X / Twitter" section and a "Page type" field. Both are validated. The Settings tab carries them as hidden fields, so saving either form keeps them. |
| `app/Http/Controllers/Admin/MediaController.php` | "Where used" also counts X images. |
| `app/Services/SiteImport.php` | Pages accept `og_image`, `og_image_alt`, `twitter_*` and `schema_type`. New `settings` section, limited to an allow-list (`website.legal_name`, `seo.default_og_image`, `seo.default_description`) and applied only when the package replaces the site. A package alt text replaces the file-name alt that uploads start with. |
| `deploy/site-packages/build.php` | Refuses an unknown `schema_type`. |
| `public/assets/css/themes/corporate-group.css` | Eyebrow labels deepened to pass WCAG AA. They were 2.8–3.1 : 1 on white and need 4.5 : 1. |

**Package changes (all three sites):**

- Every SEO title is now 25–60 characters including the site name. Every meta description is 70–160 characters. No two pages on a site share a title.
- Default share images, 1200×630, in each package's `media/share/` folder:
  - Styleiin India: the Ghiloth gate.
  - SHYPL: the Ghiloth entrance.
  - Styleiin Group: both entrances side by side.
- Each share image has alt text.
- The Products pages share a product photo instead.
- Page types: About → AboutPage, Contact → ContactPage, Products → CollectionPage. Every other page is a WebPage.
- Organization `legalName`:
  - "Styleiin India Private Limited" and "Styleiin Hon Yu Private Limited".
  - **None for Styleiin Group.** It has no registered entity of its own (client question 10).
- Capability and facility widgets that came straight after the page title got section headings. This fixes the h1 → h3 jumps on 4 pages.

**Checked:**

- Sitemap and robots on all three sites:
  - Only the published pages (8 / 10 / 9).
  - Each site's own host.
  - `/admin`, `/preview`, `/forms/` and `/auth` blocked.
  - Manufacturing records have no public addresses of their own, so the sitemap needs nothing more.
- Crawl of all 27 pages:
  - One h1 each, and no heading jumps.
  - Every image has alt text, and every link, button and field has a name.
  - Canonical, `og:image` and `lang` are present.
  - Titles and descriptions are within length.
- No horizontal overflow on any of the 27 pages at 390, 1024 and 1440 px.
- Text contrast (WCAG AA) on all 27 pages: no failures after the Group eyebrow fix.

**Not done:** Lighthouse itself was not run. Node is installed on this machine, but Lighthouse would have to be downloaded from npm, which needs your OK. The checks above cover the same SEO and accessibility points by script. Lighthouse can be run once the sites are on a real host (Phase 12), where it also measures real loading speed.

**Tests:**

- New `PageSeoTest.php`:
  - X/Twitter tags and `og:image:alt`.
  - Page types and their links.
  - SearchAction only with blog posts.
  - Saving from the editor, and refusing unknown types.
  - Package settings only with "replace" and only from the allow-list (a package cannot switch on `noindex_site`).
- `SitePackagesTest.php` checks:
  - Title and description lengths, unique titles and page types.
  - Legal names, including none for the Group.
  - Share image size and alt text.
- Result: **150 passed, 0 failed**. PHP lint: 329 files, no errors.

## Phase 10 — status (2026-12-09): clean install of each package

**Checklist:** `06-CLEAN-INSTALL-CHECKLIST.md` (new). Run it before going live and after large updates.

**How it was run:**

- A fresh copy of the code: tracked files only. No `storage/installed.php`, no site storage, uploads, backups or built packages.
- Its own server (port 8100) and three new empty databases: `site_clean_group`, `site_clean_india`, `site_clean_shypl`.
- Every step went through the real HTTP screens, as a person would use them:
  - `/install`;
  - sign-in at the custom address, then MFA set-up with a real TOTP code;
  - Admin → Sites → Add;
  - the site switcher;
  - Admin → Site import with "Replace everything";
  - Admin → Manufacturing.
- The development databases were not touched.

**Found and fixed:**

| Gap | Fix |
|---|---|
| The primary site (Group) stayed named **"Brand Name"**: in titles, the header logo, `og:site_name` and the Organization JSON-LD. The installer never asked for a name, and the package could not set one. | The installer has an optional **Website name** field, passed to the corporate profile (`Installer`, `views/install/form.php`). Packages may now set `website.site_name`. |
| **Smooth scrolling** (Phase 6 motion) was on in development but off on a clean install. It is a site setting that no package carried. | Packages may set `website.smooth_scroll`. All three packages set it to on. |

- New package setting allow-list: `website.site_name`, `website.legal_name`, `website.smooth_scroll`, `seo.default_og_image`, `seo.default_description`.
- Still applied only with "Replace everything" and the `settings.manage` permission. Contact details and other keys are ignored.

**Second clean run, after the fixes, from empty databases again:**

| Section | Result |
|---|---|
| A. Install | ✅ Server checks green. Install worked with no website name on purpose, so the package had to set it. The key was shown once. `/login` and `/admin` give 404 when signed out. The custom sign-in forces MFA set-up, then shows the recovery codes. |
| B. Sites | ✅ India and SHYPL added in their own themes; staff copied. A database already used by a site is refused ("This database already holds Styleiin India…"). `/admin` and the sign-in address give 404 on the India and SHYPL domains. |
| C. Import | ✅ 8 / 10 / 9 pages published. 13 / 22 / 14 manufacturing records arrived as unverified drafts. Images were stored per site. Site names, legal names (none for the Group), smooth scrolling and share images were set. |
| D. Facts | ✅ Before verification, no facility, partner or milestone widget showed. The super admin verified and published 13 / 22 / 14 records from the edit screens. There are still no certifications, because none are imported. Refusing users without `manufacturing.verify` is covered by the automated tests. |
| E. Public sites | ✅ The crawl of all 27 pages is "ok" (titles, descriptions, one h1, alt text, labels, canonical, JSON-LD types). Each sitemap lists only its own site's pages. **Every page, sitemap, robots.txt and 404 page matches the development site byte for byte**, except random element ids (36 URLs compared). So the placeholders, the 55 / 45 joint-venture split, facilities per company and future products are exactly as reviewed in Phases 4–9. No horizontal overflow at 375 px. |
| F. Isolation | ✅ A test enquiry on each site was accepted and is stored only in that site's database. An India image gives 404 on the SHYPL and Group domains. |
| G. Operations | ✅ A full backup completed on each site. One cron call ran the jobs for all three sites. "Apply updates" reports every database up to date. `storage/`, `app/` and `.env` give 404 from the web. |

**Notes for go-live:**

- Before import, the homepage is "Page not found". The corporate profile adds no pages of its own, so import the package straight after install.
- The installer names the primary site `main`; the development copy uses `group`. Only the admin uses this key, and visitors never see it.
- "Email is not set up yet" shows until SMTP is entered. Enquiries are stored, but no one is notified by email. SMTP details are on the client list for Phase 12.
- The test enquiries ("Clean test …", `@example.test`) exist only in the throw-away `site_clean_*` databases.

**Tests:**

- `InstallerTest`: the website name given at install time.
- `PageSeoTest`: the package sets the site name and smooth scrolling, and contact details are ignored.
- `SitePackagesTest`: the exact site names, smooth scrolling on, and no other website keys.
- Result: **152 passed, 0 failed**. PHP lint: 330 files, no errors.

## Phase 11 — status (2026-12-09): cPanel / Plesk deployment guide

**New:**

| File | Purpose |
|---|---|
| `docs/styleiin/07-DEPLOYMENT-GUIDE.md` | Step by step for cPanel and Plesk: what to ask the client and the host for, the plan for each domain, databases, the two folder layouts, PHP and SSL, the installer values, adding the two sites, importing the packages, verifying the facts, one cron for all sites, SMTP and enquiry recipients, DNS per domain, checks after going live, updating later, troubleshooting, and a go-live record to fill in |
| `deploy/release.php` | Builds the upload ZIP (about 600 KB, 341 files). Details below |
| `tests/unit/ReleaseTest.php` | The ZIP has what the server needs, and a log file planted in `storage/` stays out |
| `README.md` | Short "Upload ZIP" section pointing to the builder and the guide |
| `.gitignore` | `deploy/dist/` |

**What `deploy/release.php` puts in the ZIP:**

- The application only. The files sit at the root of the ZIP.
- Left out:
  - tests, docs, CI, the site-package sources and built packages;
  - `storage/installed.php`;
  - every upload, log, session, cache file and backup.
- Kept: the empty storage folders and the `.htaccess` / `.user.ini` files.
- It reads the finished ZIP back and deletes it if anything private got in.
- It prints the SHA-256 hash.

**Dry run of the guide** (no hosting access yet, so done on this machine):

- The release ZIP was extracted into an empty folder and served from its `public/` folder, as in Layout A.
- On three emptied databases, the guide's steps 7–11 were followed through the real admin screens:
  - install with the website name "Styleiin Group";
  - MFA set-up;
  - add India and SHYPL;
  - import the three packages with Replace;
  - verify and publish 13 / 22 / 14 records.
- Results:
  - **35 of 36 URLs match the development sites exactly.** The 36th differs only in a random element id.
  - Each enquiry landed in its own site.
  - An India image gives 404 on the other domains.
  - Backups worked on all three sites.
  - "Apply updates" reports every site up to date.
  - `storage/`, `app/` and `.env` give 404.
  - `bin/console sites`, `cron` (all three sites) and `status` run from the extracted copy.
- Checking the guide against the code found one wrong statement before it shipped:
  - **Fixed:** re-importing a package with Replace *does* replace manufacturing records of the same name and sends them back to unverified drafts. The update section now says so.
  - Enquiry email recipients are set per form: Admin → Forms → "Also email these addresses".

**Not verifiable here:**

- The cPanel and Plesk screens themselves (no access to the client's host).
- Layout B, which relies on Apache and `.htaccess`. Only PHP's built-in server runs here.

The guide's step 13 checks both on the real host. On Plesk, using one document root for several domains depends on the version, and the guide gives the domain-alias fallback with the 301 option off.

**Needed from the client before Phase 12:**

- Hosting panel access.
- DNS access for the three domains.
- **www or no www** for each canonical address.
- SMTP details and the enquiry recipients for each site.
- The old sites' main URLs, if those domains already have websites.
- Answers to the open content questions (`04-CONTENT-INVENTORY.md` B).
- Which records to verify.

**Tests:** 153 passed, 0 failed. PHP lint: 333 files, no errors.

## UI/UX review — status

The three public sites were reviewed at 375, 1024 and 1440 px against the ui-ux-pro-max guidelines. The fixes below apply to all three sites. No fact, figure or placeholder changed.

| Finding | Fix | Where |
|---|---|---|
| The "Contact us" button in the mobile menu was dark text on a dark button (about 1.6:1). | The menu link colour no longer applies to buttons. | `site.css` (`.mobile-nav a:not(.btn)`) |
| The scrolling headline word was cut off mid-word and could not be paused (WCAG 2.2.2). | The word stays still, in the brand colour. In the admin it is now called *Highlighted word*. | `Ui::motionHeading`, `site.css` |
| Touch targets under 44 px: menu button, logo, capability list, footer links, cookie settings. | On touch screens they are at least 44 px tall. Text links get a larger tap area without moving the layout. | `site.css` (`@media (pointer: coarse)`) |
| The menu button kept the label "Open menu" and the same icon when the menu was open. | The label switches to "Close menu", the icon switches to ✕, and Escape closes the menu and returns focus to the button. | `header.php`, `site.js` |
| The active menu link was only a class. | `aria-current="page"` on the current page, or `"true"` on its section, in the header, the mobile menu and the builder menu widget. | `header.php`, `nav_menu.php` |
| Form errors were not tied to their fields. | `aria-invalid` and `aria-describedby` are set on the field. Focus moves to the first wrong field, also when the server returns the errors. An error clears once the value is fixed. Help text is tied to its field. | `site.js`, `form.php` |
| Images had no size, and several images on one page loaded with high priority. | Images from the media library get their width and height. Only the first eager image on a page gets `fetchpriority="high"`. | `Ui::img`, `Kernel::handle` |
| Eyebrow labels were 11.5 px. | 12.8 px. | `site.css`, theme CSS |
| Text blocks ran to about 120 characters a line at 1024 px. | Text blocks are capped at about 75 characters a line. | `site.css` (`.prose`) |
| The contact details, still placeholders, had tick icons, which read as "confirmed". | A new form-block option, *Bullet icons → Contact icons*, shows phone, mail and pin icons. | `formBlock.php`, packages |
| On touch screens the copy said "Point at a capability". | The copy now says "Select a capability". | packages |
| The products grid had an "All products" link on its last card only. | A new feature-grid option adds one link below the grid. | `featureGrid.php`, packages |
| The Group CTA after a white section had about 200 px of white space above it. | That CTA has no top padding of its own. | Group package |
| Fonts loaded from Google Fonts. | The five theme fonts (latin set, about 130 KB, SIL Open Font License) are served from `public/assets/fonts/`. The body font is preloaded. A font or weight without a local copy still loads from Google. | `BrandStyle::LOCAL_FONTS`, `public/assets/fonts/README.md` |

The dev databases were updated with the same content changes: 10 layout changes. The pages were backed up first.

**Tests:** 158 passed, 0 failed (`UiReviewTest.php` is new). PHP lint: 334 files, no errors.

## Showcase theme (redesign)

A fourth site theme, **Showcase — photo panels and motion**, works on all three sites. It is chosen per site in **Website settings → Theme**. The three earlier themes are still there, and switching back is one click.

**What it changes (look only):**

- Content sits in rounded panels inset from the window edge.
- The opening hero:
  - with a photo, the photo fills the panel and the white headline sits over a brand-tinted shade;
  - without a photo (most inner pages), it is a dark brand panel.
- Cards are soft grey with the photo inset. Inside a section that has its own background, cards turn white.
- Buttons are pills with an arrow disc. Eyebrows are small pill labels. The figures strip is one panel.
- The footer is a rounded dark panel.
- Each site keeps its own colours and fonts. Applying the theme's starting values sets only corners, spacing and width.

**Motion** (`public/assets/js/showcase.js`, GSAP 3.15.1 + ScrollTrigger + Lenis 1.3.30, all served from `public/assets/vendor/`):

- The hero text rises in, and the photo settles from a slight zoom, then drifts as the page scrolls.
- Headings, cards and panels rise in as they enter the screen. Anything on screen at load is never hidden, so there is no flash and no layout shift.
- On screens 900 px and wider, card photos drift slightly in their frames.
- Large buttons follow the mouse a little.
- The header gets a hairline once the page scrolls.
- Smooth scrolling uses Lenis, only when **Smooth scrolling** is on, and only on desktop with a mouse. Dialogs, the mobile menu and scrolling tables keep native scrolling.
- Visitors who ask for reduced motion get no animation at all. If the scripts fail to load, the hero shows itself after 2.5 s.
- No PHP, database, route, SEO or form logic changed. The builder canvas loads the stylesheet but none of the scripts.

**Dev sites:** all three now use Showcase, with smooth scrolling on. The previous settings were saved first.

**Default in the site packages.** All three packages (`deploy/site-packages/*/package.php`, rebuilt into `dist/`) set `site_theme: showcase` together with the company's own brand values: the colours, fonts and weights of its earlier theme (corporate-group, industrial-india, tech-shypl). On import with **Replace the live site**, the theme is applied first with its starting values (corners, spacing, width), then the package's brand values. So the site looks right whichever theme was picked in the installer. Without "Replace", a package never changes the site's look. `SiteImport` accepts `site_theme` and the brand keys (`color_*`, `heading_font`, `heading_weight`, `body_font`, `body_weight`). An unknown theme or font, a bad colour or a bad weight is left out and named in the import report.

**Capability panels (explorer).** Each panel now shows the capability's photo at the top, then the name and summary. Each line of the description becomes a point in a list. A capability without a photo shows its icon on a plain tile, never a stand-in photo. Photos are given only where the media library has a real product photo of that process:
- India: Hydrographic Printing (trim strips), 3D Printed Stick-on (door trim set), 3D Chrome Stick-on (vent trims).
- SHYPL: Chemical Etching (etched speaker grill), Precision Decorative Components (door sill guard).

The packages carry these as `image` plus `image_alt` on the capability. On import, `image_alt` fills a missing or file-name alt text.

**Capability tabs.** As tabs, each capability is an outlined button and the chosen one is filled (navy in Showcase). Tabs change on click or with the arrow keys only, not on hover: hovering switched the panel whenever the page scrolled under the pointer. With the widget's **Connecting lines** switch on (Large list only; off by default), Showcase draws dashed lines from every capability to the open panel on screens 900px and wider. It is on only for Styleiin India (home and Capabilities pages, and in its package). SHYPL and Group do not have it. The lines flow towards the panel. The chosen line is lit in the brand colour and carries a moving spark. The chosen button grows a little, and a newly opened panel slides in.

**Moving brand gradients (Showcase).** Dark panels (text hero, dark sections, calls to action, footer) have slow glows in the site's own brand and accent colours. These drift over about 30 seconds and shift as the page scrolls. A soft light follows the mouse across them. Photo heroes get the same glows as a colour grade under the shade, so the text stays readable. Light panels (page header, figures strip) get a pale version. The highlighted headline word has a slow sheen of brand light, and primary buttons have a brand gradient that slides on hover. Visitors who ask for reduced motion see the colours without the movement.

**Feature grid "Accordion" style.** A new Card style for the Feature grid block: one item open at a time.
- Each item has a number, its title and a +/− button. Opening an item draws a brand line across its top, and its icon, text and link slide down.
- Opening the open item again closes it. Closed items are inert (out of the tab order). Arrow keys, Home and End move between titles.
- Without JavaScript every item shows.
- Used only on SHYPL, for the home page section "Four areas of expertise" (formerly the Spotlight list). Set in the package and on the dev site.

**SHYPL home page trimmed.** The home page repeated two sections that have their own pages, so both were removed from the home page in the package and on the dev site:
- the full capabilities list (the same widget and the same 10 items as on /capabilities);
- Shareholding (the same widget as on /joint-venture).

The home page keeps Hero, figures, Four areas of expertise (with an "All manufacturing capabilities" link to /capabilities), Our facility and the call to action. The hero button "The joint venture" and the 55 / 45 % figures still lead to the shareholding.

**Cards, product pages and gallery.**
- Feature grid has a new card style, **Media cards**. Each card opens with a photo, or with its icon large on a dotted panel. Cards are numbered 01, 02… and, when a card has a link, the whole card is clickable. Each item has optional **Photo** and **Photo description** fields. **Media cards: photos** chooses *Show the whole part* (cut-outs on white) or *Fill the panel* (photos taken in place). A grid with no photos at all gets a short icon band instead of a tall empty panel.
- India and SHYPL /products now use Media cards. A card has a photo only where that site's own package has a photo of that product: India uses its hydrographic and stick-on photos, SHYPL its speaker grill and door sill guard photos. India's stainless steel and lighting cards keep their icons, because the only photos of those parts are SHYPL's.
- On every site, cards (Cards, Bordered and Media styles) and gallery photos lift a little under the pointer, with a brand line drawn across the top and a soft light that follows the pointer. Photos zoom slightly. None of this happens with reduced motion or on touch screens.
- Gallery photos now sit on soft tiles with the caption below. Each photo opens large in a dialog, with previous and next buttons, arrow keys, Esc or a click outside to close, a count ("3 / 5") and focus back on the photo after closing. The count follows the active filter. Filtering makes the shown photos rise in one after another.
- Dev sites changed the same way; the /products pages were backed up first.

**Styleiin Group: audit and home banner.**
- Audit: 8 pages, all 200, one h1 each, titles and descriptions set. No broken links, no image without a description, no horizontal scroll at 375 px, no coloured panels touching.
- The home page opening now has a photo banner, like India and SHYPL: the gate of Unit 1 at Ghiloth Industrial Area, where both Group companies are. The share image was not used: it is two photos side by side at 1200 × 630, too small for a banner. Changed in the package and on the dev site.
- /quality-innovation had an 85-character search description. It now names the four products in development (155 characters).
- Left as is: the home page's "Technology partners" logos are the same widget as on /technology-partnerships.

**Official brand on all three sites.** The client supplied the official logos. Colours are taken from the logo files.
- Colours (all three sites):
  - charcoal `#373435` for headings, text and dark panels;
  - red: `#FF0000` in the logo. Buttons and links use `#E00000`, a slightly deeper red, so that white text on red and red text on white stay readable (4.5:1; pure red is 4.0:1);
  - greys `#8C8889` / `#C9C6C7`, muted text `#6B6768`, borders `#E3E1E2`.
- Logos (Website settings → Logo / Logo on dark):
  - Styleiin India and Styleiin Group: the STYLEIIN wordmark;
  - SHYPL: STYLEIIN | HYAP, the joint venture logo with the car.
  - Each site has a version for light backgrounds (the header) and one for dark backgrounds (the footer), where the charcoal letters are white and the red stays red. The files are transparent PNGs, cropped, 160 px tall, in `deploy/site-packages/<site>/media/brand/`. They were made from the supplied files (a PNG and a WebP). Ask the client for SVG originals for the sharpest result.
  - The header shows the logo 42 px tall (32 px on phones); the site name stays in the image's alt text.
- Fonts: Styleiin India now uses the SHYPL fonts (Sora 600 headings, Inter body). SHYPL is unchanged. Since 29 Dec 2026 Styleiin Group uses them too (it had Playfair Display and Manrope), and the text size and line heights are the same on all three sites.
- Packages may now set `website.logo_url` and `website.logo_dark_url` to images in the package (`pkg:media/…`). Like the share image, they apply only with "Replace everything", and the site name becomes the image description.
- Showcase with a red brand: the glows on dark panels and the footer are quieter (red at 34–48% instead of 72–90%), and the highlighted headline word is a clear red, not pink.
- Applied to the three dev sites. Settings backups: `redesign-backup/<site>-settings-before-brand.json` in the session scratchpad.

**5% shadow (Showcase, all sites).** Panels (hero, grey and dark sections, call to action, footer, figures strip), cards (image, product, partner and feature cards) and the capability tabs carry a 5% black shadow: `0 1px 3px` and `0 12px 32px -8px`, both at `rgb(0 0 0 / .05)`. A call to action inside a dark section gets no second shadow. Token: `--sc-shadow` in `themes/showcase.css`.

**SHYPL capabilities: 10 became 8.** Deck B lists the areas SHYPL works in (slide 3: ambient lighting components, metal forming, chemical etching, laser peeling, precision decorative parts) and the processes at the plant (slide 6: photo chemical etching, press forming, injection molding, screen printing, laser peeling, ambient light assembly). The old list took both, so two pairs named the same work. Metal forming is done only by press forming (slides 16, 17, 21, 23).
- "Ambient Lighting Components" + "Ambient Light Assembly" became **Ambient Light Assembly**.
- "Metal Forming" + "Press Forming" became **Press Forming**.
- The /capabilities page now says "Eight capabilities".
- Changed in the package and on the dev site. On a site that already imported the old list, delete "Ambient Lighting Components" and "Metal Forming" under Manufacturing > Capabilities (an import adds and updates, it never deletes).

**Unit photo descriptions.** The unit photos on all three sites had descriptions made from the file name (for example "Styleiin india narela"). The facility rows in the packages now carry the written descriptions, and the dev sites were corrected. A test checks that every unit, capability or partner photo in a package has a description that is not its file name.

**Panel spacing (Showcase).** Two coloured sections in a row (grey, dark, brand or gradient) now keep the frame gap between them, the same as at the window edge and above the footer. Before, a grey section and a dark call to action touched. The footer's glow is quieter (40%), so a dark call to action and the footer below it read as two different panels.

**UI/UX audit fixes (2026-12-15, all three sites).** An audit of 27 pages at 1366 and 375 px (contrast, names, headings, tap sizes, forms, menu, keyboard) found the basics sound (all text AA, sorted headings, labelled forms, no side scroll). Fixed:
- **Opening screen.** On a 1366 × 657 laptop the home hero buttons were below the fold on all three sites (the hero was about 1,000 px tall). A photo hero is now as tall as the window below the header, its padding and heading scale with the window's height as well as its width, and the heading may run to 13em. Buttons are now on screen at 1280 × 600, 1366 × 657, 1536 × 730, 1920 × 950 and 768 × 900, and on phones from 700 px tall.
- **Inner page headers** were 528 px tall for a title and a line; now about 390 px (title up to 4rem, less padding), so the content starts on screen.
- **Ghost frame.** The 5% shadow was also drawn on the hero's section, a square box around the rounded hero panel on every inner page. The hero section no longer gets it.
- **Tap sizes.** Footer links are at least 24 px tall everywhere (44 px on touch screens, as before); gallery filter buttons 44 px on touch screens; slide dots have a 24 px tap area.
- **Mobile menu.** While it is open, the page behind it is inert, so Tab stays in the menu instead of landing on hidden links; following a menu link closes it.
- **Scroll motion and keyboards.** Parts that rise in on scroll were hidden with `visibility: hidden` until reached, so Tab skipped them and screen readers did not read them. They now start at opacity 0 only, stay in the Tab order, and show at once when focused.
- **Gallery lightbox.** Focus returns to the photo last shown after closing, and the enlarged photo picks a large copy, not the tile's.
- **Slideshows** (gallery slider and builder slider, when they change slides on their own) have a pause button, and the gallery slider also pauses while focused, like the builder one. Slides out of view are hidden from screen readers and Tab. No page uses an automatic slideshow today.
- **Small print.** Company line under a figure .875rem, "Source:" lines .8125rem.
- **Smaller photos for phones.** Uploaded JPEG/PNG photos 600 px wide or more get WebP copies at 480, 960 and 1600 px (only below the original's width) plus one at the original's width (at most 2400), next to the original (`…-w960.webp`). `Ui::img` lists them in `srcset` (`sizes="auto, …"` for lazy pictures, `100vw` for the hero), so a phone gets the Group hero at 31 KB instead of 271 KB. The original stays the fallback and is never changed. Copies are made on upload and import (local storage only; S3/R2 files are served as they are), removed with the original, and made again on rename. `php bin/console media:variants` makes them for earlier uploads (run once after updating; see the deployment guide, §14). Rotated camera photos (EXIF orientation) are copied upright. Without WebP in GD, nothing changes. Dev sites: 110 photos, 336 copies.

**Tests:** 169 passed (new: `ImageVariantsTest.php`: copies and srcset, small pictures and copies of copies skipped, rotated photos). Earlier count: 166 (new: Media cards rendering in `MotionTest.php`). Earlier count: 165 (new: package logos in `SiteImportTest.php`, official brand per package in `SitePackagesTest.php`, photo descriptions in `SitePackagesTest.php`, accordion rendering in `MotionTest.php`, connecting-lines switch in `ManufacturingWidgetsTest.php`). Earlier count: 161 (new: the Showcase theme test in `ThemeModulesTest.php`, the package theme import test in `SiteImportTest.php` and the capability panel test in `ManufacturingWidgetsTest.php`). PHP lint: 336 files, no errors.

## Admin audit fixes and real photographs only (15 Dec 2026)

**Admin fixes.** Everything from `08-ADMIN-PANEL-AUDIT.md` is fixed. The status of each item is listed at the top of that report. In short:
- **Custom scripts** need their own permission, `marketing.scripts`. Only Super Admin holds it by default.
- **New sections and builder elements** start with bracket placeholders, not sample claims.
- **Builder:** an element hidden on all three devices is not rendered on the website.
- **Product form:**
  - In showcase mode it hides the software fields and folds prices and variants away.
  - It shows every error at once.
- **Tests** no longer leave files in `storage/uploads`.
- **Admin header on phones:** it shows the full website name.
- **Subtitles** name the website, not the market.
- **Leads:** same-second timeline entries are sorted by id. (A reason for a lost lead stays optional, by decision.)
- **Redirects:** reserved paths are refused as redirect sources, and their 404s are not logged.
- **Placeholder-only fields** get an `aria-label`.
- **Restore:** a success message is shown when the sign-in survives the restore.
- **Search** also covers manufacturing records and media, and its page has its own search box.

**Real photographs only.** None of the building photos in `Company Images/` is used any more, because they show signs of digital generation:
- the Ghiloth gate address is garbled;
- the Narela number plates are unreadable;
- the Kirti Nagar signboard cannot be read;
- the reception sign reads "STYLEIN | H?AP".

What changed:
- **Packages:** the photos are removed from all three packages.
- **Page images:** where a page showed a building, it now shows a real product photograph from the company profiles:
  - Group: hydrographic trims, the switch panel, the door trim set, the SHYPL speaker grill and the door sill guard.
  - Styleiin India: hydrographic trims and the switch panel.
  - SHYPL: the speaker grill and door sill guard.
- **Facility records** have no photo.
- **SHYPL "At the site"** (manufacturing facility page) is now text only.
- **Share images** are new 1200 × 630 images made from the same product photographs.

On the dev sites:
- The packages were imported again with "Replace everything".
- Records were published with the local script.
- The old building photos and their copies were deleted from each media library and from disk.

Backups are in the session scratchpad: `redesign-backup/real-images/` (packages, site uploads, the three databases, docs).

**Questions for the client:** original, unedited photographs of each unit's gate or building and of the SHYPL reception. They will be checked before use.

**Public header.** With a long menu (Styleiin Group) on a screen just over 1024 px wide, the Contact button was pushed 55 px past the edge. `site.js` now folds the menu into the menu button whenever it does not fit beside the logo.

**Checks:**
- Tests: **174 passed, 0 failed**. The 5 new tests are in `tests/integration/AdminFixesTest.php`.
- PHP lint: 337 files, no errors. All five JS files pass `node --check`.
- Browser check:
  - Marketing page as Super Admin.
  - Product form in showcase mode, including errors.
  - Search for manufacturing records and media.
  - Phone header at 390 px.
  - Group home and manufacturing presence at 1024 and 1400 px.
  - SHYPL about and facility pages.

## Website content without importing (29 December 2026)

The three websites now load straight from `deploy/site-packages/`, so nothing has to be built, downloaded or uploaded: in the installer, in Admin → Sites → Add a site, and with **Load content** in Admin → Sites. Code: `App\Services\SitePackages` (build and load), `Auth::actAs` (installer and command line only), `bin/console content` and `content:load`. The release ZIP carries the content. Site import stays for packages from elsewhere.

- Checked on a clean copy made from the release ZIP: three sites installed through the forms, 28 pages and 226 images all answered 200.
- Loading again keeps the photos already stored; before, every import stored a second copy.
- Records still arrive as unverified drafts, and a running site is never changed until an administrator asks for it.
- Group site: "What each partner brings" (Technology partnerships) is now four boxes, 2 × 2.
- Tests: `tests/integration/SiteContentTest.php`.
