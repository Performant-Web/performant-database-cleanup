<?php
/**
 * Network REST routes, super administrators only (SPEC §9 component 20, v0.2 routes).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Admin;

use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Network\Overview;
use Performant\DatabaseCleanup\Network\Sites;
use Performant\DatabaseCleanup\Run\Reminder;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Network routes exist on multisite only. Their capability is manage_network_options, not manage_options,
 * so a site administrator who is not a super administrator is refused. Every site switch happens in Sites.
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
		$site   = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$kind   = array(
			'type' => 'string',
			'enum' => Ticket::KEYS,
		);
		$routes = array(
			'overview' => array(
				'GET',
				array(
					'page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
				),
			),
			'count'    => array(
				'POST',
				array(
					'site' => $site + array( 'required' => true ),
					'kind' => $kind + array( 'required' => true ),
				),
			),
			'run'      => array(
				'POST',
				array(
					'site'             => $site,
					'kind'             => $kind,
					'all'              => array( 'type' => 'boolean' ),
					'sites'            => array(
						'type'     => 'array',
						'items'    => $site,
						'maxItems' => Overview::PER_PAGE,
					),
					'backup_confirmed' => array( 'type' => 'boolean' ),
				),
			),
			'cancel'   => array( 'POST', array() ),
		);
		foreach ( $routes as $name => $route ) {
			register_rest_route(
				Rest::NAMESPACE,
				'/network/' . $name,
				array(
					'methods'             => $route[0],
					'callback'            => array( self::class, $name ),
					'permission_callback' => array( self::class, 'can_manage_network' ),
					'args'                => $route[1],
				)
			);
		}
	}

	/**
	 * One page of sites and where the queue stands. Reads only.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public static function overview( WP_REST_Request $request ): WP_REST_Response {
		$page          = ( new Overview() )->page( (int) $request['page'] );
		$page['queue'] = ( new Sites() )->queue_status();
		return new WP_REST_Response( $page );
	}

	/**
	 * Count one kind on one site, in that site's context. Deletes nothing.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function count( WP_REST_Request $request ) {
		$site   = (int) $request['site'];
		$result = ( new Sites() )->count( $site, (string) $request['kind'], get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response( array( 'site' => $site ) + $result );
	}

	/**
	 * Queue one counted site, or every counted kind of the listed sites, after the backup tick where needed.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function run( WP_REST_Request $request ) {
		$one = self::one_site_form( $request );
		if ( is_wp_error( $one ) ) {
			return $one;
		}
		$sites = new Sites();
		if ( 'running' === $sites->queue_status()['state'] ) {
			return new WP_Error( 'perfdbc_queue_running', 'A network clean-up is already running.', array( 'status' => 409 ) );
		}
		$user  = get_current_user_id();
		$found = $one
			? self::ticketed( $sites, array( (int) $request['site'] ), $user, array( (string) $request['kind'] ) )
			: self::ticketed( $sites, array_map( 'intval', $request['sites'] ), $user, Ticket::KEYS );
		if ( array() === $found['pairs'] ) {
			return $one
				? new WP_Error( 'perfdbc_count_first', 'Count first', array( 'status' => 409 ) )
				: self::nothing_counted( $found['skipped'] );
		}
		$unmarked = self::without_reminder( $sites, array_unique( array_column( $found['pairs'], 'site' ) ) );
		if ( array() !== $unmarked && true !== $request['backup_confirmed'] ) {
			return new WP_Error( 'perfdbc_backup_needed', 'Tick “I have a backup” first.', array( 'status' => 400 ) );
		}
		$result = $sites->queue( $found['pairs'], $user );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['skipped'] = array_merge( $found['skipped'], $result['skipped'] );
		if ( array() === $result['started'] ) {
			return $one
				? new WP_Error( 'perfdbc_already_running', (string) ( $result['skipped'][0]['reason'] ?? '' ), array( 'status' => 409 ) )
				: self::nothing_counted( $result['skipped'] );
		}
		foreach ( array_intersect( $unmarked, array_column( $result['started'], 'site' ) ) as $site_id ) {
			$sites->on_site( $site_id, array( Reminder::class, 'mark_done' ) );
		}
		return new WP_REST_Response( $result, 202 );
	}

	/**
	 * Which of the two forms the run request uses: true for site and kind, false for all and sites.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool|WP_Error A 400 unless exactly one form is complete.
	 */
	private static function one_site_form( WP_REST_Request $request ) {
		$one = null !== $request['site'] && null !== $request['kind'];
		$all = true === $request['all'] && is_array( $request['sites'] );
		$any = array_filter( array( $request['site'], $request['kind'], $request['all'], $request['sites'] ), static fn( $arg ): bool => null !== $arg );
		if ( $one === $all || count( $any ) !== 2 ) {
			return new WP_Error( 'rest_invalid_param', 'Send either site and kind, or all and sites.', array( 'status' => 400 ) );
		}
		return $one;
	}

	/**
	 * Stop the network queue: the running site after its current batch, the rest not run.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function cancel() {
		$result = ( new Sites() )->cancel();
		if ( is_wp_error( $result ) ) {
			return 'perfdbc_no_queue' === $result->get_error_code()
				? new WP_Error( 'perfdbc_not_running', 'Nothing is running.', array( 'status' => 409 ) )
				: $result;
		}
		return new WP_REST_Response( array( 'stopping' => true ) );
	}

	/**
	 * The site and kind pairs with a valid ticket of this user, in site id then kind order, and the sites
	 * with none.
	 *
	 * @param Sites    $sites   Sites.
	 * @param int[]    $ids     Site ids.
	 * @param int      $user_id The super administrator.
	 * @param string[] $kinds   Kind keys to look at.
	 * @return array{ pairs: list<array<string, mixed>>, skipped: list<array<string, mixed>> }
	 */
	private static function ticketed( Sites $sites, array $ids, int $user_id, array $kinds ): array {
		$ids = array_unique( $ids );
		sort( $ids );
		$out = array(
			'pairs'   => array(),
			'skipped' => array(),
		);
		foreach ( $ids as $site_id ) {
			$have = $sites->on_site(
				$site_id,
				static fn() => array_values( array_filter( $kinds, static fn( string $kind ): bool => ! is_wp_error( Ticket::check( $kind, $user_id ) ) ) )
			);
			$have = is_array( $have ) ? $have : array();
			foreach ( $have as $kind ) {
				$out['pairs'][] = array(
					'site' => $site_id,
					'kind' => $kind,
				);
			}
			if ( array() === $have ) {
				$out['skipped'][] = array(
					'site'   => $site_id,
					'kind'   => null,
					'reason' => __( 'Count first', 'performant-database-cleanup' ),
				);
			}
		}
		return $out;
	}

	/**
	 * The sites whose own first-run reminder is not yet done (SPEC §8 F4, §15 item 8).
	 *
	 * @param Sites $sites Sites.
	 * @param int[] $ids   Site ids.
	 * @return int[]
	 */
	private static function without_reminder( Sites $sites, array $ids ): array {
		return array_values(
			array_filter( $ids, static fn( int $site_id ): bool => true !== $sites->on_site( $site_id, array( Reminder::class, 'done' ) ) )
		);
	}

	/**
	 * "Delete all counted" found nothing it could start.
	 *
	 * @param array<int, array<string, mixed>> $skipped Why each site was not started.
	 */
	private static function nothing_counted( array $skipped ): WP_Error {
		return new WP_Error(
			'perfdbc_nothing_counted',
			'Nothing counted in the last 15 minutes. Count first.',
			array(
				'status'  => 409,
				'skipped' => $skipped,
			)
		);
	}

	/**
	 * Only super administrators have manage_network_options.
	 */
	public static function can_manage_network(): bool {
		return current_user_can( 'manage_network_options' );
	}
}
