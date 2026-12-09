<?php
declare(strict_types=1);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

/** Database-backed fixed windows; reserve a slot before expensive password verification. */
final class Throttle
{
    private const BUDGETS=['password'=>5,'stepup'=>5,'login'=>20];

    private static function table(string $kind): string
    {
        if (!isset(self::BUDGETS[$kind])) { throw new \InvalidArgumentException('Unknown budget'); }
        global $wpdb;
        return $wpdb->prefix.(['password'=>'aypk_limits','stepup'=>'aypk_stepup_limits','login'=>'aypk_login_limits'][$kind]);
    }

    private static function schema(string $kind): string
    {
        return $kind==='password'?'aypk_dev_limits_schema':'aypk_dev_'.$kind.'_limits_schema';
    }

    private static function install(string $kind): void
    {
        if ((int)get_option(self::schema($kind),0)===1) { return; }
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $table=self::table($kind);
        $charset=$wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            user_id bigint(20) unsigned NOT NULL,
            attempts int unsigned NOT NULL,
            expires_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (user_id)
        ) ENGINE=InnoDB $charset;");
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic InnoDB rate-limit accounting and schema verification require uncached database operations.
        $keys=$wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name=%s',$table,'PRIMARY'),ARRAY_A);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic InnoDB rate-limit accounting and schema verification require uncached database operations.
        $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));
        if (!is_array($keys) || count($keys)!==1 || ($keys[0]['Column_name']??'')!=='user_id'
            || strcasecmp((string)$engine,'InnoDB')!==0) { throw new \RuntimeException('Rate-limit storage unavailable'); }
        if (!update_option(self::schema($kind),1,false) && (int)get_option(self::schema($kind),0)!==1) {
            throw new \RuntimeException('Rate-limit schema state unavailable');
        }
    }

    public static function reserve(int $user,string $kind='password'): bool
    {
        if ($user<1) { return false; }
        self::install($kind);
        global $wpdb;
        $table=self::table($kind);
        // INSERT with a no-op duplicate branch avoids suppressing unrelated database errors.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic InnoDB rate-limit accounting and schema verification require uncached database operations.
        $result=$wpdb->query($wpdb->prepare(
            'INSERT INTO %i (user_id,attempts,expires_at) VALUES (%d,0,0) ON DUPLICATE KEY UPDATE user_id=user_id',$table,$user));
        if ($result===false) { return false; }
        // The predicate and increment execute under the same InnoDB row lock.
        // Assignment order is significant: calculate attempts before changing expiry.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic InnoDB rate-limit accounting and schema verification require uncached database operations.
        return $wpdb->query($wpdb->prepare(
            'UPDATE %i SET attempts=IF(expires_at<=UNIX_TIMESTAMP(),1,attempts+1), expires_at=IF(expires_at<=UNIX_TIMESTAMP(),UNIX_TIMESTAMP()+300,expires_at) WHERE user_id=%d AND (expires_at<=UNIX_TIMESTAMP() OR attempts<%d)',
            $table,$user,self::BUDGETS[$kind]
        ))===1;
    }

    /** Core password validation calls this before hashing. No limits on unselected users. */
    public static function beforePassword($user,string $password)
    {
        if (!$user instanceof \WP_User || !Policy::target($user)) { return $user; }
        try {
            if (self::reserve($user->ID,'login')) { return $user; }
        } catch (\Throwable $e) { /* fail closed */ }
        return new \WP_Error('aypk_login_throttled',__('Unable to sign in. Try again later.','ay-passkeys'));
    }

    public static function confirm(\WP_User $user,string $password): bool
    {
        return self::reserve($user->ID) && strlen($password)<=4096
            && wp_check_password($password,$user->user_pass,$user->ID);
    }
}
