=== AY Passkeys ===
Tags: passkeys, webauthn, security, authentication
Requires at least: 6.6
Requires PHP: 8.2
Stable tag: 0.6.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Development foundation for passkey-based WordPress security. No authentication protection yet.

== Description ==
This preview exposes preliminary environment diagnostics under Settings > AY Passkeys. Enrollment is available only on an explicitly enabled isolated development site. It does not alter login or enforce authentication. Do not rely on it for security. Not submitted to WordPress.org.

== Changelog ==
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
