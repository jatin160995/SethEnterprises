# Seth Enterprises – Product & Price Panel

Laravel 13 + Filament 5. Product catalogue for industrial-automation items with per-category parameters,
owner-only purchase prices, Excel export/import and bulk price updates.

## Run locally

```bash
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate --seed      # creates owner + staff test logins and sample products
php artisan serve               # http://localhost:8000
```

Logins come from `OWNER_EMAIL`, `OWNER_PASSWORD`, `STAFF_EMAIL` and `STAFF_PASSWORD` in `.env`
(a blank password is generated and printed by the seeder). Set `SEED_SAMPLE_CATALOG=false`
to seed only the logins.

## How it is organised

| Screen | Who | What |
|---|---|---|
| Products | everyone | Search (`k 36 ss310 thermotech`), filters per parameter, sale-price Excel |
| Products → edit, Excel menu, Update prices | owner | Purchase price, margin, price history, full export/import |
| Setup → Categories | owner | Each category's parameters (dropdowns), name pattern, default GST/HSN/unit |
| Setup → Brands, Team logins | owner | Brands; staff/owner accounts |

- **Categories decide the form.** A product stores its category's parameters in `products.specs` (JSON).
  Adding a parameter to a category needs no code or migration.
- **Names are built automatically** from category, model no., parameters marked "Use in name" and brand,
  unless "Build name automatically" is switched off on the product.
- **Search** uses `products.search_text`, rebuilt on every save: `K-Type`, `k type` and `ktype` all match.
- **Purchase price** is hidden on the model and only added back for the owner; staff never receive it.
- **Excel:** one sheet per category. "Full export" includes an `ID` column: edit prices in Excel and import
  the same file back. Rows without an ID become new products. Empty cells never overwrite values.
- **Price history** is written on every purchase, sale or wholesale price change (form, bulk update or import).

## Hosting

- **Live: GoDaddy cPanel at https://www.sethenterprises.in/admin.** The account has no shell access, so
  `bash deploy/godaddy/deploy.sh` builds the release on your Mac, uploads it over SFTP and runs a one-time
  deploy script on the server (migrations, caches); see the notes at the top of that file. The server's `.env`
  and first-login passwords are kept in `deploy/godaddy/.local/` (git-ignored).
  - **Database backup:** `bash deploy/godaddy/backup.sh` saves a dated copy of the live database to
    `deploy/godaddy/.local/backups/` (git-ignored; it contains purchase prices). The server makes a
    consistent snapshot first, so it is safe while people are using the panel. `deploy.sh` takes one
    automatically before every update.
  - **Landing page** (domain root): edit `landing/index.html`, then `bash deploy/godaddy/landing.sh`.
  - **SSL certificate** (Let's Encrypt, 90 days): `bash deploy/godaddy/ssl.sh`, then paste it into cPanel.
- **Oracle Cloud Always Free VM (free):** step-by-step guide and one-command setup in
  [deploy/oracle/README.md](deploy/oracle/README.md).
- **Shared hosting:** see below.

## Deploying on shared hosting (Hostinger-style, PHP 8.4+)

1. Create a MySQL database in hPanel (or keep SQLite: `database/database.sqlite`).
2. Upload the project (or `git clone` over SSH), run `composer install --no-dev --optimize-autoloader`.
3. Point the domain's document root to `public/` (or move `public/` contents to `public_html` and fix paths).
4. `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://…`, DB settings, owner login.
5. `php artisan migrate --force && php artisan db:seed --force` (seed once, with `SEED_SAMPLE_CATALOG=false`),
   then `php artisan optimize && php artisan filament:optimize`.
6. Log in as owner and change the password from **Setup → Team logins**.
7. Back up the database daily (hosting backups, or `spatie/laravel-backup` to Google Drive).
