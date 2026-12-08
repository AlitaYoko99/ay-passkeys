=== AY Passkeys ===
Tags: passkeys, webauthn, security, authentication
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.9.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Development-only passkey security for WordPress accounts. Not for production use.

== Description ==
AY Passkeys provides passkey enrollment, personal two-step login, optional role policy and recovery. Preview: test on a separate HTTPS WordPress installation before using on a live site. Not submitted to WordPress.org.

== Installation ==
Upload the development ZIP in Plugins > Add New > Upload Plugin on a disposable single-site test installation. No wp-config.php changes are required. Use Settings > AY Passkeys and your own profile to register a passkey, save recovery codes and activate protection. No Composer installation is required for the packaged ZIP.

== Changelog ==
= 0.9.2 =
* Declare WordPress 7.2 compatibility after successful browser, single-administrator, upgrade, recovery and frontend SDK tests.

= 0.9.1 =
* WordPress Plugin Check remediation: URL API, translation comments, request verification and documented necessary database operations.

= 0.9.0 =
* German localization of native UI and server messages (de_CH, de_DE, de_AT); localized audit event labels.

= 0.8.7 =
* Clear activation of retained passkeys, native and frontend reactivation regression coverage.

= 0.8.6 =
* Self-service personal protection deactivation with password and fresh passkey confirmation. Mandatory policies remain enforced.

= 0.8.5 =
* First passkey registration automatically prepares backup codes, then one-click activation. No extra password or assertion during uninterrupted setup.

= 0.8.4 =
* Display the actual failing stage of personal protection setup and distinguish confirmation rate limits from other failures.

= 0.8.3 =
* Separate installable frontend reference theme with account-management UI. No security-core changes.

= 0.8.2 =
* Headless passkey registration, listing, renaming, revocation, personal protection and backup code rotation for website members.

= 0.8.1 =
* Support query-based WordPress REST URLs without weakening the origin check.

= 0.8.0 =
* Opt-in same-origin REST login and account status, headless JavaScript SDK; frontend credential management is not yet included.

= 0.7.5 =
* Direct Settings link, cleanup scheduling on activation, and verified ZIP update lifecycle fixture.

= 0.7.4 =
* Clear profile protection status, guided first setup, backup-code copy/download and last-key UI guard.

= 0.7.3 =
* Dedicated clean second-factor login screen, automatic native passkey prompt and optional backup-code link.

= 0.7.2 =
* Normal single-site installation without manual wp-config.php flags; single-admin emergency folder-rename test.

= 0.7.1 =
* Personal protection onboarding without role selection or second administrator.

= 0.7.0 =
* Build an installable development ZIP with isolated Composer dependencies and test the actual package.

= 0.6.5 =
* Restrict active policy changes, separate rate limits, and add scheduled data cleanup.

= 0.6.4 =
* Protected credential management with fresh verification, last-key guard and session revocation.

= 0.6.3 =
* Operation-bound fresh passkey verification for recovery rotation and protected policy edits.

= 0.6.2 =
* Atomic password-confirmation limits and administrator recovery preflight.

= 0.6.1 =
* Verify full loss and replacement workflow, code rotation, exact stored hashes, and concurrent recovery consumption.

= 0.6.0 =
* Development-only one-time recovery codes, short recovery sessions, replacement enrollment, local CLI generation and security event log.

= 0.5.1 =
* Revoke verified sessions and pending ceremonies on supported role changes, including removal and reassignment.

= 0.5.0 =
* Development role selection, enrollment preflight, verified session markers and application-password restrictions.

= 0.4.0 =
* Explicitly opted-in single-account native two-step login preview; no production enforcement.

= 0.3.2 =
* Own-profile passkey list, rename, removal, exclusion descriptors and real database concurrency test.

= 0.3.1 =
* Add isolated WordPress, MySQL and virtual browser authenticator integration tests.

= 0.3.0 =
* Development-only WebAuthn registration adapter and own-profile enrollment; locked dependencies and real-library fixture checks.

= 0.2.0 =
* Internal credential and one-time challenge storage; no enrollment or login changes.

= 0.1.0 =
* Initial development foundation and environment diagnostics.
