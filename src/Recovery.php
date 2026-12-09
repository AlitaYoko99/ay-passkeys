<?php
declare(strict_types=1);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

/** Development recovery: high-entropy one-use codes, never stored in plaintext. */
final class Recovery
{
    private const SCHEMA = 'aypk_dev_recovery_schema';
    private const EVENTS = ['codes_generated','cli_codes_generated','passkey_login','login_rejected','recovery_login','recovery_rejected','replacement_enrolled','credential_added','credential_renamed','credential_removed','personal_enabled','personal_disabled'];
    private static function table(): string { global $wpdb; return $wpdb->prefix . 'aypk_recovery'; }
    private static function auditTable(): string { global $wpdb; return $wpdb->prefix . 'aypk_audit'; }

    public static function ready(): bool { return (int)get_option(self::SCHEMA,0) === 1; }

    public static function install(): void
    {
        if (self::ready()) { return; }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $codes = self::table();
        $audit = self::auditTable();
        dbDelta("CREATE TABLE $codes (
            user_id bigint(20) unsigned NOT NULL,
            hashes_json text NOT NULL,
            PRIMARY KEY  (user_id)
        ) ENGINE=InnoDB $charset;");
        dbDelta("CREATE TABLE $audit (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            event varchar(32) NOT NULL,
            occurred_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY occurred_at (occurred_at)
        ) ENGINE=InnoDB $charset;");
        foreach ([$codes=>'user_id',$audit=>'id'] as $table=>$column) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom recovery/audit tables: fresh reads, atomic replacement and one-use compare-and-swap; stale cache cannot be authoritative.
            $keys=$wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s',$table,'PRIMARY'),ARRAY_A);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom recovery/audit tables: fresh reads, atomic replacement and one-use compare-and-swap; stale cache cannot be authoritative.
            $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));
            if (!is_array($keys) || count($keys)!==1 || ($keys[0]['Column_name']??'')!==$column
                || strcasecmp((string)$engine,'InnoDB')!==0) {
                throw new \RuntimeException('Recovery schema installation failed');
            }
        }
        if (!update_option(self::SCHEMA,1,false) && !self::ready()) { throw new \RuntimeException('Recovery schema state failed'); }
    }

    private static function digest(int $user, string $code): string
    {
        $origin = Environment::origin(site_url());
        if ($user<1 || $origin===null) { throw new \RuntimeException('Invalid recovery context'); }
        return hash_hmac('sha256', $user . ':' . $origin . ':' . $code, wp_salt('auth'));
    }

    private static function read(int $user): ?string
    {
        if (!self::ready()) { return null; }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom recovery/audit tables: fresh reads, atomic replacement and one-use compare-and-swap; stale cache cannot be authoritative.
        $value=$wpdb->get_var($wpdb->prepare('SELECT hashes_json FROM %i WHERE user_id=%d',self::table(),$user));
        if ($wpdb->last_error !== '') { throw new \RuntimeException('Recovery lookup failed'); }
        return is_string($value) ? $value : null;
    }

    private static function hashes(?string $json): array
    {
        if ($json===null) { return []; }
        $hashes=json_decode($json,true,8,JSON_THROW_ON_ERROR);
        if (!is_array($hashes) || !array_is_list($hashes) || count($hashes)>10) { throw new \RuntimeException('Invalid recovery record'); }
        foreach ($hashes as $hash) {
            if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D',$hash)) { throw new \RuntimeException('Invalid recovery digest'); }
        }
        return $hashes;
    }

    public static function fingerprint(int $user): string
    {
        $value=self::read($user);
        if ($value===null) { throw new \RuntimeException('No recovery batch'); }
        return hash('sha256',$value);
    }

    public static function remaining(int $user): int { return count(self::hashes(self::read($user))); }

    /** Authorized callers only. Atomically replace the entire code set; return plaintext once. */
    public static function generate(int $user): array
    {
        self::install();
        global $wpdb;
        $codes=[]; $hashes=[];
        for ($i=0;$i<10;++$i) {
            $raw=bin2hex(random_bytes(16));
            $codes[]=implode('-',str_split($raw,8));
            $hashes[]=self::digest($user,$raw);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom recovery/audit tables: fresh reads, atomic replacement and one-use compare-and-swap; stale cache cannot be authoritative.
        $result=$wpdb->replace(self::table(),['user_id'=>$user,'hashes_json'=>json_encode($hashes,JSON_THROW_ON_ERROR)],['%d','%s']);
        if (!in_array($result,[1,2],true)) { throw new \RuntimeException('Recovery write failed'); }
        return $codes;
    }

    /** A single compare-and-swap wins. Never retry a failed CAS with stale input. */
    public static function consume(int $user,string $code): bool
    {
        if (!preg_match('/^[a-fA-F0-9]{8}(?:-[a-fA-F0-9]{8}){3}$/D',$code)
            && !preg_match('/^[a-fA-F0-9]{32}$/D',$code)) { return false; }
        $old=self::read($user);
        $hashes=self::hashes($old);
        $digest=self::digest($user,strtolower(str_replace('-','',$code)));
        $next=[]; $found=false;
        foreach ($hashes as $hash) {
            if (hash_equals($hash,$digest)) { $found=true; } else { $next[]=$hash; }
        }
        if (!$found) { return false; }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom recovery/audit tables: fresh reads, atomic replacement and one-use compare-and-swap; stale cache cannot be authoritative.
        return $wpdb->query($wpdb->prepare(
            'UPDATE %i SET hashes_json=%s WHERE user_id=%d AND BINARY hashes_json=BINARY %s',
            self::table(),json_encode($next,JSON_THROW_ON_ERROR),$user,$old
        ))===1;
    }

    /** Best-effort local audit; no IP, password, cookie, credential, code or arbitrary text. */
    public static function log(int $user,string $event): void
    {
        if (!self::ready() || $user<1 || !in_array($event,self::EVENTS,true)) { return; }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom recovery/audit tables: fresh reads, atomic replacement and one-use compare-and-swap; stale cache cannot be authoritative.
        $wpdb->insert(self::auditTable(),['user_id'=>$user,'event'=>$event,'occurred_at'=>time()],['%d','%s','%d']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom recovery/audit tables: fresh reads, atomic replacement and one-use compare-and-swap; stale cache cannot be authoritative.
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE occurred_at<%d LIMIT 1000',self::auditTable(),time()-30*DAY_IN_SECONDS));
    }

    public static function render(\WP_User $user): void
    {
        if (!Profile::enabled() || $user->ID!==get_current_user_id() || !Policy::target($user)
            || Policy::method($user,wp_get_session_token())!=='passkey') { return; }
        try { $count=self::remaining($user->ID); } catch (\Throwable $e) { return; }
        echo '<div class="aypk-card"><h3>'.esc_html__('Backup codes','ay-passkeys').'</h3>';
        /* translators: %d: Number of unused backup codes. */
        echo '<p id="aypk-recovery-count" role="status" data-count="'.esc_attr((string)$count).'">'.esc_html(sprintf(__('Unused codes: %d','ay-passkeys'),$count)).'</p>';
        echo '<p>'.esc_html__('Generate ten new one-time codes. Previous codes become invalid. Save the new codes offline; they are shown only once.','ay-passkeys').'</p>';
        echo '<div id="aypk-recovery" data-nonce="'.esc_attr(wp_create_nonce('aypk_recovery')).'">';
        echo '<p><label for="aypk-recovery-password">'.esc_html__('Confirm current password','ay-passkeys').'</label> ';
        echo '<input id="aypk-recovery-password" type="password" autocomplete="current-password" maxlength="4096" /></p>';
        echo '<button type="button" class="button" id="aypk-generate-codes">'.esc_html__('Generate recovery codes','ay-passkeys').'</button>';
        echo '<p id="aypk-recovery-status" role="status" aria-live="polite"></p><div id="aypk-recovery-output" hidden><pre id="aypk-recovery-codes" class="aypk-code-list" hidden></pre>';
        echo '<p><button type="button" class="button" id="aypk-recovery-copy">'.esc_html__('Copy backup codes','ay-passkeys').'</button> <button type="button" class="button" id="aypk-recovery-download">'.esc_html__('Download backup codes','ay-passkeys').'</button></p></div></div></div>';
    }

    public static function enqueue(string $hook): void
    {
        if ($hook!=='profile.php' || !Profile::enabled()) { return; }
        $user=wp_get_current_user();
        if (!Policy::target($user) || Policy::method($user,wp_get_session_token())!=='passkey') { return; }
        wp_enqueue_script('aypk-recovery',plugins_url('assets/recovery.js',dirname(__DIR__).'/ay-passkeys.php'),['aypk-stepup','aypk-backup-tools'],'0.7.4',true);
        wp_localize_script('aypk-recovery','aypkRecovery',[
            'url'=>admin_url('admin-ajax.php'),
            'confirm'=>__('Replace all existing recovery codes?','ay-passkeys'),
            'success'=>__('Save these codes now. They will not be shown again.','ay-passkeys'),
            /* translators: %d: Number of unused backup codes. */
            'count'=>__('Unused codes: %d','ay-passkeys'),
            'failed'=>__('Unable to generate recovery codes.','ay-passkeys'),
        ]);
    }

    public static function generateAjax(): void
    {
        nocache_headers();
        if (!check_ajax_referer('aypk_recovery','nonce',false)) { wp_send_json_error(null,400); return; }
        $result=self::generateCore(wp_unslash($_POST),false);
        if (is_wp_error($result)) { wp_send_json_error(['message'=>$result->get_error_message()],400); return; }
        wp_send_json_success($result);
    }

    public static function generateCore(array $fields,bool $frontend): array|\WP_Error
    {
        try {
            $user=wp_get_current_user();
            $password=$fields['password']??null;
            $origin=Environment::origin(site_url());
            if (!Profile::enabled() || !Policy::target($user) || !is_ssl() || $origin===null
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact comparison rejects unexpected header bytes; do not normalize an Origin.
                || $origin!==Environment::origin(admin_url()) || wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')!=='POST'
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact comparison rejects unexpected header bytes; do not normalize an Origin.
                || wp_unslash($_SERVER['HTTP_ORIGIN'] ?? '')!==$origin || ($frontend ? !Frontend::authenticated() : !check_ajax_referer('aypk_recovery','nonce',false))
                || Policy::method($user,wp_get_session_token())!=='passkey'
                || !is_string($password) || strlen($password)>16384) { throw new \RuntimeException('Unauthorized'); }
            if (!Throttle::confirm($user,$password)) { throw new \RuntimeException('Password confirmation failed'); }
            unset($password);
            StepUp::verify('recovery_rotate',[],$fields,$frontend);
            $codes=self::generate($user->ID);
            self::log($user->ID,'codes_generated');
        } catch (\Throwable $e) {
            return new \WP_Error('aypk_recovery_failed',__('Unable to generate recovery codes.','ay-passkeys'),['status'=>400]);
        }
        return ['codes'=>$codes];
    }

    private static function eventLabel(string $event): string
    {
        return match($event) {
            'codes_generated'=>__('Backup codes generated','ay-passkeys'),
            'cli_codes_generated'=>__('Backup codes generated via WP-CLI','ay-passkeys'),
            'passkey_login'=>__('Passkey sign-in','ay-passkeys'),
            'login_rejected'=>__('Sign-in rejected','ay-passkeys'),
            'recovery_login'=>__('Backup code sign-in','ay-passkeys'),
            'recovery_rejected'=>__('Backup code rejected','ay-passkeys'),
            'replacement_enrolled'=>__('Replacement passkey registered','ay-passkeys'),
            'credential_added'=>__('Passkey registered','ay-passkeys'),
            'credential_renamed'=>__('Passkey renamed','ay-passkeys'),
            'credential_removed'=>__('Passkey removed','ay-passkeys'),
            'personal_enabled'=>__('Personal protection activated','ay-passkeys'),
            'personal_disabled'=>__('Personal protection deactivated','ay-passkeys'),
            default=>$event,
        };
    }

    public static function renderAudit(): void
    {
        if (!Policy::enabled() || !current_user_can('manage_options') || !self::ready()) { return; }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom recovery/audit tables: fresh reads, atomic replacement and one-use compare-and-swap; stale cache cannot be authoritative.
        $rows=$wpdb->get_results($wpdb->prepare('SELECT user_id,event,occurred_at FROM %i WHERE occurred_at >= %d ORDER BY id DESC LIMIT 100',self::auditTable(),time()-30*DAY_IN_SECONDS),ARRAY_A);
        echo '<h2>'.esc_html__('Security events','ay-passkeys').'</h2>';
        echo '<p>'.esc_html__('Latest 100 recorded events within 30 days. Best-effort log; not a tamper-proof audit trail.','ay-passkeys').'</p>';
        echo '<table class="widefat striped"><thead><tr><th>'.esc_html__('Date','ay-passkeys').'</th><th>'.esc_html__('User ID','ay-passkeys').'</th><th>'.esc_html__('Event','ay-passkeys').'</th></tr></thead><tbody>';
        foreach (is_array($rows)?$rows:[] as $row) {
            echo '<tr><td>'.esc_html(wp_date(get_option('date_format').' '.get_option('time_format'),(int)$row['occurred_at'])).'</td><td>'.esc_html((string)$row['user_id']).'</td><td>'.esc_html(self::eventLabel((string)$row['event'])).'</td></tr>';
        }
        echo '</tbody></table>';
    }

    /** Local server administrator only; no web bypass and password is still required at login. */
    public static function cli(array $args,array $assoc): void
    {
        if (PHP_SAPI!=='cli' || !defined('WP_CLI') || !WP_CLI || !Profile::enabled() || count($args)!==1
            || !ctype_digit($args[0]) || (int)$args[0]<1) { \WP_CLI::error('Usage: wp ay-passkeys recovery <user-id>'); }
        $user=get_user_by('id',(int)$args[0]);
        if (!$user instanceof \WP_User) { \WP_CLI::error('User must exist.'); }
        \WP_CLI::confirm('Replace all recovery codes for this account?',$assoc);
        try {
            global $wpdb;
            $store=new Storage($wpdb);
            if ((int)get_option('aypk_dev_schema',0)!==Storage::VERSION) {
                if (!$store->install()) { throw new \RuntimeException('Storage unavailable'); }
                update_option('aypk_dev_schema',Storage::VERSION,false);
            }
            $codes=self::generate($user->ID);
            self::log($user->ID,'cli_codes_generated');
        } catch (\Throwable $e) { \WP_CLI::error('Recovery generation failed.'); return; }
        foreach ($codes as $code) { \WP_CLI::line($code); }
        \WP_CLI::success('Save securely. Password is still required. Old codes were replaced.');
    }
}
