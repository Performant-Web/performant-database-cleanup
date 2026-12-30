<?php
/**
 * Network overview: one page of sites, read only (SPEC §8 F7, §10).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Tests read the database directly.

namespace Performant\DatabaseCleanup\Tests\Network;

use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Network\Overview;
use WP_UnitTestCase;

/**
 * Covers Overview::page().
 */
class NetworkOverviewTest extends WP_UnitTestCase {

	/**
	 * Ids of the sites created for a test.
	 *
	 * @var int[]
	 */
	private array $blogs = array();

	/**
	 * Name of the probe table the test created (DDL commits, so tear_down() drops it), or null.
	 *
	 * @var string|null
	 */
	private ?string $probe = null;

	/**
	 * Whether the test switched the harness off to get real tables (which commit, so tear_down() deletes its sites).
	 *
	 * @var bool
	 */
	private bool $real_tables = false;

	public function set_up(): void {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; the multisite PHPUnit run covers it.' );
		}
	}

	/**
	 * Create sites so the network has 30 live ones.
	 */
	private function make_sites(): void {
		$have = (int) get_sites(
			array(
				'count'   => true,
				'deleted' => 0,
			)
		);
		for ( $i = $have; $i < 30; $i++ ) {
			$this->blogs[] = self::factory()->blog->create();
		}
	}

	/**
	 * Write an option on a site without switching sites in the code under test.
	 *
	 * @param int    $blog  Site id.
	 * @param string $name  Option.
	 * @param mixed  $value Value.
	 */
	private function put( int $blog, string $name, $value ): void {
		switch_to_blog( $blog );
		update_option( $name, $value, false );
		restore_current_blog();
	}

	/**
	 * A stored count entry.
	 *
	 * @param int $number Number.
	 * @param int $at     Time.
	 * @return array<string, mixed>
	 */
	private function stored_count( int $number, int $at ): array {
		return array(
			'number' => $number,
			'bytes'  => null,
			'capped' => false,
			'at'     => $at,
		);
	}

	/**
	 * A run line of the revisions kind, as Events stores it.
	 *
	 * @param int    $time   Time.
	 * @param string $result Result.
	 * @return array<string, mixed>
	 */
	private function run_entry( int $time, string $result ): array {
		return array(
			'time'    => $time,
			'kind'    => 'event',
			'type'    => 'run',
			'message' => 'run',
			'data'    => array(
				'kind'   => 'revisions',
				'result' => $result,
			),
		);
	}

	/**
	 * Row of a site in a page.
	 *
	 * @param array $page Page.
	 * @param int   $id   Site id.
	 */
	private function row( array $page, int $id ): array {
		foreach ( $page['sites'] as $row ) {
			if ( $row['id'] === $id ) {
				return $row;
			}
		}
		$this->fail( 'Site not on the page.' );
	}

	public function test_pages_of_twenty_ordered_by_id() {
		$this->make_sites();
		$first  = ( new Overview() )->page( 1 );
		$second = ( new Overview() )->page( 2 );

		$this->assertCount( 20, $first['sites'] );
		$this->assertCount( 10, $second['sites'] );
		$this->assertSame( 30, $first['total'] );
		$this->assertSame( 2, $first['pages'] );
		$ids    = array_column( array_merge( $first['sites'], $second['sites'] ), 'id' );
		$sorted = $ids;
		sort( $sorted );
		$this->assertSame( $sorted, $ids );
	}

	public function test_sizes_come_from_one_information_schema_query_and_queries_stay_low() {
		$this->make_sites();
		$seen = 0;
		$all  = 0;
		$cb   = static function ( $query ) use ( &$seen, &$all ) {
			++$all;
			if ( false !== stripos( $query, 'information_schema' ) ) {
				++$seen;
			}
			return $query;
		};
		add_filter( 'query', $cb );
		$page = ( new Overview() )->page( 1 );
		remove_filter( 'query', $cb );

		$this->assertSame( 1, $seen );
		$this->assertLessThanOrEqual( 6 + 20, $all );
		$this->assertTrue( $page['sizes_known'] );
		$this->assertIsFloat( $page['sites'][0]['size_mb'] );
	}

	public function test_stored_counts_job_state_and_failures() {
		$this->make_sites();
		$running = $this->blogs[0];
		$failed  = $this->blogs[1];
		$plain   = $this->blogs[2];

		$this->put( $running, Ticket::COUNTS_OPTION, array( 'revisions' => $this->stored_count( 7, 123 ) ) );
		$this->put( $running, Jobs::OPTION, array( 'clean_revisions' => array( 'state' => 'running' ) ) );
		$this->put(
			$failed,
			Events::OPTION,
			array(
				$this->run_entry( 100, 'done' ),
				$this->run_entry( 200, 'failed' ),
			)
		);

		$this->put( $failed, 'perfdbc_settings', array( 'reminder_done' => 1 ) );

		$page = ( new Overview() )->page( 1 );
		$a    = $this->row( $page, $running );
		$this->assertFalse( $a['reminder_done'] );
		$this->assertTrue( $this->row( $page, $failed )['reminder_done'] );
		$this->assertSame(
			array(
				'number' => 7,
				'capped' => false,
				'at'     => 123,
			),
			$a['counts']['revisions']
		);
		$this->assertNull( $a['counts']['auto_drafts'] );
		$this->assertSame( 'running', $a['state'] );
		$this->assertSame( 'revisions', $a['kind'] );
		$this->assertTrue( $page['has_counts'] );

		$b = $this->row( $page, $failed );
		$this->assertSame( 'failed', $b['state'] );
		$this->assertSame( 'revisions', $b['kind'] );

		$c = $this->row( $page, $plain );
		$this->assertSame( 'idle', $c['state'] );
		$this->assertSame( array( null ), array_values( array_unique( $c['counts'], SORT_REGULAR ) ) );
	}

	public function test_main_site_row_holds_no_network_table() {
		global $wpdb;
		$this->make_sites();
		$page = ( new Overview() )->page( 1 );
		$main = $this->row( $page, 1 );

		$base   = $wpdb->base_prefix;
		$global = $wpdb->tables( 'global' );
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT TABLE_NAME, DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s',
				DB_NAME,
				$wpdb->esc_like( $base ) . '%'
			),
			ARRAY_A
		);
		$bytes  = 0;
		foreach ( $rows as $row ) {
			$name = $row['TABLE_NAME'];
			if ( in_array( $name, $global, true ) || 1 === preg_match( '/^' . preg_quote( $base, '/' ) . '[0-9]+_/', $name ) ) {
				continue;
			}
			$bytes += (int) $row['bytes'];
		}
		$this->assertGreaterThan( 0, $bytes );
		$this->assertEqualsWithDelta( $bytes / MB_IN_BYTES, $main['size_mb'], 0.051 );
	}

	public function tear_down(): void {
		global $wpdb;
		if ( null !== $this->probe ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$this->probe}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Name is the base prefix and a site id.
		}
		if ( $this->real_tables ) {
			// Real tables commit, so the sites this test made are deleted here, with their tables.
			foreach ( $this->blogs as $id ) {
				wpmu_delete_blog( $id, true );
			}
		}
		parent::tear_down();
	}

	/**
	 * Create the probe: about 2 MB of rows in a table named by the caller.
	 *
	 * @param string $name Table name.
	 */
	private function create_probe( string $name ): void {
		global $wpdb;

		$this->probe = $name;
		$wpdb->query( "DROP TABLE IF EXISTS `{$name}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Name is the base prefix and a site id.
		// CREATE ... SELECT is DDL, so its rows commit with it; a plain INSERT inside the test's transaction may not
		// show in information_schema.
		$wpdb->query( "CREATE TABLE `{$name}` SELECT REPEAT('x', 2000) AS v FROM information_schema.COLUMNS a CROSS JOIN information_schema.COLUMNS b LIMIT 1000" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Name is the base prefix and a site id.
		$this->assertSame( '', $wpdb->last_error, 'Probe table write failed.' );

		// MySQL 8 caches information_schema sizes; expiry 0 reads them fresh. MariaDB has no such variable, so its
		// error is suppressed and ANALYZE alone refreshes the size.
		$suppressed = $wpdb->suppress_errors( true );
		$wpdb->query( 'SET SESSION information_schema_stats_expiry = 0' );
		$wpdb->suppress_errors( $suppressed );
		$wpdb->last_error = '';
		$wpdb->query( "ANALYZE TABLE `{$name}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Name is the base prefix and a site id.
	}

	/**
	 * Bytes of every table in the schema whose name starts with a prefix, from information_schema.
	 *
	 * @param string $prefix Table prefix (not a LIKE pattern).
	 * @return array<string, int> Table name => bytes.
	 */
	private function table_sizes( string $prefix ): array {
		global $wpdb;
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT TABLE_NAME, DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s',
				DB_NAME,
				$wpdb->esc_like( $prefix ) . '%'
			),
			ARRAY_A
		);
		$sizes = array();
		foreach ( $rows as $row ) {
			if ( str_starts_with( $row['TABLE_NAME'], $prefix ) ) {
				$sizes[ $row['TABLE_NAME'] ] = (int) $row['bytes'];
			}
		}
		return $sizes;
	}

	/**
	 * Bytes of the main site's tables by the test's own rule: base-prefix tables that are neither network tables
	 * nor another site's. The probe, named with a base prefix, is one of them.
	 */
	private function main_bytes(): int {
		global $wpdb;
		$global = $wpdb->tables( 'global' );
		$other  = '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '[0-9]+_/';
		$bytes  = 0;
		foreach ( $this->table_sizes( $wpdb->base_prefix ) as $name => $size ) {
			if ( ! in_array( $name, $global, true ) && 1 !== preg_match( $other, $name ) ) {
				$bytes += $size;
			}
		}
		return $bytes;
	}

	/**
	 * Every listed site, from both pages: 30 live sites span two pages.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function all_rows(): array {
		return array_merge( ( new Overview() )->page( 1 )['sites'], ( new Overview() )->page( 2 )['sites'] );
	}

	public function test_each_site_row_holds_only_its_own_tables() {
		global $wpdb;
		// The harness turns CREATE TABLE into temporary tables, which information_schema does not list: every size
		// read 0 and these checks passed for any value. This test needs real tables; tear_down() deletes its sites.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->real_tables = true;
		$this->make_sites();

		// The probe's name starts with a two-digit site's prefix minus its underscore (wp_12x_probe, not wp_12_),
		// so a loose prefix match would count it for that site. The name needs a site id, so the sites come first.
		$two = array_values( array_filter( array_column( $this->all_rows(), 'id' ), static fn( int $id ) => $id >= 10 && $id <= 99 ) );
		$this->assertNotEmpty( $two, 'A two-digit site id must exist.' );
		$name = $wpdb->base_prefix . $two[0] . 'x_probe';
		$this->create_probe( $name );
		$this->assertGreaterThan( 0, array_sum( $this->table_sizes( $name ) ), 'The probe reads 0 bytes, so the checks below would pass for any sizes.' );

		$rows    = $this->all_rows();
		$main_id = get_main_site_id();
		$checked = array();
		foreach ( $rows as $row ) {
			if ( $main_id === $row['id'] ) {
				continue;
			}
			$checked[] = $row['id'];
			$expected  = array_sum( $this->table_sizes( $wpdb->get_blog_prefix( $row['id'] ) ) ) / MB_IN_BYTES;
			$this->assertEqualsWithDelta( $expected, $row['size_mb'], 0.051, 'Site ' . $row['id'] );
		}
		$this->assertContains( $two[0], $checked, 'The two-digit site is checked.' );

		// Without this, a bug that gave the main site other sites' or network tables (global tables) would pass.
		$this->assertEqualsWithDelta( $this->main_bytes() / MB_IN_BYTES, $this->row( array( 'sites' => $rows ), $main_id )['size_mb'], 0.051, 'Main site row' );
	}

	public function test_a_deleted_site_is_not_listed() {
		$this->make_sites();
		$gone = self::factory()->blog->create();
		update_blog_status( $gone, 'deleted', 1 );
		$page = ( new Overview() )->page( 2 );
		$ids  = array_column( $page['sites'], 'id' );
		$this->assertNotContains( $gone, $ids );
		$this->assertSame( 30, ( new Overview() )->page( 1 )['total'] );
	}

	public function test_without_information_schema_sizes_are_null_and_counts_remain() {
		$this->make_sites();
		$this->put( $this->blogs[0], Ticket::COUNTS_OPTION, array( 'revisions' => $this->stored_count( 3, 5 ) ) );
		$cb   = static fn( $query ) => false !== stripos( $query, 'information_schema' ) ? 'SELECT * FROM perfdbc_no_such_table' : $query;
		add_filter( 'query', $cb );
		$page = ( new Overview() )->page( 1 );
		remove_filter( 'query', $cb );

		$this->assertFalse( $page['sizes_known'] );
		$this->assertNull( $page['sites'][0]['size_mb'] );
		$this->assertSame( 3, $this->row( $page, $this->blogs[0] )['counts']['revisions']['number'] );
	}

	public function test_it_writes_nothing() {
		global $wpdb;
		$this->make_sites();
		$before = $this->option_rows();
		$writes = 0;
		$cb     = static function ( $query ) use ( &$writes ) {
			if ( 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $query ) ) {
				++$writes;
			}
			return $query;
		};
		add_filter( 'query', $cb );
		( new Overview() )->page( 1 );
		remove_filter( 'query', $cb );

		$this->assertSame( 0, $writes );
		$this->assertSame( $before, $this->option_rows() );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%perfdbc_ticket_%'" ) );
	}

	/**
	 * Row counts of every options table in the network.
	 *
	 * @return array<string, int>
	 */
	private function option_rows(): array {
		global $wpdb;
		$out = array();
		$ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $ids as $id ) {
			$table         = $wpdb->get_blog_prefix( $id ) . 'options';
			$out[ $table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $out;
	}
}
