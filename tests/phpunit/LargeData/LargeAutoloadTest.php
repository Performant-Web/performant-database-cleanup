<?php
/**
 * The autoload report on a 500,000-row options table (SPEC §10, §12 edge cases).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\LargeData;

use Performant\DatabaseCleanup\Report\Autoload;
use Performant\DatabaseCleanup\Tests\Fixtures\LargeData;
use WP_UnitTestCase;

/**
 * Two queries, and the index the total query reads.
 *
 * @group large-data
 */
class LargeAutoloadTest extends WP_UnitTestCase {

	use LargeData;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		self::remember_rows();
	}

	public static function tear_down_after_class(): void {
		parent::tear_down_after_class();
		self::assert_nothing_left();
	}

	/**
	 * Build the options table.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->build_options();
		Autoload::reset();
	}

	/**
	 * Remove the rows.
	 */
	public function tear_down(): void {
		$this->remove_large_data();
		Autoload::reset();
		parent::tear_down();
	}

	public function test_the_report_makes_exactly_two_queries() {
		global $wpdb;
		$this->assertGreaterThanOrEqual( 500000, $this->table_rows()['options'] );

		$before = $wpdb->num_queries;
		$start  = microtime( true );
		$report = Autoload::read();
		$this->record_time( 'autoload report', microtime( true ) - $start );

		$this->assertSame( 2, $wpdb->num_queries - $before );
		$this->assertGreaterThanOrEqual( self::AUTOLOADED * 100, $report['total_bytes'] );
		$this->assertLessThanOrEqual( 20, count( $report['top'] ) );
	}

	public function test_the_total_query_plan_is_recorded() {
		global $wpdb;

		$values = wp_autoload_values_to_autoload();
		$in     = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
		$plan   = $wpdb->get_results( $wpdb->prepare( "EXPLAIN SELECT SUM( LENGTH( option_value ) ) FROM {$wpdb->options} WHERE autoload IN ( $in )", $values ), ARRAY_A ); // phpcs:ignore WordPress.DB

		$this->assertNotEmpty( $plan );
		// Recorded, not asserted: MariaDB 10.11 and MySQL 8 report `autoload` as the key.
		fwrite( STDERR, "\n[large-data] autoload total EXPLAIN key: " . ( $plan[0]['key'] ?? 'none' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}
}
