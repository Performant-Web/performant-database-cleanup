<?php
/**
 * GET network/overview: arguments, paging, read only, single-site registration (SPEC §9, §10).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's REST server global and hook.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Tests read the database directly.

namespace Performant\DatabaseCleanup\Tests\Network;

use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers GET /perfdbc/v1/network/overview through the REST server.
 */
class NetworkRestOverviewTest extends WP_UnitTestCase {

	private const ROUTE = '/perfdbc/v1/network/overview';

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

	/**
	 * Skip unless this is a multisite run; the multisite PHPUnit run covers the rest of the class.
	 */
	private function require_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; the multisite PHPUnit run covers it.' );
		}
	}

	/**
	 * Log in as a super administrator.
	 */
	private function as_super_administrator(): void {
		$super = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $super );
		wp_set_current_user( $super );
	}

	/**
	 * GET the overview with query arguments.
	 *
	 * @param array<string, mixed> $query Query arguments.
	 */
	private function overview( array $query = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_query_params( $query );
		return rest_do_request( $request );
	}

	/**
	 * Create sites until the network has the given number of live ones.
	 *
	 * @param int $total Live sites wanted, the main site included.
	 */
	private function make_sites( int $total ): void {
		$have = (int) get_sites(
			array(
				'count'   => true,
				'deleted' => 0,
			)
		);
		for ( $i = $have; $i < $total; $i++ ) {
			self::factory()->blog->create();
		}
	}

	/**
	 * Rows in each live site's options table, by site id.
	 *
	 * @return array<int, int>
	 */
	private function option_rows(): array {
		global $wpdb;

		$counts = array();
		$ids    = get_sites(
			array(
				'number'  => 0,
				'deleted' => 0,
				'fields'  => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			$table               = $wpdb->get_blog_prefix( (int) $id ) . 'options';
			$counts[ (int) $id ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $counts;
	}

	/**
	 * Page 0 and a page that is not a number are refused with WordPress's own 400.
	 *
	 * @dataProvider bad_pages
	 * @param mixed $page Page value sent.
	 */
	public function test_bad_page_is_refused( $page ) {
		$this->require_multisite();
		$this->as_super_administrator();

		$response = $this->overview( array( 'page' => $page ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
	}

	public function bad_pages(): array {
		return array(
			'zero' => array( 0 ),
			'text' => array( 'x' ),
		);
	}

	/**
	 * Page 2 of 30 sites holds the last 10.
	 */
	public function test_second_page_of_thirty_sites_has_ten() {
		$this->require_multisite();
		$this->as_super_administrator();
		$this->make_sites( 30 );

		$data = $this->overview( array( 'page' => 2 ) )->get_data();

		$this->assertSame( 2, $data['page'] );
		$this->assertSame( 2, $data['pages'] );
		$this->assertSame( 30, $data['total'] );
		$this->assertCount( 10, $data['sites'] );
	}

	/**
	 * Reading the overview writes nothing: every site's options table keeps its row count.
	 */
	public function test_nothing_is_written() {
		$this->require_multisite();
		$this->as_super_administrator();
		$this->make_sites( 30 );
		$before = $this->option_rows();

		$this->overview( array( 'page' => 1 ) );
		$this->overview( array( 'page' => 2 ) );

		$this->assertSame( $before, $this->option_rows() );
	}

	/**
	 * On a single site the route is not registered: WordPress answers its own 404.
	 */
	public function test_single_site_does_not_register_the_route() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single-site only; the multisite PHPUnit run registers the route.' );
		}
		global $wp_rest_server;

		$this->assertArrayNotHasKey( self::ROUTE, $wp_rest_server->get_routes() );
		$response = $this->overview();
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'rest_no_route', $response->get_data()['code'] );
	}
}
