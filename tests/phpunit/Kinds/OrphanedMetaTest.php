<?php
/**
 * Kind (g): orphaned meta (SPEC §7b, §8 F9).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.SlowDBQuery -- Orphan rows are inserted directly; table names come from $wpdb.

namespace Performant\DatabaseCleanup\Tests\Kinds;

use Performant\DatabaseCleanup\Kinds\OrphanedMeta;
use WP_UnitTestCase;

/**
 * Covers OrphanedMeta::count(), examples() and ids().
 */
class OrphanedMetaTest extends WP_UnitTestCase {

	/**
	 * Insert one meta row and return its meta_id.
	 *
	 * @param string $table  Table name.
	 * @param string $column Object column.
	 * @param int    $object_id Object id.
	 * @param string $key    Meta key.
	 * @param string $value  Meta value.
	 * @return int
	 */
	private function row( string $table, string $column, int $object_id, string $key = 'orphan', string $value = 'secret' ): int {
		global $wpdb;

		$wpdb->insert(
			$table,
			array(
				$column      => $object_id,
				'meta_key'   => $key,
				'meta_value' => $value,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Two orphans in each table; returns their meta ids by type.
	 *
	 * @return array{ post: int[], comment: int[], term: int[] }
	 */
	private function orphans(): array {
		global $wpdb;

		return array(
			'post'    => array( $this->row( $wpdb->postmeta, 'post_id', 900001 ), $this->row( $wpdb->postmeta, 'post_id', 900002, 'k2' ) ),
			'comment' => array( $this->row( $wpdb->commentmeta, 'comment_id', 800001 ), $this->row( $wpdb->commentmeta, 'comment_id', 800002, 'k2' ) ),
			'term'    => array( $this->row( $wpdb->termmeta, 'term_id', 700001 ), $this->row( $wpdb->termmeta, 'term_id', 700002, 'k2' ) ),
		);
	}

	/**
	 * Row totals of every table the kind looks at.
	 *
	 * @return int[]
	 */
	private function totals(): array {
		global $wpdb;

		$totals = array();
		foreach ( array( 'postmeta', 'commentmeta', 'termmeta', 'usermeta', 'posts', 'comments', 'terms' ) as $table ) {
			$totals[] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->$table}" );
		}
		return $totals;
	}

	public function test_counts_only_orphans_with_a_non_zero_id_in_the_three_tables() {
		global $wpdb;

		$this->orphans();
		$post = self::factory()->post->create();
		add_post_meta( $post, 'kept', 'v' );
		$this->row( $wpdb->postmeta, 'post_id', 0 );
		$this->row( $wpdb->commentmeta, 'comment_id', 0 );
		$this->row( $wpdb->termmeta, 'term_id', 0 );
		$this->row( $wpdb->usermeta, 'user_id', 990001 );

		$count = ( new OrphanedMeta() )->count( time() );

		$this->assertSame( 6, $count['number'] );
		$this->assertSame( 6 * strlen( 'orphansecret' ) - 3 * strlen( 'orphan' ) + 3 * strlen( 'k2' ), $count['bytes'] );
	}

	public function test_count_is_one_query_with_the_limit_inside_and_a_lowered_cap() {
		$this->orphans();
		$queries = array();
		$logger  = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $logger );
		$count = ( new OrphanedMeta() )->count( time(), 3 );
		remove_filter( 'query', $logger );

		$this->assertSame( 3, $count['number'] );
		$this->assertCount( 1, $queries );
		$this->assertStringContainsString( 'LIMIT 3', $queries[0] );
		$this->assertSame( 4, substr_count( $queries[0], 'LIMIT 3' ) );
	}

	public function test_ids_are_prefixed_ascending_and_the_next_batch_has_the_rest() {
		global $wpdb;

		$meta = $this->orphans();
		$this->row( $wpdb->postmeta, 'post_id', 0 );
		$kind = new OrphanedMeta();

		$first = $kind->ids( time(), 4 );
		$this->assertSame(
			array( "post:{$meta['post'][0]}", "post:{$meta['post'][1]}", "comment:{$meta['comment'][0]}", "comment:{$meta['comment'][1]}" ),
			$first
		);

		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('orphan','k2')" );
		$wpdb->query( "DELETE FROM {$wpdb->commentmeta} WHERE meta_key IN ('orphan','k2')" );
		$this->assertSame( array( "term:{$meta['term'][0]}", "term:{$meta['term'][1]}" ), $kind->ids( time(), 4 ) );
	}

	public function test_examples_hold_the_key_and_never_the_value() {
		global $wpdb;

		$this->orphans();
		$this->row( $wpdb->termmeta, 'term_id', 700003, 'k3' );
		$this->row( $wpdb->termmeta, 'term_id', 700004, 'k4' );

		$examples = ( new OrphanedMeta() )->examples( time() );

		$this->assertCount( 5, $examples );
		$this->assertSame( 'orphan', $examples[0]['title'] );
		$this->assertSame( 'Post meta', $examples[0]['type'] );
		$this->assertSame( 'Comment meta', $examples[2]['type'] );
		$this->assertSame( 'Term meta', $examples[4]['type'] );
		$this->assertSame( '', $examples[0]['date'] );
		$this->assertStringNotContainsString( 'secret', wp_json_encode( $examples ) );
	}

	public function test_reading_changes_no_row() {
		$this->orphans();
		$kind   = new OrphanedMeta();
		$before = $this->totals();

		$kind->count( time() );
		$kind->examples( time() );
		$kind->ids( time(), 500 );

		$this->assertSame( $before, $this->totals() );
	}

	public function test_empty_tables_count_zero() {
		$count = ( new OrphanedMeta() )->count( time() );
		$this->assertSame( 0, $count['number'] );
		$this->assertSame( 0, $count['bytes'] );
	}
}
