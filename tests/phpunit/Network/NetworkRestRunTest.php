<?php
/**
 * POST network/count, network/run and network/cancel (SPEC §8 F8, §15 item 8).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's REST server global and hook.

namespace Performant\DatabaseCleanup\Tests\Network;

use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Network\Sites;
use Performant\DatabaseCleanup\Run\Reminder;
use Performant\DatabaseCleanup\Tests\Run\RunTestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Drives the network write routes through the REST server.
 */
class NetworkRestRunTest extends RunTestCase {

	/**
	 * Sites 2, 3 and 4 of the test (ids).
	 *
	 * @var int[]
	 */
	private array $sites = array();

	public function set_up(): void {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; the multisite PHPUnit run covers it.' );
		}
		Sites::hook();
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		$super = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $super );
		wp_set_current_user( $super );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->sites[ $i ] = self::factory()->blog->create();
			switch_to_blog( $this->sites[ $i ] );
			$this->auto_drafts( 4 );
			restore_current_blog();
		}
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		wp_clear_scheduled_hook( Jobs::HOOK . Sites::QUEUE );
		parent::tear_down();
	}

	/**
	 * POST a network route.
	 *
	 * @param string               $route Route under network/.
	 * @param array<string, mixed> $body  Body.
	 */
	private function post( string $route, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/perfdbc/v1/network/' . $route );
		$request->set_body_params( $body );
		return rest_do_request( $request );
	}

	private function count_on( int $site ): void {
		$response = $this->post(
			'count',
			array(
				'site' => $site,
				'kind' => 'auto_drafts',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $site, $response->get_data()['site'] );
		$this->assertSame( 4, $response->get_data()['number'] );
	}

	private function run_one( int $site, bool $backup = true ): WP_REST_Response {
		return $this->post(
			'run',
			array(
				'site'             => $site,
				'kind'             => 'auto_drafts',
				'backup_confirmed' => $backup,
			)
		);
	}

	private function on( int $site, callable $work ) {
		switch_to_blog( $site );
		$out = $work();
		restore_current_blog();
		return $out;
	}

	private function drafts( int $site ): int {
		return $this->on(
			$site,
			static fn() => count(
				get_posts(
					array(
						'post_status' => 'auto-draft',
						'numberposts' => -1,
						'fields'      => 'ids',
					)
				)
			)
		);
	}

	private function reminder( int $site ): bool {
		return $this->on( $site, static fn() => Reminder::done() );
	}

	private function run_queue(): void {
		$hook  = Jobs::HOOK . Sites::QUEUE;
		$guard = 0;
		while ( $guard++ < 30 && false !== wp_next_scheduled( $hook ) ) {
			wp_clear_scheduled_hook( $hook );
			do_action( $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Our own hook.
		}
	}

	public function test_count_then_run_deletes_on_that_site_only(): void {
		list( $a, $b, $c ) = $this->sites;
		$this->count_on( $a );
		$response = $this->run_one( $a );
		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( array( $a ), array_column( $response->get_data()['started'], 'site' ) );

		$this->run_queue();
		$this->assertSame( 0, $this->drafts( $a ) );
		$this->assertSame( 4, $this->drafts( $b ) );
		$this->assertSame( 4, $this->drafts( $c ) );
	}

	public function test_count_of_an_unknown_site_is_404(): void {
		$response = $this->post(
			'count',
			array(
				'site' => 999999,
				'kind' => 'auto_drafts',
			)
		);
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'perfdbc_no_site', $response->get_data()['code'] );
	}

	public function test_run_without_a_count_is_count_first(): void {
		$response = $this->run_one( $this->sites[0] );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfdbc_count_first', $response->get_data()['code'] );
	}

	public function test_the_backup_tick_is_needed_once_per_site(): void {
		list( $a, $b ) = $this->sites;
		$this->count_on( $a );
		$response = $this->run_one( $a, false );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfdbc_backup_needed', $response->get_data()['code'] );
		$this->assertSame( 'idle', ( new Sites() )->queue_status()['state'] );
		$this->assertFalse( $this->reminder( $a ) );

		$this->assertSame( 202, $this->run_one( $a, true )->get_status() );
		$this->assertTrue( $this->reminder( $a ) );
		$this->assertFalse( $this->reminder( $b ) );
		$this->assertFalse( $this->reminder( get_main_site_id() ) );

		$this->run_queue();
		$this->auto_drafts_on( $a );
		$this->count_on( $a );
		$this->assertSame( 202, $this->run_one( $a, false )->get_status() );
	}

	private function auto_drafts_on( int $site ): void {
		$this->on( $site, fn() => $this->auto_drafts( 4 ) );
	}

	public function test_all_starts_the_counted_sites_and_skips_the_rest(): void {
		list( $a, $b, $c ) = $this->sites;
		$this->count_on( $a );
		$this->count_on( $c );
		$response = $this->post(
			'run',
			array(
				'all'              => true,
				'sites'            => array( $a, $b, $c ),
				'backup_confirmed' => true,
			)
		);
		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( array( $a, $c ), array_column( $response->get_data()['started'], 'site' ) );
		$this->assertSame( array( $b ), array_column( $response->get_data()['skipped'], 'site' ) );
		$this->assertTrue( $this->reminder( $a ) );
		$this->assertFalse( $this->reminder( $b ) );
		$this->assertTrue( $this->reminder( $c ) );

		$overview = rest_do_request( new WP_REST_Request( 'GET', '/perfdbc/v1/network/overview' ) )->get_data();
		$this->assertSame( 'running', $overview['queue']['state'] );

		$this->run_queue();
		$this->assertSame( 0, $this->drafts( $a ) );
		$this->assertSame( 4, $this->drafts( $b ) );
		$this->assertSame( 0, $this->drafts( $c ) );
	}

	public function test_all_with_nothing_counted_is_409(): void {
		$response = $this->post(
			'run',
			array(
				'all'              => true,
				'sites'            => $this->sites,
				'backup_confirmed' => true,
			)
		);
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfdbc_nothing_counted', $response->get_data()['code'] );
		$this->assertSame( $this->sites, array_column( $response->get_data()['data']['skipped'], 'site' ) );
	}

	public function test_both_forms_or_neither_is_400(): void {
		$this->count_on( $this->sites[0] );
		$both = $this->post(
			'run',
			array(
				'site'  => $this->sites[0],
				'kind'  => 'auto_drafts',
				'all'   => true,
				'sites' => $this->sites,
			)
		);
		$this->assertSame( 400, $both->get_status() );
		$this->assertSame( 'rest_invalid_param', $both->get_data()['code'] );
		$this->assertSame( 400, $this->post( 'run', array( 'backup_confirmed' => true ) )->get_status() );
		$this->assertSame( 'idle', ( new Sites() )->queue_status()['state'] );
	}

	public function test_a_run_while_a_queue_runs_is_409(): void {
		list( $a, $b ) = $this->sites;
		$this->count_on( $a );
		$this->assertSame( 202, $this->run_one( $a )->get_status() );
		$this->count_on( $b );
		$response = $this->run_one( $b );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfdbc_queue_running', $response->get_data()['code'] );
	}

	public function test_cancel(): void {
		$idle = $this->post( 'cancel' );
		$this->assertSame( 409, $idle->get_status() );
		$this->assertSame( 'perfdbc_not_running', $idle->get_data()['code'] );

		list( $a, , $c ) = $this->sites;
		$this->count_on( $a );
		$this->count_on( $c );
		$this->post(
			'run',
			array(
				'all'              => true,
				'sites'            => $this->sites,
				'backup_confirmed' => true,
			)
		);
		$response = $this->post( 'cancel' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'stopping' => true ), $response->get_data() );

		$this->run_queue();
		$this->assertSame( 4, $this->drafts( $c ) );
		$this->assertSame( 'idle', ( new Sites() )->queue_status()['state'] );
	}
}
