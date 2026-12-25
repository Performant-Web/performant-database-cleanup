<?php
/**
 * Batches, the memory guard and cancel (SPEC §10).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Run;

use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Run\Cleaner;

/**
 * Covers Cleaner::batch().
 */
class BatchTest extends RunTestCase {

	/**
	 * Rows left of the created auto-drafts.
	 *
	 * @param int[] $ids Ids.
	 */
	private function left( array $ids ): int {
		return count( array_filter( $ids, static fn( $id ) => null !== get_post( $id ) ) );
	}

	public function test_no_step_deletes_more_than_500() {
		$ids = $this->auto_drafts( 1200 );
		$this->count_and_start( 'auto_drafts' );
		$expected_left = array( 700, 200, 0 );
		foreach ( $expected_left as $left ) {
			$this->assertTrue( $this->step( 'auto_drafts' ) );
			$this->assertSame( $left, $this->left( $ids ) );
		}
	}

	public function test_batch_size_filter_can_only_lower_it() {
		$ids = $this->auto_drafts( 600 );
		$this->count_and_start( 'auto_drafts' );
		add_filter( 'perfdbc_batch_size', static fn() => 1000 );
		$this->step( 'auto_drafts' );
		$this->assertSame( 100, $this->left( $ids ) );

		remove_all_filters( 'perfdbc_batch_size' );
		add_filter( 'perfdbc_batch_size', static fn() => 50 );
		$this->step( 'auto_drafts' );
		$this->assertSame( 50, $this->left( $ids ) );
	}

	public function test_memory_guard_ends_the_step_and_the_next_step_resumes() {
		$ids = $this->auto_drafts( 20 );
		$this->count_and_start( 'auto_drafts' );
		Cleaner::use_memory_reader( static fn() => 0.9 );

		$this->step( 'auto_drafts' );
		$this->assertSame( 19, $this->left( $ids ) );
		$this->assertNotFalse( wp_next_scheduled( Jobs::HOOK . 'clean_auto_drafts' ) );

		Cleaner::use_memory_reader( static fn() => 0 );
		$this->step_to_end( 'auto_drafts' );
		$this->assertSame( 0, $this->left( $ids ) );
		$this->assertSame( 20, $this->runs()[0]['data']['removed'] );
	}

	public function test_stop_flag_cancels_after_the_current_batch() {
		$ids = $this->auto_drafts( 1200 );
		$this->count_and_start( 'auto_drafts' );
		$this->step( 'auto_drafts' );
		Jobs::request_stop( 'clean_auto_drafts' );
		$this->step_to_end( 'auto_drafts' );

		$this->assertSame( 700, $this->left( $ids ) );
		$this->assertSame( 'cancelled', $this->runs()[0]['data']['result'] );
		$this->assertSame( 500, $this->runs()[0]['data']['removed'] );
	}

	public function test_a_run_on_site_2_leaves_site_1_alone() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; the multisite PHPUnit run covers it.' );
		}
		$one  = $this->auto_drafts( 3 );
		$blog = self::factory()->blog->create();
		switch_to_blog( $blog );
		Cleaner::hook();
		$two = $this->auto_drafts( 2 );
		$this->count_and_start( 'auto_drafts' );
		$this->step_to_end( 'auto_drafts' );
		$this->assertSame( 0, $this->left( $two ) );
		restore_current_blog();

		$this->assertSame( 3, $this->left( $one ) );
	}
}
