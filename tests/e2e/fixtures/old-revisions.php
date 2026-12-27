<?php
/**
 * Test-only: leaves one post with 15 revisions older than 30 days, so 10 are deletable (the newest 5 are kept),
 * for tests/e2e/network.spec.ts. Run with `wp --url=<site> eval-file`.
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.DB.DirectDatabaseQuery -- a test-only script.

global $wpdb;
$perfdbc_old = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
foreach ( $perfdbc_old as $perfdbc_id ) {
	wp_delete_post( (int) $perfdbc_id, true );
}
$perfdbc_parent = wp_insert_post(
	array(
		'post_title'  => 'Fixture post',
		'post_status' => 'publish',
	)
);
for ( $perfdbc_i = 0; $perfdbc_i < 15; $perfdbc_i++ ) {
	$perfdbc_when = gmdate( 'Y-m-d H:i:s', time() - ( 60 + $perfdbc_i ) * DAY_IN_SECONDS );
	wp_insert_post(
		array(
			'post_type'     => 'revision',
			'post_status'   => 'inherit',
			'post_parent'   => $perfdbc_parent,
			'post_title'    => 'Fixture revision ' . $perfdbc_i,
			'post_name'     => $perfdbc_parent . '-revision-v1-' . $perfdbc_i,
			'post_date'     => get_date_from_gmt( $perfdbc_when ),
			'post_date_gmt' => $perfdbc_when,
		)
	);
}
echo 'ok';
