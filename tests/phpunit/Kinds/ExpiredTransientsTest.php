<?php
/**
 * Kind (d): expired transients and their timeout rows (SPEC §8 F3, §12 KindsTest).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Fixtures are read and written directly; table names come from $wpdb.

namespace Performant\DatabaseCleanup\Tests\Kinds;

use Performant\DatabaseCleanup\Kinds\ExpiredTransients;
use Performant\DatabaseCleanup\Kinds\Kind;
use WP_UnitTestCase;

/**
 * Covers ExpiredTransients::count(), examples(), ids() and notice().
 */
class ExpiredTransientsTest extends WP_UnitTestCase {

	/**
	 * Time of the count.
	 *
	 * @var int
	 */
	private $now;

	public function set_up() {
		parent::set_up();
		global $wpdb;

		$this->now = time();
		wp_using_ext_object_cache( false );
		// Start from no transient rows; the test's transaction puts back whatever install left.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'" );
	}

	public function tear_down() {
		wp_using_ext_object_cache( false );
		parent::tear_down();
	}

	/**
	 * A transient set with set_transient(), its timeout moved $seconds_ago into the past (or future, when negative).
	 *
	 * @param string $name        Transient name.
	 * @param int    $seconds_ago Seconds since it expired.
	 */
	private function transient( string $name, int $seconds_ago ) {
		set_transient( $name, str_repeat( 'x', 10 ), HOUR_IN_SECONDS );
		update_option( '_transient_timeout_' . $name, $this->now - $seconds_ago, false );
	}

	/**
	 * Option rows written directly, as a site transient on a single site is stored.
	 *
	 * @param string $prefix  `_transient_` or `_site_transient_`.
	 * @param string $name    Transient name.
	 * @param int    $timeout Unix time it expires at.
	 */
	private function rows( string $prefix, string $name, int $timeout ) {
		global $wpdb;

		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => $prefix . 'timeout_' . $name,
				'option_value' => (string) $timeout,
				'autoload'     => 'off',
			)
		);
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => $prefix . $name,
				'option_value' => 'value',
				'autoload'     => 'off',
			)
		);
	}

	public function test_counts_three_expired_of_five() {
		$this->transient( 'perfdbc_a', 100 );
		$this->transient( 'perfdbc_b', 200 );
		$this->transient( 'perfdbc_c', 300 );
		$this->transient( 'perfdbc_live1', -100 );
		$this->transient( 'perfdbc_live2', -200 );

		$count = ( new ExpiredTransients() )->count( $this->now );

		$this->assertSame( 3, $count['number'] );
		$timeout_bytes = array_sum( array_map( static fn( $s ) => strlen( (string) $s ), array( $this->now - 100, $this->now - 200, $this->now - 300 ) ) );
		$this->assertSame( $timeout_bytes + 3 * 10, $count['bytes'] );
	}

	public function test_site_transient_counted_on_single_site_only() {
		global $wpdb;

		$this->rows( '_site_transient_', 'perfdbc_site', $this->now - 100 );
		$sitemeta = is_multisite() ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->sitemeta}" ) : 0;

		$kind = new ExpiredTransients();
		$kind->count( $this->now );
		$kind->examples( $this->now );
		$kind->ids( $this->now, 500 );

		if ( is_multisite() ) {
			$this->assertSame( 0, $kind->count( $this->now )['number'] );
			$this->assertSame( $sitemeta, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->sitemeta}" ) );
			return;
		}
		$this->assertSame( 1, $kind->count( $this->now )['number'] );
		$this->assertSame( array( '_site_transient_timeout_perfdbc_site' ), $kind->ids( $this->now, 500 ) );
		$examples = $kind->examples( $this->now );
		$this->assertSame( 'perfdbc_site', $examples[0]['title'] );
		$this->assertSame( 'Site transient', $examples[0]['type'] );
	}

	public function test_value_row_without_timeout_is_not_counted_and_ids_are_by_option_id() {
		update_option( '_transient_perfdbc_forever', 'value', false );
		$this->rows( '_transient_', 'perfdbc_second', $this->now - 10 );
		$this->rows( '_transient_', 'perfdbc_first', $this->now - 1000 );

		$kind = new ExpiredTransients();

		$this->assertSame( 2, $kind->count( $this->now )['number'] );
		$this->assertSame( array( '_transient_timeout_perfdbc_second', '_transient_timeout_perfdbc_first' ), $kind->ids( $this->now, 500 ) );
		$this->assertSame( array( '_transient_timeout_perfdbc_second' ), $kind->ids( $this->now, 1 ) );

		$examples = $kind->examples( $this->now );
		$this->assertSame( 'perfdbc_first', $examples[0]['title'] );
		$this->assertSame( 'Transient', $examples[0]['type'] );
		$this->assertSame( wp_date( 'Y-m-d H:i:s', $this->now - 1000 ), $examples[0]['date'] );
	}

	public function test_underscore_in_prefix_is_not_a_wildcard() {
		$this->rows( '_transientX', 'perfdbc_odd', $this->now - 100 );
		$this->rows( 'xtransient_', 'perfdbc_odd', $this->now - 100 );

		$this->assertSame( 0, ( new ExpiredTransients() )->count( $this->now )['number'] );
	}

	public function test_object_cache_with_no_rows() {
		wp_using_ext_object_cache( true );
		$kind = new ExpiredTransients();

		$this->assertSame(
			array(
				'number' => 0,
				'bytes'  => 0,
			),
			$kind->count( $this->now )
		);
		$this->assertSame( 'Transients live in your object cache; nothing to clean here', $kind->notice( 0 ) );
		$this->assertNull( $kind->notice( 3 ) );

		wp_using_ext_object_cache( false );
		$this->assertNull( $kind->notice( 0 ) );
	}

	public function test_count_query_is_capped() {
		$this->transient( 'perfdbc_a', 100 );
		$this->transient( 'perfdbc_b', 100 );

		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $capture );
		( new ExpiredTransients() )->count( $this->now );
		remove_filter( 'query', $capture );

		$this->assertCount( 1, $queries );
		$this->assertStringContainsString( 'LIMIT ' . Kind::CAP, $queries[0] );
		$this->assertSame( 1, ( new ExpiredTransients() )->count( $this->now, 1 )['number'] );
	}

	public function test_reading_changes_no_table() {
		$this->transient( 'perfdbc_a', 100 );
		$this->rows( '_site_transient_', 'perfdbc_site', $this->now - 100 );
		$before = $this->row_counts();

		$kind = new ExpiredTransients();
		$kind->count( $this->now );
		$kind->examples( $this->now );
		$kind->ids( $this->now, 500 );

		$this->assertSame( $before, $this->row_counts() );
	}

	public function test_identity() {
		$kind = new ExpiredTransients();
		$this->assertSame( 'expired_transients', $kind->key() );
		$this->assertSame( 'transient', $kind->object_type() );
		$this->assertSame( 'Expired transients', $kind->label() );
	}

	/**
	 * Row count of every WordPress table.
	 *
	 * @return array<string, int>
	 */
	private function row_counts(): array {
		global $wpdb;

		$counts = array();
		foreach ( $wpdb->tables( 'all' ) as $table ) {
			$counts[ $table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}
		return $counts;
	}
}
