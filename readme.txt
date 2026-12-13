=== AY Passkeys ===
Contributors: alitayoko
Tags: passkeys, webauthn, security, authentication
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Protect WordPress accounts with passkeys and backup codes. Optional role policies and a headless frontend SDK.

== Description ==
AY Passkeys adds a passkey as a second authentication factor after the WordPress password. Users decide when to activate personal protection; administrators can optionally require it for selected roles.

* Native WordPress sign-in and profile integration.
* Automatic backup-code generation after first passkey registration, followed by explicit activation.
* One-time backup codes and replacement passkeys after device loss.
* Personal deactivation and reactivation without registering a new key.
* Optional role policy and security event log.
* Opt-in, same-origin REST API and JavaScript SDK for custom themes.
* Translation-ready interface; WordPress.org language packs are provided through the standard translation system.

No account with an external provider, tracking, telemetry or paid service is required. WebAuthn processing and security data stay on the WordPress installation.

Requirements: HTTPS, a DNS hostname, PHP 8.2 or newer, OpenSSL and JSON, and a single-site WordPress installation. WordPress Multisite is not supported. Do not convert a protected single-site installation to Multisite: AY Passkeys does not enforce protection on a network. Arbitrary SSO and third-party authentication integrations are not guaranteed.

Source code, build instructions and SDK documentation: https://github.com/AlitaYoko99/ay-passkeys

Report suspected vulnerabilities privately: https://github.com/AlitaYoko99/ay-passkeys/security/advisories/new

Security checks include internal source review and automated tests; no independent security audit has been performed. Always keep a site backup and a working recovery path.

== Installation ==
Install AY Passkeys through Plugins > Add New, or upload the plugin ZIP. Test on a separate single-site installation before enabling protection on a live site. No wp-config.php changes are required. Use Settings > AY Passkeys and your own profile to register a passkey, save recovery codes and activate protection. No Composer installation is required for the packaged ZIP.

== Frequently Asked Questions ==

= Are there known compatibility limitations? =

During internal browser testing with PHP 8.2, an intermittent WebAuthn public-key decoding error rejected some registration attempts. Subsequent targeted tests succeeded, but the cause has not been confirmed. If registration fails, retry with a new registration ceremony; do not enable protection until registration has succeeded and you have saved your backup codes. Existing protected accounts should keep their working passkey and backup codes. Report recurring failures with your WordPress, PHP and browser versions. No independent security audit has been performed.

= Does this replace the WordPress password? =

No. Protected accounts require the password and a passkey or a one-time backup code.

= What if I lose my device? =

Sign in with your password and an unused backup code, register a replacement passkey, then sign in with the new passkey. Administrators with server access can use the documented WP-CLI recovery command. Keep backup codes offline. A backup-code login creates a normal WordPress session for your account with a maximum lifetime of 15 minutes; it is not a general capability sandbox. Sensitive AY Passkeys management actions still require a passkey.

= Does deactivation remove my passkeys? =

No. Deactivation suspends protection and preserves data. Reactivation restores stored protection. Updating via ZIP replacement preserves data too.

= What happens if I delete the plugin? =

On supported single-site installations, explicit WordPress plugin deletion permanently removes its registered credentials, backup-code hashes, pending challenges, security events, rate limits, settings and protection metadata. Affected user sessions are revoked. WordPress user accounts and unrelated data are retained. Device-side passkeys are not deleted by WordPress. Back up your site first if you intend to restore protection later. Multisite cleanup is not supported.

= Does it send data to external services? =

No. The plugin uses the browser WebAuthn interface and local WordPress storage. Your device or browser may independently synchronize passkeys through its own provider.

== Screenshots ==
1. Register a passkey directly in your WordPress profile.
2. Save the automatically generated backup codes before activating protection. Codes are redacted in this example.
3. Complete your sign-in with a passkey or choose a backup code instead.
4. Manage registered passkeys in your WordPress profile.
5. Optionally require passkey protection for selected WordPress roles.

== Changelog ==
= 1.0.2 =
* Compatibility with the WordPress.org SVN PHP syntax checker: replace two PHP 8.5-only global constant deprecation attributes in the scoped Symfony UUID polyfill with documentation comments. Values and runtime version guard unchanged.

= 1.0.1 =
* Remove unused vendor test folders and use standard WordPress.org language packs in the directory distribution. Standalone ZIPs retain bundled German translations. No changes to authentication or storage.

= 1.0.0 =
* Finalize release metadata and documentation, including the observed registration reliability limitation and security reporting policy. Authentication behavior and dependencies are unchanged from RC1.

= 1.0.0-rc.1 =
* Release candidate: finalize the plugin description and settings presentation. Retain the tested authentication flow and package safeguards. Not a stable release.

= 0.9.8 =
* Fix the packaged Symfony date polyfill alias order on PHP 8.2. Verify the actual scoped package on each tested PHP runtime; authentication logic unchanged.

= 0.9.7 =
* Explicit administrative warning on unsupported Multisite networks; verify the build tool's publisher signature before execution. Single-site authentication unchanged.

= 0.9.6 =
* Release preparation: contributor metadata, screenshot captions and private security reporting instructions. No authentication, database or interface changes.

= 0.9.5 =
* Serialize login completion with credential revocation and bind issued sessions to the verified security context. Clarify recovery and multisite limitations.

= 0.9.4 =
* Document the existing plugin-specific PHP namespace and the one-time uninstall metadata query for Plugin Check. No authentication or interface changes.

= 0.9.3 =
* Release preparation: explicit uninstall cleanup and improved public documentation.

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
