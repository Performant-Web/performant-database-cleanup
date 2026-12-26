<?php
/**
 * REST routes (SPEC §9 component 15).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Admin;

use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Kinds\Revisions;
use Performant\DatabaseCleanup\Report\Autoload;
use Performant\DatabaseCleanup\Report\Orphans;
use Performant\DatabaseCleanup\Report\Tables;
use Performant\DatabaseCleanup\Run\Cleaner;
use Performant\DatabaseCleanup\Run\Reminder;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Every route checks manage_options; core checks the nonce for cookie requests.
 */
final class Rest {

	public const NAMESPACE = 'perfdbc/v1';

	/**
	 * Hook the routes. Runs on rest_api_init only.
	 */
	public static function hook(): void {
		add_action( 'rest_api_init', array( self::class, 'register' ) );
	}

	/**
	 * Register the routes.
	 */
	public static function register(): void {
		register_rest_route(
			self::NAMESPACE,
			'/report',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'report' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/count',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'count' ),
				'permission_callback' => array( self::class, 'can_manage' ),
				'args'                => array(
					'kind'           => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array_merge( Ticket::KEYS, array( 'orphans' ) ),
					),
					'revisions_days' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => Revisions::MAX_DAYS,
					),
					'revisions_keep' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => Revisions::MAX_KEEP,
					),
				),
			)
		);
		$kind_arg = array(
			'kind' => array(
				'type'     => 'string',
				'required' => true,
				'enum'     => Ticket::KEYS,
			),
		);
		foreach ( array( 'run', 'cancel' ) as $route ) {
			register_rest_route(
				self::NAMESPACE,
				'/' . $route,
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, $route ),
					'permission_callback' => array( self::class, 'can_manage' ),
					'args'                => 'run' === $route
						? $kind_arg + array( 'backup_confirmed' => array( 'type' => 'boolean' ) )
						: $kind_arg,
				)
			);
		}
		register_rest_route(
			self::NAMESPACE,
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'status' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);
	}

	/**
	 * Start a run from a valid count ticket.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function run( WP_REST_Request $request ) {
		$key = (string) $request['kind'];
		if ( null === Ticket::kind( $key ) ) {
			return new \WP_Error( 'perfdbc_unknown_kind', 'Unknown kind.', array( 'status' => 400 ) );
		}
		$ticket = Ticket::check( $key, get_current_user_id() );
		if ( is_wp_error( $ticket ) ) {
			return $ticket;
		}
		if ( self::is_running( $key ) ) {
			return new \WP_Error( 'perfdbc_already_running', 'A clean-up of this kind is already running.', array( 'status' => 409 ) );
		}
		$first = ! Reminder::done();
		if ( $first && true !== $request['backup_confirmed'] ) {
			return new \WP_Error( 'perfdbc_backup_needed', 'Tick “I have a backup” first.', array( 'status' => 400 ) );
		}
		if ( ! Cleaner::start( $ticket ) ) {
			return new \WP_Error( 'perfdbc_already_running', 'A clean-up of this kind is already running.', array( 'status' => 409 ) );
		}
		if ( $first ) {
			Reminder::mark_done();
		}
		return new WP_REST_Response(
			array(
				'kind'   => $key,
				'number' => (int) $ticket['number'],
				'capped' => ! empty( $ticket['capped'] ),
			),
			202
		);
	}

	/**
	 * Ask a running clean-up to stop after its current batch.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function cancel( WP_REST_Request $request ) {
		$key = (string) $request['kind'];
		if ( ! self::is_running( $key ) ) {
			return new \WP_Error( 'perfdbc_not_running', 'Nothing is running for this kind.', array( 'status' => 409 ) );
		}
		Jobs::request_stop( 'clean_' . $key );
		return new WP_REST_Response(
			array(
				'kind'     => $key,
				'stopping' => true,
			)
		);
	}

	/**
	 * Progress of each kind and the newest run log lines. Counts only.
	 */
	public static function status(): WP_REST_Response {
		$runs = array();
		foreach ( array_keys( Ticket::kinds() ) as $key ) {
			$job          = 'clean_' . $key;
			$state        = Jobs::status( $job );
			$progress     = is_array( $state['progress'] ) ? $state['progress'] : array();
			$error        = $state['last_error'];
			$runs[ $key ] = array(
				'running'    => (bool) $state['running'],
				'done'       => (int) ( $progress['done'] ?? 0 ),
				'total'      => (int) ( $progress['total'] ?? 0 ),
				'stopping'   => Jobs::stop_requested( $job ),
				'last_error' => is_array( $error ) ? (string) ( $error['text'] ?? '' ) : null,
			);
		}

		$log = array();
		foreach ( Events::recent( 100 ) as $entry ) {
			if ( 'run' !== $entry['type'] ) {
				continue;
			}
			$data  = (array) $entry['data'];
			$log[] = array(
				'time'    => gmdate( 'c', (int) $entry['time'] ),
				'date'    => (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['time'] ),
				'kind'    => (string) ( $data['kind'] ?? '' ),
				'removed' => (int) ( $data['removed'] ?? 0 ),
				'result'  => 'failure' === $entry['kind'] ? 'failed' : (string) ( $data['result'] ?? '' ),
			);
			if ( count( $log ) >= 20 ) {
				break;
			}
		}
		return new WP_REST_Response(
			array(
				'runs' => $runs,
				'log'  => $log,
			)
		);
	}

	/**
	 * Whether a clean-up of this kind is pending or running.
	 *
	 * @param string $key Kind key.
	 */
	private static function is_running( string $key ): bool {
		return (bool) Jobs::status( 'clean_' . $key )['running'];
	}

	/**
	 * Whether the current user may use the routes.
	 */
	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Tables, autoload and the stored counts. Never a fresh count (F2).
	 */
	public static function report(): WP_REST_Response {
		$counts = get_option( 'perfdbc_counts', array() );
		return new WP_REST_Response(
			array(
				'tables'   => Tables::read(),
				'autoload' => Autoload::read(),
				'counts'   => empty( $counts ) ? (object) array() : $counts,
			)
		);
	}

	/**
	 * Count one kind (or the orphans). Deletes nothing; a kind's count also leaves its ticket.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public static function count( WP_REST_Request $request ) {
		$key = (string) $request['kind'];
		if ( 'orphans' === $key ) {
			return self::count_orphans();
		}
		if ( null === Ticket::kind( $key ) ) {
			return new \WP_Error( 'perfdbc_unknown_kind', 'Unknown kind.', array( 'status' => 400 ) );
		}
		if ( 'revisions' === $key ) {
			self::save_revision_settings( $request );
		}
		$result = Ticket::create( $key, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$kind               = Ticket::kind( $key );
		$result['examples'] = $kind->examples( $result['counted_at'] );
		$result['notice']   = method_exists( $kind, 'notice' ) ? $kind->notice( $result['number'] ) : null;
		return new WP_REST_Response( $result );
	}

	/**
	 * Store the two revision settings when the request carries them.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	private static function save_revision_settings( WP_REST_Request $request ): void {
		$given = array_filter(
			array(
				'revisions_days' => $request['revisions_days'],
				'revisions_keep' => $request['revisions_keep'],
			),
			static fn( $value ) => null !== $value
		);
		if ( empty( $given ) ) {
			return;
		}
		$settings = get_option( Revisions::OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();
		update_option( Revisions::OPTION, array_merge( $settings, array_map( 'intval', $given ) ), false );
	}

	/**
	 * Count the orphaned meta rows. No ticket: orphans are never run.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	private static function count_orphans() {
		$entry = Orphans::count_and_store();
		if ( is_wp_error( $entry ) ) {
			$entry->add_data( array( 'status' => 500 ) );
			return $entry;
		}
		$capped = array();
		foreach ( array( 'postmeta', 'commentmeta', 'termmeta' ) as $name ) {
			$capped[ $name ] = Orphans::is_capped( $entry[ $name ] );
		}
		return new WP_REST_Response(
			array(
				'kind'        => 'orphans',
				'postmeta'    => $entry['postmeta'],
				'commentmeta' => $entry['commentmeta'],
				'termmeta'    => $entry['termmeta'],
				'capped'      => $capped,
				'counted_at'  => $entry['at'],
			)
		);
	}
}
