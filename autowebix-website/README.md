# AutoWebix — Website (content updated 13 Dec 2026)

Agency website for **AutoWebix** (autowebix.com), Multan, Pakistan.
CEO: Rameez Sadiq · WhatsApp +92 307 7445897 · info@autowebix.com

This package keeps the original website design/UI exactly as it was; only the
content was updated to the current AutoWebix content (brand, logo, services,
contact details). No prices are shown on public pages — every project is
quoted per scope after a free consultation.

## What's in here

- Public pages: home, about, services + 12 service pages, portfolio (8 case
  studies), team, blog + guides, contact, pricing (quote-based, no figures),
  privacy, terms
- Client area: login, sign-up, forgot/reset password, email verification,
  client dashboard
- Admin area: /admin (admin login) + admin dashboard
- `backend/` — PHP/MySQL backend the dashboards and website forms use
  (leads from the contact/quote forms appear in the admin dashboard)
- `sitemap.xml`, `robots.txt`, `llms.txt`, `llms-full.txt`

## Hosting setup (one time)

1. Upload the CONTENTS of `autowebix-website/` to your hosting
   (public_html) on a PHP + MySQL plan (e.g. Hostinger).
2. Create a MySQL database + user in the hosting panel.
3. Open `https://autowebix.com/backend/install.php` in the browser, fill the
   form (database details + admin account), and submit. The installer writes
   `backend/config.php` on the server — no real credentials are included in
   this zip (`backend/config.sample.php` is a placeholder sample only).
4. DELETE `backend/install.php` from the server right after setup.
5. Test: send the contact form, then sign in at `/admin` and check the lead
   arrived. Create a test client account from Sign Up and check the client
   dashboard.

Never share a filled `backend/config.php` — it contains your database
password. It is blocked from web access by `.htaccess`, and
`backend/install.php` locks itself (403) once setup is complete, but delete
it anyway.

## Preview on your computer

See `README-PREVIEW.md`. Note: dashboards/forms need the PHP backend on
hosting; in local preview they show a preview-mode message.
