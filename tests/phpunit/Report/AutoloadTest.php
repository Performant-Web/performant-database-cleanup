<?php
/**
 * Autoload report: total, 20 largest, owner guess, level (SPEC F2).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Report;

use Performant\DatabaseCleanup\Report\Autoload;
use WP_UnitTestCase;

/**
 * Covers Autoload::read().
 */
class AutoloadTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Autoload::reset();
	}

	public function tear_down(): void {
		Autoload::reset();
		wp_cache_delete( 'plugins', 'plugins' );
		parent::tear_down();
	}

	private function seed_options( int $count ): void {
		for ( $i = 1; $i <= $count; $i++ ) {
			// Sizes above any core option; two share a size to test the name tiebreak.
			$size = 200000 + ( $i % 3 ) * 1000 + $i;
			add_option( sprintf( 'zz_fixture_%02d', $i ), str_repeat( 'a', $size ), '', 'yes' );
		}
	}

	public function test_top_is_the_20_largest_and_total_matches_a_direct_sum(): void {
		global $wpdb;
		$this->seed_options( 25 );
		add_option( 'zz_same_a', str_repeat( 'b', 900000 ), '', 'yes' );
		add_option( 'zz_same_b', str_repeat( 'b', 900000 ), '', 'yes' );

		$report = Autoload::read();

		$this->assertCount( 20, $report['top'] );
		$this->assertSame( 'zz_same_a', $report['top'][0]['name'] );
		$this->assertSame( 'zz_same_b', $report['top'][1]['name'] );
		$bytes  = wp_list_pluck( $report['top'], 'bytes' );
		$sorted = $bytes;
		rsort( $sorted );
		$this->assertSame( $sorted, $bytes );

		$in = "'" . implode( "','", wp_autoload_values_to_autoload() ) . "'";
		$this->assertSame(
			(int) $wpdb->get_var( "SELECT SUM( LENGTH( option_value ) ) FROM {$wpdb->options} WHERE autoload IN ( {$in} )" ), // phpcs:ignore WordPress.DB
			$report['total_bytes']
		);
	}

	public function test_non_autoloaded_option_is_excluded(): void {
		add_option( 'zz_not_autoloaded', str_repeat( 'c', 3000000 ), '', false );
		$report = Autoload::read();
		$this->assertNotContains( 'zz_not_autoloaded', wp_list_pluck( $report['top'], 'name' ) );
		$this->assertLessThan( 3000000, $report['total_bytes'] );
	}

	public function test_two_queries_then_none(): void {
		global $wpdb;
		get_plugins();
		$before = $wpdb->num_queries;
		Autoload::read();
		$this->assertSame( 2, $wpdb->num_queries - $before );
		Autoload::read();
		$this->assertSame( 2, $wpdb->num_queries - $before );
	}

	public function test_owner_guess(): void {
		$plugins = array(
			'' => array(
				'perf-test-guess/perf-test-guess.php' => array( 'Name' => 'Perf Test Guess' ),
			),
		);
		wp_cache_set( 'plugins', $plugins, 'plugins' );
		add_option( 'perf_test_guess_data', str_repeat( 'd', 500000 ), '', 'yes' );
		add_option( 'zz_unknown_option', str_repeat( 'e', 500000 ), '', 'yes' );

		$owners = array_column( Autoload::read()['top'], 'owner', 'name' );

		$this->assertSame( 'Perf Test Guess', $owners['perf_test_guess_data'] );
		$this->assertNull( $owners['zz_unknown_option'] );
	}

	public function test_woocommerce_owner(): void {
		if ( ! file_exists( WP_PLUGIN_DIR . '/woocommerce/woocommerce.php' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed.' );
		}
		wp_cache_delete( 'plugins', 'plugins' );
		add_option( 'woocommerce_fixture_big', str_repeat( 'f', 500000 ), '', 'yes' );
		$owners = array_column( Autoload::read()['top'], 'owner', 'name' );
		$this->assertSame( 'WooCommerce', $owners['woocommerce_fixture_big'] );
	}

	public function test_level_follows_core_filter(): void {
		add_filter( 'site_status_autoloaded_options_size_limit', static fn() => 1 );
		$this->assertSame( 'amber', Autoload::read()['level'] );
		$this->assertSame( 1, Autoload::read()['threshold_bytes'] );

		remove_all_filters( 'site_status_autoloaded_options_size_limit' );
		Autoload::reset();
		add_filter( 'site_status_autoloaded_options_size_limit', static fn() => PHP_INT_MAX );
		$this->assertSame( 'green', Autoload::read()['level'] );
	}

	public function test_default_threshold_is_core_value(): void {
		$this->assertSame( 800000, Autoload::read()['threshold_bytes'] );
	}

	public function test_autoload_column_is_unchanged(): void {
		global $wpdb;
		$this->seed_options( 3 );
		$sql    = "SELECT option_name, autoload FROM {$wpdb->options} ORDER BY option_name";
		$before = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB
		Autoload::read();
		$this->assertEquals( $before, $wpdb->get_results( $sql ) ); // phpcs:ignore WordPress.DB
	}
}
