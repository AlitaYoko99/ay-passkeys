<?php
declare(strict_types=1);
require $argv[1] . '/wp-load.php';
if (wp_get_environment_type() !== 'development' || site_url() !== 'https://aypk.test:8443') {
    throw new RuntimeException('Not the disposable test fixture');
}
$user = get_user_by('login', 'aypk-admin');
if (!$user instanceof WP_User) { throw new RuntimeException('Missing fixture user'); }
global $wpdb;
if ((int)get_option('aypk_dev_limits_schema',0)===1) {
    $wpdb->delete($wpdb->prefix.'aypk_limits',['user_id'=>$user->ID],['%d']);
}
