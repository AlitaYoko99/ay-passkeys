<?php
declare(strict_types=1);
require $argv[1].'/wp-load.php';
if (wp_get_environment_type()!=='development' || site_url()!=='https://aypk.test:8443') { throw new RuntimeException('Not disposable fixture'); }
$user=get_user_by('login','aypk-other');
if (!$user instanceof WP_User) { throw new RuntimeException('Fixture user missing'); }
if (($argv[2]??'')==='worker') {
    $input=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);
    echo "ready\n"; fflush(STDOUT);
    $until=microtime(true)+10;
    do {
        clearstatcache(true,$input['barrier']);
        if (is_file($input['barrier'])) { break; }
        usleep(1000);
    } while(microtime(true)<$until);
    if (!is_file($input['barrier'])) { exit(2); }
    echo AY\Passkeys\Recovery::consume($user->ID,$input['code'])?'1':'0';
    exit;
}
$codes=AY\Passkeys\Recovery::generate($user->ID);
$barrier=tempnam(sys_get_temp_dir(),'aypk-recovery-');
if ($barrier===false) { throw new RuntimeException('Barrier failed'); }
unlink($barrier);
$workers=[];
try {
    $payload=json_encode(['barrier'=>$barrier,'code'=>$codes[0]],JSON_THROW_ON_ERROR);
    for ($i=0;$i<2;++$i) {
        $proc=proc_open([PHP_BINARY,__FILE__,$argv[1],'worker'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        if (!is_resource($proc)) { throw new RuntimeException('Worker failed'); }
        fwrite($pipes[0],$payload); fclose($pipes[0]);
        $workers[]=[$proc,$pipes[1],$pipes[2]];
    }
    foreach ($workers as [$proc,$out,$err]) {
        if (fgets($out)!=="ready\n") { throw new RuntimeException('Worker not ready'); }
    }
    if (!touch($barrier)) { throw new RuntimeException('Barrier release failed'); }
    $results=[];
    foreach ($workers as [$proc,$out,$err]) {
        $results[]=stream_get_contents($out);
        $errors=stream_get_contents($err);
        fclose($out); fclose($err);
        if (proc_close($proc)!==0 || $errors!=='') { throw new RuntimeException('Worker failure'); }
    }
    sort($results);
    if ($results!==['0','1'] || AY\Passkeys\Recovery::remaining($user->ID)!==9 || AY\Passkeys\Recovery::consume($user->ID,$codes[0])) {
        throw new RuntimeException('Recovery code not atomically consumed exactly once');
    }
    echo "Real MySQL: two concurrent recovery consumers, exactly one successful; nine codes remain.\n";
} finally {
    foreach ($workers as [$proc,$out,$err]) {
        if (is_resource($out)) { fclose($out); }
        if (is_resource($err)) { fclose($err); }
        if (is_resource($proc)) { proc_terminate($proc);proc_close($proc); }
    }
    if (is_file($barrier)) { unlink($barrier); }
}
