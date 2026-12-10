<?php
declare(strict_types=1);
// Disposable WordPress only; separate PHP process for each locale.
$root=$argv[1]??'';
$mode=$argv[2]??'';
$locale=$argv[3]??'';
if(realpath($root)!==realpath(getenv('AYPK_FIXTURE').'/wordpress') || !is_file($root.'/wp-load.php')
    || !in_array($locale,['de_CH','de_CH_informal','de_DE','de_AT','en_US'],true)) {throw new RuntimeException('Invalid fixture');}
require $root.'/wp-load.php';
if(site_url()!=='https://aypk.test:8443'||DB_NAME!=='aypk_e2e') {throw new RuntimeException('Not a disposable fixture');}
if($mode==='set') {
    update_option('WPLANG',$locale);
    exit;
}
if($mode==='fallback') {
    if(determine_locale()!==$locale || __('Activate Passkey','ay-passkeys')!=='Activate Passkey') {throw new RuntimeException('Unexpected translation without language pack');}
    echo "PASS: English fallback without language pack for $locale.\n";
    exit;
}
if($mode!=='verify'||determine_locale()!==$locale) {throw new RuntimeException('Unexpected locale');}
$expected=$locale==='en_US'?'Activate Passkey':'Passkey aktivieren';
if(__('Activate Passkey','ay-passkeys')!==$expected) {throw new RuntimeException('Plugin translation not loaded automatically: '.$locale);}
$expected=$locale==='en_US'?'Unused codes: 10':'Unbenutzte Codes: 10';
if(sprintf(__('Unused codes: %d','ay-passkeys'),10)!==$expected) {throw new RuntimeException('Placeholder translation failed');}
$expected=match($locale) {
    'de_CH','de_CH_informal'=>'Bestätige auf deinem Gerät, um die Anmeldung abzuschliessen.',
    'de_DE','de_AT'=>'Bestätige auf deinem Gerät, um die Anmeldung abzuschließen.',
    default=>'Confirm on your device to finish signing in.',
};
if(__('Confirm on your device to finish signing in.','ay-passkeys')!==$expected){throw new RuntimeException('Incorrect regional spelling');}
echo "PASS: installed plugin automatically loads $locale and preserves formatted placeholders.\n";
