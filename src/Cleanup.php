<?php
declare(strict_types=1);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- The full vendor/product namespace AY\Passkeys is specific to this plugin and is retained for existing PHP SDK integrations.
namespace AY\Passkeys;

final class Cleanup
{
    public const HOOK='aypk_dev_cleanup';
    private static function tables(): array
    {
        global $wpdb;
        $map=['aypk_dev_schema'=>['aypk_challenges','aypk_credentials'],
            'aypk_dev_recovery_schema'=>['aypk_recovery','aypk_audit'],
            'aypk_dev_limits_schema'=>['aypk_limits'],
            'aypk_dev_stepup_limits_schema'=>['aypk_stepup_limits'],
            'aypk_dev_login_limits_schema'=>['aypk_login_limits']];
        $tables=[];
        foreach($map as $option=>$suffixes) {
            if ((int)get_option($option,0)===1) {
                foreach($suffixes as $suffix) { $tables[$suffix]=$wpdb->prefix.$suffix; }
            }
        }
        return $tables;
    }

    public static function schedule(): void
    {
        if (Policy::enabled()&&!wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time()+HOUR_IN_SECONDS,'hourly',self::HOOK);
        }
    }

    public static function unschedule(): void { wp_clear_scheduled_hook(self::HOOK); }

    public static function deleted(int $id): void
    {
        if (is_multisite()||$id<1) { return; }
        global $wpdb;
        foreach(self::tables() as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded deletion from private security tables, including orphan detection; no cached state.
            $wpdb->delete($table,['user_id'=>$id],['%d']);
        }
    }

    public static function run(): void
    {
        if (!Policy::enabled()) { return; }
        global $wpdb;
        foreach(self::tables() as $suffix=>$table) {
            // Single-table delete supports LIMIT; NOT EXISTS avoids deleting any existing user's data.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded deletion from private security tables, including orphan detection; no cached state.
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE NOT EXISTS (SELECT 1 FROM %i AS u WHERE u.ID=%i.user_id) LIMIT 1000',$table,$wpdb->users,$table));
            if ($suffix==='aypk_challenges'||str_ends_with($suffix,'limits')) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded deletion from private security tables, including orphan detection; no cached state.
                $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE expires_at<=%d LIMIT 1000',$table,time()));
            } elseif ($suffix==='aypk_audit') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded deletion from private security tables, including orphan detection; no cached state.
                $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE occurred_at<%d LIMIT 1000',$table,time()-30*DAY_IN_SECONDS));
            }
        }
    }
}
