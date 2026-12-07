<?php
declare(strict_types=1);
require $argv[1] . '/wp-load.php';
if (wp_get_environment_type() !== 'development' || site_url() !== 'https://aypk.test:8443') {
    throw new RuntimeException('Not the disposable test fixture');
}
$user = get_user_by('login', 'aypk-admin');
if (!$user instanceof WP_User) { throw new RuntimeException('Missing fixture user'); }
global $wpdb;
foreach(['aypk_dev_limits_schema'=>'aypk_limits','aypk_dev_stepup_limits_schema'=>'aypk_stepup_limits','aypk_dev_login_limits_schema'=>'aypk_login_limits'] as $option=>$suffix) {
    if ((int)get_option($option,0)===1) { $wpdb->delete($wpdb->prefix.$suffix,['user_id'=>$user->ID],['%d']); }
}
