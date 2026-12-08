# AY Passkeys Frontend Demo 0.8.7.1

Install the separate theme ZIP and AY Passkeys 0.8.7 on a disposable HTTPS single-site WordPress installation. Activate the plugin, then activate the theme. Visit the site root and sign in as an existing WordPress user (Subscriber or administrator). The theme replaces the entire public-facing site; **do not activate on an existing production website**. It is not a site design or signup system.

All account UI is contained in index.php, style.css and account.js. The theme enables the opt-in API in functions.php, and calls only the public JavaScript SDK for security operations. It renders status, enrollment, rename/revoke, backup-code preparation and activation, code rotation, backup login and recovery replacement. No security data is persisted in local storage. Use the WordPress account creation flow or your own validated registration process. Reload after activation/revocation to obtain a fresh session. Personal protection may be disabled with current password and fresh passkey proof if no role policy requires it. The download is plaintext. Copy into secure storage and delete any unnecessary file.

See the plugin repository docs/frontend-sdk.md for integration. This is a reference, not a production theme. The original native WordPress login remains unchanged.
