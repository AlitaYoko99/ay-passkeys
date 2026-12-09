<?php
declare(strict_types=1);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

/** Single-account, explicitly opted-in development login preview. Not site-wide enforcement. */
final class Login
{
    private const COOKIE = '__Host-aypk_pending';
    private static bool $native = false;
    private static bool $frontend = false;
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
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact comparison rejects unexpected header bytes; do not normalize an Origin.
            || wp_unslash($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || wp_unslash($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
            throw new \RuntimeException('Passkey login unavailable');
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
        $denied = new \WP_Error('aypk_required', __('Passkey verification is required for this account.', 'ay-passkeys'));
        try {
            if ((!self::$native && !self::$frontend) || !is_string($password) || $password === '' || strlen($password) > 4096
                || !wp_check_password($password, $result->user_pass, $result->ID)) {
                return $denied;
            }
            $origin = self::origin();
            if ((int) get_option('aypk_dev_schema', 0) !== Storage::VERSION) { return $denied; }
            global $wpdb;
            $store = new Storage($wpdb);
            $rp = (string) wp_parse_url($origin, PHP_URL_HOST);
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

    /** Called only by the opt-in same-origin frontend login route. */
    public static function beginFrontend(string $username,string $password): array|\WP_Error
    {
        self::$pending=null;
        self::$frontend=true;
        try {
            self::origin();
            self::cookie('',time()-3600);
            $result=wp_signon(['user_login'=>$username,'user_password'=>$password,'remember'=>false],true);
            if (is_wp_error($result)) {
                if ($result->get_error_code()==='aypk_required' && self::$pending!==null) {
                    $flow=self::$pending;
                    unset($flow['url']);
                    return ['status'=>'passkey_required','flow'=>$flow];
                }
                return new \WP_Error('aypk_login_failed',__('Unable to sign in.','ay-passkeys'),['status'=>401]);
            }
            if (!$result instanceof \WP_User || self::target($result)) {
                return new \WP_Error('aypk_login_failed',__('Unable to sign in.','ay-passkeys'),['status'=>401]);
            }
            wp_set_current_user($result->ID);
            return ['status'=>'authenticated'];
        } catch (\Throwable $e) {
            return new \WP_Error('aypk_login_failed',__('Unable to sign in.','ay-passkeys'),['status'=>401]);
        } finally {
            self::$frontend=false;
            self::$pending=null;
        }
    }

    /** A correct password is a pending login, not a visible password failure. */
    public static function pendingScreen(string $username,\WP_Error $error): void
    {
        if (!self::$native || self::$pending===null || $error->get_error_code()!=='aypk_required'
            || !function_exists('login_header') || !function_exists('login_footer')) { return; }
        nocache_headers();
        status_header(200);
        $data=wp_json_encode(self::$pending);
        if (!is_string($data)) { return; }
        $hasKey=!empty(self::$pending['options']['allowCredentials']);
        $hasRecovery=self::$pending['hasRecovery'];
        login_header(__('Verify your passkey','ay-passkeys'),'',new \WP_Error());
        echo '<main id="aypk-login" data-flow="'.esc_attr($data).'" aria-labelledby="aypk-login-title">';
        echo '<h2 id="aypk-login-title">'.esc_html($hasKey?__('Confirm your passkey','ay-passkeys'):__('Sign in with a backup code','ay-passkeys')).'</h2>';
        echo '<p id="aypk-passkey-intro"'.($hasKey?'':' hidden').'>'.esc_html__('Confirm on your device to finish signing in.','ay-passkeys').'</p>';
        if ($hasKey) {
            echo '<button type="button" class="button button-primary aypk-primary" id="aypk-verify">'.esc_html__('Continue with passkey','ay-passkeys').'</button>';
        }
        if ($hasRecovery) {
            if ($hasKey) {
                echo '<p class="aypk-alternative"><button type="button" class="button-link" id="aypk-show-recovery" aria-controls="aypk-recovery-panel" aria-expanded="false">'.esc_html__('Use a backup code instead','ay-passkeys').'</button></p>';
            }
            echo '<div id="aypk-recovery-panel"'.($hasKey?' hidden':'').'>';
            echo '<p><label for="aypk-recovery-code">'.esc_html__('Backup code','ay-passkeys').'</label><input id="aypk-recovery-code" type="text" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="35" /></p>';
            echo '<button type="button" class="button button-primary aypk-primary" id="aypk-use-recovery">'.esc_html__('Sign in','ay-passkeys').'</button>';
            if ($hasKey) {
                echo '<p class="aypk-alternative"><button type="button" class="button-link" id="aypk-back-passkey">'.esc_html__('Use a passkey instead','ay-passkeys').'</button></p>';
            }
            echo '</div>';
        }
        echo '<p id="aypk-login-status" role="status" aria-live="polite"></p>';
        echo '<p class="aypk-alternative"><a href="'.esc_url(wp_login_url()).'">'.esc_html__('Back to sign in','ay-passkeys').'</a></p>';
        echo '</main>';
        login_footer();
        exit;
    }

    public static function enqueue(): void
    {
        if (self::$pending === null) { return; }
        wp_enqueue_style('aypk-login',plugins_url('assets/login.css',dirname(__DIR__).'/ay-passkeys.php'),[],'0.7.3');
        wp_enqueue_script('aypk-login', plugins_url('assets/login.js', dirname(__DIR__) . '/ay-passkeys.php'), [], '0.7.3', true);
        wp_localize_script('aypk-login','aypkLoginText',[
            'failed'=>__('Verification failed. Sign in again to retry.', 'ay-passkeys'),
            'cancelled'=>__('Passkey confirmation was cancelled. You can try again or use a backup code.', 'ay-passkeys'),
            'working'=>__('Waiting for confirmation on your device…', 'ay-passkeys'),
            'confirming'=>__('Signing in…', 'ay-passkeys'),
            'recoveryTitle'=>__('Sign in with a backup code','ay-passkeys'),
            'passkeyTitle'=>__('Confirm your passkey','ay-passkeys'),
        ]);
    }

    private static function field(array $fields,string $name, int $max): string
    {
        $value = $fields[$name] ?? null;
        if (!is_string($value) || strlen($value) > $max) { throw new \InvalidArgumentException('Invalid request'); }
        return $value;
    }

    public static function finish(): void
    {
        nocache_headers();
        // Guest login has no authenticated WP nonce. complete() checks exact Origin, then atomically consumes the one-use challenge bound to the secure pending cookie and user.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- One-use guest authentication challenge is the CSRF/replay control.
        $result=self::complete(wp_unslash($_POST));
        if (is_wp_error($result)) { wp_send_json_error(['message'=>$result->get_error_message()],400); return; }
        wp_send_json_success(['redirect'=>admin_url()]);
    }

    /** Shared one-use verification for native and custom frontend login. */
    public static function complete(array $fields): array|\WP_Error
    {
        $user = null;
        $method = 'passkey';
        $consumed = false;
        try {
            $origin = self::origin();
            $id = self::field($fields,'user', 20);
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The next condition requires the exact 43-character base64url token; never normalize secrets.
            $secret = wp_unslash($_COOKIE[self::COOKIE] ?? null);
            if (!ctype_digit($id) || !is_string($secret) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $secret)
                || (int) get_option('aypk_dev_schema', 0) !== Storage::VERSION) {
                throw new \RuntimeException('Missing pending login');
            }
            global $wpdb;
            $store = new Storage($wpdb);
            // Serialize verification and session issuance with credential revocation and personal protection changes.
            $store->locked((int)$id, static function() use ($id,$secret,$store,$origin,$fields,&$user,&$method,&$consumed): void {
                $user = get_user_by('id', (int)$id);
                if (!$user instanceof \WP_User || !self::target($user)) {
                    throw new \RuntimeException('Invalid user');
                }
                $binding = self::binding($user,$secret);
                $options = $store->consume($user->ID, $binding, 'authenticate', self::field($fields,'token', 100));
                self::cookie('', time()-3600);
                if ($options === null) { throw new \RuntimeException('Expired or invalid login'); }
                $consumed = true;
                $rp = (string) wp_parse_url($origin, PHP_URL_HOST);
                $mode = $fields['method'] ?? 'passkey';
                if ($mode === 'recovery') {
                    $method = 'recovery';
                    if (!Recovery::consume($user->ID,self::field($fields,'code',80))) { throw new \RuntimeException('Invalid recovery code'); }
                } elseif ($mode === 'passkey') {
                    $json = self::field($fields,'credential', 262144);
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
                Policy::issueSession($fresh,$method,$binding,$secret);
                Recovery::log($fresh->ID,$method==='recovery'?'recovery_login':'passkey_login');
            });
        } catch (\Throwable $e) {
            if ($consumed && $user instanceof \WP_User) { Recovery::log($user->ID,$method==='recovery'?'recovery_rejected':'login_rejected'); }
            return new \WP_Error('aypk_verification_failed',__('Passkey verification failed.', 'ay-passkeys'),['status'=>400]);
        }
        wp_set_current_user($user->ID);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Emit the standard WordPress login lifecycle event after verified authentication.
        do_action('wp_login', $user->user_login, $user);
        return ['status'=>'authenticated'];
    }
}
