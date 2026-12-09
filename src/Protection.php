<?php
declare(strict_types=1);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

/** Explicit self-service disable; never overrides an administrator role policy. */
final class Protection
{
    public static function canDisable(\WP_User $user): bool
    {
        return Profile::enabled() && $user->exists() && user_can($user,'read')
            && Policy::personal($user) && !Policy::requiredByPolicy($user)
            && Policy::method($user,wp_get_session_token())==='passkey';
    }

    public static function disable(): void
    {
        nocache_headers();
        if (!check_ajax_referer('aypk_disable','nonce',false)) { wp_send_json_error(null,400); return; }
        $result=self::disableCore(wp_unslash($_POST),false);
        if(is_wp_error($result)){wp_send_json_error(['code'=>$result->get_error_code(),'message'=>$result->get_error_message()],400);return;}
        wp_send_json_success($result);
    }

    public static function disableCore(array $fields,bool $frontend): array|\WP_Error
    {
        try {
            $user=wp_get_current_user();
            $session=wp_get_session_token();
            $origin=Environment::origin(site_url());
            if (!self::canDisable($user) || !is_ssl() || $origin===null
                || $origin!==Environment::origin(admin_url())
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact comparison rejects unexpected header bytes; do not normalize an Origin.
                || wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')!=='POST' || wp_unslash($_SERVER['HTTP_ORIGIN'] ?? '')!==$origin
                || (int)wp_validate_auth_cookie('','logged_in')!==$user->ID
                || ($frontend?!Frontend::authenticated():!check_ajax_referer('aypk_disable','nonce',false))
                || (int)get_option('aypk_dev_schema',0)!==Storage::VERSION) {
                throw new \RuntimeException('Not authorized');
            }
            $password=$fields['password']??null;
            if (!is_string($password)||!Throttle::confirm($user,$password)) {
                return new \WP_Error('aypk_disable_password',__('Password confirmation failed or too many attempts.','ay-passkeys'),['status'=>400]);
            }
            unset($password);
            global $wpdb;
            $store=new Storage($wpdb);
            $binding=Policy::flowBinding($user,$session);
            $store->locked($user->ID,static function() use($user,$session,$store,$binding,$fields,$frontend):void {
                $fresh=get_user_by('id',$user->ID);
                if (!$fresh instanceof \WP_User || !self::canDisable($fresh)
                    || !hash_equals($binding,Policy::flowBinding($fresh,$session))) {
                    throw new \RuntimeException('Protection context changed');
                }
                StepUp::verify('personal_disable',[],$fields,$frontend);
                // Revoke old proof and sessions before allowing password-only login.
                if (!update_user_meta($fresh->ID,'aypk_dev_role_epoch',bin2hex(random_bytes(32)))) {
                    throw new \RuntimeException('Epoch write failed');
                }
                \WP_Session_Tokens::get_instance($fresh->ID)->destroy_all();
                $store->revokeChallenges($fresh->ID);
                if (!delete_user_meta($fresh->ID,'aypk_personal_protection','1') || Policy::personal($fresh)) {
                    throw new \RuntimeException('Protection write failed');
                }
                Recovery::log($fresh->ID,'personal_disabled');
            });
        } catch (\Throwable $e) {
            return new \WP_Error('aypk_disable_failed',__('Unable to deactivate protection. Reload the page and check your protection status.','ay-passkeys'),['status'=>400]);
        }
        wp_clear_auth_cookie();
        return $frontend?['deactivated'=>true,'reauthenticate'=>true]:['redirect'=>wp_login_url(admin_url('profile.php'))];
    }

    public static function render(\WP_User $user): void
    {
        if ($user->ID!==get_current_user_id() || !Profile::enabled() || !Policy::target($user)
            || Policy::method($user,wp_get_session_token())!=='passkey') {return;}
        if (Policy::requiredByPolicy($user)) {
            echo '<p>'.esc_html__('Passkey protection is required by your site policy.','ay-passkeys').'</p>';
            return;
        }
        if (!self::canDisable($user)) {return;}
        echo '<div class="aypk-card" id="aypk-disable" data-nonce="'.esc_attr(wp_create_nonce('aypk_disable')).'">';
        echo '<h3>'.esc_html__('Deactivate passkey protection','ay-passkeys').'</h3>';
        echo '<p>'.esc_html__('Future sign-ins will require only your password. Your registered passkeys are retained. You will be signed out.','ay-passkeys').'</p>';
        echo '<p><label for="aypk-disable-password">'.esc_html__('Current password','ay-passkeys').'</label><input id="aypk-disable-password" type="password" autocomplete="current-password" maxlength="4096"></p>';
        echo '<button type="button" class="button" id="aypk-disable-button">'.esc_html__('Deactivate Passkey','ay-passkeys').'</button><p role="status" id="aypk-disable-status" aria-live="polite"></p></div>';
    }

    public static function enqueue(string $hook): void
    {
        if($hook!=='profile.php'||!self::canDisable(wp_get_current_user())){return;}
        wp_enqueue_script('aypk-disable',plugins_url('assets/disable.js',dirname(__DIR__).'/ay-passkeys.php'),['aypk-stepup'],'0.8.6',true);
        wp_localize_script('aypk-disable','aypkDisable',['url'=>admin_url('admin-ajax.php'),'working'=>__('Confirm your passkey on your device…','ay-passkeys'),'failed'=>__('Unable to deactivate protection. Reload and try again.','ay-passkeys')]);
    }
}
