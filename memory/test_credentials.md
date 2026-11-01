# Test Credentials

## Admin console (/admin/login/)
- Email: admin@dtbrand.in
- Password: Gautam@9006
- Role: super_admin (master credential built into src/Auth.php; overridable via ADMIN_EMAIL / ADMIN_PASSWORD in /app/.env)

## Local MariaDB (preview only)
- Host 127.0.0.1:3306, DB/user: u602484543_demodt121, password: Gautam@9006
- Root: `mariadb --socket=/run/mysqld/mysqld.sock -uroot`

## Customers
- None pre-registered with a password; register via /account (api/auth.php action=register)
