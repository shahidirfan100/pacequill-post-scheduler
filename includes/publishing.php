<?php
/**
 * Publishing rules, post selection, and batch updates.
 *
 * @package PaceQuillPostScheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function pacequill_day_windows( $date, $log_invalid = false ) {
	$excluded = array_map( 'trim', explode( ',', (string) get_option( 'pacequill_excludes', '' ) ) );
	$today    = array( $date->format( 'd-m-Y' ), $date->format( 'd-m' ), $date->format( 'M' ), wp_date( 'M', $date->getTimestamp() ), $date->format( 'd' ) );
	if ( array_intersect( array_map( 'strtolower', $excluded ), array_map( 'strtolower', $today ) ) ) {
		return array();
	}

	$weekday = strtolower( $date->format( 'D' ) );
	$hours   = trim( (string) get_option( 'pacequill_hours_' . $weekday, '' ) );
	if ( '' === $hours ) {
		return array( array( 0, 2400 ) );
	}
	if ( '0' === $hours ) {
		return array();
	}

	$windows = array();
	foreach ( explode( ',', $hours ) as $range ) {
		if ( preg_match( '/^\s*(\d{1,4})\s*-\s*(\d{1,4})\s*$/D', $range, $matches )
			&& (int) $matches[1] <= 2359 && (int) $matches[2] <= 2400
			&& (int) $matches[1] % 100 < 60 && (int) $matches[2] % 100 < 60
			&& (int) $matches[1] <= (int) $matches[2] ) {
			$windows[] = array( (int) $matches[1], (int) $matches[2] );
		} elseif ( $log_invalid ) {
			/* translators: %1$s: day of the week. %2$s: invalid time range. */
			pacequill_write_log( sprintf( __( 'Error: Invalid publishing hours for %1$s (%2$s).', 'pacequill-post-scheduler' ), wp_date( 'l', $date->getTimestamp() ), trim( $range ) ) );
		}
	}

	return $windows;
}

function pacequill_time_check( $timestamp ) {
	$date = new DateTimeImmutable( '@' . $timestamp );
	$date = $date->setTimezone( wp_timezone() );
	$time = (int) $date->format( 'Hi' );

	foreach ( pacequill_day_windows( $date, true ) as list( $start, $end ) ) {
		if ( $start <= $time && $time <= $end ) {
			return true;
		}
	}

	return false;
}

/**
 * If cron arrived outside a window, retry at the next opening within the week.
 */
function pacequill_next_opening( $timestamp ) {
	$date = new DateTimeImmutable( '@' . $timestamp );
	$date = $date->setTimezone( wp_timezone() );

	for ( $offset = 0; $offset <= 7; ++$offset ) {
		$next = null;
		$time = (int) $date->format( 'Hi' );
		foreach ( pacequill_day_windows( $date ) as list( $start, $end ) ) {
			if ( $start <= $time && $time <= $end ) {
				return $date->getTimestamp();
			}
			if ( $time < $start ) {
				$opening = $date->setTime( intdiv( $start, 100 ), $start % 100 );
				if ( $opening->format( 'Y-m-d' ) === $date->format( 'Y-m-d' ) && (int) $opening->format( 'Hi' ) <= $end ) {
					$next = null === $next ? $opening->getTimestamp() : min( $next, $opening->getTimestamp() );
				}
			}
		}
		if ( null !== $next ) {
			return $next;
		}
		$date = $date->modify( 'tomorrow' );
	}

	return null;
}

function pacequill_recycle_date_query( $timestamp ) {
	$age_seconds = pacequill_time_seconds( get_option( 'pacequill_recycle_min', 7 ), get_option( 'pacequill_recycle_min_time', 'days' ) );
	$date_query  = array();

	if ( $age_seconds ) {
		$date_query[] = array( 'column' => 'post_date_gmt', 'before' => gmdate( 'Y-m-d H:i:s', $timestamp - $age_seconds ) );
	}

	if ( get_option( 'pacequill_recycle_onthisday' ) ) {
		$now = new DateTimeImmutable( '@' . $timestamp );
		$now = $now->setTimezone( wp_timezone() );

		$date_query[] = array(
			'month'  => (int) $now->format( 'n' ),
			'day'    => (int) $now->format( 'j' ),
			'before' => array( 'year' => (int) $now->format( 'Y' ) ),
		);
	}

	return $date_query;
}

/**
 * Apply an age restriction to published posts in a mixed-status query.
 * Drafts and pending posts remain eligible regardless of their dates.
 */
function pacequill_query_eligible_posts( $args, $recycle_dates ) {
	if ( empty( $args['post_status'] ) ) {
		return array();
	}

	$query = new WP_Query();
	$where = static function ( $sql, $current_query ) use ( $query, $recycle_dates ) {
		global $wpdb;

		if ( $query === $current_query && $recycle_dates ) {
			$dates = new WP_Date_Query( $recycle_dates );
			$sql  .= " AND ({$wpdb->posts}.post_status <> 'publish' OR (1=1" . $dates->get_sql() . '))';
		}

		return $sql;
	};

	add_filter( 'posts_where', $where, 10, 2 );
	try {
		return $query->query( $args );
	} finally {
		remove_filter( 'posts_where', $where, 10 );
	}
}

function pacequill_daily_count( $timestamp ) {
	$count = explode( ',', (string) get_option( 'pacequill_num_day', '0,0' ), 2 );
	// Older versions stored a day of the month instead of a full date.
	$keys = array( wp_date( 'Y-m-d', $timestamp ), wp_date( 'd', $timestamp ), wp_date( 'j', $timestamp ) );
	return in_array( $count[0], $keys, true ) ? max( 0, (int) ( $count[1] ?? 0 ) ) : 0;
}

function pacequill_publish_batch( $timestamp ) {
	$today   = wp_date( 'Y-m-d', $timestamp );
	$day_num = pacequill_daily_count( $timestamp );
	$maximum = max( 0, (int) get_option( 'pacequill_max_per_day', 0 ) );
	$batch   = max( 1, (int) get_option( 'pacequill_batch', 1 ) );
	if ( $maximum ) {
		$batch = min( $batch, $maximum - $day_num );
	}
	if ( $batch <= 0 ) {
		if ( pacequill_debug_enabled() ) {
			/* translators: %s: daily publishing limit. */
			pacequill_write_log( sprintf( __( 'PaceQuill skipped publishing because the daily limit of %s was reached.', 'pacequill-post-scheduler' ), number_format_i18n( $maximum ) ) );
		}
		return;
	}

	$types = array_intersect( explode( ',', (string) get_option( 'pacequill_post_types', 'post' ) ), get_post_types( array( 'public' => true ) ) );
	if ( ! $types ) {
		pacequill_write_log( __( 'No selected PaceQuill post types are currently registered.', 'pacequill-post-scheduler' ) );
		return;
	}

	$statuses = array_filter(
		array( 'draft' => get_option( 'pacequill_drafts' ), 'pending' => get_option( 'pacequill_pending' ), 'publish' => get_option( 'pacequill_publish' ) )
	);
	$args = array(
		'posts_per_page'      => $batch,
		'no_found_rows'       => true,
		'cat'                 => get_option( 'pacequill_cats', '' ),
		'author'              => get_option( 'pacequill_authors', '' ),
		'post_type'           => array_values( $types ),
		'ignore_sticky_posts' => true,
		'post_status'         => array_keys( $statuses ),
		'orderby'             => array( 'date' => 'ASC', 'ID' => 'ASC' ),
		'order'               => 'ASC',
	);
	if ( get_option( 'pacequill_random' ) ) {
		$args['orderby'] = 'rand';
	}
	$keyword = get_option( 'pacequill_keyword_search' );
	if ( $keyword ) {
		$args['s'] = $keyword;
	}

	$recycle_dates = pacequill_recycle_date_query( $timestamp );
	$args          = pacequill_filter( 'eligible_query', $args );
	$posts         = pacequill_query_eligible_posts( $args, $recycle_dates );

	if ( ! $posts && get_option( 'pacequill_recycle' ) ) {
		$args['date_query']  = $recycle_dates;
		$args['post_status'] = 'publish';
		$args['orderby']     = array( 'date' => 'ASC', 'ID' => 'ASC' );
		$args['order']       = 'ASC';
		$args               = pacequill_filter( 'recycle_query', $args );
		$query              = new WP_Query( $args );
		$posts              = $query->posts;
	}

	if ( pacequill_debug_enabled() ) {
		/* translators: %s: JSON-encoded arguments used to query posts. */
		pacequill_write_log( sprintf( __( 'PaceQuill post selection: %s', 'pacequill-post-scheduler' ), wp_json_encode( $args ) ) );
	}

	if ( ! $posts ) {
		pacequill_write_log( __( 'PaceQuill found no eligible posts to publish or recycle.', 'pacequill-post-scheduler' ) );
		return;
	}

	$published = 0;
	foreach ( $posts as $candidate ) {
		$id   = is_object( $candidate ) ? (int) ( $candidate->ID ?? 0 ) : absint( $candidate );
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || 'future' === $post->post_status || ! pacequill_publish_post( $post ) ) {
			continue;
		}

		++$published;
		++$day_num;
		update_option( 'pacequill_num_day', $today . ',' . $day_num );
		if ( $published >= $batch ) {
			break;
		}
	}
}

function pacequill_publish_post( $post ) {
	$id        = $post->ID;
	$recycling = 'publish' === $post->post_status;
	$as_new    = $recycling && get_option( 'pacequill_recycle_new' );
	$date_gmt  = gmdate( 'Y-m-d H:i:s' );
	$update    = pacequill_filter(
		$recycling ? 'recycle_post' : 'update_post',
		array(
			'ID'            => $id,
			'post_status'   => 'publish',
			'post_date_gmt' => $date_gmt,
			'post_date'     => get_date_from_gmt( $date_gmt ),
		)
	);

	if ( empty( $update['ID'] ) || (int) $update['ID'] !== $id ) {
		pacequill_log_update_failure( $id, false );
		return false;
	}

	if ( $as_new ) {
		$result = pacequill_update_saved_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
		if ( is_wp_error( $result ) || 'draft' !== get_post_status( $id ) ) {
			pacequill_log_update_failure( $id, $result );
			return false;
		}
	}

	try {
		$result = pacequill_update_saved_post( $update );
	} finally {
		if ( $as_new && 'draft' === get_post_status( $id ) ) {
			// Restore a previously public post if the second update failed.
			wp_publish_post( $id );
			$restored = true;
		}
	}

	if ( ! empty( $restored ) || is_wp_error( $result ) || (int) $result !== $id || 'publish' !== get_post_status( $id ) ) {
		pacequill_log_update_failure( $id, $result );
		return false;
	}

	$message = $recycling
		/* translators: %1$d: post ID. %2$s: post title. */
		? __( 'Post %1$d recycled: %2$s', 'pacequill-post-scheduler' )
		/* translators: %1$d: post ID. %2$s: post title. */
		: __( 'Post %1$d published: %2$s', 'pacequill-post-scheduler' );
	pacequill_write_log( sprintf( $message, $id, get_the_title( $id ) ) );

	return true;
}

function pacequill_log_update_failure( $id, $result ) {
	$message = is_wp_error( $result ) ? $result->get_error_message() : __( 'WordPress did not save the requested post status.', 'pacequill-post-scheduler' );
	/* translators: %1$d: post ID. %2$s: reason the update failed. */
	pacequill_write_log( sprintf( __( 'Error updating post %1$d: %2$s', 'pacequill-post-scheduler' ), $id, $message ) );
}

/**
 * Preserve markup already stored by an editor with unfiltered_html.
 */
function pacequill_update_saved_post( $update ) {
	$filters = array();
	foreach ( array( 'content_save_pre', 'excerpt_save_pre', 'content_filtered_save_pre' ) as $hook ) {
		$priority = has_filter( $hook, 'wp_filter_post_kses' );
		if ( false !== $priority ) {
			$filters[ $hook ] = $priority;
			remove_filter( $hook, 'wp_filter_post_kses', $priority );
		}
	}

	try {
		return wp_update_post( $update, true );
	} finally {
		foreach ( $filters as $hook => $priority ) {
			add_filter( $hook, 'wp_filter_post_kses', $priority );
		}
	}
}
