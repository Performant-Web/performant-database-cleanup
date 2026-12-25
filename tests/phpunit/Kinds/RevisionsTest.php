<?php
/**
 * Kind (a): old revisions, keeping the newest M of each post (SPEC §8 F3, §12 KindsTest).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Fixtures are inserted directly for speed; table names come from $wpdb.

namespace Performant\DatabaseCleanup\Tests\Kinds;

use Performant\DatabaseCleanup\Kinds\Kind;
use Performant\DatabaseCleanup\Kinds\Posts;
use Performant\DatabaseCleanup\Kinds\Revisions;
use WP_UnitTestCase;

/**
 * Covers Revisions::count(), examples(), ids() and from_settings().
 */
class RevisionsTest extends WP_UnitTestCase {

	/**
	 * Time of the count.
	 *
	 * @var int
	 */
	private $now;

	public function set_up() {
		parent::set_up();
		$this->now = time();
		delete_option( 'perfdbc_settings' );
	}

	/**
	 * Insert $n revisions of $post_id, the first $days_ago days old, each next one an hour newer.
	 *
	 * @param int $post_id  Parent post id.
	 * @param int $n        Number of revisions.
	 * @param int $days_ago Age of the oldest, in days.
	 * @return list<int> Ids, oldest first.
	 */
	private function revisions( int $post_id, int $n, int $days_ago ): array {
		global $wpdb;

		$ids = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$date = Posts::site_time( $this->now - $days_ago * DAY_IN_SECONDS + $i * HOUR_IN_SECONDS );
			$wpdb->insert(
				$wpdb->posts,
				array(
					'post_type'             => 'revision',
					'post_status'           => 'inherit',
					'post_parent'           => $post_id,
					'post_title'            => "Revision $i",
					'post_content'          => 'abc',
					'post_excerpt'          => '',
					'post_date'             => $date,
					'post_date_gmt'         => $date,
					'post_modified'         => $date,
					'post_modified_gmt'     => $date,
					'post_name'             => "$post_id-revision-v$i",
					'to_ping'               => '',
					'pinged'                => '',
					'post_content_filtered' => '',
				)
			);
			$ids[] = (int) $wpdb->insert_id;
		}
		return $ids;
	}

	public function test_keeps_newest_five_of_120_old_revisions() {
		$post = self::factory()->post->create();
		$ids  = $this->revisions( $post, 120, 200 );

		$count = ( new Revisions( 30, 5 ) )->count( $this->now );

		$this->assertSame( 115, $count['number'] );
		$this->assertSame( 115 * strlen( 'abc' ) + array_sum( array_map( static fn( $i ) => strlen( "Revision $i" ), range( 0, 114 ) ) ), $count['bytes'] );
		$this->assertSame( array_slice( $ids, 0, 115 ), ( new Revisions( 30, 5 ) )->ids( $this->now, 500 ) );
	}

	public function test_counts_only_revisions_older_than_n_days() {
		$post = self::factory()->post->create();
		$this->revisions( $post, 100, 200 );
		$this->revisions( $post, 10, 10 );

		$this->assertSame( 100, ( new Revisions( 30, 5 ) )->count( $this->now )['number'] );
	}

	public function test_exactly_m_old_revisions_are_all_kept() {
		$post = self::factory()->post->create();
		$this->revisions( $post, 5, 200 );

		$this->assertSame(
			array(
				'number' => 0,
				'bytes'  => 0,
			),
			( new Revisions( 30, 5 ) )->count( $this->now )
		);
		$this->assertSame( array(), ( new Revisions( 30, 5 ) )->examples( $this->now ) );
		$this->assertSame( array(), ( new Revisions( 30, 5 ) )->ids( $this->now, 500 ) );
	}

	public function test_no_revisions_counts_zero() {
		$this->assertSame( 0, ( new Revisions() )->count( $this->now )['number'] );
	}

	public function test_newest_m_counts_all_revisions_not_only_old_ones() {
		$post = self::factory()->post->create();
		$this->revisions( $post, 6, 200 );
		$this->revisions( $post, 5, 10 );

		// The newest 5 are the recent ones, so all 6 old ones are matched.
		$this->assertSame( 6, ( new Revisions( 30, 5 ) )->count( $this->now )['number'] );
	}

	public function test_revision_of_a_trashed_post_is_matched_like_any_other() {
		// Created in the trash, so trashing adds no revision of its own.
		$post = self::factory()->post->create( array( 'post_status' => 'trash' ) );
		$this->revisions( $post, 7, 200 );

		$this->assertSame( 2, ( new Revisions( 30, 5 ) )->count( $this->now )['number'] );
	}

	public function test_ids_never_include_newest_five_even_with_equal_dates() {
		global $wpdb;

		$post = self::factory()->post->create();
		$ids  = $this->revisions( $post, 120, 200 );
		// Same date for the last 10: ties are broken by the higher ID.
		$tied = array_slice( $ids, 110 );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_date = %s WHERE ID IN (" . implode( ',', $tied ) . ')', Posts::site_time( $this->now - 100 * DAY_IN_SECONDS ) ) );

		$matched = ( new Revisions( 30, 5 ) )->ids( $this->now, 500 );

		$this->assertCount( 115, $matched );
		$this->assertSame( array(), array_intersect( $matched, array_slice( $ids, 115 ) ) );
		$sorted = $matched;
		sort( $sorted );
		$this->assertSame( $sorted, $matched );
	}

	public function test_examples_are_five_oldest_first() {
		$post = self::factory()->post->create();
		$this->revisions( $post, 20, 200 );

		$examples = ( new Revisions( 30, 5 ) )->examples( $this->now );

		$this->assertCount( 5, $examples );
		$this->assertSame( 'Revision 0', $examples[0]['title'] );
		$this->assertSame( 'Revision 4', $examples[4]['title'] );
		$this->assertSame( 'Revision', $examples[0]['type'] );
		$this->assertSame( Posts::site_time( $this->now - 200 * DAY_IN_SECONDS ), $examples[0]['date'] );
	}

	public function test_count_query_is_capped() {
		$post = self::factory()->post->create();
		$this->revisions( $post, 120, 200 );

		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $capture );
		( new Revisions( 30, 5 ) )->count( $this->now );
		remove_filter( 'query', $capture );

		$this->assertCount( 1, $queries );
		$this->assertStringContainsString( 'LIMIT ' . Kind::CAP, $queries[0] );
		$this->assertSame( 50, ( new Revisions( 30, 5 ) )->count( $this->now, 50 )['number'] );
	}

	public function test_reading_changes_no_table() {
		global $wpdb;

		$post = self::factory()->post->create();
		$this->revisions( $post, 20, 200 );
		$before = $this->row_counts();

		$kind = new Revisions( 30, 5 );
		$kind->count( $this->now );
		$kind->examples( $this->now );
		$kind->ids( $this->now, 500 );

		$this->assertSame( $before, $this->row_counts() );
		$this->assertNotEmpty( $wpdb->tables( 'all' ) );
	}

	public function test_from_settings_reads_option_and_falls_back() {
		update_option(
			'perfdbc_settings',
			array(
				'revisions_days' => 60,
				'revisions_keep' => 2,
			),
			false
		);
		$this->assertStringContainsString( '60 days', Revisions::from_settings()->describe() );
		$this->assertStringContainsString( 'newest 2', Revisions::from_settings()->describe() );

		update_option(
			'perfdbc_settings',
			array(
				'revisions_days' => 0,
				'revisions_keep' => 500,
			),
			false
		);
		$this->assertSame( 'Revisions older than 30 days, keeping the newest 5 of each post.', Revisions::from_settings()->describe() );
		$this->assertSame( 'revisions', Revisions::from_settings()->key() );
		$this->assertSame( 'post', Revisions::from_settings()->object_type() );
	}

	public function test_large_fixture_counts_correctly() {
		global $wpdb;

		$date = Posts::site_time( $this->now - 200 * DAY_IN_SECONDS );
		for ( $post_id = 1; $post_id <= 1000; $post_id++ ) {
			$rows = array();
			for ( $i = 0; $i < 100; $i++ ) {
				$rows[] = $wpdb->prepare( "('revision', 'inherit', %d, '', '', '', %s, %s, %s, %s, %s, '', '', '')", 900000 + $post_id, $date, $date, $date, $date, "r-$post_id-$i" );
			}
			$wpdb->query(
				"INSERT INTO {$wpdb->posts} ( post_type, post_status, post_parent, post_title, post_content, post_excerpt, post_date, post_date_gmt, post_modified, post_modified_gmt, post_name, to_ping, pinged, post_content_filtered ) VALUES " . implode( ',', $rows )
			);
		}

		$start   = microtime( true );
		$count   = ( new Revisions( 30, 5 ) )->count( $this->now );
		$elapsed = microtime( true ) - $start;
		fwrite( STDERR, sprintf( "\nRevisions count on 100,000 rows: %.2f s\n", $elapsed ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		$this->assertSame( 95000, $count['number'] );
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
