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

## Recommended For You rebuild (2026-12-05, user: "fixed this section real working and improvement ui")
- New src/RecommendationEngine.php + api/recommendations.php: ranks in-stock products by category/fabric/occasion/price affinity to the shopper's viewed, saved, in-bag and purchased items, plus popularity. Bag and purchased items excluded. Trending mode (ratings/bestsellers) for new visitors.
- New picks come first with a computed match %; pieces already viewed/saved follow as reminders (no match %). Each card shows a real reason line.
- New UI: assets/css/home-recommendations.css + assets/js/home-recommendations.js (category pills with real counts, arrows, progress bar, add to bag retires the card, wishlist heart, quick view). Old rec code removed from home.js/home.css.
- Fixed shared bugs reached from the section: wishlist drawer showed 'empty' after a heart click (dt-cart-sync.js), quick view showed 'SELECT COLOUR: UNDEFINED' (Shared/quickview.php), quick-view button hidden on touch tablets.
- src/ReportManager.php now uses real columns stock_qty/price (was stock_quantity/single_piece_price).
- frontend/start.sh waits for apt/dpkg on a fresh pod and exits (supervisor retries) if MariaDB never starts.
- Tests: iteration_3 + backend/tests/test_recommendations.py; 66/66 backend tests pass.

## Status
- Testing agent iteration_2: backend 54/54, frontend 100% (storefront, cart, wishlist, register/login, guest + member COD checkout saved to DB, admin login, 191 admin links 200, product CRUD, security 403/401).
- Integrations NOT configured (keys blank by user's choice): Razorpay, Cashfree, WhatsApp Cloud API, couriers, SMTP. Razorpay keys can also be entered in Admin > Settings > Payment.
- Uploaded media under assets/images/uploads (hero videos) were never committed to the repo -> fallbacks show.

## Backlog
- P1: Add real keys for Razorpay / WhatsApp Cloud API / SMTP / couriers when the user is ready.
- P2: Re-upload hero videos/posters via Admin > Media.
- P2: Known original-code quirks: legacy /admin/orders.php, customers.type ENUM lacks 'customer', banner counter mismatch, empty img src in quick-view/UPI QR.
