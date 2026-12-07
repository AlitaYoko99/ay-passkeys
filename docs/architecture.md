# AY Passkeys — design and release gates

Status: 0.1.0 development foundation, not an authentication implementation.

## Security boundary
Default target: password plus WebAuthn verification before WordPress issues a login session. Optional passwordless login is a later, separate policy. Validate challenge, exact origin, RP ID, signature, user handle/credential ownership and required user verification through a vetted library. No custom cryptography.

## Enrollment and persistence
Use trusted configured HTTPS origin (not Host or forwarded request headers), exact host RP ID by default; domain changes require explicit migration/re-enrollment. Validate browser origins and deployment configuration before enabling. Store credential public data, opaque user handles and counters; unique credential IDs, multiple credentials, no biometric data. Challenge records are random, short-lived, scoped to user, operation and pending login; atomically consume on use. No password stored in a pending flow. First enrollment must use a controlled bootstrap or trusted administrator invitation with recent authentication; never treat password possession alone as sufficient after enforcement. Support synced authenticators according to library rules, not a universal monotonically increasing counter.

## Enforcement
Use a final pre-cookie authentication gate for native login, issue cookies only after completed verification. Never use wp_login as the primary gate (cookies are already issued). Audit REST, application passwords, XML-RPC, third-party SSO, custom login forms, existing sessions, password resets and role elevation. Protect selected roles and capabilities including custom roles; do not gate public admin-ajax or admin-post indiscriminately. Restrict unsupported privileged paths when enforcing; document compatibility and explicit service-account policy. Multisite is a separate release gate.

## Recovery
Single-use hashed recovery codes, explicit authenticated management and revocation, rate limits, no email-only bypass. Define last-admin safeguards and server-side WP-CLI recovery. Do not log secrets, credential material, challenges or passwords.

## Dependencies
PHP 8.2 minimum; WordPress 6.6 minimum proposed, not yet tested. web-auth/webauthn-lib 5.3.18 candidate pinned in composer.json, MIT; verify transitive licenses, audit and lock dependencies, isolate namespaces before packaging. Do not load an unscoped vendor tree into WordPress. No external runtime services or telemetry. Composer and dependency tree not yet installed; diagnostics do not need them.

## Release gates
1. Resolve and audit dependencies; build reproducible scoped vendor artifact.
2. Implement and test real enrollment, then end-to-end password + passkey login.
3. Test wrong origin/RP/challenge, replay and races, invalid signature, wrong user, missing UV, expired flow, login throttling and recovery; audit bypass routes and session invalidation.
4. Real browser and authenticator tests, WordPress/PHP matrix, multisite and plugin compatibility, Plugin Check and independent security review.
5. Build installable release ZIP; only then submit to WordPress.org. No stable or production release from this foundation.

## 0.2.0 storage implementation
Two per-site InnoDB tables, using a unique hash of the raw credential ID and an independent random ceremony token. Challenges retain the exact server-generated options, expire after 300 seconds, bind to the user, operation and high-entropy session/flow secret, and are consumed by a conditional DELETE; a request may proceed only after deleting exactly one row. Only public credential data serialized by the verifier may be passed to insertVerified; that method is not a verifier. No automatic provisioning or endpoint is enabled yet. Before enrollment, verify dbDelta, collation/engine/indexes, real concurrent consumption, cleanup and rate limits on WordPress/MySQL/MariaDB; add stable opaque user handles and trusted enrollment/reauthentication. A session binding must be server-derived, not provided by a request. Do not treat the standalone mock tests as database or authentication tests.

## 0.3.0 experimental registration
Locked exact audited dependency artifact from run 47779447859 imported with both SHA-256 checks via one-time workflow (self-removed). Native profile UI and authenticated AJAX, current password confirmation, session binding including password hash, per-site opaque HMAC user handle, own account only, exact HTTPS origin and RP, required UV, explicit none attestation, library verifier and one-time stored options. Gated on explicit AY_PASSKEYS_DEV_ENROLLMENT and local/development WordPress, single-site only, manage_options, installed vendor. Unscoped vendor is deliberately development-only; no login hooks. Real-library fixture tests do not substitute for browser, WordPress or SQL integration. Coarse transient throttle is non-atomic, table installation verifies primary keys only, exclusion list is not populated, management/list/revocation and cleanup on user deletion are not implemented. Do not enable in production or reuse preview credentials for enforcement until migration and validation are designed. Production bootstrap, atomic rate limits, namespaced build and full database/browser tests are required.

## 0.3.1 integration test fixture
Disposable GitHub-hosted runner, WordPress 6.6.9 and 6.9.10, real MySQL, loopback TLS proxy and Chromium virtual CTAP2 authenticator. CI-only certificate bypass in isolated browser; no production configuration change. Tests exercise normal login, nonce/password/origin rejection, actual browser enrollment, replay, unauthenticated requests, credential ownership and database persistence. Test execution must be verified before calling integration complete. No physical authenticator or production readiness claim.

## 0.3.2 test credential management
Own user/RP-scoped metadata listing, rename and removal; all mutations require the current password and authenticated same-origin POST with nonce. No raw record is exposed to the UI. Existing credential IDs populate exclusion descriptors. Limit 100 is a development bound, not a transactional production quota. Last-passkey removal is intentionally possible because preview login enforcement is off; production recovery/last-key policy remains open. Two independent PHP/MySQL connections exercise one-time challenge consumption. Real-browser tests cover listing, persisted rename, cross-account denial, removal and re-registration.

## 0.4.0 native development login
Explicit named dev account only; late authenticate gate returns WP_Error before wp_signon can issue cookies. Native password validation plus same-origin HTTPS POST, 256-bit secure HttpOnly SameSite Strict host-only pending cookie, password-hash-bound one-time challenge. Assertion uses locked library, exact origin/RP, allow list, ownership, UV, signature, and compare-and-swap of credential record. Success sends normal WP cookies and wp_login event, fixed admin redirect, no remember-me. Test profile mutations blocked for selected account. No production enforcement: existing sessions and direct cookie issuers/alternate API paths not comprehensively gated; no atomic rate limits, recovery, final revocation-race policy, or scoped vendor. Browser CI checks cookies and denied admin access before proof, invalid signature and replay. Test results must be verified.

## 0.5.0 role policy preview
Development flag only, custom role slugs supported; named-account flag retained for regression tests. Settings form requires administrator, current password, nonce and exact HTTPS origin, rejects activation if any selected existing user lacks a credential. Protected accounts cannot change the policy or manage credentials until trusted reauthentication/recovery exists. Policy generation and password hash bound to server-side WP session metadata; send_auth_cookies blocks ordinary cookie issuance, determine_current_user validates marked logged-in cookie, auth_redirect handles direct admin validation, application-password availability denied for targets. No claim to cover arbitrary plugin PHP or SSO, concurrency of role changes or all REST paths; tests required. Newly targeted users without credentials are denied, not silently exempted. Recovery and proper enrollment lifecycle remain mandatory release gates.

## 0.5.1 role transition hardening
The verified session marker and pending flow binding now include sorted current roles and a per-user random role-change epoch. Standard WordPress set/add/remove role hooks rotate the epoch and revoke server-side sessions when the user is currently or was previously targeted. This prevents reuse of a marked session or pending flow after removing and reassigning a protected role. Direct database edits, arbitrary privileged plugin code, role-definition changes, and simultaneous in-flight role-change/authentication races are not covered by this claim. Role promotion without a credential still needs a controlled production enrollment/recovery lifecycle. Browser tests exercise removal/reassignment, stale marked cookie, invalidated pending ceremony, and fresh passkey login.
