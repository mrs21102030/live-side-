# AutoWebix Website — How to preview (English + Roman Urdu)

## Important — please read first
If you open `index.html` by double-clicking it, the homepage will look fine,
but clicking Blog / Services / Portfolio links will NOT work. This is normal:
the site uses clean URLs (`/blog`, `/services`) which only work on a web
server. Every professional website works this way — it is not a bug.

Agar aap `index.html` ko double-click karke kholte hain to homepage theek
dikhega, lekin Blog / Services links nahi chalenge. Ye normal hai — clean URLs
(`/blog`, `/services`) sirf web server par chalte hain. Ye koi bug nahi hai.

## Option 1 — Hosting (best, and how the live site will work)
Upload ALL files to your hosting (autowebix.com). Every link will work.
`.htaccess` is included and handles the clean URLs.

## Option 2 — Preview on your own computer (Windows)
1. Double-click `preview.bat`.
2. A black window will open — leave it open.
3. Open your browser and go to: http://localhost:8321
4. All links will work. To stop, close the black window.
   (Needs Python installed. If you see a Python error, use Option 1.)

## Option 3 — Preview on Mac/Linux
Run: `python3 server.py` then open http://localhost:8321

## Files
- `server.py` — the small preview server (same rules as .htaccess)
- `preview.bat` / `preview.sh` — one-click starters
- `.htaccess` — clean URLs + redirects on Apache hosting
- `sitemap.xml` — 39 pages for Google
