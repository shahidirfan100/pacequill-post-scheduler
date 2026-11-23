<?php

// uninstall file for PaceQuill Post Scheduler

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_clear_scheduled_hook( 'pacequill_auto_post_hook' );
delete_option( 'pacequill_migration_complete' );
delete_option( 'pacequill_migration_notice_pending' );
delete_option( 'pacequill_migration_error' );
delete_option( 'pacequill_migration_lock' );
delete_option( 'pacequill_migration_next' );
delete_option( 'pacequill_recycle_new' );

        delete_option('pacequill_enabled');
        delete_option('pacequill_next');
        delete_option('pacequill_next_time');
        delete_option('pacequill_start_delay');
        delete_option('pacequill_delay_time');
        delete_option('pacequill_cats');
        delete_option('pacequill_authors');
        delete_option('pacequill_keyword_search');
        delete_option('pacequill_drafts');
        delete_option('pacequill_pending');
        delete_option('pacequill_publish');
        delete_option('pacequill_random');
        delete_option('pacequill_recycle');
        delete_option('pacequill_recycle_min');
        delete_option('pacequill_recycle_min_time');
        delete_option('pacequill_recycle_onthisday');
        delete_option('pacequill_batch');
        delete_option('pacequill_logfile');	// deprecated
        delete_option('pacequill_post_types');
        delete_option('pacequill_days');	// deprecated
        delete_option('pacequill_hours');	// deprecated
        delete_option('pacequill_hours_mon');
        delete_option('pacequill_hours_tue');
        delete_option('pacequill_hours_wed');
        delete_option('pacequill_hours_thu');
        delete_option('pacequill_hours_fri');
        delete_option('pacequill_hours_sat');
        delete_option('pacequill_hours_sun');
        delete_option('pacequill_debug');
        delete_option('pacequill_excludes');
        delete_option('pacequill_max_per_day');
        delete_option('pacequill_num_day');
        delete_option('pacequill_restart');
        delete_option('pacequill_updating');
        delete_option('pacequill_db_version');
        delete_option('pacequill_max_log');

        // Drop custom DB table.
        global $wpdb;
        $pacequill_table_name = esc_sql( $wpdb->prefix . 'pacequill_log' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query( "DROP TABLE IF EXISTS {$pacequill_table_name}" );
?>
