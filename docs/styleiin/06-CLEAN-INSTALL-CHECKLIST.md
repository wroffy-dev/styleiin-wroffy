# 06 — Clean-install test checklist

Run this on an **empty** installation before going live, and again after any
large update. It proves that the three site packages work on a fresh server
without anything left over from development.

- Primary site (runs the admin): **Styleiin Group**.
- Added sites: **Styleiin India** and **SHYPL**.
- Each site has its own empty database.

Mark each line ✅ / ❌ and note what you saw. Phase 10's results are in
`05-CENTRALISED-ADMIN.md` → "Phase 10 — status".

## A. Upload and install the primary site

| # | Check | Expected |
|---|---|---|
| A1 | Upload the code, without `storage/installed.php`, `storage/sites/`, uploads, backups or `deploy/site-packages/dist/` | Only tracked files on the server |
| A2 | Open the Group domain | Redirects to `/install`; the server checks are all green |
| A3 | Install with profile **Corporate**, theme **Corporate group**, website name **Styleiin Group**, an empty database, a new admin and a custom login path | "Installed" page; the encryption key is shown once (save it) |
| A4 | Public homepage before any import | "Page not found" in the site's theme: the corporate profile adds no demo pages, products, posts or invented contact details |
| A5 | Sign in at the custom login path | MFA setup is required before the admin opens |
| A6 | `/admin` on the default login path `/login` (if a custom one was chosen) | 404 |

## B. Add the other two sites (Admin → Sites → Add)

| # | Check | Expected |
|---|---|---|
| B1 | Add **Styleiin India**: its domain, an empty database, theme **Industrial India** | Site created, migrations applied, staff copied |
| B2 | Add **SHYPL**: its domain, an empty database, theme **Tech SHYPL** | As B1 |
| B3 | Try to add a site with the Group's database | Refused: the database belongs to another site |
| B4 | Open each new domain | A blank corporate site in its own theme; no demo content |
| B5 | `/admin` and the login path on the India and SHYPL domains | 404 (admin answers only on the primary domain) |

## C. Import each package (Admin → Site import, site selected in the switcher)

| # | Check | Expected |
|---|---|---|
| C1 | Build the packages: `php deploy/site-packages/build.php <domain>` | Three zips in `deploy/site-packages/dist/` |
| C2 | Import `styleiingroup.com.zip` into Group with **Replace the site** | 8 pages published, form, menus, header and footer; no warnings |
| C3 | Import `styleiin.com.zip` into India with **Replace the site** | 10 pages; manufacturing records arrive as unverified drafts |
| C4 | Import `shypl.in.zip` into SHYPL with **Replace the site** | 9 pages; as C3 |
| C5 | Settings after import | Site names "Styleiin Group", "Styleiin India", "SHYPL"; India and SHYPL legal names exact, Group none; smooth scrolling on; each site's default share image set |
| C6 | Import a package again | Same pages replaced, not duplicated; images reused, not stored twice |

## D. Verify and publish the facts (Admin → Manufacturing)

| # | Check | Expected |
|---|---|---|
| D1 | Before verification | Facility, partner and milestone widgets show nothing on the public site |
| D2 | A user **without** `manufacturing.verify` cannot publish an unverified record | Refused |
| D3 | Super admin verifies and publishes the records the client has confirmed | They appear on the public pages |
| D4 | Certifications | None are imported; the certification widget shows nothing |

## E. Public site, per domain

| # | Check | Expected |
|---|---|---|
| E1 | Every page in the sitemap returns 200 | 8 / 10 / 9 pages |
| E2 | `sitemap.xml` | Only that site's published pages, on that site's own domain |
| E3 | `robots.txt` | Blocks `/admin`, `/preview`, `/forms/`, `/auth`; points at the site's own sitemap |
| E4 | Head of each page | Title, description, canonical, `og:image` + alt text, X/Twitter tags, page JSON-LD |
| E5 | Organization JSON-LD | India and SHYPL `legalName` exact; Group without one |
| E6 | Placeholders | Every unconfirmed fact shows "[To be confirmed: …]"; no invented contacts, customers or certificates |
| E7 | Joint venture | SHYPL shows 55% Styleiin India / 45% Hon Yu, nowhere different |
| E8 | Facilities | Each site shows only its own facilities |
| E9 | Future products | Only on Styleiin India's Future products page, labelled "In development" |
| E10 | Enquiry form | A test enquiry is accepted and lands under that site's Enquiries only |
| E11 | Responsive | No horizontal scrolling at 390, 1024 and 1440 px |
| E12 | Unknown address | 404 page in the site's theme |

## F. Isolation between the sites

| # | Check | Expected |
|---|---|---|
| F1 | Media | An image uploaded on one site is not served on another site's domain |
| F2 | Enquiries | A submission on one site is not listed on another |
| F3 | Staff | One account signs in once and switches between the sites it has access to |
| F4 | A user without access to a site | Cannot switch to it or open its records |

## G. Operations

| # | Check | Expected |
|---|---|---|
| G1 | Admin → Backups on each site | A backup completes and holds only that site's database and media |
| G2 | Cron URL (`/cron/run?key=…`) | Runs the scheduled work for every site |
| G3 | Admin → Settings → System → Apply updates | Migrates every site's database |
| G4 | `storage/` is not reachable over the web | 403/404 for `/storage/installed.php` and the backups folder |
