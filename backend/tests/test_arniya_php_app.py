# Regression tests for the Arniya (DT Brand's) PHP storefront served via Apache + /api proxy
import os
import time
import random
import pytest
import requests

BASE_URL = os.environ.get("REACT_APP_BACKEND_URL", "").rstrip("/")
if not BASE_URL:
    with open("/app/frontend/.env") as f:
        for line in f:
            if line.startswith("REACT_APP_BACKEND_URL="):
                BASE_URL = line.split("=", 1)[1].strip().rstrip("/")

ADMIN_EMAIL = "admin@dtbrand.in"
ADMIN_PASSWORD = "Gautam@9006"
PHP_ERR_MARKERS = ["Fatal error", "Parse error", "Warning: ", "Notice: ", "Uncaught "]


@pytest.fixture(scope="module")
def admin_session():
    s = requests.Session()
    s.get(f"{BASE_URL}/admin/login/")
    r = s.post(f"{BASE_URL}/admin/login/", data={"email": ADMIN_EMAIL, "password": ADMIN_PASSWORD, "remember": "on"},
               allow_redirects=False)
    assert r.status_code in (302, 303), f"admin login status {r.status_code}"
    assert "/admin" in r.headers.get("location", "")
    return s


# ---- Storefront pages ----
@pytest.mark.parametrize("path", ["/", "/shop", "/product.php?id=1", "/product/1", "/wholesale", "/reseller",
                                  "/retailer", "/cart", "/checkout", "/wishlist", "/account", "/contact", "/about",
                                  "/privacy", "/shipping", "/terms", "/track"])
def test_storefront_page(path):
    r = requests.get(f"{BASE_URL}{path}")
    assert r.status_code == 200
    for m in PHP_ERR_MARKERS:
        assert m not in r.text, f"{path} contains PHP error marker {m!r}"


def test_sitemap_and_robots():
    r = requests.get(f"{BASE_URL}/sitemap.xml")
    assert r.status_code == 200 and "<urlset" in r.text
    r = requests.get(f"{BASE_URL}/robots.txt")
    assert r.status_code == 200 and "User-agent" in r.text


# ---- Security behaviours from .htaccess ----
@pytest.mark.parametrize("path", ["/.env", "/config/database.php", "/src/Database.php", "/database/schema.sql",
                                  "/install.php"])
def test_protected_paths(path):
    assert requests.get(f"{BASE_URL}{path}").status_code == 403


def test_payment_admin_save_requires_admin():
    r = requests.post(f"{BASE_URL}/api/payment/admin_save.php", json={})
    assert r.status_code == 401


# ---- Public JSON APIs ----
def test_products_api():
    d = requests.get(f"{BASE_URL}/api/products.php").json()
    assert d["success"] is True and len(d["products"]) >= 1


def test_categories_search_health():
    assert requests.get(f"{BASE_URL}/api/categories.php").json()
    s = requests.get(f"{BASE_URL}/api/search.php", params={"q": "silk"})
    assert s.status_code == 200 and isinstance(s.json(), dict)
    h = requests.get(f"{BASE_URL}/api/health.php").json()
    assert h["subsystems"]["database_pdo"] == "CONNECTED"


def test_orders_coupons_require_admin():
    assert requests.get(f"{BASE_URL}/api/orders.php").status_code == 401
    assert requests.get(f"{BASE_URL}/api/coupons.php").status_code == 401


# ---- Customer auth via /api/auth.php ----
def test_customer_register_login_session_logout():
    s = requests.Session()
    phone = "9" + str(random.randint(100000000, 999999999))
    pw = "TestPass123"
    r = s.post(f"{BASE_URL}/api/auth.php?action=register",
               json={"name": "TEST_User", "phone": phone, "email": f"test_{phone}@example.com", "password": pw})
    assert r.status_code == 200, r.text
    assert r.json()["success"] is True
    sess = s.get(f"{BASE_URL}/api/auth.php?action=session").json()
    assert sess["authenticated"] is True
    s.post(f"{BASE_URL}/api/auth.php?action=logout")
    assert s.get(f"{BASE_URL}/api/auth.php?action=session").json()["authenticated"] is False
    r = s.post(f"{BASE_URL}/api/auth.php?action=login", json={"identity": phone, "password": pw})
    assert r.status_code == 200 and r.json()["success"] is True
    # session from /api must carry to server-rendered page
    page = s.get(f"{BASE_URL}/account")
    assert page.status_code == 200
    assert "TEST_User" in page.text
    bad = requests.post(f"{BASE_URL}/api/auth.php?action=login", json={"identity": phone, "password": "wrong"})
    assert bad.status_code == 401


# ---- Order placement (COD) ----
def test_place_cod_order(admin_session):
    prods = requests.get(f"{BASE_URL}/api/products.php").json()["products"]
    p = prods[0]
    num = f"DT-ORD-{random.randint(100000, 999999)}"
    payload = {"order_number": num, "customer_name": "TEST_Buyer", "customer_phone": "9876543210",
               "customer_email": "test_buyer@example.com", "shipping_address": "1 Test Street Ring Road, Surat, Gujarat - 395002",
               "shipping_city": "Surat", "shipping_state": "Gujarat", "shipping_pincode": "395002",
               "payment_method": "cod", "items": [{"id": p["id"], "name": p.get("name"), "price": p.get("price", 1000),
                                                   "qty": 1, "quantity": 1}]}
    r = requests.post(f"{BASE_URL}/api/orders.php", json=payload)
    assert r.status_code in (200, 201), r.text
    assert r.json().get("success") is True, r.text
    lst = admin_session.get(f"{BASE_URL}/api/orders.php")
    assert lst.status_code == 200
    assert num in lst.text or "TEST_Buyer" in lst.text


# ---- Admin pages ----
@pytest.mark.parametrize("path", ["/admin/", "/admin/products/", "/admin/products/add.php", "/admin/orders/",
                                  "/admin/customers/", "/admin/catalogue/", "/admin/inventory/", "/admin/marketing/",
                                  "/admin/reports/", "/admin/settings/", "/admin/users/", "/admin/pricing/",
                                  "/admin/developer/", "/admin/whatsapp/", "/admin/shipping/", "/admin/payments/"])
def test_admin_pages(admin_session, path):
    r = admin_session.get(f"{BASE_URL}{path}", allow_redirects=False)
    assert r.status_code == 200, f"{path} -> {r.status_code} {r.headers.get('location')}"
    for m in ["Fatal error", "Parse error", "Uncaught "]:
        assert m not in r.text


def test_admin_api_orders_coupons(admin_session):
    assert admin_session.get(f"{BASE_URL}/api/orders.php").status_code == 200
    assert admin_session.get(f"{BASE_URL}/api/coupons.php").status_code == 200


# ---- Admin product CRUD ----
def test_admin_product_crud(admin_session):
    name = f"TEST_Product {int(time.time())}"
    r = admin_session.post(f"{BASE_URL}/api/products.php",
                           json={"action": "create", "name": name, "price": 1499, "retail_price": 1499,
                                 "stock": 10, "category": "Sarees", "status": "active", "selling_type": "single_piece"},
                           headers={"X-Requested-With": "XMLHttpRequest"})
    assert r.status_code == 201, r.text
    pid = r.json().get("id") or r.json().get("product_id")
    assert pid
    shop = requests.get(f"{BASE_URL}/shop")
    assert name in shop.text, "new product not on /shop"
    u = admin_session.post(f"{BASE_URL}/api/products.php", json={"action": "update", "id": pid, "name": name + " EDIT"},
                           headers={"X-Requested-With": "XMLHttpRequest"})
    assert u.status_code == 200 and u.json().get("success") is True, u.text
    g = requests.get(f"{BASE_URL}/api/products.php", params={"id": pid})
    assert name + " EDIT" in g.text
    d = admin_session.post(f"{BASE_URL}/api/products.php", json={"action": "delete", "id": pid},
                           headers={"X-Requested-With": "XMLHttpRequest"})
    assert d.json().get("success") is True
    assert name not in requests.get(f"{BASE_URL}/shop").text


# ---- Iteration 2 retest: fixes ----
@pytest.mark.parametrize("path", ["/admin/catalogue/banners/", "/admin/catalogue/categories/", "/admin/catalogue/seo/",
                                  "/admin/catalogue/subcategories/", "/admin/settings/payment"])
def test_admin_directory_urls(admin_session, path):
    r = admin_session.get(f"{BASE_URL}{path}", allow_redirects=False)
    assert r.status_code == 200, f"{path} -> {r.status_code}"
    assert "Fatal error" not in r.text


def test_robots_charset():
    r = requests.get(f"{BASE_URL}/robots.txt")
    assert "utf-8" in r.headers.get("content-type", "").lower()


def test_order_over_stock_rejected():
    p = requests.get(f"{BASE_URL}/api/products.php").json()["products"][0]
    payload = {"order_number": f"DT-ORD-{random.randint(100000, 999999)}", "customer_name": "TEST_Over",
               "customer_phone": "9876543210", "shipping_address": "1 Test Street Ring Road, Surat",
               "shipping_city": "Surat", "shipping_state": "Gujarat", "shipping_pincode": "395002",
               "payment_method": "cod", "items": [{"id": p["id"], "qty": 99999, "quantity": 99999,
                                                   "price": p.get("price", 1000)}]}
    r = requests.post(f"{BASE_URL}/api/orders.php", json=payload)
    assert r.json().get("success") is not True, r.text
