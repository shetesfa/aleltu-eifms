# Deployment — Aleltu eIFMS

Use this guide for a clean GitHub checkout or a release archive. Do not deploy
from an uncommitted working directory or upload a local database export.

## Requirements

- PHP 8.1+ with `pdo_mysql`, `openssl`, and `mbstring`
- MySQL 8.0+ or MariaDB 10.4+
- Apache 2.4+ with `mod_rewrite` and `mod_headers` (or equivalent Nginx rules)
- Write access only for the PHP/web-server account to `uploads/`

## Deploy

1. Back up the existing application files and database if this replaces a live installation.
2. Upload or clone the repository into the web root. Keep `config/`, `includes/`, and `sql/` inside the application directory; `.htaccess` denies direct web access to them.
3. Create an empty UTF-8 (`utf8mb4`) database.
4. For a new installation, import `sql/schema.sql`, then run each numbered migration in `sql/` in numeric order (`002` … `013`, `014_fix_audit_2026-11-15`, `015`, `016`, `017_finance_controls`, `018_production_room`). `sql/017_finance_controls.sql` is required for bank debts, employee contracts, staff loans and clearance; `sql/018_production_room.sql` is required for the Production Room module. On the live host, create `config/local.php` (from `config/local.php.example`) with the existing database values BEFORE uploading the new tree, or set the `ALELTU_DB_*` environment variables — otherwise the site stops with a configuration error.
5. Configure the database using server environment variables:

   ```text
   ALELTU_DB_HOST=database-host
   ALELTU_DB_NAME=database-name
   ALELTU_DB_USER=database-user
   ALELTU_DB_PASS=strong-secret
   ```

   If the host cannot set environment variables, copy `config/local.php.example` to `config/local.php`, set its values, and keep that file private. It is ignored by Git.
6. Confirm Apache has `mod_rewrite` and `mod_headers` enabled. For Nginx, reproduce the rewrite rules and security headers from `.htaccess`.
7. Open the login page. On a fresh schema, sign in with the seeded super-admin account (credentials are handed over privately, never committed), immediately change the password, and create least-privilege accounts for each user.

## Release checks

Run these before each release:

```powershell
$files = rg --files -g '*.php' -g '!vendor/**' -g '!scratch/**'
$files | ForEach-Object { php -l $_ }
php tests/production_room_isolated_test.php
php tests/analytics/run_tests.php 'path-to-a-sanitized-export.sql'
```

The analytics test creates and removes only `aleltu_analytics_test`. Set
`MYSQL_BIN` if the MySQL command is not on PATH. Never point it at production.

Before go-live, complete a browser acceptance pass for every role: login,
dashboard, permitted workflows, rejected unauthorized pages, logout, and 2FA
where enabled. Confirm database backup and rollback procedures with the host.

## Rollback

Restore the pre-deployment database backup and application files. Do not delete
individual stock, dispatch, payroll, or production rows to simulate rollback;
restore the known-good backup instead.
