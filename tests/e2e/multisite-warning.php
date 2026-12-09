<?php
declare(strict_types=1);
require $argv[1].'/wp-load.php';
if (wp_get_environment_type()!=='development'||site_url()!=='https://aypk.test:8443'||DB_NAME!=='aypk_e2e'||is_multisite()) {throw new RuntimeException('Not disposable single-site fixture');}
$admin=get_user_by('login','aypk-admin');
if (!$admin instanceof WP_User) {throw new RuntimeException('Missing fixture admin');}
wp_set_current_user($admin->ID);
if(!current_user_can('manage_options')){throw new RuntimeException('Missing admin capability');}
ob_start();
AY\Passkeys\multisite_notice();
$single=ob_get_clean();
if($single!==''){throw new RuntimeException('Unexpected single-site notice');}
// Simulate the unsupported mode branch, not a full network conversion.
define('MULTISITE',true);
if(!is_multisite()||AY\Passkeys\Policy::enabled()){throw new RuntimeException('Unexpected network policy state');}
ob_start();
AY\Passkeys\multisite_notice();
$network=ob_get_clean();
if(strpos($network,'notice-error')===false||strpos($network,'Passkey enforcement is inactive')===false){throw new RuntimeException('Missing explicit network warning');}
echo "PASS: no warning on single site; explicit warning and inactive policy in simulated Multisite branch.\n";
