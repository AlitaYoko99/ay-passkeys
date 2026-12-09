<?php
declare(strict_types=1);
// CI-only lifecycle verification; never bundled with the WordPress plugin.
$root=$argv[1]??'';
$operation=$argv[2]??'';
if (!is_file($root.'/wp-load.php') || getenv('AYPK_SINGLE_ADMIN')!=='1'
    || realpath($root)!==realpath(getenv('AYPK_FIXTURE').'/wordpress')) { throw new RuntimeException('Not a disposable fixture'); }
require $root.'/wp-load.php';
if (site_url()!=='https://aypk.test:8443' || DB_NAME!=='aypk_e2e') { throw new RuntimeException('Invalid test site'); }
require_once ABSPATH.'wp-admin/includes/plugin.php';
global $wpdb;
$plugin='ay-passkeys/ay-passkeys.php';
$user=get_user_by('login','aypk-admin');
if (!$user instanceof WP_User) { throw new RuntimeException('Missing fixture administrator'); }
$version=static fn()=>get_file_data(WP_PLUGIN_DIR.'/'.$plugin,['version'=>'Version'])['version'];
switch ($operation) {
    case 'reset-budget':
        foreach(['aypk_limits','aypk_stepup_limits'] as $suffix) {
            $wpdb->delete($wpdb->prefix.$suffix,['user_id'=>$user->ID],['%d']);
        }
        echo 'reset';
        break;
    case 'snapshot':
        if (!is_plugin_active($plugin) || !AY\Passkeys\Policy::personal($user)) { throw new RuntimeException('Protection not active'); }
        $rows=[];
        foreach (['aypk_credentials','aypk_recovery'] as $suffix) {
            $rows[$suffix]=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE user_id=%d ORDER BY 1',$wpdb->prefix.$suffix,$user->ID),ARRAY_A);
            if ($wpdb->last_error!=='' || count($rows[$suffix])!==1) { throw new RuntimeException('Persistent state missing'); }
        }
        $rows['personal']=get_user_meta($user->ID,'aypk_personal_protection',true);
        $rows['roles']=AY\Passkeys\Policy::config();
        $rows['handle']=get_option('aypk_dev_handle_secret');
        // Print only a digest, never credentials or backup codes.
        echo hash('sha256',serialize($rows));
        break;
    case 'upgrade':
        if ($version()!=='0.7.4'||!is_plugin_active($plugin)) { throw new RuntimeException('Wrong upgrade baseline'); }
        require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
        require_once ABSPATH.'wp-admin/includes/file.php';
        add_filter('filesystem_method',static fn()=> 'direct');
        wp_set_current_user($user->ID);
        $archive=realpath($argv[3]??'');
        if ($archive!==realpath(getenv('GITHUB_WORKSPACE').'/dist/ay-passkeys-1.0.0-rc.1-development.zip')) { throw new RuntimeException('Unexpected archive'); }
        $upgrader=new Plugin_Upgrader(new Automatic_Upgrader_Skin());
        $result=$upgrader->install($archive,['overwrite_package'=>true]);
        if ($result!==true || $version()!=='1.0.0-rc.1' || !is_plugin_active($plugin)) { throw new RuntimeException('ZIP replacement failed or plugin inactive'); }
        echo "PASS: WordPress Plugin_Upgrader replaced active v0.7.4 with v1.0.0-rc.1.\n";
        break;
    case 'deactivate':
        if (!is_plugin_active($plugin)||!wp_next_scheduled(AY\Passkeys\Cleanup::HOOK)) { throw new RuntimeException('Plugin or cleanup not active'); }
        deactivate_plugins($plugin);
        if (is_plugin_active($plugin)||wp_next_scheduled(AY\Passkeys\Cleanup::HOOK)) { throw new RuntimeException('Deactivation did not unschedule cleanup'); }
        echo "PASS: standard WordPress deactivation unschedules cleanup.\n";
        break;
    case 'activate':
        if (is_plugin_active($plugin)) { throw new RuntimeException('Already active'); }
        $result=activate_plugin($plugin);
        if (is_wp_error($result)||!is_plugin_active($plugin)||!wp_next_scheduled(AY\Passkeys\Cleanup::HOOK)) { throw new RuntimeException('Reactivation failed'); }
        echo "PASS: standard WordPress activation restores scheduled cleanup.\n";
        break;
    default: throw new RuntimeException('Unknown fixture operation');
}
