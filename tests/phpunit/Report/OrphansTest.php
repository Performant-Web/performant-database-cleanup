<?php
/**
 * Orphans report: capped counts of orphaned meta rows, shown only (SPEC §8 F2).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- Orphan rows point at ids that do not exist, so they are inserted directly; the meta fixtures are tiny.

namespace Performant\DatabaseCleanup\Tests\Report;

use Performant\DatabaseCleanup\Report\Orphans;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Orphans::count(), last(), count_and_store() and is_capped().
 */
class OrphansTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( 'perfdbc_counts' );
	}

	public function tear_down() {
		delete_option( 'perfdbc_counts' );
		parent::tear_down();
	}

	/**
	 * Live rows (kept) plus 3 postmeta, 2 commentmeta and 1 termmeta orphans.
	 */
	private function seed(): void {
		global $wpdb;

		$post = self::factory()->post->create();
		add_post_meta( $post, 'kept', '1' );
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		add_comment_meta( $comment, 'kept', '1' );
		$term = self::factory()->term->create();
		add_term_meta( $term, 'kept', '1' );

		foreach ( array( 900001, 900002, 900003 ) as $post_id ) {
			$wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => $post_id,
					'meta_key'   => 'orphan',
					'meta_value' => '1',
				)
			);
		}
		foreach ( array( 800001, 800002 ) as $comment_id ) {
			$wpdb->insert(
				$wpdb->commentmeta,
				array(
					'comment_id' => $comment_id,
					'meta_key'   => 'orphan',
					'meta_value' => '1',
				)
			);
		}
		$wpdb->insert(
			$wpdb->termmeta,
			array(
				'term_id'    => 700001,
				'meta_key'   => 'orphan',
				'meta_value' => '1',
			)
		);
	}

	public function test_count_finds_only_orphaned_rows_per_kind() {
		$this->seed();

		$this->assertSame(
			array(
				'postmeta'    => 3,
				'commentmeta' => 2,
				'termmeta'    => 1,
			),
			Orphans::count()
		);
	}

	public function test_object_id_zero_is_not_counted() {
		global $wpdb;
		$this->seed();
		$tables = array(
			$wpdb->postmeta    => 'post_id',
			$wpdb->commentmeta => 'comment_id',
			$wpdb->termmeta    => 'term_id',
		);
		foreach ( $tables as $table => $column ) {
			$wpdb->insert(
				$table,
				array(
					$column      => 0,
					'meta_key'   => 'zero',
					'meta_value' => '1',
				)
			);
		}

		$this->assertSame(
			array(
				'postmeta'    => 3,
				'commentmeta' => 2,
				'termmeta'    => 1,
			),
			Orphans::count()
		);
	}

	public function test_count_is_capped_in_the_query_and_reports_it() {
		$this->seed();
		$queries = array();
		$logger  = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $logger );

		$counts = Orphans::count();
		remove_filter( 'query', $logger );

		$this->assertCount( 3, array_filter( $queries, static fn( $sql ) => str_contains( $sql, 'COUNT(' ) ) );
		foreach ( $queries as $sql ) {
			if ( str_contains( $sql, 'COUNT(' ) ) {
				$this->assertStringContainsString( 'LIMIT 10000', $sql );
			}
		}
		$this->assertSame( 3, $counts['postmeta'] );

		// The cap is read through static::CAP, so a subclass with a low cap reaches the same code.
		$low_cap = new class() extends Orphans {
			const CAP = 2;
		};
		$capped  = $low_cap::count();
		$this->assertSame( 2, $capped['postmeta'] );
		$this->assertTrue( $low_cap::is_capped( 2 ) );
		$this->assertFalse( Orphans::is_capped( 3 ) );
		$this->assertTrue( Orphans::is_capped( Orphans::CAP ) );
	}

	public function test_count_makes_three_queries_and_last_makes_none() {
		global $wpdb;
		$this->seed();

		$before = $wpdb->num_queries;
		Orphans::count();
		$this->assertSame( $before + 3, $wpdb->num_queries );

		$queries = array();
		$logger  = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $logger );
		$this->assertNull( Orphans::last() );
		remove_filter( 'query', $logger );
		$this->assertStringNotContainsString( 'COUNT(', implode( ' ', $queries ) );
	}

	public function test_count_and_store_keeps_other_kinds_and_adds_orphans_with_time() {
		$previous = array(
			'revisions' => array(
				'count' => 5,
				'at'    => 1,
			),
		);
		update_option( 'perfdbc_counts', $previous, false );
		$this->seed();

		$stored = Orphans::count_and_store();
		$this->assertSame( 3, $stored['postmeta'] );

		$counts = get_option( 'perfdbc_counts' );
		$this->assertSame( $previous['revisions'], $counts['revisions'] );
		$this->assertSame( 3, $counts['orphans']['postmeta'] );
		$this->assertSame( 2, $counts['orphans']['commentmeta'] );
		$this->assertSame( 1, $counts['orphans']['termmeta'] );
		$this->assertIsInt( $counts['orphans']['at'] );
		$this->assertEquals( $counts['orphans'], Orphans::last() );
	}

	public function test_perfdbc_counts_is_not_autoloaded() {
		global $wpdb;
		Orphans::count_and_store();

		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'perfdbc_counts' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb.
		// WordPress 6.6+ reports autoload as 'off'; older versions as 'no'.
		$this->assertContains( $autoload, array( 'no', 'off' ) );
	}

	public function test_counting_deletes_and_changes_nothing() {
		global $wpdb;
		$this->seed();

		$tables = array_diff( array_values( $wpdb->tables( 'all' ) ), array( $wpdb->options ) );
		$rows   = array();
		foreach ( $tables as $table ) {
			$rows[ $table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb.
		}

		Orphans::count_and_store();

		foreach ( $tables as $table ) {
			$this->assertSame( $rows[ $table ], (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ), $table ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb.
		}
	}

	public function test_a_failing_count_stores_nothing_and_returns_an_error() {
		$this->seed();
		$break = static fn( $sql ) => str_contains( $sql, 'COUNT(' ) ? 'SELECT FROM WHERE' : $sql;
		add_filter( 'query', $break );

		$result = Orphans::count_and_store();

		remove_filter( 'query', $break );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfdbc_count_failed', $result->get_error_code() );
		$this->assertFalse( get_option( 'perfdbc_counts' ) );
	}
}
