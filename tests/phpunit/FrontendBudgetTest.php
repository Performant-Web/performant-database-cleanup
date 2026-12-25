<?php
/**
 * Front-end budget: nothing of ours loads or queries on a normal page (SPEC §10).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's hooks, fired to test.

namespace Performant\DatabaseCleanup\Tests;

use Performant\DatabaseCleanup\Plugin;
use WP_UnitTestCase;

/**
 * Covers the "never cost anything on a normal page load" rule.
 */
class FrontendBudgetTest extends WP_UnitTestCase {

	public function test_no_assets_on_the_front_end_or_the_dashboard() {
		do_action( 'wp_enqueue_scripts' );
		set_current_screen( 'dashboard' );
		do_action( 'admin_enqueue_scripts', 'index.php' );

		foreach ( array( wp_scripts(), wp_styles() ) as $registry ) {
			foreach ( array_keys( $registry->registered ) as $handle ) {
				$this->assertStringStartsNotWith( 'perfdbc', (string) $handle );
			}
		}
	}

	public function test_boot_runs_no_query() {
		global $wpdb;
		$before = $wpdb->num_queries;
		Plugin::boot();
		$this->assertSame( $before, $wpdb->num_queries );
	}
}
