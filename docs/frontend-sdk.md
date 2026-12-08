# AY Passkeys Frontend SDK v1 – 0.8.1 preview

## Enable from the theme or an integration plugin

```php
add_filter('aypk_frontend_enabled', '__return_true');
add_action('wp_enqueue_scripts', static function () {
    if (function_exists('AY\\Passkeys\\enqueue_frontend')) {
        \\AY\\Passkeys\\enqueue_frontend();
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

**Scope:** login with password/passkey or backup code, unprotected normal login, read-only account status. Frontend enrollment/rename/revoke/activation/code rotation APIs are NOT available yet. Existing WP-native management remains. Preview for testing, not independently security-audited.
