<?php
/**
 * Kind (g): orphaned post, comment and term meta (SPEC §7b, §8 F9).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table and column names go through %i from $wpdb; a live count is never cached.

namespace Performant\DatabaseCleanup\Kinds;

/**
 * Rows of postmeta, commentmeta and termmeta whose post, comment or term no longer exists.
 * Rows with object id 0 and every other table (usermeta included) are never matched. Reads only.
 */
class OrphanedMeta implements Kind {

	/**
	 * The three meta tables, in the order ids and examples are read: type, meta table, object column, parent table, parent column.
	 *
	 * @return array<string, array{ 0: string, 1: string, 2: string, 3: string, 4: string }>
	 */
	private function tables(): array {
		global $wpdb;

		return array(
			'post'    => array( $wpdb->postmeta, 'post_id', $wpdb->posts, 'ID', __( 'Post meta', 'performant-database-cleanup' ) ),
			'comment' => array( $wpdb->commentmeta, 'comment_id', $wpdb->comments, 'comment_ID', __( 'Comment meta', 'performant-database-cleanup' ) ),
			'term'    => array( $wpdb->termmeta, 'term_id', $wpdb->terms, 'term_id', __( 'Term meta', 'performant-database-cleanup' ) ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'orphaned_meta';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Orphaned meta', 'performant-database-cleanup' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function describe(): string {
		return __( 'Post, comment and term meta whose post, comment or term no longer exists.', 'performant-database-cleanup' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function object_type(): string {
		return 'meta';
	}

	/**
	 * One query: three capped selects joined by UNION ALL, capped again as a whole.
	 *
	 * @param int $now Unused: orphaned meta has no age criterion.
	 * @param int $cap Stop counting at this many rows.
	 * @return array{ number: int, bytes: int|null }
	 */
	public function count( int $now, int $cap = self::CAP ): array {
		global $wpdb;

		$cap    = max( 0, $cap );
		$parts  = array();
		$values = array();
		foreach ( $this->tables() as $spec ) {
			$parts[] = '(SELECT LENGTH(m.meta_key) + LENGTH(m.meta_value) AS b FROM %i m LEFT JOIN %i p ON p.%i = m.%i WHERE p.%i IS NULL AND m.%i <> 0 LIMIT %d)';
			array_push( $values, $spec[0], $spec[2], $spec[3], $spec[1], $spec[3], $spec[1], $cap );
		}
		$values[] = $cap;

		$row = $wpdb->get_row(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The pieces are fixed strings with placeholders.
			$wpdb->prepare( 'SELECT COUNT(*) AS number, SUM(b) AS bytes FROM ( ' . implode( ' UNION ALL ', $parts ) . ' LIMIT %d ) t', ...$values ),
			ARRAY_A
		);
		return Posts::result( $row );
	}

	/**
	 * Up to $limit rows, lowest meta_id first, tables in order; the title is the meta key, never the value.
	 *
	 * @param int $now   Unused.
	 * @param int $limit Rows to return.
	 * @return list<array{ title: string, date: string, type: string }>
	 */
	public function examples( int $now, int $limit = 5 ): array {
		$examples = array();
		foreach ( $this->tables() as $spec ) {
			$remaining = $limit - count( $examples );
			if ( $remaining <= 0 ) {
				break;
			}
			foreach ( $this->select( 'm.meta_key', $spec, $remaining ) as $key ) {
				$examples[] = array(
					'title' => (string) $key,
					'date'  => '',
					'type'  => $spec[4],
				);
			}
		}
		return $examples;
	}

	/**
	 * The next batch as `post:<meta_id>`, `comment:<meta_id>`, `term:<meta_id>`; a table is read only while the batch is not full.
	 *
	 * @param int $now   Unused.
	 * @param int $limit Batch size.
	 * @return list<string>
	 */
	public function ids( int $now, int $limit ): array {
		$ids = array();
		foreach ( $this->tables() as $type => $spec ) {
			$remaining = $limit - count( $ids );
			if ( $remaining <= 0 ) {
				break;
			}
			foreach ( $this->select( 'm.meta_id', $spec, $remaining ) as $meta_id ) {
				$ids[] = $type . ':' . (int) $meta_id;
			}
		}
		return $ids;
	}

	/**
	 * One column of the orphaned rows of one table, ascending meta_id.
	 *
	 * @param string       $column Fixed column expression on `m`.
	 * @param array<mixed> $spec   One entry of tables().
	 * @param int          $limit  Rows to return.
	 * @return array<int, string>
	 */
	private function select( string $column, array $spec, int $limit ): array {
		global $wpdb;

		return (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT {$column} FROM %i m LEFT JOIN %i p ON p.%i = m.%i WHERE p.%i IS NULL AND m.%i <> 0 ORDER BY m.meta_id ASC LIMIT %d",
				$spec[0],
				$spec[2],
				$spec[3],
				$spec[1],
				$spec[3],
				$spec[1],
				max( 0, $limit )
			)
		);
	}
}
