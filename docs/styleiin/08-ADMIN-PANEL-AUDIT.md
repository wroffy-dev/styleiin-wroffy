# Admin panel audit — 15 Dec 2026

Local dev par admin panel ko asli user ki tarah chala ke dekha: login (2FA ke saath), har section kholna, cheezein banana, edit karna, publish karna, delete karna aur restore karna. Ek alag "Content & Marketing" staff account se permissions bhi jaanchi.

**Kahan:** `localhost:8000` (main install) aur teeno sites: Styleiin Group, Styleiin India, SHYPL.
**Data:** audit se pehle chaaron dev databases aur uploads ka backup liya. Saara test data baad mein hata diya; databases audit se pehle wali haalat mein wapas hain.

---

## Saar

- **Pages kholna:** Har site par 60 se zyada admin pages (list aur detail) khole. Kahin PHP error, warning ya slow page (1.2 second se zyada) nahi mila. Jo 9 pages 404 dete hain, woh Modules setting se jaan-boojh ke band hain (CRM, cities, countries, Deskzo).
- **Kaam karke dekhna:** lagbhag 20 sections ke main kaam karke dekhe. Sab chale.
- **Security:** zyaadatar mazboot hai (neeche list). Lekin **1 gambhir problem** mili: Content role khud ka JavaScript poori site par chala sakta hai.
- **Content ka khatra:** naye section mein kisi doosre business ka sample text pehle se bhara hota hai.

---

## Fix status (15 Dec 2026, audit ke baad)

| # | Problem | Status |
|---|---|---|
| 1 | Custom scripts se escalation | **Fixed.** Naya permission `marketing.scripts` ("Add custom scripts"). Default mein sirf Super Admin ke paas hai; Admin role ko bhi nahi milta. Baaki staff ko Custom scripts tab mein form ki jagah ek note dikhta hai. Server par save aur delete dono is permission ko check karte hain. Live site par update ke baad **Apply updates** chalana hoga, taaki permission database mein jud jaaye. |
| 2 | Sections mein sample daave | **Fixed.** Har section aur builder element ka default text ab bracket placeholder hai, jaise `[Headline for this page]`. Testimonials khaali shuru hote hain, counter 0 se. Product cards aur comparison mein ab "Choose your plan", "Compare plans", "Storage" aur "Users" nahi hain. Naye install ka SEO description: "The official website of {brand}." |
| 3 | Chhupa section HTML mein | **Fixed.** Jo element teeno devices par hidden ho, woh website par render hi nahi hota. Editor mein dikhta rehta hai. |
| 4 | Product form mein software fields | **Fixed.** Showcase mode mein Storage aur Users fields nahi dikhte (purane product mein value bhari ho to dikhte hain). Price, market prices aur Variants band (fold) sections mein hain. Button ka default "Send an enquiry" hai. |
| 5 | Tests uploads mein files chhodte the | **Fixed.** Test runner shuru mein `storage/uploads` aur `storage/backups` ki list leta hai, aur ant mein har nayi file hata deta hai. Purani 1,600 files hata di (backup liya hai). |
| 6 | Phone par site ka naam kata hua | **Fixed.** 560px se chhoti screen par search box ek icon ban jaata hai, aur "View site" aur dark mode user menu mein chale jaate hain. Site switcher ko poori jagah milti hai: 390px par "Styleiin India Pvt Ltd" poora dikhta hai. Pages, Dashboard, Leads aur Articles ki subtitle mein ab market ("India") ki jagah website ka naam aata hai. |
| 7 | SMTP, contact details | Configuration hai, code nahi. Go-live list mein. |
| 8 | Timeline ka order | **Fixed.** Ek hi second ki entries `id` se sort hoti hain. |
| 9 | Lost reason | **Nahi badla (user ka faisla).** Reason ka field rehta hai, lekin zaroori nahi hai. |
| 10 | Reserved paths se redirect | **Fixed.** `/admin`, `/auth`, login path, `/media`, `/forms`, `/preview`, `/assets`, `/lead-magnet` aur `/cron` se redirect save nahi hota. |
| 11 | Admin 404 public log mein | **Fixed.** Inhi system paths ke 404 log nahi hote. |
| 12 | Export file ka naam | **Bug nahi tha.** File ka naam page ke title se banta hai, address se nahi. |
| 13 | Placeholder-only inputs | **Fixed.** `admin.js` har aise field ko uske placeholder ya pehle option se `aria-label` deta hai. Baad mein jude fields (repeaters) bhi isme aate hain. |
| 14 | Restore / CSRF message | **Restore fixed.** Agar restore ke baad bhi login bana rahe, to backups page par "Site restored…" dikhta hai. **CSRF pehle se theek tha:** dobara check kiya, "Your session expired. Please reload the page and try again." dikhta hai. |
| 15 | Search mein manufacturing aur media | **Fixed.** Search page par ab apna search box bhi hai. |
| 16 | Product form ek galti ek baar | **Fixed.** Price ki galtiyan baaki fields ki galtiyon ke saath ek hi baar mein dikhti hain. |
| 17 | Builder phone par | Expected behaviour; koi badlaav nahi. |

**Saath mein (user ke kehne par): sirf asli photos.**
- Client ki saari building photos ("Company Images" folder) mein digital generation ke nishaan hain: Ghiloth gate par address ki likhaai bigdi hui hai, Narela photo mein bikes ki number plates par bekaar akshar hain, Kirti Nagar ka board padha nahi jaata, aur reception ke sign par "STYLEIN | H?AP" likha hai.
- Isliye yeh photos teeno packages, teeno sites aur media library se hata di gayi hain, unse bani share images bhi.
- Unki jagah company profiles (decks) ki asli product photos lagi hain. Facility records mein abhi koi photo nahi hai.
- Asli (bina edit ki) photos aane par yeh wapas lag sakti hain.
- **Saath ka fix:** public header ka menu ab 1025–1100px chaudai par bahar nahi nikalta; jagah kam ho to menu button mein badal jaata hai.

Checks: 174 tests pass (5 naye, `tests/integration/AdminFixesTest.php` mein), PHP lint 337 files par 0 errors, aur paanchon JS files `node --check` se pass. Browser mein Marketing page, product form, search, phone header aur teeno sites ke pages dekhe.

---

## Problems (sabse zaroori pehle)

### High

**1. "Content & Marketing" role Super Admin ban sakta hai (custom scripts).**
- `marketing.manage` permission wala koi bhi staff *Tracking & tags → Custom scripts* mein JavaScript daal sakta hai. Woh script har public page par chalta hai. Test mein confirm kiya: editor account se script bana, aur website par `nonce` ke saath chal gaya.
- Admin aur website ek hi domain par hain. Jab Super Admin apni website kholega, woh script uske login se admin mein kuch bhi kar sakta hai, jaise naya Super Admin account banana.
- Audit log mein entry banti hai, lekin tab tak nuksaan ho chuka hoga.
- **Fix:** custom scripts ke liye alag permission (`marketing.scripts`) jo sirf Super Admin ko mile. Vendor tags (GA4, GTM, Pixel ID) Content role ke paas reh sakte hain, kyunki unme sirf ID jaati hai.

**2. Naye section mein doosre business ka sample text pehle se bhara hota hai.**
- Hero: "Get {brand} for your team", "Local billing, expert deployment and support for teams of every size."
- Features: "Authorised partner — Genuine licences, full warranty", "Pay in your currency with a GST invoice".
- FAQ: "Are you an authorised partner? Yes. Every licence we sell is genuine…"
- Pricing: "Microsoft 365".
- Agar staff bhool gaya to yeh jhoothe daave (partner, licence, warranty) live ho jaayenge. Yeh "certifications/achievements invent mat karo" wale rule ke khilaaf hai.
- Naye install par SEO ka default description bhi "Plans, pricing and expert support…" hai. Teeno asli sites par sahi text bhara hua hai.
- Jagah: `app/Cms/Blocks.php` (lines 212–452).
- **Fix:** defaults khaali rakhein, ya saaf placeholder text dein ("Heading yahan likhein"), taaki galti se publish na ho.

### Medium

**3. Builder mein le jaane par chhupa (hidden) section page ke HTML mein reh jaata hai.**
- Section editor mein chhupaya gaya section, "Edit with Builder" ke baad CSS se teeno devices par hidden hota hai, lekin HTML mein maujood rehta hai. Uska text page source mein dikhta hai.
- Agar woh pehla hero tha, to page ka ekmatra `h1` usi chhupe section mein chala jaata hai. Dikhne wale hero ko `h2` milta hai, isliye page par koi dikhne wala `h1` nahi bachta (SEO aur screen reader dono ke liye galat).
- **Fix:** jo element teeno devices par hidden ho, use render hi na karein.

**4. Product form mein software bechne wale fields hain.**
- Fields: Storage, Min/Max users, Monthly/Annual price ("Annual price (per month)" label bhi ulta-pulta hai), Billing period, "Get started" button.
- Auto parts manufacturing ke liye yeh bekaar hain aur staff ko confuse karte hain.
- **Fix:** showcase mode mein yeh fields chhupa dein.

**5. Tests asli uploads folder mein files chhod dete hain.**
- `php tests/run.php` test images `storage/uploads` mein likhta hai aur hatata nahi. Abhi wahan 1,598 bekaar files hain (161 MB). Main site ke media table mein ek bhi file nahi hai.
- Isi wajah se main site ka "Full" backup 152 MB ka ban raha tha.
- **Fix:** test runner temp folder use kare aur baad mein saaf kare. Purani files hata dein.

**6. Phone par pata nahi chalta kaunsi company edit ho rahi hai.**
- 390px par site switcher "Stylei…" tak kat jaata hai.
- Naam bhi milte-julte hain: main install "Styleiin India Pvt Ltd" hai aur ek site "Styleiin India". Pages screen har site par "Every page on the India site" likhta hai (yeh market ka naam hai, site ka nahi).
- **Fix:** header mein site ka chhota badge (GROUP / INDIA / SHYPL). Production mein main install ka naam saaf rakhein.

**7. Go-live se pehle zaroori settings (bug nahi, kaam baaki hai).**
- Teeno sites par email (SMTP) band hai, isliye naye lead ka email kisi ko nahi jaayega. Admin khud yeh warning dikhata hai.
- Contact email/phone khaali hain. Yeh rule ke hisaab se sahi hai (verified info aane tak).

### Low

8. Lead timeline mein ek hi second ki entries ulte order mein dikhti hain ("New → Lost" upar, "Lost → Contacted" neeche). Sort mein `id` bhi jodna chahiye.
9. Lead ko "Lost" karte waqt reason nahi maanga jaata, jabki field maujood hai.
10. `/admin` (ya koi aur asli route) se redirect save ho jaata hai, lekin kabhi chalta nahi. Aise reserved paths ko reject karna chahiye.
11. Admin ke 404 (`/admin/does-not-exist`) public 404 log mein aa jaate hain.
12. Builder export ki file ka naam purane address se banta hai (address badalne ke baad bhi).
13. Kuch admin inputs par sirf placeholder hai, label nahi: global search, list filters, lead note, activity summary, media rename. `aria-label` jodna chahiye.
14. Restore ke baad koi "Restore ho gaya" message nahi aata. CSRF fail hone par form bina message ke wapas aa jaata hai.
15. Global search manufacturing records aur media mein nahi dhoondhta.
16. Product form ek baar mein ek hi galti dikhata hai (pehle discount, fix karne ke baad price).
17. Visual builder phone par use karne layak nahi hai. Desktop tool ke liye yeh theek hai, bas jaankari ke liye.

---

## Jo sahi chala

| Section | Kya karke dekha | Nateeja |
|---|---|---|
| Login | Password + 2FA, naye staff ka 2FA setup, recovery codes, bina login `/admin` | Sahi. Bina login admin 404 deta hai (chhupa rehta hai) |
| Login lock | 7 galat password | "Too many attempts, 15 minutes" |
| CSRF | Bina token / galat token POST | Kuch nahi bana |
| Pages | Banana, khaali title, duplicate address, section add/edit/duplicate/hide, publish, SEO, address badalna, duplicate page, recycle bin, restore | Sab sahi. Address badalne par auto 301 redirect bana. Draft bahar 404, preview `noindex` |
| XSS | Heading mein `<img onerror>`, button link mein `javascript:` | Dono hat gaye |
| Visual builder | Widget drag-drop, draft save, publish, revisions, JSON export | Sahi |
| Media | JPG upload (WebP copies bani), `.php` chhupi file, script wali SVG, HTML file | Teeno reject. Rename (purana address chalta raha), alt text, folder, delete (copies bhi hati). In-use file par warning |
| Products | Category, brand (`javascript:` URL reject), price check, publish, Product schema, duplicate | Sahi. Showcase mode mein price chhupa |
| Manufacturing | Bina verify publish, verify karke publish, bina permission wale ka facts badalna | Bina verify publish nahi hota. Editor ke badalne par record wapas DRAFT + unverified |
| Forms / leads | Form banana, public submit, galat input, jaldi submit, honeypot, 8 lagatar submit | Field-wise errors. Spam silently drop. 3 ke baad rate-limit |
| Leads admin | Manual lead, status, assign, note (HTML hata), filter, search, CSV export | Sahi. CSV formula injection se bachav (`'=HYPERLINK` ban gaya) |
| CRM (module on karke) | Pipeline, customers, reports, lead → customer | Sahi |
| Blog | Post mein `javascript:` link, iframe, onerror | Sab hata. BlogPosting schema laga |
| Redirects | Loop, khud par redirect, duplicate, `javascript:` | Sab rokta hai |
| Popups | Sirf ek page par, 2 second delay | Sahi page par khula, focus andar gaya, Esc se band, doosre page par nahi |
| Settings | SMTP test (setup nahi), modules on/off | Saaf error. Password/secret fields HTML mein khaali (leak nahi) |
| Staff / roles | Kamzor password, naya staff, editor se mana kaam (staff banana, settings, backup, doosri site, lead delete, product delete) | Kamzor password reject. Saare mana kaam par 403 |
| Backups | Full backup (26 sec), download (zip), galat confirm text, restore | Restore se pehle khud safety backup banta hai. Data sahi wapas aaya |
| Audit log | Upar ke saare kaam | Har kaam actor ke saath darj, filters chalte hain |
| Security headers | Public aur admin | CSP (nonce), X-Frame-Options, nosniff, Referrer-Policy, HttpOnly + SameSite cookie |

---

## Jo test nahi kiya (aur kyun)

- **Package import (Site import) asli package se:** dev sites ka content badal deta. Automated tests isse cover karte hain.
- **Apna password badalna, recovery codes dobara banana:** dev login badal jaata.
- **Asli email bhejna, S3/R2 storage, Deskzo:** credentials nahi hain.
- **Cities generator, countries/markets, nayi site jodna/hatana, Sites sync:** modules band hain, aur site jodna/hatana dev setup badal deta.
- **Asli phone aur screen reader:** browser emulation se hi dekha.
