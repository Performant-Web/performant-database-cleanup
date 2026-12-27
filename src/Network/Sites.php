<?php
/**
 * Count and clean one site of a network in that site's own context (SPEC §8 F8, §9 component 18).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Network;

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
