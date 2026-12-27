<?php
/**
 * Network REST permissions: super administrators only (SPEC §8 F7, §12 Security).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's REST server global and hook.

namespace Performant\DatabaseCleanup\Tests\Network;

use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Network\Sites;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers the v0.2 network routes. Add each new route as a row of network_routes().
 */
class NetworkPermissionTest extends WP_UnitTestCase {

	/**
	 * A site with something to count.
	 *
	 * @var int
	 */
	private int $site = 0;
	/**
	 * Log lines per site before the request.
	 *
	 * @var array<int, int>
	 */
	private array $logs = array();

	/**
	 * Log lines on the test site and the main site.
	 *
	 * @return array<int, int>
	 */
	private function log_lines(): array {
		$lines = array();
		foreach ( array( $this->site, get_main_site_id() ) as $site ) {
			switch_to_blog( $site );
			$lines[ $site ] = count( (array) get_option( Events::OPTION, array() ) );
			restore_current_blog();
		}
		return $lines;
	}

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; the multisite PHPUnit run covers it.' );
		}
		Sites::hook();
		$this->site = self::factory()->blog->create();
		$this->logs = $this->log_lines();
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		wp_clear_scheduled_hook( Jobs::HOOK . Sites::QUEUE );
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
			'count'    => array( 'POST', 'network/count' ),
			'run'      => array( 'POST', 'network/run' ),
			'cancel'   => array( 'POST', 'network/cancel' ),
		);
	}

	/**
	 * A request with a valid body, so only the permission can refuse it.
	 *
	 * @param string $method Method.
	 * @param string $route  Route under perfdbc/v1.
	 */
	private function request( string $method, string $route ): WP_REST_Request {
		$request = new WP_REST_Request( $method, '/perfdbc/v1/' . $route );
		if ( in_array( $route, array( 'network/count', 'network/run' ), true ) ) {
			$request->set_body_params(
				array(
					'site'             => $this->site,
					'kind'             => 'auto_drafts',
					'backup_confirmed' => true,
				)
			);
		}
		return $request;
	}

	/**
	 * No ticket, count, job or log line on the site, the main site or the queue.
	 */
	private function assert_nothing_happened(): void {
		foreach ( array( $this->site, get_main_site_id() ) as $site ) {
			switch_to_blog( $site );
			$this->assertFalse( get_transient( 'perfdbc_ticket_auto_drafts' ) );
			$this->assertSame( array(), (array) get_option( Ticket::COUNTS_OPTION, array() ) );
			$this->assertFalse( Jobs::status( 'clean_auto_drafts' )['running'] );
			restore_current_blog();
		}
		$this->assertSame( $this->logs, $this->log_lines() );
		$this->assertSame( 'idle', ( new Sites() )->queue_status()['state'] );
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
		$response = rest_do_request( $this->request( $method, $route ) );

		$this->assertSame( $status, $response->get_status() );
		$this->assert_nothing_happened();
	}

	/**
	 * A super administrator's cookie request without a nonce loses its user, so the routes refuse it.
	 *
	 * @dataProvider network_routes
	 * @param string $method Method.
	 * @param string $route  Route under perfdbc/v1.
	 */
	public function test_cookie_request_without_nonce_is_refused( string $method, string $route ) {
		global $wp_rest_auth_cookie;
		$super = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $super );
		wp_set_current_user( $super );
		$wp_rest_auth_cookie = true;
		unset( $_REQUEST['_wpnonce'], $_SERVER['HTTP_X_WP_NONCE'] );
		rest_cookie_check_errors( null );
		$wp_rest_auth_cookie = null;

		$response = rest_do_request( $this->request( $method, $route ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assert_nothing_happened();
	}

	/**
	 * A super administrator passes the permission check of every route (run and cancel answer 409 here:
	 * nothing counted, nothing running).
	 *
	 * @dataProvider network_routes
	 * @param string $method Method.
	 * @param string $route  Route under perfdbc/v1.
	 */
	public function test_super_administrator_is_let_through( string $method, string $route ) {
		$super = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $super );
		wp_set_current_user( $super );

		$response = rest_do_request( $this->request( $method, $route ) );

		$expected = in_array( $route, array( 'network/run', 'network/cancel' ), true ) ? 409 : 200;
		$this->assertSame( $expected, $response->get_status() );
	}
}
