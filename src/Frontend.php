<?php
declare(strict_types=1);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

/** Public v1 contract, explicitly enabled by the integrating theme/plugin. */
final class Frontend
{
    public static function enabled(): bool
    {
        return Profile::enabled() && (bool)apply_filters('aypk_frontend_enabled',false);
    }

    public static function permission(\WP_REST_Request $request): bool|\WP_Error
    {
        $origin=Environment::origin(site_url());
        if (!self::enabled() || !is_ssl() || $origin===null || $origin!==Environment::origin(home_url())
            || $origin!==Environment::origin(explode('?',rest_url(),2)[0]) || $origin!==Environment::origin(admin_url())
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact comparison rejects unexpected header bytes; do not normalize an Origin.
            || $request->get_method()!=='POST' || wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')!=='POST'
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact comparison rejects unexpected header bytes; do not normalize an Origin.
            || wp_unslash($_SERVER['HTTP_ORIGIN'] ?? '')!==$origin || $request->get_header('x-aypk-client')!=='1'
            || !$request->is_json_content_type()) {
            return new \WP_Error('aypk_frontend_denied',__('Request not allowed.','ay-passkeys'),['status'=>403]);
        }
        return true;
    }

    /** The REST cookie authentication layer must have validated the wp_rest nonce. */
    public static function authenticated(): bool
    {
        $user=wp_get_current_user();
        $nonce=sanitize_text_field(wp_unslash($_SERVER['HTTP_X_WP_NONCE']??''));
        return self::enabled() && $user->exists() && user_can($user,'read')
            && (int)wp_validate_auth_cookie('','logged_in')===$user->ID
            && is_string($nonce) && wp_verify_nonce($nonce,'wp_rest')!==false
            && (!Policy::target($user) || Policy::verified($user,wp_get_session_token()));
    }

    public static function register(): void
    {
        foreach (['/login/begin'=>'begin','/login/finish'=>'finish','/account'=>'account','/account/manage'=>'manage'] as $route=>$method) {
            register_rest_route('ay-passkeys/v1',$route,[
                'methods'=>'POST','permission_callback'=>[self::class,'permission'],'callback'=>[self::class,$method],
            ]);
        }
    }

    private static function body(\WP_REST_Request $request): array
    {
        if (strlen($request->get_body())>300000) { throw new \InvalidArgumentException('Request too large'); }
        $data=$request->get_json_params();
        if (!is_array($data)) { throw new \InvalidArgumentException('Invalid body'); }
        return $data;
    }

    private static function response(array|\WP_Error $value): \WP_REST_Response
    {
        if (is_wp_error($value)) {
            $response=new \WP_REST_Response(['code'=>$value->get_error_code(),'message'=>$value->get_error_message()],(int)($value->get_error_data()['status']??400));
        } else {
            $response=new \WP_REST_Response($value,200);
        }
        $response->header('Cache-Control','no-store, private, max-age=0');
        return $response;
    }

    public static function begin(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $data=self::body($request);
            $username=$data['username']??null;
            $password=$data['password']??null;
            if (!is_string($username)||$username===''||strlen($username)>320
                || !is_string($password)||$password===''||strlen($password)>4096) {
                throw new \InvalidArgumentException('Invalid credentials');
            }
            return self::response(Login::beginFrontend($username,$password));
        } catch (\Throwable $e) {
            return self::response(new \WP_Error('aypk_login_failed',__('Unable to sign in.','ay-passkeys'),['status'=>401]));
        }
    }

    public static function finish(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            return self::response(Login::complete(self::body($request)));
        } catch (\Throwable $e) {
            return self::response(new \WP_Error('aypk_verification_failed',__('Passkey verification failed.','ay-passkeys'),['status'=>400]));
        }
    }

    public static function account(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $user=wp_get_current_user();
            if (!$user->exists() || !user_can($user,'read') || (int)wp_validate_auth_cookie('','logged_in')!==$user->ID
                || !wp_verify_nonce($request->get_header('x-wp-nonce'),'wp_rest')) {
                return self::response(new \WP_Error('aypk_session_required',__('Sign in first.','ay-passkeys'),['status'=>401]));
            }
            $count=0;
            if ((int)get_option('aypk_dev_schema',0)===Storage::VERSION) {
                global $wpdb;
                $count=count((new Storage($wpdb))->listForUser($user->ID,(string)wp_parse_url(site_url(),PHP_URL_HOST)));
            }
            return self::response(['protected'=>Policy::target($user),'personal'=>Policy::personal($user),'requiredByPolicy'=>Policy::requiredByPolicy($user),'canDeactivate'=>Protection::canDisable($user),
                'passkeyCount'=>$count,'backupCodesRemaining'=>Recovery::remaining($user->ID),
                'method'=>Policy::method($user,wp_get_session_token())??'wordpress']);
        } catch (\Throwable $e) {
            return self::response(new \WP_Error('aypk_account_unavailable',__('Account status unavailable.','ay-passkeys'),['status'=>400]));
        }
    }

    public static function manage(\WP_REST_Request $request): \WP_REST_Response
    {
        if (!self::authenticated()) {
            return self::response(new \WP_Error('aypk_session_required',__('Sign in first.','ay-passkeys'),['status'=>401]));
        }
        try {
            $fields=self::body($request);
            $operation=$fields['action']??'';
            // No supplied user ID is ever accepted; the current session owns every operation.
            $value=match($operation) {
                'list'=>self::credentials(),
                'stepup'=>StepUp::beginCore($fields,true),
                'enroll_begin'=>Profile::beginCore($fields,true),
                'enroll_finish'=>Profile::finishCore($fields,true),
                'credential_change'=>Profile::manageCore($fields,true),
                'personal_prepare'=>Onboarding::prepareCore($fields,true),
                'personal_activate'=>Onboarding::activateCore($fields,true),
                'personal_disable'=>Protection::disableCore($fields,true),
                'recovery_rotate'=>Recovery::generateCore($fields,true),
                default=>throw new \InvalidArgumentException('Unknown action'),
            };
            return self::response($value);
        } catch (\Throwable $e) {
            return self::response(new \WP_Error('aypk_management_failed',__('Account operation unavailable.','ay-passkeys'),['status'=>400]));
        }
    }

    private static function credentials(): array
    {
        $user=wp_get_current_user();
        if (Policy::target($user) && Policy::method($user,wp_get_session_token())!=='passkey') {
            throw new \RuntimeException('Passkey session required');
        }
        $rows=[];
        if ((int)get_option('aypk_dev_schema',0)===Storage::VERSION) {
            global $wpdb;
            $rows=(new Storage($wpdb))->listForUser($user->ID,(string)wp_parse_url(site_url(),PHP_URL_HOST));
        }
        return ['passkeys'=>array_map(static fn(array $row):array=>[
            'hash'=>$row['credential_hash'],'label'=>$row['label'],'createdAt'=>(int)$row['created_at'],
        ],$rows)];
    }

    public static function enqueue(): void
    {
        if (!self::enabled()) { return; }
        wp_enqueue_script('aypk-frontend',plugins_url('assets/frontend.js',dirname(__DIR__).'/ay-passkeys.php'),[],'0.8.6',true);
        wp_localize_script('aypk-frontend','aypkFrontendConfig',[
            'begin'=>rest_url('ay-passkeys/v1/login/begin'),
            'finish'=>rest_url('ay-passkeys/v1/login/finish'),
            'account'=>rest_url('ay-passkeys/v1/account'),
            'manage'=>rest_url('ay-passkeys/v1/account/manage'),
            'nonce'=>is_user_logged_in()?wp_create_nonce('wp_rest'):'',
        ]);
    }
}
