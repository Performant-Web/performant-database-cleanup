<?php
/**
 * Network REST routes, super administrators only (SPEC §9 component 20, v0.2 routes).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Admin;

use Performant\DatabaseCleanup\Network\Overview;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Network routes exist on multisite only. Their capability is manage_network_options, not manage_options,
 * so a site administrator who is not a super administrator is refused.
 */
final class NetworkRest {

	/**
	 * Hook the routes. Runs on rest_api_init only.
	 */
	public static function hook(): void {
		add_action( 'rest_api_init', array( self::class, 'register' ) );
	}

	/**
	 * Register the network routes. On a single site nothing is registered.
	 */
	public static function register(): void {
		if ( ! is_multisite() ) {
			return;
		}
		register_rest_route(
			Rest::NAMESPACE,
			'/network/overview',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'overview' ),
				'permission_callback' => array( self::class, 'can_manage_network' ),
				'args'                => array(
					'page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
				),
			)
		);
	}

	/**
	 * One page of sites. Reads only.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public static function overview( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( ( new Overview() )->page( (int) $request['page'] ) );
	}

	/**
	 * Only super administrators have manage_network_options.
	 */
	public static function can_manage_network(): bool {
		return current_user_can( 'manage_network_options' );
	}
}
