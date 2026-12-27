<?php
/**
 * Job runner (CORE C5).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Core;

use Throwable;

/**
 * Runs a job in short steps on Action Scheduler when it is loaded, else WP-Cron. A step calls the job's
 * callback with a deadline; the callback returns true when more work remains and the next step is scheduled.
 * Nothing here runs on a page view: registering adds one action and no query.
 */
final class Jobs {

	public const OPTION     = 'perfdbc_jobs';
	public const LOCK       = 'perfdbc_joblock_';
	public const HOOK       = 'perfdbc_job_';
	public const GROUP      = 'perfdbc';
	public const TIME_LIMIT = 20;

	/**
	 * Registered jobs: name => array( callback, time_limit ).
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static array $jobs = array();

	/**
	 * Forced runner for tests.
	 *
	 * @var string|null
	 */
	private static ?string $forced_runner = null;

	/**
	 * Register a job: adds the action for its steps, schedules nothing.
	 *
	 * @param string               $name Job name.
	 * @param array<string, mixed> $args `callback` (callable) and `time_limit` (seconds, default 20).
	 */
	public static function register( string $name, array $args ): void {
		$args['time_limit']  = isset( $args['time_limit'] ) ? max( 1, (int) $args['time_limit'] ) : self::TIME_LIMIT;
		self::$jobs[ $name ] = $args;
		remove_all_actions( self::HOOK . $name );
		add_action(
			self::HOOK . $name,
			static function () use ( $name ): void {
				self::run_step( $name, true );
			}
		);
	}

	/**
	 * Schedule the first step and store the args.
	 *
	 * @param string               $name     Job name.
	 * @param array<string, mixed> $job_args Args the callback receives.
	 * @param bool                 $schedule False for a job a network driver steps by hand: same pending state,
	 *                                       marked `driver => network`, no step scheduled.
	 * @return bool False when the job is already pending or running.
	 */
	public static function start( string $name, array $job_args = array(), bool $schedule = true ): bool {
		if ( self::is_scheduled( $name ) || self::lock_is_fresh( $name ) || self::is_network_driven( $name ) ) {
			return false;
		}
		self::update(
			$name,
			array(
				'driver'     => $schedule ? null : 'network',
				'state'      => 'pending',
				'args'       => $job_args,
				'progress'   => null,
				'stop'       => false,
				'last_error' => null,
				'started_at' => time(),
			)
		);
		if ( $schedule ) {
			self::schedule( $name );
		}
		return true;
	}

	/**
	 * Run one step of a registered job in the current site, under the same lock as a scheduled step.
	 * Never schedules a next step.
	 *
	 * @param string     $name     Job name.
	 * @param float|null $deadline Unix time with microseconds to stop at; default is now + the job's time limit.
	 * @return bool|null True when more remains, false when the job ended, null when the lock was held.
	 */
	public static function step( string $name, ?float $deadline = null ): ?bool {
		return self::run_step( $name, false, $deadline );
	}

	/**
	 * Ask a job to stop between batches.
	 *
	 * @param string $name Job name.
	 */
	public static function request_stop( string $name ): void {
		self::update( $name, array( 'stop' => true ) );
	}

	/**
	 * Whether a stop was requested since the last start().
	 *
	 * @param string $name Job name.
	 */
	public static function stop_requested( string $name ): bool {
		return ! empty( self::state( $name )['stop'] );
	}

	/**
	 * Ask every running or pending job to stop (deactivation).
	 */
	public static function request_stop_all(): void {
		$all = self::all();
		foreach ( $all as $name => $state ) {
			if ( 'idle' !== ( $state['state'] ?? 'idle' ) ) {
				self::request_stop( (string) $name );
			}
		}
	}

	/**
	 * Mark every job idle, keeping its stop flag so a step already running stops at its next batch (deactivation).
	 */
	public static function mark_all_idle(): void {
		$all = self::all();
		foreach ( $all as $name => $state ) {
			if ( 'idle' !== ( $state['state'] ?? 'idle' ) ) {
				self::update( (string) $name, array( 'state' => 'idle' ) );
			}
		}
	}

	/**
	 * Replace a job's stored args, for a job that keeps its own state between steps.
	 *
	 * @param string               $name Job name.
	 * @param array<string, mixed> $args New args.
	 */
	public static function set_args( string $name, array $args ): void {
		self::update( $name, array( 'args' => $args ) );
	}

	/**
	 * Record progress.
	 *
	 * @param string $name  Job name.
	 * @param int    $done  Done so far.
	 * @param int    $total Total expected.
	 */
	public static function set_progress( string $name, int $done, int $total ): void {
		self::update(
			$name,
			array(
				'progress' => array(
					'done'  => $done,
					'total' => $total,
				),
			)
		);
	}

	/**
	 * Mark a job idle and clear its args and stop flag.
	 *
	 * @param string $name Job name.
	 */
	public static function finish( string $name ): void {
		self::update(
			$name,
			array(
				'state' => 'idle',
				'args'  => array(),
				'stop'  => false,
			)
		);
	}

	/**
	 * Where a job stands.
	 *
	 * @param string $name Job name.
	 * @return array<string, mixed>
	 */
	public static function status( string $name ): array {
		$state = self::state( $name );
		return array(
			'running'    => self::is_scheduled( $name ) || self::lock_is_fresh( $name ) || self::is_network_driven( $name ),
			'runner'     => self::runner(),
			'args'       => $state['args'] ?? array(),
			'progress'   => $state['progress'] ?? null,
			'last_error' => $state['last_error'] ?? null,
			'started_at' => $state['started_at'] ?? null,
		);
	}

	/**
	 * Every job's stored state with no scheduler or lock lookups: one option read. For rendering.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function stored(): array {
		return self::all();
	}

	/**
	 * Remove every pending step of ours from both runners.
	 */
	public static function unschedule_all(): void {
		foreach ( array_keys( self::cron_hooks() ) as $hook ) {
			wp_unschedule_hook( (string) $hook );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) && did_action( 'action_scheduler_init' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}

	/**
	 * Force a runner, for tests.
	 *
	 * @internal
	 * @param string|null $runner `action-scheduler`, `wp-cron` or null.
	 */
	public static function use_runner( ?string $runner ): void {
		self::$forced_runner = $runner;
	}

	/**
	 * One step: take the lock, call the callback, schedule the next step when it wants more and `$schedule` is set.
	 *
	 * @param string     $name     Job name.
	 * @param bool       $schedule Whether to schedule the next step.
	 * @param float|null $deadline Unix time with microseconds to stop at; null for now + the time limit.
	 * @return bool|null True when more remains, false when the job ended, null when no step ran.
	 */
	private static function run_step( string $name, bool $schedule, ?float $deadline = null ): ?bool {
		$job = self::$jobs[ $name ] ?? null;
		if ( null === $job || ! self::take_lock( $name, (int) $job['time_limit'] ) ) {
			return null;
		}
		$more = false;
		try {
			self::update( $name, array( 'state' => 'running' ) );
			$state = self::state( $name );
			$more  = (bool) call_user_func( $job['callback'], (array) ( $state['args'] ?? array() ), $deadline ?? microtime( true ) + (int) $job['time_limit'] );
			if ( $more ) {
				if ( $schedule ) {
					self::schedule( $name );
				}
			} else {
				self::update( $name, array( 'state' => 'idle' ) );
			}
		} catch ( Throwable $e ) {
			$more = false;
			self::update(
				$name,
				array(
					'state'      => 'idle',
					'last_error' => array(
						'text' => substr( $e->getMessage(), 0, 500 ),
						'time' => time(),
					),
				)
			);
		} finally {
			delete_option( self::LOCK . $name );
		}
		return $more;
	}

	/**
	 * Whether a job started with `$schedule = false` is still pending or running.
	 *
	 * @param string $name Job name.
	 */
	private static function is_network_driven( string $name ): bool {
		$state = self::state( $name );
		return 'network' === ( $state['driver'] ?? null ) && in_array( $state['state'] ?? '', array( 'pending', 'running' ), true );
	}

	/**
	 * Take the step lock; replace one left by a crashed step.
	 *
	 * @param string $name       Job name.
	 * @param int    $time_limit Seconds a step may take.
	 */
	private static function take_lock( string $name, int $time_limit ): bool {
		if ( add_option( self::LOCK . $name, time(), '', false ) ) {
			return true;
		}
		if ( self::lock_age( $name ) <= $time_limit + 60 ) {
			return false;
		}
		delete_option( self::LOCK . $name );
		return (bool) add_option( self::LOCK . $name, time(), '', false );
	}

	/**
	 * Seconds since the lock was taken, or PHP_INT_MAX when there is none.
	 *
	 * @param string $name Job name.
	 */
	private static function lock_age( string $name ): int {
		$taken = get_option( self::LOCK . $name );
		return false === $taken ? PHP_INT_MAX : time() - (int) $taken;
	}

	/**
	 * Whether a step holds a lock younger than its time limit + 60 s.
	 *
	 * @param string $name Job name.
	 */
	private static function lock_is_fresh( string $name ): bool {
		$limit = (int) ( self::$jobs[ $name ]['time_limit'] ?? self::TIME_LIMIT );
		return self::lock_age( $name ) <= $limit + 60;
	}

	/**
	 * Schedule one step now on the chosen runner.
	 *
	 * @param string $name Job name.
	 */
	private static function schedule( string $name ): void {
		if ( function_exists( 'as_enqueue_async_action' ) && 'action-scheduler' === self::runner() ) {
			as_enqueue_async_action( self::HOOK . $name, array(), self::GROUP );
			return;
		}
		wp_schedule_single_event( time(), self::HOOK . $name );
	}

	/**
	 * Whether a step is waiting on either runner.
	 *
	 * @param string $name Job name.
	 */
	private static function is_scheduled( string $name ): bool {
		if ( false !== wp_next_scheduled( self::HOOK . $name ) ) {
			return true;
		}
		return function_exists( 'as_has_scheduled_action' ) && did_action( 'action_scheduler_init' )
			&& as_has_scheduled_action( self::HOOK . $name, null, self::GROUP );
	}

	/**
	 * The runner in use.
	 */
	private static function runner(): string {
		if ( null !== self::$forced_runner ) {
			return self::$forced_runner;
		}
		$as_ready = function_exists( 'as_enqueue_async_action' ) && did_action( 'action_scheduler_init' );
		return $as_ready ? 'action-scheduler' : 'wp-cron';
	}

	/**
	 * Cron hooks of ours that are steps.
	 *
	 * @return array<string, true>
	 */
	private static function cron_hooks(): array {
		$hooks = array();
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( str_starts_with( (string) $hook, self::HOOK ) ) {
					$hooks[ (string) $hook ] = true;
				}
			}
		}
		return $hooks;
	}

	/**
	 * Merge changes into one job's state.
	 *
	 * @param string               $name    Job name.
	 * @param array<string, mixed> $changes New values.
	 */
	private static function update( string $name, array $changes ): void {
		$all          = self::all();
		$all[ $name ] = array_merge( (array) ( $all[ $name ] ?? array() ), $changes );
		update_option( self::OPTION, $all, false );
	}

	/**
	 * One job's stored state.
	 *
	 * @param string $name Job name.
	 * @return array<string, mixed>
	 */
	private static function state( string $name ): array {
		return (array) ( self::all()[ $name ] ?? array() );
	}

	/**
	 * Every job's stored state.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function all(): array {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}
}
