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
		$booted = new \ReflectionProperty( Plugin::class, 'booted' );
		$booted->setAccessible( true );
		$booted->setValue( null, false );

		// A front-end request: not the admin, not REST. The hooks are re-added under the same keys, so WordPress keeps one copy.
		set_current_screen( 'front' );
		$before = $wpdb->num_queries;
		Plugin::boot();
		$after = $wpdb->num_queries;

		$this->assertTrue( $booted->getValue(), 'boot() ran again.' );
		$this->assertFalse( is_admin() );
		$this->assertFalse( defined( 'REST_REQUEST' ) );
		$this->assertSame( $before, $after, 'Plugin::boot() ran a query on the front end.' );
	}

	public function tear_down() {
		$booted = new \ReflectionProperty( Plugin::class, 'booted' );
		$booted->setAccessible( true );
		$booted->setValue( null, true );
		parent::tear_down();
	}
}
