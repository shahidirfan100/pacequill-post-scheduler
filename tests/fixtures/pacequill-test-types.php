<?php
/**
 * Plugin Name: PaceQuill test post type
 */

add_action(
	'init',
	static function () {
		register_post_type( 'job_listing', array( 'public' => true ) );
	}
);
