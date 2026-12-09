<?php
declare(strict_types=1);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

/** First-run personal protection. No other administrator or role selection required. */
final class Onboarding
{
    private static function context(bool $frontend): array
    {
        $user=wp_get_current_user();
        $session=wp_get_session_token();
        $origin=Environment::origin(site_url());
        if (!Profile::enabled() || !current_user_can('read') || Policy::target($user)
            || !$user->exists() || strlen($session)<32 || (int)wp_validate_auth_cookie('','logged_in')!==$user->ID
            || !is_ssl() || $origin===null || $origin!==Environment::origin(admin_url())
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact comparison rejects unexpected header bytes; do not normalize an Origin.
            || wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')!=='POST' || wp_unslash($_SERVER['HTTP_ORIGIN'] ?? '')!==$origin
            || ($frontend ? !Frontend::authenticated() : !check_ajax_referer('aypk_personal','nonce',false))
            || (int)get_option('aypk_dev_schema',0)!==Storage::VERSION) {
            throw new \RuntimeException('Setup unavailable');
        }
        global $wpdb;
        return [$user,$session,$origin,new Storage($wpdb)];
    }

    private static function field(array $fields,string $key,int $max): string
    {
        $value=$fields[$key]??null;
        if (!is_string($value)||strlen($value)>$max) { throw new \InvalidArgumentException('Invalid field'); }
        return $value;
    }

    /** Internal, only after verified password-authorized registration under the user lock. */
    public static function afterEnrollment(\WP_User $user,string $session,Storage $store,string $hash): array
    {
        if (Policy::target($user) || !user_can($user,'read')
            || (int)wp_validate_auth_cookie('','logged_in')!==$user->ID || strlen($session)<32) {
            throw new \RuntimeException('Setup context changed');
        }
        $codes=Recovery::generate($user->ID);
        $store->revokeChallenges($user->ID);
        $issued=$store->issue($user->ID,Policy::flowBinding($user,$session),'stepup',[
            'personal_activation'=>true,'recovery_digest'=>Recovery::fingerprint($user->ID),'credential_hash'=>$hash,
        ]);
        Recovery::log($user->ID,'codes_generated');
        return ['codes'=>$codes,'token'=>$issued['token']];
    }

    public static function prepare(): void
    {
        nocache_headers();
        if (!check_ajax_referer('aypk_personal','nonce',false)) { wp_send_json_error(null,400); return; }
        $result=self::prepareCore(wp_unslash($_POST),false);
        if (is_wp_error($result)) { wp_send_json_error(['code'=>$result->get_error_code(),'message'=>$result->get_error_message()],400); return; }
        wp_send_json_success($result);
    }

    public static function prepareCore(array $fields,bool $frontend): array|\WP_Error
    {
        $stage='context';
        try {
            [$user,$session,$origin,$store]=self::context($frontend);
            $stage='password';
            $password=self::field($fields,'password',16384);
            $stage='limit_storage';
            if (!Throttle::reserve($user->ID)) {
                return new \WP_Error('aypk_setup_rate_limit',__('Too many password confirmations. Wait five minutes before trying again.','ay-passkeys'),['status'=>400]);
            }
            $stage='password';
            if (strlen($password)>4096 || !wp_check_password($password,$user->user_pass,$user->ID)) {
                return new \WP_Error('aypk_setup_password',__('The current password was not accepted.','ay-passkeys'),['status'=>400]);
            }
            unset($password);
            $stage='lock';
            $data=$store->locked($user->ID,static function() use($user,$session,$origin,$store,$fields,$frontend,&$stage):array {
                if (Policy::target($user)) { throw new \RuntimeException('Already protected'); }
                $stage='proof';
                StepUp::verify('personal_setup',[],$fields,$frontend);
                $stage='backup_storage';
                $codes=Recovery::generate($user->ID);
                $stage='activation_token';
                $store->revokeChallenges($user->ID);
                $issued=$store->issue($user->ID,Policy::flowBinding($user,$session),'stepup',['personal_activation'=>true,'recovery_digest'=>Recovery::fingerprint($user->ID)]);
                Recovery::log($user->ID,'codes_generated');
                return ['codes'=>$codes,'token'=>$issued['token']];
            });
        } catch (\Throwable $e) {
            $message=match($stage) {
                'context'=>__('Your session or setup context is invalid. Reload the profile and sign in again if necessary.','ay-passkeys'),
                'password'=>__('The current password was not accepted.','ay-passkeys'),
                'limit_storage'=>__('Password confirmation storage is unavailable.','ay-passkeys'),
                'lock'=>__('The account is busy or its database lock is unavailable. Try again.','ay-passkeys'),
                'proof'=>__('The registered passkey could not be verified by the server. Try the same passkey again.','ay-passkeys'),
                'backup_storage'=>__('Backup codes could not be saved in the database.','ay-passkeys'),
                'activation_token'=>__('The activation request could not be saved.','ay-passkeys'),
                default=>__('Setup could not be completed.','ay-passkeys'),
            };
            return new \WP_Error('aypk_setup_'.$stage,$message,['status'=>400]);
        }
        return $data;
    }

    public static function activate(): void
    {
        nocache_headers();
        if (!check_ajax_referer('aypk_personal','nonce',false)) { wp_send_json_error(null,400); return; }
        $result=self::activateCore(wp_unslash($_POST),false);
        if (is_wp_error($result)) { wp_send_json_error(['code'=>$result->get_error_code(),'message'=>$result->get_error_message()],400); return; }
        wp_send_json_success($result);
    }

    public static function activateCore(array $fields,bool $frontend): array|\WP_Error
    {
        $stage='context';
        try {
            [$user,$session,$origin,$store]=self::context($frontend);
            $token=self::field($fields,'token',100);
            $stage='lock';
            $store->locked($user->ID,static function() use($user,$session,$origin,$store,$token,&$stage):void {
                $stage='token';
                $options=$store->consume($user->ID,Policy::flowBinding($user,$session),'stepup',$token);
                $rows=$store->listForUser($user->ID,(string)wp_parse_url($origin,PHP_URL_HOST));
                if (($options['personal_activation']??false)!==true
                    || !hash_equals((string)($options['recovery_digest']??''),Recovery::fingerprint($user->ID))
                    || Recovery::remaining($user->ID)!==10
                    || !$rows
                    || (isset($options['credential_hash']) && !in_array($options['credential_hash'],array_column($rows,'credential_hash'),true))
                    || Policy::target($user)) { throw new \RuntimeException('Setup expired or changed'); }
                $stage='write';
                if (!update_user_meta($user->ID,'aypk_personal_protection','1')) { throw new \RuntimeException('Activation failed'); }
                $stage='session';
                \WP_Session_Tokens::get_instance($user->ID)->destroy_all();
                $store->revokeChallenges($user->ID);
                Recovery::log($user->ID,'personal_enabled');
            });
        } catch (\Throwable $e) {
            $message=match($stage) {
                'context'=>__('Your setup session has expired or changed. Reload your profile.','ay-passkeys'),
                'lock'=>__('The account is busy or its database lock is unavailable. Try again.','ay-passkeys'),
                'token'=>__('The activation request has expired or the backup codes or passkeys changed. Create a new batch of backup codes.','ay-passkeys'),
                'write'=>__('The protection setting could not be saved.','ay-passkeys'),
                'session'=>__('Protection may have been saved. Reload and sign in again to check its status.','ay-passkeys'),
                default=>__('Activation could not be completed.','ay-passkeys'),
            };
            return new \WP_Error('aypk_activate_'.$stage,$message,['status'=>400]);
        }
        wp_clear_auth_cookie();
        return $frontend?['activated'=>true,'reauthenticate'=>true]:['redirect'=>wp_login_url(admin_url('profile.php'))];
    }

    public static function render(\WP_User $user): void
    {
        if (!Profile::enabled() || $user->ID!==get_current_user_id() || !current_user_can('read') || Policy::target($user)) { return; }
        echo '<div class="aypk-card" id="aypk-personal" data-nonce="'.esc_attr(wp_create_nonce('aypk_personal')).'">';
        echo '<h3>'.esc_html__('Activate registered passkey','ay-passkeys').'</h3>';
        echo '<p id="aypk-personal-prerequisite">'.esc_html__('Add your first passkey above to continue.','ay-passkeys').'</p>';
        echo '<div id="aypk-personal-actions" hidden><div id="aypk-personal-resume">';
        echo '<p>'.esc_html__('Use your existing passkey to turn protection on. New backup codes replace any previous codes. No new passkey registration is needed.','ay-passkeys').'</p>';
        echo '<p><label for="aypk-personal-password">'.esc_html__('Current password','ay-passkeys').'</label> <input id="aypk-personal-password" type="password" autocomplete="current-password" maxlength="4096" /></p>';
        echo '<button type="button" class="button button-primary" id="aypk-personal-prepare">'.esc_html__('Activate existing passkey','ay-passkeys').'</button></div>';
        echo '<div id="aypk-personal-confirm" hidden><p><strong>'.esc_html__('Save your backup codes now. They will not be shown again.','ay-passkeys').'</strong></p><pre id="aypk-personal-codes" class="aypk-code-list"></pre>';
        echo '<p><button type="button" class="button" id="aypk-personal-copy">'.esc_html__('Copy backup codes','ay-passkeys').'</button> <button type="button" class="button" id="aypk-personal-download">'.esc_html__('Download backup codes','ay-passkeys').'</button></p>';
        echo '<p>'.esc_html__('Save the codes before activating your passkey.','ay-passkeys').'</p>';
        echo '<button type="button" class="button button-primary" id="aypk-personal-activate" disabled>'.esc_html__('Activate Passkey','ay-passkeys').'</button></div>';
        echo '<p id="aypk-personal-status" role="status" aria-live="polite"></p></div></div>';
    }

    public static function enqueue(string $hook): void
    {
        if ($hook!=='profile.php'||!Profile::enabled()||!current_user_can('read')||Policy::target(wp_get_current_user())) {return;}
        wp_enqueue_script('aypk-onboarding',plugins_url('assets/onboarding.js',dirname(__DIR__).'/ay-passkeys.php'),['aypk-stepup','aypk-enrollment','aypk-backup-tools'],'0.9.0',true);
        wp_localize_script('aypk-onboarding','aypkOnboarding',['url'=>admin_url('admin-ajax.php'),'failed'=>__('Setup request failed. Reload the profile and try again.','ay-passkeys'), 'working'=>__('Confirm your passkey on your device…','ay-passkeys'), 'saving'=>__('Activating protection…','ay-passkeys'), 'cancelled'=>__('Passkey confirmation was cancelled or not available on this device.','ay-passkeys'), 'originError'=>__('The browser rejected the passkey request for this origin.','ay-passkeys'), 'redirectError'=>__('Invalid redirect.','ay-passkeys')]);
    }
}
