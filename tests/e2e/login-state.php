<?php
declare(strict_types=1);
$_SERVER['HTTPS']='on';
$_SERVER['REQUEST_METHOD']='POST';
$_SERVER['HTTP_ORIGIN']='https://aypk.test:8443';
require $argv[1].'/wp-load.php';
if (wp_get_environment_type()!=='development'||site_url()!=='https://aypk.test:8443'||DB_NAME!=='aypk_e2e') { throw new RuntimeException('Not disposable fixture'); }
global $wpdb;
$store=new AY\Passkeys\Storage($wpdb);
if (($argv[2]??'')==='worker') {
    $input=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);
    $_COOKIE['__Host-aypk_pending']=$input['secret'];
    fwrite(STDOUT,"ready\n");
    fflush(STDOUT);
    $result=AY\Passkeys\Login::complete($input['fields']);
    echo is_wp_error($result)?'rejected':'authenticated';
    exit;
}
require_once ABSPATH.'wp-admin/includes/user.php';
$id=wp_insert_user(['user_login'=>'aypk-login-state-'.bin2hex(random_bytes(5)),'user_pass'=>wp_generate_password(32),'role'=>'subscriber']);
if(is_wp_error($id)){throw new RuntimeException('Fixture user creation failed');}
$worker=null; $out=null; $err=null;
try {
    update_user_meta($id,'aypk_personal_protection','1');
    $user=get_user_by('id',$id);
    $secret=AY\Passkeys\Storage::encode(random_bytes(32));
    $binding=AY\Passkeys\Policy::flowBinding($user,$secret);
    update_user_meta($id,'aypk_dev_role_epoch',bin2hex(random_bytes(32)));
    try {
        AY\Passkeys\Policy::issueSession($user,'passkey',$binding,$secret);
        throw new LogicException('Stale proof was accepted');
    } catch(RuntimeException $e) {
        if ($e->getMessage()!=='Authentication context changed') {throw $e;}
    }
    if (WP_Session_Tokens::get_instance($id)->get_all()) {throw new RuntimeException('Stale proof created a session');}
    $codes=AY\Passkeys\Recovery::generate($id);
    $issued=$store->issue($id,AY\Passkeys\Policy::flowBinding($user,$secret),'authenticate',[]);
    $payload=json_encode(['secret'=>$secret,'fields'=>['user'=>(string)$id,'method'=>'recovery','token'=>$issued['token'],'code'=>$codes[0]]],JSON_THROW_ON_ERROR);
    $store->locked($id,static function() use($id,$store,$payload,$argv,&$worker,&$out,&$err):void {
        $worker=proc_open([PHP_BINARY,__FILE__,$argv[1],'worker'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        if(!is_resource($worker)){throw new RuntimeException('Worker launch failed');}
        fwrite($pipes[0],$payload);fclose($pipes[0]);
        $out=$pipes[1];$err=$pipes[2];
        stream_set_timeout($out,10);
        if(fgets($out)!=="ready\n"){throw new RuntimeException('Worker not ready');}
        $read=[$out];$write=null;$except=null;
        if(stream_select($read,$write,$except,1)!==0){throw new RuntimeException('Login finished while mutation lock was held');}
        // Same epoch/challenge invalidation as credential revocation, without dummy WebAuthn records.
        update_user_meta($id,'aypk_dev_role_epoch',bin2hex(random_bytes(32)));
        WP_Session_Tokens::get_instance($id)->destroy_all();
        $store->revokeChallenges($id);
    });
    $result=stream_get_contents($out);$errors=stream_get_contents($err);
    fclose($out);fclose($err);
    if(proc_close($worker)!==0||$errors!==''||$result!=='rejected'){throw new RuntimeException('Concurrent login was not rejected');}
    wp_cache_delete($id,'user_meta');
    if(WP_Session_Tokens::get_instance($id)->get_all()||AY\Passkeys\Recovery::remaining($id)!==10){throw new RuntimeException('Revoked login created a session or consumed a code');}
    echo "PASS: stale security context cannot issue a session; concurrent login waits for mutation lock and rejects invalidated challenge without consuming backup code.\n";
} finally {
    if(is_resource($out)){fclose($out);}
    if(is_resource($err)){fclose($err);}
    if(is_resource($worker)){proc_terminate($worker);proc_close($worker);}
    wp_delete_user($id);
}
