# PRD — Arniya (DT Brand's & Jai Hanuman Tex) clone

## Original problem statement
"fully clone my project https://github.com/dtbrand/arniya"
User choices: public repo; copy it exactly and get it running (same code/tech, setup fixes only); outside services (Razorpay, Cashfree, WhatsApp Cloud API, Delhivery/BlueDart/TCI, SMTP) stay off until the user adds keys; "fully complete".

## What the project is
PHP 8.2 + MySQL B2B/retail ethnic-wear commerce platform (storefront, wholesale/reseller/retailer portals, 300+ page admin console, REST API under /api, payment & courier webhooks). Originally hosted on Hostinger (LiteSpeed).

## Architecture in this environment (added 2026-11-01)
- Repo code served as-is from /app by Apache 2.4 (port 3000, honours the repo .htaccess) + PHP-FPM 8.2 (runs as root, like the Hostinger account user) + MariaDB 10.11 (data in /root/arniya-data/mysql, sql_mode NO_ENGINE_SUBSTITUTION).
- /app/frontend = preview runtime glue only: start.sh (installs packages if the pod lost them, starts MariaDB/PHP-FPM/Apache), apache-vhost.conf, php-fpm-pool.conf (output buffering on like Hostinger), php.env.template (-> /app/.env, gitignored), bootstrap_db.php (applies master SQL + all migrations once, statement by statement, then adds any column defined in any schema file but missing), preview_schema_fixes.sql.
- /app/backend/server.py = FastAPI reverse proxy: ingress sends /api/* to :8001, forwarded to Apache :3000.

## Fixes made to the user's code (minimal, bug fixes only)
- src/CartManager.php: accept in_stock/low_stock status (orders could never be placed).
- Shared/checkout.php: guest address form shown; API rejection shows error instead of fake success; no doubled +91.
- assets/js/dt-cart-sync.js: no double-firing add-to-cart / wishlist on cards.
- .htaccess: `!-d` guard on admin two-segment rule (catalogue sub-pages 404'd).
- index.php: category rail falls back to product images.
- src/ContentManager.php: duplicated PDO named param in getBanners.
- admin/developer/*.php, admin/pricing/index.php: fatal TypeError / DivisionByZero.
- admin/assets/css/admin.css: styled sidebar Sign Out button.

## Status
- Testing agent iteration_2: backend 54/54, frontend 100% (storefront, cart, wishlist, register/login, guest + member COD checkout saved to DB, admin login, 191 admin links 200, product CRUD, security 403/401).
- Integrations NOT configured (keys blank by user's choice): Razorpay, Cashfree, WhatsApp Cloud API, couriers, SMTP. Razorpay keys can also be entered in Admin > Settings > Payment.
- Uploaded media under assets/images/uploads (hero videos) were never committed to the repo -> fallbacks show.

## Backlog
- P1: Add real keys for Razorpay / WhatsApp Cloud API / SMTP / couriers when the user is ready.
- P2: Re-upload hero videos/posters via Admin > Media.
- P2: Known original-code quirks: legacy /admin/orders.php, report queries referencing non-existent columns (graceful fallbacks), customers.type ENUM lacks 'customer', banner counter mismatch, empty img src in quick-view/UPI QR.
