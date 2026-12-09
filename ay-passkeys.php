<?php
/**
 * Plugin Name: AY Passkeys
 * Description: Passkey-based two-step authentication for WordPress accounts. Preview release.
 * Version: 0.9.7
 * Requires at least: 6.6
 * Requires PHP: 8.2
 * License: GPL-2.0-or-later
 * Text Domain: ay-passkeys
 * Domain Path: /languages
 */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

if (!defined('ABSPATH')) {
    exit;
}
add_action('init', static function (): void {
    // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Bundled catalogs are required for standalone ZIP installations before WordPress.org language packs exist.
    load_plugin_textdomain('ay-passkeys', false, dirname(plugin_basename(__FILE__)) . '/languages');
}, 0);
require_once __DIR__ . '/src/Environment.php';
require_once __DIR__ . '/src/Storage.php';

require_once __DIR__ . '/src/Registration.php';
require_once __DIR__ . '/src/Profile.php';
require_once __DIR__ . '/src/Assertion.php';
require_once __DIR__ . '/src/Login.php';
require_once __DIR__ . '/src/Policy.php';
require_once __DIR__ . '/src/Recovery.php';
require_once __DIR__ . '/src/Throttle.php';
require_once __DIR__ . '/src/StepUp.php';
require_once __DIR__ . '/src/Cleanup.php';
require_once __DIR__ . '/src/Onboarding.php';
require_once __DIR__ . '/src/Frontend.php';
require_once __DIR__ . '/src/Protection.php';
add_action('show_user_profile',[Protection::class,'render'],25);
add_action('admin_enqueue_scripts',[Protection::class,'enqueue']);
add_action('wp_ajax_aypk_personal_disable',[Protection::class,'disable']);
add_action('rest_api_init', [Frontend::class, 'register']);
/** Themes call this on wp_enqueue_scripts when their own login/account UI needs the SDK. */
function enqueue_frontend(): void { Frontend::enqueue(); }
add_action('show_user_profile', [Onboarding::class, 'render'], 15);
add_action('admin_enqueue_scripts', [Onboarding::class, 'enqueue']);
add_action('wp_ajax_aypk_personal_prepare', [Onboarding::class, 'prepare']);
add_action('wp_ajax_aypk_personal_activate', [Onboarding::class, 'activate']);
add_filter('wp_authenticate_user', [Throttle::class, 'beforePassword'], 5, 2);
add_action('init', [Cleanup::class, 'schedule']);
add_action(Cleanup::HOOK, [Cleanup::class, 'run']);
add_action('deleted_user', [Cleanup::class, 'deleted']);
register_activation_hook(__FILE__, [Cleanup::class, 'schedule']);
register_deactivation_hook(__FILE__, [Cleanup::class, 'unschedule']);
add_filter('plugin_action_links_' . plugin_basename(__FILE__), static function(array $links): array {
    if (current_user_can('manage_options')) {
        array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=ay-passkeys')) . '">' . esc_html__('Settings','ay-passkeys') . '</a>');
    }
    return $links;
});
add_action('wp_ajax_aypk_stepup_begin', [StepUp::class, 'begin']);
add_action('admin_enqueue_scripts', [StepUp::class, 'enqueue'], 5);
add_action('show_user_profile', [Recovery::class, 'render'], 20);
add_action('admin_enqueue_scripts', [Recovery::class, 'enqueue']);
add_action('wp_ajax_aypk_recovery_generate', [Recovery::class, 'generateAjax']);
if (defined('WP_CLI') && WP_CLI) {
    \WP_CLI::add_command('ay-passkeys recovery', [Recovery::class, 'cli']);
}

add_filter('map_meta_cap', [Policy::class, 'protectAdmin'], PHP_INT_MAX, 4);
add_filter('send_auth_cookies', [Policy::class, 'cookies'], PHP_INT_MAX, 6);
add_filter('determine_current_user', [Policy::class, 'current'], PHP_INT_MAX);
add_action('auth_redirect', [Policy::class, 'adminRedirect'], PHP_INT_MAX);
add_filter('wp_is_application_passwords_available_for_user', [Policy::class, 'applicationPasswords'], PHP_INT_MAX, 2);
add_action('admin_post_aypk_policy', [Policy::class, 'save']);
add_action('set_user_role', [Policy::class, 'roleSet'], 10, 3);
add_action('add_user_role', [Policy::class, 'roleAdded'], 10, 2);
add_action('remove_user_role', [Policy::class, 'roleRemoved'], 10, 2);

add_action('login_form_login', [Login::class, 'native']);
add_filter('authenticate', [Login::class, 'gate'], PHP_INT_MAX, 3);
add_action('wp_login_failed', [Login::class, 'pendingScreen'], -PHP_INT_MAX, 2);
add_action('login_enqueue_scripts', [Login::class, 'enqueue']);
add_action('login_form_aypk_verify', [Login::class, 'finish']);

add_action('show_user_profile', [Profile::class, 'render']);
add_action('admin_enqueue_scripts', static function(string $hook): void {
    if ($hook!=='profile.php' || !Profile::enabled()) { return; }
    wp_register_script('aypk-backup-tools',plugins_url('assets/backup-tools.js',__FILE__),[],'0.7.4',true);
    wp_localize_script('aypk-backup-tools','aypkBackupText',[
        'copied'=>__('Backup codes copied. Store them somewhere safe.','ay-passkeys'),
        'copyFailed'=>__('Copy unavailable. Select and copy the codes or download them.','ay-passkeys'),
        'downloaded'=>__('Backup code download started. Keep the file somewhere safe.','ay-passkeys'),
    ]);
},1);
add_action('admin_enqueue_scripts', [Profile::class, 'enqueue']);
add_action('wp_ajax_aypk_enroll_begin', [Profile::class, 'begin']);
add_action('wp_ajax_aypk_enroll_finish', [Profile::class, 'finish']);
add_action('wp_ajax_aypk_manage', [Profile::class, 'manage']);

/** A network is explicitly unsupported; show a persistent warning, not a false protection claim. */
function multisite_notice(): void
{
    if (!is_multisite() || (!current_user_can('manage_options') && !current_user_can('manage_network_options'))) {
        return;
    }
    echo '<div class="notice notice-error"><p>' . esc_html__('AY Passkeys does not protect WordPress Multisite. Passkey enforcement is inactive on this network. Do not rely on this plugin for authentication protection here.', 'ay-passkeys') . '</p></div>';
}
add_action('admin_notices', __NAMESPACE__ . '\\multisite_notice');
add_action('network_admin_notices', __NAMESPACE__ . '\\multisite_notice');

add_action('admin_menu', static function (): void {
    add_options_page(
        __('AY Passkeys', 'ay-passkeys'),
        __('AY Passkeys', 'ay-passkeys'),
        'manage_options',
        'ay-passkeys',
        __NAMESPACE__ . '\\render_settings'
    );
});

function render_settings(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Access denied.', 'ay-passkeys'));
    }
    $origin = Environment::origin(site_url());
    $checks = [
        __('PHP 8.2 or newer', 'ay-passkeys') => PHP_VERSION_ID >= 80200,
        __('OpenSSL extension', 'ay-passkeys') => extension_loaded('openssl'),
        __('JSON extension', 'ay-passkeys') => extension_loaded('json'),
        __('HTTPS site URL with DNS hostname', 'ay-passkeys') => $origin !== null,
        __('Current request uses HTTPS', 'ay-passkeys') => is_ssl(),
    ];
    echo '<div class="wrap"><h1>' . esc_html__('AY Passkeys', 'ay-passkeys') . '</h1>';
    echo '<div class="notice notice-warning inline"><p>' .
        esc_html__('Preview release: test on a separate HTTPS WordPress installation before using on a live site. Protection starts only after explicit activation.', 'ay-passkeys') .
        '</p></div>';
    echo '<h2>'.esc_html__('My account','ay-passkeys').'</h2>';
    echo '<p>'.esc_html(Policy::target(wp_get_current_user())?__('Passkey protection is active.','ay-passkeys'):__('Passkey protection is not active. Register your passkey and activate protection for your own account.','ay-passkeys')).'</p>';
    echo '<p><a class="button button-primary" href="'.esc_url(admin_url('profile.php').'#aypk-enrollment').'">'.esc_html__('Manage my passkeys','ay-passkeys').'</a></p>';
    echo '<details><summary>'.esc_html__('Technical diagnostics','ay-passkeys').'</summary>';
    echo '<h2>' . esc_html__('Environment checks', 'ay-passkeys') . '</h2>';
    echo '<table class="widefat striped"><tbody>';
    foreach ($checks as $label => $passed) {
        echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' .
            esc_html($passed ? __('Passed', 'ay-passkeys') : __('Not passed', 'ay-passkeys')) . '</td></tr>';
    }
    echo '</tbody></table>';
    if ($origin !== null) {
        echo '<p>' . esc_html__('Candidate origin:', 'ay-passkeys') . ' <code>' . esc_html($origin) . '</code></p>';
        echo '<p>' . esc_html__('Candidate relying party ID:', 'ay-passkeys') . ' <code>' .
            esc_html((string) wp_parse_url($origin, PHP_URL_HOST)) . '</code></p>';
    }
    echo '<p>' . esc_html__('These checks are preliminary and do not certify WebAuthn readiness.', 'ay-passkeys') . '</p>';
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only disclosure state, not an operation.
    echo '</details><details' . (isset($_GET['aypk_policy'])?' open':'') . '><summary>'.esc_html__('Advanced role policy','ay-passkeys').'</summary>';
    Policy::render();
    echo '</details>';
    Recovery::renderAudit();
    echo '</div>';
}
