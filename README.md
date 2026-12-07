# AY Passkeys

Development preview v0.6.5. **No login protection is active.** See [architecture](docs/architecture.md).

## Isolated development enrollment
Do not install on a production site. On a disposable, non-multisite WordPress HTTPS test installation with a DNS hostname, run Composer install from the plugin directory using the committed lockfile. Set WP_ENVIRONMENT_TYPE to development or local and explicitly define AY_PASSKEYS_DEV_ENROLLMENT as true in wp-config.php. Only an administrator's own profile exposes the test enrollment. Confirm the current password, enter a name, and register a test passkey. Unscoped vendor dependencies must not be used alongside other plugins; namespace isolation is required before release. Test registrations are not yet suitable for later production enforcement.

Run php tests/environment.php, php tests/storage.php and (with vendor installed) php tests/registration.php. GitHub Actions runs these checks and composer audit. The registration test uses the actual library with synthetic none-attestation fixtures; no browser or actual database is simulated by that test. No claim of WordPress/browser integration until tested.

CI additionally runs a disposable WordPress/MySQL/Chromium fixture with a virtual authenticator. See the Actions run for actual results; no physical device or production compatibility is implied.

Own-profile test credentials are listed, renamed and removed with current-password confirmation. The browser receives existing credential IDs as WebAuthn exclusion descriptors; server-side removal does not remove device credentials. Still development only, no enforcement or last-passkey lockout policy.

## Development-only two-step login
After enrolling a test credential, set AY_PASSKEYS_DEV_LOGIN_USER to that administrator's exact login name in wp-config.php. The native password flow for that account requires an assertion before a WordPress session is created. Test credential management is blocked while selected. Remove the constant to return to enrollment. Never use this preview in production; existing sessions, other cookie issuers, API/application passwords, recovery, atomic rate limits and production policies remain out of scope. Fixed admin redirect and non-remembered login for this preview.

## Development role policy
Settings > AY Passkeys allows selecting existing WordPress roles (including custom roles). Every affected existing user must have a test credential before activation. Explicit dev flag required. Protected sessions carry a server-side policy marker; unmarked sessions and ordinary cookie issuers are rejected. Application passwords disabled for protected accounts. Protected accounts cannot change the preview policy or manage credentials; server-side recovery is not yet implemented. No production use, no multisite. New/promoted users without enrollment are denied until a trusted enrollment/recovery process is implemented. Changes to the policy rotate the marker generation. The role preflight is not transactional against concurrent role changes.

Development recovery: generate ten codes from a protected passkey-verified profile with current password. Alternatively, on the local development server use `wp ay-passkeys recovery <user-id>` after explicit confirmation. Password remains required. Recovery sessions expire server-side after 15 minutes and support replacement enrollment. Do not use on production.

Policy activation now requires an unselected administrator or an enrolled administrator with unused recovery codes. Local CLI can provision codes before activation. Password confirmations share an atomic five-attempt/300-second budget.

Protected recovery rotation and protected policy edits require fresh operation-bound WebAuthn verification as well as current password. Credential management for protected users remains restricted.

Protected credential changes require fresh action-bound verification. Revocation requires a different remaining passkey and signs out existing sessions.

Active role policies require a protected administrator with fresh proof for subsequent changes. Independent password, step-up and core-login budgets; hourly data cleanup and user deletion cleanup.
