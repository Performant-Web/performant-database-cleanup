<?php
/**
 * The capped queries the post kinds share, and the count result every kind returns (SPEC §9 component 4a, §10).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is built with $wpdb->prepare() by the kind; a live count is never cached.

namespace Performant\DatabaseCleanup\Kinds;

use RuntimeException;

/**
 * Count, examples and ids of the rows of `{$wpdb->posts} p` matching a kind's prepared WHERE clause. Reads only.
 */
class Posts {

	/**
	 * One query: the matched rows capped by a LIMIT inside a subquery, and the bytes of their text columns.
	 *
	 * Bytes are what the database can tell about the rows themselves; meta and index space are not added.
	 *
	 * @param string $where Prepared WHERE clause on `p`.
	 * @param int    $cap   Stop at this many rows.
	 * @return array{ number: int, bytes: int|null }
	 * @throws RuntimeException When the query fails.
	 */
	public static function count( string $where, int $cap ): array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS number, SUM(b) AS bytes FROM (
					SELECT LENGTH(p.post_content) + LENGTH(p.post_title) + LENGTH(p.post_excerpt) AS b
					FROM {$wpdb->posts} p WHERE {$where} LIMIT %d
				) t",
				max( 0, $cap )
			),
			ARRAY_A
		);
		return self::result( $row );
	}

	/**
	 * A count query's row as the kind's count; zero rows hold zero bytes.
	 *
	 * @param mixed $row The row with `number` and `bytes`, as an array.
	 * @return array{ number: int, bytes: int|null }
	 * @throws RuntimeException When the query failed.
	 */
	public static function result( $row ): array {
		global $wpdb;

		if ( '' !== $wpdb->last_error || ! is_array( $row ) ) {
			throw new RuntimeException( esc_html( '' !== $wpdb->last_error ? $wpdb->last_error : 'The count query returned nothing.' ) );
		}

		$number = (int) $row['number'];
		if ( 0 === $number ) {
			return array(
				'number' => 0,
				'bytes'  => 0,
			);
		}
		return array(
			'number' => $number,
			'bytes'  => null === $row['bytes'] ? null : (int) $row['bytes'],
		);
	}

	/**
	 * Up to $limit matching posts, oldest first (post_date, then ID).
	 *
	 * @param string $where Prepared WHERE clause on `p`.
	 * @param int    $limit Rows to return.
	 * @return list<array{ title: string, date: string, type: string }>
	 */
	public static function examples( string $where, int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.post_title, p.post_date, p.post_type FROM {$wpdb->posts} p
				WHERE {$where} ORDER BY p.post_date ASC, p.ID ASC LIMIT %d",
				max( 0, $limit )
			),
			ARRAY_A
		);

		$examples = array();
		foreach ( (array) $rows as $row ) {
			$type       = get_post_type_object( $row['post_type'] );
			$examples[] = array(
				'title' => '' !== $row['post_title'] ? $row['post_title'] : __( '(no title)', 'performant-database-cleanup' ),
				'date'  => $row['post_date'],
				'type'  => $type ? $type->labels->singular_name : $row['post_type'],
			);
		}
		return $examples;
	}

	/**
	 * The next $limit matching ids, ascending.
	 *
	 * @param string $where Prepared WHERE clause on `p`.
	 * @param int    $limit Batch size.
	 * @return list<int>
	 */
	public static function ids( string $where, int $limit ): array {
		global $wpdb;

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p WHERE {$where} ORDER BY p.ID ASC LIMIT %d",
				max( 0, $limit )
			)
		);
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * A Unix time as site-time MySQL datetime, the way post_date is stored.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	public static function site_time( int $time ): string {
		return (string) wp_date( 'Y-m-d H:i:s', $time );
	}

	/**
	 * A prepared `IN ( … )` list of strings, for post types.
	 *
	 * @param string[] $values At least one value.
	 * @return string
	 */
	public static function in_list( array $values ): string {
		global $wpdb;

		return (string) $wpdb->prepare( '( ' . implode( ', ', array_fill( 0, count( $values ), '%s' ) ) . ' )', ...$values );
	}
}
