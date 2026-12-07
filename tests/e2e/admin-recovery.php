<?php
declare(strict_types=1);
require $argv[1].'/wp-load.php';
if (wp_get_environment_type()!=='development' || site_url()!=='https://aypk.test:8443') { throw new RuntimeException('Not disposable fixture'); }
$user=get_user_by('login','aypk-admin');
if (!$user instanceof WP_User) { throw new RuntimeException('Missing user'); }
global $wpdb;
$method=new ReflectionMethod(AY\Passkeys\Policy::class,'assertAdminRecovery');
switch ($argv[2]??'') {
    case 'before':
        // All administrators would be selected; no recovery route can be established.
        $wpdb->delete($wpdb->prefix.'aypk_recovery',['user_id'=>$user->ID],['%d']);
        $method->invoke(null,['aypk_custom_editor']); // Second administrator remains outside policy.
        try { $method->invoke(null,['administrator','aypk_custom_editor']); }
        catch (RuntimeException $e) {
            if ($e->getMessage()!=='No administrator recovery path') { throw $e; }
            echo "Administrator recovery preflight rejects all-selected policy without recovery codes.\n";
            exit;
        }
        throw new RuntimeException('Unsafe policy accepted');
    case 'after':
        $codes=preg_split('/\s+/',trim(stream_get_contents(STDIN)));
        if (count($codes)!==10 || count(array_unique($codes))!==10) { throw new RuntimeException('CLI did not generate ten unique codes'); }
        foreach ($codes as $code) {
            if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{8}){3}$/D',$code)) { throw new RuntimeException('Invalid CLI code format'); }
        }
        if (AY\Passkeys\Recovery::remaining($user->ID)!==10) { throw new RuntimeException('CLI persistence failed'); }
        $method->invoke(null,['administrator','aypk_custom_editor']);
        if (!AY\Passkeys\Recovery::consume($user->ID,$codes[0]) || AY\Passkeys\Recovery::consume($user->ID,$codes[0])) { throw new RuntimeException('CLI-issued code consumption failed'); }
        $event=$wpdb->get_var($wpdb->prepare('SELECT event FROM %i WHERE user_id=%d AND event=%s ORDER BY id DESC LIMIT 1',$wpdb->prefix.'aypk_audit',$user->ID,'cli_codes_generated'));
        if ($event!=='cli_codes_generated') { throw new RuntimeException('CLI audit missing'); }
        echo "Real WP-CLI: ten codes persisted; activation guard accepts available recovery; code consumed once; audit verified.\n";
        break;
    default: throw new RuntimeException('Unknown fixture operation');
}
