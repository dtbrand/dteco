#!/usr/bin/env bash
# Preview runtime for the PHP/MySQL storefront: MariaDB + PHP-FPM + Apache on :3000
set -uo pipefail

APP_DIR=/app
RUNTIME_DIR=/app/frontend
DATA_DIR=/root/arniya-data/mysql
SOCK=/run/mysqld/mysqld.sock

log() { echo "[arniya] $*"; }

env_get() { grep -E "^$1=" "$APP_DIR/.env" 2>/dev/null | head -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

wait_for_apt() {
  for _ in $(seq 1 300); do
    pgrep -x apt-get >/dev/null || pgrep -x dpkg >/dev/null || pgrep -x apt >/dev/null || return 0
    sleep 1
  done
}

install_packages() {
  wait_for_apt
  if command -v php-fpm8.2 >/dev/null && command -v apache2 >/dev/null && command -v mariadbd >/dev/null \
    && php -m 2>/dev/null | grep -qi pdo_mysql; then
    return
  fi
  log "installing PHP 8.2, Apache and MariaDB"
  export DEBIAN_FRONTEND=noninteractive
  apt-get update -qq
  apt-get install -y -qq php8.2-cli php8.2-fpm php8.2-mysql php8.2-mbstring php8.2-curl php8.2-xml \
    php8.2-zip php8.2-gd php8.2-intl php8.2-bcmath php8.2-opcache apache2 mariadb-server mariadb-client
}

ensure_env_file() {
  if [ ! -f "$APP_DIR/.env" ]; then
    log "creating /app/.env from template"
    cp "$RUNTIME_DIR/php.env.template" "$APP_DIR/.env"
  fi
  local url
  url=$(grep -E '^REACT_APP_BACKEND_URL=' "$RUNTIME_DIR/.env" | cut -d= -f2-)
  if [ -n "$url" ]; then
    sed -i "s#^APP_URL=.*#APP_URL=$url#" "$APP_DIR/.env"
  fi
}

start_mariadb() {
  mkdir -p /run/mysqld "$DATA_DIR"
  if [ ! -d "$DATA_DIR/mysql" ]; then
    log "initialising MariaDB data dir"
    mariadb-install-db --user=root --datadir="$DATA_DIR" >/dev/null
  fi
  if ! mariadb-admin --socket="$SOCK" ping --silent >/dev/null 2>&1; then
    log "starting MariaDB"
    setsid nohup mariadbd --user=root --datadir="$DATA_DIR" --socket="$SOCK" \
      --bind-address=127.0.0.1 --port=3306 --sql-mode=NO_ENGINE_SUBSTITUTION \
      --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci \
      --max-allowed-packet=256M --log-error=/var/log/mariadb.err.log >/dev/null 2>&1 &
    for _ in $(seq 1 60); do
      mariadb-admin --socket="$SOCK" ping --silent >/dev/null 2>&1 && break
      sleep 1
    done
  fi
  if ! mariadb-admin --socket="$SOCK" ping --silent >/dev/null 2>&1; then
    log "MariaDB failed to start (see /var/log/mariadb.err.log); exiting so supervisor retries"
    exit 1
  fi

  local db user pass
  db=$(env_get DB_NAME); user=$(env_get DB_USER); pass=$(env_get DB_PASS)
  mariadb --socket="$SOCK" -uroot <<SQL
CREATE DATABASE IF NOT EXISTS \`$db\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$user'@'localhost' IDENTIFIED BY '$pass';
CREATE USER IF NOT EXISTS '$user'@'127.0.0.1' IDENTIFIED BY '$pass';
GRANT ALL PRIVILEGES ON \`$db\`.* TO '$user'@'localhost';
GRANT ALL PRIVILEGES ON \`$db\`.* TO '$user'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

  log "applying database migrations"
  (cd "$APP_DIR" && DB_HOST=127.0.0.1 DB_PORT=3306 DB_NAME="$db" DB_USER="$user" DB_PASS="$pass" \
    php "$RUNTIME_DIR/bootstrap_db.php" > /var/log/arniya-migrate.log 2>&1) || log "migration step reported errors (see /var/log/arniya-migrate.log)"
}

start_php_fpm() {
  cp "$RUNTIME_DIR/php-fpm-pool.conf" /etc/php/8.2/fpm/pool.d/www.conf
  mkdir -p /run/php
  if ! pgrep -f "php-fpm: master" >/dev/null; then
    log "starting PHP-FPM"
    setsid php-fpm8.2 -R --fpm-config /etc/php/8.2/fpm/php-fpm.conf
  else
    kill -USR2 "$(cat /run/php/php8.2-fpm.pid 2>/dev/null)" 2>/dev/null || true
  fi
}

prepare_dirs() {
  mkdir -p "$APP_DIR/storage/sessions" "$APP_DIR/storage/logs" "$APP_DIR/storage/cache" "$APP_DIR/assets/images/uploads"
}

configure_apache() {
  a2dismod -q php8.2 mpm_prefork >/dev/null 2>&1 || true
  a2enmod -q mpm_event proxy proxy_fcgi setenvif rewrite headers expires deflate remoteip >/dev/null
  a2disconf -q php8.2-fpm >/dev/null 2>&1 || true
  echo "Listen 3000" > /etc/apache2/ports.conf
  cp "$RUNTIME_DIR/apache-vhost.conf" /etc/apache2/sites-available/arniya.conf
  a2dissite -q 000-default >/dev/null 2>&1 || true
  a2ensite -q arniya >/dev/null
}

install_packages
ensure_env_file
prepare_dirs
start_mariadb
start_php_fpm
configure_apache

log "starting Apache on :3000"
set +u
# shellcheck disable=SC1091
source /etc/apache2/envvars
mkdir -p "$APACHE_RUN_DIR" "$APACHE_LOCK_DIR" "$APACHE_LOG_DIR"
rm -f "$APACHE_PID_FILE"
exec apache2 -DFOREGROUND
