<?php
/**
 * Kind (e): spam comments (SPEC §8 F3, §12 KindsTest).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Row counts are read directly; table names come from $wpdb.

namespace Performant\DatabaseCleanup\Tests\Kinds;

use Performant\DatabaseCleanup\Kinds\Kind;
use Performant\DatabaseCleanup\Kinds\SpamComments;
use WP_UnitTestCase;

/**
 * Covers SpamComments::count(), examples() and ids().
 */
class SpamCommentsTest extends WP_UnitTestCase {

	/**
	 * A comment on $post_id.
	 *
	 * @param int    $post_id  Post id.
	 * @param string $approved comment_approved value.
	 * @param string $type     comment_type.
	 * @param string $date     comment_date.
	 * @return int
	 */
	private function comment( int $post_id, string $approved, string $type = 'comment', string $date = '2026-01-01 10:00:00' ): int {
		return self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_approved'     => $approved,
				'comment_type'         => $type,
				'comment_date'         => $date,
				'comment_content'      => 'Buy now',
				'comment_author'       => 'Jane Secret',
				'comment_author_email' => 'jane@example.com',
				'comment_author_IP'    => '192.0.2.7',
			)
		);
	}

	public function test_counts_spam_but_not_approved_or_order_notes() {
		$post = self::factory()->post->create( array( 'post_title' => 'Hello spam' ) );
		$ids  = array();
		for ( $i = 1; $i <= 4; $i++ ) {
			$ids[] = $this->comment( $post, 'spam', 'comment', "2026-01-0$i 10:00:00" );
		}
		$this->comment( $post, '1' );
		$this->comment( $post, '1' );
		$this->comment( $post, 'spam', 'order_note' );

		$kind  = new SpamComments();
		$count = $kind->count( time() );

		$this->assertSame( 4, $count['number'] );
		$this->assertSame( 4 * strlen( 'Buy now' ), $count['bytes'] );
		$this->assertSame( $ids, $kind->ids( time(), 500 ) );

		$examples = $kind->examples( time() );
		$this->assertCount( 4, $examples );
		$this->assertSame(
			array(
				'title' => 'Hello spam',
				'date'  => '2026-01-01 10:00:00',
				'type'  => 'comment',
			),
			$examples[0]
		);
		$encoded = (string) wp_json_encode( $examples );
		$this->assertStringNotContainsString( 'Jane', $encoded );
		$this->assertStringNotContainsString( 'jane@example.com', $encoded );
		$this->assertStringNotContainsString( '192.0.2.7', $encoded );
	}

	public function test_missing_post_and_empty_type_in_examples() {
		$id = $this->comment( 999999, 'spam' );
		global $wpdb;
		$wpdb->update( $wpdb->comments, array( 'comment_type' => '' ), array( 'comment_ID' => $id ) );

		$examples = ( new SpamComments() )->examples( time() );

		$this->assertSame( '(no title)', $examples[0]['title'] );
		$this->assertSame( 'comment', $examples[0]['type'] );
	}

	public function test_count_query_is_capped() {
		$post = self::factory()->post->create();
		$this->comment( $post, 'spam' );
		$this->comment( $post, 'spam' );

		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $capture );
		( new SpamComments() )->count( time() );
		remove_filter( 'query', $capture );

		$this->assertCount( 1, $queries );
		$this->assertStringContainsString( 'LIMIT ' . Kind::CAP, $queries[0] );
		$this->assertSame( 1, ( new SpamComments() )->count( time(), 1 )['number'] );
	}

	public function test_reading_changes_no_table() {
		$post = self::factory()->post->create();
		$this->comment( $post, 'spam' );
		$before = $this->row_counts();

		$kind = new SpamComments();
		$kind->count( time() );
		$kind->examples( time() );
		$kind->ids( time(), 500 );

		$this->assertSame( $before, $this->row_counts() );
	}

	public function test_no_spam_counts_zero() {
		$this->assertSame(
			array(
				'number' => 0,
				'bytes'  => 0,
			),
			( new SpamComments() )->count( time() )
		);
		$this->assertSame( array(), ( new SpamComments() )->examples( time() ) );
	}

	public function test_identity() {
		$kind = new SpamComments();
		$this->assertSame( 'spam_comments', $kind->key() );
		$this->assertSame( 'comment', $kind->object_type() );
		$this->assertSame( 'Spam comments', $kind->label() );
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
