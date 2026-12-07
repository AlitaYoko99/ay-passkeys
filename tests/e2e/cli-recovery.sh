#!/usr/bin/env bash
# Disposable CI fixture. Codes are never printed to the workflow log.
set -euo pipefail
: "$AYPK_FIXTURE"
cd "$AYPK_FIXTURE"
umask 077
name=wp-cli-2.12.0.phar
base=https://github.com/wp-cli/wp-cli/releases/download/v2.12.0
curl --fail --silent --show-error --location --retry 3 "$base/$name" -o "$name"
curl --fail --silent --show-error --location --retry 3 "$base/$name.sha512" -o "$name.sha512"
# Official release checksum may contain only the digest or a filename.
digest="$(awk 'NR==1 {print $1}' "$name.sha512")"
[[ "$digest" =~ ^[a-fA-F0-9]{128}$ ]]
printf '%s  %s\n' "$digest" "$name" | sha512sum -c -
wp="$AYPK_FIXTURE/wordpress"
repo="$GITHUB_WORKSPACE"
php "$repo/tests/e2e/admin-recovery.php" "$wp" before
user="$(php "$name" --path="$wp" user get aypk-admin --field=ID)"
[[ "$user" =~ ^[0-9]+$ ]]
if php "$name" --path="$wp" ay-passkeys recovery 99999999 --yes > "$AYPK_FIXTURE/cli-invalid.log" 2>&1; then
    echo 'CLI unexpectedly accepted missing user' >&2; exit 1
fi
# No --debug, no shell tracing; keep generated secrets in a private temp file only.
out="$(mktemp "$AYPK_FIXTURE/cli-codes.XXXXXX")"
trap 'rm -f "$out" "$out.codes" "$AYPK_FIXTURE/cli-invalid.log"' EXIT
php "$name" --path="$wp" ay-passkeys recovery "$user" --yes > "$out" 2>&1
grep -E '^[a-f0-9]{8}(-[a-f0-9]{8}){3}$' "$out" > "$out.codes"
php "$repo/tests/e2e/admin-recovery.php" "$wp" after < "$out.codes"
