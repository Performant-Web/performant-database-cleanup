<?php
/**
 * Capped counts on the large fixture (SPEC §10, §15 item 1).
 *
 * @package Performant\DatabaseCleanup
 * @group large-data
 */

namespace Performant\DatabaseCleanup\Tests\LargeData;

use Performant\DatabaseCleanup\Kinds\ExpiredTransients;
use Performant\DatabaseCleanup\Kinds\Kind;
use Performant\DatabaseCleanup\Kinds\OrphanedMeta;
use Performant\DatabaseCleanup\Kinds\Revisions;
use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Tests\Fixtures\LargeData;
use WP_UnitTestCase;

/**
 * Counts stop at 100,000 with one capped query.
 *
 * @group large-data
 */
class LargeCountTest extends WP_UnitTestCase {

	use LargeData;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		self::remember_rows();
	}

	public static function tear_down_after_class(): void {
		parent::tear_down_after_class();
		self::assert_nothing_left();
	}

	/**
	 * Build both tables.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->build_revisions();
		$this->build_options();
		$this->build_orphaned_meta();
	}

	/**
	 * Remove what the fixture wrote.
	 */
	public function tear_down(): void {
		$this->remove_large_data();
		parent::tear_down();
	}

	/**
	 * Run a count and collect its queries.
	 *
	 * @param Kind $kind The kind.
	 * @return array{ result: array<string, mixed>, queries: string[] }
	 */
	private function counted( Kind $kind ): array {
		$queries = array();
		$grab    = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $grab );
		$start  = microtime( true );
		$result = $kind->count( time() );
		$this->record_time( $kind->key() . ' count', microtime( true ) - $start );
		remove_filter( 'query', $grab );
		return array(
			'result'  => $result,
			'queries' => $queries,
		);
	}

	/**
	 * The count's own queries: the SELECTs that mention a marker.
	 *
	 * @param string[] $queries Every query.
	 * @param string   $marker  Text only the count query holds.
	 * @return string[]
	 */
	private function selects( array $queries, string $marker ): array {
		return array_values( array_filter( $queries, static fn( $q ) => 0 === stripos( ltrim( $q ), 'SELECT' ) && false !== strpos( $q, $marker ) ) );
	}

	public function test_revisions_count_is_capped_in_one_limited_query() {
		$counted = $this->counted( new Revisions( 30, 5 ) );

		$this->assertSame( Kind::CAP, $counted['result']['number'] );
		$this->assertCount( 1, $this->selects( $counted['queries'], 'revision' ) );
		$this->assertMatchesRegularExpression( '/\bLIMIT\s+100000\b/i', $this->selects( $counted['queries'], 'revision' )[0] );
	}

	public function test_expired_transients_count_is_capped_in_one_limited_query() {
		global $wpdb;
		$this->assertGreaterThanOrEqual( 500000, $this->table_rows()['options'] );

		$counted = $this->counted( new ExpiredTransients() );

		$this->assertSame( self::EXPIRED_PAIRS, $counted['result']['number'] );
		$this->assertFalse( $counted['result']['number'] >= Kind::CAP );
		$this->assertCount( 1, $this->selects( $counted['queries'], '_transient_timeout_' ) );
		$this->assertMatchesRegularExpression( '/\bLIMIT\s+100000\b/i', $this->selects( $counted['queries'], '_transient_timeout_' )[0] );

		// With more expired rows than the cap, the same query stops at the cap.
		$capped = ( new ExpiredTransients() )->count( time(), 1000 );
		$this->assertSame( 1000, $capped['number'] );
		$this->assertSame( '', $wpdb->last_error );
	}

	public function test_orphaned_meta_count_is_capped_in_one_limited_query() {
		$counted = $this->counted( new OrphanedMeta() );

		$this->assertSame( Kind::CAP, $counted['result']['number'] );
		$selects = $this->selects( $counted['queries'], 'UNION ALL' );
		$this->assertCount( 1, $selects );
		$this->assertMatchesRegularExpression( '/\bLIMIT\s+100000\b/i', $selects[0] );

		// The UNION ALL marker alone could match by chance; the one query must read all three meta tables.
		global $wpdb;
		foreach ( array( $wpdb->postmeta, $wpdb->commentmeta, $wpdb->termmeta ) as $table ) {
			$this->assertStringContainsString( $table, $selects[0] );
		}
	}

	public function test_the_ticket_of_a_capped_count_says_capped() {
		$user   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$result = Ticket::create( 'revisions', $user );
		$this->assertTrue( $result['capped'] );
	}

	public function test_every_kind_count_time_is_printed() {
		foreach ( Ticket::kinds() as $kind ) {
			$this->counted( $kind );
		}
		$this->assertTrue( true ); // The times go to stderr for the nightly run to judge against 2 s.
	}
}
