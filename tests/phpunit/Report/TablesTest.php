<?php
/**
 * Tables report (SPEC §8 F1).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixture tables are real tables.

namespace Performant\DatabaseCleanup\Tests\Report;

use Performant\DatabaseCleanup\Report\Tables;
use WP_UnitTestCase;

/**
 * Covers Tables::read().
 */
class TablesTest extends WP_UnitTestCase {

	/**
	 * Fixture tables to drop afterwards.
	 *
	 * @var string[]
	 */
	private array $fixtures = array();

	public function set_up() {
		parent::set_up();
		// Real tables: information_schema does not list temporary ones.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::forget();
	}

	public function tear_down() {
		global $wpdb;
		foreach ( $this->fixtures as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixture name.
		}
		Tables::forget();
		parent::tear_down();
	}

	private function fixture( string $name ): void {
		global $wpdb;
		$wpdb->query( "CREATE TABLE `{$name}` ( id INT ) ENGINE=InnoDB" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Test fixture.
		$this->fixtures[] = $name;
	}

	public function test_wordpress_tables_other_tables_and_unprefixed_tables() {
		global $wpdb;
		$this->fixture( $wpdb->prefix . 'otherplugin_log' );
		$this->fixture( 'zz_unprefixed' );

		$items = array_column( Tables::read()['items'], 'owner', 'name' );

		foreach ( $wpdb->tables( 'blog' ) as $table ) {
			$this->assertSame( 'wordpress', $items[ $table ] ?? null, $table ); // phpcs:ignore WordPress.WP.CapitalPDangit
		}
		$this->assertSame( 'other', $items[ $wpdb->prefix . 'otherplugin_log' ] );
		$this->assertArrayNotHasKey( 'zz_unprefixed', $items );
	}

	public function test_items_are_ordered_by_bytes_then_name() {
		$result = Tables::read();
		$this->assertTrue( $result['available'] );
		$items = $result['items'];
		$count = count( $items );
		for ( $i = 1; $i < $count; $i++ ) {
			$prev = $items[ $i - 1 ];
			$cur  = $items[ $i ];
			$this->assertTrue(
				$prev['bytes'] > $cur['bytes'] || ( $prev['bytes'] === $cur['bytes'] && strcmp( $prev['name'], $cur['name'] ) < 0 ),
				$prev['name'] . ' before ' . $cur['name']
			);
		}
		$this->assertSame( array_sum( array_column( $items, 'bytes' ) ), $result['total_bytes'] );
	}

	public function test_one_query_then_none() {
		global $wpdb;
		$queries = array();
		$logger  = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $logger );

		$before = $wpdb->num_queries;
		Tables::read();
		$this->assertSame( $before + 1, $wpdb->num_queries );
		$this->assertStringContainsString( 'information_schema.TABLES', $queries[ count( $queries ) - 1 ] );
		$this->assertStringNotContainsString( 'COUNT(', implode( ' ', $queries ) );

		Tables::read();
		$this->assertSame( $before + 1, $wpdb->num_queries );
		remove_filter( 'query', $logger );
	}

	public function test_a_failing_query_is_unavailable_without_warnings() {
		$break = static fn( $sql ) => str_contains( $sql, 'information_schema' ) ? 'SELECT FROM WHERE' : $sql;
		add_filter( 'query', $break );

		$result = Tables::read();

		remove_filter( 'query', $break );
		$this->assertFalse( $result['available'] );
		$this->assertSame( 0, $result['total_bytes'] );
		$this->assertSame( array(), $result['items'] );
	}

	/**
	 * On a network, only the current site's tables are listed.
	 *
	 * @group ms-required
	 */
	public function test_multisite_lists_only_the_current_sites_tables() {
		global $wpdb;
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$blog_id = self::factory()->blog->create();
		Tables::forget();

		$names = array_column( Tables::read()['items'], 'name' );
		$this->assertContains( $wpdb->base_prefix . 'posts', $names );
		$this->assertNotContains( $wpdb->base_prefix . $blog_id . '_posts', $names );

		switch_to_blog( $blog_id );
		$names = array_column( Tables::read()['items'], 'name' );
		$this->assertContains( $wpdb->base_prefix . $blog_id . '_posts', $names );
		$this->assertNotContains( $wpdb->base_prefix . 'posts', $names );
		restore_current_blog();
	}
}
