<?php
/**
 * REST routes (SPEC §9 component 15).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Admin;

use Performant\DatabaseCleanup\Report\Autoload;
use Performant\DatabaseCleanup\Report\Tables;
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
}
