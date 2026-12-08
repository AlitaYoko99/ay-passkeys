<?php
defined('ABSPATH') || exit;
add_filter('aypk_frontend_enabled','__return_true');
add_action('wp_enqueue_scripts',static function():void {
    if (function_exists('AY\\Passkeys\\enqueue_frontend')) {
        \AY\Passkeys\enqueue_frontend();
    }
});
