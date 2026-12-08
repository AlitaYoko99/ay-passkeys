<?php
defined('ABSPATH') || exit;
nocache_headers();
$available=function_exists('AY\\Passkeys\\enqueue_frontend') && \AY\Passkeys\Frontend::enabled();
?><!doctype html>
<html <?php language_attributes(); ?>><head><meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><title>My account</title><?php wp_head(); ?></head>
<body <?php body_class(); ?>><?php wp_body_open(); ?>
<main class="shell">
<header class="brand"><span class="eyebrow">AY PASSKEYS · REFERENCE THEME</span><h1>My account</h1></header>
<?php if (!$available): ?>
<section class="panel"><h2>Passkeys unavailable</h2><p>Activate AY Passkeys 0.8.7 or later on an HTTPS single-site installation.</p></section>
<?php elseif (is_user_logged_in()): ?>
<p id="signed-in">Signed in as <?php echo esc_html(wp_get_current_user()->user_login); ?></p>
<section class="panel" aria-labelledby="security-heading">
<h2 id="security-heading">Account security</h2>
<p id="account-result" role="status">Loading account…</p>
<button type="button" class="quiet" id="account-status">Refresh status</button>
<p id="recovery-note" hidden>You signed in with a backup code. Add a replacement passkey, then sign out and sign in with it.</p>
</section>
<section class="panel" id="keys-panel" hidden>
<h2>Your passkeys</h2>
<ul id="key-list"></ul><p id="no-keys" hidden>No passkeys registered.</p>
<button type="button" id="add-key">Add passkey</button>
</section>
<section class="panel" id="setup-panel" hidden>
<h2>Activate registered passkey</h2><p>Use your existing passkey to turn protection on. New backup codes replace any previous codes. No new passkey registration is needed.</p>
<button type="button" id="prepare-protection">Activate existing passkey</button>
</section>
<section class="panel" id="rotation-panel" hidden>
<h2>Backup codes</h2><p id="backup-count"></p><p>Creating new codes invalidates all previous codes.</p>
<button type="button" class="secondary" id="rotate-codes">Replace backup codes</button>
</section>
<section class="panel" id="codes-panel" hidden>
<h2>Save your backup codes</h2><p>These codes are shown only once. Keep them somewhere safe.</p>
<pre id="display-codes"></pre>
<button type="button" class="secondary" id="copy-codes">Copy</button> <button type="button" class="secondary" id="download-codes">Download</button>
<div id="activation-controls" hidden><p>Save these codes before activating your passkey.</p><button type="button" id="activate-protection" disabled>Activate Passkey</button></div>
<button type="button" class="quiet" id="close-codes">Close</button>
</section>
<section class="panel" id="disable-panel" hidden><h2>Deactivate passkey protection</h2><p>Future sign-ins will require only your password. Your registered passkeys are retained. You will be signed out.</p><button type="button" class="secondary" id="disable-protection">Deactivate Passkey</button></section>
<p id="account-message" role="status" aria-live="polite"></p>
<dialog id="operation-dialog"><form id="operation-form" method="dialog">
<h2 id="operation-title"></h2><p id="operation-description"></p>
<label id="operation-label-row" hidden>Passkey name<input id="operation-label" maxlength="80"></label>
<label>Current password<input id="operation-password" type="password" autocomplete="current-password" required maxlength="4096"></label>
<p id="operation-message" role="status"></p>
<div class="actions"><button type="submit" id="operation-submit">Continue</button><button type="button" class="secondary" id="operation-cancel">Cancel</button></div>
</form></dialog>
<p><a href="<?php echo esc_url(wp_logout_url(home_url('/'))); ?>">Sign out</a></p>
<?php else: ?>
<section class="panel">
<form id="custom-login" method="post" autocomplete="on"><h2>Sign in</h2>
<label>Username or email<input id="username" autocomplete="username" required></label>
<label>Password<input id="password" type="password" autocomplete="current-password" required></label>
<button type="submit" disabled>Sign in</button></form>
<div id="second-step" hidden><h2>Confirm your passkey</h2><p>Confirm on your device to finish signing in.</p>
<button type="button" id="retry-passkey" hidden>Continue with passkey</button>
<button type="button" class="quiet" id="backup-link" hidden>Use a backup code instead</button>
<form id="backup-form" method="post" hidden><label>Backup code<input id="backup-code" autocomplete="off" required maxlength="35" spellcheck="false"></label><button>Sign in</button></form>
<button type="button" class="quiet" id="restart-login">Back to sign in</button></div>
<p id="login-status" role="status" aria-live="polite"></p>
</section>
<?php endif; ?>
<noscript><p>JavaScript is required for this example.</p></noscript>
<footer>Independent example interface · no WordPress admin screens</footer>
</main><?php wp_footer(); ?></body></html>
