<?php
/**
 * Deactivation and uninstall (SPEC §14, F6).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup;

use Performant\DatabaseCleanup\Core\Jobs;

/**
 * Deactivation stops our background work and keeps every row; uninstall removes every row and event of ours,
 * per site, unless that site's owner chose to keep the data. Only names starting with `perfdbc_` are touched.
 */
final class Lifecycle {

	public const PREFIX           = 'perfdbc_';
	public const AS_GROUP         = 'perfdbc';
	public const KEEP_DATA_OPTION = 'perfdbc_keep_data';

	/**
	 * The count kinds; each has a ticket transient `perfdbc_ticket_<kind>` (SPEC F3).
	 */
	private const TICKET_KINDS = array( 'revisions', 'auto_drafts', 'trashed_posts', 'expired_transients', 'spam_comments', 'trashed_comments' );

	private const SITES_PER_PAGE = 100;

	/**
	 * Deactivation hook: stop our cron events and Action Scheduler actions and mark runs idle; keep settings, counts and the log.
	 *
	 * @param bool $network_wide Whether the plugin is being network-deactivated.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			self::for_each_site( array( self::class, 'stop_work' ) );
			return;
		}
		self::stop_work();
	}

	/**
	 * Uninstall: for every site, remove our events, options and transients unless that site keeps its data.
	 */
	public static function uninstall(): void {
		if ( is_multisite() ) {
			self::for_each_site( array( self::class, 'uninstall_site' ) );
			return;
		}
		self::uninstall_site();
	}

	/**
	 * Stop every run on the current site: stop flag set, marked idle (no phantom progress after reactivating),
	 * and every pending WP-Cron hook and Action Scheduler action of ours removed.
	 */
	public static function stop_work(): void {
		Jobs::request_stop_all();
		Jobs::mark_all_idle();
		self::unschedule_steps();
	}

	/**
	 * Remove every pending step and event of ours on the current site; change no option.
	 */
	private static function unschedule_steps(): void {
		Jobs::unschedule_all();
		foreach ( self::our_cron_hooks() as $hook ) {
			wp_unschedule_hook( $hook );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::AS_GROUP );
		}
	}

	/**
	 * Uninstall for the current site.
	 */
	public static function uninstall_site(): void {
		if ( '1' === get_option( self::KEEP_DATA_OPTION ) ) {
			// A deleted plugin must not leave work scheduled, even when its data stays.
			self::unschedule_steps();
			return;
		}
		self::stop_work();
		self::remove_scheduler_rows();
		foreach ( array( self::PREFIX, '_transient_' . self::PREFIX, '_transient_timeout_' . self::PREFIX ) as $prefix ) {
			foreach ( self::option_names_starting_with( $prefix ) as $name ) {
				delete_option( $name );
			}
		}
		// The object-cache copy, when a persistent cache keeps transients out of the options table.
		foreach ( self::TICKET_KINDS as $kind ) {
			delete_transient( self::PREFIX . 'ticket_' . $kind );
		}
	}

	/**
	 * Delete our Action Scheduler actions (any status, with their logs) and our group row on the current site.
	 * Only rows in our group `perfdbc` are touched; nothing happens when Action Scheduler is not running,
	 * as it then has no store to ask and nothing of ours is scheduled in it.
	 */
	private static function remove_scheduler_rows(): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! did_action( 'action_scheduler_init' ) ) {
			return;
		}
		$ids = as_get_scheduled_actions(
			array(
				'group'    => self::AS_GROUP,
				'per_page' => -1,
			),
			'ids'
		);
		// Called by name: Action Scheduler is not ours to depend on, and may not be installed.
		$store = is_callable( array( 'ActionScheduler', 'store' ) ) ? call_user_func( array( 'ActionScheduler', 'store' ) ) : null;
		foreach ( (array) $ids as $id ) {
			if ( is_object( $store ) && method_exists( $store, 'delete_action' ) ) {
				$store->delete_action( (string) $id );
			}
		}
		global $wpdb;
		// Action Scheduler has no call to remove a group; this is our own row, in its table for this site.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'actionscheduler_groups', array( 'slug' => self::AS_GROUP ) );
	}

	/**
	 * Run a callback on every site of the network, in pages, switched to that site.
	 *
	 * @param callable $callback Called with no arguments while switched to each site.
	 */
	private static function for_each_site( callable $callback ): void {
		$offset = 0;
		do {
			$site_ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => self::SITES_PER_PAGE,
					'offset'  => $offset,
					'orderby' => 'id',
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				$callback();
				restore_current_blog();
			}
			$offset   += self::SITES_PER_PAGE;
			$full_page = count( $site_ids ) === self::SITES_PER_PAGE;
		} while ( $full_page );
	}

	/**
	 * Hooks in the current site's cron array that start with our prefix.
	 *
	 * @return string[]
	 */
	private static function our_cron_hooks(): array {
		$hooks = array();
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( str_starts_with( (string) $hook, self::PREFIX ) ) {
					$hooks[ (string) $hook ] = true;
				}
			}
		}
		return array_keys( $hooks );
	}

	/**
	 * Option names on the current site starting with the given prefix (escaped, so `_` is literal).
	 *
	 * @param string $prefix The name prefix.
	 * @return string[]
	 */
	private static function option_names_starting_with( string $prefix ): array {
		global $wpdb;
		// One indexed query on option_name at uninstall time only; no cache applies to a LIKE scan.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		return array_map( 'strval', (array) $names );
	}
}
