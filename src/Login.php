<?php
declare(strict_types=1);
namespace AY\Passkeys;

/** Single-account, explicitly opted-in development login preview. Not site-wide enforcement. */
final class Login
{
    private const COOKIE = '__Host-aypk_pending';
    private static bool $native = false;
    private static ?array $pending = null;

    public static function target(\WP_User $user): bool
    {
        return Policy::target($user);
    }

    public static function native(): void { self::$native = true; }

    private static function origin(): string
    {
        $origin = Environment::origin(site_url());
        if (!Profile::enabled() || $origin === null || $origin !== Environment::origin(admin_url())
            || $origin !== Environment::origin(site_url('wp-login.php', 'login_post')) || !is_ssl()
            || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
            throw new \RuntimeException('Development login unavailable');
        }
        require_once dirname(__DIR__) . '/vendor/autoload.php';
        return $origin;
    }

    private static function cookie(string $value, int $expires): bool
    {
        return setcookie(self::COOKIE, $value, ['expires'=>$expires,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    }

    private static function binding(\WP_User $user, string $secret): string
    {
        return Policy::flowBinding($user, $secret);
    }

    public static function gate($result, $username, $password)
    {
        if (!$result instanceof \WP_User || !self::target($result)) { return $result; }
        // Reject a password-only success for the selected account even outside wp-login.
        $denied = new \WP_Error('aypk_required', __('Passkey verification is required for this test account.', 'ay-passkeys'));
        try {
            if (!self::$native || !is_string($password) || $password === '' || strlen($password) > 4096
                || !wp_check_password($password, $result->user_pass, $result->ID)) {
                return $denied;
            }
            $origin = self::origin();
            if ((int) get_option('aypk_dev_schema', 0) !== Storage::VERSION) { return $denied; }
            global $wpdb;
            $store = new Storage($wpdb);
            $rp = (string) parse_url($origin, PHP_URL_HOST);
            $rows = $store->listForUser($result->ID, $rp);
            $hasRecovery = Recovery::remaining($result->ID)>0;
            if (!$rows && !$hasRecovery) { return $denied; }
            $options = $rows ? Assertion::options($origin,$rows) : ['rpId'=>$rp,'allowCredentials'=>[],'userVerification'=>'required','timeout'=>120000];
            $secret = Storage::encode(random_bytes(32));
            $store->purgeExpired();
            $issued = $store->issue($result->ID, self::binding($result, $secret), 'authenticate', $options);
            if (!self::cookie($secret, time()+300)) { return $denied; }
            self::$pending = ['token'=>$issued['token'],'options'=>$issued['options'],'user'=>$result->ID,
                'url'=>site_url('wp-login.php?action=aypk_verify', 'login_post'),'hasRecovery'=>$hasRecovery];
        } catch (\Throwable $e) {
            return $denied;
        }
        // wp_signon() receives an error; it must not create a session or send auth cookies.
        return $denied;
    }

    public static function message(string $message): string
    {
        if (self::$pending === null) { return $message; }
        $data = wp_json_encode(self::$pending);
        if (!is_string($data)) { return $message; }
        return $message . '<div id="aypk-login" class="message" data-flow="' . esc_attr($data) . '">'
            . '<p>' . esc_html__('Password accepted. Confirm your passkey to finish signing in.', 'ay-passkeys') . '</p>'
            . (!empty(self::$pending['options']['allowCredentials']) ? '<p><button type="button" class="button button-primary" id="aypk-verify">' . esc_html__('Verify passkey', 'ay-passkeys') . '</button></p>' : '')
            . (self::$pending['hasRecovery'] ? '<p><label for="aypk-recovery-code">' . esc_html__('Or use a recovery code', 'ay-passkeys') . '</label><input id="aypk-recovery-code" type="text" autocomplete="off" maxlength="35" /></p><p><button type="button" class="button" id="aypk-use-recovery">' . esc_html__('Use recovery code', 'ay-passkeys') . '</button></p>' : '')
            . '<p id="aypk-login-status" role="status" aria-live="polite"></p></div>';
    }

    public static function enqueue(): void
    {
        if (self::$pending === null) { return; }
        wp_enqueue_script('aypk-login', plugins_url('assets/login.js', dirname(__DIR__) . '/ay-passkeys.php'), [], '0.6.0', true);
        wp_localize_script('aypk-login','aypkLoginText',[
            'failed'=>__('Verification failed or was cancelled. Start again with your password.', 'ay-passkeys'),
            'working'=>__('Confirm your passkey…', 'ay-passkeys'),
        ]);
    }

    private static function post(string $name, int $max): string
    {
        $value = $_POST[$name] ?? null;
        if (!is_string($value) || strlen($value) > $max) { throw new \InvalidArgumentException('Invalid request'); }
        return wp_unslash($value);
    }

    public static function finish(): void
    {
        nocache_headers();
        $user = null;
        $method = 'passkey';
        $consumed = false;
        try {
            $origin = self::origin();
            $id = self::post('user', 20);
            $secret = $_COOKIE[self::COOKIE] ?? null;
            if (!ctype_digit($id) || !is_string($secret) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $secret)
                || (int) get_option('aypk_dev_schema', 0) !== Storage::VERSION) {
                throw new \RuntimeException('Missing pending login');
            }
            $user = get_user_by('id', (int)$id);
            if (!$user instanceof \WP_User || !self::target($user)) {
                throw new \RuntimeException('Invalid user');
            }
            global $wpdb;
            $store = new Storage($wpdb);
            $options = $store->consume($user->ID, self::binding($user,$secret), 'authenticate', self::post('token', 100));
            self::cookie('', time()-3600);
            if ($options === null) { throw new \RuntimeException('Expired or invalid login'); }
            $consumed = true;
            $rp = (string) parse_url($origin, PHP_URL_HOST);
            $mode = $_POST['method'] ?? 'passkey';
            if ($mode === 'recovery') {
                $method = 'recovery';
                if (!Recovery::consume($user->ID,self::post('code',80))) { throw new \RuntimeException('Invalid recovery code'); }
            } elseif ($mode === 'passkey') {
            $json = self::post('credential', 262144);
            $rawId = Assertion::id($json);
            $record = $store->find($user->ID, $rawId, $rp);
            if ($record === null) { throw new \RuntimeException('Unknown credential'); }
            $updated = Assertion::verify($origin, $options, Profile::handle($user->ID, $origin), $record, $json);
            if (!$store->replaceVerified($user->ID, $rawId, $rp, $record, $updated)) {
                throw new \RuntimeException('Credential changed during verification');
            }
            } else { throw new \RuntimeException('Invalid login method'); }
            $fresh = get_user_by('id', $user->ID);
            if (!$fresh instanceof \WP_User || !self::target($fresh)
                || !hash_equals($user->user_pass,$fresh->user_pass)) { throw new \RuntimeException('Account changed'); }
            Policy::issueSession($fresh,$method);
            Recovery::log($fresh->ID,$method==='recovery'?'recovery_login':'passkey_login');
        } catch (\Throwable $e) {
            if ($consumed && $user instanceof \WP_User) { Recovery::log($user->ID,$method==='recovery'?'recovery_rejected':'login_rejected'); }
            wp_send_json_error(['message'=>__('Passkey verification failed.', 'ay-passkeys')],400);
            return;
        }
        wp_set_current_user($user->ID);
        do_action('wp_login', $user->user_login, $user);
        wp_send_json_success(['redirect'=>admin_url()]);
    }
}
