<?php
/**
 * PaceQuill's WP-Cron event lifecycle.
 *
 * @package PaceQuillPostScheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'wp_loaded', 'pacequill_heartbeat' );
add_filter( 'cron_schedules', 'pacequill_set_next_schedule', 99 );
add_action( 'transition_post_status', 'pacequill_check_for_restart', 10, 3 );

function pacequill_time_seconds( $value, $unit, $default = 0 ) {
	$units  = array( 'days' => DAY_IN_SECONDS, 'hours' => HOUR_IN_SECONDS, 'seconds' => 1 );
	$factor = is_string( $unit ) ? ( $units[ $unit ] ?? 1 ) : 1;

	if ( ! is_scalar( $value ) || ! preg_match( '/^\s*(\d+)(?:\s*-\s*(\d+))?\s*$/D', (string) $value, $matches ) ) {
		return $default;
	}

	$minimum = (int) $matches[1];
	$maximum = isset( $matches[2] ) ? (int) $matches[2] : $minimum;

	if ( $minimum > intdiv( PHP_INT_MAX - time(), $factor ) || $maximum > intdiv( PHP_INT_MAX - time(), $factor ) ) {
		return $default;
	}

	if ( $minimum === $maximum ) {
		return $minimum * $factor;
	}

	return wp_rand( min( $minimum, $maximum ) * $factor, max( $minimum, $maximum ) * $factor );
}

function pacequill_check_interval() {
	$interval = pacequill_time_seconds( get_option( 'pacequill_next', '24' ), get_option( 'pacequill_next_time', 'hours' ) );
	return $interval > 0 ? $interval : DAY_IN_SECONDS;
}

function pacequill_set_next_schedule( $schedules ) {
	// WordPress may still reschedule a recurring event installed by an older version.
	if ( get_option( 'pacequill_enabled' ) ) {
		$schedules['pacequill_schedule'] = array(
			'interval' => pacequill_check_interval(),
			'display'  => __( 'PaceQuill Post Scheduler Check', 'pacequill-post-scheduler' ),
		);
	}

	return $schedules;
}

/**
 * Prevent overlapping PaceQuill workers. The database releases the lock when the
 * connection closes, including when a cron PHP process is killed.
 */
function pacequill_schedule_lock( $acquire ) {
	global $wpdb;

	$name = 'pacequill_' . md5( DB_NAME . ':' . $wpdb->options );
	if ( $acquire ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session lock.
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session lock.
	$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
}

/**
 * Use the existing hook with one event per check so each delay starts when
 * WordPress actually runs the previous check.
 */
function pacequill_queue_check( $timestamp, $previous = false ) {
	$hook = 'pacequill_auto_post_hook';

	if ( $previous && false === wp_clear_scheduled_hook( $hook ) ) {
		pacequill_write_log( __( 'Error: PaceQuill could not remove its previous scheduled check.', 'pacequill-post-scheduler' ) );
		return false;
	}

	if ( wp_schedule_single_event( $timestamp, $hook ) ) {
		return true;
	}

	if ( $previous ) {
		wp_schedule_single_event( $previous->timestamp, $hook );
	}

	pacequill_write_log( __( 'Error: WordPress could not save the next PaceQuill check.', 'pacequill-post-scheduler' ) );
	return false;
}

function pacequill_schedule_event( $restart = false ) {
	if ( ! pacequill_migration_ready() || ! get_option( 'pacequill_enabled' ) || ! pacequill_schedule_lock( true ) ) {
		return false;
	}

	try {
		$delay = $restart
			? pacequill_check_interval()
			: pacequill_time_seconds( get_option( 'pacequill_start_delay', 0 ), get_option( 'pacequill_delay_time', 'seconds' ) );

		return pacequill_queue_check( time() + $delay, wp_get_scheduled_event( 'pacequill_auto_post_hook' ) );
	} finally {
		pacequill_schedule_lock( false );
	}
}

function pacequill_heartbeat() {
	if ( ! get_option( 'pacequill_enabled' ) || ! pacequill_migration_ready() ) {
		return;
	}

	$event = wp_get_scheduled_event( 'pacequill_auto_post_hook' );
	if ( $event && ! $event->schedule ) {
		return;
	}

	if ( ! pacequill_schedule_lock( true ) ) {
		return;
	}

	try {
		$event = wp_get_scheduled_event( 'pacequill_auto_post_hook' );
		if ( ! $event || $event->schedule ) {
			// Preserve the existing due time when upgrading from a recurring check.
			pacequill_queue_check( $event ? $event->timestamp : time(), $event );
		}
	} finally {
		pacequill_schedule_lock( false );
	}
}

function pacequill_auto_post() {
	if ( ! get_option( 'pacequill_enabled' ) || ! pacequill_migration_ready() ) {
		return;
	}

	$debug = pacequill_debug_enabled();
	if ( ! pacequill_schedule_lock( true ) ) {
		if ( $debug ) {
			pacequill_write_log( __( 'PaceQuill check skipped: the scheduler lock was unavailable.', 'pacequill-post-scheduler' ) );
		}
		return;
	}

	try {
		$now   = time();
		$event = wp_get_scheduled_event( 'pacequill_auto_post_hook' );

		// Cron removes the dispatched event before calling us. A future single
		// event means a different request has already queued the next check.
		if ( $event && ! $event->schedule && $event->timestamp > $now ) {
			return;
		}

		if ( $debug ) {
			pacequill_write_log( __( 'PaceQuill cron check started.', 'pacequill-post-scheduler' ) );
		}

		$allowed = pacequill_time_check( $now );
		$opening = $allowed ? null : pacequill_next_opening( $now + 1 );
		pacequill_queue_check( $opening ?? $now + pacequill_check_interval(), $event );
		if ( $allowed ) {
			pacequill_publish_batch( $now );
		} elseif ( $debug ) {
			pacequill_write_log( __( 'PaceQuill skipped publishing because the current time is outside the allowed dates or hours.', 'pacequill-post-scheduler' ) );
		}
		pacequill_check_log_size();
	} finally {
		pacequill_schedule_lock( false );
	}
}

function pacequill_check_for_restart( $new_status, $old_status, $post ) {
	if ( 'publish' !== $new_status || 'publish' === $old_status || doing_action( 'pacequill_auto_post_hook' ) ) {
		return;
	}

	$types = explode( ',', (string) get_option( 'pacequill_post_types', 'post' ) );
	if ( get_option( 'pacequill_restart' ) && in_array( $post->post_type, $types, true ) ) {
		pacequill_schedule_event( true );
	}
}
