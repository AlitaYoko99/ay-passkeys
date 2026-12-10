#!/usr/bin/env bash
# Disposable GitHub Actions fixture only. Never run against an existing WordPress installation.
set -euo pipefail
: "${RUNNER_TEMP:?}" "${WP_VERSION:?}" "${AYPK_TEST_PASSWORD:?}"
[[ "$WP_VERSION" =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ ]]
repo="$(pwd)"
fixture="$(mktemp -d "$RUNNER_TEMP/aypk-e2e.XXXXXX")"
echo "AYPK_FIXTURE=$fixture" >> "$GITHUB_ENV"
echo "AYPK_ORIGIN=https://aypk.test:8443" >> "$GITHUB_ENV"
echo '127.0.0.1 aypk.test' | sudo tee -a /etc/hosts >/dev/null
sudo systemctl start mysql.service
mysql -uroot -proot -e "CREATE DATABASE aypk_e2e CHARACTER SET utf8mb4; CREATE USER 'aypk_e2e'@'localhost' IDENTIFIED BY 'fixture-only-local-db'; GRANT ALL ON aypk_e2e.* TO 'aypk_e2e'@'localhost';"
curl --fail --silent --show-error --location --retry 3 "https://wordpress.org/wordpress-$WP_VERSION.tar.gz" -o "$fixture/wordpress.tar.gz"
tar -xzf "$fixture/wordpress.tar.gz" -C "$fixture"
wp="$fixture/wordpress"
test -f "$repo/dist/ay-passkeys-1.0.1-wordpress-org.zip"
cat > "$wp/wp-config.php" <<'PHP'
<?php
define('DB_NAME', 'aypk_e2e');
define('DB_USER', 'aypk_e2e');
define('DB_PASSWORD', 'fixture-only-local-db');
define('DB_HOST', 'localhost');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
$table_prefix = 'wp_';
define('WP_HOME', 'https://aypk.test:8443');
define('WP_SITEURL', WP_HOME);
define('WP_ENVIRONMENT_TYPE', 'development');
define('AY_PASSKEYS_DEV_ENROLLMENT', true);
// CI-only marker, read independently in every request; no live PHP source rewrites.
$aypk_marker = dirname(__DIR__) . '/enable-test-login';
clearstatcache(true, $aypk_marker);
if (is_file($aypk_marker)) {
    define('AY_PASSKEYS_DEV_LOGIN_USER', 'aypk-admin');
    if (PHP_SAPI === 'cli-server') { header('X-AYPK-Fixture-Login: enabled'); }
}
unset($aypk_marker);
define('WP_DEBUG', true);
define('WP_DEBUG_DISPLAY', false);
define('WP_DEBUG_LOG', dirname(__DIR__) . '/wp-debug.log');
define('DISABLE_WP_CRON', true);
define('AUTOMATIC_UPDATER_DISABLED', true);
// The fixture backend is bound to loopback and reachable only through its TLS proxy.
$_SERVER['HTTPS'] = 'on';
if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
require_once ABSPATH . 'wp-settings.php';
PHP
# The sole-admin acceptance job uses ordinary default-production WordPress configuration.
# Neither a development environment nor any plugin-specific config constant is supplied.
if [[ "${AYPK_SINGLE_ADMIN:-0}" == "1" ]]; then
  sed -i "/^define('WP_ENVIRONMENT_TYPE'/d; /^define('AY_PASSKEYS_DEV_ENROLLMENT'/d; /\/\/ CI-only marker/,/unset(\$aypk_marker);/d" "$wp/wp-config.php"
fi
# Each run has independent WordPress cookie secrets.
for key in AUTH_KEY SECURE_AUTH_KEY LOGGED_IN_KEY NONCE_KEY AUTH_SALT SECURE_AUTH_SALT LOGGED_IN_SALT NONCE_SALT; do
  sed -i "/define('ABSPATH'/i define('$key', '$(openssl rand -hex 32)');" "$wp/wp-config.php"
done
archive="$repo/dist/ay-passkeys-1.0.1-wordpress-org.zip"
if [[ "${AYPK_STANDALONE:-0}" == "1" ]]; then
  archive="$repo/dist/ay-passkeys-1.0.1-standalone.zip"
fi
if [[ "${AYPK_UPGRADE_BASELINE:-0}" == "1" ]]; then
  archive="$repo/baseline/ay-passkeys-0.7.4-development.zip"
fi
php "$repo/tests/e2e/install.php" "$wp" "$archive"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=aypk.test' -addext 'subjectAltName=DNS:aypk.test' -keyout "$fixture/key.pem" -out "$fixture/cert.pem" 2>/dev/null
PHP_CLI_SERVER_WORKERS=4 php -d opcache.enable_cli=0 -S 127.0.0.1:8089 -t "$wp" >"$fixture/php.log" 2>&1 &
node "$repo/tests/e2e/proxy.mjs" "$fixture" >"$fixture/proxy.log" 2>&1 &
for i in $(seq 1 30); do
  if curl --silent --fail --noproxy '*' --cacert "$fixture/cert.pem" 'https://aypk.test:8443/wp-login.php' >/dev/null; then
    exit 0
  fi
  sleep 1
done
echo 'Fixture failed to start' >&2
exit 1
