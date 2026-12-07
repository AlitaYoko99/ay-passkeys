<?php
declare(strict_types=1);

namespace AY\Passkeys;

/** Isolated, explicitly enabled development preview. Not a production enrollment policy. */
final class Profile
{
    public static function enabled(): bool
    {
        return defined('AY_PASSKEYS_DEV_ENROLLMENT') && AY_PASSKEYS_DEV_ENROLLMENT === true
            && in_array(wp_get_environment_type(), ['local', 'development'], true)
            && !is_multisite() && is_readable(dirname(__DIR__) . '/vendor/autoload.php');
    }

    private static function origin(): ?string
    {
        $origin = Environment::origin(site_url());
        return $origin !== null && $origin === Environment::origin(admin_url()) && is_ssl() ? $origin : null;
    }

    public static function render(\WP_User $user): void
    {
        if ($user->ID !== get_current_user_id() || !current_user_can('manage_options')) {
            return;
        }
        echo '<h2>' . esc_html__('AY Passkeys (development preview)', 'ay-passkeys') . '</h2>';
        if (!self::enabled() || self::origin() === null) {
            echo '<p>' . esc_html__('Enrollment is disabled. An isolated HTTPS development installation with Composer dependencies and explicit opt-in is required.', 'ay-passkeys') . '</p>';
            return;
        }
        echo '<p>' . esc_html__('Register a test passkey. This does not change your login or protect the account.', 'ay-passkeys') . '</p>';
        echo '<div id="aypk-enrollment" data-nonce="' . esc_attr(wp_create_nonce('aypk_enroll')) . '">';
        echo '<p><label for="aypk-password">' . esc_html__('Confirm current password', 'ay-passkeys') . '</label> ';
        echo '<input id="aypk-password" type="password" autocomplete="current-password" maxlength="4096" /></p>';
        echo '<p><label for="aypk-label">' . esc_html__('Passkey name', 'ay-passkeys') . '</label> ';
        echo '<input id="aypk-label" type="text" maxlength="80" /></p>';
        echo '<button type="button" id="aypk-register" class="button button-secondary">' . esc_html__('Register test passkey', 'ay-passkeys') . '</button> ';
        echo '<span role="status" id="aypk-result" aria-live="polite"></span></div>';
    }

    public static function enqueue(string $hook): void
    {
        if ($hook !== 'profile.php' || !self::enabled() || self::origin() === null || !current_user_can('manage_options')) {
            return;
        }
        wp_enqueue_script('aypk-enrollment', plugins_url('assets/enrollment.js', dirname(__DIR__) . '/ay-passkeys.php'), [], '0.3.1', true);
        wp_localize_script('aypk-enrollment', 'aypkEnrollment', [
            'url' => admin_url('admin-ajax.php'),
            'failed' => __('Registration failed or was cancelled. No login settings were changed.', 'ay-passkeys'),
            'success' => __('Test passkey registered. Login protection is still disabled.', 'ay-passkeys'),
            'unsupported' => __('This browser does not support WebAuthn in this context.', 'ay-passkeys'),
            'working' => __('Waiting for passkey confirmation…', 'ay-passkeys'),
        ]);
    }

    private static function post(string $key, int $max): string
    {
        $value = $_POST[$key] ?? null;
        if (!is_string($value) || strlen($value) > $max) {
            throw new \InvalidArgumentException('Invalid request');
        }
        return wp_unslash($value);
    }

    private static function context(): array
    {
        if (!self::enabled() || !current_user_can('manage_options') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
            || !check_ajax_referer('aypk_enroll', 'nonce', false)) {
            throw new \RuntimeException('Not authorized');
        }
        $origin = self::origin();
        if ($origin === null || ($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
            throw new \RuntimeException('Invalid origin');
        }
        $user = wp_get_current_user();
        $session = wp_get_session_token();
        if (!$user->exists() || strlen($session) < 32) {
            throw new \RuntimeException('No session');
        }
        // This preview intentionally uses an unscoped vendor tree ONLY on isolated development sites.
        require_once dirname(__DIR__) . '/vendor/autoload.php';
        global $wpdb;
        return [$origin, $user, hash_hmac('sha256', $session, $user->user_pass), new Storage($wpdb)];
    }

    private static function handle(int $id, string $origin): string
    {
        $secret = get_option('aypk_dev_handle_secret', '');
        if ($secret === '') {
            add_option('aypk_dev_handle_secret', bin2hex(random_bytes(32)), '', false);
            $secret = get_option('aypk_dev_handle_secret', '');
        }
        if (!is_string($secret) || !preg_match('/^[a-f0-9]{64}$/D', $secret)) {
            throw new \RuntimeException('Invalid handle secret');
        }
        return hash_hmac('sha256', $origin . ':' . $id, hex2bin($secret), true);
    }

    public static function begin(): void
    {
        try {
            [$origin, $user, $binding, $store] = self::context();
            // Coarse development throttle; production requires atomic rate limits.
            $limit = 'aypk_dev_attempt_' . $user->ID;
            $attempts = (int) get_transient($limit);
            if ($attempts >= 5) {
                throw new \RuntimeException('Too many attempts');
            }
            set_transient($limit, $attempts + 1, 300);
            $password = self::post('password', 16384);
            $valid = strlen($password) <= 4096 && wp_check_password($password, $user->user_pass, $user->ID);
            unset($password);
            if (!$valid) {
                throw new \RuntimeException('Password confirmation failed');
            }
            if ((int) get_option('aypk_dev_schema', 0) !== Storage::VERSION) {
                if (!$store->install()) {
                    throw new \RuntimeException('Schema installation failed');
                }
                update_option('aypk_dev_schema', Storage::VERSION, false);
            }
            $store->purgeExpired();
            $options = Registration::options($origin, self::handle($user->ID, $origin), $user->user_login, $user->display_name);
            $issued = $store->issue($user->ID, $binding, 'register', $options);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => __('Unable to begin registration.', 'ay-passkeys')], 400);
            return;
        }
        wp_send_json_success($issued);
    }

    public static function finish(): void
    {
        try {
            [$origin, $user, $binding, $store] = self::context();
            if ((int) get_option('aypk_dev_schema', 0) !== Storage::VERSION) {
                throw new \RuntimeException('Missing schema');
            }
            $options = $store->consume($user->ID, $binding, 'register', self::post('token', 100));
            if ($options === null || !hash_equals(Storage::encode(self::handle($user->ID, $origin)), $options['user']['id'] ?? '')) {
                throw new \RuntimeException('Invalid or expired registration');
            }
            $result = Registration::verify($origin, $options, self::post('credential', 262144));
            $label = sanitize_text_field(self::post('label', 400));
            if ($label === '' || strlen($label) > 100) {
                $label = 'Passkey';
            }
            $store->insertVerified($user->ID, $result['id'], $options['rp']['id'], $result['record'], $label);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => __('Registration could not be completed.', 'ay-passkeys')], 400);
            return;
        }
        wp_send_json_success(['registered' => true]);
    }
}
