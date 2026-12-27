<?php
/**
 * Count and clean one site of a network in that site's own context (SPEC §8 F8, §9 component 18).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Network;

use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Run\Cleaner;
use Throwable;
use WP_Error;

/**
 * Every call switches to one site, does one thing with components 4 to 12, and switches back, also after an
 * error. A request never touches two sites, and a call made while already switched is refused.
 */
final class Sites {

	public const QUEUE = 'network_queue';

	/**
	 * Register the queue job. Adds one action and runs no query.
	 */
	public static function hook(): void {
		Jobs::register(
			self::QUEUE,
			array( 'callback' => static fn( array $args, float $deadline ): bool => ( new self() )->queue_step( $args, $deadline ) )
		);
	}

	/**
	 * Start a queue: each pair is started on its own site now (its ticket is checked and consumed then); the
	 * sites then run one at a time, in the order given, on the main site's runner.
	 *
	 * @param array<int, array<string, mixed>> $pairs   List of `site` and `kind`.
	 * @param int                              $user_id The super administrator running.
	 * @return array<string, mixed>|WP_Error `started` and `skipped` lists.
	 */
	public function queue( array $pairs, int $user_id ) {
		$busy = $this->in_main( static fn() => Jobs::status( self::QUEUE )['running'] );
		if ( is_wp_error( $busy ) || $busy ) {
			return is_wp_error( $busy ) ? $busy : new WP_Error( 'perfdbc_queue_running', 'A network clean-up is already running.', array( 'status' => 409 ) );
		}
		$started = array();
		$skipped = array();
		foreach ( $pairs as $pair ) {
			$one    = array(
				'site' => (int) ( $pair['site'] ?? 0 ),
				'kind' => (string) ( $pair['kind'] ?? '' ),
			);
			$result = $this->start( $one['site'], $one['kind'], $user_id );
			if ( true === $result ) {
				$started[] = $one;
			} else {
				$skipped[] = $one + array( 'reason' => $this->reason( $result ) );
			}
		}
		if ( array() !== $started ) {
			$begun = $this->in_main(
				static fn() => Jobs::start(
					self::QUEUE,
					array(
						'waiting' => $started,
						'done'    => array(),
						'skipped' => $skipped,
					)
				)
			);
			if ( true !== $begun ) {
				return is_wp_error( $begun ) ? $begun : new WP_Error( 'perfdbc_queue_running', 'A network clean-up is already running.', array( 'status' => 409 ) );
			}
		}
		return array(
			'started' => $started,
			'skipped' => $skipped,
		);
	}

	/**
	 * Cancel the queue: the site now running stops after its current batch; every site not yet run is released.
	 *
	 * @return true|WP_Error
	 */
	public function cancel() {
		$args = $this->in_main( static fn() => Jobs::status( self::QUEUE )['running'] ? Jobs::status( self::QUEUE )['args'] : null );
		if ( is_wp_error( $args ) || null === $args ) {
			return is_wp_error( $args ) ? $args : new WP_Error( 'perfdbc_no_queue', 'No network clean-up is running.', array( 'status' => 409 ) );
		}
		$waiting = array_values( (array) $args['waiting'] );
		$head    = array_shift( $waiting );
		if ( null !== $head ) {
			$this->in_site( (int) $head['site'], static fn() => Jobs::request_stop( 'clean_' . $head['kind'] ) );
		}
		foreach ( $waiting as $pair ) {
			$this->in_site( (int) $pair['site'], static fn() => Jobs::finish( 'clean_' . $pair['kind'] ) );
			$args['skipped'][] = $pair + array( 'reason' => __( 'not run (cancelled)', 'performant-database-cleanup' ) );
		}
		$args['waiting'] = null === $head ? array() : array( $head );
		return $this->in_main(
			static function () use ( $args ) {
				Jobs::request_stop( self::QUEUE );
				Jobs::set_args( self::QUEUE, $args );
				return true;
			}
		);
	}

	/**
	 * Where the queue stands: counts and ids only.
	 *
	 * @return array<string, mixed>
	 */
	public function queue_status(): array {
		$read = $this->in_main( static fn() => array( Jobs::status( self::QUEUE ), Jobs::stored()[ self::QUEUE ] ?? array() ) );
		if ( is_wp_error( $read ) ) {
			$read = array( array( 'running' => false ), array() );
		}
		$args    = (array) ( $read[0]['args'] ?? array() );
		$waiting = array_values( (array) ( $args['waiting'] ?? array() ) );
		$running = ! empty( $read[0]['running'] );
		$current = null;
		if ( $running && array() !== $waiting ) {
			$head     = $waiting[0];
			$progress = $this->in_site( (int) $head['site'], static fn() => Jobs::status( 'clean_' . $head['kind'] )['progress'] );
			$progress = is_array( $progress ) ? $progress : array();
			$current  = $head + array(
				'done'   => (int) ( $progress['done'] ?? 0 ),
				'number' => (int) ( $progress['total'] ?? 0 ),
			);
		}
		return array(
			'state'   => $running ? 'running' : 'idle',
			'current' => $current,
			'done'    => array_values( (array) ( $args['done'] ?? array() ) ),
			'skipped' => array_values( (array) ( $args['skipped'] ?? array() ) ),
			'waiting' => $running ? array_slice( $waiting, 1 ) : array(),
		);
	}

	/**
	 * One step of the queue, on the main site: work on the head site only, then record it when it ended.
	 *
	 * @param array<string, mixed> $args     The queue's stored state.
	 * @param float                $deadline Unix time with microseconds to stop at.
	 * @return bool True while pairs remain.
	 */
	public function queue_step( array $args, float $deadline ): bool {
		$waiting = array_values( (array) ( $args['waiting'] ?? array() ) );
		if ( array() === $waiting ) {
			return false;
		}
		$head = $waiting[0];
		$more = $this->step( (int) $head['site'], (string) $head['kind'], $deadline );
		if ( null === $more || true === $more ) {
			return true;
		}
		// A Cancel may have arrived during the step: build the write from the stored copy, not from $args.
		$fresh           = (array) ( Jobs::status( self::QUEUE )['args'] ?? array() );
		$fresh['done']   = array_values( (array) ( $fresh['done'] ?? array() ) );
		$fresh['done'][] = is_wp_error( $more ) ? $this->failed_pair( $head, $more->get_error_message() ) : $this->ended( $head );
		$fresh_waiting   = array_values( (array) ( $fresh['waiting'] ?? array() ) );
		if ( array() !== $fresh_waiting && $fresh_waiting[0] === $head ) {
			array_shift( $fresh_waiting );
		}
		$stopped          = Jobs::stop_requested( self::QUEUE );
		$fresh['waiting'] = $stopped ? array() : $fresh_waiting;
		Jobs::set_args( self::QUEUE, $fresh );
		return ! $stopped && array() !== $fresh_waiting;
	}

	/**
	 * A pair that failed before its run could end.
	 *
	 * @param array<string, mixed> $pair  Site and kind.
	 * @param string               $cause What went wrong.
	 * @return array<string, mixed>
	 */
	private function failed_pair( array $pair, string $cause ): array {
		$this->in_site( (int) $pair['site'], static fn() => Jobs::finish( 'clean_' . $pair['kind'] ) );
		return $pair + array(
			'result'  => 'failed',
			'removed' => 0,
			'cause'   => $cause,
		);
	}

	/**
	 * The result of a site's run, from its newest log lines.
	 *
	 * @param array<string, mixed> $pair Site and kind.
	 * @return array<string, mixed>
	 */
	private function ended( array $pair ): array {
		$lines = $this->in_site( (int) $pair['site'], static fn() => Events::recent( 2 ) );
		$lines = is_array( $lines ) ? $lines : array();
		$last  = (array) ( $lines[0]['data'] ?? array() );
		$out   = $pair + array(
			'result'  => (string) ( $last['result'] ?? 'failed' ),
			'removed' => (int) ( $last['removed'] ?? 0 ),
		);
		if ( 'failed' === $out['result'] ) {
			$why          = (array) ( $lines[1]['data'] ?? array() );
			$out['cause'] = (string) ( $why['cause'] ?? '' );
			$out['fix']   = (string) ( $why['fix'] ?? '' );
		}
		return $out;
	}

	/**
	 * Why a pair was not started.
	 *
	 * @param bool|WP_Error $result What start() returned.
	 */
	private function reason( $result ): string {
		if ( ! is_wp_error( $result ) ) {
			return __( 'Already running', 'performant-database-cleanup' );
		}
		return 'perfdbc_count_first' === $result->get_error_code() ? __( 'Count first', 'performant-database-cleanup' ) : $result->get_error_message();
	}

	/**
	 * Run a callback with the main site current, for the queue's own state.
	 *
	 * @param callable $work What to do there.
	 * @return mixed
	 */
	private function in_main( callable $work ) {
		if ( ms_is_switched() ) {
			_doing_it_wrong( __METHOD__, 'A queue call cannot be made while another site is current.', '0.2.0' );
			return new WP_Error( 'perfdbc_switched', 'Another site is current.', array( 'status' => 500 ) );
		}
		switch_to_blog( get_main_site_id() );
		try {
			return $work();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Count one kind on one site: the site's ticket and stored count.
	 *
	 * @param int    $site_id Site id.
	 * @param string $kind    Kind key.
	 * @param int    $user_id The super administrator counting.
	 * @return array<string, mixed>|WP_Error
	 */
	public function count( int $site_id, string $kind, int $user_id ) {
		return $this->in_site(
			$site_id,
			static fn() => Ticket::create( $kind, $user_id )
		);
	}

	/**
	 * Start one site's clean-up job from its ticket, without scheduling a step on the site's own runner.
	 *
	 * @param int    $site_id Site id.
	 * @param string $kind    Kind key.
	 * @param int    $user_id The super administrator running.
	 * @return bool|WP_Error False when that kind is already pending or running on the site.
	 */
	public function start( int $site_id, string $kind, int $user_id ) {
		return $this->in_site(
			$site_id,
			static function () use ( $kind, $user_id ) {
				$ticket = Ticket::check( $kind, $user_id );
				if ( is_wp_error( $ticket ) ) {
					return $ticket;
				}
				return Cleaner::start( $ticket, false );
			}
		);
	}

	/**
	 * Run one step of one site's job with that site current.
	 *
	 * @param int    $site_id  Site id.
	 * @param string $kind     Kind key.
	 * @param float  $deadline Unix time with microseconds to stop at.
	 * @return bool|WP_Error|null True when more remains, false when it ended, null when the lock was held.
	 */
	public function step( int $site_id, string $kind, float $deadline ) {
		return $this->in_site(
			$site_id,
			static fn() => Jobs::step( 'clean_' . $kind, $deadline )
		);
	}

	/**
	 * Run a short read or write of one site's own state with that site current (the REST routes' checks).
	 *
	 * @param int      $site_id Site id.
	 * @param callable $work    What to do there.
	 * @return mixed The callback's answer, or a WP_Error for an unknown site.
	 */
	public function on_site( int $site_id, callable $work ) {
		return $this->in_site( $site_id, $work );
	}

	/**
	 * Run a callback with a site current, and restore the starting site afterwards.
	 *
	 * @param int      $site_id Site id.
	 * @param callable $work    What to do there.
	 * @return mixed
	 */
	private function in_site( int $site_id, callable $work ) {
		if ( ms_is_switched() ) {
			_doing_it_wrong( __METHOD__, 'A site call cannot be made while another site is current.', '0.2.0' );
			return new WP_Error( 'perfdbc_switched', 'Another site is current.', array( 'status' => 500 ) );
		}
		$site = is_multisite() ? get_site( $site_id ) : null;
		if ( null === $site || $site->deleted ) {
			return new WP_Error( 'perfdbc_no_site', 'No such site.', array( 'status' => 404 ) );
		}

		switch_to_blog( $site_id );
		try {
			return $work();
		} catch ( Throwable $e ) {
			return new WP_Error( 'perfdbc_site_failed', $e->getMessage(), array( 'status' => 500 ) );
		} finally {
			restore_current_blog();
		}
	}
}
