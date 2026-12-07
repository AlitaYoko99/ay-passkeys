<?php
declare(strict_types=1);
require $argv[1].'/wp-load.php';
if (wp_get_environment_type()!=='development'||site_url()!=='https://aypk.test:8443') { throw new RuntimeException('Not disposable fixture'); }
global $wpdb;
$admin=get_user_by('login','aypk-admin');
$other=get_user_by('login','aypk-other');
if (!$admin instanceof WP_User||!$other instanceof WP_User) { throw new RuntimeException('Missing fixture users'); }
if (user_can($other,'delete_user',$admin->ID)||user_can($other,'promote_user',$admin->ID)) {
    throw new RuntimeException('Last protected operator can be removed via core capabilities');
}
echo "Core capability guard rejects deletion and promotion of the last protected operator.\n";
$operator=new ReflectionMethod(AY\Passkeys\Policy::class,'assertPolicyOperator');
try {
    $operator->invoke(null,['subscriber']);
    throw new LogicException('Non-admin-only policy accepted');
} catch(RuntimeException $e) {
    if ($e->getMessage()!=='No protected administrator available to manage policy') { throw $e; }
}
echo "Policy preflight rejects selections without a protected operator.\n";
$tables=['aypk_limits','aypk_stepup_limits','aypk_login_limits'];
foreach(['password'=>5,'stepup'=>5,'login'=>20] as $kind=>$max) {
    $suffix=$kind==='password'?'aypk_limits':'aypk_'.$kind.'_limits';
    $wpdb->delete($wpdb->prefix.$suffix,['user_id'=>$admin->ID],['%d']);
    for($i=0;$i<$max;++$i) {
        if(!AY\Passkeys\Throttle::reserve($admin->ID,$kind)) { throw new RuntimeException('Budget too small'); }
    }
    if(AY\Passkeys\Throttle::reserve($admin->ID,$kind)){throw new RuntimeException('Budget exceeded');}
}
// Password hook actually called before password verification on native username/password path.
$result=wp_authenticate_username_password(null,$admin->user_login,getenv('AYPK_TEST_PASSWORD'));
if(!is_wp_error($result)||$result->get_error_code()!=='aypk_login_throttled'){throw new RuntimeException('Core login not throttled');}
$wpdb->delete($wpdb->prefix.'aypk_limits',['user_id'=>$admin->ID],['%d']);
if(!AY\Passkeys\Throttle::reserve($admin->ID,'password')||AY\Passkeys\Throttle::reserve($admin->ID,'stepup')) {
    throw new RuntimeException('Budgets not independent');
}
echo "Independent password, step-up and native login limits verified.\n";
require_once ABSPATH.'wp-admin/includes/user.php';
$id=wp_insert_user(['user_login'=>'aypk-cleanup-'.bin2hex(random_bytes(5)),'user_pass'=>wp_generate_password(32),'role'=>'subscriber']);
if(is_wp_error($id)){throw new RuntimeException('Fixture user creation failed');}
$store=new AY\Passkeys\Storage($wpdb);
$raw=random_bytes(32);
$store->insertVerified($id,$raw,'aypk.test','{}','Cleanup fixture only');
$store->issue($id,bin2hex(random_bytes(32)),'register',[]);
AY\Passkeys\Recovery::generate($id);
AY\Passkeys\Recovery::log($id,'codes_generated');
foreach(['password','stepup','login'] as $kind){if(!AY\Passkeys\Throttle::reserve($id,$kind)){throw new RuntimeException('Fixture limit missing');}}
if(!wp_delete_user($id)){throw new RuntimeException('Fixture user deletion failed');}
foreach(array_merge($tables,['aypk_challenges','aypk_credentials','aypk_recovery','aypk_audit']) as $suffix) {
    if((int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE user_id=%d',$wpdb->prefix.$suffix,$id))!==0){
        throw new RuntimeException('User cleanup failed: '.$suffix);
    }
}
$issued=$store->issue($admin->ID,bin2hex(random_bytes(32)),'register',[]);
$wpdb->update($wpdb->prefix.'aypk_challenges',['expires_at'=>time()-1],['token_hash'=>hash('sha256',$issued['token'])],['%d'],['%s']);
$orphan=999999999;
if(get_user_by('id',$orphan)){throw new RuntimeException('Fixture ID occupied');}
$store->insertVerified($orphan,random_bytes(32),'aypk.test','{}','Orphan fixture only');
$wpdb->update($wpdb->prefix.'aypk_login_limits',['expires_at'=>time()-1],['user_id'=>$admin->ID],['%d'],['%d']);
AY\Passkeys\Cleanup::schedule();
if(!wp_next_scheduled(AY\Passkeys\Cleanup::HOOK)){throw new RuntimeException('Cleanup cron absent');}
do_action(AY\Passkeys\Cleanup::HOOK);
if($wpdb->last_error!==''||(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE token_hash=%s',$wpdb->prefix.'aypk_challenges',hash('sha256',$issued['token'])))!==0
    ||$store->listForUser($orphan,'aypk.test')||count($store->listForUser($admin->ID,'aypk.test'))!==1
    ||(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE user_id=%d',$wpdb->prefix.'aypk_login_limits',$admin->ID))!==0){
    throw new RuntimeException('Scheduled cleanup failed');
}
AY\Passkeys\Cleanup::unschedule();
if(wp_next_scheduled(AY\Passkeys\Cleanup::HOOK)){throw new RuntimeException('Cleanup cron remained');}
echo "User deletion and scheduled cleanup remove obsolete data and preserve live credentials.\n";
