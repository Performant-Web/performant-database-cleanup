<?php
/**
 * The network overview on a network with 1,000 extra tables (SPEC §8 F7, §10, §15 item 7).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixture tables are real tables.

namespace Performant\DatabaseCleanup\Tests\LargeData;

use Performant\DatabaseCleanup\Network\Overview;
use WP_UnitTestCase;

/**
 * One information_schema query, a bounded query count, and sizes the probe tables don't change.
 *
 * @group large-data
 */
class LargeNetworkOverviewTest extends WP_UnitTestCase {

	/**
	 * Sites created here. Creating tables commits the test transaction, so they must be deleted by hand.
	 *
	 * @var int[]
	 */
	private array $blogs = array();

	/**
	 * Names of the probe tables standing in for 100 more sites.
	 *
	 * @return string[]
	 */
	private static function probe_names(): array {
		global $wpdb;
		$names = array();
		for ( $n = 5001; $n <= 6000; $n++ ) {
			$names[] = $wpdb->base_prefix . $n . '_perfdbc_probe';
		}
		return $names;
	}

	/**
	 * Every probe table that exists.
	 *
	 * @return string[]
	 */
	private static function probes_left(): array {
		global $wpdb;
		return (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', '%\_perfdbc\_probe' ) );
	}

	public static function tear_down_after_class(): void {
		global $wpdb;
		foreach ( self::probe_names() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
		parent::tear_down_after_class();
		self::assertSame( array(), self::probes_left(), 'A probe table was left behind.' );
	}

	public function set_up(): void {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; the multisite PHPUnit run covers it.' );
		}
		// Real tables: information_schema does not list temporary ones.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	public function tear_down(): void {
		global $wpdb;
		foreach ( self::probe_names() as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
		foreach ( $this->blogs as $id ) {
			wpmu_delete_blog( $id, true );
		}
		parent::tear_down();
	}

	/**
	 * Create 1,000 one-column InnoDB tables.
	 */
	private function make_probes(): void {
		global $wpdb;
		foreach ( self::probe_names() as $table ) {
			$wpdb->query( "CREATE TABLE `{$table}` ( id INT ) ENGINE=InnoDB" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
	}

	/**
	 * Page 1, with the query counts and the wall time.
	 *
	 * @return array{ page: array, schema: int, all: int, seconds: float }
	 */
	private function measure(): array {
		$schema = 0;
		$all    = 0;
		$cb     = static function ( $query ) use ( &$schema, &$all ) {
			++$all;
			if ( false !== stripos( $query, 'information_schema' ) ) {
				++$schema;
			}
			return $query;
		};
		add_filter( 'query', $cb );
		$start = microtime( true );
		$page  = ( new Overview() )->page( 1 );
		$time  = microtime( true ) - $start;
		remove_filter( 'query', $cb );
		return array(
			'page'    => $page,
			'schema'  => $schema,
			'all'     => $all,
			'seconds' => $time,
		);
	}

	public function test_a_thousand_extra_tables_change_nothing_and_the_queries_stay_low() {
		$have = (int) get_sites(
			array(
				'count'   => true,
				'deleted' => 0,
			)
		);
		for ( $i = $have; $i < 30; $i++ ) {
			$this->blogs[] = self::factory()->blog->create();
		}

		$without = $this->measure();
		$this->make_probes();
		$with = $this->measure();

		fwrite( STDERR, sprintf( "\n[large-data] network overview page 1 without probe tables: %.3f s; with 1,000: %.3f s", $without['seconds'], $with['seconds'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		$this->assertSame( 1, $with['schema'] );
		$this->assertLessThanOrEqual( 26, $with['all'] );
		$this->assertTrue( $with['page']['sizes_known'] );
		$this->assertSame( array_column( $without['page']['sites'], 'size_mb', 'id' ), array_column( $with['page']['sites'], 'size_mb', 'id' ) );
	}
}
