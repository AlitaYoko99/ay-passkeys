#!/usr/bin/env bash
# Build only from the locked dependency graph. Never run this on a live WP installation.
set -euo pipefail
repo="$(cd "$(dirname "$0")/.." && pwd)"
cd "$repo"
version="$(sed -n 's/^ \* Version: //p' ay-passkeys.php)"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-rc\.[1-9][0-9]*)?$ ]]
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/input" "$work/package/ay-passkeys" dist
composer install --no-dev --no-interaction --prefer-dist --no-progress --no-plugins --no-scripts
composer audit --locked
cp -R vendor composer.json composer.lock "$work/input/"
# Remove only verified test-only upstream directories BEFORE scoping and
# regenerating authoritative Composer class maps. Preserve runtime code and licenses.
for relative in doctrine/deprecations/src/PHPUnit symfony/clock/Test; do
    test -d "$work/input/vendor/$relative"
    rm -r "$work/input/vendor/$relative"
done
# Pinned build tool, not shipped with the plugin.
curl --fail --silent --show-error --location --retry 3 https://github.com/humbug/php-scoper/releases/download/0.18.17/php-scoper.phar -o "$work/scoper.phar"
# Verify the upstream detached signature before executing the PHAR.
# Publisher fingerprint documented by PHP-Scoper at tag 0.18.17.
signer=74A754C9778AA03AA451D1C1A000F927D67184EE
curl --fail --silent --show-error --location --retry 3 https://github.com/humbug/php-scoper/releases/download/0.18.17/php-scoper.phar.asc -o "$work/scoper.phar.asc"
mkdir -m 700 "$work/gnupg"
gpg --homedir "$work/gnupg" --batch --keyserver hkps://keys.openpgp.org --recv-keys "$signer"
gpg --homedir "$work/gnupg" --batch --no-auto-key-retrieve --status-fd 1 --verify "$work/scoper.phar.asc" "$work/scoper.phar" > "$work/scoper-signature.status"
# VALIDSIG contains the signing key fingerprint and (for subkeys) the primary key fingerprint.
awk -v signer="$signer" '$1=="[GNUPG:]" && $2=="VALIDSIG" && ($3==signer || $NF==signer) {ok=1} END {exit !ok}' "$work/scoper-signature.status"
echo "PHP-Scoper signature verified against pinned publisher fingerprint $signer"
sha256sum "$work/scoper.phar"
php "$work/scoper.phar" --version
cp tools/scoper.inc.php "$work/input/scoper.inc.php"
(
    cd "$work/input"
    php "$work/scoper.phar" add-prefix --config=scoper.inc.php --output-dir="$work/scoped" --no-interaction
)
# Composer derives its global initialization class from the lock hash by default.
# Use a private suffix so a second plugin with the identical lock can coexist.
composer --working-dir="$work/scoped" config autoloader-suffix AYPKVendor070
composer dump-autoload --working-dir="$work/scoped" --no-dev --classmap-authoritative --no-plugins --no-scripts
pkg="$work/package/ay-passkeys"
cp -R ay-passkeys.php uninstall.php src assets readme.txt README.md SECURITY.md LICENSE composer.json composer.lock "$pkg/"
cp -R "$work/scoped/vendor" "$pkg/vendor"
php tools/patch-scoped.php "$pkg/vendor"
# Only two adapter source files import third-party symbols; keep all WP symbols untouched.
python3 - "$pkg" <<'PY'
from pathlib import Path
import sys
p=Path(sys.argv[1])
for name in ['Registration.php','Assertion.php']:
    f=p/'src'/name
    s=f.read_text()
    s=s.replace('use Webauthn\\','use AYPKVendor\\Webauthn\\')
    assert 'use AYPKVendor\\Webauthn\\' in s
    f.write_text(s)
for f in (p/'src').glob('*.php'):
    s=f.read_text()
    if '/vendor/autoload.php' in s:
        f.write_text(s.replace('/vendor/autoload.php','/vendor/scoper-autoload.php'))
PY
# Keep original upstream notices even if a scoper finder omits a license file.
python3 - "$work/input/vendor" "$pkg/vendor" <<'PY'
from pathlib import Path
import shutil,sys
src,dst=map(Path,sys.argv[1:])
for f in src.rglob('*'):
    if f.is_file() and f.name.lower().startswith(('license','licence','copying','notice','copyright')):
        target=dst/f.relative_to(src)
        target.parent.mkdir(parents=True,exist_ok=True)
        shutil.copyfile(f,target)
PY
test -f "$pkg/vendor/scoper-autoload.php"
php tools/check-package.php "$pkg" "$repo/vendor/autoload.php"
# Verify actual credential validation, both standalone and after another Composer tree is loaded.
mkdir "$pkg/tests"
python3 - "$pkg" <<'PY'
from pathlib import Path
import sys
p=Path(sys.argv[1])
s=Path('tests/registration.php').read_text().replace('/vendor/autoload.php','/vendor/scoper-autoload.php').replace('use Webauthn\\','use AYPKVendor\\Webauthn\\')
(p/'tests/registration.php').write_text(s)
PY
php "$pkg/tests/registration.php"
php -d "auto_prepend_file=$repo/vendor/autoload.php" "$pkg/tests/registration.php"
rm -r "$pkg/tests"
# Verify the actual shipped tree before archiving. No test directories or stale class maps.
python3 tools/check-distribution.py "$pkg" wordpress-org
archive="$repo/dist/ay-passkeys-$version-wordpress-org.zip"
rm -f "$archive"
(cd "$work/package" && zip -q -r "$archive" ay-passkeys)
unzip -tq "$archive"
(cd "$repo/dist" && sha256sum "$(basename "$archive")" > "$(basename "$archive").sha256")
echo "Built $(basename "$archive")"
# The standalone distribution differs only in bundled localization and its loader.
# Generate it from the very same scoped runtime tree; no second dependency build.
python3 tools/build-translations.py "$pkg/languages"
python3 - "$pkg" <<'PY'
from pathlib import Path
import sys
p=Path(sys.argv[1])/'ay-passkeys.php'
s=p.read_text()
anchor="require_once __DIR__ . '/src/Environment.php';"
assert s.count(anchor)==1
hook="""add_action('init', static function (): void {
    // Standalone ZIP only: bundled catalogs are needed before directory language packs exist.
    load_plugin_textdomain('ay-passkeys', false, dirname(plugin_basename(__FILE__)) . '/languages');
}, 0);
"""
s=s.replace(" * Text Domain: ay-passkeys\n"," * Text Domain: ay-passkeys\n * Domain Path: /languages\n").replace(anchor,hook+anchor)
p.write_text(s)
PY
python3 tools/check-distribution.py "$pkg" standalone
archive="$repo/dist/ay-passkeys-$version-standalone.zip"
rm -f "$archive"
(cd "$work/package" && zip -q -r "$archive" ay-passkeys)
unzip -tq "$archive"
(cd "$repo/dist" && sha256sum "$(basename "$archive")" > "$(basename "$archive").sha256")
echo "Built $(basename "$archive")"
