<?php
/** Recoverable legacy data import. @package PaceQuillPostScheduler */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function pacequill_legacy_option_suffixes() {
    return array('enabled','next','next_time','start_delay','delay_time','cats','authors','keyword_search','drafts','pending','publish','random','recycle','recycle_new','recycle_min','recycle_min_time','recycle_onthisday','batch','post_types','hours_mon','hours_tue','hours_wed','hours_thu','hours_fri','hours_sat','hours_sun','debug','excludes','max_per_day','num_day','restart','max_log');
}

/** Find predecessors by headers, including renamed installation folders. */
function pacequill_active_legacy_plugins() {
    $active = (array) get_option('active_plugins', array());
    if ( is_multisite() ) {
        $active = array_unique(array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', array()))));
    }
    $legacy = array();
    foreach ( $active as $file ) {
        if ( plugin_basename(dirname(__DIR__) . '/pacequill-post-scheduler.php') === $file || 0 !== validate_file($file) ) { continue; }
        $path = WP_PLUGIN_DIR . '/' . $file;
        if ( ! is_file($path) ) { continue; }
        $data = get_file_data($path, array('Name' => 'Plugin Name'));
        if ( in_array($data['Name'], array('Auto Post Scheduler','Steady Post Scheduler'), true) ) { $legacy[] = $file; }
    }
    return $legacy;
}

function pacequill_migration_table_exists( $table ) {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return $table === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
}

function pacequill_migration_ready() {
    return (bool) get_option('pacequill_migration_complete') && ! get_option('pacequill_migration_error') && ! get_option('pacequill_migration_lock');
}

/** Remove loaded predecessor callbacks without changing their saved options. */
function pacequill_remove_legacy_callbacks() {
    foreach ( array('aps_', 'sps_') as $prefix ) {
        remove_action($prefix . 'auto_post_hook', $prefix . 'auto_post');
        remove_action('wp_head', $prefix . 'heartbeat');
        remove_action('publish_post', $prefix . 'check_for_restart', 10);
        remove_action('plugins_loaded', $prefix . 'plugin_init');
        remove_action('admin_init', $prefix . 'admin_init');
        remove_action('admin_menu', $prefix . 'add_options');
        remove_filter('cron_schedules', $prefix . 'set_next_schedule', 99);
    }
    remove_action('plugins_loaded', 'sps_maybe_migrate', -10);
    remove_action('admin_notices', 'sps_migration_notice');
    remove_action('activated_plugin', 'sps_after_plugin_activation');
}

function pacequill_retire_legacy_plugins( $legacy ) {
    if ( ! empty($legacy) ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        deactivate_plugins($legacy, true, false);
        foreach ( $legacy as $file ) { if ( is_plugin_active($file) ) { return false; } }
    }
    pacequill_remove_legacy_callbacks();
    $auto = wp_clear_scheduled_hook('aps_auto_post_hook');
    $steady = wp_clear_scheduled_hook('sps_auto_post_hook');
    return false !== $auto && false !== $steady;
}

/** Merge bounded batches; the unique key makes interrupted imports repeatable. */
function pacequill_import_log( $source ) {
    global $wpdb;
    $source_sql = esc_sql($source);
    $target_sql = esc_sql($wpdb->prefix . 'pacequill_log');
    $last_id = 0;
    do {
        // Identifiers use only the trusted WordPress table prefix and fixed suffixes.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, date, msg, level FROM {$source_sql} WHERE id > %d ORDER BY id LIMIT 100", $last_id), ARRAY_A);
        if ( ! is_array($rows) || $wpdb->last_error ) { return false; }
        foreach ( $rows as $row ) {
            // Steady copied Auto rows with original IDs. Coalesce only exact copies;
            // preserve different content with the same ID and repeated entries with new IDs.
            $key = hash('sha256', serialize(array_map('strval', array($row['id'], $row['date'], $row['msg'], $row['level']))));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $copied = $wpdb->get_row($wpdb->prepare("SELECT date, msg, level FROM {$target_sql} WHERE migration_key = %s", $key), ARRAY_A);
            if ( $wpdb->last_error ) { return false; }
            $entry = array('date'=>$row['date'], 'msg'=>$row['msg'], 'level'=>$row['level']);
            if ( null === $copied ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
                if ( false === $wpdb->insert($wpdb->prefix . 'pacequill_log', array_merge($entry, array('migration_key'=>$key)), array('%s','%s','%d','%s')) ) { return false; }
            } elseif ( array_map('strval', $copied) !== array_map('strval', $entry) ) { return false; }
            $last_id = (int) $row['id'];
        }
    } while ( 100 === count($rows) );
    return true;
}

/** Prefer Steady values, fill missing Auto values, and preserve existing PaceQuill values. */
function pacequill_maybe_migrate() {
    global $wpdb;
    $legacy = pacequill_active_legacy_plugins();
    if ( is_multisite() ) {
        $network = (array) get_site_option('active_sitewide_plugins', array());
        foreach ( $legacy as $file ) {
            if ( isset($network[$file]) ) {
                update_option('pacequill_migration_error', 'network', false);
                wp_clear_scheduled_hook('pacequill_auto_post_hook');
                return;
            }
        }
    }
    pacequill_remove_legacy_callbacks();
    $lock = (int) get_option('pacequill_migration_lock', 0);
    if ( $lock && $lock < time() - 300 ) { delete_option('pacequill_migration_lock'); }
    if ( get_option('pacequill_migration_complete') ) {
        if ( ! pacequill_retire_legacy_plugins($legacy) ) { update_option('pacequill_migration_error', 'deactivation', false); return; }
        delete_option('pacequill_migration_error');
        return;
    }
    if ( ! add_option('pacequill_migration_lock', time(), '', false) ) { return; }
    try {
        $next = get_option('pacequill_migration_next', false);
        if ( false === $next ) {
            $next = wp_next_scheduled('sps_auto_post_hook');
            if ( false === $next ) { $next = get_option('sps_migration_next', false); }
            if ( false === $next ) { $next = wp_next_scheduled('aps_auto_post_hook'); }
            if ( false !== $next && ! add_option('pacequill_migration_next', $next, '', false) ) { update_option('pacequill_migration_error', 'database', false); return; }
        }
        if ( ! pacequill_retire_legacy_plugins($legacy) ) { update_option('pacequill_migration_error', 'deactivation', false); return; }
        pacequill_db_install();
        if ( ! pacequill_migration_table_exists($wpdb->prefix . 'pacequill_log') ) { update_option('pacequill_migration_error', 'database', false); return; }
        $importing = false;
        foreach ( array('sps_', 'aps_') as $prefix ) {
            foreach ( pacequill_legacy_option_suffixes() as $suffix ) {
                $missing = new stdClass();
                $value = get_option($prefix . $suffix, $missing);
                if ( $missing !== $value ) {
                    $importing = true;
                    $key = 'pacequill_' . $suffix;
                    if ( $missing === get_option($key, $missing) && ! add_option($key, $value) ) { update_option('pacequill_migration_error', 'database', false); return; }
                }
            }
            $source = $wpdb->prefix . $prefix . 'log';
            $has_table = pacequill_migration_table_exists($source);
            if ( $wpdb->last_error ) { update_option('pacequill_migration_error', 'database', false); return; }
            if ( $has_table ) {
                $importing = true;
                if ( ! pacequill_import_log($source) ) { update_option('pacequill_migration_error', 'database', false); return; }
            }
        }
        pacequill_activation();
        if ( get_option('pacequill_enabled') && ! wp_next_scheduled('pacequill_auto_post_hook') ) {
            $due = false !== $next ? max(time() + 1, (int) $next) : time() + pacequill_check_interval();
            if ( ! pacequill_queue_check($due) ) { update_option('pacequill_migration_error', 'schedule', false); return; }
        }
        update_option('pacequill_migration_complete', $importing ? 'imported' : 'fresh', false);
        if ( ! get_option('pacequill_migration_complete') ) { update_option('pacequill_migration_error', 'database', false); return; }
        if ( $importing ) {
            add_option( 'pacequill_migration_notice_pending', '1', '', false );
        }
        delete_option('pacequill_migration_error');
        delete_option('pacequill_migration_next');
    } finally { delete_option('pacequill_migration_lock'); }
}

function pacequill_activate_with_migration() {
    pacequill_maybe_migrate();
    if ( pacequill_migration_ready() ) { pacequill_activation(); }
}
function pacequill_after_plugin_activation() { pacequill_maybe_migrate(); }

function pacequill_migration_notice() {
    if ( ! current_user_can('manage_options') ) { return; }
    $error = get_option('pacequill_migration_error');
    if ( $error ) {
        $message = 'network' === $error
            ? __('PaceQuill is paused because a previous scheduler is network active. Ask your network administrator to deactivate Auto Post Scheduler or Steady Post Scheduler, then reload this site to finish migration.', 'pacequill-post-scheduler')
            : __('PaceQuill is paused because migration could not finish. Your old settings and logs have not been deleted. Check the database and scheduled tasks, then reload to retry.', 'pacequill-post-scheduler');
        echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
        return;
    }
    if ( ! get_option('pacequill_migration_complete') || get_option('pacequill_migration_lock') ) {
        echo '<div class="notice notice-info"><p>' . esc_html__('PaceQuill migration is pending. Publishing is paused while another request finishes the import. Reload shortly to check its status.', 'pacequill-post-scheduler') . '</p></div>';
        return;
    }
    $screen = get_current_screen();
    // Only the request that consumes the pending notice can display it.
    if ( $screen && 'settings_page_pacequill-post-scheduler' === $screen->id
        && 'imported' === get_option( 'pacequill_migration_complete' )
        && delete_option( 'pacequill_migration_notice_pending' ) ) {
        echo '<div class="notice notice-success"><p>' . esc_html__('Migration complete. Settings and activity logs are now stored in PaceQuill. The previous schedulers are inactive. Review the enabled status below before removing the old plugins.', 'pacequill-post-scheduler') . '</p></div>';
    }
}
