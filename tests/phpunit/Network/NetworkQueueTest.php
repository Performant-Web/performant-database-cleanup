<?php
/**
 * The network queue: one site at a time (SPEC §8 F8, §12).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Network;

use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Lifecycle;
use Performant\DatabaseCleanup\Network\Sites;
use Performant\DatabaseCleanup\Tests\Run\RunTestCase;

/**
 * Drives the queue by running its scheduled steps.
 */
class NetworkQueueTest extends RunTestCase {

	/**
	 * Sites 2, 3 and 4 of the test (ids, not positions).
	 *
	 * @var int[]
	 */
	private array $sites = array();
	/**
	 * A super administrator.
	 *
	 * @var int
	 */
	private int $super = 0;
	/**
	 * Sites under test.
	 *
	 * @var Sites
	 */
	private Sites $queue;

	public function set_up(): void {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; the multisite PHPUnit run covers it.' );
		}
		Sites::hook();
		$this->queue = new Sites();
		$this->super = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $this->super );
		foreach ( array( 'a', 'b', 'c' ) as $i => $unused ) {
			$this->sites[ $i ] = self::factory()->blog->create();
			switch_to_blog( $this->sites[ $i ] );
			$this->auto_drafts( 4 );
			restore_current_blog();
		}
	}

	public function tear_down(): void {
		wp_clear_scheduled_hook( Jobs::HOOK . Sites::QUEUE );
		parent::tear_down();
	}

	private function pairs(): array {
		return array_map(
			fn( int $site ): array => array(
				'site' => $site,
				'kind' => 'auto_drafts',
			),
			$this->sites
		);
	}

	private function count_on( int $site ): void {
		$this->assertIsArray( $this->queue->count( $site, 'auto_drafts', $this->super ) );
	}

	private function drafts( int $site ): int {
		switch_to_blog( $site );
		$ids = get_posts(
			array(
				'post_status' => 'auto-draft',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		$n   = count( $ids );
		restore_current_blog();
		return $n;
	}

	private function log_lines( int $site ): int {
		switch_to_blog( $site );
		$n = count( (array) get_option( Events::OPTION, array() ) );
		restore_current_blog();
		return $n;
	}

	/**
	 * Run the queue's next scheduled step.
	 */
	private function queue_step(): bool {
		$hook = Jobs::HOOK . Sites::QUEUE;
		if ( false === wp_next_scheduled( $hook ) ) {
			return false;
		}
		wp_clear_scheduled_hook( $hook );
		do_action( $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Our own hook.
		return true;
	}

	public function test_sites_run_one_at_a_time_each_to_its_own_number(): void {
		list( $a, $b, $c ) = $this->sites;
		$this->count_on( $a );
		$this->count_on( $c );
		$logs = array(
			$a => $this->log_lines( $a ),
			$b => $this->log_lines( $b ),
			$c => $this->log_lines( $c ),
		);
		$main = $this->log_lines( get_main_site_id() );

		$result = $this->queue->queue( $this->pairs(), $this->super );
		$this->assertSame( array( $a, $c ), array_column( $result['started'], 'site' ) );
		$this->assertSame( $b, $result['skipped'][0]['site'] );
		$this->assertSame( 'Count first', $result['skipped'][0]['reason'] );
		$this->assertSame( 4, $this->drafts( $a ) );

		// A step runs one site; with one-row batches and a past deadline it does one batch.
		add_filter( 'perfdbc_batch_size', static fn() => 2 );
		$this->assertTrue( $this->queue_step_with_deadline_passed() );
		$this->assertSame( 4, $this->drafts( $c ), 'Site 4 has not begun.' );
		$this->assertLessThan( 4, $this->drafts( $a ) );

		$guard = 0;
		while ( $guard++ < 20 && $this->queue_step() ) {
			$status = $this->queue->queue_status();
			if ( 'running' === $status['state'] && $status['current']['site'] === $c ) {
				$this->assertSame( 0, $this->drafts( $a ), 'Site 2 ended before site 4 began.' );
			}
		}
		$this->assertSame( 0, $this->drafts( $a ) );
		$this->assertSame( 0, $this->drafts( $c ) );
		$this->assertSame( $logs[ $a ] + 1, $this->log_lines( $a ) );
		$this->assertSame( $logs[ $c ] + 1, $this->log_lines( $c ) );
		$this->assertSame( $logs[ $b ], $this->log_lines( $b ) );
		$this->assertSame( $main, $this->log_lines( get_main_site_id() ) );

		$status = $this->queue->queue_status();
		$this->assertSame( 'idle', $status['state'] );
		$this->assertSame( array( 'done', 'done' ), array_column( $status['done'], 'result' ) );
		$this->assertSame( 'Count first', $status['skipped'][0]['reason'] );
	}

	/**
	 * Run the queue step with a deadline already passed, so it does one batch.
	 */
	private function queue_step_with_deadline_passed(): bool {
		$hook = Jobs::HOOK . Sites::QUEUE;
		wp_clear_scheduled_hook( $hook );
		$more = $this->queue->queue_step( (array) Jobs::status( Sites::QUEUE )['args'], microtime( true ) - 1 );
		wp_schedule_single_event( time(), $hook );
		return $more;
	}

	public function test_a_failed_site_is_marked_failed_and_the_next_still_runs(): void {
		list( $a, , $c ) = $this->sites;
		$this->count_on( $a );
		$this->count_on( $c );
		$this->queue->queue( $this->pairs(), $this->super );

		$thrower = function () use ( $a ): void {
			if ( get_current_blog_id() === $a ) {
				throw new \RuntimeException( 'boom' );
			}
		};
		add_action( 'before_delete_post', $thrower );
		$guard = 0;
		while ( $guard++ < 20 && $this->queue_step() ) {
			continue;
		}
		remove_action( 'before_delete_post', $thrower );

		$done = $this->queue->queue_status()['done'];
		$this->assertSame( 'failed', $done[0]['result'] );
		$this->assertNotSame( '', $done[0]['cause'] );
		$this->assertSame( 'done', $done[1]['result'] );
		$this->assertSame( 0, $this->drafts( $c ) );
		$this->assertSame( 4, $this->drafts( $a ) );
	}

	public function test_cancel_stops_the_head_and_releases_the_rest(): void {
		list( $a, , $c ) = $this->sites;
		$this->count_on( $a );
		$this->count_on( $c );
		$this->queue->queue( $this->pairs(), $this->super );

		add_filter( 'perfdbc_batch_size', static fn() => 2 );
		$this->queue_step_with_deadline_passed();
		$after_first = $this->drafts( $a );
		$this->assertTrue( $this->queue->cancel() );
		$guard = 0;
		while ( $guard++ < 20 && $this->queue_step() ) {
			continue;
		}

		$this->assertSame( $after_first, $this->drafts( $a ), 'Site 2 stopped after its current batch.' );
		$this->assertSame( 4, $this->drafts( $c ) );
		$status = $this->queue->queue_status();
		$this->assertSame( 'cancelled', $status['done'][0]['result'] );
		$reasons = array_column( $status['skipped'], 'reason', 'site' );
		$this->assertSame( 'not run (cancelled)', $reasons[ $c ] );
		switch_to_blog( $c );
		$this->assertFalse( Jobs::status( 'clean_auto_drafts' )['running'] );
		restore_current_blog();
	}

	public function test_a_second_queue_is_refused_while_one_runs(): void {
		$this->count_on( $this->sites[0] );
		$this->queue->queue( $this->pairs(), $this->super );
		$this->count_on( $this->sites[1] );
		$again = $this->queue->queue( $this->pairs(), $this->super );
		$this->assertWPError( $again );
		$this->assertSame( 'perfdbc_queue_running', $again->get_error_code() );
		$this->assertSame( 409, $again->get_error_data()['status'] );
	}

	public function test_network_deactivation_leaves_no_step_scheduled(): void {
		$this->count_on( $this->sites[0] );
		$this->queue->queue( $this->pairs(), $this->super );
		$this->assertNotFalse( wp_next_scheduled( Jobs::HOOK . Sites::QUEUE ) );
		Lifecycle::deactivate( true );
		$this->assertFalse( wp_next_scheduled( Jobs::HOOK . Sites::QUEUE ) );
		$this->assertSame( 'idle', $this->queue->queue_status()['state'] );
	}
}
