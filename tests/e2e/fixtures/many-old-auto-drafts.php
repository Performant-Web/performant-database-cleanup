<?php
/**
 * Test-only: leaves exactly 30 auto-drafts older than the 7-day limit, for tests/e2e/cancel-and-resume.spec.ts.
 * Run with `wp eval-file`.
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.DB.DirectDatabaseQuery -- a test-only script.

global $wpdb;
// WordPress's own daily clean-up of auto-drafts older than 7 days is due on the first request to a fresh site, and
// would delete these rows under the run being tested. Move it a day on, as it does after running.
wp_clear_scheduled_hook( 'wp_scheduled_auto_draft_delete' );
wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'wp_scheduled_auto_draft_delete' );
$perfdbc_old = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'auto-draft'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
foreach ( $perfdbc_old as $perfdbc_id ) {
	wp_delete_post( (int) $perfdbc_id, true );
}
$perfdbc_when = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
for ( $perfdbc_i = 0; $perfdbc_i < 30; $perfdbc_i++ ) {
	$perfdbc_id = wp_insert_post(
		array(
			'post_title'    => 'Fixture auto-draft',
			'post_status'   => 'auto-draft',
			'post_date'     => get_date_from_gmt( $perfdbc_when ),
			'post_date_gmt' => $perfdbc_when,
		)
	);
	$wpdb->update(
		$wpdb->posts,
		array(
			'post_modified'     => get_date_from_gmt( $perfdbc_when ),
			'post_modified_gmt' => $perfdbc_when,
		),
		array( 'ID' => $perfdbc_id )
	);
}
echo 'ok';
