<?php
declare(strict_types=1);
require $argv[1] . '/wp-load.php';
global $wpdb;
$store = new AY\Passkeys\Storage($wpdb);
$user = get_user_by('login', 'aypk-admin');
if (!$user instanceof WP_User) { throw new RuntimeException('Missing fixture user'); }
if (($argv[2] ?? '') === 'worker') {
    $input = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    $deadline = microtime(true) + 10;
    while (!is_file($input['barrier']) && microtime(true) < $deadline) { usleep(1000); }
    if (!is_file($input['barrier'])) { exit(2); }
    echo $store->consume($user->ID, $input['binding'], 'register', $input['token']) === null ? '0' : '1';
    exit;
}
$binding = bin2hex(random_bytes(32));
$issued = $store->issue($user->ID, $binding, 'register', []);
$barrier = tempnam(sys_get_temp_dir(), 'aypk-race-');
if ($barrier === false) { throw new RuntimeException('Barrier creation failed'); }
unlink($barrier);
$payload = json_encode(['barrier'=>$barrier,'binding'=>$binding,'token'=>$issued['token']], JSON_THROW_ON_ERROR);
$workers = [];
try {
    for ($i=0; $i<2; ++$i) {
        $process = proc_open([PHP_BINARY, __FILE__, $argv[1], 'worker'], [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
        if (!is_resource($process)) { throw new RuntimeException('Worker launch failed'); }
        fwrite($pipes[0], $payload);
        fclose($pipes[0]);
        $workers[] = [$process, $pipes[1], $pipes[2]];
    }
    touch($barrier);
    $results = [];
    foreach ($workers as [$process,$stdout,$stderr]) {
        $result = stream_get_contents($stdout);
        $error = stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);
        if (proc_close($process) !== 0 || $error !== '') { throw new RuntimeException('Race worker failed'); }
        $results[] = $result;
    }
    sort($results);
    if ($results !== ['0','1']) { throw new RuntimeException('Challenge was not consumed exactly once'); }
    echo "Real MySQL: two independent concurrent consumers, exactly one successful.\n";
} finally {
    if (is_file($barrier)) { unlink($barrier); }
}
