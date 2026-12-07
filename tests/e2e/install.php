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
if (getenv('AYPK_SINGLE_ADMIN')!=='1') {
$second = wp_insert_user(['user_login' => 'aypk-other', 'user_pass' => $password, 'user_email' => 'other@example.invalid', 'role' => 'administrator']);
if (is_wp_error($second)) { throw new RuntimeException('Second fixture user creation failed'); }
}
update_option('active_plugins', []);
require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
require_once ABSPATH.'wp-admin/includes/file.php';
add_filter('filesystem_method',static fn()=> 'direct');
$skin=new Automatic_Upgrader_Skin();
$upgrader=new Plugin_Upgrader($skin);
$archive=$argv[2]??'';
$installed=$upgrader->install($archive);
if ($installed!==true || !is_file(WP_PLUGIN_DIR.'/ay-passkeys/vendor/scoper-autoload.php')) {
    throw new RuntimeException('WordPress ZIP installation failed');
}
echo 'WordPress Plugin_Upgrader installed the scoped ZIP.' . PHP_EOL;
$result = activate_plugin('ay-passkeys/ay-passkeys.php');
if (is_wp_error($result) || !is_plugin_active('ay-passkeys/ay-passkeys.php')) {
    throw new RuntimeException('Plugin activation failed');
}
echo 'Disposable WordPress installed and AY Passkeys activated.' . PHP_EOL;
