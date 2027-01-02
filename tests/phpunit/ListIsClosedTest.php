<?php
/**
 * P1 / Must never 1: a run touches only the seven kinds (SPEC §6, §11, §12).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Test code reads row counts directly.

namespace Performant\DatabaseCleanup\Tests;

use Performant\DatabaseCleanup\Tests\Fixtures\OtherPluginData;
use WP_UnitTestCase;

/**
 * After a full run: everything outside the list is unchanged and the clutter is gone.
 */
class ListIsClosedTest extends WP_UnitTestCase {

	use OtherPluginData;

	/**
	 * Sites made with real tables, which commit and so are deleted here.
	 *
	 * @var int[]
	 */
	private array $real_blogs = array();

	public function tear_down() {
		global $wpdb;
		$this->remove_simulated_woocommerce();
		$this->unregister_other_plugin_types();
		foreach ( $this->real_blogs as $blog_id ) {
			switch_to_blog( $blog_id );
			$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}otherplugin_data`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixture table.
			restore_current_blog();
			wpmu_delete_blog( $blog_id, true );
		}
		parent::tear_down();
	}

	public function test_a_run_changes_nothing_outside_the_seven_kinds() {
		global $wpdb;

		$this->build_fixture();
		$now    = time();
		$stay   = $this->snapshot_must_stay();
		$counts = $this->count_all_kinds( $now );

		$this->assertSame( $this->expected_matches, $counts, 'The fixture matches what it was built to match.' );
		$this->assertSame( 10, $stay[ $wpdb->prefix . 'otherplugin_data' ] );

		$posts_before    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );
		$comments_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments}" );
		$options_before  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" );

		$this->run_all_kinds( $now );

		$this->assertSame( $stay, $this->snapshot_must_stay(), 'Rows outside the closed list changed.' );
		$this->assertSame( array_fill_keys( array_keys( $counts ), 0 ), $this->count_all_kinds( $now ) );

		$posts_gone = $counts['revisions'] + $counts['auto_drafts'] + $counts['trashed_posts'];
		$this->assertSame( $posts_before - $posts_gone, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ) );
		$this->assertSame( $comments_before - $counts['spam_comments'] - $counts['trashed_comments'], (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments}" ) );
		// Each expired transient is a timeout row and a value row.
		$this->assertSame( $options_before - 2 * $counts['expired_transients'], (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" ) );

		$this->assertSame( 6, $counts['orphaned_meta'] );
		foreach ( array( 'postmeta', 'commentmeta', 'termmeta' ) as $name ) {
			$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->$name} WHERE meta_key IN ( 'orphan', 'otherplugin_orphan' )" ), "{$name} orphans remain." );
			$this->assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->$name} WHERE meta_key = 'otherplugin_keep' AND meta_value = 'zero'" ), "{$name} object-id-0 row gone." );
		}

		$this->assertSame( 'live', get_transient( 'otherplugin_cache' ) );
		$this->assertSame( 'value-only', get_option( '_transient_otherplugin_noexpiry' ) );
	}

	public function test_on_a_second_site_the_main_site_keeps_its_rows() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		global $wpdb;
		// The harness turns CREATE TABLE into CREATE TEMPORARY TABLE, and MySQL cannot read a temporary table twice in
		// one query (ExpiredTransients self-joins options): the site's tables must be real. tear_down() deletes them.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$main_before        = $this->main_site_rows();
		$blog_id            = self::factory()->blog->create();
		$this->real_blogs[] = $blog_id;
		switch_to_blog( $blog_id );
		try {
			$this->build_fixture();
			$now    = time();
			$counts = $this->count_all_kinds( $now );
			$this->assertSame( $this->expected_matches, $counts );
			$stay = $this->snapshot_must_stay();
			$this->run_all_kinds( $now );
			$this->assertSame( $stay, $this->snapshot_must_stay() );
			$this->assertSame( array_fill_keys( array_keys( $counts ), 0 ), $this->count_all_kinds( $now ) );
		} finally {
			restore_current_blog();
		}
		$this->assertSame( $main_before, $this->main_site_rows() );
	}

	public function test_woocommerce_orders_products_and_notes_stay() {
		$this->skip_without_woocommerce();
		global $wpdb;

		$this->build_fixture();
		$this->build_woocommerce_fixture();
		$now    = time();
		$stay   = $this->snapshot_must_stay();
		$counts = $this->count_all_kinds( $now );

		// The WooCommerce rows must be in the fixture, or the checks below prove nothing about them.
		$this->assertSame( 3, $stay['post:product'] );
		$this->assertSame( 1, $stay['post:product_variation'] );
		$this->assertSame( 2, $stay['comment:order_note'] );
		$this->assertGreaterThan( 0, $stay['post:shop_order'] );
		// The trashed order matches nothing: shop_order is excluded from the trashed-posts kind.
		$this->assertSame( $this->expected_matches, $counts, 'WooCommerce rows match no kind.' );

		$this->run_all_kinds( $now );

		$this->assertSame( $stay, $this->snapshot_must_stay(), 'WooCommerce rows changed.' );
		$this->assertSame( array_fill_keys( array_keys( $counts ), 0 ), $this->count_all_kinds( $now ) );
	}

	/**
	 * Runs on every PHPUnit run without WooCommerce, so the order, refund, product and order-note exclusions are asserted.
	 */
	public function test_simulated_woocommerce_orders_products_and_notes_stay() {
		if ( function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce is active: the real cases run instead.' );
		}

		$this->build_fixture();
		$this->build_simulated_woocommerce_fixture();
		$now    = time();
		$stay   = $this->snapshot_must_stay();
		$counts = $this->count_all_kinds( $now );

		// The simulated rows must be in the fixture, or the checks below prove nothing about them.
		$this->assertSame( 2, $stay['post:product'] );
		$this->assertSame( 1, $stay['post:product_variation'] );
		$this->assertSame( 2, $stay['comment:order_note'] );
		$this->assertSame( 3, $stay['post:shop_order'] );
		$this->assertSame( 1, $stay['post:shop_order_refund'] );
		$this->assertSame( $this->expected_matches, $counts, 'Simulated WooCommerce rows match no kind.' );

		$this->run_all_kinds( $now );

		$this->assertSame( $stay, $this->snapshot_must_stay(), 'Simulated WooCommerce rows changed.' );
		$this->assertSame( array_fill_keys( array_keys( $counts ), 0 ), $this->count_all_kinds( $now ) );
	}

	/**
	 * Row counts of the main site's tables.
	 *
	 * @return array<string, int>
	 */
	private function main_site_rows(): array {
		global $wpdb;

		$rows = array();
		foreach ( array( 'posts', 'postmeta', 'comments', 'commentmeta', 'options' ) as $name ) {
			$table          = $wpdb->get_blog_prefix( 1 ) . $name;
			$rows[ $table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}
		return $rows;
	}
}
