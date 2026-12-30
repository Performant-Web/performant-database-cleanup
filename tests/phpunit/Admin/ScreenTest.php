<?php
/**
 * The Tools → Database Cleanup screen (SPEC §8 F1, F2).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixture tables are real tables.

namespace Performant\DatabaseCleanup\Tests\Admin;

use Performant\DatabaseCleanup\Admin\Screen;
use Performant\DatabaseCleanup\Report\Autoload;
use Performant\DatabaseCleanup\Report\Tables;
use WP_UnitTestCase;

/**
 * Covers Screen::render().
 */
class ScreenTest extends WP_UnitTestCase {

	/**
	 * Fixture tables to drop afterwards.
	 *
	 * @var string[]
	 */
	private array $fixtures = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Tables::forget();
		Autoload::reset();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wpdb;
		foreach ( $this->fixtures as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixture name.
		}
		Tables::forget();
		Autoload::reset();
		wp_dequeue_script( 'perfdbc-screen' );
		wp_deregister_script( 'perfdbc-screen' );
		parent::tear_down();
	}

	private function make_table( string $name ): void {
		global $wpdb;
		$wpdb->query( "CREATE TABLE `{$name}` ( id INT ) ENGINE=InnoDB" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixture name.
		$this->fixtures[] = $name;
	}

	private function render(): string {
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	public function test_shows_both_sections_and_owner_labels() {
		global $wpdb;
		$this->make_table( $wpdb->prefix . 'otherplugin_log' );
		$html = $this->render();

		$this->assertStringContainsString( '<h2>Tables</h2>', $html );
		$this->assertStringContainsString( '<h2>Autoload</h2>', $html );
		$this->assertMatchesRegularExpression( '/<td>' . preg_quote( $wpdb->prefix, '/' ) . 'posts<\/td>.*?<td>WordPress<\/td>/s', $html );
		$this->assertMatchesRegularExpression( '/<td>' . preg_quote( $wpdb->prefix, '/' ) . 'otherplugin_log<\/td>.*?<td>Other \(shown only\)<\/td>/s', $html );
	}

	public function test_twenty_rows_then_all_in_details() {
		global $wpdb;
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->make_table( $wpdb->prefix . sprintf( 'zfix_%02d', $i ) );
		}
		$html = $this->render();

		$this->assertSame( 1, preg_match( '/^(.*?)<details>(.*?)<\/details>/s', $html, $m ) );
		$this->assertSame( 20, substr_count( $m[1], '<td>' . $wpdb->prefix ) );
		$all = Tables::read()['items'];
		$this->assertSame( count( $all ), substr_count( $m[2], '<tr><td>' ) );
		$names = array();
		preg_match_all( '/<tr><td>([^<]+)<\/td>/', $m[2], $names );
		$this->assertSame( wp_list_pluck( $all, 'name' ), $names[1] );
	}

	public function test_unavailable_tables_still_render_autoload() {
		$fail = static fn( $query ) => false !== strpos( $query, 'information_schema' ) ? 'SELECT * FROM perfdbc_no_such_table' : $query;
		add_filter( 'query', $fail );
		$html = $this->render();
		remove_filter( 'query', $fail );

		$this->assertStringContainsString( 'cannot read table sizes', $html );
		$this->assertStringContainsString( '<h2>Autoload</h2>', $html );
	}

	public function test_status_header_comes_before_the_tables_section() {
		$html = $this->render();
		$this->assertLessThan( strpos( $html, '<h2>Tables</h2>' ), strpos( $html, 'perfdbc-status' ) );
		$this->assertGreaterThan( strpos( $html, '</h1>' ), strpos( $html, 'perfdbc-status' ) );
	}

	public function test_diagnostics_textarea_is_last_section() {
		$html = $this->render();
		$this->assertStringContainsString( '<h2>Copy diagnostics</h2>', $html );
		$this->assertStringContainsString( '<textarea', $html );
		$this->assertStringContainsString( 'readonly', $html );
		$this->assertGreaterThan( strpos( $html, '<h2>Log</h2>' ), strpos( $html, '<h2>Copy diagnostics</h2>' ) );
	}

	public function test_query_budget_and_no_writes() {
		global $wpdb;
		$seen = array();
		$spy  = static function ( $query ) use ( &$seen ) {
			$seen[] = $query;
			return $query;
		};
		add_filter( 'query', $spy );
		$before = $wpdb->num_queries;
		$this->render();
		$used = $wpdb->num_queries - $before;
		remove_filter( 'query', $spy );

		$this->assertLessThanOrEqual( 8, $used, implode( "\n", $seen ) );
		foreach ( $seen as $query ) {
			$this->assertDoesNotMatchRegularExpression( '/^\s*(INSERT|UPDATE|DELETE)\b/i', $query );
		}
	}

	public function test_budget_with_a_running_job_and_a_full_log() {
		global $wpdb;
		\Performant\DatabaseCleanup\Core\Jobs::start( 'clean_auto_drafts' );
		for ( $i = 0; $i < 20; $i++ ) {
			\Performant\DatabaseCleanup\Core\Events::record(
				'run',
				array(
					'kind'    => 'auto_drafts',
					'removed' => $i,
					'result'  => 'done',
				)
			);
		}
		wp_cache_flush();
		$seen = array();
		$spy  = static function ( $query ) use ( &$seen ) {
			$seen[] = $query;
			return $query;
		};
		add_filter( 'query', $spy );
		$before = $wpdb->num_queries;
		$this->render();
		$used = $wpdb->num_queries - $before;
		remove_filter( 'query', $spy );
		\Performant\DatabaseCleanup\Core\Jobs::unschedule_all();

		$this->assertLessThanOrEqual( 8, $used, implode( "\n", $seen ) );
		foreach ( $seen as $query ) {
			$this->assertStringNotContainsString( 'COUNT(', $query );
			$this->assertDoesNotMatchRegularExpression( '/^\s*(INSERT|UPDATE|DELETE)\b/i', $query );
		}
	}

	public function test_submenu_requires_manage_options() {
		global $submenu;
		set_current_screen( 'dashboard' );
		wp_set_current_user( 1 );
		Screen::register();
		$found = null;
		foreach ( $submenu['tools.php'] ?? array() as $entry ) {
			if ( Screen::SLUG === $entry[2] ) {
				$found = $entry;
			}
		}
		$this->assertNotNull( $found );
		$this->assertSame( 'manage_options', $found[1] );
	}

	public function test_uncounted_kinds_say_so() {
		$html = $this->render();
		$this->assertStringContainsString( '<h2>Clean up</h2>', $html );
		// The seven kinds of the closed list and the three orphan report rows.
		$this->assertSame( 10, substr_count( $html, 'Not counted yet' ) );
		$this->assertStringNotContainsString( 'perfdbc-delete', $html );
	}

	public function test_orphaned_meta_is_a_clean_up_row_and_orphan_rows_point_to_it() {
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/<tr data-kind="orphaned_meta"><td><strong>Orphaned meta<\/strong>/', $html );
		$this->assertStringContainsString( 'Shown per table. To delete them, count and delete Orphaned meta above.', $html );
		$this->assertStringNotContainsString( 'This version does not delete', $html );
	}

	public function test_capped_count_reads_or_more() {
		update_option(
			'perfdbc_counts',
			array(
				'trashed_posts' => array(
					'number' => 100000,
					'bytes'  => 0,
					'capped' => true,
					'at'     => time(),
				),
			)
		);
		$this->assertStringContainsString( '100,000 or more', $this->render() );
	}

	public function test_revision_inputs_show_stored_settings() {
		update_option(
			'perfdbc_settings',
			array(
				'revisions_days' => 12,
				'revisions_keep' => 3,
			)
		);
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/name="revisions_days"[^>]*value="12"/', $html );
		$this->assertMatchesRegularExpression( '/name="revisions_keep"[^>]*value="3"/', $html );
	}

	public function test_opening_runs_no_count_query() {
		$seen = array();
		$spy  = static function ( $query ) use ( &$seen ) {
			$seen[] = $query;
			return $query;
		};
		add_filter( 'query', $spy );
		$this->render();
		remove_filter( 'query', $spy );
		foreach ( $seen as $query ) {
			$this->assertStringNotContainsString( 'COUNT(', $query );
		}
	}

	public function test_script_enqueued_on_our_page_only() {
		Screen::enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( 'perfdbc-screen', 'enqueued' ) );
		Screen::enqueue( 'tools_page_performant-database-cleanup' );
		$this->assertTrue( wp_script_is( 'perfdbc-screen', 'enqueued' ) );
	}
}
