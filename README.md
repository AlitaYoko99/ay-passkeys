# AY Passkeys v0.7.1 – development preview

**Do not install on production.** This package is intended for a separate disposable HTTPS single-site WordPress test instance. Production enforcement is deliberately disabled.

## Install the packaged ZIP

Upload the generated development ZIP through Plugins > Add New > Upload Plugin. It includes the locked, namespace-prefixed runtime libraries; no Composer command is needed on the target. Set `WP_ENVIRONMENT_TYPE` to `development` or `local` and define `AY_PASSKEYS_DEV_ENROLLMENT` as true in wp-config.php. Without these explicit flags the preview does not enforce authentication.

1. Sign in normally and open your own profile. Register a named passkey with current password.
2. For your own administrator account, use Protect my account in the profile, create recovery codes, save them, and activate protection. No other administrator or role selection needed. For legacy test fixtures optionally set `AY_PASSKEYS_DEV_LOGIN_USER` to its exact username after enrollment. Alternatively use Settings > AY Passkeys for a role policy. Keep a separate recovery path; policy preflight must pass.
3. Sign in using password plus passkey. Generate recovery codes from the verified profile with password and fresh passkey; save them offline.
4. Add, rename and revoke passkeys with fresh verification. Revocation requires a different remaining key and signs out prior sessions.
5. Local server operator emergency procedure: `wp ay-passkeys recovery <user-id>` (password still required). Only the development instance is supported.

Recovery sessions last 15 minutes and retain ordinary WP permissions; not a capability sandbox. Existing role/session checks, limits, cleanup and audit are preview functionality. Multisite, arbitrary SSO, simultaneous administrative mutations, full lifecycle safeguards, physical authenticator testing and independent security review remain open.

## Build and tests

Source uses unscoped locked dependencies only for development checks. Run `bash tools/build.sh` on a build host with Composer, PHP, Python 3, curl, zip and unzip. PHP-Scoper prefixes vendor libraries with AYPKVendor; only the two adapter imports and loader paths are changed in the distribution. GitHub Actions publishes a development ZIP and SHA-256 manifest as a build artifact, then uses that ZIP for WordPress browser/DB/CLI tests. No WordPress.org submission or production release.

See [architecture](docs/architecture.md) for design history and limits.
