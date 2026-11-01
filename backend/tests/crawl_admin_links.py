# Crawls every /admin link found on the dashboard sidebar with an admin session; reports non-200 / PHP fatals
import re
import sys
import requests
sys.path.insert(0, "/app/backend/tests")
from test_arniya_php_app import BASE_URL, ADMIN_EMAIL, ADMIN_PASSWORD

s = requests.Session()
s.get(f"{BASE_URL}/admin/login/")
s.post(f"{BASE_URL}/admin/login/", data={"email": ADMIN_EMAIL, "password": ADMIN_PASSWORD}, allow_redirects=False)
html = s.get(f"{BASE_URL}/admin/").text
links = sorted(set(h for h in re.findall(r'href="(/admin[^"#]*)"', html) if "logout" not in h))
print("links:", len(links))
bad = []
for h in links:
    try:
        r = s.get(f"{BASE_URL}{h}", allow_redirects=False, timeout=60)
    except Exception as e:
        bad.append((h, "EXC " + str(e)[:80]))
        continue
    marks = [m for m in ("Fatal error", "Parse error", "Uncaught ", "Warning: ", "Notice: ") if m in r.text]
    if r.status_code != 200 or marks:
        bad.append((h, r.status_code, r.headers.get("location"), marks))
for b in bad:
    print("BAD", b)
print("bad count:", len(bad))
