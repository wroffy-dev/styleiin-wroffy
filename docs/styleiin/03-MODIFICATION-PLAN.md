# 03 — Modification plan, database impact and file-by-file plan

> **Updated 2026-12-08:** the admin is now centralised — one installation serves all three
> domains, each with its own database. See `05-CENTRALISED-ADMIN.md`. Read "installation"
> below as "site"; Phase 3 is split into 3A (multi-site core) and 3B (branding, modules, themes).

## Guiding decisions

1. **One codebase, three installations.** The code deployed to `styleiingroup.com`,
   `styleiin.com` and `shypl.in` is byte-identical. What differs lives in each
   installation's own database and `storage/`: settings (brand, theme, contacts, SEO
   defaults), pages, media, menus, forms, enquiries, users. Upgrading = upload the same
   release to three folders and press *Apply updates* in each admin.
2. **No shared state.** No shared DB, session, cookie domain, storage folder, key or cron.
   Cross-links between the sites are ordinary outbound links.
3. **Different identities without forked code.** A per-installation **site theme** setting
   (`corporate-group`, `industrial-india`, `tech-shypl`) selects a theme layer
   (`public/assets/css/themes/<theme>.css`) on top of the existing token system. Layouts
   (hero composition, section rhythm, grids) differ because each site's pages are built
   from different builder layouts and widget variants — not one template with names swapped.
4. **Content arrives as a site package** per domain (`deploy/site-packages/<domain>/`),
   imported through the existing *Site import* (draft first, then publish after review).
   This keeps company content out of the shared code and inside each site's DB.
5. **Hide, don't delete.** Irrelevant modules are switched off per installation.
6. **Verified content only.** Unconfirmed facts render as clearly marked placeholders
   and are kept out of published pages until confirmed (see `04-CONTENT-INVENTORY.md`).

---

## Phase map

| Phase | Deliverable | Gate |
|---|---|---|
| 1 | Audit, dependency map, this plan, content inventory | ✅ this document set |
| 2 | Branch `styleiin/corporate-sites` + git bundle backup | ✅ done locally (not pushed) |
| 3 | Admin branding, module switches, site theme setting, corporate seeder profile | lint + tests |
| 4 | Manufacturing data modules + 12 builder widgets | lint + tests (unit + integration for each widget's cleaning/rendering) |
| 5 | Styleiin Group theme + page layouts (package) | visual review 1440 / 1024 / 390 |
| 6 | Styleiin India theme + page layouts (package) | visual review |
| 7 | SHYPL theme + page layouts (package) | visual review |
| 8 | Content + optimised images in each package | client sign-off on placeholders |
| 9 | SEO fields, schema, sitemap check, responsive QA | Lighthouse ≥ 90 SEO/A11y |
| 10 | Install each package on a clean install, test independently | test checklist |
| 11 | cPanel/Plesk deployment guide (per domain) | — |
| 12 | Deploy + verify (needs hosting access) | client go-live approval |

---

## Database impact assessment

All changes are **additive** (new tables, new nullable/defaulted columns, enum extensions).
No column is dropped or renamed, so existing installs and the existing test suite keep
working. A backup is taken before *Apply updates* (Admin → Backups → Create) on any
installation that already has data.

### `0009_corporate.sql`

```sql
-- Manufacturing content (per installation; each site fills only what it needs)
CREATE TABLE capabilities (
  id, name, slug UNIQUE, summary TEXT, description MEDIUMTEXT,
  icon VARCHAR(60), image_id → media, process_steps JSON,      -- [{title, text, image}]
  lifecycle ENUM('CURRENT','FUTURE') DEFAULT 'CURRENT',
  status ENUM('DRAFT','PUBLISHED','ARCHIVED'), sort_order,
  seo_title, seo_description, created_at, updated_at, deleted_at
);
CREATE TABLE manufacturing_units (
  id, name, code, slug UNIQUE, address TEXT, city, state, pincode, country,
  site_area_sqm DECIMAL(12,2) NULL, land_area_sqm DECIMAL(12,2) NULL,
  built_up_area_sqm DECIMAL(12,2) NULL, workforce INT NULL,
  processes JSON, image_id → media, gallery_ids JSON, map_url,
  status, sort_order, verified TINYINT(1) DEFAULT 0, created_at, updated_at
);
CREATE TABLE technology_partners (
  id, name, country, logo_id → media, website_url, process_area,
  description TEXT, since_year SMALLINT NULL, status, sort_order,
  verified TINYINT(1) DEFAULT 0, created_at, updated_at
);
CREATE TABLE certifications (
  id, name, standard, issuing_body, certificate_no, holder_entity,
  valid_from DATE NULL, valid_until DATE NULL, image_id → media, document_id → media,
  verified TINYINT(1) DEFAULT 0,             -- unverified rows can never be PUBLISHED
  status, sort_order, created_at, updated_at
);
CREATE TABLE milestones (
  id, year SMALLINT, month TINYINT NULL, title, description TEXT,
  image_id → media, status, sort_order, created_at, updated_at
);

-- Products: lifecycle so future products stay separate; showcase mode hides prices
ALTER TABLE products ADD COLUMN lifecycle ENUM('CURRENT','FUTURE') NOT NULL DEFAULT 'CURRENT',
                     ADD KEY idx_products_lifecycle (lifecycle, status);

-- Page SEO completeness
ALTER TABLE pages ADD COLUMN no_follow TINYINT(1) NOT NULL DEFAULT 0,
                  ADD COLUMN twitter_title VARCHAR(255) NULL,
                  ADD COLUMN twitter_description TEXT NULL,
                  ADD COLUMN twitter_image_id BIGINT UNSIGNED NULL,
                  ADD COLUMN schema_type VARCHAR(40) NULL;   -- WebPage | AboutPage | ContactPage | CollectionPage
```

Indexes on every FK and on `(status, sort_order)`; FKs to `media` use `ON DELETE SET NULL`.
Settings additions (no schema change — JSON settings groups): `website.site_theme`,
`website.admin_accent`, `modules.*` switches, `catalogue.showcase_mode`, `website.legal_name`.

New permissions (synced automatically by `Permissions::sync`):
`manufacturing.view`, `manufacturing.edit`, `manufacturing.delete`, `certifications.verify`.

---

## The 12 manufacturing widgets (Phase 4)

All live in a new builder category **Manufacturing**, use the existing `Controls`
types (repeaters, image, url, select, slider, colour, typography) so `Layout` cleaning
and `Style` CSS generation apply unchanged, and get the automatic Advanced tab
(spacing, motion, custom CSS, **hide on desktop / tablet / mobile**). Responsive
controls use the existing `responsive => true` mechanism.

| # | Widget type | Data source | Notes |
|---|---|---|---|
| 1 | `facility_showcase` | `manufacturing_units` (pick units) or manual | Address, area, workforce, processes, photo; layouts: split / cards / map-list |
| 2 | `product_showcase_grid` | products (category, lifecycle filter) | No prices; badge for Future products |
| 3 | `automotive_gallery` | repeater of images + captions | Filterable by tag, lightbox, keyboard accessible |
| 4 | `process_timeline` | repeater, or a capability's `process_steps` | Horizontal on desktop, vertical on mobile (e.g. SS DSG flow) |
| 5 | `industrial_stats` | repeater (value, unit, label, source note) | Count-up respects `prefers-reduced-motion`; source note required |
| 6 | `partner_logos` | `technology_partners` or manual | Grid / marquee; greyscale→colour on hover |
| 7 | `jv_ownership` | manual (two partners, percentages) | Accessible SVG bar/donut; validates total = 100 |
| 8 | `certification_showcase` | `certifications` where verified | Unverified rows never render on the public site |
| 9 | `company_timeline` | `milestones` or repeater | Year rail, alternating editorial layout |
| 10 | `capabilities_explorer` | `capabilities` | Tabbed / hover-reveal interactive panel, works without JS |
| 11 | `product_comparison` | 2–4 products or manual columns | Spec rows from product `specs` |
| 12 | `video_hero` | MP4/WebM from media + poster | Muted autoplay loop, poster fallback, pauses under reduced motion, overlay + headline + CTAs |

---

## File-by-file development plan

### Phase 3 — CMS and admin branding

| File | Change |
|---|---|
| `app/Services/Settings.php` | Add `site_theme`, `legal_name`, `admin_accent`, `admin_logo_url`; new `modules` group; `catalogue.showcase_mode` |
| `app/Services/Modules.php` *(new)* | `enabled(string $module): bool`; module → route prefixes map |
| `app/Services/AdminNav.php` | Filter items by `Modules::enabled`; relabel Leads → "Contact enquiries"; add Manufacturing group (Phase 4) |
| `app/Http/AdminController.php` | Guard: 404 for routes of a disabled module |
| `views/admin/settings/index.php` | "Modules" and "Theme" panels |
| `views/layouts/admin.php`, `views/layouts/auth.php` | Logo, accent colour, legal name on sign-in |
| `public/assets/css/admin.css` | Accent via CSS variable |
| `app/Services/BrandStyle.php` | Theme class on `<body>`, add fonts (e.g. Inter Tight, Sora, Manrope already present) |
| `views/layouts/site.php` | Load `themes/<theme>.css`, `data-theme` attribute |
| `public/assets/css/themes/{corporate-group,industrial-india,tech-shypl}.css` *(new)* | Theme layers |
| `database/Seeder.php` | `--profile=corporate`: India market only, no SaaS demo; installer checkbox |
| `views/install/form.php`, `app/Services/Installer.php` | "Corporate website (no demo content)" option, theme choice |
| `tests/unit/ServicesTest.php`, `tests/integration/AuthorizationTest.php` | Module guard + nav filtering tests |

### Phase 4 — Manufacturing modules and widgets

| File | Change |
|---|---|
| `database/migrations/0009_corporate.sql` *(new)* | As above |
| `app/Core/Permissions.php` | 4 new permissions; add to Admin and Content & Marketing roles |
| `app/Services/Manufacturing.php` *(new)* | Queries for units, partners, certifications (verified-only on site), milestones, capabilities |
| `app/Http/Controllers/Admin/{Capability,ManufacturingUnit,TechnologyPartner,Certification,Milestone}Controller.php` *(new)* | CRUD, bulk, audit, validation through `Validator` |
| `views/admin/manufacturing/*` *(new)* | List + edit views using `App\Http\Form` helpers |
| `app/routes.php` | Admin routes for the five modules |
| `app/Builder/Elements.php` | `manufacturing` category + 12 definitions |
| `app/Builder/Controls.php` | Pickers `units`, `partners`, `certifications`, `capabilities` (validated ids) |
| `views/builder/widgets/*.php` (12 new) | Widget views in plain PHP, every value escaped with `e()` |
| `public/assets/js/site.js` | Gallery lightbox, timeline, explorer, counters, video hero (progressive enhancement) |
| `public/assets/js/builder.js` | Picker controls for the new data sources |
| `public/assets/css/site.css` | Base widget styles (themes restyle them) |
| `app/Http/Controllers/Admin/ProductController.php`, `views/admin/products/edit.php` | Lifecycle field; hide pricing in showcase mode |
| `app/Services/Seo.php` | Product schema without offers in showcase mode; Organization `legalName` |
| `tests/unit/BuilderTest.php`, `tests/integration/BuilderTest.php`, new `ManufacturingTest.php` | Cleaning, rendering, verified-only, JV total = 100 |

### Phases 5–8 — Three sites

| Path | Content |
|---|---|
| `deploy/site-packages/styleiingroup.com/` | manifest.json, pages/*.json (Home, About, Ecosystem, Journey, Manufacturing Presence, Technology Partnerships, Quality & Innovation, Contact), header/footer templates, menus, contact form, optimised media |
| `deploy/site-packages/styleiin.com/` | Home, About, Products, Capabilities, Manufacturing Processes, Manufacturing Units, R&D, Technology Partners, Future Products, Contact |
| `deploy/site-packages/shypl.in/` | Home, About SHYPL, Joint Venture, Solutions, Products, Manufacturing Capabilities, Manufacturing Facility, Quality & Certifications, Contact |
| `deploy/site-packages/build.php` *(new, CLI)* | Zips a package folder into the import format |
| `SiteImport.php` | Extend the manifest with `capabilities`, `units`, `partners`, `certifications`, `milestones`, `products` sections |

### Phases 9–11

| File | Change |
|---|---|
| `app/Http/Controllers/Admin/PageController.php`, `views/admin/pages/edit.php`, builder settings dialog | New SEO fields |
| `views/layouts/site.php` | `og:image:alt`, `twitter:title/description/image`, page-level nofollow |
| `app/Http/Controllers/Site/SeoController.php` | Sitemap: capabilities/units if given public URLs |
| `docs/styleiin/DEPLOYMENT-CPANEL-PLESK.md` *(new)* | Per-domain install, docroot, DB/user per site, PHP extensions, SSL, cron, backups, update procedure |

---

## Risks

| Risk | Mitigation |
|---|---|
| No local MySQL for integration tests (PHP 8.3 is installed; lint + unit tests run locally) | Add portable MariaDB, or rely on GitHub Actions CI (needs a push) |
| Unverified facts published | `verified` flags, placeholders, client sign-off list |
| Same Ghiloth plot claimed by Styleiin India Unit 1 and SHYPL | Client must define how the two are presented before Phases 6–7 content |
| Heavy images | Optimise before upload |
| Upstream repo keeps changing | Work on a branch; merge upstream regularly; additive migrations only |
| Shared hosting account compromise affects all three | Separate DB users, unique admin credentials, unique encryption keys, MFA on |
