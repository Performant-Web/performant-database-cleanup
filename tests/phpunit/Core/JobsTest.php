<?php
/**
 * The job runner (CORE C5).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Core;

use Performant\DatabaseCleanup\Core\Jobs;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Covers Jobs.
 */
class JobsTest extends WP_UnitTestCase {

	/**
	 * Calls seen by the callback.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $calls = array();

	/**
	 * Use WP-Cron and start clean.
	 */
	public function set_up(): void {
		parent::set_up();
		Jobs::use_runner( 'wp-cron' );
		delete_option( Jobs::OPTION );
		$this->calls = array();
	}

	/**
	 * Back to automatic runner choice.
	 */
	public function tear_down(): void {
		Jobs::unschedule_all();
		Jobs::use_runner( null );
		parent::tear_down();
	}

	/**
	 * Register a job that wants `$more` more steps after the first.
	 *
	 * @param int $true_times How many calls return true.
	 */
	private function register( int $true_times ): void {
		Jobs::register(
			'demo',
			array(
				'callback' => function ( array $args, float $deadline ) use ( &$true_times ): bool {
					$this->calls[] = array( $args, $deadline );
					return $true_times-- > 0;
				},
			)
		);
	}

	/**
	 * Fire the pending step as WP-Cron does: remove the event, then run the hook.
	 */
	private function fire(): void {
		wp_clear_scheduled_hook( 'perfdbc_job_demo' );
		do_action( 'perfdbc_job_demo' );
	}

	/**
	 * Pending events for the demo job.
	 */
	private function pending(): int {
		$n = 0;
		foreach ( (array) _get_cron_array() as $events ) {
			$n += isset( $events['perfdbc_job_demo'] ) ? count( $events['perfdbc_job_demo'] ) : 0;
		}
		return $n;
	}

	/**
	 * More work reschedules one step; the last step leaves none.
	 */
	public function test_more_work_schedules_next_step(): void {
		$this->register( 2 );
		$this->assertTrue( Jobs::start( 'demo' ) );
		$this->fire();
		$this->assertSame( 1, $this->pending() );
		$this->fire();
		$this->assertSame( 1, $this->pending() );
		$this->fire();
		$this->assertSame( 0, $this->pending() );
		$this->assertCount( 3, $this->calls );
	}

	/**
	 * A second start is refused; the callback gets args and a deadline.
	 */
	public function test_start_twice_and_args_and_deadline(): void {
		$this->register( 0 );
		$this->assertTrue( Jobs::start( 'demo', array( 'kind' => 'revisions' ) ) );
		$this->assertFalse( Jobs::start( 'demo' ) );
		$this->assertSame( 1, $this->pending() );
		$this->fire();
		$this->assertSame( array( 'kind' => 'revisions' ), $this->calls[0][0] );
		$this->assertEqualsWithDelta( microtime( true ) + 20, $this->calls[0][1], 1.0 );
	}

	/**
	 * Stop flag, progress and unschedule_all.
	 */
	public function test_stop_progress_unschedule(): void {
		$this->register( 0 );
		Jobs::start( 'demo' );
		Jobs::request_stop( 'demo' );
		$this->assertTrue( Jobs::stop_requested( 'demo' ) );
		Jobs::set_progress( 'demo', 5, 10 );
		$this->assertSame(
			array(
				'done'  => 5,
				'total' => 10,
			),
			Jobs::status( 'demo' )['progress']
		);
		Jobs::unschedule_all();
		$this->assertSame( 0, $this->pending() );
		Jobs::start( 'demo' );
		$this->assertFalse( Jobs::stop_requested( 'demo' ) );
	}

	/**
	 * A fresh lock skips the callback; an old one is replaced; the lock is gone after a step.
	 */
	public function test_lock(): void {
		$this->register( 0 );
		add_option( 'perfdbc_joblock_demo', time(), '', false );
		$this->fire();
		$this->assertCount( 0, $this->calls );
		update_option( 'perfdbc_joblock_demo', time() - 81, false );
		$this->fire();
		$this->assertCount( 1, $this->calls );
		$this->assertFalse( get_option( 'perfdbc_joblock_demo' ) );
	}

	/**
	 * A throwing callback records the error, drops the lock and schedules nothing.
	 */
	public function test_throwing_callback(): void {
		Jobs::register(
			'demo',
			array(
				'callback' => static function (): bool {
					throw new RuntimeException( 'boom' );
				},
			)
		);
		Jobs::start( 'demo' );
		$this->fire();
		$this->assertSame( 'boom', Jobs::status( 'demo' )['last_error']['text'] );
		$this->assertSame( 0, $this->pending() );
		$this->assertFalse( get_option( 'perfdbc_joblock_demo' ) );
	}

	/**
	 * Action Scheduler: one pending action in our group.
	 */
	public function test_action_scheduler(): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! did_action( 'action_scheduler_init' ) ) {
			$this->markTestSkipped( 'Action Scheduler (WooCommerce) is not loaded.' );
		}
		Jobs::use_runner( 'action-scheduler' );
		$this->register( 0 );
		$count = static fn(): int => count(
			as_get_scheduled_actions(
				array(
					'group'  => 'perfdbc',
					'status' => 'pending',
				),
				'ids'
			)
		);
		$this->assertTrue( Jobs::start( 'demo' ) );
		$this->assertSame( 1, $count() );
		$this->assertFalse( Jobs::start( 'demo' ) );
		$this->assertSame( 1, $count() );
		Jobs::unschedule_all();
		$this->assertSame( 0, $count() );
	}

	/**
	 * Start without scheduling: pending, marked as network driven, nothing on either runner.
	 */
	public function test_start_without_schedule_schedules_nothing(): void {
		$this->register( 0 );
		$this->assertTrue( Jobs::start( 'demo', array(), false ) );
		$this->assertSame( 0, $this->pending() );
		$this->assertTrue( Jobs::status( 'demo' )['running'] );
		$this->assertFalse( Jobs::start( 'demo', array(), false ) );
		$this->assertFalse( Jobs::start( 'demo' ) );
	}

	/**
	 * A step runs one step, schedules none, and says whether more remains.
	 */
	public function test_step_runs_one_step_and_schedules_none(): void {
		$this->register( 1 );
		Jobs::start( 'demo', array(), false );
		$this->assertTrue( Jobs::step( 'demo' ) );
		$this->assertSame( 0, $this->pending() );
		$this->assertTrue( Jobs::status( 'demo' )['running'] );
		$this->assertFalse( Jobs::step( 'demo' ) );
		$this->assertFalse( Jobs::status( 'demo' )['running'] );
		$this->assertCount( 2, $this->calls );
	}

	/**
	 * A step returns null while another step holds the lock.
	 */
	public function test_step_returns_null_while_the_lock_is_held(): void {
		$this->register( 0 );
		Jobs::start( 'demo', array(), false );
		add_option( Jobs::LOCK . 'demo', time(), '', false );
		$this->assertNull( Jobs::step( 'demo' ) );
		$this->assertCount( 0, $this->calls );
	}
}
