# 07 — Deployment guide: cPanel and Plesk, per domain

This guide puts the three websites live from one hosting account:

- **styleiingroup.com**: Styleiin Group. It is the primary site and runs the admin.
- **styleiin.com**: Styleiin India Private Limited.
- **shypl.in**: Styleiin Hon Yu Private Limited (SHYPL).

All three domains share **one copy of the code**. Each has **its own database**. The
domain a visitor opens decides which site they see. The admin, sign-in and MFA
work on `styleiingroup.com` only.

> These steps follow the standard cPanel and Plesk screens. Menu names move a
> little between versions and hosts. If a screen looks different, look for the
> same setting by name. Everything after the files are uploaded (installer,
> admin, imports) has been run end to end on a clean copy built from the
> release ZIP (Phase 10–11).

---

## 1. What you need before you start

| Item | From | Notes |
|---|---|---|
| Hosting control panel login (cPanel or Plesk) | Host / client | One account or subscription for all three domains |
| DNS access for all three domains | Domain registrar / client | Or the host's name servers already set |
| PHP **8.1 or newer** (8.3 recommended) with `pdo_mysql`, `sodium`, `mbstring`, `fileinfo`, `curl`, `zip`, `dom`, `openssl` | Host | The installer checks each one |
| MySQL 8+ or MariaDB 10.6+ | Host | Three empty databases (step 4) |
| SSL for each domain and its `www.` form | AutoSSL / Let's Encrypt | Free on both panels |
| SMTP mailbox (host, port, user, password, from address) | Client / host | For enquiry notifications. Without it, enquiries are stored but no email is sent |
| Who receives enquiries, per site | Client | Set per site after import |
| Answers to the open content questions | Client | `04-CONTENT-INVENTORY.md`, section B. Until then the "[To be confirmed: …]" placeholders stay visible |
| The old websites' main addresses, if those domains already have a site | Client / current site | To add redirects before DNS moves (step 12) |

## 2. The plan for each domain

| | styleiingroup.com | styleiin.com | shypl.in |
|---|---|---|---|
| Role | **Primary**: admin, sign-in, MFA | Added site | Added site |
| Created by | the installer (`/install`) | Admin → Sites → Add | Admin → Sites → Add |
| Site key | `main` (set by the installer) | `india` | `shypl` |
| Site name | Styleiin Group | Styleiin India | SHYPL |
| Theme | Corporate group — editorial | Industrial — precision manufacturing | Technology — engineering innovation |
| Database (example names) | `<prefix>_sgroup` | `<prefix>_sindia` | `<prefix>_shypl` |
| Website content to choose | `styleiingroup.com` | `styleiin.com` | `shypl.in` |
| Canonical address | `https://styleiingroup.com` | `https://styleiin.com` | `https://shypl.in` |

The canonical address decides **www or no www**. The other form is accepted and
redirected to it automatically. The bare form is shown above; use
`https://www.…` instead if the client prefers it. Decide before installing,
because it ends up in the sitemaps.

## 3. Build the upload file (on your computer)

In the project folder:

```
php deploy/release.php deploy/dist/styleiin-release.zip
```

- **`styleiin-release.zip`** (about 22 MB) is the application together with the content of all three websites.
  - It has no tests, no internal docs, and no installation file, uploads, backups or logs.
  - It refuses to build if any of those slip in.
  - The command prints its SHA-256 hash. Note it if you want to check the upload.
- There is nothing else to upload or import. On a server with git, a clone of the repository works the same way.

## 4. Create the three databases

**cPanel → MySQL® Databases** (or **Database Wizard**):

1. Create the databases `sgroup`, `sindia` and `shypl`. cPanel adds the account prefix, e.g. `abc_sgroup`.
2. Create one database user with a strong password. Keep the password in a password manager.
3. Under **Add User To Database**, add the user to **each** of the three databases with **ALL PRIVILEGES**.

**Plesk → Websites & Domains → Databases → Add Database**, three times:

- On the first, create a user.
- On the other two, pick the same user. You can also create a user with
  **Access to all databases within the subscription** under **User Management**.

The host is usually `localhost`.

> Every site must have its **own** database. The admin refuses a database that
> already holds another site.

## 5. Choose where the files go

The folder the domains serve from is the **document root**. Two layouts work.
**All three domains must use the same document root.**

| | Layout A (preferred) | Layout B (when the root cannot be changed) |
|---|---|---|
| Where to extract the release ZIP | A folder **outside** the web root, e.g. `/home/<user>/styleiin/` | Directly in `public_html/` |
| Document root of all three domains | `…/styleiin/public` | `public_html` |
| How the private folders are protected | They are not under the web root at all | `public_html/.htaccess` sends every request into `public/` and refuses `app/`, `storage/`, `database/` … with 403 |
| Typical for | Plesk (always possible); cPanel addon domains | cPanel, when styleiingroup.com is the account's main domain |

Layout B depends on Apache reading `.htaccess` (`AllowOverride`, `mod_rewrite`).
cPanel's Apache does this by default. Step 13 checks it.

## 6A. cPanel

1. **PHP version.**
   - Open **MultiPHP Manager** (or **Select PHP Version** on CloudLinux).
   - Set PHP 8.3, or at least 8.1, for styleiingroup.com.
   - On CloudLinux, tick the extensions listed in step 1 if any are off.
2. **Upload.**
   - **File Manager** → the folder from step 5 → **Upload** `styleiin-release.zip` → right-click → **Extract**.
   - Delete the ZIP afterwards.
   - Turn on **Settings → Show Hidden Files** and check that `.htaccess` (root and `public/`) and `public/.user.ini` exist.
3. **The primary domain's document root.**
   - **Layout A:** open **Domains**. If styleiingroup.com's document root can be edited, set it to `styleiin/public`. If it cannot, use Layout B.
   - **Layout B:** nothing to change.
4. **Add the other two domains.**
   - **Domains → Create A New Domain** → `styleiin.com`.
   - **Layout B:** keep **Share document root (/home/<user>/public_html) with "styleiingroup.com"** ticked.
   - **Layout A:** untick it and enter the same document root as the Group, `styleiin/public`.
   - Repeat for `shypl.in`.
   - On older cPanel, adding them as **Aliases** (parked domains) does the same thing.
5. **SSL.**
   - **SSL/TLS Status** → select the three domains and their `www.` forms → **Run AutoSSL**.
   - It succeeds only once DNS points at this server (step 12). Until then, the sites can be tested over plain http.
6. **Force HTTPS.** Under **Domains**, switch **Force HTTPS Redirect** on for each of the three domains once their certificates are issued.
7. **Upload size.**
   - Packages and backups are uploaded as one ZIP of up to about 1.5 MB, and the limit is set to 256 MB.
   - `public/.user.ini` sets it. If the host ignores that, set `upload_max_filesize` and `post_max_size` in **MultiPHP INI Editor**.
8. **Cron.** See step 10.

## 6B. Plesk

1. **PHP.**
   - Open **Websites & Domains → styleiingroup.com → PHP Settings** (or **Hosting & DNS → PHP**).
   - Set PHP 8.3 (or ≥ 8.1), **FPM application served by Apache**. Keep the default `open_basedir`.
2. **Upload.**
   - **Files** → the subscription's home (`/var/www/vhosts/styleiingroup.com/`) → create the folder `styleiin`.
   - Upload `styleiin-release.zip` there → **Extract Files**. Delete the ZIP afterwards.
3. **Document root.** Open **Hosting Settings** (Hosting & DNS → Hosting) and set **Document root** to `styleiin/public` (Layout A).
4. **Add the other two domains.**
   - **Add Domain** → `styleiin.com`, in **the same subscription**, with the document root `styleiin/public`.
   - Repeat for `shypl.in`.
   - **Do not use a domain alias** unless its "Redirect with the HTTP 301 code" option is **off**. That option would send every visitor to the Group site.
   - If this Plesk version refuses a document root that another domain already uses, add `styleiin.com` and `shypl.in` as **domain aliases** of styleiingroup.com instead, with that 301 option **off**. Step 13 confirms each domain shows its own site.
5. **SSL.**
   - **SSL/TLS Certificates → Let's Encrypt** on each domain. Include the `www.` form.
   - In **Hosting Settings**, tick **Permanent SEO-safe 301 redirect from HTTP to HTTPS**.
6. **Upload size.** The same values as cPanel step 7, under **PHP Settings**, if `.user.ini` is ignored.
7. **Cron.** See step 10.

## 7. Install the primary site

Open the Group domain. Before DNS moves, use the host's temporary address or
your computer's hosts file. It goes to **`/install`**, and every server check
must be green.

| Field | Value |
|---|---|
| Website address | `https://styleiingroup.com`. Use the real domain, even when testing through a hosts file |
| Website name | `Styleiin Group` |
| Database | `<prefix>_sgroup`, the user and password from step 4, host `localhost` |
| Your admin account | The client's main administrator: name, a mailbox they read, and a strong password (10+ characters, upper and lower case, a number) |
| Admin sign-in address | Something not guessable, e.g. `/styleiin-team`. `/admin` itself stays hidden (404) |
| Timezone | `Asia/Kolkata` |
| Website content | **styleiingroup.com** |
| Kind of website | **Corporate website — no demo content** |
| Theme | **Corporate group — editorial** |

After clicking **Install**:

1. **Copy the encryption key** shown once into the client's password manager. It is needed to move the site to another server.
2. Go to the sign-in address and sign in with email and password. The authenticator step is **off by default**; turn it on under **Admin → Website settings → System → Sign-in security** (it applies to all three sites). Then scan the QR code, enter the code, and **save the recovery codes**.
3. The Group website is live already. With "Start empty" the homepage would show "Page not found" until content is loaded in Admin → Sites.

## 8. Add the two other sites

**Admin → Sites → Add a site**, once for each:

| Field | Styleiin India | SHYPL |
|---|---|---|
| Key | `india` | `shypl` |
| Site name | `Styleiin India` | `SHYPL` |
| Address | `https://styleiin.com` | `https://shypl.in` |
| Other domains | Leave empty. The www form is added automatically | Leave empty |
| Website content | **styleiin.com** | **shypl.in** |
| Theme | Leave as it is: it comes from the content | Leave as it is |
| Database | `<prefix>_sindia` and the user from step 4 | `<prefix>_shypl` and the user from step 4 |

Each site gets its tables, permissions, the staff accounts and its content automatically. Adding one can take a minute.
On the India and SHYPL domains, `/admin` and the sign-in address show "not
found". That is intended.

## 9. Check the content and publish the facts

**Admin → Sites → Website content in this version** shows "Up to date" for all three sites. If a load was cut off, press **Load content** there; it is safe to repeat.

| Site | Expected result |
|---|---|
| Styleiin Group | 8 pages published; "Group enquiry" form; header and footer menus; 16 manufacturing records as drafts |
| Styleiin India | 11 pages; "Enquiry" form; 25 records as drafts |
| SHYPL | 9 pages; "Enquiry" form; 12 records as drafts |

Loading also sets:

- the site name;
- the exact legal name (India and SHYPL; none for the Group);
- the default share image and description;
- smooth scrolling.

**Facilities, partners, milestones and certificates stay hidden** until someone with the
*verify* permission checks each record against company records:

1. Open **Admin → Manufacturing → (type) → record**.
2. Tick **Verified** and set the status to **Published**.
3. Do this only for what the client has confirmed.

Publish a certificate only after checking it against the original: holder, standard and validity.

## 10. Cron (one job for all three sites)

One job every 5 minutes runs the scheduled work for **every** site:

- publishing scheduled content;
- clean-up;
- scheduled backups.

**Admin → Website settings → System** shows the exact command and URL for the server.

- **cPanel → Cron Jobs → Add New Cron Job**:
  - Common setting: *Once Per Five Minutes*.
  - Command: `cd /home/<user>/styleiin && /usr/local/bin/php bin/console cron > /dev/null 2>&1`. On Layout B, use `public_html` in place of `styleiin`.
  - If `/usr/local/bin/php` is an older PHP version, use the host's PHP 8 path, e.g. `/opt/cpanel/ea-php83/root/usr/bin/php`.
- **Plesk → Scheduled Tasks → Add Task**:
  - Choose **Run a PHP script**: `styleiin/bin/console` with the argument `cron` and PHP 8.3, every 5 minutes.
  - Or choose **Fetch a URL** with the address from Admin → System. That address contains a secret token, so keep it private.

## 11. Per-site settings after import

On each site, using the switcher:

- **Website settings → Email:** enter the SMTP details, then use **Send a test email**.
- **Who receives enquiries:** open **Admin → Forms → (the enquiry form)** and enter the addresses in **Also email these addresses**.
  - Leads are off on a corporate site, so this field is the simplest route.
  - The alternative is **Sales team addresses** together with **Email submissions of forms that do not create leads**, both in Website settings → Email.
- **Backups:** set **How often** (daily is recommended). Download a copy now and then and keep it off the server.
- **Contact details** (phone, email, address): enter them **only when the client confirms them**. Until then, the contact pages show the placeholder.
- **Staff:**
  - Add the other team members under **Admin → Staff**. Each must set up MFA at first sign-in.
  - Give each one access only to the sites they work on.

## 12. DNS and going live, per domain

For **each** domain, at the registrar or DNS host:

| Record | Name | Value |
|---|---|---|
| A | `@` | The hosting server's IP (cPanel: *General Information → Shared IP Address*; Plesk: *Hosting Settings*) |
| A (or CNAME to `@`) | `www` | Same IP |

Leave any existing **MX / mail records** as they are, unless the client is moving email too.

**If the domain already has a website:**

1. Before switching DNS, list its main addresses.
2. Add a 301 redirect for each in **Admin → SEO → Redirects** (on that site), to the matching new page.
3. Switch DNS.
4. Then run AutoSSL / Let's Encrypt and turn on the HTTPS redirect (cPanel steps 5–6, Plesk step 5).

**Cloudflare:** at launch, keep the records **DNS only** (grey cloud).

- If the orange-cloud proxy is wanted later, set SSL to **Full (strict)**, never "Flexible", which loops.
- Then enter Cloudflare in Admin → System → *Trusted proxy IPs*. That field takes exact IPs or `*`. Use `*` only if the server accepts web traffic from Cloudflare alone.

## 13. Checks after going live (each domain)

| Check | Expected |
|---|---|
| `http://domain/` and `http://www.domain/` | Redirect to the canonical `https://` address |
| Every menu page | Loads; the padlock shows a valid certificate |
| Response headers | `Strict-Transport-Security` present on https |
| `/storage/installed.php`, `/app/bootstrap.php`, `/database/`, `/.htaccess` | 403 or 404, never the file. **This proves Layout B's `.htaccess` is working** |
| `/install` | 404 |
| `/admin` | 404 on every domain while signed out; admin works only via the sign-in address on styleiingroup.com |
| `/robots.txt` | Lists that domain's own `https://…/sitemap.xml` |
| `/sitemap.xml` | Only that site's published pages, all on its own `https://` domain |
| Enquiry form on the Contact page | "Thank you!", the email arrives (after SMTP and step 11's recipients), and it is listed under that site only |
| A page shared on WhatsApp or LinkedIn | Shows that site's share image and title |
| Cron | Opening the cron address from Admin → System once returns a log with lines for `main`, `india` and `shypl`. After 10 minutes the panel's cron log shows no errors |

Then, for each domain:

1. Add the site to **Google Search Console** (Domain property, verified by a DNS TXT record).
2. Submit its `sitemap.xml`.

The full functional checklist is `06-CLEAN-INSTALL-CHECKLIST.md` (sections E–G).

## 14. Updating later

1. **Admin → Backups → Create** on each site, and download them.
2. Build a new `styleiin-release.zip` (step 3) and extract it **over** the existing folder.
   - The ZIP never contains `storage/installed.php` or anything under `storage/sites/`, so the installation, uploads and backups are kept.
   - Do not delete `storage/` before extracting.
3. **Admin → Website settings → System → Apply updates.** This migrates every site's database.
   - Once, after the update that added smaller photo copies (December 2026): with SSH, run `php bin/console media:variants`. It makes WebP copies of the photos uploaded before (all sites; nothing is changed or deleted). Without SSH, add it once as a cron command like step 10, with `media:variants` in place of `cron`. Skipping it is safe: those photos are then served at full size, as before. Photos uploaded or imported after the update get their copies at once.
   - The same step adds new permissions. After the December 2026 admin fixes there is a separate **Add custom scripts** permission (Tracking & tags → Custom scripts). Only Super Admin holds it by default, and Admin does not. Grant it under Staff → Roles only to someone you would also trust as Super Admin.
4. If the update brought new website content, **Admin → Sites** says "New content available". Press **Load content** for that site. No ZIP is needed, and a database backup is taken first.
   - Pages with the same address are replaced, and their old versions stay in the builder history.
   - **Manufacturing records with the same name are replaced too and go back to unverified drafts.** They disappear from the public pages until verified and published again.
   - For small changes, edit the page in the builder instead of loading the content again.

## 15. Troubleshooting

| Symptom | Likely cause → fix |
|---|---|
| 500 error on every page right after upload | PHP older than 8.1 → set 8.3 (step 6). Or the host forbids `Options` in `.htaccess` → delete the `Options …` lines from both `.htaccess` files |
| Homepage loads, every other page gives the server's own 404 | `mod_rewrite` / `.htaccess` not active → ask the host to enable `AllowOverride All` for the account |
| Plain-text "Not found." on a domain | That domain is not attached to a site → check its Address in Admin → Sites, and that the domain points at the same document root |
| The India or SHYPL domain shows the Group site | That domain has its own document root, or is a Plesk alias with the 301 option on → give it the same document root (step 5) |
| Redirect loop | Cloudflare "Flexible" SSL, or two HTTPS redirects → Cloudflare "Full (strict)"; keep one panel redirect |
| "The form expired" on every admin save | Cookies blocked by a proxy cache → exclude the sign-in address, `/admin*` and `/auth/*` from any cache |
| A large builder save or import is rejected with 403 | ModSecurity / Imunify rule → ask the host to whitelist that request for the domain (give them the time and URL) |
| "Load content" ends in a timeout | The host stops long requests → wait a minute, reload Admin → Sites and press it again. With SSH: `php bin/console content:load --site=<key>` |
| Upload fails for a package or backup ZIP | PHP upload limit → step 6A-7 / 6B-6 |
| "Email is not set up yet" in the admin | SMTP not entered on that site → step 11 |
| Lost authenticator phone | Another Super Admin uses **Admin → Staff → Reset MFA**. With SSH: `php bin/console user:reset-mfa` |

## 16. Record of the go-live (fill in)

| | styleiingroup.com | styleiin.com | shypl.in |
|---|---|---|---|
| Hosting account / subscription | | | |
| Layout (A / B) and document root | | | |
| Database name | | | |
| Canonical address (www or bare) | | | |
| SSL issued (date) | | | |
| DNS switched (date) | | | |
| Content loaded (date) | | | |
| Records verified by (name / date) | | | |
| SMTP tested (date) | | | |
| Search Console verified | | | |
| Client go-live approval (name / date) | | | |

Store the encryption key, database password, cron token and admin recovery
codes **only** in the client's password manager, never in this document.
