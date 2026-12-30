<?php
/**
 * A network run needs that site's own ticket (SPEC §8 F8, Must never 3).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Network;

use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Network\Sites;
use Performant\DatabaseCleanup\Tests\Run\RunTestCase;

/**
 * Covers Sites::count() and Sites::start() against the ticket rules.
 */
class NetworkTicketTest extends RunTestCase {

	/**
	 * Site A.
	 *
	 * @var int
	 */
	private int $site_a = 0;
	/**
	 * Site B.
	 *
	 * @var int
	 */
	private int $site_b = 0;
	/**
	 * A super administrator.
	 *
	 * @var int
	 */
	private int $super = 0;

	public function set_up(): void {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; the multisite PHPUnit run covers it.' );
		}
		$this->site_a = self::factory()->blog->create();
		$this->site_b = self::factory()->blog->create();
		$this->super  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $this->super );
	}

	/**
	 * Create old auto-drafts on a site.
	 *
	 * @param int $site_id Site.
	 * @param int $n       How many.
	 */
	private function drafts_on( int $site_id, int $n ): void {
		switch_to_blog( $site_id );
		$this->auto_drafts( $n );
		restore_current_blog();
	}

	/**
	 * Auto-draft rows left on a site.
	 *
	 * @param int $site_id Site.
	 */
	private function drafts_left( int $site_id ): int {
		switch_to_blog( $site_id );
		$ids = get_posts(
			array(
				'post_status' => 'auto-draft',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		$n   = count( $ids );
		restore_current_blog();
		return $n;
	}

	public function test_no_ticket_refuses_and_deletes_nothing(): void {
		$this->drafts_on( $this->site_b, 3 );
		$result = ( new Sites() )->start( $this->site_b, 'auto_drafts', $this->super );
		$this->assertWPError( $result );
		$this->assertSame( 'perfdbc_count_first', $result->get_error_code() );
		$this->assertSame( 3, $this->drafts_left( $this->site_b ) );
	}

	public function test_old_ticket_refuses(): void {
		$this->drafts_on( $this->site_b, 3 );
		switch_to_blog( $this->site_b );
		Ticket::create( 'auto_drafts', $this->super, time() - 16 * MINUTE_IN_SECONDS );
		restore_current_blog();
		$result = ( new Sites() )->start( $this->site_b, 'auto_drafts', $this->super );
		$this->assertWPError( $result );
		$this->assertSame( 'perfdbc_count_first', $result->get_error_code() );
		$this->assertSame( 3, $this->drafts_left( $this->site_b ) );
	}

	public function test_another_super_administrators_ticket_refuses(): void {
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $other );
		$this->drafts_on( $this->site_b, 3 );
		( new Sites() )->count( $this->site_b, 'auto_drafts', $other );
		$result = ( new Sites() )->start( $this->site_b, 'auto_drafts', $this->super );
		$this->assertWPError( $result );
		$this->assertSame( 'perfdbc_count_first', $result->get_error_code() );
		$this->assertSame( 3, $this->drafts_left( $this->site_b ) );
	}

	public function test_a_ticket_deletes_no_more_than_it_counted(): void {
		$sites = new Sites();
		$this->drafts_on( $this->site_b, 50 );
		$counted = $sites->count( $this->site_b, 'auto_drafts', $this->super );
		$this->assertSame( 50, $counted['number'] );
		$this->drafts_on( $this->site_b, 30 );

		$this->assertTrue( $sites->start( $this->site_b, 'auto_drafts', $this->super ) );
		$steps = 0;
		while ( $steps < 50 && true === $sites->step( $this->site_b, 'auto_drafts', microtime( true ) + 20 ) ) {
			++$steps;
		}
		$this->assertSame( 30, $this->drafts_left( $this->site_b ) );
	}

	public function test_a_ticket_on_a_does_not_start_b(): void {
		$this->drafts_on( $this->site_a, 2 );
		$this->drafts_on( $this->site_b, 2 );
		( new Sites() )->count( $this->site_a, 'auto_drafts', $this->super );
		$result = ( new Sites() )->start( $this->site_b, 'auto_drafts', $this->super );
		$this->assertWPError( $result );
		$this->assertSame( 2, $this->drafts_left( $this->site_b ) );
	}

	public function test_a_second_start_and_the_sites_own_route_are_refused(): void {
		$sites = new Sites();
		$this->drafts_on( $this->site_b, 2 );
		$sites->count( $this->site_b, 'auto_drafts', $this->super );
		$this->assertTrue( $sites->start( $this->site_b, 'auto_drafts', $this->super ) );

		$sites->count( $this->site_b, 'auto_drafts', $this->super );
		$this->assertFalse( $sites->start( $this->site_b, 'auto_drafts', $this->super ) );

		switch_to_blog( $this->site_b );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		Ticket::create( 'auto_drafts', $admin );
		$request = new \WP_REST_Request( 'POST', '/perfdbc/v1/run' );
		$request->set_param( 'kind', 'auto_drafts' );
		$response = rest_do_request( $request );
		restore_current_blog();

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfdbc_already_running', $response->get_data()['code'] );
	}

	/**
	 * Orphaned post, comment and term meta rows on a site, one per type per call.
	 *
	 * @param int $site_id Site.
	 * @param int $n       How many of each type.
	 */
	private function orphans_on( int $site_id, int $n ): void {
		switch_to_blog( $site_id );
		for ( $i = 0; $i < $n; $i++ ) {
			$this->orphan( 'post' );
			$this->orphan( 'comment' );
			$this->orphan( 'term' );
		}
		restore_current_blog();
	}

	/**
	 * Orphaned meta rows still left on a site.
	 *
	 * @param int $site_id Site.
	 */
	private function orphans_left( int $site_id ): int {
		switch_to_blog( $site_id );
		$left = $this->orphaned_meta_left();
		restore_current_blog();
		return $left;
	}

	public function test_orphaned_meta_no_ticket_refuses_and_deletes_nothing(): void {
		$this->orphans_on( $this->site_b, 1 );
		$result = ( new Sites() )->start( $this->site_b, 'orphaned_meta', $this->super );
		$this->assertWPError( $result );
		$this->assertSame( 'perfdbc_count_first', $result->get_error_code() );
		$this->assertSame( 3, $this->orphans_left( $this->site_b ) );
	}

	public function test_orphaned_meta_old_ticket_refuses_and_deletes_nothing(): void {
		$this->orphans_on( $this->site_b, 1 );
		switch_to_blog( $this->site_b );
		Ticket::create( 'orphaned_meta', $this->super, time() - 16 * MINUTE_IN_SECONDS );
		restore_current_blog();
		$result = ( new Sites() )->start( $this->site_b, 'orphaned_meta', $this->super );
		$this->assertWPError( $result );
		$this->assertSame( 'perfdbc_count_first', $result->get_error_code() );
		$this->assertSame( 3, $this->orphans_left( $this->site_b ) );
	}

	public function test_orphaned_meta_another_super_administrators_ticket_refuses(): void {
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $other );
		$this->orphans_on( $this->site_b, 1 );
		( new Sites() )->count( $this->site_b, 'orphaned_meta', $other );
		$result = ( new Sites() )->start( $this->site_b, 'orphaned_meta', $this->super );
		$this->assertWPError( $result );
		$this->assertSame( 'perfdbc_count_first', $result->get_error_code() );
		$this->assertSame( 3, $this->orphans_left( $this->site_b ) );
	}

	public function test_orphaned_meta_ticket_deletes_no_more_than_it_counted(): void {
		$sites = new Sites();
		$this->orphans_on( $this->site_b, 2 );
		$counted = $sites->count( $this->site_b, 'orphaned_meta', $this->super );
		$this->assertSame( 6, $counted['number'] );
		$this->orphans_on( $this->site_b, 1 );

		$this->assertTrue( $sites->start( $this->site_b, 'orphaned_meta', $this->super ) );
		$steps = 0;
		while ( $steps < 50 && true === $sites->step( $this->site_b, 'orphaned_meta', microtime( true ) + 20 ) ) {
			++$steps;
		}
		$this->assertSame( 3, $this->orphans_left( $this->site_b ) );
	}
}
