<?php
/**
 * Kind (b): auto-drafts older than 7 days (SPEC §8 F3, §12 KindsTest).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Counting rows of every core table, for the no-write check; table names come from $wpdb.

namespace Performant\DatabaseCleanup\Tests\Kinds;

use Performant\DatabaseCleanup\Kinds\AutoDrafts;
use Performant\DatabaseCleanup\Kinds\Kind;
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

	public function test_only_auto_draft_of_a_user_is_counted_at_8_days_and_not_at_6() {
		$user  = self::factory()->user->create( array( 'role' => 'author' ) );
		$young = self::factory()->post->create(
			array(
				'post_status' => 'auto-draft',
				'post_author' => $user,
				'post_title'  => '',
				'post_date'   => Posts::site_time( time() - 6 * DAY_IN_SECONDS ),
			)
		);
		$this->assertSame( 0, ( new AutoDrafts() )->count( time() )['number'] );

		$old = self::factory()->post->create(
			array(
				'post_status' => 'auto-draft',
				'post_author' => $user,
				'post_title'  => '',
				'post_date'   => Posts::site_time( time() - 8 * DAY_IN_SECONDS ),
			)
		);

		$this->assertSame( 1, ( new AutoDrafts() )->count( time() )['number'] );
		$this->assertSame( array( $old ), ( new AutoDrafts() )->ids( time(), 500 ) );
		$this->assertNotContains( $young, ( new AutoDrafts() )->ids( time(), 500 ) );
	}

	public function test_count_query_is_capped() {
		$this->auto_draft( 8 );
		$this->auto_draft( 9 );
		$this->auto_draft( 10 );

		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $capture );
		( new AutoDrafts() )->count( time() );
		remove_filter( 'query', $capture );

		$this->assertCount( 1, $queries );
		$this->assertStringContainsString( 'LIMIT ' . Kind::CAP, $queries[0] );
		$this->assertSame( 2, ( new AutoDrafts() )->count( time(), 2 )['number'] );
	}

	public function test_reading_changes_no_table() {
		global $wpdb;

		$this->auto_draft( 8 );
		$this->auto_draft( 9 );
		$before = $this->row_counts();

		$kind = new AutoDrafts();
		$kind->count( time() );
		$kind->examples( time() );
		$kind->ids( time(), 500 );

		$this->assertSame( $before, $this->row_counts() );
		$this->assertNotEmpty( $wpdb->tables( 'all' ) );
	}

	/**
	 * Row count of every WordPress table.
	 *
	 * @return array<string, int>
	 */
	private function row_counts(): array {
		global $wpdb;

		$counts = array();
		foreach ( $wpdb->tables( 'all' ) as $table ) {
			$counts[ $table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}
		return $counts;
	}

	public function test_identity() {
		$kind = new AutoDrafts();
		$this->assertSame( 'auto_drafts', $kind->key() );
		$this->assertSame( 'post', $kind->object_type() );
		$this->assertSame( 'Old auto-drafts', $kind->label() );
	}
}
