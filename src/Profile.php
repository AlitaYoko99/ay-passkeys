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
        if ($user->ID !== get_current_user_id() || !current_user_can('read')) {
            return;
        }
        echo '<h2>' . esc_html__('AY Passkeys (development preview)', 'ay-passkeys') . '</h2>';
        if (!self::enabled() || self::origin() === null) {
            echo '<p>' . esc_html__('Enrollment is disabled. An isolated HTTPS development installation with Composer dependencies and explicit opt-in is required.', 'ay-passkeys') . '</p>';
            return;
        }
        $replacement = Login::target($user) && Policy::method($user,wp_get_session_token())==='recovery';
        if (Login::target($user) && !$replacement) {
            echo '<p>' . esc_html__('Test login is enabled. Disable it in the development configuration before managing test passkeys.', 'ay-passkeys') . '</p>';
            return;
        }
        echo '<p>' . esc_html($replacement ? __('Recovery session: register a replacement passkey, then sign out and use it to sign in again. Existing credentials cannot be changed here.', 'ay-passkeys') : __('Register a test passkey. This does not change your login or protect the account.', 'ay-passkeys')) . '</p>';
        echo '<div id="aypk-enrollment" data-nonce="' . esc_attr(wp_create_nonce('aypk_enroll')) . '">';
        echo '<p><label for="aypk-password">' . esc_html__('Confirm current password', 'ay-passkeys') . '</label> ';
        echo '<input id="aypk-password" type="password" autocomplete="current-password" maxlength="4096" /></p>';
        echo '<p><label for="aypk-label">' . esc_html__('Passkey name', 'ay-passkeys') . '</label> ';
        echo '<input id="aypk-label" type="text" maxlength="80" /></p>';
        echo '<button type="button" id="aypk-register" class="button button-secondary">' . esc_html__('Register test passkey', 'ay-passkeys') . '</button> ';
        echo '<span role="status" id="aypk-result" aria-live="polite"></span>';
        if ($replacement) {
            // Keep the enrollment JS structure; hide credential management and deny it server-side.
            echo '<div hidden>';
        }
        echo '<h3>' . esc_html__('Your test passkeys', 'ay-passkeys') . '</h3>';
        echo '<p>' . esc_html__('To rename or remove a test passkey, confirm your current password above. Removing a credential here does not delete it from your device.', 'ay-passkeys') . '</p>';
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Name', 'ay-passkeys') . '</th><th>' . esc_html__('Created', 'ay-passkeys') . '</th><th>' . esc_html__('Actions', 'ay-passkeys') . '</th></tr></thead><tbody id="aypk-list">';
        try {
            if ((int) get_option('aypk_dev_schema', 0) === Storage::VERSION) {
                global $wpdb;
                $store = new Storage($wpdb);
                $rp = (string) parse_url(self::origin(), PHP_URL_HOST);
                foreach ($store->listForUser($user->ID, $rp) as $row) {
                    self::renderRow($row['credential_hash'], $row['label'], self::date((int) $row['created_at']));
                }
            }
        } catch (\Throwable $e) {
            echo '<tr><td colspan="3">' . esc_html__('Unable to load passkeys.', 'ay-passkeys') . '</td></tr>';
        }
        echo '</tbody></table><p id="aypk-empty" hidden>' . esc_html__('No test passkeys registered.', 'ay-passkeys') . '</p>';
        echo '<template id="aypk-row-template">';
        self::renderRow('', '', '');
        echo '</template>' . ($replacement ? '</div>' : '') . '</div>';
    }

    private static function date(int $timestamp): string
    {
        return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp);
    }

    private static function renderRow(string $hash, string $label, string $date): void
    {
        echo '<tr data-aypk-id="' . esc_attr($hash) . '">';
        echo '<td><input class="aypk-row-label" type="text" maxlength="80" aria-label="' . esc_attr__('Passkey name', 'ay-passkeys') . '" value="' . esc_attr($label) . '" /></td>';
        echo '<td class="aypk-row-date">' . esc_html($date) . '</td><td>';
        echo '<button type="button" class="button aypk-rename">' . esc_html__('Rename', 'ay-passkeys') . '</button> ';
        echo '<button type="button" class="button aypk-remove">' . esc_html__('Remove', 'ay-passkeys') . '</button></td></tr>';
    }

    public static function enqueue(string $hook): void
    {
        if ($hook !== 'profile.php' || !self::enabled() || self::origin() === null || !current_user_can('read')) {
            return;
        }
        wp_enqueue_script('aypk-enrollment', plugins_url('assets/enrollment.js', dirname(__DIR__) . '/ay-passkeys.php'), [], '0.6.0', true);
        wp_localize_script('aypk-enrollment', 'aypkEnrollment', [
            'url' => admin_url('admin-ajax.php'),
            'failed' => __('Registration failed or was cancelled. No login settings were changed.', 'ay-passkeys'),
            'success' => Login::target(wp_get_current_user()) ? __('Replacement passkey registered. Sign out and sign in with it.', 'ay-passkeys') : __('Test passkey registered. Login protection is still disabled.', 'ay-passkeys'),
            'unsupported' => __('This browser does not support WebAuthn in this context.', 'ay-passkeys'),
            'working' => __('Waiting for passkey confirmation…', 'ay-passkeys'),
            'manageFailed' => __('Unable to change passkey. Confirm your current password and try again.', 'ay-passkeys'),
            'renamed' => __('Passkey renamed.', 'ay-passkeys'),
            'removed' => __('Passkey removed from WordPress.', 'ay-passkeys'),
            'confirmRemove' => __('Remove this test passkey from WordPress?', 'ay-passkeys'),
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
        if (!self::enabled() || !current_user_can('read') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
            || !check_ajax_referer('aypk_enroll', 'nonce', false)) {
            throw new \RuntimeException('Not authorized');
        }
        $origin = self::origin();
        if ($origin === null || ($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
            throw new \RuntimeException('Invalid origin');
        }
        $user = wp_get_current_user();
        if (Login::target($user) && Policy::method($user,wp_get_session_token())!=='recovery') { throw new \RuntimeException('Management disabled during test login'); }
        $session = wp_get_session_token();
        if (!$user->exists() || strlen($session) < 32) {
            throw new \RuntimeException('No session');
        }
        // This preview intentionally uses an unscoped vendor tree ONLY on isolated development sites.
        require_once dirname(__DIR__) . '/vendor/autoload.php';
        global $wpdb;
        return [$origin, $user, hash_hmac('sha256', $session, $user->user_pass), new Storage($wpdb)];
    }

    public static function handle(int $id, string $origin): string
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

    private static function confirmPassword(\WP_User $user): void
    {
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
    }

    public static function begin(): void
    {
        try {
            [$origin, $user, $binding, $store] = self::context();
            self::confirmPassword($user);
            if ((int) get_option('aypk_dev_schema', 0) !== Storage::VERSION) {
                if (!$store->install()) {
                    throw new \RuntimeException('Schema installation failed');
                }
                update_option('aypk_dev_schema', Storage::VERSION, false);
            }
            $store->purgeExpired();
            $rp = (string) parse_url($origin, PHP_URL_HOST);
            $rows = $store->listForUser($user->ID, $rp);
            if (count($rows) >= 100) {
                throw new \RuntimeException('Too many credentials');
            }
            $exclude = array_map(static fn(array $row): array => ['type' => 'public-key', 'id' => $row['credential_id']], $rows);
            $options = Registration::options($origin, self::handle($user->ID, $origin), $user->user_login, $user->display_name, $exclude);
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
            if (Login::target($user)) { Recovery::log($user->ID,'replacement_enrolled'); }
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => __('Registration could not be completed.', 'ay-passkeys')], 400);
            return;
        }
        wp_send_json_success(['registered' => true, 'hash' => hash('sha256', $result['id']), 'label' => $label, 'created' => self::date(time())]);
    }

    public static function manage(): void
    {
        try {
            [$origin, $user, $binding, $store] = self::context();
            if (Login::target($user)) { throw new \RuntimeException('Protected management disabled'); }
            if ((int) get_option('aypk_dev_schema', 0) !== Storage::VERSION) {
                throw new \RuntimeException('Missing schema');
            }
            self::confirmPassword($user);
            $rp = (string) parse_url($origin, PHP_URL_HOST);
            $hash = self::post('hash', 64);
            $operation = self::post('operation', 16);
            if ($operation === 'rename') {
                $label = sanitize_text_field(self::post('label', 400));
                if (!$store->rename($user->ID, $rp, $hash, $label)) {
                    throw new \RuntimeException('Rename failed');
                }
                $data = ['label' => $label];
            } elseif ($operation === 'remove') {
                if (!$store->remove($user->ID, $rp, $hash)) {
                    throw new \RuntimeException('Removal failed');
                }
                $data = ['removed' => true];
            } else {
                throw new \InvalidArgumentException('Invalid operation');
            }
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => __('Unable to manage passkey.', 'ay-passkeys')], 400);
            return;
        }
        wp_send_json_success($data);
    }
}
