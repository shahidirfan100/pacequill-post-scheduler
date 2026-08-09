<?php
/**
 * Plugin Name: Auto Post Scheduler
 * Description: Publishes posts or recycles old posts at specified time intervals automatically.
 * Version: 2.3
 * Released: August 9, 2026
 * Author: Shahid Irfan
 * License: GPL2
 * Text Domain: auto-post-scheduler
 * Domain Path: /lang
 **/

define('AUTOPOSTSCHEDULER_VERSION', '2.3');
define('AUTOPOSTSCHEDULER_DB_VERSION', '1.0');

defined('ABSPATH') or die ("Oops! This is a WordPress plugin and should not be called directly.\n");

register_activation_hook( __FILE__, 'aps_activation' );
register_deactivation_hook( __FILE__, 'aps_deactivation' );

add_action('admin_init', 'aps_admin_init' );
add_action('admin_menu', 'aps_add_options');
add_action('plugins_loaded', 'aps_plugin_init');
add_action('aps_auto_post_hook', 'aps_auto_post');

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

function aps_admin_init() {
	wp_register_style( 'apsStyleSheet', plugins_url('auto-post-scheduler.css', __FILE__), array(), AUTOPOSTSCHEDULER_VERSION );
	wp_register_script( 'apsAdminScript', plugins_url('auto-post-scheduler.js', __FILE__), array(), AUTOPOSTSCHEDULER_VERSION, true );
}

function aps_add_options() {
        if (function_exists('add_options_page')) {
                $page = add_options_page(__('Auto Post Scheduler Options', 'auto-post-scheduler' ), __('Auto Post Scheduler', 'auto-post-scheduler' ), 'manage_options', 'auto-post-scheduler', 'aps_options_page');
		add_action( 'admin_print_styles-' . $page, 'aps_options_styles' );
		add_action( 'admin_print_scripts-' . $page, 'aps_options_scripts' );
        }
}

function aps_plugin_init() {
	$plugin_dir = basename(dirname(__FILE__)) . '/lang';
	// Bundled translations are retained for self-hosted installations.
	// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound
	load_plugin_textdomain( 'auto-post-scheduler', false, $plugin_dir );

	// check for plugin update which requires separate check for any db install/changes
	if ( get_option( 'aps_db_version' ) != AUTOPOSTSCHEDULER_DB_VERSION ) { // database has changed
		aps_db_install();
	}
}

function aps_db_install() {
	global $wpdb;

	include_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

	$wpdb->suppress_errors( false );
	$wpdb->show_errors();

	$charset_collate = '';  // Set default charset and collation
	if ( ! empty( $wpdb->charset ) ) {
		$charset_collate = "DEFAULT CHARACTER SET {$wpdb->charset}";
	}
	if ( ! empty( $wpdb->collate ) )  {
		$charset_collate .= " COLLATE {$wpdb->collate}";
	}

	$table_name = $wpdb->prefix . 'aps_log';
	$sql = "CREATE TABLE $table_name (
                        id int(11) unsigned NOT NULL AUTO_INCREMENT,
                        date datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
                        msg text NOT NULL,
                        level tinyint(2) unsigned NOT NULL,
                        UNIQUE KEY id (id)
	) $charset_collate;";

	dbDelta( $sql );

	update_option( 'aps_db_version', AUTOPOSTSCHEDULER_DB_VERSION );

	$wpdb->hide_errors();
	$wpdb->suppress_errors( true );
}

function aps_options_styles() {
	wp_enqueue_style('apsStyleSheet');
}

function aps_options_scripts() {
	wp_enqueue_script('apsAdminScript');
}

function aps_activation() {
	add_option('aps_enabled', FALSE);
	add_option('aps_next', '24');
	add_option('aps_next_time', __('hours', 'auto-post-scheduler' ) );
	add_option('aps_start_delay', 0);
	add_option('aps_delay_time', __('seconds', 'auto-post-scheduler' ) );
	add_option('aps_cats', '');
	add_option('aps_authors', '');
	add_option('aps_keyword_search', '');
	add_option('aps_drafts', FALSE);
	add_option('aps_pending', TRUE);
	add_option('aps_publish', FALSE);
	add_option('aps_random', FALSE);
	add_option('aps_recycle', FALSE);
	add_option('aps_recycle_new', FALSE);
	add_option('aps_recycle_min', '7');
	add_option('aps_recycle_min_time', __('days', 'auto-post-scheduler' ) );
	add_option('aps_recycle_onthisday', FALSE);
	add_option('aps_batch', 1);
	add_option('aps_post_types', 'post');
	add_option('aps_hours_mon', '');
	add_option('aps_hours_tue', '');
	add_option('aps_hours_wed', '');
	add_option('aps_hours_thu', '');
	add_option('aps_hours_fri', '');
	add_option('aps_hours_sat', '');
	add_option('aps_hours_sun', '');
	add_option('aps_debug', 'FALSE');
	add_option('aps_excludes', '');
	add_option('aps_max_per_day', '0');
	add_option('aps_num_day', '0,0');
	add_option('aps_restart', FALSE);
	add_option('aps_db_version', "0.0" );
}

function aps_deactivation() {
        wp_clear_scheduled_hook('aps_auto_post_hook');
        update_option('aps_enabled', FALSE);
}


///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

function aps_schedule_event( $restart = 0 ) {
	if ( FALSE == get_option('aps_enabled') ) {	// APS is not enabled - do nothing
		return;
	}
	wp_clear_scheduled_hook('aps_auto_post_hook');
	if ( $restart )
		$timesecs = aps_time_seconds(get_option('aps_next'),get_option('aps_next_time'));
	else
		$timesecs = aps_time_seconds(get_option('aps_start_delay'),get_option('aps_delay_time'));

	$timestamp = time() + $timesecs;
	$schedules = wp_get_schedules();

	if ( ! is_numeric( $timestamp ) || $timestamp <= 0 ) {
		/* translators: %s: the calculated schedule timestamp. */
		$str = sprintf( __( 'Timestamp (%s) must be a positive integer.', 'auto-post-scheduler' ), $timestamp );
	}
	else if ( !isset( $schedules['aps_schedule'] ) ) {
		$str = __("Could not find schedule entry for 'aps_schedule'. Another plugin removed this entry with the 'cron_schedules' filter.", 'auto-post-scheduler' );
	}
	else if ( wp_schedule_event( time() + $timesecs, 'aps_schedule', 'aps_auto_post_hook' ) !== FALSE ) {
		if ( $restart )
			$str = null;
		else
			$str = __("Auto Post Scheduler Enabled!", 'auto-post-scheduler' );
	}
	else {
		$str = __("wp_schedule_event() failed. Another plugin disallowed this event with the 'schedule_event' filter.", 'auto-post-scheduler' );
	}
	if ( $str ) aps_write_log( $str );
	$aps_debug = get_option('aps_debug');
	if ( $aps_debug ) {
		$scheduledtime = wp_next_scheduled('aps_auto_post_hook');
		$formatscheduledtime = wp_date( 'Y-m-d H:i:s', $scheduledtime ) . " " . get_option( 'timezone_string' );
		/* translators: %s: the next scheduled date and time. */
		aps_write_log( sprintf( __( 'DEBUG: First wp_next_scheduled for %s.', 'auto-post-scheduler' ), $formatscheduledtime ) );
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
function aps_get_post_text( $key, $default = '' ) {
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
function aps_get_post_choice( $key, $allowed, $default ) {
	$value = aps_get_post_text( $key, $default );

	return in_array( $value, $allowed, true ) ? $value : $default;
}

/**
 * Get a non-negative integer submitted from the options form.
 *
 * @param string $key     Form field name.
 * @param int    $default Default value.
 * @return int
 */
function aps_get_post_int( $key, $default = 0 ) {
	$value = aps_get_post_text( $key, (string) $default );

	return '' === $value ? $default : absint( $value );
}

/**
 * Sanitize a schedule value while retaining the supported "2-4" range format.
 *
 * @param string $key     Form field name.
 * @param string $default Default value.
 * @return string
 */
function aps_get_post_schedule_value( $key, $default ) {
	$value = aps_get_post_text( $key, $default );
	$value = preg_replace( '/[^0-9\s-]/', '', $value );

	return '' === trim( $value ) ? $default : trim( $value );
}

/**
 * Get a comma-separated list of IDs from either a multi-select or text field.
 *
 * @param string $key Form field name.
 * @return string
 */
function aps_get_post_ids( $key ) {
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
function aps_get_post_type_keys( $key ) {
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

function aps_options_page() {

	if ( ! current_user_can( 'manage_options' ) ) {
                ?><div id="message" class="error"><p><strong>
		<?php esc_html_e('You do not have permission to manage options.', 'auto-post-scheduler' );?>
            	</strong></p></div><?php
		return;
	}

	if ( ! empty( $_POST ) ) {
		check_admin_referer( 'aps_options_page', 'aps_nonce' );
	}

	if ( isset( $_POST['enable_auto_post_scheduler'] ) ) {

                ?><div id="message" class="updated fade"><p><strong><?php

                update_option('aps_enabled', TRUE);
		$str = aps_schedule_event();
                echo esc_html( $str );

		?></strong></p></div><?php

		} elseif ( isset( $_POST['disable_auto_post_scheduler'] ) ) {

                ?><div id="message" class="updated fade"><p><strong><?php

                update_option('aps_enabled', FALSE);
                wp_clear_scheduled_hook('aps_auto_post_hook');
                $str = __("Auto Post Scheduler Disabled!", 'auto-post-scheduler' );
                echo esc_html( $str );
		aps_write_log( $str );

            ?></strong></p></div><?php

        } elseif ( isset( $_POST['update_options'] ) ) {

                ?><div id="message" class="updated fade"><p><strong><?php

		$submitted_next = aps_get_post_schedule_value( 'aps_next', '24' );
		$submitted_next_time = aps_get_post_choice( 'aps_next_time', array( 'seconds', 'hours', 'days' ), 'hours' );

		if ( $submitted_next !== (string) get_option( 'aps_next' ) )
			$new_schedule = 1;
		else if ( $submitted_next_time !== get_option( 'aps_next_time' ) )
			$new_schedule = 1;
		else
			$new_schedule = 0;

		$sn = $submitted_next;
		if ( (int) $sn <= 0 ) $sn = 24;	// if improperly set, put back to default 24
                update_option('aps_next', $sn);

                update_option('aps_next_time', $submitted_next_time);
                update_option('aps_start_delay', aps_get_post_int( 'aps_start_delay' ));
                update_option('aps_delay_time', aps_get_post_choice( 'aps_delay_time', array( 'seconds', 'hours', 'days' ), 'seconds' ));
                update_option('aps_cats', aps_get_post_ids( 'aps_cats' ) );
                update_option('aps_authors', aps_get_post_ids( 'aps_authors' ) );
                update_option('aps_keyword_search', aps_get_post_text( 'aps_keyword_search' ));
                update_option('aps_drafts', isset($_POST['aps_drafts']) ? TRUE : FALSE);
                update_option('aps_pending', isset($_POST['aps_pending']) ? TRUE : FALSE);
                update_option('aps_publish', isset($_POST['aps_publish']) ? TRUE : FALSE);
                update_option('aps_random', isset($_POST['aps_random']) ? TRUE : FALSE);
                update_option('aps_recycle', isset($_POST['aps_recycle']) ? TRUE : FALSE);
                update_option('aps_recycle_new', isset($_POST['aps_recycle_new']) ? TRUE : FALSE);
                update_option('aps_recycle_min', aps_get_post_int( 'aps_recycle_min' ));
                update_option('aps_recycle_min_time', aps_get_post_choice( 'aps_recycle_min_time', array( 'seconds', 'hours', 'days' ), 'days' ));
                update_option('aps_recycle_onthisday', isset($_POST['aps_recycle_onthisday']) ? TRUE : FALSE);
                update_option('aps_batch', aps_get_post_int( 'aps_batch', 1 ));
                update_option('aps_post_types', aps_get_post_type_keys( 'aps_post_types' ) );
                update_option('aps_hours_mon', aps_get_post_text( 'aps_hours_mon' ));
                update_option('aps_hours_tue', aps_get_post_text( 'aps_hours_tue' ));
                update_option('aps_hours_wed', aps_get_post_text( 'aps_hours_wed' ));
                update_option('aps_hours_thu', aps_get_post_text( 'aps_hours_thu' ));
                update_option('aps_hours_fri', aps_get_post_text( 'aps_hours_fri' ));
                update_option('aps_hours_sat', aps_get_post_text( 'aps_hours_sat' ));
                update_option('aps_hours_sun', aps_get_post_text( 'aps_hours_sun' ));
                update_option('aps_excludes', aps_get_post_text( 'aps_excludes' ));
                update_option('aps_debug', isset($_POST['aps_debug']) ? TRUE : FALSE);
                update_option('aps_max_per_day', aps_get_post_int( 'aps_max_per_day' ));
                update_option('aps_restart', isset($_POST['aps_restart']) ? TRUE : FALSE);
                update_option('aps_max_log', aps_get_post_int( 'aps_max_log', 1000 ));

                if (get_option('aps_enabled') == TRUE && $new_schedule) {
                	$str = __( "Options Saved! New Auto Post Schedule time will be used after next auto post check.", 'auto-post-scheduler' );
                	echo esc_html( $str );
                	aps_write_log( $str );
                }
		else
                	echo esc_html__( 'Options Saved!', 'auto-post-scheduler' );

            ?></strong></p></div><?php

        } elseif ( isset( $_POST['clear_log'] ) ) {
		global $wpdb;
		if( current_user_can( 'manage_options' ) ) {
			$table_name = esc_sql( $wpdb->prefix . 'aps_log' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . $table_name . ' WHERE id >= %d', 0 ) );
		}
        }

        ?>

        <div class='wrap aps'>

        <h2><?php esc_html_e( 'Auto Post Scheduler', 'auto-post-scheduler' );?> v<?php echo esc_html( AUTOPOSTSCHEDULER_VERSION ); ?></h2>

        <form method="post" action="<?php echo esc_url( admin_url( 'options-general.php?page=auto-post-scheduler' ) ); ?>">
        <?php wp_nonce_field( 'aps_options_page', 'aps_nonce' ); ?>

        <h3><?php esc_html_e( 'Current Status:', 'auto-post-scheduler' );?> <?php echo esc_html( (get_option('aps_enabled') == TRUE) ? __('Enabled', 'auto-post-scheduler' ) : __('Disabled', 'auto-post-scheduler' ) ); ?></h3>

        <?php if (get_option('aps_enabled') == TRUE) { 
	
                echo "<div class='aps-schedule'>" . esc_html__( 'Current server time:', 'auto-post-scheduler' ) . "</div>";
                echo esc_html( wp_date( 'Y-m-d H:i:s' ) . " " . get_option( 'timezone_string' ) );
                $scheduledtime = wp_next_scheduled('aps_auto_post_hook');
		if ($scheduledtime) {
                	$formatscheduledtime = wp_date( 'Y-m-d H:i:s', $scheduledtime ) . " " . get_option( 'timezone_string' );
                	echo "<br /><div class='aps-schedule'>" . esc_html__( 'Next auto post check:', 'auto-post-scheduler' ) . "</div>";
	                	echo esc_html( $formatscheduledtime );
		}
		else {
			echo "<br />" . esc_html__( 'Error: aps_auto_post_hook not scheduled, likely another plugin misuse of cron_schedules. See FAQ. (Trying to reset...)', 'auto-post-scheduler' );
			echo esc_html( aps_schedule_event() );
		}
                echo "<br/>";
        ?>
                <input type="submit" name="disable_auto_post_scheduler" value="<?php esc_html_e('Disable Auto Post Scheduler', 'auto-post-scheduler' ); ?> &raquo;" />
        <?php } else { ?>
                <input type="submit" name="enable_auto_post_scheduler" value="<?php esc_html_e('Enable Auto Post Scheduler', 'auto-post-scheduler' ); ?> &raquo;" />
        <?php } ?>

	<h4>
	<?php esc_html_e("This plugin will schedule 'auto post checks' to publish new posts and/or recycle old posts automatically.", 'auto-post-scheduler' ); ?>
	</h4>

        <fieldset class="options">
	<h3><?php esc_html_e('Auto Post Scheduler Options', 'auto-post-scheduler' );?></h3>

        <table width="100%" border="0" cellspacing="0" cellpadding="6">

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Auto Post Schedule', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="aps_next" type="text" size="10" value="<?php echo esc_attr( get_option('aps_next') ); ?>"/>
		<?php 
			$seccheck=$hrscheck=$dayscheck="";
			if (get_option('aps_next_time') == 'days') $dayscheck = "checked";
			else if (get_option('aps_next_time') == 'hours') $hrscheck = "checked";
			else $seccheck = "checked";
		?>
		<input name="aps_next_time" type="radio" value="seconds" <?php echo esc_attr( $seccheck ); ?>><?php esc_html_e('seconds', 'auto-post-scheduler' );?></input>
		<input name="aps_next_time" type="radio" value="hours" <?php echo esc_attr( $hrscheck ); ?>><?php esc_html_e('hours', 'auto-post-scheduler' );?></input>
		<input name="aps_next_time" type="radio" value="days" <?php echo esc_attr( $dayscheck ); ?>><?php esc_html_e('days', 'auto-post-scheduler' );?></input>
                <br /><?php echo wp_kses_post( __( 'Time or time range between each auto post check.<br>This is roughly how often WordPress cron will wake up APS to check these rules.<br>Example: 2-4 means a random time between 2 and 4 of the time unit selected will be used for each check.', 'auto-post-scheduler' ) );?> 
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Restart on Publish?', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input type="checkbox" name="aps_restart" value="checkbox" <?php if (get_option('aps_restart')) echo "checked='checked'"; ?>/> <?php esc_html_e('If checked, posts published manually or by other plugins will also reset the next scheduler check time.', 'auto-post-scheduler' );?> 
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Start Scheduling Delay', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="aps_start_delay" type="text" size="10" value="<?php echo esc_attr( get_option('aps_start_delay') ); ?>"/>
		<?php 
			$seccheck=$hrscheck=$dayscheck="";
			if (get_option('aps_delay_time') == 'days') $dayscheck = "checked";
			else if (get_option('aps_delay_time') == 'hours') $hrscheck = "checked";
			else $seccheck = "checked";
		?>
		<input name="aps_delay_time" type="radio" value="seconds" <?php echo esc_attr( $seccheck ); ?>><?php esc_html_e('seconds', 'auto-post-scheduler' );?></input>
		<input name="aps_delay_time" type="radio" value="hours" <?php echo esc_attr( $hrscheck ); ?>><?php esc_html_e('hours', 'auto-post-scheduler' );?></input>
		<input name="aps_delay_time" type="radio" value="days" <?php echo esc_attr( $dayscheck ); ?>><?php esc_html_e('days', 'auto-post-scheduler' );?></input>
                <br /><?php esc_html_e('Time delay before the first auto post check when scheduler is Enabled.', 'auto-post-scheduler' );?>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Limit check to these Post Type(s)', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
		<?php $aps_post_types = get_option( 'aps_post_types', 'post' ); $aps_post_types = explode( ",", $aps_post_types ); ?>
		<select name="aps_post_types[]" size="5" multiple class='aps-block' >
		<?php foreach ( get_post_types( array( 'public' => true ), 'names' ) as $post_type ) { ?>
			<option value="<?php echo esc_attr( $post_type );?>" <?php echo in_array( $post_type, $aps_post_types, true ) ? "selected='selected'" : "" ?>><?php echo esc_html( $post_type ); ?></option>
		<?php } ?>
		</select>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Limit check to posts in these Categories', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
		<?php $aps_cats = get_option( 'aps_cats', '' ); $aps_cats = explode( ",", $aps_cats ); ?>
		<select name="aps_cats[]" size="5" multiple class='aps-block' >
		<?php foreach ( get_categories( array( 'orderby' => 'name', 'order' => 'ASC', 'hide_empty' => 0 ) ) as $post_cat ) { ?>
			<option value="<?php echo esc_attr( $post_cat->term_id );?>" <?php echo in_array( (string) $post_cat->term_id, $aps_cats, true ) ? "selected='selected'" : "" ?>><?php echo esc_html( $post_cat->name ); ?></option>
		<?php } ?>
		</select>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Limit check to posts from these Authors', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
		<?php 
			$aps_authors = get_option( 'aps_authors', '' ); 

			$roles = array( 'publish_posts' );
			foreach( wp_roles()->roles as $role_slug => $role ) {
			    if( ! empty( $role['capabilities']['publish_posts'] ) ) {
				$roles[] = $role_slug;
				}
			}
			$args = apply_filters( 'aps_get_users_args', array( 'role__in' => $roles, 'fields' => array('id', 'display_name' ) ) );

			$user_query = new WP_User_Query( $args );

			// if more than 100 users, just show a select box instead
			if ( $user_query->get_total() > apply_filters( 'aps_get_users_max', 100 ) ) { 
?>
					<input name="aps_authors" type="text" size="20" value="<?php echo esc_attr( $aps_authors ); ?>"/> (User IDs seperated by commas)
			<?php }

			else { 
				$users = $user_query->get_results();
				$aps_authors = explode( ",", $aps_authors );
			?>
		<select name="aps_authors[]" size="5" multiple class='aps-block' >
		<?php foreach ( $users as $post_user ) { ?>
			<option value="<?php echo esc_attr( $post_user->ID );?>" <?php echo in_array( (string) $post_user->ID, $aps_authors, true ) ? "selected='selected'" : "" ?>><?php echo esc_html( $post_user->display_name ); ?></option>
		<?php } ?>
		</select>
			<?php } ?>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Limit check to posts with keyword search', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="aps_keyword_search" type="text" size="60" value="<?php echo esc_attr( get_option('aps_keyword_search') ); ?>"/> 
		<br>
		<?php esc_html_e('Prepending a term with a hyphen will exclude posts matching that term.', 'auto-post-scheduler' );?>
		<br>
		<?php esc_html_e('Eg, \'pillow -sofa\' will return posts containing \'pillow\' but not \'sofa\'.', 'auto-post-scheduler' );?>
	</td>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Limit checks on certain Day(s) to', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
		<div class='aps-limitday'><strong><em><?php esc_html_e('Mondays', 'auto-post-scheduler' );?></em></strong></div><?php esc_html_e('Time range(s)', 'auto-post-scheduler' );?>
                <input name="aps_hours_mon" type="text" size="20" value="<?php echo esc_attr( get_option('aps_hours_mon') ); ?>"/> <?php esc_html_e('in 24-hour format', 'auto-post-scheduler' );?>
		<br />
		<div class='aps-limitday'><strong><em><?php esc_html_e('Tuesdays', 'auto-post-scheduler' );?></em></strong></div><?php esc_html_e('Time range(s)', 'auto-post-scheduler' );?>
                <input name="aps_hours_tue" type="text" size="20" value="<?php echo esc_attr( get_option('aps_hours_tue') ); ?>"/> <?php esc_html_e('in 24-hour format', 'auto-post-scheduler' );?>
		<br />
		<div class='aps-limitday'><strong><em><?php esc_html_e('Wednesdays', 'auto-post-scheduler' );?></em></strong></div><?php esc_html_e('Time range(s)', 'auto-post-scheduler' );?>
                <input name="aps_hours_wed" type="text" size="20" value="<?php echo esc_attr( get_option('aps_hours_wed') ); ?>"/> <?php esc_html_e('in 24-hour format', 'auto-post-scheduler' );?>
		<br />
		<div class='aps-limitday'><strong><em><?php esc_html_e('Thursdays', 'auto-post-scheduler' );?></em></strong></div><?php esc_html_e('Time range(s)', 'auto-post-scheduler' );?>
                <input name="aps_hours_thu" type="text" size="20" value="<?php echo esc_attr( get_option('aps_hours_thu') ); ?>"/> <?php esc_html_e('in 24-hour format', 'auto-post-scheduler' );?>
		<br />
		<div class='aps-limitday'><strong><em><?php esc_html_e('Fridays', 'auto-post-scheduler' );?></em></strong></div><?php esc_html_e('Time range(s)', 'auto-post-scheduler' );?>
                <input name="aps_hours_fri" type="text" size="20" value="<?php echo esc_attr( get_option('aps_hours_fri') ); ?>"/> <?php esc_html_e('in 24-hour format', 'auto-post-scheduler' );?>
		<br />
		<div class='aps-limitday'><strong><em><?php esc_html_e('Saturdays', 'auto-post-scheduler' );?></em></strong></div><?php esc_html_e('Time range(s)', 'auto-post-scheduler' );?>
                <input name="aps_hours_sat" type="text" size="20" value="<?php echo esc_attr( get_option('aps_hours_sat') ); ?>"/> <?php esc_html_e('in 24-hour format', 'auto-post-scheduler' );?>
		<br />
		<div class='aps-limitday'><strong><em><?php esc_html_e('Sundays', 'auto-post-scheduler' );?></em></strong></div><?php esc_html_e('Time range(s)', 'auto-post-scheduler' );?>
                <input name="aps_hours_sun" type="text" size="20" value="<?php echo esc_attr( get_option('aps_hours_sun') ); ?>"/> <?php esc_html_e('in 24-hour format', 'auto-post-scheduler' );?>
                <br /><?php esc_html_e('Separate allowed hours with dashes and commas. Example: 0400-1230, 1500-2100', 'auto-post-scheduler' );?>
                <br /><?php esc_html_e('If left blank, all times for that day are allowed for auto post checks.', 'auto-post-scheduler' );?>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Do not Schedule on Dates', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="aps_excludes" type="text" size="60" value="<?php echo esc_attr( get_option('aps_excludes') ); ?>"/>
                <br /><?php echo wp_kses_post( __( 'Separate exclusion dates with commas. Recognized formats: d-m-Y, d-m, M, d. <br/>Examples: 25-12-2015 (Dec 25th of 2015), 25-12 (every Dec 25th), Dec (all of December), and 25 (25th of every month).', 'auto-post-scheduler' ) );?>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Eligible Post Statuses?', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input type="checkbox" name="aps_drafts" value="checkbox" <?php if (get_option('aps_drafts')) echo "checked='checked'"; ?>/> <?php esc_html_e('Drafts. If checked, drafts will be checked for posting.', 'auto-post-scheduler' );?><br /> 
                <input type="checkbox" name="aps_pending" value="checkbox" <?php if (get_option('aps_pending')) echo "checked='checked'"; ?>/> <?php esc_html_e('Pending. If checked, pending posts will be checked for posting.', 'auto-post-scheduler' );?><br /> 
                <input type="checkbox" name="aps_publish" value="checkbox" <?php if (get_option('aps_publish')) echo "checked='checked'"; ?>/> <?php esc_html_e('Publish. If checked, published posts will be checked for posting/recycling. This disables Recycle Posts Mode.', 'auto-post-scheduler' );?><br /> 
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Pick Random Eligible Post(s)?', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input type="checkbox" name="aps_random" value="checkbox" <?php if (get_option('aps_random')) echo "checked='checked'"; ?>/> <?php esc_html_e('If checked, random eligible posts will be chosen.', 'auto-post-scheduler' );?> <br /><?php esc_html_e('If not checked, the oldest eligible posts will be posted/recycled first.', 'auto-post-scheduler' );?>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Recycle Posts Mode?', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input type="checkbox" name="aps_recycle" value="checkbox" <?php if (get_option('aps_recycle')) echo "checked='checked'"; ?>/> <?php esc_html_e('If checked, the oldest published posts will be recycled if there are no eligible posts.', 'auto-post-scheduler' );?> 
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Recycle Posts as New?', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input type="checkbox" name="aps_recycle_new" value="checkbox" <?php if (get_option('aps_recycle_new')) echo "checked='checked'"; ?>/> <?php echo wp_kses_post( __( 'If checked, recycled posts will be re-saved as "publish" to trigger any hooks. If not, only the post date is changed to NOW. <br>This is useful if using another plugin or code that "does something" when a post is published.', 'auto-post-scheduler' ) );?> 
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Minimum Recycle Age', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="aps_recycle_min" type="text" size="10" value="<?php echo esc_attr( get_option('aps_recycle_min') ); ?>"/>
		<?php 
			$seccheck=$hrscheck=$dayscheck="";
			$armt = get_option('aps_recycle_min_time');
			if ( $armt == 'days') $dayscheck = "checked";
			else if ($armt == 'hours') $hrscheck = "checked";
			else $seccheck = "checked";
		?>
		<input name="aps_recycle_min_time" type="radio" value="seconds" <?php echo esc_attr( $seccheck ); ?>><?php esc_html_e('seconds', 'auto-post-scheduler' );?></input>
		<input name="aps_recycle_min_time" type="radio" value="hours" <?php echo esc_attr( $hrscheck ); ?>><?php esc_html_e('hours', 'auto-post-scheduler' );?></input>
		<input name="aps_recycle_min_time" type="radio" value="days" <?php echo esc_attr( $dayscheck ); ?>><?php esc_html_e('days', 'auto-post-scheduler' );?></input>
                <br /><?php esc_html_e('Published posts must be older than this to be recycled.', 'auto-post-scheduler' );?>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Recycle Only On This Day?', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input type="checkbox" name="aps_recycle_onthisday" value="checkbox" <?php if (get_option('aps_recycle_onthisday')) echo "checked='checked'"; ?>/> <?php echo wp_kses_post( __( 'On This Day is the special case of only recycling posts made the same day and month in history.<br>For example if the date is January 1st, this will only recycle posts made on January 1st of previous years.', 'auto-post-scheduler' ) );?> 
        </td></tr>


        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Number of Posts', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="aps_batch" type="text" size="10" value="<?php echo esc_attr( get_option('aps_batch') ); ?>"/>
                <br /><?php esc_html_e('The number of eligible posts to publish OR number of published posts to recycle as new at each auto post check', 'auto-post-scheduler' );?>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Max Posts per Day', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="aps_max_per_day" type="text" size="10" value="<?php echo esc_attr( get_option('aps_max_per_day') ); ?>"/>
                <br /><?php esc_html_e('The maximum number of posts APS will publish or recycle each day. Enter 0 for no limit.', 'auto-post-scheduler' );?>
        </td></tr>


        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Max Log Messages', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input name="aps_max_log" type="text" size="10" value="<?php echo esc_attr( get_option('aps_max_log', 1000) ); ?>"/>
        </td></tr>

        <tr valign="top"><td width="25%" align="right">
                <strong><?php esc_html_e('Debug Mode?', 'auto-post-scheduler' );?></strong>
        </td><td align="left">
                <input type="checkbox" name="aps_debug" value="checkbox" <?php if (get_option('aps_debug')) echo "checked='checked'"; ?>/> <?php esc_html_e('Will display extra debug information to the log.', 'auto-post-scheduler' );?> 
        </td></tr>

        </table>
        </fieldset>

        <div class="submit" class="aps-center">
                <input type="submit" name="update_options" value="<?php esc_html_e('Update options', 'auto-post-scheduler'); ?> &raquo;" />
                <input type="submit" name="clear_log" value="<?php esc_html_e('Clear Log Messages', 'auto-post-scheduler'); ?>" />
        </div>

        </form>


        <p/>
        <h2><?php esc_html_e('Auto Post Scheduler Log Messages', 'auto-post-scheduler' );?></h2>
        <div class='aps-text' id='aps-log-messages'>
		<?php aps_show_log(); ?>
        </div>
	</div>
<?php
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

function aps_time_seconds($num,$timeperiod) {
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

function aps_heartbeat() { // absolutely ensure our aps event is still scheduled!
    if ( FALSE == get_option('aps_enabled') ) {	// APS is not enabled - do nothing
	return;
    }
    if ( wp_next_scheduled( 'aps_auto_post_hook' ) ) { // event hook exists - do nothing
	return;
    }
    // some other code/plugin has stomped our event hook! reset
    aps_write_log( "Notice! APS enabled but 'aps_auto_post_hook' mysteriously removed by another plugin. Resetting..." );
    aps_schedule_event();
}
add_action('wp_head', 'aps_heartbeat');

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

function aps_set_next_schedule($schedules) {	// add custom time when to check for next auto post
    if ( FALSE == get_option('aps_enabled') ) { // APS is not enabled - do nothing
	return $schedules;
    }

    $timesecs = aps_time_seconds(get_option('aps_next'),get_option('aps_next_time'));
    $schedules['aps_schedule'] = array(
        'interval' => $timesecs, 'display' => 'Auto Post Scheduler Check'
    );
    return $schedules;
}
add_filter('cron_schedules', 'aps_set_next_schedule', 99);

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

function aps_time_check() { // check if there are day/hour limits
	$aps_debug = get_option('aps_debug');

	$aps_excludes = get_option('aps_excludes');
	if (!empty($aps_excludes)) {
		$unique_date = wp_date( 'd-m-Y' );
		$yearly_date = wp_date( 'd-m' );
		$month = wp_date( 'M' );
		$day = wp_date( 'd' );
		$exclude_dates = explode(",",$aps_excludes);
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
				if ($aps_debug) aps_write_log( sprintf( __( 'DEBUG: today matches excluded %1$s %2$s, no post check will occur.', 'auto-post-scheduler' ), $s, $date ) );
				return 0;
			}
		}
	}

	$today = strtolower( wp_date( 'D' ) );
	$aps_hours = get_option('aps_hours_' . $today);

	if ($aps_hours == '0') { // 0 = no posts for this day
		/* translators: %s: day of the week. */
		if ($aps_debug) aps_write_log( sprintf( __( 'DEBUG: 0 found for %s, no post check will occur.', 'auto-post-scheduler' ), $today ) );
		return 0;
	}
	if (!empty($aps_hours)) {
		$time = wp_date( 'Hi' );
		$ranges = explode(",",$aps_hours);
		foreach($ranges as $range) {
			$range = preg_replace('/\s+/', '', $range );
			$hours = explode("-",$range);
			if ( count( $hours ) != 2 ) {
				/* translators: %1$s: day name; %2$s: invalid time range. */
				aps_write_log( sprintf ( __( 'Error: %1$s time range of %2$s not recognized.', 'auto-post-scheduler' ), wp_date( 'l' ), $range ) );
				continue;
			}
			if ( ! is_numeric( $hours[0] ) ) {
				/* translators: %1$s: day name; %2$s: invalid time value. */
				aps_write_log( sprintf ( __( "Error: %1\$s time range '%2\$s' is not an integer.", 'auto-post-scheduler' ), wp_date( 'l' ), $hours[0] ) );
			}
			if ( ! is_numeric( $hours[1] ) ) {
				/* translators: %1$s: day name; %2$s: invalid time value. */
				aps_write_log( sprintf ( __( "Error: %1\$s time range '%2\$s' is not an integer.", 'auto-post-scheduler' ), wp_date( 'l' ), $hours[1] ) );
			}
			if ($hours[0] <= $time && $time <= $hours[1]) {
				return 1;
			}
		}
		/* translators: %1$s: current time; %2$s: day; %3$s: range start; %4$s: range end. */
		if ($aps_debug) aps_write_log( sprintf( __( 'DEBUG: current time %1$s is not in allowed time range for %2$s (%3$s - %4$s), no post check will occur.', 'auto-post-scheduler' ), $time, $today, $hours[0], $hours[1] ) );
		return 0;
	}
return 1;
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

function verify_cron_event() {
	$crons = get_option( 'cron' );
	if ( ! is_array( $crons ) ) {
		return 1;
	}
	$events = 0;
	$hook = 'aps_auto_post_hook';
	foreach ( $crons as $timestamp => $cron ) {
		if ( isset( $cron[$hook] ) ) {
			$events++;
		}
	}
	if ( $events > 1 ) {    // only 1 event should be scheduled for the hook. slow db issue/bug?
		// clear all hook events
		wp_clear_scheduled_hook( $hook );

		// set a fresh event 
		wp_schedule_event( time(), 'aps_schedule', 'aps_auto_post_hook' );

		aps_write_log( "CRON: {$hook} hook had {$events} events scheduled (probable reason: database too slow/timed out when WordPress sets events). Resetting." );
		return 0;
	}
	return 1;
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

// Does the actual work:
function aps_auto_post() {

	aps_check_log_size();

	$aps_enabled = (bool)get_option('aps_enabled');
	if ($aps_enabled == FALSE) return;

	if (!verify_cron_event()) return;
	if (!aps_time_check()) return;

	$aps_debug = get_option('aps_debug');

	if ($aps_debug) aps_write_log( __( 'DEBUG: aps_auto_post_hook triggered, looking for eligible posts...', 'auto-post-scheduler' ) );

	$aps_drafts = (bool)get_option('aps_drafts');
	$aps_pending = (bool)get_option('aps_pending');
	$aps_publish = (bool)get_option('aps_publish');
	$aps_cats = get_option('aps_cats');
	$aps_authors = get_option('aps_authors');
	$aps_keyword_search = get_option('aps_keyword_search');
	$aps_batch = (int)get_option('aps_batch');
	$aps_random = (bool)get_option('aps_random');
	$aps_recycle = (bool)get_option('aps_recycle');
	$aps_recycle_new = (bool)get_option('aps_recycle_new');
	$aps_recycle_min = (int)get_option('aps_recycle_min');
	$aps_recycle_min_time = get_option('aps_recycle_min_time');
	$aps_recycle_onthisday = (bool)get_option('aps_recycle_onthisday');
	$aps_post_types = get_option('aps_post_types');

	$aps_max_per_day = get_option('aps_max_per_day');
	$aps_num_day = explode(",", get_option('aps_num_day')); # example: 4,2 = today the 4th of the month, 2 posts already published today

	$today = wp_date( 'd', current_time( 'timestamp', true ) );

	/* translators: %1$s: stored day-count data; %2$d: current day of the month. */
	if ($aps_debug) aps_write_log( sprintf( __( 'DEBUG: aps_num_day stats are %1$s and today is day %2$d.', 'auto-post-scheduler' ), wp_json_encode( $aps_num_day ), $today ) );

	if ($aps_num_day[0] && $aps_num_day[0] != $today) # if new day, reset num
		$day_num = (int) 0;
	else
		$day_num = isset($aps_num_day[1]) ? (int) $aps_num_day[1] : (int) 0;

	if ($aps_max_per_day && $day_num >= $aps_max_per_day) {
		/* translators: %1$s: configured daily maximum; %2$s: current day of the month. */
		if ($aps_debug) aps_write_log( sprintf( __( 'DEBUG: Reached maximum number of published/recycled posts (%1$s) for day %2$s, no post check will occur.', 'auto-post-scheduler' ), $aps_max_per_day, $today ) );
		return;
	}

	// set up the basic post query
	$post_types = explode(',', $aps_post_types);

	$args = array(
		'posts_per_page' 	=> $aps_batch,
		'cat' 			=> $aps_cats,
		'author'		=> $aps_authors,
		'post_type' 		=> $post_types,
		'ignore_sticky_posts'	=> true
	);

	$post_statuses = array();
        if ($aps_drafts == TRUE)
		$post_statuses[] = 'draft';
        if ($aps_pending == TRUE)
		$post_statuses[] = 'pending';
        if ($aps_publish == TRUE) {
		$post_statuses[] = 'publish';
		// can't use date_filter because it would affect drafts/pending as well. get all posts and check below
		if ($aps_recycle_min) 
			$args['posts_per_page'] = -1;
	}

	$results = null;
        if (!empty($post_statuses))  {
		$args['post_status'] = $post_statuses;
	}
	$args['order'] = "ASC";
       	if ($aps_random == TRUE) $args['orderby'] = "rand";

        if (!empty($aps_keyword_search))  {
		$args['s'] = $aps_keyword_search;
	}

	$args = apply_filters('aps_eligible_query', $args);

	if ( ! empty( $args['post_status'] ) ) {
		/* translators: %s: the eligible-post query arguments. */
		if ($aps_debug) aps_write_log( sprintf( __( 'DEBUG: eligible posts WP_Query %s', 'auto-post-scheduler' ), wp_json_encode( $args ) ) );
		$results = new WP_Query($args);
		$num_results = isset( $results->post_count ) ? $results->post_count : 0;
		/* translators: %s: number of matching posts. */
		if ($aps_debug) aps_write_log( sprintf( __( 'DEBUG: found %s results.', 'auto-post-scheduler' ), $num_results ) );
	}

	// if no eligible post types checked or no results, check if we should recycle posts instead
	if ( ( !$results || !$results->have_posts() ) && $aps_recycle == TRUE) {	
		if ($aps_debug) aps_write_log( __('DEBUG: no eligible posts, entering Recycle Posts Mode.', 'auto-post-scheduler') );
		// Here we CAN use date_query because we're only checking for published posts
		if ($aps_recycle_min) {
			if ( $aps_recycle_onthisday ) { // make sure onthisday doesn't recycle today's post(s)
				$before = $aps_recycle_min . ' days ago';
			}
			else {
				$before = $aps_recycle_min . ' ' . $aps_recycle_min_time . ' ago';
			}
			$args['date_query'] = array(
					'before' => $before
			);
		}
		if ( $aps_recycle_onthisday ) {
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
		$args = apply_filters('aps_recycle_query', $args);
		/* translators: %s: the recycle-post query arguments. */
		if ($aps_debug) aps_write_log( sprintf( __( 'DEBUG: recycle posts WP_Query %s', 'auto-post-scheduler' ), wp_json_encode( $args ) ) );
		$results = new WP_Query($args);
		/* translators: %s: number of recyclable posts. */
		if ($aps_debug) aps_write_log( sprintf( __( 'DEBUG: found %s results.', 'auto-post-scheduler' ), $results->post_count ) );
	}

	if ( $results && $results->have_posts() ) {
		// cycle through results and update
		$cnt = $min_age = 0;
        	if ($aps_publish == TRUE && $aps_recycle_min ) { // our special case to check
			// get min age and compare it against 'now' - post publish time in loop below 
			if ($aps_recycle_min_time == 'seconds')
				$min_age = $aps_recycle_min;
			else if ($aps_recycle_min_time == 'hours')
				$min_age = $aps_recycle_min * 60 * 60;
			else if ($aps_recycle_min_time == 'days')
				$min_age = $aps_recycle_min * 60 * 60 * 24;
		}
		while ($results->have_posts() && $cnt < $aps_batch) {
			$results->the_post();
			/* translators: %s: title of the post being processed. */
			if ($aps_debug) aps_write_log( sprintf( __( 'DEBUG: processing post %s', 'auto-post-scheduler' ), get_the_title() ) );
			$id = get_the_ID();
			$status = get_post_status($id);
			$title = get_the_title($id);
			if ($min_age && $status == "publish") { // our special case to check
				$now_date = current_time("timestamp");
				$post_date = get_the_date('r');
				$post_date = strtotime($post_date);
				$diff = $now_date - $post_date;
				if ($diff <= $min_age) { // this post not aged enough to recycle
					if ($aps_debug) aps_write_log( __('DEBUG: this post has not aged enough to recycle.', 'auto-post-scheduler') );
					continue;
				}
			}

			$update = array();
			$update['ID'] = $id;
			$update['post_status'] = 'publish';
			$update['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp', true ) );
			$update['post_date'] = get_date_from_gmt($update['post_date_gmt']);

        		update_option('aps_updating', true);

			if ($status == "publish") {
				// save post as draft first
				if ( true == $aps_recycle_new ) {
				$as_new = array( 'ID' => $id, 'post_status' => 'draft' );
				kses_remove_filters();
				$return = wp_update_post($as_new, true);
				kses_init_filters();
				if ( is_wp_error( $return ) ) {
					/* translators: %s: WordPress error message. */
					aps_write_log( sprintf( __( 'ERROR: wp_update_post returned %s', 'auto-post-scheduler' ), $return->get_error_message() ) );
					continue;
				}
				/* translators: %s: the post update arguments. */
				if ($aps_debug) aps_write_log( sprintf( __( 'DEBUG: wp_update_post (as new) %s', 'auto-post-scheduler' ), wp_json_encode( $as_new ) ) );
				}

				$update = apply_filters('aps_recycle_post', $update);
			}
			else
				$update = apply_filters('aps_update_post', $update);
			/* translators: %s: the post update arguments. */
			if ($aps_debug) aps_write_log( sprintf( __( 'DEBUG: wp_update_post %s', 'auto-post-scheduler' ), wp_json_encode( $update ) ) );
			kses_remove_filters();
			$return = wp_update_post($update, true);
			kses_init_filters();

        		update_option('aps_updating', false);

			if ( is_wp_error( $return ) ) {
				/* translators: %s: WordPress error message. */
				aps_write_log( sprintf( __( 'ERROR: wp_update_post returned %s', 'auto-post-scheduler' ), $return->get_error_message() ) );
				continue;
			}

			if ($status == "publish")
				/* translators: %1$d: post ID; %2$s: post title. */
				$str = sprintf ( __( "POST id %1\$d RECYCLED: '%2\$s'", 'auto-post-scheduler' ), $id, $title );
			else
				/* translators: %1$s: post status; %2$d: post ID; %3$s: post title. */
				$str = sprintf ( __( "%1\$s POST id %2\$d PUBLISHED : '%3\$s'", 'auto-post-scheduler' ), $status, $id, $title );
			aps_write_log( $str );
			$cnt++;
			$day_num = (int) $day_num + 1;
			if ($aps_max_per_day && $day_num >= $aps_max_per_day) {
				/* translators: %1$s: configured daily maximum; %2$s: current day of the month. */
				if ($aps_debug) aps_write_log( sprintf( __( 'DEBUG: Reached maximum number of published/recycled posts (%1$s) for day %2$s.', 'auto-post-scheduler' ), $aps_max_per_day, $today ) );
				break;
			}

		}
		if ($cnt < $aps_batch && $day_num < $aps_max_per_day ) // only happens for special case check
			aps_write_log( __("APS check - Unable to find eligible posts to publish/recycle.", 'auto-post-scheduler' ) );
		else { // update aps_num_day
			$aps_num_day = wp_date( 'd', current_time( 'timestamp', true ) ) . "," . $day_num;
        		update_option('aps_num_day', $aps_num_day);
		}
	}
	else if ( ! empty( $args['post_status'] ) && 'publish' === $args['post_status'] ) {
		aps_write_log( __("APS check - Unable to find posts to recycle.", 'auto-post-scheduler' ) );
	}
	else {
		aps_write_log( __("APS check - Unable to find eligible posts to publish.", 'auto-post-scheduler' ) );
	}

	if ( $aps_debug ) {
		$scheduledtime = wp_next_scheduled('aps_auto_post_hook');
		$formatscheduledtime = wp_date( 'Y-m-d H:i:s', $scheduledtime ) . " " . get_option( 'timezone_string' );
		/* translators: %s: the next scheduled date and time. */
		aps_write_log( sprintf( __( 'DEBUG: wp_next_scheduled for %s.', 'auto-post-scheduler' ), $formatscheduledtime ) );
	}
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

function aps_write_log($msg)
{
	        global $wpdb;
                $table_name = $wpdb->prefix . 'aps_log';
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
function aps_check_log_size() {
	global $wpdb;

	// first, check log size
	$table_name = esc_sql( $wpdb->prefix . 'aps_log' );
	$max = (int) get_option( 'aps_max_log', 1000 );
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
function aps_show_log() {
	global $wpdb;

	aps_check_log_size();

	$table_name = esc_sql( $wpdb->prefix . 'aps_log' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	$log = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $table_name . ' WHERE id >= %d ORDER BY id', 0 ), ARRAY_A );
	if ( ! is_array( $log ) || empty( $log ) ) {
		esc_html_e( 'No entries.', 'auto-post-scheduler' );
		return;
	}

	foreach ( $log as $logline ) {
		$output = '';
		$date = esc_html( $logline['date'] );
		$message = esc_html( $logline['msg'] );
		if ( $logline['level'] == 0 )           $output .= "<span class='aps-error'>{$date}</span>";
		else if ( $logline['level'] == 1 )      $output .= "<span class='aps-critical'>{$date}</span>";
		else $output .= "<span class='aps-date'>{$date}</span>";
		$output .= " - <span class='aps-msg'>{$message}</span>";
		$output .= "<br>\n";
		echo wp_kses_post( $output );
	}
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

add_filter('plugin_action_links', 'aps_plugin_action_links', 10, 2);

function aps_plugin_action_links($links, $file) {
    static $this_plugin;

    if (!$this_plugin) {
        $this_plugin = plugin_basename(__FILE__);
    }

    if ($file == $this_plugin) {
		$settings_link = '<a href="' . esc_url( admin_url( 'admin.php?page=auto-post-scheduler' ) ) . '">' . esc_html__( 'Settings', 'auto-post-scheduler' ) . '</a>';
        array_unshift($links, $settings_link);
    }

    return $links;
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////

add_action( 'publish_post', 'check_for_restart', 10, 2 );

function check_for_restart( $post_id, $post ) {
	// don't restart if post already published
	if ( $post->post_date != $post->post_modified ) return;	

	if (get_option('aps_enabled') == FALSE) return;
	if (get_option('aps_restart') == FALSE) return;
	if (get_option('aps_updating') == TRUE) return;
	aps_schedule_event(1);
}

///////////////////////////////////////////////////////////////////////////////////////////////////////////////////
?>
