<?php
/**
 * The seven clean-up jobs: delete in batches through WordPress, stop at the count (SPEC §8 F4, F5, §9 component 12).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Run;

use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Kinds\ExpiredTransients;
use Performant\DatabaseCleanup\Kinds\Kind;
use Throwable;

/**
 * One job per kind, named `clean_<kind>`. One step deletes at most one batch (500 rows), then the runner
 * schedules the next. There is no hand-written DELETE for posts, comments or meta: WordPress's own functions run.
 */
final class Cleaner {

	const MAX_BATCH       = 500;
	const META_TYPES      = array( 'post', 'comment', 'term' );
	const MEMORY_FRACTION = 0.8;

	/**
	 * Memory reader for tests: returns the share of the limit in use.
	 *
	 * @var callable|null
	 */
	private static $memory_reader = null;

	/**
	 * Register one job per kind. Registering adds an action and runs no query.
	 */
	public static function hook(): void {
		foreach ( Ticket::KEYS as $key ) {
			Jobs::register(
				self::job( $key ),
				array(
					'callback' => static fn( array $args, float $deadline ): bool => self::batch( $args, $deadline ),
				)
			);
		}
	}

	/**
	 * Start a run from a ticket that Ticket::check() returned.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @param bool                 $schedule False when a network driver steps the job (see Jobs::start()).
	 * @return bool False when that kind is already running.
	 */
	public static function start( array $ticket, bool $schedule = true ): bool {
		$key     = (string) $ticket['kind'];
		$started = Jobs::start(
			self::job( $key ),
			array(
				'kind'   => $key,
				'number' => (int) $ticket['number'],
				'cutoff' => (int) $ticket['cutoff'],
				'user'   => (int) $ticket['user'],
			),
			$schedule
		);
		if ( $started ) {
			Ticket::consume( $key );
		}
		return $started;
	}

	/**
	 * One step: delete up to one batch.
	 *
	 * @param array<string, mixed> $args     Kind, number, cutoff and user of the ticket.
	 * @param float                $deadline Unix time with microseconds to stop at.
	 * @return bool True when more work remains.
	 */
	public static function batch( array $args, float $deadline ): bool {
		$key  = (string) ( $args['kind'] ?? '' );
		$kind = Ticket::kind( $key );
		if ( null === $kind ) {
			Jobs::finish( self::job( $key ) );
			return false;
		}

		$job      = self::job( $key );
		$progress = Jobs::status( $job )['progress'];
		$done     = is_array( $progress ) ? (int) $progress['done'] : 0;
		$number   = (int) $args['number'];

		if ( Jobs::stop_requested( $job ) ) {
			return self::end( $key, $done, 'cancelled' );
		}

		$limit = min( self::batch_size(), $number - $done );
		try {
			$ids = $limit > 0 ? $kind->ids( (int) $args['cutoff'], $limit ) : array();
		} catch ( Throwable $e ) {
			return self::fail( $key, $done, 0, 'The database refused the query: ' . $e->getMessage() );
		}

		foreach ( $ids as $id ) {
			$problem = self::delete( $kind, $id );
			if ( null !== $problem ) {
				return self::fail( $key, $done, $id, $problem );
			}
			++$done;
			Jobs::set_progress( $job, $done, $number );
			if ( $done >= $number ) {
				break;
			}
			if ( microtime( true ) >= $deadline || self::memory_is_high() ) {
				return true;
			}
		}

		if ( array() === $ids || $done >= $number ) {
			return self::end( $key, $done, 'done' );
		}
		return true;
	}

	/**
	 * Replace the memory reading, for tests.
	 *
	 * @internal
	 * @param callable|null $reader Returns the share of the memory limit in use (0 to 1); null restores the real reading.
	 */
	public static function use_memory_reader( ?callable $reader ): void {
		self::$memory_reader = $reader;
	}

	/**
	 * The job name of a kind.
	 *
	 * @param string $key Kind key.
	 */
	private static function job( string $key ): string {
		return 'clean_' . $key;
	}

	/**
	 * The batch size: the filter can only lower 500.
	 */
	private static function batch_size(): int {
		/**
		 * Rows a clean-up step deletes at most. Values above 500 count as 500.
		 *
		 * @param int $size Batch size.
		 */
		$size = (int) apply_filters( 'perfdbc_batch_size', self::MAX_BATCH );
		return max( 1, min( self::MAX_BATCH, $size ) );
	}

	/**
	 * Whether memory use passed 80% of WP_MEMORY_LIMIT.
	 */
	private static function memory_is_high(): bool {
		if ( null !== self::$memory_reader ) {
			return (float) call_user_func( self::$memory_reader ) > self::MEMORY_FRACTION;
		}
		$limit = wp_convert_hr_to_bytes( (string) constant( 'WP_MEMORY_LIMIT' ) );
		return $limit > 0 && memory_get_usage( true ) > self::MEMORY_FRACTION * $limit; // "-1" means no limit.
	}

	/**
	 * Delete one row through WordPress.
	 *
	 * @param Kind       $kind The kind.
	 * @param int|string $id   Id, `<type>:<meta_id>` for meta, or the timeout option name of a transient.
	 * @return string|null Why it failed, null on success.
	 */
	private static function delete( Kind $kind, $id ): ?string {
		$type = $kind->object_type();
		try {
			if ( 'post' === $type ) {
				$ok = (bool) wp_delete_post( (int) $id, true );
			} elseif ( 'comment' === $type ) {
				$ok = (bool) wp_delete_comment( (int) $id, true );
			} elseif ( 'meta' === $type ) {
				$ok = self::delete_meta_row( (string) $id );
			} else {
				$ok = self::delete_transient_rows( (string) $id );
			}
		} catch ( Throwable $e ) {
			return self::not_deleted( $type, $id ) . ' (' . get_class( $e ) . ')';
		}
		return $ok ? null : self::not_deleted( $type, $id );
	}

	/**
	 * Delete an expired transient's two option rows. delete_option(), not delete_transient(): with an object
	 * cache the latter never reaches the database rows the count found. Only the two matched rows are touched.
	 *
	 * @param string $timeout_name The timeout row's name.
	 */
	private static function delete_transient_rows( string $timeout_name ): bool {
		$site  = 0 === strpos( $timeout_name, ExpiredTransients::SITE_PREFIX );
		$value = $site
			? '_site_transient_' . substr( $timeout_name, strlen( ExpiredTransients::SITE_PREFIX ) )
			: '_transient_' . substr( $timeout_name, strlen( ExpiredTransients::PREFIX ) );

		delete_option( $value ); // May be missing (an orphan timeout row); only the timeout row must go.
		return delete_option( $timeout_name );
	}

	/**
	 * Delete one orphaned meta row by its meta_id. Only post, comment and term meta: any other type, or an id that
	 * is not a whole number, is a failure and deletes nothing.
	 *
	 * @param string $id `<type>:<meta_id>`, as OrphanedMeta::ids() gives it.
	 */
	private static function delete_meta_row( string $id ): bool {
		$parts = explode( ':', $id, 2 );
		if ( 2 !== count( $parts ) || ! in_array( $parts[0], self::META_TYPES, true ) || ! ctype_digit( $parts[1] ) ) {
			return false;
		}
		return delete_metadata_by_mid( $parts[0], (int) $parts[1] );
	}

	/**
	 * The cause text for a row WordPress did not delete.
	 *
	 * @param string     $type Object type.
	 * @param int|string $id   Id.
	 */
	private static function not_deleted( string $type, $id ): string {
		/* translators: 1: object type (post, comment, transient, meta), 2: its id. */
		return sprintf( __( 'WordPress did not delete %1$s %2$s; a plugin or theme hooked to its deletion may have stopped it.', 'performant-database-cleanup' ), $type, $id );
	}

	/**
	 * End a run as failed, with a log entry holding the cause and the fix.
	 *
	 * @param string     $key     Kind key.
	 * @param int        $removed Rows removed so far.
	 * @param int|string $id      Row it failed on.
	 * @param string     $cause   What went wrong.
	 */
	private static function fail( string $key, int $removed, $id, string $cause ): bool {
		$fix = __( 'Deactivate other plugins one at a time and run the clean-up again, or ask their authors; nothing else was changed.', 'performant-database-cleanup' );
		Events::failure(
			'run',
			$cause . ' ' . $fix,
			array(
				'kind'    => $key,
				'removed' => $removed,
				'id'      => $id,
				'cause'   => $cause,
				'fix'     => $fix,
			)
		);
		return self::end( $key, $removed, 'failed' );
	}

	/**
	 * Write the run's log line, free the job and forget the count of rows that are gone.
	 *
	 * @param string $key    Kind key.
	 * @param int    $removed Rows removed.
	 * @param string $result `done`, `cancelled` or `failed`.
	 * @return bool Always false: no more steps.
	 */
	private static function end( string $key, int $removed, string $result ): bool {
		Events::record(
			'run',
			array(
				'kind'    => $key,
				'removed' => $removed,
				'result'  => $result,
			)
		);
		Jobs::finish( self::job( $key ) );

		$counts = get_option( Ticket::COUNTS_OPTION, array() );
		if ( is_array( $counts ) && isset( $counts[ $key ] ) ) {
			unset( $counts[ $key ] );
			update_option( Ticket::COUNTS_OPTION, $counts, false );
		}
		return false;
	}
}
