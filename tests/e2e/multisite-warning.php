<?php
declare(strict_types=1);
// Isolated branch test: WordPress defines MULTISITE during bootstrap, so
// exercise the network branch in a separate PHP process with narrow WP stubs.
if (($argv[2]??'')==='network-branch') {
    define('ABSPATH',__DIR__.'/');
    function is_multisite(): bool {return true;}
    $GLOBALS['aypk_test_caps']=['manage_options'=>true];
    function current_user_can($cap): bool {return !empty($GLOBALS['aypk_test_caps'][$cap]);}
    function esc_html__($text,$domain): string {return htmlspecialchars($text,ENT_QUOTES,'UTF-8');}
    function add_action(...$args): void {}
    function add_filter(...$args): void {}
    function register_activation_hook(...$args): void {}
    function register_deactivation_hook(...$args): void {}
    function plugin_basename($path): string {return basename($path);}
    require $argv[1].'/wp-content/plugins/ay-passkeys/ay-passkeys.php';
    if (AY\Passkeys\Policy::enabled()) {throw new RuntimeException('Network policy unexpectedly enabled');}
    foreach (['manage_options','manage_network_options'] as $cap) {
        $GLOBALS['aypk_test_caps']=[$cap=>true];
        ob_start(); AY\Passkeys\multisite_notice(); $notice=ob_get_clean();
        if(strpos($notice,'notice-error')===false||strpos($notice,'Passkey enforcement is inactive')===false){throw new RuntimeException('Missing network warning for '.$cap);}
    }
    $GLOBALS['aypk_test_caps']=[];
    ob_start(); AY\Passkeys\multisite_notice(); $notice=ob_get_clean();
    if($notice!==''){throw new RuntimeException('Network notice shown to ordinary user');}
    echo "PASS: simulated network branch warns administrators, not ordinary users; enforcement inactive.\n";
    exit;
}
require $argv[1].'/wp-load.php';
if (wp_get_environment_type()!=='development'||site_url()!=='https://aypk.test:8443'||DB_NAME!=='aypk_e2e'||is_multisite()) {throw new RuntimeException('Not disposable single-site fixture');}
$admin=get_user_by('login','aypk-admin');
if (!$admin instanceof WP_User) {throw new RuntimeException('Missing fixture admin');}
wp_set_current_user($admin->ID);
if(!current_user_can('manage_options')){throw new RuntimeException('Missing admin capability');}
if(!has_action('admin_notices','AY\\Passkeys\\multisite_notice')||!has_action('network_admin_notices','AY\\Passkeys\\multisite_notice')){throw new RuntimeException('Notice hooks missing');}
ob_start(); AY\Passkeys\multisite_notice(); $single=ob_get_clean();
if($single!==''){throw new RuntimeException('Unexpected single-site notice');}
echo "PASS: no Multisite warning in real single-site WordPress; both notice hooks registered.\n";
passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($argv[1]).' network-branch',$status);
if($status!==0){throw new RuntimeException('Network branch test failed');}
