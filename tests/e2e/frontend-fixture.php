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
$user=get_user_by('login','aypk-member');
if (!$user instanceof WP_User||user_can($user,'manage_options')) {throw new RuntimeException('Wrong fixture user');}
if ($operation==='protect') {
    global $wpdb;
    if(count((new AY\Passkeys\Storage($wpdb))->listForUser($user->ID,'aypk.test'))!==1){throw new RuntimeException('Enrollment missing');}
    // Fixture provisioning only: public frontend enrollment/activation is not implemented yet.
    $codes=AY\Passkeys\Recovery::generate($user->ID);
    update_user_meta($user->ID,'aypk_personal_protection','1');
    WP_Session_Tokens::get_instance($user->ID)->destroy_all();
    echo json_encode($codes,JSON_THROW_ON_ERROR);exit;
}
throw new RuntimeException('Unknown operation');
