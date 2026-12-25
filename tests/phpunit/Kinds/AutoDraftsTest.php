<?php
/**
 * Kind (b): auto-drafts older than 7 days (SPEC §8 F3, §12 KindsTest).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Kinds;

use Performant\DatabaseCleanup\Kinds\AutoDrafts;
use Performant\DatabaseCleanup\Kinds\Posts;
use WP_UnitTestCase;

/**
 * Covers AutoDrafts::count(), examples() and ids().
 */
class AutoDraftsTest extends WP_UnitTestCase {

	/**
	 * An auto-draft $days_ago days old.
	 *
	 * @param int    $days_ago Age in days.
	 * @param string $type     Post type.
	 * @return int
	 */
	private function auto_draft( int $days_ago, string $type = 'post' ): int {
		$date = Posts::site_time( time() - $days_ago * DAY_IN_SECONDS );
		return self::factory()->post->create(
			array(
				'post_status' => 'auto-draft',
				'post_type'   => $type,
				'post_title'  => '',
				'post_date'   => $date,
			)
		);
	}

	public function test_counts_only_auto_drafts_older_than_7_days() {
		$this->auto_draft( 6 );
		$old = $this->auto_draft( 8 );

		$kind = new AutoDrafts();

		$this->assertSame( 1, $kind->count( time() )['number'] );
		$this->assertSame( array( $old ), $kind->ids( time(), 500 ) );
		$examples = $kind->examples( time() );
		$this->assertCount( 1, $examples );
		$this->assertSame( '(no title)', $examples[0]['title'] );
		$this->assertSame( 'Post', $examples[0]['type'] );
	}

	public function test_shop_order_auto_draft_is_not_counted() {
		$this->auto_draft( 8, 'shop_order' );
		$this->auto_draft( 8, 'shop_order_refund' );

		$this->assertSame( 0, ( new AutoDrafts() )->count( time() )['number'] );
	}

	public function test_ids_are_in_ascending_order() {
		$ids = array( $this->auto_draft( 20 ), $this->auto_draft( 9 ), $this->auto_draft( 30, 'page' ) );
		sort( $ids );

		$this->assertSame( $ids, ( new AutoDrafts() )->ids( time(), 500 ) );
		$this->assertSame( array_slice( $ids, 0, 2 ), ( new AutoDrafts() )->ids( time(), 2 ) );
	}

	public function test_identity() {
		$kind = new AutoDrafts();
		$this->assertSame( 'auto_drafts', $kind->key() );
		$this->assertSame( 'post', $kind->object_type() );
		$this->assertSame( 'Old auto-drafts', $kind->label() );
	}
}
