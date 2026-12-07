# AY Passkeys

Development preview v0.3.2. **No login protection is active.** See [architecture](docs/architecture.md).

## Isolated development enrollment
Do not install on a production site. On a disposable, non-multisite WordPress HTTPS test installation with a DNS hostname, run Composer install from the plugin directory using the committed lockfile. Set WP_ENVIRONMENT_TYPE to development or local and explicitly define AY_PASSKEYS_DEV_ENROLLMENT as true in wp-config.php. Only an administrator's own profile exposes the test enrollment. Confirm the current password, enter a name, and register a test passkey. Unscoped vendor dependencies must not be used alongside other plugins; namespace isolation is required before release. Test registrations are not yet suitable for later production enforcement.

Run php tests/environment.php, php tests/storage.php and (with vendor installed) php tests/registration.php. GitHub Actions runs these checks and composer audit. The registration test uses the actual library with synthetic none-attestation fixtures; no browser or actual database is simulated by that test. No claim of WordPress/browser integration until tested.

CI additionally runs a disposable WordPress/MySQL/Chromium fixture with a virtual authenticator. See the Actions run for actual results; no physical device or production compatibility is implied.

Own-profile test credentials are listed, renamed and removed with current-password confirmation. The browser receives existing credential IDs as WebAuthn exclusion descriptors; server-side removal does not remove device credentials. Still development only, no enforcement or last-passkey lockout policy.
