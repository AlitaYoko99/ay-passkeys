<?php
declare(strict_types=1);
require $argv[1] . '/wp-load.php';
global $wpdb;
$user = get_user_by('login', 'aypk-admin');
if (!$user instanceof WP_User) { throw new RuntimeException('Fixture user not found'); }
$store = new AY\Passkeys\Storage($wpdb);
$rows = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}aypk_credentials", ARRAY_A);
if (count($rows) !== 1 || (int) $rows[0]['user_id'] !== $user->ID
    || $rows[0]['rp_id'] !== 'aypk.test' || $rows[0]['label'] !== 'Virtual test passkey') {
    throw new RuntimeException('Unexpected persisted credential');
}
$row = $rows[0];
$id = AY\Passkeys\Registration::decode($row['credential_id']);
if (!hash_equals(hash('sha256', $id), $row['credential_hash'])
    || $store->find($user->ID, $id, 'aypk.test') !== $row['record_json']
    || $store->find($user->ID + 1, $id, 'aypk.test') !== null) {
    throw new RuntimeException('Credential binding mismatch');
}
if ((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}aypk_challenges") !== 0) {
    throw new RuntimeException('Completed challenge not consumed');
}
foreach (['aypk_credentials', 'aypk_challenges'] as $suffix) {
    $table = $wpdb->prefix . $suffix;
    $engine = $wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table));
    if (strcasecmp((string) $engine, 'InnoDB') !== 0) {
        throw new RuntimeException('Unexpected table engine');
    }
}
echo 'Real MySQL: credential ownership, RP, label, lookup isolation, challenge deletion and InnoDB verified.' . PHP_EOL;
