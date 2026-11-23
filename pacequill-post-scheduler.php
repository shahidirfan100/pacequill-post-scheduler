<?php
/**
 * Plugin Name: PaceQuill Post Scheduler
 * Description: Publishes posts or recycles old posts at specified time intervals automatically.
 * Version: 1.0.4
 * Requires at least: 5.3
 * Requires PHP: 7.4
 * Author: Shahid Irfan
 * Author URI: https://profiles.wordpress.org/shahidirfan100/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: pacequill-post-scheduler
 **/

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define('PACEQUILL_VERSION', '1.0.4');
define('PACEQUILL_DB_VERSION', '1.0');

require_once __DIR__ . '/includes/migration.php';
require_once __DIR__ . '/includes/compatibility.php';
require_once __DIR__ . '/includes/schedule.php';
require_once __DIR__ . '/includes/publishing.php';

register_activation_hook( __FILE__, 'pacequill_activate_with_migration' );
add_action( 'plugins_loaded', 'pacequill_maybe_migrate', -100 );
add_action( 'admin_notices', 'pacequill_migration_notice' );
add_action( 'activated_plugin', 'pacequill_after_plugin_activation' );
register_deactivation_hook( __FILE__, 'pacequill_deactivation' );

add_action('admin_init', 'pacequill_admin_init' );
add_action('admin_menu', 'pacequill_add_options');
add_action('plugins_loaded', 'pacequill_plugin_init');
add_action('pacequill_auto_post_hook', 'pacequill_auto_post');

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

function pacequill_admin_init() {
	wp_register_style( 'pacequill_style', plugins_url('pacequill-post-scheduler.css', __FILE__), array(), PACEQUILL_VERSION );
	wp_register_script( 'pacequill_admin', plugins_url('pacequill-post-scheduler.js', __FILE__), array(), PACEQUILL_VERSION, true );
}

function pacequill_add_options() {
        if (function_exists('add_options_page')) {
                $page = add_options_page(__('PaceQuill Post Scheduler Options', 'pacequill-post-scheduler' ), __('PaceQuill Post Scheduler', 'pacequill-post-scheduler' ), 'manage_options', 'pacequill-post-scheduler', 'pacequill_options_page');
		add_action( 'admin_print_styles-' . $page, 'pacequill_options_styles' );
		add_action( 'admin_print_scripts-' . $page, 'pacequill_options_scripts' );
        }
}

function pacequill_plugin_init() {
	// check for plugin update which requires separate check for any db install/changes
	if ( get_option( 'pacequill_db_version' ) != PACEQUILL_DB_VERSION ) { // database has changed
		pacequill_db_install();
	}
}

function pacequill_db_install() {
	global $wpdb;

	include_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

	$charset_collate = '';  // Set default charset and collation
	if ( ! empty( $wpdb->charset ) ) {
		$charset_collate = "DEFAULT CHARACTER SET {$wpdb->charset}";
	}
	if ( ! empty( $wpdb->collate ) )  {
		$charset_collate .= " COLLATE {$wpdb->collate}";
	}

	$table_name = $wpdb->prefix . 'pacequill_log';
	$sql = "CREATE TABLE $table_name (
                        id int(11) unsigned NOT NULL AUTO_INCREMENT,
                        date datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
                        msg text NOT NULL,
                        level tinyint(2) unsigned NOT NULL,
                        migration_key varchar(64) DEFAULT NULL,
                        UNIQUE KEY id (id),
                        UNIQUE KEY migration_key (migration_key)
	) $charset_collate;";

	dbDelta( $sql );

	update_option( 'pacequill_db_version', PACEQUILL_DB_VERSION );

}

function pacequill_options_styles() {
	wp_enqueue_style('pacequill_style');
}

function pacequill_options_scripts() {
	wp_enqueue_script('pacequill_admin');
}

/** Add defaults only for missing keys, including when a saved value is false. */
function pacequill_add_default( $key, $value ) {
	$missing = new stdClass();
	if ( $missing === get_option( $key, $missing ) ) {
		add_option( $key, $value );
	}
}

function pacequill_activation() {
	pacequill_add_default('pacequill_enabled', FALSE);
	pacequill_add_default('pacequill_next', '24');
	pacequill_add_default('pacequill_next_time', 'hours' );
	pacequill_add_default('pacequill_start_delay', 0);
	pacequill_add_default('pacequill_delay_time', 'seconds' );
	pacequill_add_default('pacequill_cats', '');
	pacequill_add_default('pacequill_authors', '');
	pacequill_add_default('pacequill_keyword_search', '');
	pacequill_add_default('pacequill_drafts', FALSE);
	pacequill_add_default('pacequill_pending', TRUE);
	pacequill_add_default('pacequill_publish', FALSE);
	pacequill_add_default('pacequill_random', FALSE);
	pacequill_add_default('pacequill_recycle', FALSE);
	pacequill_add_default('pacequill_recycle_new', FALSE);
	pacequill_add_default('pacequill_recycle_min', '7');
	pacequill_add_default('pacequill_recycle_min_time', 'days' );
	pacequill_add_default('pacequill_recycle_onthisday', FALSE);
	pacequill_add_default('pacequill_batch', 1);
	pacequill_add_default('pacequill_post_types', 'post');
	pacequill_add_default('pacequill_hours_mon', '');
	pacequill_add_default('pacequill_hours_tue', '');
	pacequill_add_default('pacequill_hours_wed', '');
	pacequill_add_default('pacequill_hours_thu', '');
	pacequill_add_default('pacequill_hours_fri', '');
	pacequill_add_default('pacequill_hours_sat', '');
	pacequill_add_default('pacequill_hours_sun', '');
	pacequill_add_default('pacequill_debug', false);
	pacequill_add_default('pacequill_excludes', '');
	pacequill_add_default('pacequill_max_per_day', '0');
	pacequill_add_default('pacequill_num_day', '0,0');
	pacequill_add_default('pacequill_restart', FALSE);
	pacequill_add_default('pacequill_db_version', "0.0" );
}

function pacequill_deactivation() {
        wp_clear_scheduled_hook('pacequill_auto_post_hook');
        update_option('pacequill_enabled', FALSE);
}


///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

/**
 * Get and sanitize a scalar value submitted from the options form.
 *
 * @param string $key     Form field name.
 * @param string $default Default value when the field is not submitted.
 * @return string
 */
function pacequill_get_post_text( $key, $default = '' ) {
	// The caller verifies the options-page nonce before invoking this helper.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	if ( ! isset( $_POST[ $key ] ) || is_array( $_POST[ $key ] ) ) {
		return $default;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	return sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
}

/**
 * Get a value restricted to a known list of choices.
 *
 * @param string $key     Form field name.
 * @param array  $allowed Allowed values.
 * @param string $default Default value.
 * @return string
 */
function pacequill_get_post_choice( $key, $allowed, $default ) {
	$value = pacequill_get_post_text( $key, $default );

	return in_array( $value, $allowed, true ) ? $value : $default;
}

/**
 * Get a non-negative integer submitted from the options form.
 *
 * @param string $key     Form field name.
 * @param int    $default Default value.
 * @return int
 */
function pacequill_get_post_int( $key, $default = 0 ) {
	$value = pacequill_get_post_text( $key, (string) $default );

	return '' === $value ? $default : absint( $value );
}

/**
 * Sanitize a schedule value while retaining the supported "2-4" range format.
 *
 * @param string $key     Form field name.
 * @param string $default Default value.
 * @return string
 */
function pacequill_get_post_schedule_value( $key, $default ) {
	$value = pacequill_get_post_text( $key, $default );
	if ( ! preg_match( '/^([0-9]+)(?:\s*-\s*([0-9]+))?$/D', $value, $matches ) || (int) $matches[1] < 1 || ( isset( $matches[2] ) && (int) $matches[2] < 1 ) ) {
		return $default;
	}

	return isset( $matches[2] ) ? $matches[1] . '-' . $matches[2] : $matches[1];
}

/**
 * Get a comma-separated list of IDs from either a multi-select or text field.
 *
 * @param string $key Form field name.
 * @return string
 */
function pacequill_get_post_ids( $key ) {
	// The caller verifies the options-page nonce before invoking this helper.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	if ( ! isset( $_POST[ $key ] ) ) {
		return '';
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$values = wp_unslash( $_POST[ $key ] );
	$values = is_array( $values ) ? $values : preg_split( '/\s*,\s*/', $values );
	$values = array_filter( (array) $values, 'is_scalar' );
	$values = array_filter( array_map( 'absint', (array) $values ) );

	return implode( ',', array_unique( $values ) );
}

/**
 * Get a comma-separated list of sanitized post type keys.
 *
 * @param string $key Form field name.
 * @return string
 */
function pacequill_get_post_type_keys( $key ) {
	// The caller verifies the options-page nonce before invoking this helper.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	if ( ! isset( $_POST[ $key ] ) ) {
		return 'post';
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$values = wp_unslash( $_POST[ $key ] );
	$values = is_array( $values ) ? $values : array( $values );
	$values = array_filter( $values, 'is_scalar' );
	$values = array_filter( array_map( 'sanitize_key', $values ) );

	return empty( $values ) ? 'post' : implode( ',', array_unique( $values ) );
}

function pacequill_render_schedule_status() {
	$now       = time();
	$next      = wp_next_scheduled( 'pacequill_auto_post_hook' );
	$timezone  = wp_timezone_string();
	$published = number_format_i18n( pacequill_daily_count( $now ) );
	$limit     = max( 0, (int) get_option( 'pacequill_max_per_day', 0 ) );

	/* translators: %s: number of posts published or recycled today. */
	$daily = sprintf( __( 'Published or recycled today: %s (no daily limit).', 'pacequill-post-scheduler' ), $published );
	if ( $limit ) {
		/* translators: %1$s: today's count. %2$s: the daily limit. */
		$daily = sprintf( __( 'Published or recycled today: %1$s of %2$s.', 'pacequill-post-scheduler' ), $published, number_format_i18n( $limit ) );
	}
	?>
	<div class="pacequill-schedule"><?php esc_html_e( 'Current site time:', 'pacequill-post-scheduler' ); ?></div>
	<span class="pacequill-time"><?php echo esc_html( wp_date( 'Y-m-d H:i:s', $now ) . ' ' . $timezone ); ?></span>
	<?php if ( $next ) { ?>
		<br />
		<div class="pacequill-schedule"><?php esc_html_e( 'Next auto post check:', 'pacequill-post-scheduler' ); ?></div>
		<span class="pacequill-time"><?php echo esc_html( wp_date( 'Y-m-d H:i:s', $next ) . ' ' . $timezone ); ?></span>
	<?php } ?>
	<p class="pacequill-schedule-detail"><?php echo esc_html( $daily ); ?></p>
	<?php
	if ( ! pacequill_migration_ready() ) {
		return;
	}

	if ( ! $next ) {
		$message = __( 'No PaceQuill check is queued.', 'pacequill-post-scheduler' );
	} elseif ( $now - $next >= 5 * MINUTE_IN_SECONDS ) {
		/* translators: %s: how long the check has been overdue, such as 10 minutes. */
		$message = sprintf( __( 'The queued PaceQuill check is overdue by %s.', 'pacequill-post-scheduler' ), human_time_diff( $next, $now ) );
	} else {
		return;
	}

	$hint = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON
		? __( 'Automatic WP-Cron is disabled. Check that the server cron job runs wp-cron.php for this site and inspect its log.', 'pacequill-post-scheduler' )
		: __( 'Check WordPress Site Health for errors with scheduled events or loopback requests, and review the PaceQuill activity log.', 'pacequill-post-scheduler' );
	?>
	<div class="notice notice-warning inline pacequill-schedule-detail">
		<p><?php echo esc_html( $message . ' ' . $hint ); ?></p>
	</div>
	<?php
}

function pacequill_options_page() {

	if ( ! current_user_can( 'manage_options' ) ) {
                ?><div id="message" class="error"><p><strong>
		<?php esc_html_e('You do not have permission to manage options.', 'pacequill-post-scheduler' );?>
            	</strong></p></div><?php
		return;
	}

	if ( ! empty( $_POST ) ) {
		check_admin_referer( 'pacequill_options_page', 'pacequill_nonce' );
	}

	if ( isset( $_POST['pacequill_disable_scheduler'] ) ) {

		update_option( 'pacequill_enabled', false );
		wp_clear_scheduled_hook( 'pacequill_auto_post_hook' );
		$str = __( 'PaceQuill Post Scheduler disabled.', 'pacequill-post-scheduler' );
		pacequill_write_log( $str );
		?>
		<div class="notice notice-success"><p><?php echo esc_html( $str ); ?></p></div>
		<?php

	} elseif ( isset( $_POST['pacequill_update_options'] ) || isset( $_POST['pacequill_enable_scheduler'] ) ) {
		$enabling = isset( $_POST['pacequill_enable_scheduler'] );

                ?><div id="message" class="updated fade"><p><strong><?php

		$submitted_next = pacequill_get_post_schedule_value( 'pacequill_next', '24' );
		$submitted_next_time = pacequill_get_post_choice( 'pacequill_next_time', array( 'seconds', 'hours', 'days' ), 'hours' );
		$new_schedule = $submitted_next !== (string) get_option( 'pacequill_next' )
			|| $submitted_next_time !== get_option( 'pacequill_next_time' );

		update_option( 'pacequill_next', $submitted_next );

                update_option('pacequill_next_time', $submitted_next_time);
                update_option('pacequill_start_delay', pacequill_get_post_int( 'pacequill_start_delay' ));
                update_option('pacequill_delay_time', pacequill_get_post_choice( 'pacequill_delay_time', array( 'seconds', 'hours', 'days' ), 'seconds' ));
                update_option('pacequill_cats', pacequill_get_post_ids( 'pacequill_cats' ) );
                update_option('pacequill_authors', pacequill_get_post_ids( 'pacequill_authors' ) );
                update_option('pacequill_keyword_search', pacequill_get_post_text( 'pacequill_keyword_search' ));
                update_option('pacequill_drafts', isset($_POST['pacequill_drafts']) ? TRUE : FALSE);
                update_option('pacequill_pending', isset($_POST['pacequill_pending']) ? TRUE : FALSE);
                update_option('pacequill_publish', isset($_POST['pacequill_publish']) ? TRUE : FALSE);
                update_option('pacequill_random', isset($_POST['pacequill_random']) ? TRUE : FALSE);
                update_option('pacequill_recycle', isset($_POST['pacequill_recycle']) ? TRUE : FALSE);
                update_option('pacequill_recycle_new', isset($_POST['pacequill_recycle_new']) ? TRUE : FALSE);
                update_option('pacequill_recycle_min', pacequill_get_post_int( 'pacequill_recycle_min' ));
                update_option('pacequill_recycle_min_time', pacequill_get_post_choice( 'pacequill_recycle_min_time', array( 'seconds', 'hours', 'days' ), 'days' ));
                update_option('pacequill_recycle_onthisday', isset($_POST['pacequill_recycle_onthisday']) ? TRUE : FALSE);
                update_option( 'pacequill_batch', max( 1, pacequill_get_post_int( 'pacequill_batch', 1 ) ) );
                update_option('pacequill_post_types', pacequill_get_post_type_keys( 'pacequill_post_types' ) );
                update_option('pacequill_hours_mon', pacequill_get_post_text( 'pacequill_hours_mon' ));
                update_option('pacequill_hours_tue', pacequill_get_post_text( 'pacequill_hours_tue' ));
                update_option('pacequill_hours_wed', pacequill_get_post_text( 'pacequill_hours_wed' ));
                update_option('pacequill_hours_thu', pacequill_get_post_text( 'pacequill_hours_thu' ));
                update_option('pacequill_hours_fri', pacequill_get_post_text( 'pacequill_hours_fri' ));
                update_option('pacequill_hours_sat', pacequill_get_post_text( 'pacequill_hours_sat' ));
                update_option('pacequill_hours_sun', pacequill_get_post_text( 'pacequill_hours_sun' ));
                update_option('pacequill_excludes', pacequill_get_post_text( 'pacequill_excludes' ));
                update_option('pacequill_debug', isset($_POST['pacequill_debug']) ? TRUE : FALSE);
                update_option('pacequill_max_per_day', pacequill_get_post_int( 'pacequill_max_per_day' ));
                update_option('pacequill_restart', isset($_POST['pacequill_restart']) ? TRUE : FALSE);
                update_option('pacequill_max_log', pacequill_get_post_int( 'pacequill_max_log', 1000 ));

		if ( $enabling ) {
			update_option( 'pacequill_enabled', true );
			$str = pacequill_schedule_event()
				? __( 'Options saved and scheduling enabled.', 'pacequill-post-scheduler' )
				: __( 'Options saved, but the first check could not be queued. Check the migration notice and activity log.', 'pacequill-post-scheduler' );
			pacequill_write_log( $str );
		} elseif ( get_option( 'pacequill_enabled' ) && $new_schedule ) {
			$str = pacequill_schedule_event( true )
				? __( 'Options saved. The next check uses the new interval.', 'pacequill-post-scheduler' )
				: __( 'Options saved. The new interval will be used when PaceQuill queues its next check.', 'pacequill-post-scheduler' );
		} else {
			$str = __( 'Options saved.', 'pacequill-post-scheduler' );
		}
		echo esc_html( $str );

            ?></strong></p></div><?php

        } elseif ( isset( $_POST['pacequill_clear_log'] ) ) {
		global $wpdb;
		if( current_user_can( 'manage_options' ) ) {
			$table_name = esc_sql( $wpdb->prefix . 'pacequill_log' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . $table_name . ' WHERE id >= %d', 0 ) );
		}
        }

        ?>

        <div class='wrap pacequill'>

        <header class="pacequill-header">
            <img class="pacequill-brand-mark" src="<?php echo esc_url( plugins_url( 'assets/pacequill-mark.svg', __FILE__ ) ); ?>" width="56" height="56" alt="" />
            <div><h1><?php esc_html_e( 'PaceQuill Post Scheduler', 'pacequill-post-scheduler' ); ?></h1>
            <p><?php esc_html_e( 'Automatically publish eligible posts at set intervals.', 'pacequill-post-scheduler' ); ?></p></div>
            <span class="pacequill-version">v<?php echo esc_html( PACEQUILL_VERSION ); ?></span>
        </header>
        <hr class="wp-header-end" />

        <nav class="pacequill-navigation" aria-label="<?php esc_attr_e( 'Scheduler sections', 'pacequill-post-scheduler' ); ?>">
            <a href="#pacequill-status"><?php esc_html_e( 'Status', 'pacequill-post-scheduler' ); ?></a>
            <a href="#pacequill-options"><?php esc_html_e( 'Settings', 'pacequill-post-scheduler' ); ?></a>
            <a href="#pacequill-log"><?php esc_html_e( 'Activity log', 'pacequill-post-scheduler' ); ?></a>
        </nav>

        <form method="post" action="<?php echo esc_url( admin_url( 'options-general.php?page=pacequill-post-scheduler' ) ); ?>">
        <?php wp_nonce_field( 'pacequill_options_page', 'pacequill_nonce' ); ?>

        <h2 id="pacequill-status" class="pacequill-status-heading"><?php esc_html_e( 'Current Status:', 'pacequill-post-scheduler' );?> <span><?php
		if ( get_option( 'pacequill_enabled' ) ) {
			echo esc_html( pacequill_migration_ready() ? __( 'Enabled', 'pacequill-post-scheduler' ) : __( 'Paused during migration', 'pacequill-post-scheduler' ) );
		} else {
			esc_html_e( 'Disabled', 'pacequill-post-scheduler' );
		}
		?></span></h2>

	<?php if ( get_option( 'pacequill_enabled' ) ) { ?>
		<?php pacequill_render_schedule_status(); ?>
		<input type="submit" name="pacequill_disable_scheduler" value="<?php esc_attr_e( 'Disable scheduling', 'pacequill-post-scheduler' ); ?>" />
        <?php } else { ?>
                <input type="submit" name="pacequill_enable_scheduler" value="<?php esc_html_e('Save and enable scheduling', 'pacequill-post-scheduler' ); ?>" />
        <?php } ?>

	<h4>
	<?php esc_html_e("This plugin will schedule 'auto post checks' to publish new posts and/or recycle old posts automatically.", 'pacequill-post-scheduler' ); ?>
	</h4>

        <fieldset class="options" id="pacequill-options">
	<h3><?php esc_html_e('Publishing settings', 'pacequill-post-scheduler' );?></h3>

        <table width="100%" border="0" cellspacing="0" cellpadding="6">

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Publishing interval', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="pacequill_next" type="text" size="10" value="<?php echo esc_attr( get_option('pacequill_next') ); ?>"/>
		<?php 
			$seccheck=$hrscheck=$dayscheck="";
			if (get_option('pacequill_next_time') == 'days') $dayscheck = "checked";
			else if (get_option('pacequill_next_time') == 'hours') $hrscheck = "checked";
			else $seccheck = "checked";
		?>
		<input name="pacequill_next_time" type="radio" value="seconds" <?php echo esc_attr( $seccheck ); ?>><?php esc_html_e('seconds', 'pacequill-post-scheduler' );?></input>
		<input name="pacequill_next_time" type="radio" value="hours" <?php echo esc_attr( $hrscheck ); ?>><?php esc_html_e('hours', 'pacequill-post-scheduler' );?></input>
		<input name="pacequill_next_time" type="radio" value="days" <?php echo esc_attr( $dayscheck ); ?>><?php esc_html_e('days', 'pacequill-post-scheduler' );?></input>
                <br /><?php echo wp_kses_post( __( 'Time or time range between each auto post check.<br>This is roughly how often WordPress cron will wake up PaceQuill to check these rules.<br>Example: 2-4 means a random time between 2 and 4 of the time unit selected will be used for each check.', 'pacequill-post-scheduler' ) );?> 
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Restart on Publish?', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input type="checkbox" name="pacequill_restart" value="checkbox" <?php if (get_option('pacequill_restart')) echo "checked='checked'"; ?>/> <?php esc_html_e('If checked, posts published manually or by other plugins will also reset the next scheduler check time.', 'pacequill-post-scheduler' );?> 
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Start Scheduling Delay', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="pacequill_start_delay" type="text" size="10" value="<?php echo esc_attr( get_option('pacequill_start_delay') ); ?>"/>
		<?php 
			$seccheck=$hrscheck=$dayscheck="";
			if (get_option('pacequill_delay_time') == 'days') $dayscheck = "checked";
			else if (get_option('pacequill_delay_time') == 'hours') $hrscheck = "checked";
			else $seccheck = "checked";
		?>
		<input name="pacequill_delay_time" type="radio" value="seconds" <?php echo esc_attr( $seccheck ); ?>><?php esc_html_e('seconds', 'pacequill-post-scheduler' );?></input>
		<input name="pacequill_delay_time" type="radio" value="hours" <?php echo esc_attr( $hrscheck ); ?>><?php esc_html_e('hours', 'pacequill-post-scheduler' );?></input>
		<input name="pacequill_delay_time" type="radio" value="days" <?php echo esc_attr( $dayscheck ); ?>><?php esc_html_e('days', 'pacequill-post-scheduler' );?></input>
                <br /><?php esc_html_e('Time delay before the first auto post check when scheduler is Enabled.', 'pacequill-post-scheduler' );?>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Limit check to these Post Type(s)', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
		<?php $pacequill_post_types = get_option( 'pacequill_post_types', 'post' ); $pacequill_post_types = explode( ",", $pacequill_post_types ); ?>
		<select name="pacequill_post_types[]" size="5" multiple class='pacequill-block' >
		<?php foreach ( get_post_types( array( 'public' => true ), 'names' ) as $post_type ) { ?>
			<option value="<?php echo esc_attr( $post_type );?>" <?php echo in_array( $post_type, $pacequill_post_types, true ) ? "selected='selected'" : "" ?>><?php echo esc_html( $post_type ); ?></option>
		<?php } ?>
		</select>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Limit check to posts in these Categories', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
		<?php $pacequill_cats = get_option( 'pacequill_cats', '' ); $pacequill_cats = explode( ",", $pacequill_cats ); ?>
		<select name="pacequill_cats[]" size="5" multiple class='pacequill-block' >
		<?php foreach ( get_categories( array( 'orderby' => 'name', 'order' => 'ASC', 'hide_empty' => 0 ) ) as $post_cat ) { ?>
			<option value="<?php echo esc_attr( $post_cat->term_id );?>" <?php echo in_array( (string) $post_cat->term_id, $pacequill_cats, true ) ? "selected='selected'" : "" ?>><?php echo esc_html( $post_cat->name ); ?></option>
		<?php } ?>
		</select>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Limit check to posts from these Authors', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
		<?php 
			$pacequill_authors = get_option( 'pacequill_authors', '' ); 

			$roles = array();
			foreach ( wp_roles()->roles as $role_slug => $role ) {
				if ( ! empty( $role['capabilities']['edit_posts'] ) || ! empty( $role['capabilities']['publish_posts'] ) ) {
					$roles[] = $role_slug;
				}
			}
			$user_limit = max( 0, (int) pacequill_filter( 'get_users_max', 100 ) );
			$args = pacequill_filter(
				'get_users_args',
				array(
					'role__in' => $roles,
					'fields'   => array( 'ID', 'display_name' ),
					'number'   => max( 1, $user_limit ),
				)
			);
			$user_query = new WP_User_Query( $args );

			if ( $user_query->get_total() > $user_limit ) {
?>
					<input name="pacequill_authors" type="text" size="20" value="<?php echo esc_attr( $pacequill_authors ); ?>"/> <?php esc_html_e( 'User IDs separated by commas.', 'pacequill-post-scheduler' ); ?>
			<?php }

			else { 
				$users = $user_query->get_results();
				$pacequill_authors = explode( ",", $pacequill_authors );
			?>
		<select name="pacequill_authors[]" size="5" multiple class='pacequill-block' >
		<?php foreach ( $users as $post_user ) { ?>
			<?php $author_id = (string) ( $post_user->ID ?? $post_user->id ?? '' ); ?>
			<option value="<?php echo esc_attr( $author_id ); ?>" <?php selected( in_array( $author_id, $pacequill_authors, true ) ); ?>><?php echo esc_html( $post_user->display_name ); ?></option>
		<?php } ?>
		</select>
			<?php } ?>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Limit check to posts with keyword search', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="pacequill_keyword_search" type="text" size="60" value="<?php echo esc_attr( get_option('pacequill_keyword_search') ); ?>"/> 
		<br>
		<?php esc_html_e('Prepending a term with a hyphen will exclude posts matching that term.', 'pacequill-post-scheduler' );?>
		<br>
		<?php esc_html_e('Eg, \'pillow -sofa\' will return posts containing \'pillow\' but not \'sofa\'.', 'pacequill-post-scheduler' );?>
	</td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Limit checks on certain Day(s) to', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
		<div class='pacequill-limitday'><strong><em><?php esc_html_e('Mondays', 'pacequill-post-scheduler' );?></em></strong></div><?php esc_html_e('Time range(s)', 'pacequill-post-scheduler' );?>
                <input name="pacequill_hours_mon" type="text" size="20" value="<?php echo esc_attr( get_option('pacequill_hours_mon') ); ?>"/> <?php esc_html_e('in 24-hour format', 'pacequill-post-scheduler' );?>
		<br />
		<div class='pacequill-limitday'><strong><em><?php esc_html_e('Tuesdays', 'pacequill-post-scheduler' );?></em></strong></div><?php esc_html_e('Time range(s)', 'pacequill-post-scheduler' );?>
                <input name="pacequill_hours_tue" type="text" size="20" value="<?php echo esc_attr( get_option('pacequill_hours_tue') ); ?>"/> <?php esc_html_e('in 24-hour format', 'pacequill-post-scheduler' );?>
		<br />
		<div class='pacequill-limitday'><strong><em><?php esc_html_e('Wednesdays', 'pacequill-post-scheduler' );?></em></strong></div><?php esc_html_e('Time range(s)', 'pacequill-post-scheduler' );?>
                <input name="pacequill_hours_wed" type="text" size="20" value="<?php echo esc_attr( get_option('pacequill_hours_wed') ); ?>"/> <?php esc_html_e('in 24-hour format', 'pacequill-post-scheduler' );?>
		<br />
		<div class='pacequill-limitday'><strong><em><?php esc_html_e('Thursdays', 'pacequill-post-scheduler' );?></em></strong></div><?php esc_html_e('Time range(s)', 'pacequill-post-scheduler' );?>
                <input name="pacequill_hours_thu" type="text" size="20" value="<?php echo esc_attr( get_option('pacequill_hours_thu') ); ?>"/> <?php esc_html_e('in 24-hour format', 'pacequill-post-scheduler' );?>
		<br />
		<div class='pacequill-limitday'><strong><em><?php esc_html_e('Fridays', 'pacequill-post-scheduler' );?></em></strong></div><?php esc_html_e('Time range(s)', 'pacequill-post-scheduler' );?>
                <input name="pacequill_hours_fri" type="text" size="20" value="<?php echo esc_attr( get_option('pacequill_hours_fri') ); ?>"/> <?php esc_html_e('in 24-hour format', 'pacequill-post-scheduler' );?>
		<br />
		<div class='pacequill-limitday'><strong><em><?php esc_html_e('Saturdays', 'pacequill-post-scheduler' );?></em></strong></div><?php esc_html_e('Time range(s)', 'pacequill-post-scheduler' );?>
                <input name="pacequill_hours_sat" type="text" size="20" value="<?php echo esc_attr( get_option('pacequill_hours_sat') ); ?>"/> <?php esc_html_e('in 24-hour format', 'pacequill-post-scheduler' );?>
		<br />
		<div class='pacequill-limitday'><strong><em><?php esc_html_e('Sundays', 'pacequill-post-scheduler' );?></em></strong></div><?php esc_html_e('Time range(s)', 'pacequill-post-scheduler' );?>
                <input name="pacequill_hours_sun" type="text" size="20" value="<?php echo esc_attr( get_option('pacequill_hours_sun') ); ?>"/> <?php esc_html_e('in 24-hour format', 'pacequill-post-scheduler' );?>
                <br /><?php esc_html_e('Separate allowed hours with dashes and commas. Example: 0400-1230, 1500-2100', 'pacequill-post-scheduler' );?>
                <br /><?php esc_html_e('Leave a day blank to allow all hours, or enter 0 to skip that day.', 'pacequill-post-scheduler' );?>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Do not Schedule on Dates', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="pacequill_excludes" type="text" size="60" value="<?php echo esc_attr( get_option('pacequill_excludes') ); ?>"/>
                <br /><?php echo wp_kses_post( __( 'Separate exclusion dates with commas. Recognized formats: d-m-Y, d-m, M, d. <br/>Examples: 25-12-2015 (Dec 25th of 2015), 25-12 (every Dec 25th), Dec (all of December), and 25 (25th of every month).', 'pacequill-post-scheduler' ) );?>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Eligible Post Statuses?', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input type="checkbox" name="pacequill_drafts" value="checkbox" <?php if (get_option('pacequill_drafts')) echo "checked='checked'"; ?>/> <?php esc_html_e('Drafts. If checked, drafts will be checked for posting.', 'pacequill-post-scheduler' );?><br /> 
                <input type="checkbox" name="pacequill_pending" value="checkbox" <?php if (get_option('pacequill_pending')) echo "checked='checked'"; ?>/> <?php esc_html_e('Pending. If checked, pending posts will be checked for posting.', 'pacequill-post-scheduler' );?><br /> 
                <input type="checkbox" name="pacequill_publish" value="checkbox" <?php if (get_option('pacequill_publish')) echo "checked='checked'"; ?>/> <?php esc_html_e('Published. Include published posts that match the recycling rules in the main selection.', 'pacequill-post-scheduler' );?><br />
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Pick Random Eligible Post(s)?', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input type="checkbox" name="pacequill_random" value="checkbox" <?php if (get_option('pacequill_random')) echo "checked='checked'"; ?>/> <?php esc_html_e('If checked, random eligible posts will be chosen.', 'pacequill-post-scheduler' );?> <br /><?php esc_html_e('If not checked, the oldest eligible posts will be posted/recycled first.', 'pacequill-post-scheduler' );?>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Recycle Posts Mode?', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input type="checkbox" name="pacequill_recycle" value="checkbox" <?php if (get_option('pacequill_recycle')) echo "checked='checked'"; ?>/> <?php esc_html_e('If checked, the oldest published posts will be recycled if there are no eligible posts.', 'pacequill-post-scheduler' );?> 
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Recycle Posts as New?', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input type="checkbox" name="pacequill_recycle_new" value="checkbox" <?php if (get_option('pacequill_recycle_new')) echo "checked='checked'"; ?>/> <?php echo wp_kses_post( __( 'If checked, recycled posts will be re-saved as "publish" to trigger any hooks. If not, only the post date is changed to NOW. <br>This is useful if using another plugin or code that "does something" when a post is published.', 'pacequill-post-scheduler' ) );?> 
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Minimum Recycle Age', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="pacequill_recycle_min" type="text" size="10" value="<?php echo esc_attr( get_option('pacequill_recycle_min') ); ?>"/>
		<?php 
			$seccheck=$hrscheck=$dayscheck="";
			$armt = get_option('pacequill_recycle_min_time');
			if ( $armt == 'days') $dayscheck = "checked";
			else if ($armt == 'hours') $hrscheck = "checked";
			else $seccheck = "checked";
		?>
		<input name="pacequill_recycle_min_time" type="radio" value="seconds" <?php echo esc_attr( $seccheck ); ?>><?php esc_html_e('seconds', 'pacequill-post-scheduler' );?></input>
		<input name="pacequill_recycle_min_time" type="radio" value="hours" <?php echo esc_attr( $hrscheck ); ?>><?php esc_html_e('hours', 'pacequill-post-scheduler' );?></input>
		<input name="pacequill_recycle_min_time" type="radio" value="days" <?php echo esc_attr( $dayscheck ); ?>><?php esc_html_e('days', 'pacequill-post-scheduler' );?></input>
                <br /><?php esc_html_e('Published posts must be older than this to be recycled.', 'pacequill-post-scheduler' );?>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Recycle Only On This Day?', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input type="checkbox" name="pacequill_recycle_onthisday" value="checkbox" <?php if (get_option('pacequill_recycle_onthisday')) echo "checked='checked'"; ?>/> <?php echo wp_kses_post( __( 'On This Day is the special case of only recycling posts made the same day and month in history.<br>For example if the date is January 1st, this will only recycle posts made on January 1st of previous years.', 'pacequill-post-scheduler' ) );?> 
        </td></tr>


        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Number of Posts', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="pacequill_batch" type="text" size="10" value="<?php echo esc_attr( get_option('pacequill_batch') ); ?>"/>
                <br /><?php esc_html_e('Maximum number of posts to publish or recycle per check.', 'pacequill-post-scheduler' );?>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Max Posts per Day', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="pacequill_max_per_day" type="text" size="10" value="<?php echo esc_attr( get_option('pacequill_max_per_day') ); ?>"/>
                <br /><?php esc_html_e('The maximum number of posts PaceQuill will publish or recycle each day. Enter 0 for no limit.', 'pacequill-post-scheduler' );?>
        </td></tr>


        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Max Log Messages', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="pacequill_max_log" type="text" size="10" value="<?php echo esc_attr( get_option('pacequill_max_log', 1000) ); ?>"/>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Debug Mode?', 'pacequill-post-scheduler' );?></strong>
        </td><td align="left">
                <input type="checkbox" name="pacequill_debug" value="checkbox" <?php checked( pacequill_debug_enabled() ); ?> /> <?php esc_html_e( 'Record cron checks and skipped-run reasons in the activity log.', 'pacequill-post-scheduler' ); ?>
        </td></tr>

        </table>
        </fieldset>

        <div class="submit pacequill-center">
                <input type="submit" name="pacequill_update_options" value="<?php esc_html_e('Update options', 'pacequill-post-scheduler'); ?>" />
                <input type="submit" name="pacequill_clear_log" value="<?php esc_html_e('Clear Log Messages', 'pacequill-post-scheduler'); ?>" />
        </div>

        </form>


        <p/>
        <h2 id="pacequill-log"><?php esc_html_e('Activity log', 'pacequill-post-scheduler' );?></h2>
        <div class='pacequill-text' id='pacequill-log-messages'>
		<?php pacequill_show_log(); ?>
        </div>
	</div>
<?php
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

function pacequill_debug_enabled() {
	$debug = get_option( 'pacequill_debug' );
	return $debug && 'FALSE' !== $debug;
}

function pacequill_write_log($msg)
{
	        global $wpdb;
                $table_name = $wpdb->prefix . 'pacequill_log';
		$level = ( false !== stripos( $msg, 'error' ) ) ? 0: 1;
                $logItem = array(
                        'date'  => date_i18n('Y-m-d H:i:s'),
                        'level'  => $level,
                        'msg'   => $msg
                );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->insert( $table_name, $logItem );
                return 1;
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////
function pacequill_check_log_size() {
	global $wpdb;

	// first, check log size
	$table_name = esc_sql( $wpdb->prefix . 'pacequill_log' );
	$max = (int) get_option( 'pacequill_max_log', 1000 );
	if ( $max ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$last_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(ID) FROM ' . $table_name . ' WHERE ID >= %d', 0 ) );
		$last_id -= $max;
		if ( $last_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . $table_name . ' WHERE id <= %d', $last_id ) );
		}
	}
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////
function pacequill_show_log() {
	global $wpdb;

	pacequill_check_log_size();

	$table_name = esc_sql( $wpdb->prefix . 'pacequill_log' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$log = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $table_name . ' WHERE id >= %d ORDER BY id', 0 ), ARRAY_A );
	if ( ! is_array( $log ) || empty( $log ) ) {
		esc_html_e( 'No entries.', 'pacequill-post-scheduler' );
		return;
	}

	foreach ( $log as $logline ) {
		$output = '';
		$date = esc_html( $logline['date'] );
		$message = esc_html( $logline['msg'] );
		if ( $logline['level'] == 0 )           $output .= "<span class='pacequill-error'>{$date}</span>";
		else if ( $logline['level'] == 1 )      $output .= "<span class='pacequill-critical'>{$date}</span>";
		else $output .= "<span class='pacequill-date'>{$date}</span>";
		$output .= " - <span class='pacequill-msg'>{$message}</span>";
		$output .= "<br>\n";
		echo wp_kses_post( $output );
	}
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

add_filter('plugin_action_links', 'pacequill_plugin_action_links', 10, 2);

function pacequill_plugin_action_links($links, $file) {
    static $this_plugin;

    if (!$this_plugin) {
        $this_plugin = plugin_basename(__FILE__);
    }

    if ($file == $this_plugin) {
		$settings_link = '<a href="' . esc_url( admin_url( 'options-general.php?page=pacequill-post-scheduler' ) ) . '">' . esc_html__( 'Settings', 'pacequill-post-scheduler' ) . '</a>';
        array_unshift($links, $settings_link);
    }

    return $links;
}
