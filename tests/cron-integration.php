<?php
/**
 * Executed by WP-CLI on a disposable WordPress installation.
 */

function pacequill_test_expect( $condition, $description ) {
	if ( ! $condition ) {
		WP_CLI::error( $description );
	}

	WP_CLI::log( 'PASS ' . $description );
}

function pacequill_test_post( $status, $title, $extra = array() ) {
	$id = wp_insert_post(
		array_merge(
			array( 'post_status' => $status, 'post_title' => $title, 'post_content' => 'PaceQuill integration fixture' ),
			$extra
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		WP_CLI::error( $id->get_error_message() );
	}

	return $id;
}

function pacequill_test_clear_check() {
	wp_clear_scheduled_hook( 'pacequill_auto_post_hook' );
	delete_transient( 'doing_cron' );
}

function pacequill_test_make_due() {
	pacequill_test_clear_check();
	if ( ! wp_schedule_single_event( time() - 5, 'pacequill_auto_post_hook' ) ) {
		WP_CLI::error( 'Could not create a due test event.' );
	}
}

function pacequill_test_run_core_cron() {
	// Use the same entry point as an OS cron job, with a fresh WordPress request.
	$php = getenv( 'PACEQUILL_TEST_PHP' ) ?: PHP_BINARY;
	$proc = proc_open( array( $php, ABSPATH . 'wp-cron.php' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $streams );
	if ( ! is_resource( $proc ) ) {
		WP_CLI::error( 'Could not start wp-cron.php.' );
	}

	$output = stream_get_contents( $streams[1] ) . stream_get_contents( $streams[2] );
	fclose( $streams[1] );
	fclose( $streams[2] );
	$exit_code = proc_close( $proc );
	if ( $exit_code || '' !== trim( $output ) ) {
		WP_CLI::error( 'wp-cron.php failed: ' . $output );
	}

	wp_cache_flush();
}

function pacequill_test_settings( $values ) {
	foreach ( $values as $key => $value ) {
		update_option( 'pacequill_' . $key, $value );
	}
}

function pacequill_test_next() {
	return wp_get_scheduled_event( 'pacequill_auto_post_hook' );
}

update_option( 'timezone_string', 'Asia/Karachi' );
pacequill_test_settings(
	array(
		'enabled' => true,
		'drafts' => true,
		'pending' => true,
		'next' => '60',
		'next_time' => 'seconds',
		'start_delay' => 25,
		'delay_time' => 'seconds',
		'batch' => 4,
		'max_per_day' => 2,
		'num_day' => '0,0',
		'post_types' => 'job_listing',
	)
);

$draft = pacequill_test_post( 'draft', 'Imported job', array( 'post_type' => 'job_listing' ) );
$native = pacequill_test_post(
	'future',
	'WordPress scheduled job',
	array( 'post_type' => 'job_listing', 'post_date' => wp_date( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) )
);
$ordinary = pacequill_test_post( 'draft', 'Excluded regular post' );

pacequill_test_clear_check();
pacequill_test_run_core_cron();
pacequill_test_expect( 'publish' === get_post_status( $draft ), 'A server cron request recovers a missing event and publishes the imported draft.' );
pacequill_test_expect( 'future' === get_post_status( $native ) && (bool) wp_next_scheduled( 'publish_future_post', array( $native ) ), 'A future post retains its native WordPress event.' );
pacequill_test_expect( 'draft' === get_post_status( $ordinary ), 'The selected custom post type excludes regular posts.' );
$next = pacequill_test_next();
pacequill_test_expect( $next && ! $next->schedule && $next->timestamp >= time() + 55, 'The next single event uses the configured interval from the actual check.' );

$second = pacequill_test_post( 'pending', 'Second job', array( 'post_type' => 'job_listing' ) );
$third = pacequill_test_post( 'draft', 'Third job', array( 'post_type' => 'job_listing' ) );
pacequill_test_make_due();
pacequill_test_run_core_cron();
pacequill_test_expect( 'publish' === get_post_status( $second ) && 'draft' === get_post_status( $third ), 'A partial batch counts toward the remaining daily limit.' );
pacequill_test_make_due();
pacequill_test_run_core_cron();
pacequill_test_expect( 'draft' === get_post_status( $third ), 'The daily cap blocks subsequent checks until a new site-local day.' );

pacequill_test_settings( array( 'enabled' => false ) );
pacequill_test_clear_check();
pacequill_test_run_core_cron();
pacequill_test_expect( false === pacequill_test_next() && 'draft' === get_post_status( $third ), 'A disabled scheduler leaves drafts alone and queues no events.' );

pacequill_test_settings( array( 'enabled' => true, 'max_per_day' => 0 ) );
pacequill_schedule_event();
$next = pacequill_test_next();
pacequill_test_expect( $next && $next->timestamp >= time() + 20, 'Enabling uses the configured start delay.' );
pacequill_test_run_core_cron();
pacequill_test_expect( 'draft' === get_post_status( $third ), 'Core cron respects the initial delay.' );

pacequill_test_clear_check();
$legacy_due = time() + 15 * MINUTE_IN_SECONDS;
wp_schedule_event( $legacy_due, 'pacequill_schedule', 'pacequill_auto_post_hook' );
pacequill_test_run_core_cron();
$next = pacequill_test_next();
pacequill_test_expect( $next && ! $next->schedule && $legacy_due === $next->timestamp, 'An existing recurring event keeps its due time during upgrade.' );

pacequill_test_settings( array( 'next' => '35-40', 'restart' => true ) );
$manual = pacequill_test_post( 'publish', 'Manually published job', array( 'post_type' => 'job_listing' ) );
$next = pacequill_test_next();
pacequill_test_expect( $next && $next->timestamp >= time() + 33 && $next->timestamp <= time() + 40, 'A manual custom-post publication resets the next check using the configured random range.' );
wp_update_post( array( 'ID' => $manual, 'post_title' => 'Edited published job' ) );
pacequill_test_expect( $next->timestamp === pacequill_test_next()->timestamp, 'An edit to an already published post keeps the next check.' );

$now = current_datetime();
$weekday = strtolower( $now->format( 'D' ) );
pacequill_test_settings( array( 'hours_' . $weekday => '0', 'next' => '86400' ) );
pacequill_test_make_due();
pacequill_test_run_core_cron();
pacequill_test_expect( 'draft' === get_post_status( $third ), 'A closed weekday blocks publication.' );
$next = pacequill_test_next();
pacequill_test_expect( $next && $next->timestamp === $now->modify( 'tomorrow' )->getTimestamp(), 'A blocked check queues the next permitted site-local opening.' );
pacequill_test_settings( array( 'hours_' . $weekday => '', 'excludes' => '01-01, ' . $now->format( 'd-m' ) ) );
pacequill_test_make_due();
pacequill_test_run_core_cron();
pacequill_test_expect( 'draft' === get_post_status( $third ), 'Date exclusions accept comma-separated values with spaces.' );
pacequill_test_settings( array( 'excludes' => '', 'hours_fri' => '0900-0910' ) );

global $wp_locale;
$friday = new DateTimeImmutable( '2026-11-27 09:05:00', wp_timezone() );
$old_abbreviation = $wp_locale->weekday_abbrev['Friday'];
$wp_locale->weekday_abbrev['Friday'] = 'ven.';
pacequill_test_expect( pacequill_time_check( $friday->getTimestamp() ) && ! pacequill_time_check( $friday->modify( '+10 minutes' )->getTimestamp() ), 'Translated weekdays use the same saved site-local hours.' );
$wp_locale->weekday_abbrev['Friday'] = $old_abbreviation;
pacequill_test_settings( array( 'hours_fri' => '', 'restart' => false, 'drafts' => false, 'pending' => false, 'publish' => true, 'recycle_min' => 2, 'recycle_min_time' => 'hours', 'batch' => 1 ) );

$recent_date = gmdate( 'Y-m-d H:i:s', time() - 3 * HOUR_IN_SECONDS / 2 );
$recent = pacequill_test_post( 'publish', 'Too recent', array( 'post_type' => 'job_listing', 'post_date_gmt' => $recent_date, 'post_date' => get_date_from_gmt( $recent_date ) ) );
$old_date = gmdate( 'Y-m-d H:i:s', time() - 6 * HOUR_IN_SECONDS );
$old = pacequill_test_post( 'publish', 'Old enough', array( 'post_type' => 'job_listing', 'post_date_gmt' => $old_date, 'post_date' => get_date_from_gmt( $old_date ) ) );
pacequill_test_make_due();
pacequill_test_run_core_cron();
pacequill_test_expect( $recent_date === get_post( $recent )->post_date_gmt && $old_date !== get_post( $old )->post_date_gmt, 'Minimum recycle age is based on real elapsed time in a non-UTC timezone.' );

pacequill_test_settings( array( 'publish' => false, 'recycle' => true, 'recycle_min' => 0, 'recycle_onthisday' => true, 'recycle_new' => true ) );
$last_year = $now->modify( '-1 year' )->setTime( 12, 0 )->format( 'Y-m-d H:i:s' );
$anniversary = pacequill_test_post( 'publish', 'Anniversary job', array( 'post_type' => 'job_listing', 'post_date' => $last_year ) );
pacequill_test_make_due();
pacequill_test_run_core_cron();
pacequill_test_expect( 'publish' === get_post_status( $anniversary ) && $last_year !== get_post( $anniversary )->post_date, 'On-this-day recycling finds a previous year and republishes it as new.' );
pacequill_test_expect( $recent_date === get_post( $recent )->post_date_gmt, 'On-this-day recycling leaves posts from the current year unchanged.' );

pacequill_test_settings( array( 'drafts' => true, 'recycle' => false, 'recycle_onthisday' => false, 'batch' => 1 ) );
pacequill_test_make_due();
if ( ! pacequill_schedule_lock( true ) ) {
	WP_CLI::error( 'Could not acquire the test lock.' );
}
try {
	pacequill_test_run_core_cron();
	pacequill_test_expect( 'draft' === get_post_status( $third ), 'A second worker skips a check while the first owns the database lock.' );
} finally {
	pacequill_schedule_lock( false );
}
pacequill_test_run_core_cron();
pacequill_test_expect( 'publish' === get_post_status( $third ), 'A later server cron request recovers the skipped event after the lock is released.' );

$editor = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
wp_set_current_user( $editor->ID );
$category = wp_insert_term( 'PaceQuill in scope', 'category' )['term_id'];
$markup = '<iframe src="https://example.test/embed"></iframe>';
$eligible = pacequill_test_post( 'draft', 'Qualified candidate', array( 'post_author' => $editor->ID, 'post_category' => array( $category ), 'post_content' => $markup ) );
$other_category = pacequill_test_post( 'draft', 'Other category', array( 'post_author' => $editor->ID, 'post_content' => $markup ) );
pacequill_test_settings( array( 'post_types' => 'post', 'cats' => (string) $category, 'authors' => (string) $editor->ID, 'keyword_search' => 'Qualified -Excluded' ) );
pacequill_test_make_due();
pacequill_test_run_core_cron();
pacequill_test_expect( 'publish' === get_post_status( $eligible ) && 'draft' === get_post_status( $other_category ), 'Category, author, and keyword rules apply together.' );
pacequill_test_expect( $markup === get_post( $eligible )->post_content, 'Publishing preserves existing editor-saved markup.' );

// Exercise the actual settings form handler with its capability and nonce checks.
$contributor = wp_insert_user( array( 'user_login' => 'pacequill-contributor', 'user_pass' => 'test-contributor', 'display_name' => 'PaceQuill contributor', 'role' => 'contributor' ) );
pacequill_test_expect( ! is_wp_error( $contributor ), 'A contributor account is available for the author selector.' );
pacequill_test_settings( array( 'enabled' => false, 'drafts' => false ) );
pacequill_test_clear_check();
$_POST = array(
	'pacequill_enable_scheduler' => 'Enable',
	'pacequill_nonce'            => wp_create_nonce( 'pacequill_options_page' ),
	'pacequill_start_delay'      => '25',
	'pacequill_delay_time'       => 'seconds',
	'pacequill_drafts'           => 'checkbox',
	'pacequill_post_types'       => array( 'job_listing' ),
);
$_REQUEST = $_POST;
ob_start();
pacequill_options_page();
ob_end_clean();
$_POST = $_REQUEST = array();
$next = pacequill_test_next();
pacequill_test_expect( get_option( 'pacequill_drafts' ) && 'job_listing' === get_option( 'pacequill_post_types' ) && $next && $next->timestamp >= time() + 24, 'Enabling from the settings form saves edited draft eligibility, post type and start delay.' );

$_POST = array(
	'pacequill_update_options' => 'Update',
	'pacequill_nonce'          => wp_create_nonce( 'pacequill_options_page' ),
	'pacequill_next'           => '15 - 16',
	'pacequill_next_time'      => 'seconds',
	'pacequill_batch'          => '0',
	'pacequill_drafts'         => 'checkbox',
	'pacequill_post_types'     => array( 'job_listing' ),
	'pacequill_authors'        => array( $contributor ),
);
$_REQUEST = $_POST;
ob_start();
pacequill_options_page();
$settings_output = ob_get_clean();
$_POST = $_REQUEST = array();
$next = pacequill_test_next();
pacequill_test_expect( '15-16' === get_option( 'pacequill_next' ) && 1 === (int) get_option( 'pacequill_batch' ), 'The settings form normalizes an interval range and prevents a zero-sized batch.' );
pacequill_test_expect( $next && $next->timestamp >= time() + 14 && $next->timestamp <= time() + 16 && false !== strpos( $settings_output, 'The next check uses the new interval' ), 'Saving an interval change reschedules the next check immediately.' );
pacequill_test_expect( (string) $contributor === get_option( 'pacequill_authors' ) && false !== strpos( $settings_output, 'value="' . $contributor . '" ' . selected( true, true, false ) ), 'The settings page saves and displays contributor IDs as selectable authors.' );

pacequill_test_settings(
	array(
		'authors'        => '',
		'keyword_search' => 'PaceQuill repeat batch',
		'batch'          => 5,
		'next'           => '2-3',
		'start_delay'    => 0,
		'max_per_day'    => 0,
		'num_day'        => '0,0',
		'debug'          => true,
	)
);
$jobs = array();
for ( $i = 1; $i <= 11; ++$i ) {
	$jobs[] = pacequill_test_post( 'draft', 'PaceQuill repeat batch ' . $i, array( 'post_type' => 'job_listing' ) );
}

pacequill_test_clear_check();
pacequill_test_expect( pacequill_schedule_event(), 'PaceQuill queues the first check for the five-post batch.' );
pacequill_test_run_core_cron();
$statuses = array_map( 'get_post_status', $jobs );
pacequill_test_expect( 5 === count( array_keys( $statuses, 'publish', true ) ), 'The first check publishes exactly five eligible drafts.' );

$successor = pacequill_test_next();
pacequill_test_expect( $successor && ! $successor->schedule && $successor->timestamp <= time() + 3, 'PaceQuill queues a successor using the configured interval range.' );
sleep( max( 0, $successor->timestamp - time() ) + 1 );
set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) ) );
pacequill_test_run_core_cron();
$next = pacequill_test_next();
pacequill_test_expect( $next && $successor->timestamp === $next->timestamp && 'draft' === get_post_status( $jobs[5] ), 'An active WordPress cron lock leaves the due check queued without publishing.' );

delete_transient( 'doing_cron' );
pacequill_test_run_core_cron();
$statuses = array_map( 'get_post_status', $jobs );
pacequill_test_expect( 10 === count( array_keys( $statuses, 'publish', true ) ), 'The next server cron run processes the original successor and publishes five additional drafts.' );

pacequill_test_settings( array( 'max_per_day' => 10 ) );
$successor = pacequill_test_next();
pacequill_test_expect( $successor && $successor->timestamp <= time() + 3, 'The second batch also queues a successor.' );
sleep( max( 0, $successor->timestamp - time() ) + 1 );
pacequill_test_run_core_cron();
$next = pacequill_test_next();
pacequill_test_expect( $next && $next->timestamp > $successor->timestamp && 'draft' === get_post_status( $jobs[10] ), 'Reaching the daily cap still advances the queued check.' );

pacequill_test_clear_check();
$overdue = time() - 23 * MINUTE_IN_SECONDS;
pacequill_test_expect( wp_schedule_single_event( $overdue, 'pacequill_auto_post_hook' ), 'A delayed server cron check is queued for the settings-page test.' );
ob_start();
pacequill_options_page();
$settings_output = ob_get_clean();
$next = pacequill_test_next();
pacequill_test_expect( $next && $next->timestamp === $overdue && false !== strpos( $settings_output, 'The queued PaceQuill check is overdue by' ) && false !== strpos( $settings_output, 'Automatic WP-Cron is disabled.' ), 'The settings page explains the overdue check without moving the event or running it.' );
pacequill_test_expect( false !== strpos( $settings_output, 'Published or recycled today: 10 of 10.' ), 'The settings page reports the daily count and cap separately.' );
pacequill_test_expect( false !== strpos( $settings_output, 'PaceQuill cron check started.' ) && false !== strpos( $settings_output, 'PaceQuill skipped publishing because the daily limit of 10 was reached.' ), 'Debug logs distinguish a cron check from a daily-cap skip.' );

require_once ABSPATH . 'wp-admin/includes/admin.php';

function pacequill_test_migration_notice() {
	ob_start();
	pacequill_migration_notice();
	return ob_get_clean();
}

set_current_screen( 'settings_page_pacequill-post-scheduler' );
pacequill_test_expect( '' === pacequill_test_migration_notice(), 'A fresh PaceQuill installation shows no migration success notice.' );

update_option( 'pacequill_migration_complete', 'imported', false );
pacequill_maybe_migrate();
pacequill_test_expect( '' === pacequill_test_migration_notice(), 'An installation migrated by an earlier PaceQuill release shows no success notice after updating.' );

pacequill_test_clear_check();
delete_option( 'pacequill_migration_complete' );
delete_option( 'pacequill_batch' );
add_option( 'aps_batch', 3 );
$import_time = time() + 11 * MINUTE_IN_SECONDS;
wp_schedule_single_event( $import_time, 'aps_auto_post_hook' );
pacequill_maybe_migrate();
$next = pacequill_test_next();
pacequill_test_expect( 'imported' === get_option( 'pacequill_migration_complete' ) && 3 === (int) get_option( 'pacequill_batch' ), 'Legacy option values migrate before defaults are added.' );
pacequill_test_expect( $next && ! $next->schedule && $next->timestamp === $import_time && ! wp_next_scheduled( 'aps_auto_post_hook' ), 'Migration transfers the predecessor due time to PaceQuill.' );

set_current_screen( 'dashboard' );
pacequill_test_expect( '' === pacequill_test_migration_notice(), 'A new import waits for the PaceQuill settings screen to show its notice.' );

set_current_screen( 'settings_page_pacequill-post-scheduler' );
wp_set_current_user( $contributor );
pacequill_test_expect( '' === pacequill_test_migration_notice(), 'A user without permission cannot see or consume the migration notice.' );

wp_set_current_user( $editor->ID );
pacequill_test_expect( false !== strpos( pacequill_test_migration_notice(), 'Migration complete.' ), 'A new legacy import displays its success notice on the first settings visit.' );
pacequill_maybe_migrate();
pacequill_test_expect( '' === pacequill_test_migration_notice() && pacequill_migration_ready(), 'A later request keeps the success notice hidden and preserves completed migration status.' );

WP_CLI::success( 'PaceQuill cron integration completed.' );
