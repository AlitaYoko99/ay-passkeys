# AY Passkeys v1.0.0

Install the ZIP through Plugins > Add New > Upload Plugin and activate it. No Composer command or wp-config.php edit is necessary. Use a separate HTTPS single-site WordPress test installation (PHP 8.2+, WordPress 6.6+). The project uses internal source review and automated security and integration tests; no independent security audit has been performed.

1. Open Settings > AY Passkeys, then Manage my passkeys.
2. Register your passkey in your profile.
3. Save the automatically displayed backup codes offline, then click Activate Passkey. No second administrator or role selection is needed.
4. Sign in with your password; the native passkey prompt starts automatically. A backup code is an optional alternative. Recovery codes are one-use and require the password. A backup-code sign-in grants normal WordPress account permissions for at most 15 minutes, not a general capability sandbox. Sensitive AY Passkeys management operations still require a passkey. Additional passkeys can be managed in your profile.
5. Optional advanced role policy is available for larger installations. Existing configured policies and personal protection persist on update.
6. Server recovery: `wp ay-passkeys recovery <user-id>`, or temporarily deactivate the plugin/rename its folder using server access. Restoring the plugin restores stored protection.

No telemetry or external runtime dependency. Multisite is not supported. Do not convert a protected single-site installation to Multisite: protection is not enforced on a network. A persistent administrative warning is shown on Multisite. Automated upgrade and recovery paths have been tested. Broader physical-device, MariaDB and third-party plugin/SSO compatibility have not been comprehensively verified.

Build using `bash tools/build.sh` (locked Composer dependencies, GnuPG and a signed PHP-Scoper PHAR verified against the documented publisher fingerprint before execution). See [architecture](docs/architecture.md).

## Known registration limitation

During internal browser testing with PHP 8.2, an intermittent WebAuthn public-key decoding error rejected some registration attempts. Subsequent targeted tests succeeded, but the cause has not been confirmed. If registration fails, retry with a new registration ceremony; do not enable protection until registration has succeeded and you have saved your backup codes. Existing protected accounts should keep their working passkey and backup codes. Report recurring failures with your WordPress, PHP and browser versions. No independent security audit has been performed.

## Security reporting

Report suspected vulnerabilities privately using [GitHub's reporting form](https://github.com/AlitaYoko99/ay-passkeys/security/advisories/new). See [SECURITY.md](https://github.com/AlitaYoko99/ay-passkeys/blob/main/SECURITY.md). Do not include credentials or exploit details in public issues.

## Updates and deactivation
Upload the new ZIP and choose Replace current with uploaded. Do not delete the old plugin first. Existing credentials, backup codes and protection settings are retained. The plugin's Settings link is available on the Plugins page. Deactivation temporarily disables protection without removing stored account data; reactivation restores it. Keep your backup codes and server access available.

## Custom frontend
See [Frontend SDK v1](docs/frontend-sdk.md). Opt-in same-origin login, account status, passkey management, personal activation and backup-code rotation.

Installable standalone demo theme is built separately from the plugin. See examples/aypk-frontend-demo/README.md.

First-time native setup: register your passkey, save the automatically displayed backup codes, then click Activate Passkey. Existing unprotected credentials can resume setup with password and passkey verification. Existing integrations may opt in with SDK `setup:true`.

Personal deactivation: confirm your password and passkey. Your keys remain registered. Activate existing passkey to resume protection; save the new backup codes, which replace the previous batch. Mandatory site policies cannot be disabled personally.

The WordPress.org distribution uses standard WordPress language packs; translations become available after approval on translate.wordpress.org. The separately named standalone ZIP bundles German catalogs (de_CH, de_DE, de_AT, de_CH_informal) and registers their path on init. Both packages have identical authentication code and dependencies; build both with tools/build.sh. Translation source and reproducible catalog generator remain in this repository. The English reference theme remains independent. SDK client-side error codes remain stable; integrators translate their own UI.

## Permanent deletion
WordPress Delete (not Deactivate) removes all seven plugin-owned tables, seven known options, two user-meta keys and cleanup schedule on single-site. Affected sessions are invalidated. Unrelated user accounts and data remain. Device-side passkeys are not removed. Multisite deletion does not touch shared metadata or site data; if a former single-site installation is converted, an administrator must plan separate cleanup. Restore from a backup if you need to recover deleted credentials. Never delete the old plugin as part of an update.
