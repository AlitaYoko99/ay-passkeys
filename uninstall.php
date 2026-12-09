<?php
/**
 * Permanently remove AY Passkeys data on explicit WordPress plugin deletion.
 * Deactivation and ZIP replacement never call this file.
 */
defined('WP_UNINSTALL_PLUGIN') || exit;

// The plugin supports single-site only. Do not erase shared user metadata
// on a network, including a site converted to multisite after enrollment.
if (is_multisite()) {
    return;
}

global $wpdb;
$aypk_policy=get_option('aypk_dev_policy',[]);
$aypk_roles=is_array($aypk_policy)&&is_array($aypk_policy['roles']??null)
    ? array_values(array_filter($aypk_policy['roles'],'is_string')) : [];

// Invalidate sessions of accounts with personal protection/epoch or mandatory
// role protection before removing policy. Leave unrelated accounts alone.
// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One-time explicit uninstall: identify affected accounts by plugin metadata in bounded batches without revoking unrelated users' sessions.
$aypk_queries=[['meta_query'=>['relation'=>'OR',
    ['key'=>'aypk_personal_protection','compare'=>'EXISTS'],
    ['key'=>'aypk_dev_role_epoch','compare'=>'EXISTS'],
]]];
if ($aypk_roles) {
    $aypk_queries[]=['role__in'=>$aypk_roles];
}
foreach ($aypk_queries as $aypk_query) {
    $aypk_offset=0;
    do {
        $aypk_ids=get_users(array_merge($aypk_query,[
            'fields'=>'ID','number'=>100,'offset'=>$aypk_offset,'orderby'=>'ID','order'=>'ASC',
        ]));
        foreach ($aypk_ids as $aypk_id) {
            WP_Session_Tokens::get_instance((int)$aypk_id)->destroy_all();
        }
        $aypk_offset+=count($aypk_ids);
    } while (count($aypk_ids)===100);
}
wp_clear_scheduled_hook('aypk_dev_cleanup');

// Exact allowlist, never a wildcard/prefix search. IF EXISTS permits retries
// after interrupted cleanup and uninstall of a never-configured installation.
foreach (['aypk_challenges','aypk_credentials','aypk_recovery','aypk_audit',
          'aypk_limits','aypk_stepup_limits','aypk_login_limits'] as $aypk_suffix) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Explicit uninstall of one plugin-owned table; no generic WordPress API or cache can drop it.
    if ($wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i',$wpdb->prefix.$aypk_suffix))===false) {
        wp_die(esc_html__('AY Passkeys database cleanup failed. Check database permissions before retrying.','ay-passkeys'));
    }
}
foreach (['aypk_personal_protection','aypk_dev_role_epoch'] as $aypk_key) {
    delete_metadata('user',0,$aypk_key,'',true);
}
foreach (['aypk_dev_schema','aypk_dev_recovery_schema','aypk_dev_limits_schema',
          'aypk_dev_stepup_limits_schema','aypk_dev_login_limits_schema',
          'aypk_dev_policy','aypk_dev_handle_secret'] as $aypk_option) {
    delete_option($aypk_option);
}
