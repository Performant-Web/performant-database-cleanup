<?php
/**
 * Network screen budget (SPEC §10).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's hooks, fired to test.

namespace Performant\DatabaseCleanup\Tests\Network;

use Performant\DatabaseCleanup\Admin\NetworkScreen;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers the queries the network screen costs.
 */
class NetworkBudgetTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; the multisite PHPUnit run covers it.' );
		}
		wp_dequeue_script( 'perfdbc-network' );
		wp_deregister_script( 'perfdbc-network' );
		$super = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $super );
		wp_set_current_user( $super );
	}

	public function test_render_and_one_overview_page_on_thirty_sites() {
		global $wpdb;
		self::factory()->blog->create_many( 29 );
		wp_cache_flush();
		// What any admin request has loaded before our screen runs: the user and the autoloaded options.
		current_user_can( 'manage_network_options' );
		get_option( 'home' );

		rest_get_server(); // Routes are registered before any admin screen fetches; keep that out of the window.

		$log = array();
		add_filter(
			'query',
			static function ( $sql ) use ( &$log ) {
				$log[] = $sql;
				return $sql;
			}
		);
		$before = $wpdb->num_queries;
		ob_start();
		NetworkScreen::enqueue( 'settings_page_' . NetworkScreen::SLUG );
		NetworkScreen::render();
		ob_end_clean();
		$request = new WP_REST_Request( 'GET', '/perfdbc/v1/network/overview' );
		$request->set_param( 'page', 1 );
		$response = rest_do_request( $request );
		$cost     = $wpdb->num_queries - $before;
		$report   = implode( "\n", array_map( static fn( $q ) => substr( $q, 0, 120 ), $log ) );

		$this->assertSame( 200, $response->get_status() );
		$info = array_filter( $log, static fn( $q ) => false !== stripos( $q, 'information_schema' ) );
		$this->assertCount( 1, $info, $report );
		foreach ( $log as $sql ) {
			$this->assertDoesNotMatchRegularExpression( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP)\b/i', $sql, 'A write on opening: ' . $sql );
		}
		$this->assertLessThanOrEqual( 26, $cost, $report );
	}

	public function test_another_network_screen_costs_nothing_of_ours() {
		// The hook wiring (the settings_page_ suffix reaching admin_enqueue_scripts in network admin) is proved in a
		// real browser by network.spec (#86), whose screen only fills when the script loads.
		global $wpdb;
		$before = $wpdb->num_queries;
		NetworkScreen::enqueue( 'index.php' );
		$this->assertSame( $before, $wpdb->num_queries );
		$this->assertFalse( wp_script_is( 'perfdbc-network', 'registered' ) );
	}
}
