<?php
declare(strict_types=1);
require $argv[1].'/wp-load.php';
if (site_url()!=='https://aypk.test:8443'||DB_NAME!=='aypk_e2e') {throw new RuntimeException('Not disposable fixture');}
$operation=$argv[2]??'';
if ($operation==='setup') {
    switch_theme('aypk-frontend-demo');
    $id=wp_insert_user(['user_login'=>'aypk-member','user_pass'=>getenv('AYPK_TEST_PASSWORD'),'role'=>'subscriber','user_email'=>'member@example.invalid']);
    if(is_wp_error($id)){throw new RuntimeException('Subscriber creation failed');}
    echo 'ready';exit;
}
if ($operation==='reset-budget') {
    $user=get_user_by('login','aypk-member');
    if (!$user instanceof WP_User) { throw new RuntimeException('Missing fixture member'); }
    global $wpdb;
    foreach(['aypk_limits','aypk_stepup_limits'] as $suffix) {
        $wpdb->delete($wpdb->prefix.$suffix,['user_id'=>$user->ID],['%d']);
    }
    echo 'reset';exit;
}
throw new RuntimeException('Unknown operation');
