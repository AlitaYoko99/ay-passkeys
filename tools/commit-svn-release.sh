#!/usr/bin/env bash
# Only invoke after the exact release package has been staged and checked.
# The production workflow supplies a fixed WordPress.org URL. The local test uses file://.
set -euo pipefail
url="$1"
wc="$2"
release="$3"
version="$4"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
: "${SVN_USERNAME:?}" "${SVN_PASSWORD:?}"
cd "$wc"
test -d trunk && test -d assets && test -d tags
test ! -e "tags/$version"
diff -qr "$release/ay-passkeys" trunk
auth_svn() {
    printf '%s\n' "$SVN_PASSWORD" | svn --non-interactive --no-auth-cache --username "$SVN_USERNAME" --password-from-stdin "$@"
}
# Small graphics transaction first. This also establishes write access.
if [[ -n "$(svn status assets)" ]]; then
    auth_svn commit -m "AY Passkeys: directory artwork for $version" assets
else
    echo "Directory artwork unchanged; skipping commit."
fi
check="$(mktemp -d)"
trap 'rm -rf "$check"' EXIT
if test -d "$release/directory-assets"; then
    svn export --non-interactive --no-auth-cache "$url/assets" "$check/assets"
    for f in "$release/directory-assets/"*; do
        cmp "$f" "$check/assets/$(basename "$f")"
    done
fi
# The full runtime is one atomic transaction. Never expose partial plugin code.
# No local tag copy: thousands of duplicate add operations are avoided.
if [[ -n "$(svn status trunk)" ]]; then
    auth_svn commit -m "AY Passkeys: verified trunk $version" trunk
else
    echo "Trunk unchanged; skipping commit."
fi
# Obtain a concrete revision, verify the entire trunk, and pin the remote copy to it.
revision="$(svn info --non-interactive --no-auth-cache --show-item revision "$url/trunk")"
[[ "$revision" =~ ^[0-9]+$ ]]
svn export --non-interactive --no-auth-cache -r "$revision" "$url/trunk@$revision" "$check/trunk"
diff -qr "$release/ay-passkeys" "$check/trunk"
echo "Verified full trunk at revision $revision."
# Check the working copy before tag creation; SVN itself also refuses an existing destination.
svn update --non-interactive --no-auth-cache tags
test ! -e "tags/$version"
auth_svn copy -r "$revision" "$url/trunk@$revision" "$url/tags/$version" -m "AY Passkeys: tag verified release $version"
echo "Server-side tag created; outer workflow will verify tag, trunk and graphics."
