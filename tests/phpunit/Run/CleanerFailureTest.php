<?php
/**
 * A failing deletion ends the run with a plain log entry (SPEC §8 F4).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Run;

use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Kinds\Posts;
use RuntimeException;

/**
 * Covers Cleaner failure handling.
 */
class CleanerFailureTest extends RunTestCase {

	public function test_a_throwing_hook_ends_the_run_as_failed() {
		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = self::factory()->post->create(
				array(
					'post_status' => 'auto-draft',
					'post_title'  => 'Secret title',
					'post_date'   => Posts::site_time( time() - 10 * DAY_IN_SECONDS ),
				)
			);
		}
		$this->count_and_start( 'auto_drafts' );
		add_action(
			'before_delete_post',
			static function ( $id ) use ( $ids ) {
				if ( $id === $ids[2] ) {
					throw new RuntimeException( 'Secret title blew up' );
				}
			}
		);

		$this->step_to_end( 'auto_drafts' );

		$this->assertSame( 'failed', $this->runs()[0]['data']['result'] );
		$this->assertSame( 2, $this->runs()[0]['data']['removed'] );
		$failures = array_values( array_filter( Events::recent( 50 ), static fn( $e ) => 'failure' === $e['kind'] ) );
		$this->assertCount( 1, $failures );
		$this->assertStringContainsString( 'did not delete post', $failures[0]['message'] );
		$this->assertStringContainsString( 'Deactivate other plugins', $failures[0]['message'] );
		$this->assertStringNotContainsString( 'Secret', wp_json_encode( Events::recent( 50 ) ) );
		$this->assertFalse( wp_next_scheduled( 'perfdbc_job_clean_auto_drafts' ) );
	}

	public function test_a_revision_whose_parent_is_in_the_trash_is_deleted() {
		$parent = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$old    = Posts::site_time( time() - 100 * DAY_IN_SECONDS );
		$revs   = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$revs[] = self::factory()->post->create(
				array(
					'post_type'   => 'revision',
					'post_status' => 'inherit',
					'post_parent' => $parent,
					'post_date'   => $old,
				)
			);
		}
		wp_trash_post( $parent );

		// Trashing the parent saves one newer revision, so 8 exist and 3 are beyond the newest 5.
		$this->assertGreaterThan( 0, $this->count_and_start( 'revisions' ) );
		$this->step_to_end( 'revisions' );

		$this->assertNull( get_post( $revs[0] ) );
		$this->assertSame( 'done', $this->runs()[0]['data']['result'] );
	}
}
