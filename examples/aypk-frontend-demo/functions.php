<?php
defined('ABSPATH') || exit;
add_filter('aypk_frontend_enabled','__return_true');
add_action('wp_enqueue_scripts',static function():void {
    wp_enqueue_style('aypk-demo',get_stylesheet_uri(),[],'0.8.7.1');
    if (function_exists('AY\\Passkeys\\enqueue_frontend')) {
        \AY\Passkeys\enqueue_frontend();
        wp_enqueue_script('aypk-demo',get_template_directory_uri().'/account.js',['aypk-frontend'],'0.8.7.1',true);
    }
});
