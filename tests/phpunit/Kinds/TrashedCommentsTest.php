<?php
/**
 * Kind (f): comments in the trash longer than EMPTY_TRASH_DAYS (SPEC §8 F3, §12 KindsTest).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Row counts are read directly; table names come from $wpdb.

namespace Performant\DatabaseCleanup\Tests\Kinds;

use Performant\DatabaseCleanup\Kinds\Kind;
use Performant\DatabaseCleanup\Kinds\TrashedComments;
use WP_UnitTestCase;

/**
 * Covers TrashedComments::count(), examples() and ids().
 */
class TrashedCommentsTest extends WP_UnitTestCase {

	/**
	 * A comment in the trash for $days_ago days.
	 *
	 * @param int    $days_ago  Days since it was trashed.
	 * @param string $type      comment_type.
	 * @param bool   $with_meta Whether it has _wp_trash_meta_time.
	 * @return int
	 */
	private function trashed( int $days_ago, string $type = 'comment', bool $with_meta = true ): int {
		$post = self::factory()->post->create( array( 'post_title' => 'Trashed on' ) );
		$id   = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post,
				'comment_approved' => 'trash',
				'comment_type'     => $type,
				'comment_content'  => 'Old',
			)
		);
		if ( $with_meta ) {
			add_comment_meta( $id, '_wp_trash_meta_time', time() - $days_ago * DAY_IN_SECONDS );
		}
		return $id;
	}

	public function test_counts_comments_trashed_longer_than_empty_trash_days() {
		$this->assertFalse( defined( 'EMPTY_TRASH_DAYS' ) && 30 !== EMPTY_TRASH_DAYS, 'The test expects the 30-day window.' );
		$this->trashed( 10 );
		$old = $this->trashed( 31 );
		$this->trashed( 40, 'order_note' );
		$this->trashed( 40, 'comment', false );

		$kind  = new TrashedComments();
		$count = $kind->count( time() );

		$this->assertSame( 1, $count['number'] );
		$this->assertSame( strlen( 'Old' ), $count['bytes'] );
		$this->assertSame( array( $old ), $kind->ids( time(), 500 ) );
		$examples = $kind->examples( time() );
		$this->assertCount( 1, $examples );
		$this->assertSame( 'Trashed on', $examples[0]['title'] );
		$this->assertSame( 'comment', $examples[0]['type'] );
	}

	public function test_count_query_is_capped() {
		$this->trashed( 31 );
		$this->trashed( 32 );

		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $capture );
		( new TrashedComments() )->count( time() );
		remove_filter( 'query', $capture );

		$this->assertCount( 1, $queries );
		$this->assertStringContainsString( 'LIMIT ' . Kind::CAP, $queries[0] );
		$this->assertSame( 1, ( new TrashedComments() )->count( time(), 1 )['number'] );
	}

	public function test_reading_changes_no_table() {
		$this->trashed( 31 );
		$before = $this->row_counts();

		$kind = new TrashedComments();
		$kind->count( time() );
		$kind->examples( time() );
		$kind->ids( time(), 500 );

		$this->assertSame( $before, $this->row_counts() );
	}

	public function test_identity() {
		$kind = new TrashedComments();
		$this->assertSame( 'trashed_comments', $kind->key() );
		$this->assertSame( 'comment', $kind->object_type() );
		$this->assertSame( 'Comments in the trash', $kind->label() );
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
}
