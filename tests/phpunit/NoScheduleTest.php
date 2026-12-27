<?php
/**
 * Must never 4: nothing runs unless an administrator presses the button (SPEC §7, §12).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's REST server global.

namespace Performant\DatabaseCleanup\Tests;

use Performant\DatabaseCleanup\Admin\Screen;
use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Network\Sites;
use Performant\DatabaseCleanup\Plugin;
use Performant\DatabaseCleanup\Tests\Run\RunTestCase;
use WP_REST_Request;

/**
 * Every ordinary path through the plugin leaves no scheduled work of ours behind; a run schedules exactly
 * its own steps and they are gone once it ends.
 */
class NoScheduleTest extends RunTestCase {

	/**
	 * The administrator using the screen and the routes.
	 *
	 * @var int
	 */
	private $admin;

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function call( string $method, string $route, array $params = array() ): \WP_REST_Response {
		global $wp_rest_server;
		$request = new WP_REST_Request( $method, '/perfdbc/v1/' . $route );
		$request->set_body_params( $params );
		return $wp_rest_server->dispatch( $request );
	}

	/**
	 * Our WP-Cron hooks still pending on this site.
	 *
	 * @return string[]
	 */
	private function pending_cron_hooks(): array {
		$hooks = array();
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( str_starts_with( (string) $hook, 'perfdbc_' ) ) {
					$hooks[] = (string) $hook;
				}
			}
		}
		return $hooks;
	}

	/**
	 * Our pending Action Scheduler actions, when Action Scheduler is loaded.
	 *
	 * @return string[]
	 */
	private function pending_actions(): array {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return array();
		}
		return array_values(
			as_get_scheduled_actions(
				array(
					'group'    => Jobs::GROUP,
					'status'   => 'pending',
					'per_page' => -1,
				),
				'ids'
			)
		);
	}

	private function assert_nothing_scheduled( string $when ): void {
		$this->assertSame( array(), $this->pending_cron_hooks(), "No WP-Cron event of ours after {$when}." );
		$this->assertSame( array(), $this->pending_actions(), "No Action Scheduler action of ours after {$when}." );
	}

	public function test_activation_boot_and_reading_schedule_nothing() {
		do_action( 'activate_plugin', 'performant-database-cleanup/performant-database-cleanup.php' );
		do_action( 'activated_plugin', 'performant-database-cleanup/performant-database-cleanup.php' );
		$this->assert_nothing_scheduled( 'activation' );

		Plugin::boot();
		$this->assert_nothing_scheduled( 'boot' );

		ob_start();
		Screen::render();
		ob_end_clean();
		$this->assert_nothing_scheduled( 'opening the screen' );

		$this->call( 'GET', 'report' );
		$this->assert_nothing_scheduled( 'GET /report' );

		foreach ( array_merge( Ticket::KEYS, array( 'orphans' ) ) as $kind ) {
			$this->call( 'POST', 'count', array( 'kind' => $kind ) );
		}
		$this->assert_nothing_scheduled( 'counting every kind and the orphans' );

		$this->call( 'GET', 'status' );
		$this->assert_nothing_scheduled( 'GET /status' );
	}

	public function test_a_run_schedules_exactly_its_own_steps_and_they_end() {
		$this->auto_drafts( 2 );
		$this->call( 'POST', 'count', array( 'kind' => 'auto_drafts' ) );
		$this->assert_nothing_scheduled( 'counting, before the button' );

		// The first run needs the backup tick; it is a prompt, not a gate.
		$response = $this->call(
			'POST',
			'run',
			array(
				'kind'             => 'auto_drafts',
				'backup_confirmed' => true,
			)
		);
		$this->assertSame( 202, $response->get_status() );

		$expected = array( Jobs::HOOK . 'clean_auto_drafts' );
		$this->assertSame( $expected, $this->pending_cron_hooks(), 'Exactly one pending step for this kind.' );

		$this->step_to_end( 'auto_drafts' );
		$this->assert_nothing_scheduled( 'the run ended' );
	}

	public function test_the_network_queue_schedules_only_its_own_step_on_the_main_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		Plugin::boot();
		Sites::hook();
		$super = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $super );
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		$this->auto_drafts( 2 );
		restore_current_blog();

		$sites = new Sites();
		$sites->queue_status();
		$this->assert_nothing_scheduled( 'a network status read' );

		$sites->count( $site, 'auto_drafts', $super );
		$this->assert_nothing_scheduled( 'a network count' );

		$sites->queue(
			array(
				array(
					'site' => $site,
					'kind' => 'auto_drafts',
				),
			),
			$super
		);
		$this->assertSame( array( Jobs::HOOK . Sites::QUEUE ), $this->pending_cron_hooks(), 'Only the queue step, on the main site.' );
		switch_to_blog( $site );
		$this->assertSame( array(), $this->pending_cron_hooks(), 'Nothing on the counted site.' );
		restore_current_blog();
	}
}
