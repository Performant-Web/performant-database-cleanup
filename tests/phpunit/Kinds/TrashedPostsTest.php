<?php
/**
 * Kind (c): posts in the trash longer than EMPTY_TRASH_DAYS (SPEC §8 F3, §12 KindsTest).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Counting rows of every core table, for the no-write check; table names come from $wpdb.

namespace Performant\DatabaseCleanup\Tests\Kinds;

use Performant\DatabaseCleanup\Kinds\Kind;
use Performant\DatabaseCleanup\Kinds\TrashedPosts;
use WP_UnitTestCase;

/**
 * Covers TrashedPosts::count(), examples(), ids() and the post types it reads.
 */
class TrashedPostsTest extends WP_UnitTestCase {

	public function tear_down() {
		unregister_post_type( 'perfdbc_shown' );
		unregister_post_type( 'perfdbc_hidden' );
		parent::tear_down();
	}

	/**
	 * A post of $type in the trash for $days_ago days.
	 *
	 * @param int    $days_ago  Days since it was trashed.
	 * @param string $type      Post type.
	 * @param bool   $with_meta Whether it has _wp_trash_meta_time.
	 * @return int
	 */
	private function trashed( int $days_ago, string $type = 'post', bool $with_meta = true ): int {
		$id = self::factory()->post->create(
			array(
				'post_status' => 'trash',
				'post_type'   => $type,
			)
		);
		if ( $with_meta ) {
			update_post_meta( $id, '_wp_trash_meta_time', time() - $days_ago * DAY_IN_SECONDS );
		}
		return $id;
	}

	public function test_counts_posts_trashed_longer_than_empty_trash_days() {
		$this->assertSame( 30, TrashedPosts::days() );
		$this->trashed( 10 );
		$old = $this->trashed( 31 );

		$kind = new TrashedPosts();

		$this->assertSame( 1, $kind->count( time() )['number'] );
		$this->assertSame( array( $old ), $kind->ids( time(), 500 ) );
		$this->assertCount( 1, $kind->examples( time() ) );
	}

	public function test_excluded_types_and_posts_without_trash_time_are_not_counted() {
		register_post_type( 'perfdbc_hidden', array( 'show_ui' => false ) );
		register_post_type( 'perfdbc_shown', array( 'show_ui' => true ) );

		$this->trashed( 40, 'attachment' );
		$this->trashed( 40, 'shop_order' );
		$this->trashed( 40, 'perfdbc_hidden' );
		$this->trashed( 40, 'post', false );
		$shown = $this->trashed( 40, 'perfdbc_shown' );

		$kind = new TrashedPosts();

		$this->assertSame( 1, $kind->count( time() )['number'] );
		$this->assertSame( array( $shown ), $kind->ids( time(), 500 ) );
	}

	public function test_count_query_is_capped() {
		$this->trashed( 40 );
		$this->trashed( 41 );
		$this->trashed( 42 );

		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $capture );
		( new TrashedPosts() )->count( time() );
		remove_filter( 'query', $capture );

		$this->assertCount( 1, $queries );
		$this->assertStringContainsString( 'LIMIT ' . Kind::CAP, $queries[0] );
		$this->assertSame( 2, ( new TrashedPosts() )->count( time(), 2 )['number'] );
	}

	public function test_reading_changes_no_table() {
		global $wpdb;

		$this->trashed( 40 );
		$this->trashed( 41 );
		$before = $this->row_counts();

		$kind = new TrashedPosts();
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
		$kind = new TrashedPosts();
		$this->assertSame( 'trashed_posts', $kind->key() );
		$this->assertSame( 'post', $kind->object_type() );
		$this->assertSame( 'Posts in the trash', $kind->label() );
	}
}
