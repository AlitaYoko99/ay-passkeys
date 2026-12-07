<?php
declare(strict_types=1);
require $argv[1].'/wp-load.php';
$users=get_users(['role'=>'administrator']);
if(count($users)!==1 || !AY\Passkeys\Policy::personal($users[0]) || !AY\Passkeys\Policy::target($users[0])
    || !empty(AY\Passkeys\Policy::config()['roles']) || AY\Passkeys\Recovery::remaining($users[0]->ID)!==9
    || defined('AY_PASSKEYS_DEV_LOGIN_USER') || defined('AY_PASSKEYS_DEV_ENROLLMENT')
    || defined('WP_ENVIRONMENT_TYPE') || wp_get_environment_type()!=='production') { throw new RuntimeException('Single-admin setup state invalid'); }
echo "PASS: exactly one administrator, personal protection, no role policy or manual config constants, nine recovery codes remain.\n";
