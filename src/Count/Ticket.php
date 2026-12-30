<?php
/**
 * The closed list of kinds and the count ticket a run needs (SPEC §8 F3, F4, §9 component 11).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Count;

use Performant\DatabaseCleanup\Kinds\AutoDrafts;
use Performant\DatabaseCleanup\Kinds\ExpiredTransients;
use Performant\DatabaseCleanup\Kinds\Kind;
use Performant\DatabaseCleanup\Kinds\OrphanedMeta;
use Performant\DatabaseCleanup\Kinds\Revisions;
use Performant\DatabaseCleanup\Kinds\SpamComments;
use Performant\DatabaseCleanup\Kinds\TrashedComments;
use Performant\DatabaseCleanup\Kinds\TrashedPosts;
use WP_Error;

/**
 * Counting stores a 15-minute ticket; a run is refused without a valid one ("Count first").
 */
class Ticket {

	const COUNTS_OPTION = 'perfdbc_counts';
	const TTL           = 900;

	/**
	 * The seven kind keys, so the Cleaner can register its jobs without building the kinds (no query on a page view).
	 */
	const KEYS = array( 'revisions', 'auto_drafts', 'trashed_posts', 'expired_transients', 'spam_comments', 'trashed_comments', 'orphaned_meta' );

	/**
	 * The seven kinds in F3 order, then (g). `perfdbc_kinds` can remove kinds; anything added or replaced is dropped.
	 *
	 * @return array<string, Kind>
	 */
	public static function kinds(): array {
		return self::build( Revisions::from_settings() );
	}

	/**
	 * Key => label for the seven kinds, without reading perfdbc_settings (the labels do not depend on it), so the
	 * network screen costs no query of its own (SPEC §10). Honours `perfdbc_kinds` like kinds().
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		$labels = array();
		foreach ( self::build( new Revisions( Revisions::DEFAULT_DAYS, Revisions::DEFAULT_KEEP ) ) as $key => $kind ) {
			$labels[ $key ] = $kind->label();
		}
		return $labels;
	}

	/**
	 * The closed list, filtered.
	 *
	 * @param Revisions $revisions The revisions kind to use.
	 * @return array<string, Kind>
	 */
	private static function build( Revisions $revisions ): array {
		$own = array(
			'revisions'          => $revisions,
			'auto_drafts'        => new AutoDrafts(),
			'trashed_posts'      => new TrashedPosts(),
			'expired_transients' => new ExpiredTransients(),
			'spam_comments'      => new SpamComments(),
			'trashed_comments'   => new TrashedComments(),
			'orphaned_meta'      => new OrphanedMeta(),
		);

		$filtered = apply_filters( 'perfdbc_kinds', $own );
		if ( ! is_array( $filtered ) ) {
			return array();
		}

		$kinds = array();
		foreach ( $own as $key => $kind ) {
			if ( isset( $filtered[ $key ] ) && $filtered[ $key ] === $kind ) {
				$kinds[ $key ] = $kind;
			}
		}
		return $kinds;
	}

	/**
	 * One kind from the closed list.
	 *
	 * @param string $key Kind key.
	 */
	public static function kind( string $key ): ?Kind {
		$kinds = self::kinds();
		return $kinds[ $key ] ?? null;
	}

	/**
	 * Count a kind, store its ticket and last count.
	 *
	 * @param string   $key     Kind key.
	 * @param int      $user_id The administrator counting.
	 * @param int|null $now     Unix time; defaults to now.
	 * @return array{ kind: string, number: int, bytes: int|null, capped: bool, counted_at: int }|WP_Error
	 */
	public static function create( string $key, int $user_id, ?int $now = null ) {
		$kind = self::kind( $key );
		if ( null === $kind ) {
			return new WP_Error( 'perfdbc_unknown_kind', 'Unknown kind.', array( 'status' => 400 ) );
		}

		$now = $now ?? time();
		try {
			$counted = $kind->count( $now );
		} catch ( \RuntimeException $e ) {
			return new WP_Error( 'perfdbc_count_failed', $e->getMessage(), array( 'status' => 500 ) );
		}

		$number = (int) $counted['number'];
		$bytes  = $counted['bytes'];
		$capped = $number >= Kind::CAP;

		set_transient(
			'perfdbc_ticket_' . $key,
			array(
				'kind'   => $key,
				'number' => $number,
				'cutoff' => $now,
				'user'   => $user_id,
				'expiry' => $now + self::TTL,
				'capped' => $capped,
			),
			self::TTL
		);

		$stored = get_option( self::COUNTS_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$stored[ $key ] = array(
			'number' => $number,
			'bytes'  => $bytes,
			'capped' => $capped,
			'at'     => $now,
		);
		update_option( self::COUNTS_OPTION, $stored, false );

		return array(
			'kind'       => $key,
			'number'     => $number,
			'bytes'      => $bytes,
			'capped'     => $capped,
			'counted_at' => $now,
		);
	}

	/**
	 * The stored ticket if it is this user's and unexpired, else "Count first".
	 *
	 * @param string   $key     Kind key.
	 * @param int      $user_id The administrator running.
	 * @param int|null $now     Unix time; defaults to now.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function check( string $key, int $user_id, ?int $now = null ) {
		$now    = $now ?? time();
		$ticket = get_transient( 'perfdbc_ticket_' . $key );

		if ( ! is_array( $ticket ) || ! isset( $ticket['expiry'], $ticket['user'] )
			|| (int) $ticket['expiry'] <= $now || (int) $ticket['user'] !== $user_id ) {
			return new WP_Error( 'perfdbc_count_first', 'Count first', array( 'status' => 409 ) );
		}
		return $ticket;
	}

	/**
	 * Use the ticket up, so one count starts at most one run.
	 *
	 * @param string $key Kind key.
	 */
	public static function consume( string $key ): void {
		delete_transient( 'perfdbc_ticket_' . $key );
	}
}
