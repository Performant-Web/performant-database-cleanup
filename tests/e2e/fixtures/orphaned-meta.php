<?php
/**
 * Test-only: leaves exactly two orphaned postmeta rows (and one postmeta row with post_id 0, which must survive),
 * for tests/e2e/delete.spec.ts. Run with `wp eval-file`.
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.DB.DirectDatabaseQuery -- a test-only script.

global $wpdb;
$perfdbc_parents = array(
	array( $wpdb->postmeta, 'post_id', $wpdb->posts, 'ID' ),
	array( $wpdb->commentmeta, 'comment_id', $wpdb->comments, 'comment_ID' ),
	array( $wpdb->termmeta, 'term_id', $wpdb->terms, 'term_id' ),
);
foreach ( $perfdbc_parents as $perfdbc_pair ) {
	list( $perfdbc_meta, $perfdbc_column, $perfdbc_parent, $perfdbc_key ) = $perfdbc_pair;
	$wpdb->query( "DELETE m FROM {$perfdbc_meta} m WHERE m.{$perfdbc_column} <> 0 AND NOT EXISTS (SELECT 1 FROM {$perfdbc_parent} p WHERE p.{$perfdbc_key} = m.{$perfdbc_column})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table and column names.
}

$perfdbc_post = wp_insert_post( array( 'post_title' => 'Fixture post for orphaned meta', 'post_status' => 'publish' ) );
// Publishing makes core add its own meta (_pingme, _encloseme) to the post; clear it so only our two rows get orphaned.
$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $perfdbc_post ) );
add_post_meta( $perfdbc_post, 'perfdbc_orphan_a', 'one' );
add_post_meta( $perfdbc_post, 'perfdbc_orphan_b', 'two' );
$wpdb->delete( $wpdb->posts, array( 'ID' => $perfdbc_post ) );

// A row from an earlier run would make the count two-plus; the spec expects exactly one.
$wpdb->delete( $wpdb->postmeta, array( 'post_id' => 0, 'meta_key' => 'perfdbc_zero' ) );
$wpdb->insert(
	$wpdb->postmeta,
	array(
		'post_id'    => 0,
		'meta_key'   => 'perfdbc_zero', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Test fixture key.
		'meta_value' => 'kept', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Test fixture value.
	)
);
echo 'ok';
