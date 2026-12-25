<?php
/**
 * Event log (CORE C6).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Core;

/**
 * A small log in one option (autoload off): 180 days, newest 500 entries. Data holds scalars only, never
 * a title, content or user name (SPEC §13).
 */
final class Events {

	public const OPTION         = 'perfdbc_events';
	public const RETENTION_DAYS = 180;
	public const MAX_ENTRIES    = 500;

	/**
	 * Record an event.
	 *
	 * @param string               $type Short type key, e.g. `cleaned`.
	 * @param array<string, mixed> $data Scalars only: counts, kind keys, ids, results.
	 */
	public static function record( string $type, array $data = array() ): void {
		self::add( 'event', $type, $type, $data );
	}

	/**
	 * Record a failure with its cause and fix as the message.
	 *
	 * @param string               $source  Where it failed, e.g. a job name.
	 * @param string               $message What went wrong and what to do.
	 * @param array<string, mixed> $data    Scalars only.
	 */
	public static function failure( string $source, string $message, array $data = array() ): void {
		self::add( 'failure', $source, $message, $data );
	}

	/**
	 * The newest entries, newest first.
	 *
	 * @param int $limit How many.
	 * @return array<int, array<string, mixed>>
	 */
	public static function recent( int $limit = 20 ): array {
		$entries = array_reverse( self::all() );
		usort(
			$entries,
			static fn( array $a, array $b ): int => (int) $b['time'] <=> (int) $a['time']
		);
		return array_slice( $entries, 0, max( 0, $limit ) );
	}

	/**
	 * Append one entry, then drop the old and the surplus.
	 *
	 * @param string               $kind    `event` or `failure`.
	 * @param string               $type    Type or source.
	 * @param string               $message Message.
	 * @param array<string, mixed> $data    Scalars only.
	 */
	private static function add( string $kind, string $type, string $message, array $data ): void {
		$entries   = self::all();
		$entries[] = array(
			'time'    => time(),
			'kind'    => $kind,
			'type'    => $type,
			'message' => $message,
			'data'    => array_filter( $data, 'is_scalar' ),
		);
		$oldest    = time() - self::RETENTION_DAYS * DAY_IN_SECONDS;
		$entries   = array_values(
			array_filter( $entries, static fn( array $e ): bool => (int) $e['time'] >= $oldest )
		);
		usort(
			$entries,
			static fn( array $a, array $b ): int => (int) $a['time'] <=> (int) $b['time']
		);
		update_option( self::OPTION, array_slice( $entries, -self::MAX_ENTRIES ), false );
	}

	/**
	 * Every stored entry.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function all(): array {
		$entries = get_option( self::OPTION, array() );
		return is_array( $entries ) ? array_values( $entries ) : array();
	}
}
