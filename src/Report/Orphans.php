<?php
/**
 * Orphans report: capped counts of orphaned post, comment and term meta, shown only (SPEC §8 F2).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Report;

use WP_Error;

/**
 * Counts meta rows whose parent row is gone. Counts and stores; never deletes or changes a row.
 */
class Orphans {

	/**
	 * A count this high is shown as "10,000 or more" (SPEC §8 F2). Subclasses may lower it in tests.
	 */
	const CAP = 10000;

	/**
	 * Option holding the last counts per kind; autoload off (SPEC §9 Data).
	 */
	const OPTION = 'perfdbc_counts';

	/**
	 * Orphaned rows per meta table, each capped inside its own query.
	 *
	 * @return array{ postmeta: int, commentmeta: int, termmeta: int }|WP_Error Error when a count query fails.
	 */
	public static function count() {
		global $wpdb;

		$kinds  = array(
			'postmeta'    => array( $wpdb->postmeta, 'post_id', $wpdb->posts, 'ID' ),
			'commentmeta' => array( $wpdb->commentmeta, 'comment_id', $wpdb->comments, 'comment_ID' ),
			'termmeta'    => array( $wpdb->termmeta, 'term_id', $wpdb->terms, 'term_id' ),
		);
		$counts = array();
		foreach ( $kinds as $kind => $spec ) {
			$count = self::count_kind( ...$spec );
			if ( is_wp_error( $count ) ) {
				return $count;
			}
			$counts[ $kind ] = $count;
		}
		return $counts;
	}

	/**
	 * Count, then store the result under `orphans` in perfdbc_counts, keeping the other kinds.
	 *
	 * @return array{ postmeta: int, commentmeta: int, termmeta: int, at: int }|WP_Error What was stored.
	 */
	public static function count_and_store() {
		$counts = self::count();
		if ( is_wp_error( $counts ) ) {
			return $counts;
		}

		$stored            = get_option( self::OPTION, array() );
		$stored            = is_array( $stored ) ? $stored : array();
		$entry             = $counts + array( 'at' => time() );
		$stored['orphans'] = $entry;
		update_option( self::OPTION, $stored, false );

		return $entry;
	}

	/**
	 * The last stored orphan counts, or null when none were counted yet. Never counts.
	 *
	 * @return array<string, int>|null Per-kind counts plus `at`, or null.
	 */
	public static function last(): ?array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) || ! isset( $stored['orphans'] ) || ! is_array( $stored['orphans'] ) ) {
			return null;
		}
		return $stored['orphans'];
	}

	/**
	 * Whether a count is at the cap, so the screen shows "10,000 or more".
	 *
	 * @param int $count A count from count().
	 */
	public static function is_capped( int $count ): bool {
		return $count >= static::CAP;
	}

	/**
	 * One kind: meta rows with no parent row, at most the cap.
	 *
	 * @param string $meta_table  Meta table name from $wpdb.
	 * @param string $meta_key    Column in the meta table pointing at its parent.
	 * @param string $parent_table Parent table name from $wpdb.
	 * @param string $parent_key  Parent table's id column.
	 * @return int|WP_Error
	 */
	private static function count_kind( string $meta_table, string $meta_key, string $parent_table, string $parent_key ) {
		global $wpdb;

		$suppressed       = $wpdb->suppress_errors( true );
		$wpdb->last_error = '';
		// %i quotes table and column names (WordPress 6.2+); the LIMIT is the cap, so one count reads at most that many rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A capped count, read on demand; no caching wanted.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ( SELECT m.meta_id FROM %i m LEFT JOIN %i p ON p.%i = m.%i WHERE p.%i IS NULL AND m.%i <> 0 LIMIT %d ) t',
				$meta_table,
				$parent_table,
				$parent_key,
				$meta_key,
				$parent_key,
				$meta_key,
				static::CAP
			)
		);
		$error = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );

		// COUNT(*) always returns a row, so null means the query itself failed.
		if ( null === $count ) {
			return new WP_Error( 'perfdbc_count_failed', $error );
		}
		return (int) $count;
	}
}
