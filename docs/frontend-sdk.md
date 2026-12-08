# AY Passkeys Frontend SDK v1 – 0.9.0 preview

## Enable from the theme or an integration plugin

```php
add_filter('aypk_frontend_enabled', '__return_true');
add_action('wp_enqueue_scripts', static function () {
    if (function_exists('AY\\Passkeys\\enqueue_frontend')) {
        \AY\Passkeys\enqueue_frontend();
    }
});
```

Enable only on an HTTPS single-site installation with site, home, admin and REST URLs on the same origin. The filter must run for REST requests as well. Load the script on your login/profile pages; no bundled frontend HTML, CSS or redirects. No manual wp-config edit.

```javascript
try {
    const result = await AYPasskeys.login({
        username, password,
        onChallenge: flow => { /* show your own waiting state and backup link */ }
    });
    if (result.status === 'authenticated') location.assign('/my-account/');
    // If no credential remains, result.status is passkey_required and result.flow is available.
} catch (error) {
    // error.code: stable plugin error code for your translations.
    // error.flow: reusable ONLY after local cancellation/unavailable authenticator.
}
```

For custom recovery UI, call beginLogin({username,password}), then confirmPasskey(flow,{signal}) or confirmBackupCode(flow,code). Use AbortController to cancel the browser prompt before switching to recovery, never send parallel finish requests. A server verification failure consumes the challenge: begin again with password. Keep flow in memory only; never persist passwords, challenges or backup codes. Existing WP registration, account verification and logout are owned by the website. Reload the page after authentication to obtain a fresh WordPress REST nonce; account() uses that nonce and returns only current-user status/counts (`method` is `passkey`, `recovery` or `wordpress` for an ordinary WordPress session). Do not infer login from a pending response.

REST: POST ay-passkeys/v1/login/begin, /login/finish, /account, JSON body and X-AYPK-Client: 1, exact Origin, HTTPS, no-store. Account requires WP cookie + X-WP-Nonce. Use rest_url() (supports non-pretty permalinks). No public cross-origin support. No arbitrary redirect parameter. The theme chooses a trusted local destination. Standard WordPress authentication hooks remain in use; custom SSO/registration restrictions must be tested by integrators. No promise of compatibility with arbitrary authentication plugins. Existing core login protections apply; additional generic frontend-specific abuse limits for unprotected accounts are not yet provided.

## Account management (v0.8.2)
After login reload the page for a current cookie-bound REST nonce. The same frontend opt-in applies. All operations address only the current user (including Subscriber); no user ID parameter. Password is the existing WP password. The SDK automatically obtains operation-bound fresh assertions when required.
```javascript
const {passkeys} = await AYPasskeys.listPasskeys(); // hash, label, createdAt (Unix seconds)
await AYPasskeys.registerPasskey({password, label: 'My device'});
const {codes, token} = await AYPasskeys.prepareProtection({password});
// Display/save codes locally. Only after explicit user confirmation:
await AYPasskeys.activateProtection({token}); // activated, reauthenticate
// Render your own login screen and reload after successful login.
await AYPasskeys.renamePasskey({hash, label: 'New name', password});
const result = await AYPasskeys.removePasskey({hash, password});
// If result.reauthenticate, render your login again; all prior sessions are revoked.
const {codes: newCodes} = await AYPasskeys.rotateBackupCodes({password});
```
The last protected key cannot be removed. Revocation needs a different remaining authenticator. Recovery sessions may enroll replacement keys but not list/manage keys or rotate codes; account counts remain available. New code batches replace old codes; show once, never log/cache/persist them in browser storage. Each WebAuthn method accepts an optional AbortSignal. Do not send overlapping operations. REST POST /account/manage JSON action: list, stepup (operation and optional hash/label), enroll_begin, enroll_finish, credential_change, personal_prepare, personal_activate, recovery_rotate. All require same-origin HTTPS, X-AYPK-Client: 1, cookie + X-WP-Nonce. Operation proof fields are stepup_token and stepup_credential. The SDK handles these automatically. Use the returned reauthenticate flag, not WP admin navigation. No WordPress account creation API; site retains its signup flow. Personal protection may be disabled via API; role policy remains admin-only. Preview, not independently audited.

The separately installable reference theme demonstrates login, status, enrollment, rename, revocation, backup codes and personal activation in its own GUI. CI exercises the actual UI for enrollment, rename, activation, rotation and recovery; no WordPress profile or fixture-side security provisioning.

### Streamlined first-time setup (0.8.5)
Opt in to the new first-enrollment flow with `const result = await AYPasskeys.registerPasskey({password, label, setup: true});`. If `result.setup` is present, display `result.setup.codes` immediately, then let the user save them and explicitly click Activate Passkey, calling `AYPasskeys.activateProtection({token: result.setup.token})`. No second password or assertion. The token expires after five minutes and is bound to the session, newly enrolled credential and exact code batch. Existing integrations may continue with `prepareProtection`; `setup` defaults to false for backwards compatibility. Existing inactive credentials, expired tokens or `result.setupError` use the existing password + assertion resume path; never auto-activate them on update. Additional/replacement keys do not regenerate backup codes. After activation reload/sign in again. No change to active accounts.

### Personal deactivation (0.8.6)
`account()` additionally returns `requiredByPolicy` and `canDeactivate`. Only a current passkey-verified session with personal protection and no mandatory policy can deactivate. `await AYPasskeys.deactivateProtection({password})` requests fresh operation-bound passkey proof and returns `{deactivated:true,reauthenticate:true}`. Reload/login again. Credentials and backup-code hashes are retained; backup codes no longer provide a second-factor login while unprotected. Reactivation via `prepareProtection` generates a new batch. Recovery sessions and mandatory role policy cannot use this action. REST manage action `personal_disable`.

### Reactivation (0.8.7)
Use existing `prepareProtection({password})` and `activateProtection({token})` with the retained credential. A fresh assertion and password are required; no new enrollment is needed. The new backup batch replaces previous codes. Present the new codes before the single activation click. No new SDK method or schema change.

Localization: server-side messages use the WordPress locale; SDK client-side error codes and example theme remain independent of the plugin's translations. Theme developers should map error codes to their own localized messages.
