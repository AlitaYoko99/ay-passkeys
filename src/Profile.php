<?php
declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

/** Isolated, explicitly enabled development preview. Not a production enrollment policy. */
final class Profile
{
    public static function enabled(): bool
    {
        return Policy::enabled() && PHP_VERSION_ID>=80200 && extension_loaded('openssl')
            && extension_loaded('json') && is_readable(dirname(__DIR__) . '/vendor/autoload.php');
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
        echo '<h2 id="aypk-profile-title">' . esc_html__('AY Passkeys', 'ay-passkeys') . '</h2>';
        if (!self::enabled() || self::origin() === null) {
            echo '<p>' . esc_html__('Passkey setup is unavailable. Use HTTPS with a DNS hostname on a supported single-site WordPress installation and check the plugin package.', 'ay-passkeys') . '</p>';
            return;
        }
        $replacement = Login::target($user) && Policy::method($user,wp_get_session_token())==='recovery';
        $protected = Login::target($user);
        if ($protected && !$replacement && Policy::method($user,wp_get_session_token())!=='passkey') {
            echo '<p>' . esc_html__('Sign in with a passkey to manage your credentials.', 'ay-passkeys') . '</p>';
            return;
        }
        echo '<div class="aypk-profile-state" role="status"><span class="aypk-state-dot'.($protected?' is-active':'').'"></span><strong>'.esc_html($protected?__('Passkey protection active','ay-passkeys'):__('Passkey protection not active','ay-passkeys')).'</strong></div>';
        echo '<p>' . esc_html($replacement ? __('Recovery session: register a replacement passkey, then sign out and use it to sign in again. Existing credentials cannot be changed here.', 'ay-passkeys') : ($protected ? __('Confirm your password and a current passkey before adding or changing credentials. The last passkey cannot be removed.', 'ay-passkeys') : __('Register a passkey, save your backup codes and activate it.', 'ay-passkeys'))) . '</p>';
        echo '<div class="aypk-card" id="aypk-enrollment" data-nonce="' . esc_attr(wp_create_nonce('aypk_enroll')) . '" data-stepup="' . ($protected && !$replacement ? '1' : '0') . '">';
        echo '<h3>'.esc_html($replacement?__('Register replacement passkey','ay-passkeys'):__('Add a passkey','ay-passkeys')).'</h3>';
        echo '<p><label for="aypk-password">' . esc_html__('Confirm current password', 'ay-passkeys') . '</label> ';
        echo '<input id="aypk-password" type="password" autocomplete="current-password" maxlength="4096" /></p>';
        echo '<p><label for="aypk-label">' . esc_html__('Passkey name', 'ay-passkeys') . '</label> ';
        echo '<input id="aypk-label" type="text" maxlength="80" /></p>';
        echo '<button type="button" id="aypk-register" class="button button-primary">' . esc_html__('Register passkey', 'ay-passkeys') . '</button> ';
        echo '<p role="status" id="aypk-result" aria-live="polite"></p>';
        if ($replacement) {
            // Keep the enrollment JS structure; hide credential management and deny it server-side.
            echo '<div hidden>';
        }
        echo '<h3 class="aypk-list-heading">' . esc_html__('Your passkeys', 'ay-passkeys') . '</h3>';
        echo '<p>' . esc_html__('Use the password field above to rename or remove a passkey. Removing it here does not delete it from your device.', 'ay-passkeys') . '</p>';
        if ($protected && !$replacement) { echo '<p id="aypk-last-key" hidden>'.esc_html__('Keep at least one passkey. Add another before removing this one.','ay-passkeys').'</p>'; }
        echo '<table class="widefat striped aypk-key-table"><thead><tr><th>' . esc_html__('Name', 'ay-passkeys') . '</th><th>' . esc_html__('Created', 'ay-passkeys') . '</th><th>' . esc_html__('Actions', 'ay-passkeys') . '</th></tr></thead><tbody id="aypk-list">';
        try {
            if ((int) get_option('aypk_dev_schema', 0) === Storage::VERSION) {
                global $wpdb;
                $store = new Storage($wpdb);
                $rp = (string) wp_parse_url(self::origin(), PHP_URL_HOST);
                foreach ($store->listForUser($user->ID, $rp) as $row) {
                    self::renderRow($row['credential_hash'], $row['label'], self::date((int) $row['created_at']));
                }
            }
        } catch (\Throwable $e) {
            echo '<tr><td colspan="3">' . esc_html__('Unable to load passkeys.', 'ay-passkeys') . '</td></tr>';
        }
        echo '</tbody></table><p id="aypk-empty" hidden>' . esc_html__('No passkeys registered.', 'ay-passkeys') . '</p>';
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
        wp_enqueue_style('aypk-profile',plugins_url('assets/profile.css',dirname(__DIR__).'/ay-passkeys.php'),[],'0.7.4');
        $user=wp_get_current_user();
        $method=Policy::method($user,wp_get_session_token());
        $step=Login::target($user) && $method==='passkey';
        wp_enqueue_script('aypk-enrollment', plugins_url('assets/enrollment.js', dirname(__DIR__) . '/ay-passkeys.php'), $step?['aypk-stepup']:[], '0.8.5', true);
        wp_localize_script('aypk-enrollment', 'aypkEnrollment', [
            'url' => admin_url('admin-ajax.php'),
            'failed' => __('Registration failed or was cancelled. No login settings were changed.', 'ay-passkeys'),
            'success' => Login::target($user) ? ($method==='recovery'?__('Replacement passkey registered. Sign out and sign in with it.', 'ay-passkeys'):__('Additional passkey registered.', 'ay-passkeys')) : __('Passkey registered. Complete setup to activate protection.', 'ay-passkeys'),
            'unsupported' => __('This browser does not support WebAuthn in this context.', 'ay-passkeys'),
            'working' => __('Waiting for passkey confirmation…', 'ay-passkeys'),
            'manageFailed' => __('Unable to change passkey. Confirm your current password and try again.', 'ay-passkeys'),
            'renamed' => __('Passkey renamed.', 'ay-passkeys'),
            'removed' => __('Passkey removed from WordPress.', 'ay-passkeys'),
            'confirmRemove' => __('Remove this passkey from WordPress?', 'ay-passkeys'),
        ]);
    }

    private static function post(array $fields,string $key, int $max): string
    {
        $value = $fields[$key] ?? null;
        if (!is_string($value) || strlen($value) > $max) {
            throw new \InvalidArgumentException('Invalid request');
        }
        return $value;
    }

    private static function context(bool $frontend): array
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact comparison rejects unexpected header bytes; do not normalize an Origin.
        if (!self::enabled() || !current_user_can('read') || wp_unslash($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
            || ($frontend ? !Frontend::authenticated() : !check_ajax_referer('aypk_enroll', 'nonce', false))) {
            throw new \RuntimeException('Not authorized');
        }
        $origin = self::origin();
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact comparison rejects unexpected header bytes; do not normalize an Origin.
        if ($origin === null || wp_unslash($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
            throw new \RuntimeException('Invalid origin');
        }
        $user = wp_get_current_user();
        if (Login::target($user) && !in_array(Policy::method($user,wp_get_session_token()),['passkey','recovery'],true)) { throw new \RuntimeException('Verified session required'); }
        $session = wp_get_session_token();
        if (!$user->exists() || strlen($session) < 32) {
            throw new \RuntimeException('No session');
        }
        // This preview intentionally uses an unscoped vendor tree ONLY on isolated development sites.
        require_once dirname(__DIR__) . '/vendor/autoload.php';
        global $wpdb;
        return [$origin, $user, Policy::flowBinding($user,$session), new Storage($wpdb)];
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

    private static function confirmPassword(\WP_User $user,array $fields): void
    {
        $password = self::post($fields,'password', 16384);
        $valid = Throttle::confirm($user,$password);
        unset($password);
        if (!$valid) {
            throw new \RuntimeException('Password confirmation failed');
        }
    }

    public static function begin(): void
    {
        nocache_headers();
        if (!check_ajax_referer('aypk_enroll','nonce',false)) { wp_send_json_error(null,400); return; }
        $result=self::beginCore(wp_unslash($_POST),false);
        if (is_wp_error($result)) { wp_send_json_error(['message'=>$result->get_error_message()],400); return; }
        wp_send_json_success($result);
    }

    public static function beginCore(array $fields,bool $frontend): array|\WP_Error
    {
        try {
            [$origin, $user, $binding, $store] = self::context($frontend);
            self::confirmPassword($user,$fields);
            if (Login::target($user) && Policy::method($user,wp_get_session_token())==='passkey') {
                StepUp::verify('credential_add',[],$fields,$frontend);
            }
            if ((int) get_option('aypk_dev_schema', 0) !== Storage::VERSION) {
                if (!$store->install()) {
                    throw new \RuntimeException('Schema installation failed');
                }
                update_option('aypk_dev_schema', Storage::VERSION, false);
            }
            $store->purgeExpired();
            $rp = (string) wp_parse_url($origin, PHP_URL_HOST);
            $rows = $store->listForUser($user->ID, $rp);
            if (count($rows) >= 100) {
                throw new \RuntimeException('Too many credentials');
            }
            $exclude = array_map(static fn(array $row): array => ['type' => 'public-key', 'id' => $row['credential_id']], $rows);
            $options = Registration::options($origin, self::handle($user->ID, $origin), $user->user_login, $user->display_name, $exclude);
            $options['aypk_setup']=!Login::target($user) && !$rows && (($fields['setup']??'')==='1');
            $issued = $store->issue($user->ID, $binding, 'register', $options);
            unset($issued['options']['aypk_setup']);
        } catch (\Throwable $e) {
            return new \WP_Error('aypk_begin_failed',__('Unable to begin registration.','ay-passkeys'),['status'=>400]);
        }
        return $issued;
    }

    public static function finish(): void
    {
        nocache_headers();
        if (!check_ajax_referer('aypk_enroll','nonce',false)) { wp_send_json_error(null,400); return; }
        $result=self::finishCore(wp_unslash($_POST),false);
        if (is_wp_error($result)) { wp_send_json_error(['message'=>$result->get_error_message()],400); return; }
        wp_send_json_success($result);
    }

    public static function finishCore(array $fields,bool $frontend): array|\WP_Error
    {
        try {
            [$origin, $user, $binding, $store] = self::context($frontend);
            if ((int) get_option('aypk_dev_schema', 0) !== Storage::VERSION) {
                throw new \RuntimeException('Missing schema');
            }
            $options = $store->consume($user->ID, $binding, 'register', self::post($fields,'token', 100));
            if ($options === null || !hash_equals(Storage::encode(self::handle($user->ID, $origin)), $options['user']['id'] ?? '')) {
                throw new \RuntimeException('Invalid or expired registration');
            }
            $autoSetup=($options['aypk_setup']??false)===true;
            unset($options['aypk_setup']);
            $result = Registration::verify($origin, $options, self::post($fields,'credential', 262144));
            $label = sanitize_text_field(self::post($fields,'label', 400));
            if ($label === '' || strlen($label) > 100) {
                $label = 'Passkey';
            }
            $setup=$store->locked($user->ID,static function() use ($user,$store,$result,$options,$label,$binding,$autoSetup): array {
                $fresh=get_user_by('id',$user->ID);
                if (!$fresh instanceof \WP_User || !hash_equals($binding,Policy::flowBinding($fresh,wp_get_session_token()))
                    || (Policy::target($fresh) && !Policy::verified($fresh,wp_get_session_token()))
                    || count($store->listForUser($fresh->ID,$options['rp']['id']))>=100) {
                    throw new \RuntimeException('Registration context changed');
                }
                $first=!$store->listForUser($fresh->ID,$options['rp']['id']);
                $store->insertVerified($fresh->ID,$result['id'],$options['rp']['id'],$result['record'],$label);
                if ($autoSetup && $first && !Policy::target($fresh)) {
                    try { return ['setup'=>Onboarding::afterEnrollment($fresh,wp_get_session_token(),$store,hash('sha256',$result['id']))]; }
                    catch (\Throwable $e) { return ['setupError'=>__('Passkey registered, but backup code setup failed. Continue setup below.','ay-passkeys')]; }
                }
                return [];
            });
            if (Login::target($user)) { Recovery::log($user->ID,Policy::method($user,wp_get_session_token())==='recovery'?'replacement_enrolled':'credential_added'); }
        } catch (\Throwable $e) {
            return new \WP_Error('aypk_finish_failed',__('Registration could not be completed.','ay-passkeys'),['status'=>400]);
        }
        return ['registered' => true, 'hash' => hash('sha256', $result['id']), 'label' => $label, 'created' => self::date(time()), ...$setup];
    }

    public static function manage(): void
    {
        nocache_headers();
        if (!check_ajax_referer('aypk_enroll','nonce',false)) { wp_send_json_error(null,400); return; }
        $result=self::manageCore(wp_unslash($_POST),false);
        if (is_wp_error($result)) { wp_send_json_error(['message'=>$result->get_error_message()],400); return; }
        wp_send_json_success($result);
    }

    public static function manageCore(array $fields,bool $frontend): array|\WP_Error
    {
        try {
            [$origin, $user, $binding, $store] = self::context($frontend);
            $protected=Login::target($user);
            if ($protected && Policy::method($user,wp_get_session_token())!=='passkey') { throw new \RuntimeException('Protected management requires passkey'); }
            if ((int) get_option('aypk_dev_schema', 0) !== Storage::VERSION) {
                throw new \RuntimeException('Missing schema');
            }
            self::confirmPassword($user,$fields);
            $rp = (string) wp_parse_url($origin, PHP_URL_HOST);
            $hash = self::post($fields,'hash', 64);
            $operation = self::post($fields,'operation', 16);
            $data=$store->locked($user->ID,static function() use($store,$user,$protected,$binding,$rp,$hash,$operation,$fields,$frontend): array {
                $fresh=get_user_by('id',$user->ID);
                if (!$fresh instanceof \WP_User || !hash_equals($binding,Policy::flowBinding($fresh,wp_get_session_token()))
                    || $protected!==Policy::target($fresh)) { throw new \RuntimeException('Management context changed'); }
                if ($operation==='rename') {
                    $label=sanitize_text_field(self::post($fields,'label',400));
                    if ($protected) { StepUp::verify('credential_rename',[$hash,$label],$fields,$frontend); }
                    if (!$store->rename($user->ID,$rp,$hash,$label)) { throw new \RuntimeException('Rename failed'); }
                    Recovery::log($user->ID,'credential_renamed');
                    return ['label'=>$label];
                }
                if ($operation==='remove') {
                    if ($protected) {
                        $proof=StepUp::verify('credential_remove',[$hash],$fields,$frontend);
                        if (hash_equals($hash,$proof) || !$store->removeKeepingLast($user->ID,$rp,$hash)) {
                            throw new \RuntimeException('A different remaining credential is required');
                        }
                    } elseif (!$store->remove($user->ID,$rp,$hash)) { throw new \RuntimeException('Removal failed'); }
                    Recovery::log($user->ID,'credential_removed');
                    if ($protected) {
                        // Invalidate all prior sessions and pending flows after revocation.
                        update_user_meta($user->ID,'aypk_dev_role_epoch',bin2hex(random_bytes(32)));
                        \WP_Session_Tokens::get_instance($user->ID)->destroy_all();
                        $store->revokeChallenges($user->ID);
                        return $frontend ? ['removed'=>true,'reauthenticate'=>true] : ['removed'=>true,'redirect'=>wp_login_url(admin_url('profile.php'))];
                    }
                    return ['removed'=>true];
                }
                throw new \InvalidArgumentException('Invalid operation');
            });
        } catch (\Throwable $e) {
            return new \WP_Error('aypk_manage_failed',__('Unable to manage passkey.','ay-passkeys'),['status'=>400]);
        }
        return $data;
    }
}
