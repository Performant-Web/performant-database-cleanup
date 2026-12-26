<?php
/**
 * Deactivation keeps data and stops our work; uninstall removes everything prefixed perfdbc_ (SPEC §14).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests;

use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Lifecycle::deactivate() and Lifecycle::uninstall().
 */
class LifecycleTest extends WP_UnitTestCase {

	private const OPTIONS = array( 'perfdbc_settings', 'perfdbc_counts', 'perfdbc_reminder_done' );

	/**
	 * Seed our options, a transient and a cron event on the current site.
	 */
	private function seed(): void {
		update_option( 'perfdbc_settings', array( 'keep_revisions' => 5 ), false );
		update_option( 'perfdbc_counts', array( 'revisions' => 3 ), false );
		update_option( 'perfdbc_reminder_done', '1', false );
		set_transient( 'perfdbc_ticket_revisions', array( 'user' => 1 ), 900 );
		wp_schedule_single_event( time() + 3600, 'perfdbc_job_test' );
	}

	/**
	 * Names of the options-table rows that start with the given prefix.
	 *
	 * @param string $prefix The name prefix.
	 * @return string[]
	 */
	private function rows_starting_with( string $prefix ): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Cron hooks of ours left on the current site.
	 *
	 * @return string[]
	 */
	private function our_cron_hooks(): array {
		$hooks = array();
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( str_starts_with( (string) $hook, 'perfdbc_' ) ) {
					$hooks[] = $hook;
				}
			}
		}
		return $hooks;
	}

	private function assert_seeded_rows_kept(): void {
		wp_cache_flush();
		foreach ( self::OPTIONS as $name ) {
			$this->assertNotFalse( get_option( $name ), $name );
		}
		$this->assertNotFalse( get_transient( 'perfdbc_ticket_revisions' ) );
	}

	public function test_deactivate_keeps_data_and_removes_our_cron_events() {
		$this->seed();
		wp_schedule_single_event( time() + 3600, 'other_plugin_event' );

		Lifecycle::deactivate();

		$this->assert_seeded_rows_kept();
		$this->assertFalse( wp_next_scheduled( 'perfdbc_job_test' ) );
		$this->assertNotFalse( wp_next_scheduled( 'other_plugin_event' ) );
	}

	public function test_deactivate_keeps_the_event_log_and_stops_job_steps() {
		\Performant\DatabaseCleanup\Core\Events::record( 'cleaned', array( 'count' => 2 ) );
		Jobs::register( 'demo', array( 'callback' => '__return_false' ) );
		Jobs::use_runner( 'wp-cron' );
		$this->assertTrue( Jobs::start( 'demo' ) );
		$this->assertFalse( Jobs::stop_requested( 'demo' ) );

		Lifecycle::deactivate();
		Jobs::use_runner( null );

		$this->assertFalse( wp_next_scheduled( 'perfdbc_job_demo' ) );
		$this->assertTrue( Jobs::stop_requested( 'demo' ) );
		$this->assertSame( 'idle', Jobs::stored()['demo']['state'] );
		$this->assertNotEmpty( get_option( 'perfdbc_events' ) );
	}

	public function test_uninstall_removes_job_state_locks_and_the_event_log() {
		\Performant\DatabaseCleanup\Core\Events::record( 'cleaned' );
		update_option( 'perfdbc_jobs', array( 'demo' => array( 'state' => 'idle' ) ), false );
		add_option( 'perfdbc_joblock_demo', time(), '', false );

		Lifecycle::uninstall();

		$this->assertSame( array(), $this->rows_starting_with( 'perfdbc_' ) );
	}

	public function test_uninstall_removes_every_row_and_event_of_ours() {
		$this->seed();
		update_option( 'perfdbc_keep_data', '0', false );

		Lifecycle::uninstall();

		$this->assertSame( array(), $this->rows_starting_with( 'perfdbc_' ) );
		$this->assertSame( array(), $this->rows_starting_with( '_transient_perfdbc_' ) );
		$this->assertSame( array(), $this->rows_starting_with( '_transient_timeout_perfdbc_' ) );
		$this->assertSame( array(), $this->our_cron_hooks() );
		$this->assertFalse( get_transient( 'perfdbc_ticket_revisions' ) );
	}

	public function test_uninstall_leaves_other_data_alone() {
		$this->seed();
		update_option( 'perfdbcx_other', 'theirs', false );
		update_option( 'perfdbc', 'not-prefixed', false );
		$blogname = get_option( 'blogname' );
		$post_id  = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		Lifecycle::uninstall();

		wp_cache_flush();
		$this->assertSame( 'theirs', get_option( 'perfdbcx_other' ) );
		$this->assertSame( 'not-prefixed', get_option( 'perfdbc' ) );
		$this->assertSame( $blogname, get_option( 'blogname' ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
	}

	public function test_uninstall_with_keep_data_keeps_every_row_but_no_pending_step() {
		$this->seed();
		\Performant\DatabaseCleanup\Core\Events::record( 'cleaned' );
		update_option( 'perfdbc_keep_data', '1', false );
		$before = $this->rows_starting_with( 'perfdbc_' );

		Lifecycle::uninstall();

		$this->assert_seeded_rows_kept();
		$this->assertSame( $before, $this->rows_starting_with( 'perfdbc_' ) );
		$this->assertSame( '1', get_option( 'perfdbc_keep_data' ) );
		$this->assertSame( array(), $this->our_cron_hooks() );
	}

	public function test_a_started_run_is_stopped_on_deactivate_and_fully_removed_on_uninstall() {
		Jobs::register( 'demo', array( 'callback' => '__return_false' ) );
		Jobs::use_runner( 'wp-cron' );
		$this->assertTrue( Jobs::start( 'demo', array( 'kind' => 'revisions' ) ) );
		\Performant\DatabaseCleanup\Core\Events::record( 'cleaned', array( 'count' => 2 ) );
		update_option( 'perfdbc_settings', array( 'revisions_keep' => 5 ), false );
		update_option( 'perfdbc_counts', array( 'revisions' => array( 'number' => 3 ) ), false );
		set_transient( 'perfdbc_ticket_revisions', array( 'user' => 1 ), 900 );

		Lifecycle::deactivate();
		Jobs::use_runner( null );

		wp_cache_flush();
		$this->assertSame( array(), $this->our_cron_hooks() );
		foreach ( array( 'perfdbc_events', 'perfdbc_settings', 'perfdbc_counts' ) as $name ) {
			$this->assertNotFalse( get_option( $name ), $name );
		}
		$this->assertSame( 'idle', Jobs::stored()['demo']['state'] );
		$this->assertFalse( Jobs::status( 'demo' )['running'] );

		Lifecycle::uninstall();

		$this->assertSame( array(), $this->rows_starting_with( 'perfdbc_' ) );
		$this->assertSame( array(), $this->rows_starting_with( '_transient_perfdbc_' ) );
		$this->assertSame( array(), $this->rows_starting_with( '_transient_timeout_perfdbc_' ) );
		$this->assertSame( array(), $this->our_cron_hooks() );
	}

	public function test_deactivate_cancels_our_action_scheduler_actions() {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded (WooCommerce stack only).' );
		}
		as_schedule_single_action( time() + 3600, 'perfdbc_job_test', array(), 'perfdbc' );
		as_schedule_single_action( time() + 3600, 'other_plugin_action', array(), 'other' );
		$this->assertNotFalse( as_next_scheduled_action( 'perfdbc_job_test', null, 'perfdbc' ) );

		Lifecycle::deactivate();

		$this->assertFalse( as_next_scheduled_action( 'perfdbc_job_test', null, 'perfdbc' ) );
		$this->assertNotFalse( as_next_scheduled_action( 'other_plugin_action', null, 'other' ) );
		as_unschedule_all_actions( 'other_plugin_action' );
	}

	public function test_uninstall_on_multisite_runs_per_site_and_respects_each_sites_keep_data() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$site_2 = self::factory()->blog->create();
		$site_3 = self::factory()->blog->create();
		update_option( 'perfdbc_settings', array( 'site' => 1 ), false );
		foreach ( array( $site_2, $site_3 ) as $site_id ) {
			switch_to_blog( $site_id );
			update_option( 'perfdbc_settings', array( 'site' => $site_id ), false );
			restore_current_blog();
		}
		switch_to_blog( $site_3 );
		update_option( 'perfdbc_keep_data', '1', false );
		restore_current_blog();

		Lifecycle::uninstall();

		wp_cache_flush();
		$this->assertSame( array(), $this->rows_starting_with( 'perfdbc_' ) );
		switch_to_blog( $site_2 );
		$this->assertSame( array(), $this->rows_starting_with( 'perfdbc_' ) );
		restore_current_blog();
		switch_to_blog( $site_3 );
		$this->assertSame( array( 'site' => $site_3 ), get_option( 'perfdbc_settings' ) );
		restore_current_blog();
	}

	public function test_network_deactivation_removes_cron_events_on_every_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$site_2 = self::factory()->blog->create();
		switch_to_blog( $site_2 );
		wp_schedule_single_event( time() + 3600, 'perfdbc_job_test' );
		update_option( 'perfdbc_settings', array( 'site' => 2 ), false );
		restore_current_blog();

		Lifecycle::deactivate( true );

		switch_to_blog( $site_2 );
		$this->assertFalse( wp_next_scheduled( 'perfdbc_job_test' ) );
		$this->assertNotFalse( get_option( 'perfdbc_settings' ) );
		restore_current_blog();
	}

	public function test_bootstrap_registers_the_deactivation_hook() {
		$this->assertNotFalse( has_action( 'deactivate_' . plugin_basename( PERFDBC_FILE ), array( Lifecycle::class, 'deactivate' ) ) );
	}
}
