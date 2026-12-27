<?php
/**
 * Network REST permissions: super administrators only (SPEC §8 F7, §12 Security).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's REST server global and hook.

namespace Performant\DatabaseCleanup\Tests\Network;

use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers the v0.2 network routes. Add each new route as a row of network_routes().
 */
class NetworkPermissionTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; the multisite PHPUnit run covers it.' );
		}
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Every network route: method and path under perfdbc/v1.
	 *
	 * @return array<string, array{ 0: string, 1: string }>
	 */
	public function network_routes(): array {
		return array(
			'overview' => array( 'GET', 'network/overview' ),
		);
	}

	/**
	 * Roles that are refused: role (empty for a guest) and the status WordPress gives.
	 *
	 * @return array<string, array{ 0: string, 1: int }>
	 */
	public function refused_roles(): array {
		return array(
			'guest'              => array( '', 401 ),
			'subscriber'         => array( 'subscriber', 403 ),
			'editor'             => array( 'editor', 403 ),
			'site administrator' => array( 'administrator', 403 ),
		);
	}

	/**
	 * Every route against every refused role.
	 *
	 * @return array<string, array{ 0: string, 1: string, 2: string, 3: int }>
	 */
	public function refused(): array {
		$cases = array();
		foreach ( $this->network_routes() as $name => $route ) {
			foreach ( $this->refused_roles() as $role => $expected ) {
				$cases[ $name . ' ' . $role ] = array( $route[0], $route[1], $expected[0], $expected[1] );
			}
		}
		return $cases;
	}

	/**
	 * A refused request gets its status and nothing else.
	 *
	 * @dataProvider refused
	 * @param string $method Method.
	 * @param string $route  Route under perfdbc/v1.
	 * @param string $role   Role, empty for a guest.
	 * @param int    $status Expected status.
	 */
	public function test_refused_requests_get_their_status( string $method, string $route, string $role, int $status ) {
		wp_set_current_user( '' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );
		$response = rest_do_request( new WP_REST_Request( $method, '/perfdbc/v1/' . $route ) );

		$this->assertSame( $status, $response->get_status() );
	}

	/**
	 * A super administrator gets every route.
	 *
	 * @dataProvider network_routes
	 * @param string $method Method.
	 * @param string $route  Route under perfdbc/v1.
	 */
	public function test_super_administrator_gets_200( string $method, string $route ) {
		$super = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $super );
		wp_set_current_user( $super );

		$response = rest_do_request( new WP_REST_Request( $method, '/perfdbc/v1/' . $route ) );

		$this->assertSame( 200, $response->get_status() );
	}
}
