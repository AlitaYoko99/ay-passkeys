<?php
declare(strict_types=1);
// CI only. Run after successful single-admin lifecycle on a disposable site.
$root=$argv[1]??'';
if (getenv('AYPK_SINGLE_ADMIN')!=='1'||realpath($root)!==realpath(getenv('AYPK_FIXTURE').'/wordpress')||!is_file($root.'/wp-load.php')) {
    throw new RuntimeException('Not a disposable fixture');
}
require $root.'/wp-load.php';
if (site_url()!=='https://aypk.test:8443'||DB_NAME!=='aypk_e2e') {throw new RuntimeException('Wrong fixture');}
require_once ABSPATH.'wp-admin/includes/plugin.php';
global $wpdb;
$plugin='ay-passkeys/ay-passkeys.php';
$admin=get_user_by('login','aypk-admin');
if (!($admin instanceof WP_User)||!is_plugin_active($plugin)||!AY\Passkeys\Policy::personal($admin)) {
    throw new RuntimeException('Missing protected baseline');
}
$other=wp_insert_user(['user_login'=>'uninstall-unrelated','user_pass'=>wp_generate_password(32),'role'=>'subscriber']);
if(is_wp_error($other)){throw new RuntimeException('Fixture user failed');}
$unrelated=WP_Session_Tokens::get_instance($other);
$token=$unrelated->create(time()+3600);
update_user_meta($other,'aypk_unrelated_fixture','keep');
update_option('aypk_unrelated_fixture','keep',false);
$table=$wpdb->prefix.'aypk_unrelated_fixture';
if($wpdb->query($wpdb->prepare('CREATE TABLE %i (id int NOT NULL PRIMARY KEY)',$table))===false){throw new RuntimeException('Fixture table failed');}
$suffixes=['aypk_challenges','aypk_credentials','aypk_recovery','aypk_audit','aypk_limits','aypk_stepup_limits','aypk_login_limits'];
$options=['aypk_dev_schema','aypk_dev_recovery_schema','aypk_dev_limits_schema','aypk_dev_stepup_limits_schema','aypk_dev_login_limits_schema','aypk_dev_policy','aypk_dev_handle_secret'];
$exists=static fn($name)=>$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($name)))===$name;
if(!$exists($wpdb->prefix.'aypk_credentials')||!$exists($wpdb->prefix.'aypk_recovery')||!WP_Session_Tokens::get_instance($admin->ID)->get_all()){
    throw new RuntimeException('Missing security data/session');
}
deactivate_plugins($plugin);
if(!$exists($wpdb->prefix.'aypk_credentials')||get_user_meta($admin->ID,'aypk_personal_protection',true)!=='1'){throw new RuntimeException('Deactivation lost data');}
echo "PASS: deactivation preserves credential and personal protection data.\n";
if(!is_uninstallable_plugin($plugin)){throw new RuntimeException('Missing uninstall entrypoint');}
uninstall_plugin($plugin);
foreach($suffixes as $suffix){if($exists($wpdb->prefix.$suffix)){throw new RuntimeException('Residual table '.$suffix);}}
foreach($options as $option){if(get_option($option,null)!==null){throw new RuntimeException('Residual option '.$option);}}
foreach(['aypk_personal_protection','aypk_dev_role_epoch'] as $key){if(get_users(['meta_key'=>$key,'fields'=>'ID','number'=>1])){throw new RuntimeException('Residual metadata '.$key);}}
if(wp_next_scheduled('aypk_dev_cleanup')||WP_Session_Tokens::get_instance($admin->ID)->get_all()){throw new RuntimeException('Residual protected session/cron');}
if(!get_user_by('id',$admin->ID)||!get_user_by('id',$other)||!$unrelated->verify($token)||get_option('aypk_unrelated_fixture')!=='keep'||get_user_meta($other,'aypk_unrelated_fixture',true)!=='keep'||!$exists($table)){
    throw new RuntimeException('Unrelated WordPress state changed');
}
echo "PASS: WordPress uninstall removed only known AY Passkeys data and revoked affected sessions.\n";
uninstall_plugin($plugin);
if(!$exists($table)||!$unrelated->verify($token)){throw new RuntimeException('Retry changed unrelated state');}
echo "PASS: repeated uninstall is safe.\n";
