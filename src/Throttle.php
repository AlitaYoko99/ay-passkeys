<?php
declare(strict_types=1);
namespace AY\Passkeys;

/** Database-backed fixed windows; reserve a slot before expensive password verification. */
final class Throttle
{
    private static function table(): string { global $wpdb; return $wpdb->prefix.'aypk_limits'; }

    private static function install(): void
    {
        if ((int)get_option('aypk_dev_limits_schema',0)===1) { return; }
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $table=self::table();
        $charset=$wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            user_id bigint(20) unsigned NOT NULL,
            attempts int unsigned NOT NULL,
            expires_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (user_id)
        ) ENGINE=InnoDB $charset;");
        $keys=$wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name=%s',$table,'PRIMARY'),ARRAY_A);
        $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));
        if (!is_array($keys) || count($keys)!==1 || ($keys[0]['Column_name']??'')!=='user_id'
            || strcasecmp((string)$engine,'InnoDB')!==0) { throw new \RuntimeException('Rate-limit storage unavailable'); }
        if (!update_option('aypk_dev_limits_schema',1,false) && (int)get_option('aypk_dev_limits_schema',0)!==1) {
            throw new \RuntimeException('Rate-limit schema state unavailable');
        }
    }

    public static function reserve(int $user): bool
    {
        if ($user<1) { return false; }
        self::install();
        global $wpdb;
        $table=self::table();
        // INSERT with a no-op duplicate branch avoids suppressing unrelated database errors.
        $result=$wpdb->query($wpdb->prepare(
            'INSERT INTO %i (user_id,attempts,expires_at) VALUES (%d,0,0) ON DUPLICATE KEY UPDATE user_id=user_id',$table,$user));
        if ($result===false) { return false; }
        // The predicate and increment execute under the same InnoDB row lock.
        // Assignment order is significant: calculate attempts before changing expiry.
        return $wpdb->query($wpdb->prepare(
            'UPDATE %i SET attempts=IF(expires_at<=UNIX_TIMESTAMP(),1,attempts+1), expires_at=IF(expires_at<=UNIX_TIMESTAMP(),UNIX_TIMESTAMP()+300,expires_at) WHERE user_id=%d AND (expires_at<=UNIX_TIMESTAMP() OR attempts<5)',
            $table,$user
        ))===1;
    }

    public static function confirm(\WP_User $user,string $password): bool
    {
        return self::reserve($user->ID) && strlen($password)<=4096
            && wp_check_password($password,$user->user_pass,$user->ID);
    }
}
