<?php
/**
 * A run stops at the counted number (SPEC §8 F4).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Run;

/**
 * Covers Cleaner stopping at the ticket's number.
 */
class CountVersusDeleteTest extends RunTestCase {

	public function test_auto_drafts_stop_at_the_count() {
		$first = $this->auto_drafts( 1200 );
		$this->assertSame( 1200, $this->count_and_start( 'auto_drafts' ) );
		$later = $this->auto_drafts( 100 );

		$this->step_to_end( 'auto_drafts' );

		foreach ( array( $first[0], $first[1199] ) as $id ) {
			$this->assertNull( get_post( $id ) );
		}
		foreach ( $later as $id ) {
			$this->assertNotNull( get_post( $id ) );
		}
		$this->assertSame(
			array(
				'kind'    => 'auto_drafts',
				'removed' => 1200,
				'result'  => 'done',
			),
			$this->runs()[0]['data']
		);
		$this->assertCount( 1, $this->runs() );
	}

	public function test_expired_transients_lose_both_rows_and_live_ones_stay() {
		foreach ( array( 'a', 'b', 'c' ) as $name ) {
			update_option( "_transient_{$name}", 'v', false );
			update_option( "_transient_timeout_{$name}", time() - 100, false );
		}
		foreach ( array( 'x', 'y' ) as $name ) {
			update_option( "_transient_{$name}", 'v', false );
			update_option( "_transient_timeout_{$name}", time() + 1000, false );
		}
		wp_cache_flush();

		$this->assertSame( 3, $this->count_and_start( 'expired_transients' ) );
		$this->step_to_end( 'expired_transients' );

		foreach ( array( 'a', 'b', 'c' ) as $name ) {
			$this->assertFalse( get_option( "_transient_{$name}" ) );
			$this->assertFalse( get_option( "_transient_timeout_{$name}" ) );
		}
		foreach ( array( 'x', 'y' ) as $name ) {
			$this->assertSame( 'v', get_option( "_transient_{$name}" ) );
		}
		$this->assertSame( 3, $this->runs()[0]['data']['removed'] );
	}

	public function test_spam_comments_stop_at_the_count() {
		$post = self::factory()->post->create();
		$spam = array(
			'comment_post_ID'  => $post,
			'comment_approved' => 'spam',
		);
		self::factory()->comment->create_many( 5, $spam );
		$this->assertSame( 5, $this->count_and_start( 'spam_comments' ) );
		$later = self::factory()->comment->create( $spam );

		$this->step_to_end( 'spam_comments' );

		$this->assertNotNull( get_comment( $later ) );
		$this->assertSame( 5, $this->runs()[0]['data']['removed'] );
		$this->assertSame( 'done', $this->runs()[0]['data']['result'] );
	}

	public function test_orphaned_meta_stops_at_the_count_lowest_meta_ids_in_table_order() {
		$rows = array();
		foreach ( array( 'post', 'post', 'post', 'comment', 'comment', 'term', 'term' ) as $type ) {
			$rows[] = array( $type, $this->orphan( $type ) );
		}
		$this->assertSame( 7, $this->count_and_start( 'orphaned_meta' ) );
		foreach ( array( 'post', 'comment', 'term' ) as $type ) {
			$rows[] = array( $type, $this->orphan( $type ) );
		}

		$this->step_to_end( 'orphaned_meta' );

		// Table order (post, comment, term), then lowest meta_id: the run takes the first seven of that order.
		$order = array_flip( array( 'post', 'comment', 'term' ) );
		usort( $rows, static fn( array $a, array $b ): int => array( $order[ $a[0] ], $a[1] ) <=> array( $order[ $b[0] ], $b[1] ) );
		foreach ( $rows as $i => $row ) {
			$this->assertSame( $i >= 7, $this->meta_exists( $row[0], $row[1] ), "Row {$i} ({$row[0]} meta {$row[1]})." );
		}
		$this->assertSame(
			array(
				'kind'    => 'orphaned_meta',
				'removed' => 7,
				'result'  => 'done',
			),
			$this->runs()[0]['data']
		);
	}
}
