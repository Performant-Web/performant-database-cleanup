<?php
/**
 * REST routes (SPEC §9 component 15).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Admin;

use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Kinds\Revisions;
use Performant\DatabaseCleanup\Report\Autoload;
use Performant\DatabaseCleanup\Report\Orphans;
use Performant\DatabaseCleanup\Report\Tables;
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
						'enum'     => array( 'revisions', 'auto_drafts', 'trashed_posts', 'expired_transients', 'spam_comments', 'trashed_comments', 'orphans' ),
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
