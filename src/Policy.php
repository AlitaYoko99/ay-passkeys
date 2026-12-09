<?php
declare(strict_types=1);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

/** Explicit development-only role policy. Never infer production readiness. */
final class Policy
{
    public static function enabled(): bool
    {
        return !is_multisite();
    }

    public static function config(): array
    {
        $value = get_option('aypk_dev_policy', []);
        return is_array($value) ? $value : [];
    }

    public static function target(\WP_User $user): bool
    {
        if (!self::enabled()) { return false; }
        return self::personal($user) || self::requiredByPolicy($user);
    }

    public static function requiredByPolicy(\WP_User $user): bool
    {
        if (!self::enabled()) { return false; }
        $roles = self::config()['roles'] ?? [];
        return (is_array($roles) && array_intersect($roles, $user->roles) !== [])
            || (self::legacyPreview() && defined('AY_PASSKEYS_DEV_LOGIN_USER') && is_string(AY_PASSKEYS_DEV_LOGIN_USER)
                && AY_PASSKEYS_DEV_LOGIN_USER !== '' && $user->user_login === AY_PASSKEYS_DEV_LOGIN_USER);
    }

    /** Legacy fixture switch only; normal installations use explicit per-account or role opt-in. */
    private static function legacyPreview(): bool
    {
        return defined('AY_PASSKEYS_DEV_ENROLLMENT') && AY_PASSKEYS_DEV_ENROLLMENT===true
            && in_array(wp_get_environment_type(),['local','development'],true);
    }

    public static function personal(\WP_User $user): bool
    {
        return get_user_meta($user->ID,'aypk_personal_protection',true)==='1';
    }

    private static function mark(\WP_User $user): string
    {
        $roles = $user->roles;
        sort($roles, SORT_STRING);
        return hash_hmac('sha256', wp_json_encode([
            $user->ID, $user->user_pass, self::config()['generation'] ?? '',
            $roles, get_user_meta($user->ID, 'aypk_dev_role_epoch', true),
            Environment::origin(site_url()), defined('AY_PASSKEYS_DEV_LOGIN_USER') ? AY_PASSKEYS_DEV_LOGIN_USER : '',
            ...(self::personal($user)?['personal']:[]),
        ]), wp_salt('auth'));
    }

    /** Revoke previous proof on supported WordPress role changes, including remove/re-add. */
    private static function revokeForRoleChange(int $id, array $previousRoles): void
    {
        if (!self::enabled()) { return; }
        $user = get_user_by('id', $id);
        $selected = self::config()['roles'] ?? [];
        if (!$user instanceof \WP_User || (!self::target($user)
            && (!is_array($selected) || !array_intersect($selected, $previousRoles)))) {
            return;
        }
        // The independent epoch also invalidates pending password+passkey ceremonies.
        update_user_meta($id, 'aypk_dev_role_epoch', bin2hex(random_bytes(32)));
        \WP_Session_Tokens::get_instance($id)->destroy_all();
        if ((int)get_option('aypk_dev_schema', 0) === Storage::VERSION) {
            global $wpdb;
            (new Storage($wpdb))->revokeChallenges($id);
        }
    }

    public static function roleSet(int $id, string $role, array $oldRoles): void
    {
        self::revokeForRoleChange($id, $oldRoles);
    }

    public static function roleAdded(int $id, string $role): void
    {
        self::revokeForRoleChange($id, [$role]);
    }

    public static function roleRemoved(int $id, string $role): void
    {
        self::revokeForRoleChange($id, [$role]);
    }

    public static function flowBinding(\WP_User $user, string $secret): string
    {
        return hash_hmac('sha256', $secret, self::mark($user));
    }

    public static function verified(\WP_User $user, string $token): bool
    {
        if ($token === '') { return false; }
        $session = \WP_Session_Tokens::get_instance($user->ID)->get($token);
        return is_array($session) && is_string($session['aypk_verified'] ?? null)
            && hash_equals(self::mark($user), $session['aypk_verified']);
    }

    public static function method(\WP_User $user,string $token): ?string
    {
        if (!self::verified($user,$token)) { return null; }
        $session=\WP_Session_Tokens::get_instance($user->ID)->get($token);
        $method=$session['aypk_method']??null;
        return in_array($method,['passkey','recovery'],true)?$method:null;
    }

    public static function issueSession(\WP_User $user,string $method,string $binding,string $secret): void
    {
        $manager = \WP_Session_Tokens::get_instance($user->ID);
        if (!in_array($method,['passkey','recovery'],true)) { throw new \InvalidArgumentException('Invalid session method'); }
        // Never grant a session for a newer policy/epoch than the consumed password-bound challenge.
        $mark = self::mark($user);
        if (!self::target($user) || !hash_equals($binding,hash_hmac('sha256',$secret,$mark))) {
            throw new \RuntimeException('Authentication context changed');
        }
        $token = $manager->create(time() + ($method==='recovery'?15*MINUTE_IN_SECONDS:2*DAY_IN_SECONDS));
        $session = $manager->get($token);
        if (!is_array($session)) { throw new \RuntimeException('Session creation failed'); }
        $session['aypk_verified'] = $mark;
        $session['aypk_method'] = $method;
        $manager->update($token, $session);
        if (!self::verified($user, $token)) {
            $manager->destroy($token);
            throw new \RuntimeException('Session verification marker failed');
        }
        wp_set_auth_cookie($user->ID, false, true, $token);
    }

    public static function cookies(bool $send, $expire, $expiration, $id, $scheme, $token): bool
    {
        if (!$send || !$id) { return $send; } // allow normal cookie clearing
        $user = get_user_by('id', (int)$id);
        return !$user instanceof \WP_User || !self::target($user) || self::verified($user, (string)$token);
    }

    public static function current($id)
    {
        if (!$id) { return $id; }
        $user = get_user_by('id', (int)$id);
        if (!$user instanceof \WP_User || !self::target($user)) { return $id; }
        return self::verified($user, wp_get_session_token())
            && (int) wp_validate_auth_cookie('', 'logged_in') === $user->ID ? $id : 0;
    }

    public static function adminRedirect(int $id): void
    {
        $user = get_user_by('id', $id);
        if ($user instanceof \WP_User && self::target($user) && !self::current($id)) {
            wp_clear_auth_cookie();
            nocache_headers();
            wp_safe_redirect(wp_login_url(admin_url()));
            exit;
        }
    }

    public static function applicationPasswords(bool $available, \WP_User $user): bool
    {
        return $available && !self::target($user);
    }

    public static function render(): void
    {
        if (!self::enabled()) { return; }
        $roles = self::config()['roles'] ?? [];
        echo '<h2>' . esc_html__('Role policy', 'ay-passkeys') . '</h2>';
        echo '<p>' . esc_html__('Optional: require passkeys for selected roles. Enroll affected users first and retain recovery codes for administrator access. All administrators may be protected. Changing the policy invalidates previous sessions.', 'ay-passkeys') . '</p>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, sanitized display status; cannot alter policy.
        $status = isset($_GET['aypk_policy']) && is_string($_GET['aypk_policy']) ? sanitize_key(wp_unslash($_GET['aypk_policy'])) : '';
        if ($status !== '') {
            echo '<p role="status">' . esc_html($status === 'saved' ? __('Policy saved.', 'ay-passkeys') : __('Policy rejected. Check password, enrollment and selected roles.', 'ay-passkeys')) . '</p>';
        }
        $protected=self::target(wp_get_current_user());
        if (!$protected && $roles) {
            echo '<p>'.esc_html__('An active policy can only be changed by a protected administrator after fresh passkey verification.','ay-passkeys').'</p>';
            echo '<p>'.esc_html(implode(', ',array_map(static fn($role)=>translate_user_role(wp_roles()->roles[$role]['name']??$role),$roles))).'</p>';
            return;
        }
        if ($protected && self::method(wp_get_current_user(),wp_get_session_token())!=='passkey') {
            echo '<p>'.esc_html__('Sign in with a passkey before changing policy.','ay-passkeys').'</p>';
            return;
        }
        echo '<form' . ($protected?' id="aypk-policy-stepup"':'') . ' method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="aypk_policy" />';
        wp_nonce_field('aypk_policy');
        echo '<fieldset><legend>' . esc_html__('Roles requiring a passkey', 'ay-passkeys') . '</legend>';
        foreach (wp_roles()->roles as $slug => $role) {
            echo '<p><label><input type="checkbox" name="roles[]" value="' . esc_attr($slug) . '" ' .
                checked(in_array($slug, $roles, true), true, false) . ' /> ' . esc_html(translate_user_role($role['name'])) . '</label></p>';
        }
        echo '</fieldset><p><label>' . esc_html__('Confirm current password', 'ay-passkeys') .
            ' <input name="confirm_password" type="password" autocomplete="current-password" required maxlength="4096" /></label></p>';
        submit_button(__('Save role policy', 'ay-passkeys'));
        echo '<p id="aypk-policy-stepup-status" role="status" aria-live="polite"></p>';
        echo '</form>';
    }

    /** Activation guard only: require a remaining administrator or an enrolled administrator with recovery. */
    private static function assertAdminRecovery(array $roles,int $excluded=0): void
    {
        if (!$roles) { return; }
        $origin=Environment::origin(site_url());
        if ($origin===null) { throw new \RuntimeException('Invalid recovery origin'); }
        $rp=(string)wp_parse_url($origin,PHP_URL_HOST);
        global $wpdb;
        $store=new Storage($wpdb);
        $offset=0;
        do {
            $users=get_users(['number'=>100,'offset'=>$offset,'orderby'=>'ID','order'=>'ASC','fields'=>'all']);
            foreach ($users as $admin) {
                if ($admin->ID===$excluded || !user_can($admin,'manage_options')) { continue; }
                $named=self::personal($admin) || (self::legacyPreview() && defined('AY_PASSKEYS_DEV_LOGIN_USER') && AY_PASSKEYS_DEV_LOGIN_USER===$admin->user_login);
                if (!$named && !array_intersect($roles,$admin->roles)) { return; }
                if ($store->listForUser($admin->ID,$rp) && Recovery::remaining($admin->ID)>0) { return; }
            }
            $offset+=count($users);
        } while(count($users)===100);
        throw new \RuntimeException('No administrator recovery path');
    }

    /** Require a protected policy operator, not only an unselected break-glass account. */
    private static function assertPolicyOperator(array $roles,int $excluded=0): void
    {
        if (!$roles) { return; }
        $origin=Environment::origin(site_url());
        if ($origin===null) { throw new \RuntimeException('Invalid policy origin'); }
        global $wpdb;
        $store=new Storage($wpdb);
        $rp=(string)wp_parse_url($origin,PHP_URL_HOST);
        $offset=0;
        do {
            $users=get_users(['role__in'=>$roles,'number'=>100,'offset'=>$offset,'orderby'=>'ID','order'=>'ASC','fields'=>'all']);
            foreach($users as $admin) {
                if ($admin->ID!==$excluded && user_can($admin,'manage_options') && $store->listForUser($admin->ID,$rp)) { return; }
            }
            $offset+=count($users);
        } while(count($users)===100);
        throw new \RuntimeException('No protected administrator available to manage policy');
    }

    /** Conservative guard for core capability-checked account deletion and role changes. */
    public static function protectAdmin(array $caps,string $cap,int $actor,array $args): array
    {
        if (!self::enabled() || !in_array($cap,['delete_user','promote_user'],true)
            || empty($args[0]) || empty(self::config()['roles'])) { return $caps; }
        $target=get_user_by('id',(int)$args[0]);
        if (!$target instanceof \WP_User || !user_can($target,'manage_options')) { return $caps; }
        try {
            self::assertPolicyOperator(self::config()['roles'],$target->ID);
            self::assertAdminRecovery(self::config()['roles'],$target->ID);
        } catch (\Throwable $e) { return ['do_not_allow']; }
        return $caps;
    }

    public static function save(): void
    {
        $status = 'rejected';
        $lock=null;
        global $wpdb;
        try {
            if (!self::enabled() || !Profile::enabled() || !current_user_can('manage_options')
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact comparison rejects unexpected header bytes; do not normalize an Origin.
                || wp_unslash($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_ssl()
                || !check_admin_referer('aypk_policy')
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact comparison rejects unexpected header bytes; do not normalize an Origin.
                || wp_unslash($_SERVER['HTTP_ORIGIN'] ?? '') !== Environment::origin(admin_url())) {
                throw new \RuntimeException('Unauthorized');
            }
            $user = wp_get_current_user();
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Password is validated byte-for-byte by wp_check_password; sanitization would change valid passwords.
            $password = wp_unslash($_POST['confirm_password'] ?? null);
            if (!is_string($password) || strlen($password) > 16384
                || !Throttle::confirm($user,$password)) {
                throw new \RuntimeException('Password confirmation failed');
            }
            $lockKey='aypk-policy:'.substr(hash('sha256',DB_NAME.':'.$wpdb->options),0,52);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped MySQL lock or authoritative policy read under lock; object-cache snapshots must not replace it.
            if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lockKey))!=='1') {
                throw new \RuntimeException('Policy lock unavailable');
            }
            $lock=$lockKey;
            // Read authoritative DB state while holding the writer lock. Reject stale object-cache snapshots.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped MySQL lock or authoritative policy read under lock; object-cache snapshots must not replace it.
            $stored=$wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',$wpdb->options,'aypk_dev_policy'));
            if ($wpdb->last_error!=='') { throw new \RuntimeException('Policy read failed'); }
            $current=$stored===null?[]:maybe_unserialize($stored);
            if (!is_array($current)||$current!==self::config()) { throw new \RuntimeException('Policy changed'); }
            if (!self::target($user) && !empty($current['roles'])) {
                throw new \RuntimeException('Active policy requires a protected administrator');
            }
            $fields=wp_unslash($_POST);
            $roles=StepUp::roles($fields['roles']??[]);
            if (self::target($user)) {
                StepUp::verify('policy_save',$roles,$fields);
            }
            if ($roles) {
                $origin = Environment::origin(site_url());
                if ($origin === null || $origin !== Environment::origin(admin_url())
                    || (int)get_option('aypk_dev_schema', 0) !== Storage::VERSION) {
                    throw new \RuntimeException('Enrollment not ready');
                }
                global $wpdb;
                $store = new Storage($wpdb);
                $rp = (string)wp_parse_url($origin, PHP_URL_HOST);
                $offset = 0;
                do {
                    $users = get_users(['role__in'=>$roles,'number'=>100,'offset'=>$offset,'orderby'=>'ID','order'=>'ASC','fields'=>'all']);
                    foreach ($users as $affected) {
                        if (!$store->listForUser($affected->ID, $rp)) { throw new \RuntimeException('User without credential'); }
                    }
                    $offset += count($users);
                } while (count($users) === 100);
            }
            self::assertPolicyOperator($roles);
            self::assertAdminRecovery($roles);
            $config = ['roles'=>$roles,'generation'=>bin2hex(random_bytes(32))];
            if (!update_option('aypk_dev_policy',$config,false)) { throw new \RuntimeException('Policy save failed'); }
            $status = 'saved';
        } catch (\Throwable $e) {
            // Generic error; no secrets or account enumeration.
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped MySQL lock or authoritative policy read under lock; object-cache snapshots must not replace it.
            if ($lock!==null) { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
        }
        wp_safe_redirect(add_query_arg('aypk_policy',$status,admin_url('options-general.php?page=ay-passkeys')));
        exit;
    }
}
