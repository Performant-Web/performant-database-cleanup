<?php
/**
 * The capped queries the comment kinds share (SPEC §9 component 4b, §10).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is built with $wpdb->prepare() by the kind; a live count is never cached.

namespace Performant\DatabaseCleanup\Kinds;

use RuntimeException;

/**
 * Count, examples and ids of the rows of `{$wpdb->comments} c` matching a kind's prepared WHERE clause. Reads only.
 */
class Comments {

	/**
	 * Never matched: WooCommerce's order notes, stored as comments (SPEC §11).
	 */
	const NOT_ORDER_NOTE = "c.comment_type <> 'order_note'";

	/**
	 * One query: the matched comments capped by a LIMIT inside a subquery, and the bytes of their content.
	 *
	 * @param string $where Prepared WHERE clause on `c`.
	 * @param int    $cap   Stop at this many rows.
	 * @return array{ number: int, bytes: int|null }
	 * @throws RuntimeException When the query fails.
	 */
	public static function count( string $where, int $cap ): array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS number, SUM(b) AS bytes FROM (
					SELECT LENGTH(c.comment_content) AS b FROM {$wpdb->comments} c WHERE {$where} LIMIT %d
				) t",
				max( 0, $cap )
			),
			ARRAY_A
		);
		return Posts::result( $row );
	}

	/**
	 * Up to $limit matching comments, oldest first (comment_date, then comment_ID). No author name, email or IP (SPEC §13).
	 *
	 * @param string $where Prepared WHERE clause on `c`.
	 * @param int    $limit Rows to return.
	 * @return list<array{ title: string, date: string, type: string }>
	 */
	public static function examples( string $where, int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.post_title, c.comment_date, c.comment_type FROM {$wpdb->comments} c
				LEFT JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
				WHERE {$where} ORDER BY c.comment_date ASC, c.comment_ID ASC LIMIT %d",
				max( 0, $limit )
			),
			ARRAY_A
		);

		$examples = array();
		foreach ( (array) $rows as $row ) {
			$examples[] = array(
				'title' => '' !== (string) $row['post_title'] ? (string) $row['post_title'] : __( '(no title)', 'performant-database-cleanup' ),
				'date'  => $row['comment_date'],
				'type'  => '' !== $row['comment_type'] ? $row['comment_type'] : 'comment',
			);
		}
		return $examples;
	}

	/**
	 * The next $limit matching comment ids, ascending.
	 *
	 * @param string $where Prepared WHERE clause on `c`.
	 * @param int    $limit Batch size.
	 * @return list<int>
	 */
	public static function ids( string $where, int $limit ): array {
		global $wpdb;

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT c.comment_ID FROM {$wpdb->comments} c WHERE {$where} ORDER BY c.comment_ID ASC LIMIT %d",
				max( 0, $limit )
			)
		);
		return array_values( array_map( 'intval', $ids ) );
	}
}
