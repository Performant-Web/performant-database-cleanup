<?php
/**
 * Count\Ticket: the closed list, counting and the Count first check (SPEC §8 F3, F4, §12 TicketTest).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Row counts are read directly; table names come from $wpdb.

namespace Performant\DatabaseCleanup\Tests\Count;

use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Kinds\Kind;
use Performant\DatabaseCleanup\Kinds\Posts;
use Performant\DatabaseCleanup\Kinds\Revisions;
use WP_UnitTestCase;

/**
 * Covers Ticket::kinds(), kind(), create(), check() and consume().
 */
class TicketTest extends WP_UnitTestCase {

	/**
	 * Remove filters a test added.
	 */
	public function tear_down() {
		remove_all_filters( 'perfdbc_kinds' );
		remove_all_filters( 'query' );
		parent::tear_down();
	}

	/**
	 * An auto-draft $days_ago days old.
	 *
	 * @param int $days_ago Age in days.
	 */
	private function auto_draft( int $days_ago ): void {
		self::factory()->post->create(
			array(
				'post_status' => 'auto-draft',
				'post_title'  => '',
				'post_date'   => Posts::site_time( time() - $days_ago * DAY_IN_SECONDS ),
			)
		);
	}

	public function test_kinds_in_f3_order() {
		$this->assertSame(
			array( 'revisions', 'auto_drafts', 'trashed_posts', 'expired_transients', 'spam_comments', 'trashed_comments', 'orphaned_meta' ),
			array_keys( Ticket::kinds() )
		);
		$this->assertSame( Ticket::KEYS, array_keys( Ticket::kinds() ) );
		$this->assertSame( Ticket::KEYS, array_keys( Ticket::labels() ) );
	}

	public function test_filter_can_remove_orphaned_meta() {
		add_filter(
			'perfdbc_kinds',
			function ( $kinds ) {
				unset( $kinds['orphaned_meta'] );
				return $kinds;
			}
		);
		$this->assertNull( Ticket::kind( 'orphaned_meta' ) );
		$this->assertArrayNotHasKey( 'orphaned_meta', Ticket::labels() );
		$this->assertSame( 'perfdbc_unknown_kind', Ticket::create( 'orphaned_meta', 1 )->get_error_code() );
	}

	public function test_orphaned_meta_run_needs_this_users_fresh_ticket() {
		$now = time();
		$this->assertSame( 'perfdbc_count_first', Ticket::check( 'orphaned_meta', 7, $now )->get_error_code() );

		$counted = Ticket::create( 'orphaned_meta', 7, $now );
		$this->assertSame( 'orphaned_meta', $counted['kind'] );
		$this->assertSame( 7, Ticket::check( 'orphaned_meta', 7, $now + 100 )['user'] );
		$this->assertSame( 'perfdbc_count_first', Ticket::check( 'orphaned_meta', 8, $now + 100 )->get_error_code() );
		$this->assertSame( 'perfdbc_count_first', Ticket::check( 'orphaned_meta', 7, $now + 901 )->get_error_code() );
	}

	public function test_filter_can_remove_a_kind() {
		add_filter(
			'perfdbc_kinds',
			function ( $kinds ) {
				unset( $kinds['spam_comments'] );
				return $kinds;
			}
		);
		$this->assertArrayNotHasKey( 'spam_comments', Ticket::kinds() );
		$this->assertNull( Ticket::kind( 'spam_comments' ) );
		$error = Ticket::create( 'spam_comments', 1 );
		$this->assertWPError( $error );
		$this->assertSame( 'perfdbc_unknown_kind', $error->get_error_code() );
		$this->assertSame( 400, $error->get_error_data()['status'] );
	}

	public function test_filter_cannot_add_or_replace() {
		$extra = new class() extends Revisions {
			/**
			 * Another key.
			 */
			public function key(): string {
				return 'extra';
			}
		};
		$other = new class() implements Kind {
			// phpcs:disable
			public function key(): string { return 'revisions'; }
			public function label(): string { return ''; }
			public function describe(): string { return ''; }
			public function object_type(): string { return 'post'; }
			public function count( int $now, int $cap = self::CAP ): array { return array( 'number' => 0, 'bytes' => null ); }
			public function examples( int $now, int $limit = 5 ): array { return array(); }
			public function ids( int $now, int $limit ): array { return array(); }
			// phpcs:enable
		};
		add_filter(
			'perfdbc_kinds',
			function ( $kinds ) use ( $extra, $other ) {
				$kinds['extra']     = $extra;
				$kinds['revisions'] = $other;
				return $kinds;
			}
		);
		$kinds = Ticket::kinds();
		$this->assertArrayNotHasKey( 'extra', $kinds );
		$this->assertArrayNotHasKey( 'revisions', $kinds );
		$this->assertCount( 6, $kinds );
	}

	public function test_create_stores_ticket_and_counts() {
		update_option( 'perfdbc_counts', array( 'orphans' => array( 'postmeta' => 3 ) ), false );
		$this->auto_draft( 8 );
		$this->auto_draft( 9 );
		$this->auto_draft( 1 );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$now   = time();

		$result = Ticket::create( 'auto_drafts', $admin, $now );

		$this->assertSame( 2, $result['number'] );
		$this->assertSame( $now, $result['counted_at'] );
		$ticket = get_transient( 'perfdbc_ticket_auto_drafts' );
		$this->assertSame( 2, $ticket['number'] );
		$this->assertSame( $admin, $ticket['user'] );
		$this->assertSame( $now, $ticket['cutoff'] );
		$this->assertSame( $ticket['cutoff'] + 900, $ticket['expiry'] );
		$this->assertFalse( $ticket['capped'] );
		$counts = get_option( 'perfdbc_counts' );
		$this->assertSame( 2, $counts['auto_drafts']['number'] );
		$this->assertSame( $now, $counts['auto_drafts']['at'] );
		$this->assertSame( array( 'postmeta' => 3 ), $counts['orphans'] );
		$this->assertArrayNotHasKey( 'perfdbc_counts', wp_load_alloptions( true ) );
	}

	public function test_check() {
		$now = time();
		$this->assertSame( 'perfdbc_count_first', Ticket::check( 'auto_drafts', 7, $now )->get_error_code() );

		Ticket::create( 'auto_drafts', 7, $now );
		$ticket = Ticket::check( 'auto_drafts', 7, $now + 100 );
		$this->assertSame( 7, $ticket['user'] );

		$other = Ticket::check( 'auto_drafts', 8, $now + 100 );
		$this->assertWPError( $other );
		$this->assertSame( 409, $other->get_error_data()['status'] );

		$this->assertWPError( Ticket::check( 'auto_drafts', 7, $now + 901 ) );
	}

	public function test_consume() {
		Ticket::create( 'auto_drafts', 7 );
		Ticket::consume( 'auto_drafts' );
		$this->assertWPError( Ticket::check( 'auto_drafts', 7 ) );
	}

	public function test_failed_count_stores_nothing() {
		add_filter(
			'query',
			function ( $sql ) {
				return false !== strpos( $sql, 'auto-draft' ) ? 'SELECT broken FROM nowhere_perfdbc' : $sql;
			}
		);
		$wpdb_errors = $GLOBALS['wpdb']->suppress_errors( true );
		$error       = Ticket::create( 'auto_drafts', 7 );
		$GLOBALS['wpdb']->suppress_errors( $wpdb_errors );
		remove_all_filters( 'query' );
		$this->assertWPError( $error );
		$this->assertSame( 'perfdbc_count_failed', $error->get_error_code() );
		$this->assertSame( 500, $error->get_error_data()['status'] );
		$this->assertFalse( get_transient( 'perfdbc_ticket_auto_drafts' ) );
		$this->assertFalse( get_option( 'perfdbc_counts' ) );
	}

	public function test_create_writes_only_its_two_options() {
		global $wpdb;
		$this->auto_draft( 8 );
		$writes = array();
		add_filter(
			'query',
			function ( $sql ) use ( &$writes ) {
				if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql ) ) {
					$writes[] = $sql;
				}
				return $sql;
			}
		);
		Ticket::create( 'auto_drafts', 7 );
		remove_all_filters( 'query' );

		$this->assertNotEmpty( $writes );
		foreach ( $writes as $sql ) {
			$this->assertStringContainsString( $wpdb->options, $sql );
			$this->assertMatchesRegularExpression( '/perfdbc_counts|_transient_perfdbc_ticket_auto_drafts|_transient_timeout_perfdbc_ticket_auto_drafts/', $sql );
		}
	}
}
