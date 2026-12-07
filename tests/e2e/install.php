<?php
declare(strict_types=1);
$root = $argv[1] ?? '';
$password = getenv('AYPK_TEST_PASSWORD');
if ($root === '' || !is_string($password) || strlen($password) < 20) {
    throw new RuntimeException('Missing disposable fixture configuration');
}
define('WP_INSTALLING', true);
require $root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
add_filter('pre_wp_mail', '__return_true');
wp_install('AY Passkeys E2E', 'aypk-admin', 'fixture@example.invalid', false, '', $password);
update_option('active_plugins', []);
$result = activate_plugin('ay-passkeys/ay-passkeys.php');
if (is_wp_error($result) || !is_plugin_active('ay-passkeys/ay-passkeys.php')) {
    throw new RuntimeException('Plugin activation failed');
}
echo 'Disposable WordPress installed and AY Passkeys activated.' . PHP_EOL;
