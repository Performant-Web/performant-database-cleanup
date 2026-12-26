<?php
/**
 * A run on the large fixture: batch limits, the time per step and the memory guard (SPEC §10).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\LargeData;

use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Run\Cleaner;
use Performant\DatabaseCleanup\Tests\Fixtures\LargeData;
use Performant\DatabaseCleanup\Tests\Run\RunTestCase;

/**
 * Runs of 1,500 revisions out of the fixture.
 *
 * @group large-data
 */
class LargeRunTest extends RunTestCase {

	use LargeData;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		self::remember_rows();
	}

	public static function tear_down_after_class(): void {
		parent::tear_down_after_class();
		self::assert_nothing_left();
	}

	/**
	 * Build the revisions.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->build_revisions();
	}

	/**
	 * Remove what the fixture wrote.
	 */
	public function tear_down(): void {
		$this->remove_large_data();
		parent::tear_down();
	}

	/**
	 * Revisions in the table.
	 */
	private function revisions_left(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Start a run from a ticket of 1,500 revisions.
	 */
	private function start_1500(): void {
		$this->assertTrue(
			Cleaner::start(
				array(
					'kind'   => 'revisions',
					'number' => 1500,
					'cutoff' => time(),
					'user'   => 1,
				)
			)
		);
	}

	public function test_a_run_of_1500_removes_1500_in_steps_of_at_most_500_each_within_20_seconds() {
		$total = $this->revisions_left();
		$this->start_1500();

		$steps = 0;
		$last  = $total;
		while ( $steps < 10 ) {
			$start = microtime( true );
			if ( ! $this->step( 'revisions' ) ) {
				break;
			}
			$seconds = microtime( true ) - $start;
			++$steps;
			$this->record_time( "revisions step $steps", $seconds );
			$this->assertLessThanOrEqual( 20.0, $seconds );

			$now = $this->revisions_left();
			$this->assertLessThanOrEqual( Cleaner::MAX_BATCH, $last - $now );
			$last = $now;
		}

		$this->assertSame( 3, $steps );
		$this->assertSame( $total - 1500, $this->revisions_left() );
		$this->assertSame( 1500, $this->runs()[0]['data']['removed'] );
		$this->assertSame( 'done', $this->runs()[0]['data']['result'] );
	}

	public function test_high_memory_stops_a_step_after_its_current_id_and_the_next_step_resumes() {
		$total = $this->revisions_left();
		$this->start_1500();

		Cleaner::use_memory_reader( static fn() => 0.85 );
		$this->step( 'revisions' );
		$this->assertSame( $total - 1, $this->revisions_left() );
		$this->assertNotFalse( wp_next_scheduled( Jobs::HOOK . 'clean_revisions' ) );

		Cleaner::use_memory_reader( static fn() => 0 );
		$this->step_to_end( 'revisions' );
		$this->assertSame( $total - 1500, $this->revisions_left() );
		$this->assertSame( 1500, $this->runs()[0]['data']['removed'] );
	}
}
