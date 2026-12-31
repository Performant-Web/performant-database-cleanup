<?php
/**
 * A site call touches that site only (SPEC §8 F8, §12; PRINCIPLES P1, P2).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tests read the database directly.

namespace Performant\DatabaseCleanup\Tests\Network;

use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Network\Sites;
use Performant\DatabaseCleanup\Tests\Run\RunTestCase;

/**
 * Covers Sites against the rule that a request never touches two sites.
 */
class NetworkIsolationTest extends RunTestCase {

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
		foreach ( array( $this->site_a, $this->site_b ) as $site ) {
			$this->seed( $site );
		}
		switch_to_blog( get_main_site_id() );
		$this->orphan_each_type();
		restore_current_blog();
	}

	/**
	 * One orphaned meta row in each of post, comment and term meta, in the current site.
	 */
	private function orphan_each_type(): void {
		$this->orphan( 'post' );
		$this->orphan( 'comment' );
		$this->orphan( 'term' );
	}

	/**
	 * Old auto-drafts, trashed posts, spam comments and an expired transient on a site.
	 *
	 * @param int $site Site id.
	 */
	private function seed( int $site ): void {
		switch_to_blog( $site );
		$this->auto_drafts( 3 );
		$old   = gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS );
		$trash = self::factory()->post->create(
			array(
				'post_date'   => $old,
				'post_status' => 'publish',
			)
		);
		wp_trash_post( $trash );
		self::factory()->comment->create(
			array(
				'comment_approved' => 'spam',
				'comment_date_gmt' => $old,
				'comment_date'     => $old,
				'comment_post_ID'  => $trash,
			)
		);
		set_transient( 'perfdbc_iso', 'x', 60 );
		update_option( '_transient_timeout_perfdbc_iso', time() - 3600 );
		$this->orphan_each_type();
		restore_current_blog();
	}

	/**
	 * Row counts of every table of a site and of every global table.
	 *
	 * @param int $site Site id.
	 * @return array<string, int>
	 */
	private function rows( int $site ): array {
		global $wpdb;
		$tables = array_merge( array_values( $wpdb->tables( 'blog', true, $site ) ), array_values( $wpdb->tables( 'global' ) ) );
		$rows   = array();
		foreach ( $tables as $table ) {
			$rows[ $table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
		}
		return $rows;
	}

	/**
	 * Events logged on a site.
	 *
	 * @param int $site Site id.
	 */
	private function events( int $site ): int {
		switch_to_blog( $site );
		$n = count( (array) get_option( Events::OPTION, array() ) );
		restore_current_blog();
		return $n;
	}

	public function test_counting_and_running_every_kind_on_a_leaves_b_alone(): void {
		$sites     = new Sites();
		$start     = get_current_blog_id();
		$b_rows    = $this->rows( $this->site_b );
		$main_rows = $this->rows( get_main_site_id() );
		$main      = $this->events( $start );
		$b_log     = $this->events( $this->site_b );
		$a_log     = $this->events( $this->site_a );

		foreach ( Ticket::KEYS as $kind ) {
			$this->assertIsArray( $sites->count( $this->site_a, $kind, $this->super ) );
			$this->assertSame( $start, get_current_blog_id() );
			$this->assertTrue( $sites->start( $this->site_a, $kind, $this->super ) );
			$this->assertSame( $start, get_current_blog_id() );
			$steps = 0;
			while ( $steps++ < 50 && true === $sites->step( $this->site_a, $kind, microtime( true ) + 20 ) ) {
				$this->assertSame( $start, get_current_blog_id() );
			}
			$this->assertSame( $start, get_current_blog_id() );
		}

		$this->assertSame( $b_rows, $this->rows( $this->site_b ) );
		$this->assertSame( $main_rows, $this->rows( get_main_site_id() ) );
		$this->assertSame( $a_log + count( Ticket::KEYS ), $this->events( $this->site_a ) );
		$this->assertSame( $b_log, $this->events( $this->site_b ) );
		$this->assertSame( $main, $this->events( $start ) );
		switch_to_blog( $this->site_a );
		$left = $this->orphaned_meta_left();
		restore_current_blog();
		$this->assertSame( 0, $left, 'Orphaned meta left on site A after running every kind on it.' );
	}

	/**
	 * Only the chosen site's orphaned meta is counted: B's and the main site's rows are not in A's count.
	 */
	public function test_orphaned_meta_count_on_a_is_only_a(): void {
		$counted = ( new Sites() )->count( $this->site_a, 'orphaned_meta', $this->super );
		$this->assertSame( 3, $counted['number'] );
		$counted = ( new Sites() )->count( $this->site_b, 'orphaned_meta', $this->super );
		$this->assertSame( 3, $counted['number'] );
	}

	/**
	 * Running orphaned meta on A deletes A's rows only; B's and the main site's stay (SPEC F9).
	 */
	public function test_running_orphaned_meta_on_a_leaves_b_and_main_alone(): void {
		$sites     = new Sites();
		$b_rows    = $this->rows( $this->site_b );
		$main_rows = $this->rows( get_main_site_id() );
		$sites->count( $this->site_a, 'orphaned_meta', $this->super );
		$this->assertTrue( $sites->start( $this->site_a, 'orphaned_meta', $this->super ) );
		$steps = 0;
		while ( $steps++ < 50 && true === $sites->step( $this->site_a, 'orphaned_meta', microtime( true ) + 20 ) ) {
			continue;
		}
		switch_to_blog( $this->site_a );
		$left = $this->orphaned_meta_left();
		restore_current_blog();

		$this->assertSame( 0, $left );
		$this->assertSame( $b_rows, $this->rows( $this->site_b ) );
		$this->assertSame( $main_rows, $this->rows( get_main_site_id() ) );
	}

	/**
	 * Self-check for the isolation assertions: running orphaned meta on B must change B's row snapshot.
	 * If it did not, the "B is unchanged" check above could not see a deletion.
	 */
	public function test_running_orphaned_meta_on_b_changes_b(): void {
		$sites  = new Sites();
		$b_rows = $this->rows( $this->site_b );
		$sites->count( $this->site_b, 'orphaned_meta', $this->super );
		$this->assertTrue( $sites->start( $this->site_b, 'orphaned_meta', $this->super ) );
		$steps = 0;
		while ( $steps++ < 50 && true === $sites->step( $this->site_b, 'orphaned_meta', microtime( true ) + 20 ) ) {
			continue;
		}
		switch_to_blog( $this->site_b );
		$left = $this->orphaned_meta_left();
		restore_current_blog();

		$this->assertSame( 0, $left, 'Orphaned meta left on site B after running it on B.' );
		$this->assertNotSame( $b_rows, $this->rows( $this->site_b ), 'The row snapshot did not see the deletion on B.' );
	}

	/**
	 * The newest log entry of a kind and type on a site.
	 *
	 * @param int    $site Site id.
	 * @param string $kind `event` or `failure`.
	 * @param string $type Type or source, e.g. `run`.
	 * @return array<string, mixed>|null
	 */
	private function newest( int $site, string $kind, string $type ): ?array {
		switch_to_blog( $site );
		$matches = array_values(
			array_filter(
				Events::recent( 50 ),
				static fn( array $e ): bool => $kind === $e['kind'] && $type === $e['type']
			)
		);
		restore_current_blog();
		return $matches[0] ?? null;
	}

	/**
	 * A throw inside the work reaches Sites::in_site(), which restores the site and returns an error.
	 */
	public function test_on_site_turns_a_throw_into_an_error_and_restores_the_site(): void {
		$start  = get_current_blog_id();
		$result = ( new Sites() )->on_site(
			$this->site_a,
			static function (): void {
				throw new \RuntimeException( 'boom' );
			}
		);
		$this->assertWPError( $result );
		$this->assertSame( 'perfdbc_site_failed', $result->get_error_code() );
		$this->assertSame( 'boom', $result->get_error_message() );
		$this->assertSame( 500, $result->get_error_data()['status'] );
		$this->assertSame( $start, get_current_blog_id() );
		$this->assertFalse( ms_is_switched() );
	}

	public function test_the_site_is_restored_when_a_batch_throws(): void {
		$sites = new Sites();
		$start = get_current_blog_id();
		$b_log = $this->events( $this->site_b );
		$sites->count( $this->site_a, 'auto_drafts', $this->super );
		$this->assertTrue( $sites->start( $this->site_a, 'auto_drafts', $this->super ) );
		$thrower = static function (): void {
			throw new \RuntimeException( 'boom' );
		};
		add_action( 'before_delete_post', $thrower );
		$more = $sites->step( $this->site_a, 'auto_drafts', microtime( true ) + 20 );
		remove_action( 'before_delete_post', $thrower );

		$this->assertFalse( $more );
		$this->assertSame( $start, get_current_blog_id() );
		$this->assertFalse( ms_is_switched() );
		$failure = $this->newest( $this->site_a, 'failure', 'run' );
		$this->assertNotNull( $failure );
		$this->assertStringContainsString( 'RuntimeException', $failure['data']['cause'] );
		$run = $this->newest( $this->site_a, 'event', 'run' );
		$this->assertSame( 'failed', $run['data']['result'] );
		$this->assertSame( $b_log, $this->events( $this->site_b ) );
	}

	public function test_unknown_and_deleted_sites_switch_nothing(): void {
		$sites = new Sites();
		$start = get_current_blog_id();
		$gone  = self::factory()->blog->create();
		update_blog_status( $gone, 'deleted', 1 );
		foreach ( array( 999999, $gone ) as $id ) {
			$result = $sites->count( $id, 'auto_drafts', $this->super );
			$this->assertWPError( $result );
			$this->assertSame( 'perfdbc_no_site', $result->get_error_code() );
			$this->assertSame( 404, $result->get_error_data()['status'] );
		}
		$this->assertSame( $start, get_current_blog_id() );
	}

	public function test_a_call_made_while_switched_is_refused(): void {
		$this->setExpectedIncorrectUsage( 'Performant\DatabaseCleanup\Network\Sites::in_site' );
		switch_to_blog( $this->site_b );
		$result = ( new Sites() )->count( $this->site_a, 'auto_drafts', $this->super );
		restore_current_blog();
		$this->assertWPError( $result );
		$this->assertSame( 'perfdbc_switched', $result->get_error_code() );
	}
}
