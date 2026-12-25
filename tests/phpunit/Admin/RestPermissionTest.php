<?php
/**
 * REST permissions (SPEC §9 component 15).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's REST server global and hook.

namespace Performant\DatabaseCleanup\Tests\Admin;

use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers GET /perfdbc/v1/report.
 */
class RestPermissionTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function get_report(): \WP_REST_Response {
		global $wp_rest_server;
		return $wp_rest_server->dispatch( new WP_REST_Request( 'GET', '/perfdbc/v1/report' ) );
	}

	public function test_guest_gets_401() {
		wp_set_current_user( 0 );
		$response = $this->get_report();
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
	}

	/**
	 * A role without manage_options is refused.
	 *
	 * @dataProvider roles
	 * @param string $role Role.
	 */
	public function test_other_roles_get_403( string $role ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		$this->assertSame( 403, $this->get_report()->get_status() );
	}

	public function roles(): array {
		return array(
			'subscriber' => array( 'subscriber' ),
			'editor'     => array( 'editor' ),
		);
	}

	public function test_administrator_gets_the_report() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = $this->get_report();
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'tables', 'autoload', 'counts' ), array_keys( $data ) );
		$this->assertArrayHasKey( 'items', $data['tables'] );
		$this->assertArrayHasKey( 'threshold_bytes', $data['autoload'] );
		$this->assertSame( '{}', wp_json_encode( $data['counts'] ) );
	}

	public function test_counts_echo_the_stored_option() {
		update_option( 'perfdbc_counts', array( 'revisions' => array( 'count' => 3 ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( 'revisions' => array( 'count' => 3 ) ), $this->get_report()->get_data()['counts'] );
	}

	/**
	 * The count route refuses guests and non-administrators and makes no ticket.
	 *
	 * @dataProvider count_users
	 * @param string $role   Role, empty for a guest.
	 * @param int    $status Expected status.
	 */
	public function test_count_route_is_refused( string $role, int $status ) {
		global $wp_rest_server;
		wp_set_current_user( '' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );
		$request = new WP_REST_Request( 'POST', '/perfdbc/v1/count' );
		$request->set_body_params( array( 'kind' => 'auto_drafts' ) );
		$this->assertSame( $status, $wp_rest_server->dispatch( $request )->get_status() );
		$this->assertFalse( get_transient( 'perfdbc_ticket_auto_drafts' ) );
	}

	public function count_users(): array {
		return array(
			'guest'      => array( '', 401 ),
			'subscriber' => array( 'subscriber', 403 ),
			'editor'     => array( 'editor', 403 ),
		);
	}
}
