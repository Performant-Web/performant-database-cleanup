<?php
/**
 * POST run and cancel, GET status (SPEC §8 F4, F5, §9 component 15).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's REST server global.

namespace Performant\DatabaseCleanup\Tests\Admin;

use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Run\Reminder;
use Performant\DatabaseCleanup\Tests\Run\RunTestCase;
use WP_REST_Request;

/**
 * Covers the run, cancel and status routes.
 */
class RestRunTest extends RunTestCase {

	/**
	 * The administrator running.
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
		$this->auto_drafts( 2 );
		Reminder::mark_done();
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

	private function scheduled(): bool {
		return false !== wp_next_scheduled( Jobs::HOOK . 'clean_auto_drafts' );
	}

	/**
	 * No ticket, an old ticket and another user's ticket all give "Count first".
	 */
	public function test_run_refused_without_a_valid_ticket() {
		$response = $this->call( 'POST', 'run', array( 'kind' => 'auto_drafts' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfdbc_count_first', $response->get_data()['code'] );

		Ticket::create( 'auto_drafts', $this->admin, time() - 901 );
		$this->assertSame( 'perfdbc_count_first', $this->call( 'POST', 'run', array( 'kind' => 'auto_drafts' ) )->get_data()['code'] );

		Ticket::create( 'auto_drafts', self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 'perfdbc_count_first', $this->call( 'POST', 'run', array( 'kind' => 'auto_drafts' ) )->get_data()['code'] );
		$this->assertFalse( $this->scheduled() );
	}

	public function test_first_run_needs_the_backup_tick() {
		delete_option( 'perfdbc_settings' );
		$none = $this->call( 'POST', 'run', array( 'kind' => 'auto_drafts' ) );
		$this->assertSame( 'perfdbc_count_first', $none->get_data()['code'] );

		Ticket::create( 'auto_drafts', $this->admin );
		$refused = $this->call( 'POST', 'run', array( 'kind' => 'auto_drafts' ) );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'perfdbc_backup_needed', $refused->get_data()['code'] );
		$this->assertFalse( $this->scheduled() );
		$this->assertIsArray( get_transient( 'perfdbc_ticket_auto_drafts' ) );
		$this->assertFalse( Reminder::done() );

		$params = array(
			'kind'             => 'auto_drafts',
			'backup_confirmed' => true,
		);
		$ok     = $this->call( 'POST', 'run', $params );
		$this->assertSame( 202, $ok->get_status() );
		$this->assertTrue( Reminder::done() );

		$this->step_to_end( 'auto_drafts' );
		Ticket::create( 'auto_drafts', $this->admin );
		$this->assertSame( 202, $this->call( 'POST', 'run', array( 'kind' => 'auto_drafts' ) )->get_status() );
	}

	public function test_run_with_a_ticket_starts_once() {
		Ticket::create( 'auto_drafts', $this->admin );
		$response = $this->call( 'POST', 'run', array( 'kind' => 'auto_drafts' ) );

		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( 2, $response->get_data()['number'] );
		$this->assertSame( 'auto_drafts', $response->get_data()['kind'] );
		$this->assertFalse( get_transient( 'perfdbc_ticket_auto_drafts' ) );
		$this->assertTrue( $this->scheduled() );

		Ticket::create( 'auto_drafts', $this->admin );
		$again = $this->call( 'POST', 'run', array( 'kind' => 'auto_drafts' ) );
		$this->assertSame( 409, $again->get_status() );
		$this->assertSame( 'perfdbc_already_running', $again->get_data()['code'] );
		$this->assertIsArray( get_transient( 'perfdbc_ticket_auto_drafts' ) );
	}

	/**
	 * The orphans and a made-up kind cannot be run.
	 *
	 * @dataProvider bad_kinds
	 * @param string $kind Kind.
	 */
	public function test_run_rejects_other_kinds( string $kind ) {
		$response = $this->call( 'POST', 'run', array( 'kind' => $kind ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
	}

	public function test_count_then_run_orphaned_meta_deletes_the_counted_rows() {
		$ids  = array(
			'post'    => $this->orphan( 'post' ),
			'comment' => $this->orphan( 'comment' ),
			'term'    => $this->orphan( 'term' ),
		);
		$live = self::factory()->post->create();
		add_post_meta( $live, 'kept', 'v' );

		$count = $this->call( 'POST', 'count', array( 'kind' => 'orphaned_meta' ) );
		$this->assertSame( 200, $count->get_status() );
		$this->assertSame( 3, $count->get_data()['number'] );
		$run = $this->call( 'POST', 'run', array( 'kind' => 'orphaned_meta' ) );
		$this->assertSame( 202, $run->get_status() );
		$this->step_to_end( 'orphaned_meta' );

		foreach ( $ids as $type => $meta_id ) {
			$this->assertFalse( $this->meta_exists( $type, $meta_id ), "{$type} meta {$meta_id} remains." );
		}
		$this->assertSame( 'v', get_post_meta( $live, 'kept', true ) );
		$this->assertSame( 'done', $this->runs()[0]['data']['result'] );
		$this->assertSame( 3, $this->runs()[0]['data']['removed'] );
	}

	/**
	 * An id whose type is not post, comment or term is a failure, never a delete.
	 *
	 * @dataProvider bad_meta_ids
	 * @param string $id Id as the kind would give it.
	 */
	public function test_a_meta_id_of_another_type_fails_and_deletes_nothing( string $id ) {
		$user_meta = add_user_meta( $this->admin, 'kept', 'v' );
		$post_meta = $this->orphan( 'post' );
		$id        = str_replace( array( '{user}', '{post}' ), array( (string) $user_meta, (string) $post_meta ), $id );

		$delete = new \ReflectionMethod( \Performant\DatabaseCleanup\Run\Cleaner::class, 'delete' );
		$delete->setAccessible( true );
		$problem = $delete->invoke( null, Ticket::kind( 'orphaned_meta' ), $id );

		$this->assertIsString( $problem );
		$this->assertSame( 'v', get_user_meta( $this->admin, 'kept', true ) );
		$this->assertTrue( $this->meta_exists( 'post', $post_meta ) );
	}

	public function bad_meta_ids(): array {
		return array(
			'user'    => array( 'user:{user}' ),
			'site'    => array( 'site:{post}' ),
			'no type' => array( '{post}' ),
			'empty'   => array( 'post:' ),
			'not int' => array( 'post:{post}x' ),
		);
	}

	public function bad_kinds(): array {
		return array(
			'orphans'    => array( 'orphans' ),
			'everything' => array( 'everything' ),
		);
	}

	public function test_cancel_sets_the_stop_flag_only_when_running() {
		$idle = $this->call( 'POST', 'cancel', array( 'kind' => 'auto_drafts' ) );
		$this->assertSame( 409, $idle->get_status() );
		$this->assertSame( 'perfdbc_not_running', $idle->get_data()['code'] );

		Ticket::create( 'auto_drafts', $this->admin );
		$this->call( 'POST', 'run', array( 'kind' => 'auto_drafts' ) );
		$response = $this->call( 'POST', 'cancel', array( 'kind' => 'auto_drafts' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['stopping'] );
		$this->assertTrue( Jobs::stop_requested( 'clean_auto_drafts' ) );
	}

	public function test_status_after_a_finished_run_holds_counts_only() {
		Ticket::create( 'auto_drafts', $this->admin );
		$this->call( 'POST', 'run', array( 'kind' => 'auto_drafts' ) );
		$this->step_to_end( 'auto_drafts' );

		$data = $this->call( 'GET', 'status' )->get_data();

		$this->assertSame( array_keys( Ticket::kinds() ), array_keys( $data['runs'] ) );
		$this->assertFalse( $data['runs']['auto_drafts']['running'] );
		$this->assertCount( 1, $data['log'] );
		$this->assertSame( 2, $data['log'][0]['removed'] );
		$this->assertSame( 'done', $data['log'][0]['result'] );
		$this->assertSame( array( 'time', 'date', 'kind', 'removed', 'result' ), array_keys( $data['log'][0] ) );
		$this->assertSame(
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $data['log'][0]['time'] ) ),
			$data['log'][0]['date']
		);
	}
}
