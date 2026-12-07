<?php
declare(strict_types=1);
require $argv[1].'/wp-load.php';
if (wp_get_environment_type()!=='development' || site_url()!=='https://aypk.test:8443') { throw new RuntimeException('Not disposable fixture'); }
$user=get_user_by('login','aypk-admin');
if (!$user instanceof WP_User) { throw new RuntimeException('Fixture user missing'); }
global $wpdb;
switch ($argv[2]??'') {
    case 'stored':
        $codes=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);
        $expected=array_map(static fn($code)=>hash_hmac('sha256',$user->ID.':'.site_url().':'.str_replace('-','',$code),wp_salt('auth')),$codes);
        $json=$wpdb->get_var($wpdb->prepare('SELECT hashes_json FROM %i WHERE user_id=%d',$wpdb->prefix.'aypk_recovery',$user->ID));
        if (json_decode($json,true,8,JSON_THROW_ON_ERROR)!==$expected) { throw new RuntimeException('Unexpected stored recovery digests'); }
        echo 'hashed';
        break;
    case 'remove-test-credential':
        if ($wpdb->delete($wpdb->prefix.'aypk_credentials',['user_id'=>$user->ID],['%d'])!==1) { throw new RuntimeException('Test credential removal failed'); }
        echo 'removed';
        break;
    case 'session':
        $sessions=WP_Session_Tokens::get_instance($user->ID)->get_all();
        $recovery=array_values(array_filter($sessions,static fn($s)=>($s['aypk_method']??'')==='recovery'));
        if (count($recovery)!==1 || $recovery[0]['expiration']>time()+900 || $recovery[0]['expiration']<time()+840) { throw new RuntimeException('Invalid recovery session lifetime'); }
        echo 'short';
        break;
    default: throw new RuntimeException('Unknown fixture action');
}
