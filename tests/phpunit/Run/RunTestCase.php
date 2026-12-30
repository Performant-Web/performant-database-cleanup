<?php
/**
 * Shared helpers for the Cleaner tests.
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Run;

use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Kinds\Posts;
use Performant\DatabaseCleanup\Run\Cleaner;
use WP_UnitTestCase;

/**
 * Base class: WP-Cron runner, a clean log, and a way to step a run to its end.
 */
abstract class RunTestCase extends WP_UnitTestCase {

	/**
	 * Start clean on the WP-Cron runner.
	 */
	public function set_up(): void {
		parent::set_up();
		Jobs::use_runner( 'wp-cron' );
		delete_option( Jobs::OPTION );
		delete_option( Events::OPTION );
		Cleaner::hook();
		// The test runner itself may be near 80% of the small test memory limit; each test sets its own reading.
		Cleaner::use_memory_reader( static fn() => 0 );
	}

	/**
	 * Restore the runner and the memory reading.
	 */
	public function tear_down(): void {
		Jobs::unschedule_all();
		Jobs::use_runner( null );
		Cleaner::use_memory_reader( null );
		parent::tear_down();
	}

	/**
	 * Create old auto-drafts.
	 *
	 * @param int $n Count.
	 * @return int[] Ids, ascending.
	 */
	protected function auto_drafts( int $n ): array {
		$ids  = array();
		$date = Posts::site_time( time() - 10 * DAY_IN_SECONDS );
		for ( $i = 0; $i < $n; $i++ ) {
			$ids[] = self::factory()->post->create(
				array(
					'post_status' => 'auto-draft',
					'post_title'  => '',
					'post_date'   => $date,
				)
			);
		}
		return $ids;
	}

	/**
	 * Insert an orphaned meta row (its parent id does not exist) directly, as a plugin's leftovers would be.
	 *
	 * @param string $type `post`, `comment` or `term`.
	 * @param string $key  Meta key.
	 * @return int The meta_id.
	 */
	protected function orphan( string $type, string $key = 'orphan' ): int {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- A row WordPress's API cannot make: its parent is missing.
			_get_meta_table( $type ),
			array(
				$type . '_id' => 990000,
				'meta_key'    => $key, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'  => 'v', // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Whether a meta row is still in its table.
	 *
	 * @param string $type    `post`, `comment` or `term`.
	 * @param int    $meta_id The meta_id.
	 */
	protected function meta_exists( string $type, int $meta_id ): bool {
		return false !== get_metadata_by_mid( $type, $meta_id );
	}

	/**
	 * Count a kind, then start a run from the ticket.
	 *
	 * @param string $key Kind key.
	 * @return int Rows counted.
	 */
	protected function count_and_start( string $key ): int {
		$user   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$result = Ticket::create( $key, $user );
		$ticket = Ticket::check( $key, $user );
		$this->assertTrue( Cleaner::start( $ticket ) );
		return $result['number'];
	}

	/**
	 * Run one step the way the runner does: the scheduled event goes, then its action fires.
	 *
	 * @param string $key Kind key.
	 * @return bool Whether a step ran.
	 */
	protected function step( string $key ): bool {
		$hook = Jobs::HOOK . 'clean_' . $key;
		if ( false === wp_next_scheduled( $hook ) ) {
			return false;
		}
		wp_clear_scheduled_hook( $hook );
		do_action( $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Our own hook, built from the prefix.
		return true;
	}

	/**
	 * Step until no step is scheduled.
	 *
	 * @param string $key Kind key.
	 * @return int Steps taken.
	 */
	protected function step_to_end( string $key ): int {
		$steps = 0;
		while ( $steps < 50 && $this->step( $key ) ) {
			++$steps;
		}
		return $steps;
	}

	/**
	 * The run log entries.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function runs(): array {
		return array_values(
			array_filter( Events::recent( 50 ), static fn( array $e ): bool => 'run' === $e['type'] && 'event' === $e['kind'] )
		);
	}

	/**
	 * Orphaned post, comment and term meta left in the current site's tables, counted with plain SQL (not
	 * OrphanedMeta, so the test does not trust the code it checks). Object id 0 is not orphaned.
	 */
	protected function orphaned_meta_left(): int {
		global $wpdb;

		$left = 0;
		foreach (
			array(
				array( $wpdb->postmeta, 'post_id', $wpdb->posts, 'ID' ),
				array( $wpdb->commentmeta, 'comment_id', $wpdb->comments, 'comment_ID' ),
				array( $wpdb->termmeta, 'term_id', $wpdb->terms, 'term_id' ),
			) as [ $meta, $column, $parent, $key ]
		) {
			$left += (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A live count is never cached.
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i m LEFT JOIN %i p ON p.%i = m.%i WHERE p.%i IS NULL AND m.%i <> 0',
					$meta,
					$parent,
					$key,
					$column,
					$key,
					$column
				)
			);
		}
		return $left;
	}
}
