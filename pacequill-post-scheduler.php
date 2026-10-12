<?php
/**
 * Plugin Name: PaceQuill Post Scheduler
 * Description: Publishes posts or recycles old posts at specified time intervals automatically.
 * Version: 1.0.2
 * Released: October 12, 2026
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

define('PACEQUILL_VERSION', '1.0.2');
define('PACEQUILL_DB_VERSION', '1.0');

require_once __DIR__ . '/includes/migration.php';
require_once __DIR__ . '/includes/compatibility.php';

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
	pacequill_add_default('pacequill_debug', 'FALSE');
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

function pacequill_schedule_event( $restart = 0 ) {
	if ( ! pacequill_migration_ready() ) {
		return;
	}

	if ( FALSE == get_option('pacequill_enabled') ) {	// PaceQuill is not enabled - do nothing
		return;
	}
	wp_clear_scheduled_hook('pacequill_auto_post_hook');
	if ( $restart )
		$timesecs = pacequill_time_seconds(get_option('pacequill_next'),get_option('pacequill_next_time'));
	else
		$timesecs = pacequill_time_seconds(get_option('pacequill_start_delay'),get_option('pacequill_delay_time'));

	$timestamp = time() + $timesecs;
	$schedules = wp_get_schedules();

	if ( ! is_numeric( $timestamp ) || $timestamp <= 0 ) {
		/* translators: %s: the calculated schedule timestamp. */
		$str = sprintf( __( 'Timestamp (%s) must be a positive integer.', 'pacequill-post-scheduler' ), $timestamp );
	}
	else if ( !isset( $schedules['pacequill_schedule'] ) ) {
		$str = __("Could not find schedule entry for 'pacequill_schedule'. Another plugin removed this entry with the 'cron_schedules' filter.", 'pacequill-post-scheduler' );
	}
	else if ( wp_schedule_event( time() + $timesecs, 'pacequill_schedule', 'pacequill_auto_post_hook' ) !== FALSE ) {
		if ( $restart )
			$str = null;
		else
			$str = __("PaceQuill Post Scheduler Enabled!", 'pacequill-post-scheduler' );
	}
	else {
		$str = __("wp_schedule_event() failed. Another plugin disallowed this event with the 'schedule_event' filter.", 'pacequill-post-scheduler' );
	}
	if ( $str ) pacequill_write_log( $str );
	$pacequill_debug = get_option('pacequill_debug');
	if ( $pacequill_debug ) {
		$scheduledtime = wp_next_scheduled('pacequill_auto_post_hook');
		$formatscheduledtime = wp_date( 'Y-m-d H:i:s', $scheduledtime ) . " " . get_option( 'timezone_string' );
		/* translators: %s: the next scheduled date and time. */
		pacequill_write_log( sprintf( __( 'DEBUG: First wp_next_scheduled for %s.', 'pacequill-post-scheduler' ), $formatscheduledtime ) );
	}
	return $str;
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
	$value = preg_replace( '/[^0-9\s-]/', '', $value );

	return '' === trim( $value ) ? $default : trim( $value );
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

	if ( isset( $_POST['pacequill_enable_scheduler'] ) ) {

                ?><div id="message" class="updated fade"><p><strong><?php

                update_option('pacequill_enabled', TRUE);
		$str = pacequill_schedule_event();
                echo esc_html( $str );

		?></strong></p></div><?php

		} elseif ( isset( $_POST['pacequill_disable_scheduler'] ) ) {

                ?><div id="message" class="updated fade"><p><strong><?php

                update_option('pacequill_enabled', FALSE);
                wp_clear_scheduled_hook('pacequill_auto_post_hook');
                $str = __("PaceQuill Post Scheduler Disabled!", 'pacequill-post-scheduler' );
                echo esc_html( $str );
		pacequill_write_log( $str );

            ?></strong></p></div><?php

        } elseif ( isset( $_POST['pacequill_update_options'] ) ) {

                ?><div id="message" class="updated fade"><p><strong><?php

		$submitted_next = pacequill_get_post_schedule_value( 'pacequill_next', '24' );
		$submitted_next_time = pacequill_get_post_choice( 'pacequill_next_time', array( 'seconds', 'hours', 'days' ), 'hours' );

		if ( $submitted_next !== (string) get_option( 'pacequill_next' ) )
			$new_schedule = 1;
		else if ( $submitted_next_time !== get_option( 'pacequill_next_time' ) )
			$new_schedule = 1;
		else
			$new_schedule = 0;

		$sn = $submitted_next;
		if ( (int) $sn <= 0 ) $sn = 24;	// if improperly set, put back to default 24
                update_option('pacequill_next', $sn);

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
                update_option('pacequill_batch', pacequill_get_post_int( 'pacequill_batch', 1 ));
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

                if (get_option('pacequill_enabled') == TRUE && $new_schedule) {
                	$str = __( "Options Saved! New Auto Post Schedule time will be used after next auto post check.", 'pacequill-post-scheduler' );
                	echo esc_html( $str );
                	pacequill_write_log( $str );
                }
		else
                	echo esc_html__( 'Options Saved!', 'pacequill-post-scheduler' );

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
            <p><?php esc_html_e( 'Your publishing rhythm, on your terms.', 'pacequill-post-scheduler' ); ?></p></div>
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

        <h2 id="pacequill-status" class="pacequill-status-heading"><?php esc_html_e( 'Current Status:', 'pacequill-post-scheduler' );?> <span><?php echo esc_html( (get_option('pacequill_enabled') == TRUE) ? __('Enabled', 'pacequill-post-scheduler' ) : __('Disabled', 'pacequill-post-scheduler' ) ); ?></span></h2>

        <?php if (get_option('pacequill_enabled') == TRUE) { 
	
                echo "<div class='pacequill-schedule'>" . esc_html__( 'Current server time:', 'pacequill-post-scheduler' ) . "</div>";
                echo '<span class="pacequill-time">' . esc_html( wp_date( 'Y-m-d H:i:s' ) . " " . get_option( 'timezone_string' ) ) . '</span>';
                $scheduledtime = wp_next_scheduled('pacequill_auto_post_hook');
		if ($scheduledtime) {
                	$formatscheduledtime = wp_date( 'Y-m-d H:i:s', $scheduledtime ) . " " . get_option( 'timezone_string' );
                	echo "<br /><div class='pacequill-schedule'>" . esc_html__( 'Next auto post check:', 'pacequill-post-scheduler' ) . "</div>";
	                	echo '<span class="pacequill-time">' . esc_html( $formatscheduledtime ) . '</span>';
		}
		else {
			echo "<br />" . esc_html__( 'Error: pacequill_auto_post_hook not scheduled, likely another plugin misuse of cron_schedules. See FAQ. (Trying to reset...)', 'pacequill-post-scheduler' );
			echo esc_html( pacequill_schedule_event() );
		}
                echo "<br/>";
        ?>
                <input type="submit" name="pacequill_disable_scheduler" value="<?php esc_html_e('Disable scheduling', 'pacequill-post-scheduler' ); ?>" />
        <?php } else { ?>
                <input type="submit" name="pacequill_enable_scheduler" value="<?php esc_html_e('Enable scheduling', 'pacequill-post-scheduler' ); ?>" />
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

			$roles = array( 'publish_posts' );
			foreach( wp_roles()->roles as $role_slug => $role ) {
			    if( ! empty( $role['capabilities']['publish_posts'] ) ) {
				$roles[] = $role_slug;
				}
			}
			$args = pacequill_filter( 'get_users_args', array( 'role__in' => $roles, 'fields' => array('id', 'display_name' ) ) );

			$user_query = new WP_User_Query( $args );

			// if more than 100 users, just show a select box instead
			if ( $user_query->get_total() > pacequill_filter( 'get_users_max', 100 ) ) { 
?>
					<input name="pacequill_authors" type="text" size="20" value="<?php echo esc_attr( $pacequill_authors ); ?>"/> (User IDs seperated by commas)
			<?php }

			else { 
				$users = $user_query->get_results();
				$pacequill_authors = explode( ",", $pacequill_authors );
			?>
		<select name="pacequill_authors[]" size="5" multiple class='pacequill-block' >
		<?php foreach ( $users as $post_user ) { ?>
			<option value="<?php echo esc_attr( $post_user->ID );?>" <?php echo in_array( (string) $post_user->ID, $pacequill_authors, true ) ? "selected='selected'" : "" ?>><?php echo esc_html( $post_user->display_name ); ?></option>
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
                <br /><?php esc_html_e('If left blank, all times for that day are allowed for auto post checks.', 'pacequill-post-scheduler' );?>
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
                <input type="checkbox" name="pacequill_publish" value="checkbox" <?php if (get_option('pacequill_publish')) echo "checked='checked'"; ?>/> <?php esc_html_e('Publish. If checked, published posts will be checked for posting/recycling. This disables Recycle Posts Mode.', 'pacequill-post-scheduler' );?><br /> 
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
                <br /><?php esc_html_e('The number of eligible posts to publish OR number of published posts to recycle as new at each auto post check', 'pacequill-post-scheduler' );?>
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
                <input type="checkbox" name="pacequill_debug" value="checkbox" <?php if (get_option('pacequill_debug')) echo "checked='checked'"; ?>/> <?php esc_html_e('Will display extra debug information to the log.', 'pacequill-post-scheduler' );?> 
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

function pacequill_time_seconds($num,$timeperiod) {
	if ($timeperiod == 'days')
		$timeval = 3600 * 24;
	else if ($timeperiod == 'hours')
		$timeval = 3600;
	else
		$timeval = 1;
	// is this a range? i.e 2-6? pick a random time between them
	if ( preg_match( "/(\d+)\s*\D+\s*(\d+)/", $num, $matches ) ) {
			$random = wp_rand( $matches[1] * $timeval, $matches[2] * $timeval);
		return $random;
	}
	else
		return (int)($num * $timeval);
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

function pacequill_heartbeat() {
	if ( ! pacequill_migration_ready() ) {
		return;
	}
 // absolutely ensure our scheduled event is still scheduled!
    if ( FALSE == get_option('pacequill_enabled') ) {	// PaceQuill is not enabled - do nothing
	return;
    }
    if ( wp_next_scheduled( 'pacequill_auto_post_hook' ) ) { // event hook exists - do nothing
	return;
    }
    // some other code/plugin has stomped our event hook! reset
    pacequill_write_log( "Notice! PaceQuill enabled but 'pacequill_auto_post_hook' mysteriously removed by another plugin. Resetting..." );
    pacequill_schedule_event();
}
add_action('wp_head', 'pacequill_heartbeat');

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

function pacequill_set_next_schedule($schedules) {	// add custom time when to check for next auto post
    if ( FALSE == get_option('pacequill_enabled') ) { // PaceQuill is not enabled - do nothing
	return $schedules;
    }

    $timesecs = pacequill_time_seconds(get_option('pacequill_next'),get_option('pacequill_next_time'));
    $schedules['pacequill_schedule'] = array(
        'interval' => $timesecs, 'display' => 'PaceQuill Post Scheduler Check'
    );
    return $schedules;
}
add_filter('cron_schedules', 'pacequill_set_next_schedule', 99);

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

function pacequill_time_check() { // check if there are day/hour limits
	$pacequill_debug = get_option('pacequill_debug');

	$pacequill_excludes = get_option('pacequill_excludes');
	if (!empty($pacequill_excludes)) {
		$unique_date = wp_date( 'd-m-Y' );
		$yearly_date = wp_date( 'd-m' );
		$month = wp_date( 'M' );
		$day = wp_date( 'd' );
		$exclude_dates = explode(",",$pacequill_excludes);
		$date = 0;
		foreach($exclude_dates as $ed) {
			if ($ed == $unique_date) {
				$s = 'date'; $date = $unique_date;
			}
			else if ($ed == $yearly_date) {
				$s = 'date'; $date = $yearly_date;
			}
			else if ($ed == $month) {
				$s = 'month'; $date = $month;
			}
			else if ($ed == $day) {
				$s = 'day'; $date = $day;
			}
			if ( $date ) {
				/* translators: %1$s: exclusion type; %2$s: matching exclusion value. */
				if ($pacequill_debug) pacequill_write_log( sprintf( __( 'DEBUG: today matches excluded %1$s %2$s, no post check will occur.', 'pacequill-post-scheduler' ), $s, $date ) );
				return 0;
			}
		}
	}

	$today = strtolower( wp_date( 'D' ) );
	$pacequill_hours = get_option('pacequill_hours_' . $today);

	if ($pacequill_hours == '0') { // 0 = no posts for this day
		/* translators: %s: day of the week. */
		if ($pacequill_debug) pacequill_write_log( sprintf( __( 'DEBUG: 0 found for %s, no post check will occur.', 'pacequill-post-scheduler' ), $today ) );
		return 0;
	}
	if (!empty($pacequill_hours)) {
		$time = wp_date( 'Hi' );
		$ranges = explode(",",$pacequill_hours);
		foreach($ranges as $range) {
			$range = preg_replace('/\s+/', '', $range );
			$hours = explode("-",$range);
			if ( count( $hours ) != 2 ) {
				/* translators: %1$s: day name; %2$s: invalid time range. */
				pacequill_write_log( sprintf ( __( 'Error: %1$s time range of %2$s not recognized.', 'pacequill-post-scheduler' ), wp_date( 'l' ), $range ) );
				continue;
			}
			if ( ! is_numeric( $hours[0] ) ) {
				/* translators: %1$s: day name; %2$s: invalid time value. */
				pacequill_write_log( sprintf ( __( "Error: %1\$s time range '%2\$s' is not an integer.", 'pacequill-post-scheduler' ), wp_date( 'l' ), $hours[0] ) );
			}
			if ( ! is_numeric( $hours[1] ) ) {
				/* translators: %1$s: day name; %2$s: invalid time value. */
				pacequill_write_log( sprintf ( __( "Error: %1\$s time range '%2\$s' is not an integer.", 'pacequill-post-scheduler' ), wp_date( 'l' ), $hours[1] ) );
			}
			if ($hours[0] <= $time && $time <= $hours[1]) {
				return 1;
			}
		}
		/* translators: %1$s: current time; %2$s: day; %3$s: range start; %4$s: range end. */
		if ($pacequill_debug) pacequill_write_log( sprintf( __( 'DEBUG: current time %1$s is not in allowed time range for %2$s (%3$s - %4$s), no post check will occur.', 'pacequill-post-scheduler' ), $time, $today, $hours[0], $hours[1] ) );
		return 0;
	}
return 1;
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

function pacequill_verify_cron_event() {
	$crons = get_option( 'cron' );
	if ( ! is_array( $crons ) ) {
		return 1;
	}
	$events = 0;
	$hook = 'pacequill_auto_post_hook';
	foreach ( $crons as $timestamp => $cron ) {
		if ( isset( $cron[$hook] ) ) {
			$events++;
		}
	}
	if ( $events > 1 ) {    // only 1 event should be scheduled for the hook. slow db issue/bug?
		// clear all hook events
		wp_clear_scheduled_hook( $hook );

		// set a fresh event 
		wp_schedule_event( time(), 'pacequill_schedule', 'pacequill_auto_post_hook' );

		pacequill_write_log( "CRON: {$hook} hook had {$events} events scheduled (probable reason: database too slow/timed out when WordPress sets events). Resetting." );
		return 0;
	}
	return 1;
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

// Does the actual work:
function pacequill_auto_post() {
	if ( ! pacequill_migration_ready() ) {
		return;
	}


	pacequill_check_log_size();

	$pacequill_enabled = (bool)get_option('pacequill_enabled');
	if ($pacequill_enabled == FALSE) return;

	if (!pacequill_verify_cron_event()) return;
	if (!pacequill_time_check()) return;

	$pacequill_debug = get_option('pacequill_debug');

	if ($pacequill_debug) pacequill_write_log( __( 'DEBUG: pacequill_auto_post_hook triggered, looking for eligible posts...', 'pacequill-post-scheduler' ) );

	$pacequill_drafts = (bool)get_option('pacequill_drafts');
	$pacequill_pending = (bool)get_option('pacequill_pending');
	$pacequill_publish = (bool)get_option('pacequill_publish');
	$pacequill_cats = get_option('pacequill_cats');
	$pacequill_authors = get_option('pacequill_authors');
	$pacequill_keyword_search = get_option('pacequill_keyword_search');
	$pacequill_batch = (int)get_option('pacequill_batch');
	$pacequill_random = (bool)get_option('pacequill_random');
	$pacequill_recycle = (bool)get_option('pacequill_recycle');
	$pacequill_recycle_new = (bool)get_option('pacequill_recycle_new');
	$pacequill_recycle_min = (int)get_option('pacequill_recycle_min');
	$pacequill_recycle_min_time = get_option('pacequill_recycle_min_time');
	$pacequill_recycle_onthisday = (bool)get_option('pacequill_recycle_onthisday');
	$pacequill_post_types = get_option('pacequill_post_types');

	$pacequill_max_per_day = get_option('pacequill_max_per_day');
	$pacequill_num_day = explode(",", get_option('pacequill_num_day')); # example: 4,2 = today the 4th of the month, 2 posts already published today

	$today = wp_date( 'd', current_time( 'timestamp', true ) );

	/* translators: %1$s: stored day-count data; %2$d: current day of the month. */
	if ($pacequill_debug) pacequill_write_log( sprintf( __( 'DEBUG: pacequill_num_day stats are %1$s and today is day %2$d.', 'pacequill-post-scheduler' ), wp_json_encode( $pacequill_num_day ), $today ) );

	if ($pacequill_num_day[0] && $pacequill_num_day[0] != $today) # if new day, reset num
		$day_num = (int) 0;
	else
		$day_num = isset($pacequill_num_day[1]) ? (int) $pacequill_num_day[1] : (int) 0;

	if ($pacequill_max_per_day && $day_num >= $pacequill_max_per_day) {
		/* translators: %1$s: configured daily maximum; %2$s: current day of the month. */
		if ($pacequill_debug) pacequill_write_log( sprintf( __( 'DEBUG: Reached maximum number of published/recycled posts (%1$s) for day %2$s, no post check will occur.', 'pacequill-post-scheduler' ), $pacequill_max_per_day, $today ) );
		return;
	}

	// set up the basic post query
	$post_types = explode(',', $pacequill_post_types);

	$args = array(
		'posts_per_page' 	=> $pacequill_batch,
		'cat' 			=> $pacequill_cats,
		'author'		=> $pacequill_authors,
		'post_type' 		=> $post_types,
		'ignore_sticky_posts'	=> true
	);

	$post_statuses = array();
        if ($pacequill_drafts == TRUE)
		$post_statuses[] = 'draft';
        if ($pacequill_pending == TRUE)
		$post_statuses[] = 'pending';
        if ($pacequill_publish == TRUE) {
		$post_statuses[] = 'publish';
		// can't use date_filter because it would affect drafts/pending as well. get all posts and check below
		if ($pacequill_recycle_min) 
			$args['posts_per_page'] = -1;
	}

	$results = null;
        if (!empty($post_statuses))  {
		$args['post_status'] = $post_statuses;
	}
	$args['order'] = "ASC";
       	if ($pacequill_random == TRUE) $args['orderby'] = "rand";

        if (!empty($pacequill_keyword_search))  {
		$args['s'] = $pacequill_keyword_search;
	}

	$args = pacequill_filter('eligible_query', $args);

	if ( ! empty( $args['post_status'] ) ) {
		/* translators: %s: the eligible-post query arguments. */
		if ($pacequill_debug) pacequill_write_log( sprintf( __( 'DEBUG: eligible posts WP_Query %s', 'pacequill-post-scheduler' ), wp_json_encode( $args ) ) );
		$results = new WP_Query($args);
		$num_results = isset( $results->post_count ) ? $results->post_count : 0;
		/* translators: %s: number of matching posts. */
		if ($pacequill_debug) pacequill_write_log( sprintf( __( 'DEBUG: found %s results.', 'pacequill-post-scheduler' ), $num_results ) );
	}

	// if no eligible post types checked or no results, check if we should recycle posts instead
	if ( ( !$results || !$results->have_posts() ) && $pacequill_recycle == TRUE) {	
		if ($pacequill_debug) pacequill_write_log( __('DEBUG: no eligible posts, entering Recycle Posts Mode.', 'pacequill-post-scheduler') );
		// Here we CAN use date_query because we're only checking for published posts
		if ($pacequill_recycle_min) {
			if ( $pacequill_recycle_onthisday ) { // make sure onthisday doesn't recycle today's post(s)
				$before = $pacequill_recycle_min . ' days ago';
			}
			else {
				$before = $pacequill_recycle_min . ' ' . $pacequill_recycle_min_time . ' ago';
			}
			$args['date_query'] = array(
					'before' => $before
			);
		}
		if ( $pacequill_recycle_onthisday ) {
			$today = getdate();
			$otd_args = array(
				'month' => $today['mon'],
				'day'	=> $today['mday']
			);
			$args['date_query'] = array_merge( isset( $args['date_query'] ) ? $args['date_query'] : array(), $otd_args );
		}
		$args['post_status'] = "publish";
		$args['orderby'] = "post_date";
		$args['order'] = "ASC";
		$args = pacequill_filter('recycle_query', $args);
		/* translators: %s: the recycle-post query arguments. */
		if ($pacequill_debug) pacequill_write_log( sprintf( __( 'DEBUG: recycle posts WP_Query %s', 'pacequill-post-scheduler' ), wp_json_encode( $args ) ) );
		$results = new WP_Query($args);
		/* translators: %s: number of recyclable posts. */
		if ($pacequill_debug) pacequill_write_log( sprintf( __( 'DEBUG: found %s results.', 'pacequill-post-scheduler' ), $results->post_count ) );
	}

	if ( $results && $results->have_posts() ) {
		// cycle through results and update
		$cnt = $min_age = 0;
        	if ($pacequill_publish == TRUE && $pacequill_recycle_min ) { // our special case to check
			// get min age and compare it against 'now' - post publish time in loop below 
			if ($pacequill_recycle_min_time == 'seconds')
				$min_age = $pacequill_recycle_min;
			else if ($pacequill_recycle_min_time == 'hours')
				$min_age = $pacequill_recycle_min * 60 * 60;
			else if ($pacequill_recycle_min_time == 'days')
				$min_age = $pacequill_recycle_min * 60 * 60 * 24;
		}
		while ($results->have_posts() && $cnt < $pacequill_batch) {
			$results->the_post();
			/* translators: %s: title of the post being processed. */
			if ($pacequill_debug) pacequill_write_log( sprintf( __( 'DEBUG: processing post %s', 'pacequill-post-scheduler' ), get_the_title() ) );
			$id = get_the_ID();
			$status = get_post_status($id);
			$title = get_the_title($id);
			if ($min_age && $status == "publish") { // our special case to check
				$now_date = current_time("timestamp");
				$post_date = get_the_date('r');
				$post_date = strtotime($post_date);
				$diff = $now_date - $post_date;
				if ($diff <= $min_age) { // this post not aged enough to recycle
					if ($pacequill_debug) pacequill_write_log( __('DEBUG: this post has not aged enough to recycle.', 'pacequill-post-scheduler') );
					continue;
				}
			}

			$update = array();
			$update['ID'] = $id;
			$update['post_status'] = 'publish';
			$update['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp', true ) );
			$update['post_date'] = get_date_from_gmt($update['post_date_gmt']);

        		update_option('pacequill_updating', true);

			if ($status == "publish") {
				// save post as draft first
				if ( true == $pacequill_recycle_new ) {
				$as_new = array( 'ID' => $id, 'post_status' => 'draft' );
				kses_remove_filters();
				$return = wp_update_post($as_new, true);
				kses_init_filters();
				if ( is_wp_error( $return ) ) {
					/* translators: %s: WordPress error message. */
					pacequill_write_log( sprintf( __( 'ERROR: wp_update_post returned %s', 'pacequill-post-scheduler' ), $return->get_error_message() ) );
					continue;
				}
				/* translators: %s: the post update arguments. */
				if ($pacequill_debug) pacequill_write_log( sprintf( __( 'DEBUG: wp_update_post (as new) %s', 'pacequill-post-scheduler' ), wp_json_encode( $as_new ) ) );
				}

				$update = pacequill_filter('recycle_post', $update);
			}
			else
				$update = pacequill_filter('update_post', $update);
			/* translators: %s: the post update arguments. */
			if ($pacequill_debug) pacequill_write_log( sprintf( __( 'DEBUG: wp_update_post %s', 'pacequill-post-scheduler' ), wp_json_encode( $update ) ) );
			kses_remove_filters();
			$return = wp_update_post($update, true);
			kses_init_filters();

        		update_option('pacequill_updating', false);

			if ( is_wp_error( $return ) ) {
				/* translators: %s: WordPress error message. */
				pacequill_write_log( sprintf( __( 'ERROR: wp_update_post returned %s', 'pacequill-post-scheduler' ), $return->get_error_message() ) );
				continue;
			}

			if ($status == "publish")
				/* translators: %1$d: post ID; %2$s: post title. */
				$str = sprintf ( __( "POST id %1\$d RECYCLED: '%2\$s'", 'pacequill-post-scheduler' ), $id, $title );
			else
				/* translators: %1$s: post status; %2$d: post ID; %3$s: post title. */
				$str = sprintf ( __( "%1\$s POST id %2\$d PUBLISHED : '%3\$s'", 'pacequill-post-scheduler' ), $status, $id, $title );
			pacequill_write_log( $str );
			$cnt++;
			$day_num = (int) $day_num + 1;
			if ($pacequill_max_per_day && $day_num >= $pacequill_max_per_day) {
				/* translators: %1$s: configured daily maximum; %2$s: current day of the month. */
				if ($pacequill_debug) pacequill_write_log( sprintf( __( 'DEBUG: Reached maximum number of published/recycled posts (%1$s) for day %2$s.', 'pacequill-post-scheduler' ), $pacequill_max_per_day, $today ) );
				break;
			}

		}
		if ($cnt < $pacequill_batch && $day_num < $pacequill_max_per_day ) // only happens for special case check
			pacequill_write_log( __("PaceQuill check - Unable to find eligible posts to publish/recycle.", 'pacequill-post-scheduler' ) );
		else { // update pacequill_num_day
			$pacequill_num_day = wp_date( 'd', current_time( 'timestamp', true ) ) . "," . $day_num;
        		update_option('pacequill_num_day', $pacequill_num_day);
		}
	}
	else if ( ! empty( $args['post_status'] ) && 'publish' === $args['post_status'] ) {
		pacequill_write_log( __("PaceQuill check - Unable to find posts to recycle.", 'pacequill-post-scheduler' ) );
	}
	else {
		pacequill_write_log( __("PaceQuill check - Unable to find eligible posts to publish.", 'pacequill-post-scheduler' ) );
	}

	if ( $pacequill_debug ) {
		$scheduledtime = wp_next_scheduled('pacequill_auto_post_hook');
		$formatscheduledtime = wp_date( 'Y-m-d H:i:s', $scheduledtime ) . " " . get_option( 'timezone_string' );
		/* translators: %s: the next scheduled date and time. */
		pacequill_write_log( sprintf( __( 'DEBUG: wp_next_scheduled for %s.', 'pacequill-post-scheduler' ), $formatscheduledtime ) );
	}
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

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

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

add_action( 'publish_post', 'pacequill_check_for_restart', 10, 2 );

function pacequill_check_for_restart( $post_id, $post ) {
	// don't restart if post already published
	if ( $post->post_date != $post->post_modified ) return;	

	if (get_option('pacequill_enabled') == FALSE) return;
	if (get_option('pacequill_restart') == FALSE) return;
	if (get_option('pacequill_updating') == TRUE) return;
	pacequill_schedule_event(1);
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////
?>
