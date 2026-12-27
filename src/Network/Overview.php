<?php
/**
 * Network overview: one page of sites with size, stored counts and job state (SPEC §8 F7).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Network;

use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Kinds\Revisions;
use WP_Site;

/**
 * Read only: one size query for the page and one options read per listed site. No count, no write, no
 * site switch (SPEC §10).
 */
final class Overview {

	public const PER_PAGE = 20;

	/**
	 * One page of sites.
	 *
	 * @param int $page Page number, from 1.
	 * @return array{ page: int, pages: int, total: int, sizes_known: bool, has_counts: bool, sites: list<array<string, mixed>> }
	 */
	public function page( int $page ): array {
		$page  = max( 1, $page );
		$empty = array(
			'page'        => $page,
			'pages'       => 1,
			'total'       => 0,
			'sizes_known' => false,
			'has_counts'  => false,
			'sites'       => array(),
		);
		if ( ! is_multisite() ) {
			return $empty;
		}

		$args  = array(
			'orderby' => 'id',
			'order'   => 'ASC',
			'deleted' => 0,
		);
		$total = (int) get_sites( $args + array( 'count' => true ) );
		$paged = $args + array(
			'number' => self::PER_PAGE,
			'offset' => ( $page - 1 ) * self::PER_PAGE,
		);
		$sites = get_sites( $paged );

		$prefixes = array();
		foreach ( $sites as $site ) {
			$prefixes[ (int) $site->blog_id ] = $this->prefix( $site );
		}
		$sizes = $this->sizes( $prefixes );

		$rows       = array();
		$has_counts = false;
		foreach ( $sites as $site ) {
			$id     = (int) $site->blog_id;
			$stored = $this->stored( $prefixes[ $id ] );
			$counts = $this->counts( $stored['counts'] );
			if ( array_filter( $counts ) ) {
				$has_counts = true;
			}
			$rows[] = array(
				'id'            => $id,
				'address'       => $site->domain . $site->path,
				'screen_url'    => set_url_scheme( 'http://' . $site->domain . $site->path . 'wp-admin/tools.php?page=performant-database-cleanup', 'admin' ),
				'size_mb'       => null === $sizes ? null : round( ( $sizes[ $id ] ?? 0 ) / MB_IN_BYTES, 1 ),
				'counts'        => $counts,
				'reminder_done' => is_array( $stored['settings'] ) && ! empty( $stored['settings']['reminder_done'] ),
			) + $this->state( $stored );
		}

		return array(
			'page'        => $page,
			'pages'       => max( 1, (int) ceil( $total / self::PER_PAGE ) ),
			'total'       => $total,
			'sizes_known' => null !== $sizes,
			'has_counts'  => $has_counts,
			'sites'       => $rows,
		);
	}

	/**
	 * A site's table prefix, from its id only (never from input).
	 *
	 * @param WP_Site $site Site.
	 */
	private function prefix( WP_Site $site ): string {
		global $wpdb;
		return $wpdb->get_blog_prefix( (int) $site->blog_id );
	}

	/**
	 * Bytes per site id from one information_schema query; null when it can't be read.
	 *
	 * @param array<int, string> $prefixes Site id => table prefix.
	 * @return array<int, int>|null
	 */
	private function sizes( array $prefixes ): ?array {
		global $wpdb;

		if ( array() === $prefixes ) {
			return array();
		}
		$likes = array();
		foreach ( $prefixes as $prefix ) {
			$likes[] = 'TABLE_NAME LIKE %s';
		}
		$values = array_map(
			static fn( string $prefix ): string => $wpdb->esc_like( $prefix ) . '%',
			array_values( $prefixes )
		);

		$suppressed       = $wpdb->suppress_errors( true );
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One read of table sizes for the page (SPEC §10); the OR list holds only %s placeholders.
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT TABLE_NAME, DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND (' . implode( ' OR ', $likes ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				array_merge( array( \constant( 'DB_NAME' ) ), $values )
			),
			ARRAY_A
		);
		$failed = ! empty( $wpdb->last_error ) || ! is_array( $rows );
		$wpdb->suppress_errors( $suppressed );
		if ( $failed ) {
			return null;
		}

		$sizes = array_fill_keys( array_keys( $prefixes ), 0 );
		$main  = $this->main_table_test();
		foreach ( $rows as $row ) {
			$id = $this->owner( (string) $row['TABLE_NAME'], $prefixes, $main );
			if ( null !== $id ) {
				$sizes[ $id ] += (int) $row['bytes'];
			}
		}
		return $sizes;
	}

	/**
	 * The listed site a table belongs to: the longest matching prefix. The main site gets neither another
	 * site's tables nor the network tables.
	 *
	 * @param string             $table    Table name.
	 * @param array<int, string> $prefixes Site id => prefix.
	 * @param callable           $is_main  Whether a name is a main-site table.
	 */
	private function owner( string $table, array $prefixes, callable $is_main ): ?int {
		global $wpdb;

		$best     = null;
		$best_len = -1;
		foreach ( $prefixes as $id => $prefix ) {
			if ( ! str_starts_with( $table, $prefix ) || strlen( $prefix ) <= $best_len ) {
				continue;
			}
			if ( $prefix === $wpdb->base_prefix && ! $is_main( $table ) ) {
				continue;
			}
			$best     = $id;
			$best_len = strlen( $prefix );
		}
		return $best;
	}

	/**
	 * A test for tables of the main site: not another site's, not a network table.
	 *
	 * @return callable(string): bool
	 */
	private function main_table_test(): callable {
		global $wpdb;

		$global  = array_flip( $wpdb->tables( 'global' ) );
		$pattern = '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '[0-9]+_/';
		return static fn( string $table ): bool => ! isset( $global[ $table ] ) && 1 !== preg_match( $pattern, $table );
	}

	/**
	 * Our four options from one site's options table: one query.
	 *
	 * @param string $prefix Site table prefix.
	 * @return array{ counts: mixed, jobs: mixed, events: mixed, settings: mixed }
	 */
	private function stored( string $prefix ): array {
		global $wpdb;

		$out   = array(
			'counts'   => null,
			'jobs'     => null,
			'events'   => null,
			'settings' => null,
		);
		$names = array(
			Ticket::COUNTS_OPTION => 'counts',
			Jobs::OPTION          => 'jobs',
			Events::OPTION        => 'events',
			Revisions::OPTION     => 'settings',
		);

		$suppressed = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One read per listed site (SPEC §10); the prefix comes from the site id.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM `{$prefix}options` WHERE option_name IN ( %s, %s, %s, %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Ticket::COUNTS_OPTION,
				Jobs::OPTION,
				Events::OPTION,
				Revisions::OPTION
			),
			ARRAY_A
		);
		$wpdb->suppress_errors( $suppressed );

		foreach ( (array) $rows as $row ) {
			$out[ $names[ $row['option_name'] ] ] = maybe_unserialize( $row['option_value'] );
		}
		return $out;
	}

	/**
	 * Stored counts per kind: number, capped, at; null for a kind not counted yet.
	 *
	 * @param mixed $stored The stored option.
	 * @return array<string, array{ number: int, capped: bool, at: int }|null>
	 */
	private function counts( $stored ): array {
		$stored = is_array( $stored ) ? $stored : array();
		$counts = array();
		foreach ( Ticket::KEYS as $key ) {
			$entry = $stored[ $key ] ?? null;
			if ( ! is_array( $entry ) || ! isset( $entry['number'] ) ) {
				$counts[ $key ] = null;
				continue;
			}
			$counts[ $key ] = array(
				'number' => (int) $entry['number'],
				'capped' => ! empty( $entry['capped'] ),
				'at'     => (int) ( $entry['at'] ?? 0 ),
			);
		}
		return $counts;
	}

	/**
	 * `running` while a clean-up job is pending or running; else `failed` when a kind's newest run failed; else `idle`.
	 *
	 * @param array{ counts: mixed, jobs: mixed, events: mixed, settings: mixed } $stored Stored options.
	 * @return array{ state: string, kind: string|null }
	 */
	private function state( array $stored ): array {
		$jobs = is_array( $stored['jobs'] ) ? $stored['jobs'] : array();
		foreach ( Ticket::KEYS as $key ) {
			$job = $jobs[ 'clean_' . $key ] ?? null;
			if ( is_array( $job ) && in_array( $job['state'] ?? '', array( 'pending', 'running' ), true ) ) {
				return array(
					'state' => 'running',
					'kind'  => $key,
				);
			}
		}

		$entries = is_array( $stored['events'] ) ? $stored['events'] : array();
		usort(
			$entries,
			static fn( $a, $b ): int => (int) ( $b['time'] ?? 0 ) <=> (int) ( $a['time'] ?? 0 )
		);
		$newest = array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || 'event' !== ( $entry['kind'] ?? '' ) || 'run' !== ( $entry['type'] ?? '' ) ) {
				continue;
			}
			$kind = (string) ( $entry['data']['kind'] ?? '' );
			if ( '' !== $kind && ! isset( $newest[ $kind ] ) ) {
				$newest[ $kind ] = (string) ( $entry['data']['result'] ?? '' );
			}
		}
		foreach ( Ticket::KEYS as $key ) {
			if ( 'failed' === ( $newest[ $key ] ?? '' ) ) {
				return array(
					'state' => 'failed',
					'kind'  => $key,
				);
			}
		}
		return array(
			'state' => 'idle',
			'kind'  => null,
		);
	}
}
