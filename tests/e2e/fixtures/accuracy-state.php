<?php
/**
 * Test-only: a known state for tests/e2e/accuracy.spec.ts. Run with
 * `wp eval-file <this file> make` (adds the rows and prints the figures it added as JSON) or
 * `wp eval-file <this file> clean` (removes every row it added). Every row it adds carries the tag below.
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a test-only script.

global $wpdb;

$perfdbc_tag = 'perfdbc-accuracy';

// Remove what an earlier run left, so `make` twice adds the figures once.
foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s", $perfdbc_tag . '%' ) ) as $perfdbc_id ) {
	wp_delete_post( (int) $perfdbc_id, true );
}
foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_author = %s", $perfdbc_tag ) ) as $perfdbc_id ) {
	wp_delete_comment( (int) $perfdbc_id, true );
}
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( 'perfdbc_accuracy_' ) . '%' ) );
$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => 'perfdbc_accuracy' ) );
$wpdb->delete( $wpdb->commentmeta, array( 'meta_key' => 'perfdbc_accuracy' ) );
$wpdb->delete( $wpdb->termmeta, array( 'meta_key' => 'perfdbc_accuracy' ) );
wp_cache_flush();

if ( ( $args[0] ?? '' ) !== 'make' ) {
	echo 'cleaned';
	return;
}

$perfdbc_old_gmt = gmdate( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS );
$perfdbc_old_at  = array(
	'post_date'     => get_date_from_gmt( $perfdbc_old_gmt ),
	'post_date_gmt' => $perfdbc_old_gmt,
);

// Revisions: 15 old ones on one post, the newest 5 kept, so 10 can be deleted.
$perfdbc_parent = wp_insert_post(
	array(
		'post_title'  => $perfdbc_tag . ' parent',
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
			'post_title'    => $perfdbc_tag . ' revision ' . $perfdbc_i,
			'post_name'     => $perfdbc_parent . '-revision-v1-' . $perfdbc_i,
			'post_date'     => get_date_from_gmt( $perfdbc_when ),
			'post_date_gmt' => $perfdbc_when,
		)
	);
}

// Auto-drafts older than 7 days.
for ( $perfdbc_i = 0; $perfdbc_i < 4; $perfdbc_i++ ) {
	wp_insert_post( array( 'post_title' => $perfdbc_tag . ' auto-draft', 'post_status' => 'auto-draft' ) + $perfdbc_old_at );
}

// Posts in the trash for longer than the trash window.
for ( $perfdbc_i = 0; $perfdbc_i < 3; $perfdbc_i++ ) {
	$perfdbc_id = wp_insert_post( array( 'post_title' => $perfdbc_tag . ' trashed', 'post_status' => 'trash' ) );
	update_post_meta( $perfdbc_id, '_wp_trash_meta_time', time() - 90 * DAY_IN_SECONDS );
}

// Spam comments, and trashed comments past the window.
$perfdbc_comment = static function ( string $status ) use ( $perfdbc_tag, $perfdbc_parent ) {
	return wp_insert_comment(
		array(
			'comment_post_ID'  => $perfdbc_parent,
			'comment_author'   => $perfdbc_tag,
			'comment_content'  => 'accuracy fixture',
			'comment_approved' => $status,
		)
	);
};
for ( $perfdbc_i = 0; $perfdbc_i < 6; $perfdbc_i++ ) {
	$perfdbc_comment( 'spam' );
}
for ( $perfdbc_i = 0; $perfdbc_i < 2; $perfdbc_i++ ) {
	update_comment_meta( $perfdbc_comment( 'trash' ), '_wp_trash_meta_time', time() - 90 * DAY_IN_SECONDS );
}

// Expired transients: five that expired a day ago.
for ( $perfdbc_i = 0; $perfdbc_i < 5; $perfdbc_i++ ) {
	set_transient( 'perfdbc_accuracy_' . $perfdbc_i, 'x', DAY_IN_SECONDS );
	update_option( '_transient_timeout_perfdbc_accuracy_' . $perfdbc_i, time() - DAY_IN_SECONDS, false );
}

// Three large autoloaded options, larger than any a default site holds.
foreach ( array( 900000, 700000, 500000 ) as $perfdbc_i => $perfdbc_size ) {
	update_option( 'perfdbc_accuracy_big_' . $perfdbc_i, str_repeat( 'a', $perfdbc_size ), true );
}

// Orphaned meta rows: 7 post meta, 4 comment meta, 2 term meta, each pointing at an id that does not exist.
foreach ( array( array( $wpdb->postmeta, 'post_id', 7 ), array( $wpdb->commentmeta, 'comment_id', 4 ), array( $wpdb->termmeta, 'term_id', 2 ) ) as $perfdbc_spec ) {
	for ( $perfdbc_i = 0; $perfdbc_i < $perfdbc_spec[2]; $perfdbc_i++ ) {
		$wpdb->insert(
			$perfdbc_spec[0],
			array(
				$perfdbc_spec[1] => 900000000 + $perfdbc_i,
				'meta_key'       => 'perfdbc_accuracy',
				'meta_value'     => 'x',
			)
		);
	}
}

echo wp_json_encode(
	array(
		'revisions'        => 10,
		'auto_drafts'      => 4,
		'trashed_posts'    => 3,
		'spam_comments'    => 6,
		'trashed_comments' => 2,
		'transients'       => 5,
		'postmeta'         => 7,
		'commentmeta'      => 4,
		'termmeta'         => 2,
	)
);
