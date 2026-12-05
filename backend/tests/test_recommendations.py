# Tests for the home page "Recommended For You" engine: /api/recommendations.php + index.php DT_REC_INITIAL
import json
import os
import random
import re
import subprocess

import pytest
import requests

BASE_URL = os.environ.get("REACT_APP_BACKEND_URL", "").rstrip("/")
if not BASE_URL:
    with open("/app/frontend/.env") as f:
        for line in f:
            if line.startswith("REACT_APP_BACKEND_URL="):
                BASE_URL = line.split("=", 1)[1].strip().rstrip("/")

API = f"{BASE_URL}/api/recommendations.php"
PRIVATE_FIELDS = {"cost_price", "purchase_cost", "margin", "wholesale_price", "cost"}
CUSTOMER_PHONE = "8323134044"
CUSTOMER_PW = "TestPass123"
DB = ["mariadb", "--socket=/run/mysqld/mysqld.sock", "-uroot", "u602484543_demodt121", "-N", "-e"]


def sql(q):
    return subprocess.run(DB + [q], capture_output=True, text=True).stdout.strip()


def post(payload, session=None):
    return (session or requests).post(API, json=payload)


# ---- Trending mode ----
class TestTrending:
    def test_get_trending(self):
        r = requests.get(API)
        assert r.status_code == 200, r.text
        d = r.json()
        assert d["success"] is True and d["mode"] == "trending"
        ids = [p["id"] for p in d["products"]]
        assert len(ids) == len(set(ids)) and len(ids) >= 1
        for p in d["products"]:
            assert p["match"] is None
            assert p["reason"]["text"]
            assert p["url"] == f"/product.php?id={p['id']}"
            assert not (PRIVATE_FIELDS & set(p.keys())), p.keys()

    def test_empty_post_is_trending(self):
        d = post({}).json()
        assert d["mode"] == "trending"
        assert d["signals"] == {"viewed": 0, "wishlist": 0, "cart": 0, "purchased": 0}

    def test_home_initial_payload(self):
        html = requests.get(f"{BASE_URL}/").text
        assert 'id="section-recommended"' in html
        m = re.search(r"window\.DT_REC_INITIAL = (\{.*?\});</script>", html, re.S)
        assert m, "DT_REC_INITIAL missing"
        d = json.loads(m.group(1))
        assert d["mode"] == "trending" and len(d["products"]) >= 1
        assert "home-recommendations.js" in html


# ---- Personal mode ----
class TestPersonal:
    def test_personal_signals_and_match(self):
        d = post({"viewed": [2, 3], "wishlist": [1], "cart": [], "limit": 12}).json()
        assert d["mode"] == "personal"
        assert d["signals"]["viewed"] == 2 and d["signals"]["wishlist"] == 1
        seen = {1, 2, 3}
        fresh = [p for p in d["products"] if p["id"] not in seen]
        repeat = [p for p in d["products"] if p["id"] in seen]
        matches = [p["match"] for p in fresh]
        assert all(isinstance(m, int) and 1 <= m <= 99 for m in matches), matches
        assert matches == sorted(matches, reverse=True), matches
        assert all(p["match"] is None for p in repeat)
        assert d["products"][:len(fresh)] == fresh, "new discoveries must come before seen items"
        ids = [p["id"] for p in d["products"]]
        assert len(ids) == len(set(ids))
        reasons = {p["id"]: p["reason"]["text"] for p in d["products"]}
        assert reasons.get(1) == "Saved in your wishlist"
        assert reasons.get(2) == "You viewed this recently"
        cat_total = sum(c["count"] for c in d["categories"])
        assert cat_total == len(d["products"])
        for p in d["products"]:
            assert not (PRIVATE_FIELDS & set(p.keys()))

    def test_object_ids_accepted(self):
        d = post({"viewed": [{"id": 2}], "wishlist": [{"product_id": 1}]}).json()
        assert d["mode"] == "personal" and d["signals"]["viewed"] == 1 and d["signals"]["wishlist"] == 1

    def test_cart_items_excluded(self):
        d = post({"viewed": [2], "cart": [1, 3]}).json()
        ids = [p["id"] for p in d["products"]]
        assert 1 not in ids and 3 not in ids and d["signals"]["cart"] == 2

    def test_invalid_ids_ignored(self):
        d = post({"viewed": [99999, -1, "abc", 0, None], "wishlist": ["x"]}).json()
        assert d["success"] is True and d["mode"] == "trending"
        assert d["signals"]["viewed"] == 0

    def test_duplicates_deduped(self):
        d = post({"viewed": [2, 2, 2]}).json()
        assert d["signals"]["viewed"] == 1

    def test_limit_clamped(self):
        assert len(post({"limit": 1}).json()["products"]) == min(4, 6)
        d = post({"limit": 1000}).json()
        assert len(d["products"]) <= 24

    def test_invalid_json_body(self):
        r = requests.post(API, data="not json", headers={"Content-Type": "application/json"})
        assert r.status_code == 200 and r.json()["success"] is True

    def test_out_of_stock_excluded(self):
        # temporarily mark product 6 out of stock, verify exclusion, then restore
        orig = sql("SELECT stock_qty, status FROM products WHERE id=6").split("\t")
        try:
            sql("UPDATE products SET stock_qty=0, status='out_of_stock' WHERE id=6")
            ids = [p["id"] for p in requests.get(API).json()["products"]]
            assert 6 not in ids, ids
        finally:
            sql(f"UPDATE products SET stock_qty={int(orig[0])}, status='{orig[1]}' WHERE id=6")


# ---- Logged-in customer purchases ----
class TestPurchased:
    def test_purchased_excluded(self):
        s = requests.Session()
        r = s.post(f"{BASE_URL}/api/auth.php?action=login", json={"identity": CUSTOMER_PHONE, "password": CUSTOMER_PW})
        if r.status_code != 200 or not r.json().get("success"):
            pytest.skip(f"customer login failed: {r.text[:200]}")
        cid = sql(f"SELECT id FROM customers WHERE phone LIKE '%{CUSTOMER_PHONE}%' LIMIT 1")
        pid = 5
        stock_before = sql(f"SELECT stock_qty FROM products WHERE id={pid}")
        num = f"TEST-REC-{random.randint(100000, 999999)}"
        payload = {"order_number": num, "customer_name": "TEST_RecBuyer", "customer_phone": CUSTOMER_PHONE,
                   "customer_email": "test_rec@example.com",
                   "shipping_address": "1 Test Street Ring Road, Surat, Gujarat - 395002",
                   "shipping_city": "Surat", "shipping_state": "Gujarat", "shipping_pincode": "395002",
                   "payment_method": "cod", "items": [{"id": pid, "price": 1000, "qty": 1, "quantity": 1}]}
        order_id = None
        try:
            o = s.post(f"{BASE_URL}/api/orders.php", json=payload)
            assert o.status_code in (200, 201) and o.json().get("success"), o.text
            order_id = sql(f"SELECT id FROM orders WHERE order_number='{num}'") or \
                sql(f"SELECT id FROM orders WHERE customer_id={cid} ORDER BY id DESC LIMIT 1")
            linked = sql(f"SELECT customer_id FROM orders WHERE id={order_id}")
            print("order", order_id, "customer_id", linked, "expected", cid)
            d = post({"viewed": [2]}, session=s).json()
            assert d["signals"]["purchased"] > 0, d["signals"]
            assert pid not in [p["id"] for p in d["products"]]
            # trending (no browser signals) for this logged-in customer: purchased also counts -> personal
            g = s.get(API).json()
            assert pid not in [p["id"] for p in g["products"]]
            # server-rendered home payload for this customer
            html = s.get(f"{BASE_URL}/").text
            m = re.search(r"window\.DT_REC_INITIAL = (\{.*?\});</script>", html, re.S)
            init = json.loads(m.group(1))
            print("home initial mode", init["mode"], init["signals"])
            assert init["signals"]["purchased"] > 0
            assert pid not in [p["id"] for p in init["products"]]
        finally:
            if order_id:
                for t in ("order_items", "order_status_history"):
                    sql(f"DELETE FROM {t} WHERE order_id={int(order_id)}")
                sql(f"DELETE FROM orders WHERE id={int(order_id)}")
            sql(f"UPDATE products SET stock_qty={int(stock_before)} WHERE id={pid}")
