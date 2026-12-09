<?php
declare(strict_types=1);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

/** A new WebAuthn assertion for one exact sensitive operation, not a reusable session elevation. */
final class StepUp
{
    private static function context(string $action,bool $frontend): array
    {
        $user=wp_get_current_user();
        $session=wp_get_session_token();
        $origin=Environment::origin(site_url());
        $bootstrap=$action==='personal_setup' && !Policy::target($user)
            && user_can($user,'read') && strlen($session)>=32
            && (int)wp_validate_auth_cookie('','logged_in')===$user->ID;
        if (!Profile::enabled() || !$user->exists() || ($frontend && !Frontend::authenticated())
            || (!$bootstrap && (!Policy::target($user) || Policy::method($user,$session)!=='passkey'))
            || !is_ssl() || $origin===null
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact comparison rejects unexpected header bytes; do not normalize an Origin.
            || $origin!==Environment::origin(admin_url()) || wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')!=='POST'
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact comparison rejects unexpected header bytes; do not normalize an Origin.
            || wp_unslash($_SERVER['HTTP_ORIGIN'] ?? '')!==$origin
            || (int)get_option('aypk_dev_schema',0)!==Storage::VERSION) {
            throw new \RuntimeException('Step-up unavailable');
        }
        require_once dirname(__DIR__).'/vendor/autoload.php';
        global $wpdb;
        return [$user,$session,$origin,new Storage($wpdb)];
    }

    private static function field(array $fields,string $key,int $max): string
    {
        $value=$fields[$key]??null;
        if (!is_string($value)||strlen($value)>$max) { throw new \InvalidArgumentException('Invalid step-up field'); }
        return $value;
    }

    public static function roles(mixed $roles): array
    {
        if (!is_array($roles)||count($roles)>100) { throw new \InvalidArgumentException('Invalid roles'); }
        $known=wp_roles()->roles;
        foreach ($roles as &$role) {
            if (!is_string($role)||!isset($known[$role])) { throw new \InvalidArgumentException('Unknown role'); }
        }
        unset($role);
        $roles=array_values(array_unique($roles));
        sort($roles,SORT_STRING);
        return $roles;
    }

    public static function credentialPayload(string $operation,array $fields): array
    {
        if ($operation==='credential_add') { return []; }
        $hash=self::field($fields,'hash',64);
        if (!preg_match('/^[a-f0-9]{64}$/D',$hash)) { throw new \InvalidArgumentException('Invalid credential identifier'); }
        if ($operation==='credential_remove') { return [$hash]; }
        if ($operation==='credential_rename') {
            $label=sanitize_text_field(self::field($fields,'label',400));
            if ($label===''||strlen($label)>100) { throw new \InvalidArgumentException('Invalid label'); }
            return [$hash,$label];
        }
        throw new \InvalidArgumentException('Invalid operation');
    }

    private static function binding(\WP_User $user,string $session,string $action,array $payload): string
    {
        return Policy::flowBinding($user,hash_hmac('sha256',json_encode([$action,$payload],JSON_THROW_ON_ERROR),$session));
    }

    public static function begin(): void
    {
        nocache_headers();
        if (!check_ajax_referer('aypk_stepup','nonce',false)) { wp_send_json_error(null,400); return; }
        $result=self::beginCore(wp_unslash($_POST),false);
        if (is_wp_error($result)) { wp_send_json_error(['code'=>$result->get_error_code(),'message'=>$result->get_error_message()],400); return; }
        wp_send_json_success($result);
    }

    public static function beginCore(array $fields,bool $frontend): array|\WP_Error
    {
        try {
            if ($frontend ? !Frontend::authenticated() : !check_ajax_referer('aypk_stepup','nonce',false)) { throw new \RuntimeException('Invalid nonce'); }
            $action=self::field($fields,'operation',32);
            [$user,$session,$origin,$store]=self::context($action,$frontend);
            $payload=match($action) {
                'recovery_rotate'=>[],
                'personal_disable'=>Policy::personal($user)&&!Policy::requiredByPolicy($user)?[]:throw new \RuntimeException('Required protection'),
                'personal_setup'=>!Policy::target($user)&&current_user_can('read')?[]:throw new \RuntimeException('Not authorized'),
                'credential_add','credential_remove','credential_rename'=>self::credentialPayload($action,$fields),
                'policy_save'=>!$frontend&&current_user_can('manage_options')?self::roles($fields['roles']??[]):throw new \RuntimeException('Not authorized'),
                default=>throw new \InvalidArgumentException('Unsupported action'),
            };
            // Separate budget for outstanding verification requests.
            if (!Throttle::reserve($user->ID,'stepup')) { return new \WP_Error('aypk_stepup_rate_limit',__('Too many verification requests. Wait five minutes before trying again.','ay-passkeys'),['status'=>400]); }
            $rp=(string)wp_parse_url($origin,PHP_URL_HOST);
            $rows=$store->listForUser($user->ID,$rp);
            if ($action==='credential_remove') {
                // Require proof of a key that will remain usable, not the key being revoked.
                $rows=array_values(array_filter($rows,static fn($row)=>$row['credential_hash']!==$payload[0]));
            }
            $options=Assertion::options($origin,$rows);
            $store->purgeExpired();
            $issued=$store->issue($user->ID,self::binding($user,$session,$action,$payload),'stepup',$options);
        } catch (\Throwable $e) {
            return new \WP_Error('aypk_stepup_failed',__('Additional verification unavailable.','ay-passkeys'),['status'=>400]);
        }
        return $issued;
    }

    /** Invoke only inside the separately authorized operation endpoint. */
    public static function verify(string $action,array $payload,array $fields,bool $frontend=false): string
    {
        [$user,$session,$origin,$store]=self::context($action,$frontend);
        $binding=self::binding($user,$session,$action,$payload);
        $options=$store->consume($user->ID,$binding,'stepup',self::field($fields,'stepup_token',100));
        if ($options===null) { throw new \RuntimeException('Missing or expired action proof'); }
        $json=self::field($fields,'stepup_credential',262144);
        $raw=Assertion::id($json);
        $rp=(string)wp_parse_url($origin,PHP_URL_HOST);
        $record=$store->find($user->ID,$raw,$rp);
        if ($record===null) { throw new \RuntimeException('Unknown credential'); }
        $updated=Assertion::verify($origin,$options,Profile::handle($user->ID,$origin),$record,$json);
        if (!$store->replaceVerified($user->ID,$raw,$rp,$record,$updated)
            || !hash_equals($binding,self::binding($user,$session,$action,$payload))
            || ($action==='personal_setup' ? Policy::target($user) : Policy::method($user,$session)!=='passkey')) {
            throw new \RuntimeException('Verification context changed');
        }
        return hash('sha256',$raw);
    }

    public static function enqueue(string $hook): void
    {
        if (!in_array($hook,['profile.php','settings_page_ay-passkeys'],true)||!Profile::enabled()) { return; }
        $user=wp_get_current_user();
        if (Policy::target($user)?Policy::method($user,wp_get_session_token())!=='passkey':!current_user_can('read')) { return; }
        wp_enqueue_script('aypk-stepup',plugins_url('assets/stepup.js',dirname(__DIR__).'/ay-passkeys.php'),[],'0.9.0',true);
        wp_localize_script('aypk-stepup','aypkStepUpConfig',[
            'url'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('aypk_stepup'),
            'failed'=>__('Additional passkey verification failed. No change was made.','ay-passkeys'),
            'unavailable'=>__('Additional verification unavailable.','ay-passkeys'),
            'cancelled'=>__('Passkey confirmation was cancelled or not available on this device.','ay-passkeys'),
        ]);
    }
}
