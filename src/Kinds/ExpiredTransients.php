<?php
/**
 * Kind (d): expired transients and their timeout rows, including the object-cache case (SPEC §8 F3).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where and $value_name are built here with $wpdb->prepare() or constants; a live count is never cached.

namespace Performant\DatabaseCleanup\Kinds;

/**
 * Timeout rows `_transient_timeout_<name>` whose time has passed, each counted once with its value row.
 * On a single site also `_site_transient_timeout_<name>`; on multisite the network's sitemeta is never read (SPEC §11).
 */
class ExpiredTransients implements Kind {

	const PREFIX      = '_transient_timeout_';
	const SITE_PREFIX = '_site_transient_timeout_';

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'expired_transients';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Expired transients', 'performant-database-cleanup' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function describe(): string {
		return __( 'Temporary data whose expiry time has passed, with its timeout row.', 'performant-database-cleanup' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function object_type(): string {
		return 'transient';
	}

	/**
	 * What the screen says instead of a count, when a persistent object cache holds the transients.
	 *
	 * Rows left in the database from before the cache was added are still counted, so the sentence shows only at 0.
	 *
	 * @param int $number The count's number.
	 * @return string|null
	 */
	public function notice( int $number ): ?string {
		if ( 0 === $number && wp_using_ext_object_cache() ) {
			return __( 'Transients live in your object cache; nothing to clean here', 'performant-database-cleanup' );
		}
		return null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Bytes are the timeout row's and the value row's option_value.
	 *
	 * @param int $now Unix time of the count.
	 * @param int $cap Stop at this many rows.
	 */
	public function count( int $now, int $cap = self::CAP ): array {
		global $wpdb;

		$where = $this->where( $now );
		$value = self::value_name();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS number, SUM(b) AS bytes FROM (
					SELECT LENGTH(t.option_value) + COALESCE( LENGTH(v.option_value), 0 ) AS b
					FROM {$wpdb->options} t LEFT JOIN {$wpdb->options} v ON v.option_name = {$value}
					WHERE {$where} LIMIT %d
				) x",
				max( 0, $cap )
			),
			ARRAY_A
		);
		return Posts::result( $row );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Oldest expiry first.
	 *
	 * @param int $now   Unix time of the count.
	 * @param int $limit Rows to return.
	 */
	public function examples( int $now, int $limit = 5 ): array {
		global $wpdb;

		$where = $this->where( $now );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.option_name, t.option_value FROM {$wpdb->options} t
				WHERE {$where} ORDER BY CAST( t.option_value AS UNSIGNED ) ASC, t.option_id ASC LIMIT %d",
				max( 0, $limit )
			),
			ARRAY_A
		);

		$examples = array();
		foreach ( (array) $rows as $row ) {
			$site       = 0 === strpos( $row['option_name'], self::SITE_PREFIX );
			$examples[] = array(
				'title' => substr( $row['option_name'], strlen( $site ? self::SITE_PREFIX : self::PREFIX ) ),
				'date'  => (string) wp_date( 'Y-m-d H:i:s', (int) $row['option_value'] ),
				'type'  => $site ? __( 'Site transient', 'performant-database-cleanup' ) : __( 'Transient', 'performant-database-cleanup' ),
			);
		}
		return $examples;
	}

	/**
	 * {@inheritDoc}
	 *
	 * The timeout option names, by option_id; the Cleaner derives the transient's name and kind from them.
	 *
	 * @param int $now   Unix time of the count.
	 * @param int $limit Rows to return.
	 * @return list<string>
	 */
	public function ids( int $now, int $limit ): array {
		global $wpdb;

		$where = $this->where( $now );
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT t.option_name FROM {$wpdb->options} t WHERE {$where} ORDER BY t.option_id ASC LIMIT %d",
				max( 0, $limit )
			)
		);
		return array_values( array_map( 'strval', $names ) );
	}

	/**
	 * The WHERE clause on the timeout rows `{$wpdb->options} t`, values prepared.
	 *
	 * @param int $now Unix time of the count.
	 * @return string
	 */
	private function where( int $now ): string {
		global $wpdb;

		// Site transients live in this table only on a single site; on multisite they are the network's.
		$names = is_multisite()
			? $wpdb->prepare( 't.option_name LIKE %s', $wpdb->esc_like( self::PREFIX ) . '%' )
			: $wpdb->prepare( '( t.option_name LIKE %s OR t.option_name LIKE %s )', $wpdb->esc_like( self::PREFIX ) . '%', $wpdb->esc_like( self::SITE_PREFIX ) . '%' );

		return $names . $wpdb->prepare( ' AND CAST( t.option_value AS UNSIGNED ) < %d', $now );
	}

	/**
	 * SQL for the value row's name from the timeout row's `t.option_name`: the prefix without `timeout_`.
	 *
	 * @return string
	 */
	private static function value_name(): string {
		return sprintf(
			"CASE WHEN LEFT( t.option_name, %1\$d ) = '%2\$s' THEN CONCAT( '_site_transient_', SUBSTRING( t.option_name, %3\$d ) ) ELSE CONCAT( '_transient_', SUBSTRING( t.option_name, %4\$d ) ) END",
			strlen( self::SITE_PREFIX ),
			self::SITE_PREFIX,
			strlen( self::SITE_PREFIX ) + 1,
			strlen( self::PREFIX ) + 1
		);
	}
}
