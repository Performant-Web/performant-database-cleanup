<?php
/**
 * Tables report: this site's tables with size and row estimate (SPEC §8 F1).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Report;

/**
 * Reads sizes from one information_schema query. Never counts rows, never writes.
 */
final class Tables {

	/**
	 * Results already read in this request, keyed by table prefix.
	 *
	 * @var array<string, array{ available: bool, total_bytes: int, items: list<array{ name: string, bytes: int, rows: int, owner: string }> }>
	 */
	private static array $cache = array();

	/**
	 * This site's tables, largest first.
	 *
	 * @return array{ available: bool, total_bytes: int, items: list<array{ name: string, bytes: int, rows: int, owner: string }> }
	 */
	public static function read(): array {
		global $wpdb;

		$prefix = $wpdb->prefix;
		if ( ! isset( self::$cache[ $prefix ] ) ) {
			self::$cache[ $prefix ] = self::query();
		}
		return self::$cache[ $prefix ];
	}

	/**
	 * Forget what was read (tests, and a prefix switch within one request).
	 */
	public static function forget(): void {
		self::$cache = array();
	}

	/**
	 * Run the single query and shape the result.
	 *
	 * @return array{ available: bool, total_bytes: int, items: list<array{ name: string, bytes: int, rows: int, owner: string }> }
	 */
	private static function query(): array {
		global $wpdb;

		$empty = array(
			'available'   => false,
			'total_bytes' => 0,
			'items'       => array(),
		);

		$suppressed       = $wpdb->suppress_errors( true );
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One read of table sizes, kept in a static for the request (SPEC §10).
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT TABLE_NAME, DATA_LENGTH, INDEX_LENGTH, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s',
				\constant( 'DB_NAME' ),
				$wpdb->esc_like( $wpdb->prefix ) . '%'
			),
			ARRAY_A
		);
		$failed = ! empty( $wpdb->last_error );
		$wpdb->suppress_errors( $suppressed );

		if ( $failed || empty( $rows ) ) {
			return $empty;
		}

		$own   = array_flip( $wpdb->tables( 'all', true ) );
		$other = self::other_sites_pattern();
		$items = array();
		$total = 0;
		foreach ( $rows as $row ) {
			$name = (string) $row['TABLE_NAME'];
			if ( null !== $other && 1 === preg_match( $other, $name ) ) {
				continue;
			}
			$bytes   = (int) $row['DATA_LENGTH'] + (int) $row['INDEX_LENGTH'];
			$total  += $bytes;
			$items[] = array(
				'name'  => $name,
				'bytes' => $bytes,
				'rows'  => (int) $row['TABLE_ROWS'],
				'owner' => isset( $own[ $name ] ) ? 'wordpress' : 'other',
			);
		}

		usort(
			$items,
			static fn( array $a, array $b ): int => array( $b['bytes'], $a['name'] ) <=> array( $a['bytes'], $b['name'] )
		);

		return array(
			'available'   => (bool) $items,
			'total_bytes' => $total,
			'items'       => $items,
		);
	}

	/**
	 * On a network's main site, a pattern for other sites' tables (wp_2_posts); null elsewhere.
	 *
	 * @return string|null
	 */
	private static function other_sites_pattern(): ?string {
		global $wpdb;

		if ( ! is_multisite() || $wpdb->prefix !== $wpdb->base_prefix ) {
			return null;
		}
		return '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '[0-9]+_/';
	}
}
