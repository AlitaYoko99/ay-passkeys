<?php
declare(strict_types=1);
require $argv[1] . '/wp-load.php';
if (wp_get_environment_type() !== 'development' || site_url() !== 'https://aypk.test:8443') {
    throw new RuntimeException('Not disposable fixture');
}
$user = get_user_by('login', 'aypk-admin');
if (!$user instanceof WP_User) { throw new RuntimeException('Missing fixture user'); }
switch ($argv[2] ?? '') {
    case 'prepare':
        add_role('aypk_custom_editor', 'AYPK Custom Editor', ['read'=>true, 'edit_posts'=>true]);
        $user->add_role('aypk_custom_editor');
        $result = WP_Application_Passwords::create_new_application_password($user->ID, ['name'=>'Fixture']);
        if (is_wp_error($result)) { throw new RuntimeException('Application password fixture failed'); }
        echo $result[0];
        break;
    case 'role-cycle':
        $before = get_user_meta($user->ID, 'aypk_dev_role_epoch', true);
        $user->remove_role('aypk_custom_editor');
        $user->add_role('aypk_custom_editor');
        $after = get_user_meta($user->ID, 'aypk_dev_role_epoch', true);
        if (!is_string($after) || strlen($after) !== 64 || $before === $after) {
            throw new RuntimeException('Role transition epoch did not rotate');
        }
        echo 'cycled';
        break;
    case 'unmarked':
        $expiry = time()+600;
        $token = WP_Session_Tokens::get_instance($user->ID)->create($expiry);
        echo json_encode([
            ['name'=>LOGGED_IN_COOKIE,'value'=>wp_generate_auth_cookie($user->ID,$expiry,'logged_in',$token),'domain'=>'aypk.test','path'=>'/','secure'=>true,'httpOnly'=>true],
            ['name'=>SECURE_AUTH_COOKIE,'value'=>wp_generate_auth_cookie($user->ID,$expiry,'secure_auth',$token),'domain'=>'aypk.test','path'=>'/wp-admin','secure'=>true,'httpOnly'=>true],
        ], JSON_THROW_ON_ERROR);
        break;
    case 'cookie-filter':
        $token = WP_Session_Tokens::get_instance($user->ID)->create(time()+600);
        if (apply_filters('send_auth_cookies',true,0,time()+600,$user->ID,'secure_auth',$token) !== false) {
            throw new RuntimeException('Unverified cookie issuance not blocked');
        }
        echo 'blocked';
        break;
    default:
        throw new RuntimeException('Unknown fixture action');
}
