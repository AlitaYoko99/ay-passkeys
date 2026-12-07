<?php
declare(strict_types=1);
require $argv[1].'/wp-load.php';
if (wp_get_environment_type()!=='development' || site_url()!=='https://aypk.test:8443') { throw new RuntimeException('Not disposable fixture'); }
global $wpdb;
$user=get_user_by('login','aypk-other');
if (!$user instanceof WP_User) { throw new RuntimeException('Missing fixture user'); }
$store=new AY\Passkeys\Storage($wpdb);
if (($argv[2]??'')==='worker') {
    $input=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);
    echo "ready\n"; fflush(STDOUT);
    $until=microtime(true)+10;
    do { clearstatcache(true,$input['barrier']); if (is_file($input['barrier'])) { break; } usleep(1000); } while(microtime(true)<$until);
    if (!is_file($input['barrier'])) { exit(2); }
    $success=$store->locked($user->ID,fn()=>$store->removeKeepingLast($user->ID,'aypk.test',$input['hash']));
    echo $success?'1':'0'; exit;
}
// SQL-only guard test, using dummy records for an isolated user; not WebAuthn credentials.
$ids=[random_bytes(32),random_bytes(32)];
foreach ($ids as $id) { $store->insertVerified($user->ID,$id,'aypk.test','{}','SQL test only'); }
$barrier=tempnam(sys_get_temp_dir(),'aypk-delete-');
if ($barrier===false) { throw new RuntimeException('Barrier failed'); }
unlink($barrier); $workers=[];
try {
    foreach($ids as $id) {
        $p=proc_open([PHP_BINARY,__FILE__,$argv[1],'worker'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        if (!is_resource($p)) { throw new RuntimeException('Worker failed'); }
        fwrite($pipes[0],json_encode(['barrier'=>$barrier,'hash'=>hash('sha256',$id)],JSON_THROW_ON_ERROR)); fclose($pipes[0]);
        $workers[]=[$p,$pipes[1],$pipes[2]];
    }
    foreach($workers as [$p,$out,$err]) { if(fgets($out)!=="ready\n"){throw new RuntimeException('Worker not ready');} }
    if(!touch($barrier)){throw new RuntimeException('Barrier release failed');}
    $results=[];
    foreach($workers as [$p,$out,$err]){
        $results[]=stream_get_contents($out); $errors=stream_get_contents($err);
        fclose($out);fclose($err);
        if(proc_close($p)!==0||$errors!==''){throw new RuntimeException('Worker failed');}
    }
    sort($results);
    if($results!==['0','1']||count($store->listForUser($user->ID,'aypk.test'))!==1){throw new RuntimeException('Last credential guard failed');}
    echo "Real MySQL: concurrent revocation of two different keys leaves exactly one key.\n";
} finally {
    foreach($workers as [$p,$out,$err]){
        if(is_resource($out)){fclose($out);}
        if(is_resource($err)){fclose($err);}
        if(is_resource($p)){proc_terminate($p);proc_close($p);}
    }
    if(is_file($barrier)){unlink($barrier);}
    foreach($ids as $id){$store->remove($user->ID,'aypk.test',hash('sha256',$id));}
}
