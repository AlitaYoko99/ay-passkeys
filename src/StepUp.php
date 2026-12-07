<?php
declare(strict_types=1);
namespace AY\Passkeys;

/** A new WebAuthn assertion for one exact sensitive operation, not a reusable session elevation. */
final class StepUp
{
    private static function context(string $action): array
    {
        $user=wp_get_current_user();
        $session=wp_get_session_token();
        $origin=Environment::origin(site_url());
        $bootstrap=$action==='personal_setup' && !Policy::target($user)
            && user_can($user,'manage_options') && strlen($session)>=32
            && (int)wp_validate_auth_cookie('','logged_in')===$user->ID;
        if (!Profile::enabled() || !$user->exists()
            || (!$bootstrap && (!Policy::target($user) || Policy::method($user,$session)!=='passkey'))
            || !is_ssl() || $origin===null
            || $origin!==Environment::origin(admin_url()) || ($_SERVER['REQUEST_METHOD']??'')!=='POST'
            || ($_SERVER['HTTP_ORIGIN']??'')!==$origin
            || (int)get_option('aypk_dev_schema',0)!==Storage::VERSION) {
            throw new \RuntimeException('Step-up unavailable');
        }
        require_once dirname(__DIR__).'/vendor/autoload.php';
        global $wpdb;
        return [$user,$session,$origin,new Storage($wpdb)];
    }

    private static function field(string $key,int $max): string
    {
        $value=$_POST[$key]??null;
        if (!is_string($value)||strlen($value)>$max) { throw new \InvalidArgumentException('Invalid step-up field'); }
        return wp_unslash($value);
    }

    public static function roles(): array
    {
        $roles=$_POST['roles']??[];
        if (!is_array($roles)||count($roles)>100) { throw new \InvalidArgumentException('Invalid roles'); }
        $known=wp_roles()->roles;
        foreach ($roles as &$role) {
            if (!is_string($role)||!isset($known[$role=wp_unslash($role)])) { throw new \InvalidArgumentException('Unknown role'); }
        }
        unset($role);
        $roles=array_values(array_unique($roles));
        sort($roles,SORT_STRING);
        return $roles;
    }

    public static function credentialPayload(string $operation): array
    {
        if ($operation==='credential_add') { return []; }
        $hash=self::field('hash',64);
        if (!preg_match('/^[a-f0-9]{64}$/D',$hash)) { throw new \InvalidArgumentException('Invalid credential identifier'); }
        if ($operation==='credential_remove') { return [$hash]; }
        if ($operation==='credential_rename') {
            $label=sanitize_text_field(self::field('label',400));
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
        try {
            if (!check_ajax_referer('aypk_stepup','nonce',false)) { throw new \RuntimeException('Invalid nonce'); }
            $action=self::field('operation',32);
            [$user,$session,$origin,$store]=self::context($action);
            $payload=match($action) {
                'recovery_rotate'=>[],
                'personal_setup'=>!Policy::target($user)&&current_user_can('manage_options')?[]:throw new \RuntimeException('Not authorized'),
                'credential_add','credential_remove','credential_rename'=>self::credentialPayload($action),
                'policy_save'=>current_user_can('manage_options')?self::roles():throw new \RuntimeException('Not authorized'),
                default=>throw new \InvalidArgumentException('Unsupported action'),
            };
            // Separate budget for outstanding verification requests.
            if (!Throttle::reserve($user->ID,'stepup')) { throw new \RuntimeException('Throttled'); }
            $rp=(string)parse_url($origin,PHP_URL_HOST);
            $rows=$store->listForUser($user->ID,$rp);
            if ($action==='credential_remove') {
                // Require proof of a key that will remain usable, not the key being revoked.
                $rows=array_values(array_filter($rows,static fn($row)=>$row['credential_hash']!==$payload[0]));
            }
            $options=Assertion::options($origin,$rows);
            $store->purgeExpired();
            $issued=$store->issue($user->ID,self::binding($user,$session,$action,$payload),'stepup',$options);
        } catch (\Throwable $e) {
            wp_send_json_error(['message'=>__('Additional verification unavailable.','ay-passkeys')],400);
            return;
        }
        wp_send_json_success($issued);
    }

    /** Invoke only inside the separately authorized operation endpoint. */
    public static function verify(string $action,array $payload): string
    {
        [$user,$session,$origin,$store]=self::context($action);
        $binding=self::binding($user,$session,$action,$payload);
        $options=$store->consume($user->ID,$binding,'stepup',self::field('stepup_token',100));
        if ($options===null) { throw new \RuntimeException('Missing or expired action proof'); }
        $json=self::field('stepup_credential',262144);
        $raw=Assertion::id($json);
        $rp=(string)parse_url($origin,PHP_URL_HOST);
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
        if (Policy::target($user)?Policy::method($user,wp_get_session_token())!=='passkey':!current_user_can('manage_options')) { return; }
        wp_enqueue_script('aypk-stepup',plugins_url('assets/stepup.js',dirname(__DIR__).'/ay-passkeys.php'),[],'0.7.2',true);
        wp_localize_script('aypk-stepup','aypkStepUpConfig',[
            'url'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('aypk_stepup'),
            'failed'=>__('Additional passkey verification failed. No change was made.','ay-passkeys'),
        ]);
    }
}
