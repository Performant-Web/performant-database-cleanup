<?php
/**
 * Two administrators at once: a count belongs to whoever made it, and one run per kind (SPEC §8 F4, Must never 3, §12).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's REST server global.

namespace Performant\DatabaseCleanup\Tests\Admin;

use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Run\Reminder;
use Performant\DatabaseCleanup\Tests\Run\RunTestCase;
use WP_REST_Request;

/**
 * Two administrators drive the count and run routes; the ticket is one per kind and holds whoever counted last.
 */
class TwoAdministratorsTest extends RunTestCase {

	/**
	 * First administrator.
	 *
	 * @var int
	 */
	private $ada;

	/**
	 * Second administrator.
	 *
	 * @var int
	 */
	private $bea;

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		$this->ada = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->bea = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->auto_drafts( 2 );
		// The backup tick is not in play here; it is covered by RestRunTest.
		Reminder::mark_done();
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function call( int $user_id, string $method, string $route, array $params = array() ): \WP_REST_Response {
		global $wp_rest_server;
		wp_set_current_user( $user_id );
		$request = new WP_REST_Request( $method, '/perfdbc/v1/' . $route );
		$request->set_body_params( $params );
		return $wp_rest_server->dispatch( $request );
	}

	private function count_kind( int $user_id, string $kind ): void {
		$response = $this->call( $user_id, 'POST', 'count', array( 'kind' => $kind ) );
		$this->assertSame( 200, $response->get_status() );
	}

	private function run_kind( int $user_id, string $kind ): \WP_REST_Response {
		return $this->call( $user_id, 'POST', 'run', array( 'kind' => $kind ) );
	}

	private function scheduled( string $kind ): bool {
		return false !== wp_next_scheduled( Jobs::HOOK . 'clean_' . $kind );
	}

	/**
	 * Ada counts, Bea counts: the ticket is Bea's, so Ada's run is refused and Bea's starts.
	 */
	public function test_a_count_belongs_to_the_administrator_who_made_it() {
		$this->count_kind( $this->ada, 'auto_drafts' );
		$this->count_kind( $this->bea, 'auto_drafts' );

		$refused = $this->run_kind( $this->ada, 'auto_drafts' );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'perfdbc_count_first', $refused->get_data()['code'] );
		$this->assertFalse( $this->scheduled( 'auto_drafts' ) );

		$this->assertSame( 202, $this->run_kind( $this->bea, 'auto_drafts' )->get_status() );
		$this->assertSame( $this->bea, Jobs::status( 'clean_auto_drafts' )['args']['user'] );
	}

	/**
	 * Tickets are per kind: two different kinds, counted by two administrators, both start.
	 */
	public function test_tickets_are_per_kind() {
		self::factory()->comment->create( array( 'comment_approved' => 'spam' ) );
		$this->count_kind( $this->ada, 'auto_drafts' );
		$this->count_kind( $this->bea, 'spam_comments' );

		$this->assertSame( 202, $this->run_kind( $this->ada, 'auto_drafts' )->get_status() );
		$this->assertSame( 202, $this->run_kind( $this->bea, 'spam_comments' )->get_status() );
		$this->assertTrue( $this->scheduled( 'auto_drafts' ) );
		$this->assertTrue( $this->scheduled( 'spam_comments' ) );
	}

	/**
	 * A kind already running cannot start again, even from a fresh count; the running job keeps its own total.
	 */
	public function test_a_second_administrator_cannot_start_a_second_run_of_the_same_kind() {
		$this->count_kind( $this->bea, 'auto_drafts' );
		$this->assertSame( 202, $this->run_kind( $this->bea, 'auto_drafts' )->get_status() );

		$this->auto_drafts( 1 );
		$this->count_kind( $this->ada, 'auto_drafts' );
		$again = $this->run_kind( $this->ada, 'auto_drafts' );

		$this->assertSame( 409, $again->get_status() );
		$this->assertSame( 'perfdbc_already_running', $again->get_data()['code'] );
		$job = Jobs::status( 'clean_auto_drafts' );
		$this->assertSame( 2, $job['args']['number'] );
		$this->assertSame( $this->bea, $job['args']['user'] );
	}

	/**
	 * Ada's count does not let Bea delete: Bea has no count of her own.
	 */
	public function test_delete_without_an_own_count_is_refused() {
		$this->count_kind( $this->ada, 'auto_drafts' );

		$response = $this->run_kind( $this->bea, 'auto_drafts' );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfdbc_count_first', $response->get_data()['code'] );
		$this->assertFalse( $this->scheduled( 'auto_drafts' ) );
		$this->assertIsArray( get_transient( 'perfdbc_ticket_auto_drafts' ) );
	}
}
