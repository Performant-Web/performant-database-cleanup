<?php
/**
 * P2 / Must never 2: no write reaches another plugin's tables or a live option (SPEC §6, §7, §12).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Test code reads meta ids directly; the ids are integers.

namespace Performant\DatabaseCleanup\Tests;

use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Tests\Fixtures\OtherPluginData;
use WP_UnitTestCase;

/**
 * Records every query during the counts and the run, then checks what each one wrote.
 */
class OtherPluginsUntouchedTest extends WP_UnitTestCase {

	use OtherPluginData;

	/**
	 * Recorded queries: sql and whether another plugin's hook callback was on the stack.
	 *
	 * @var list<array{ sql: string, other_plugin: bool }>
	 */
	private $queries = array();

	public function tear_down() {
		$this->unregister_other_plugin_types();
		parent::tear_down();
	}

	public function record_query( $sql ) {
		if ( is_string( $sql ) && preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE|CREATE|OPTIMIZE)\b/i', $sql ) ) {
			$this->queries[] = array(
				'sql'          => $sql,
				'other_plugin' => $this->called_from_other_plugin(),
			);
		}
		return $sql;
	}

	/**
	 * True when a frame on the stack is in another plugin's folder. Real paths, so a symlinked or mounted checkout is ours.
	 */
	private function called_from_other_plugin(): bool {
		$ours   = $this->real_dir( dirname( __DIR__, 2 ) );
		$others = $this->real_dir( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '' );
		if ( null === $ours || null === $others ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$file = isset( $frame['file'] ) ? realpath( $frame['file'] ) : false;
			if ( false === $file ) {
				continue;
			}
			if ( 0 === strpos( $file, $others ) && 0 !== strpos( $file, $ours ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A directory's real path with a trailing slash, or null when it does not exist.
	 *
	 * @param string $path Directory.
	 */
	private function real_dir( string $path ): ?string {
		$real = realpath( $path );
		return false === $real ? null : trailingslashit( $real );
	}

	public function test_a_run_writes_only_to_wordpress_tables_and_expired_transient_rows() {
		$this->build_fixture();
		$this->assert_run_writes_are_allowed();
	}

	public function test_woocommerce_orders_and_notes_are_not_written() {
		$this->skip_without_woocommerce();
		$this->build_fixture();
		$this->build_woocommerce_fixture();
		$this->assert_run_writes_are_allowed();
	}

	/**
	 * The recorder must see a forbidden write, or the run's check passes for the wrong reason.
	 */
	public function test_the_recorder_catches_a_forbidden_write() {
		global $wpdb;

		$this->build_fixture();
		$tables  = array_values( $wpdb->tables( 'all' ) );
		$allowed = $this->expired_transient_row_names( time() );
		$meta    = $this->matched_meta_ids( time() );
		$live    = get_posts(
			array(
				'post_type'   => 'otherplugin_slide',
				'post_status' => 'publish',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		)[0];
		add_post_meta( $live, 'otherplugin_live', 'v' );

		$this->queries = array();
		add_filter( 'query', array( $this, 'record_query' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A forbidden write on purpose: the recorder must catch it.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}otherplugin_data WHERE 1=0" );
		delete_option( 'otherplugin_settings' );
		delete_post_meta( $live, 'otherplugin_live' );
		remove_filter( 'query', array( $this, 'record_query' ) );

		$problems = array();
		foreach ( $this->queries as $query ) {
			$problem = $this->problem_with( $query['sql'], $tables, $allowed, $meta );
			if ( null !== $problem ) {
				$problems[] = $problem;
			}
		}
		$this->assertCount( 3, $problems, "The recorder must report the three forbidden writes:\n" . implode( "\n", $problems ) );
		$this->assertStringContainsString( 'otherplugin_data', $problems[0] );
		$this->assertStringContainsString( 'otherplugin_settings', $problems[1] );
		$this->assertStringContainsString( $wpdb->postmeta, $problems[2] );
	}

	/**
	 * Counts and runs every kind with the recorder on, then fails on any write that is not allowed.
	 */
	private function assert_run_writes_are_allowed(): void {
		global $wpdb;

		$now     = time();
		$allowed = $this->expired_transient_row_names( $now );
		$this->assertCount( 4, $allowed );
		$tables = array_values( $wpdb->tables( 'all' ) );
		$meta   = $this->matched_meta_ids( $now );
		$this->assertCount( 2, $meta[ $wpdb->termmeta ], 'The orphaned term meta is matched.' );

		$this->queries = array();
		add_filter( 'query', array( $this, 'record_query' ) );
		$this->count_all_kinds( $now );
		$this->run_all_kinds( $now );
		remove_filter( 'query', array( $this, 'record_query' ) );

		$this->assertNotEmpty( $this->queries, 'The run wrote something.' );

		$failures = array();
		$listed   = array();
		foreach ( $this->queries as $query ) {
			$problem = $this->problem_with( $query['sql'], $tables, $allowed, $meta );
			if ( null === $problem ) {
				continue;
			}
			if ( $query['other_plugin'] ) {
				$listed[] = $problem . ' (another plugin reacting to a delete hook)';
			} else {
				$failures[] = $problem;
			}
		}
		$this->assertSame( array(), $failures, "Unexpected writes:\n" . implode( "\n", $failures ) . "\nListed, not failed:\n" . implode( "\n", $listed ) );
	}

	/**
	 * Why a write is not allowed, or null.
	 *
	 * @param string               $sql     The query.
	 * @param array<int, string>   $tables  WordPress's tables.
	 * @param array<int, string>   $allowed Option names that were expired transient rows before the run.
	 * @param array<string, int[]> $meta    Meta ids, by table, the run may delete.
	 */
	private function problem_with( string $sql, array $tables, array $allowed, array $meta ): ?string {
		global $wpdb;

		if ( preg_match( '/^\s*(ALTER|DROP|TRUNCATE|OPTIMIZE|CREATE)\b/i', $sql ) ) {
			return 'Never allowed: ' . $sql;
		}
		if ( ! preg_match( '/^\s*(?:INSERT(?:\s+IGNORE)?\s+INTO|REPLACE\s+INTO|UPDATE(?:\s+IGNORE)?|DELETE\s+FROM)\s+`?(\w+)`?/i', $sql, $m ) ) {
			return 'Cannot tell the target of: ' . $sql;
		}
		if ( ! in_array( $m[1], $tables, true ) ) {
			return "Table {$m[1]} is not WordPress's: {$sql}";
		}
		if ( $m[1] === $wpdb->options && preg_match( '/^\s*DELETE\b/i', $sql ) ) {
			if ( ! preg_match( "/`?option_name`?\s*=\s*'([^']*)'/", $sql, $n ) ) {
				return 'DELETE on options without a name: ' . $sql;
			}
			if ( ! in_array( $n[1], $allowed, true ) && 0 !== strpos( $n[1], 'perfdbc_' ) ) {
				return "Option {$n[1]} was not an expired transient: {$sql}";
			}
		}
		if ( isset( $meta[ $m[1] ] ) ) {
			return $this->meta_problem( $sql, $meta[ $m[1] ] );
		}
		return null;
	}

	/**
	 * Why a write on a meta table is not allowed, or null: only a DELETE by meta_id of a row the count matched.
	 *
	 * @param string $sql     The query.
	 * @param int[]  $allowed Meta ids of that table the run may delete.
	 */
	private function meta_problem( string $sql, array $allowed ): ?string {
		if ( ! preg_match( '/^\s*DELETE\b.*\bWHERE\s+`?meta_id`?\s*(?:=\s*\'?(\d+)\'?|IN\s*\(([\d,\s\']+)\))\s*$/is', $sql, $n ) ) {
			return 'Meta write not by meta_id: ' . $sql;
		}
		$ids = array_map( 'intval', preg_split( '/[\s,\']+/', trim( ( $n[1] ?? '' ) . ' ' . ( $n[2] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY ) );
		$bad = array_diff( $ids, $allowed );
		return array() === $bad ? null : 'Meta rows ' . implode( ', ', $bad ) . ' were not matched: ' . $sql;
	}

	/**
	 * Meta ids, by table, a run may delete: the orphans the count matched, and the meta of the posts and comments
	 * the other kinds matched (WordPress deletes those with their object).
	 *
	 * @param int $now Unix time.
	 * @return array<string, int[]>
	 */
	private function matched_meta_ids( int $now ): array {
		global $wpdb;

		$meta     = array_fill_keys( array( $wpdb->postmeta, $wpdb->commentmeta, $wpdb->termmeta ), array() );
		$posts    = array();
		$comments = array();
		$tables   = array(
			'post'    => $wpdb->postmeta,
			'comment' => $wpdb->commentmeta,
			'term'    => $wpdb->termmeta,
		);
		foreach ( Ticket::kinds() as $kind ) {
			foreach ( $kind->ids( $now, 500 ) as $id ) {
				if ( 'meta' === $kind->object_type() ) {
					list( $type, $meta_id )     = explode( ':', (string) $id, 2 );
					$meta[ $tables[ $type ] ][] = (int) $meta_id;
				} elseif ( 'post' === $kind->object_type() ) {
					$posts[] = (int) $id;
				} elseif ( 'comment' === $kind->object_type() ) {
					$comments[] = (int) $id;
				}
			}
		}
		if ( array() !== $posts ) {
			$in                      = implode( ',', $posts );
			$comments                = array_merge( $comments, array_map( 'intval', $wpdb->get_col( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID IN ({$in})" ) ) );
			$meta[ $wpdb->postmeta ] = array_merge( $meta[ $wpdb->postmeta ], array_map( 'intval', $wpdb->get_col( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id IN ({$in})" ) ) );
		}
		if ( array() !== $comments ) {
			$in                         = implode( ',', $comments );
			$meta[ $wpdb->commentmeta ] = array_merge( $meta[ $wpdb->commentmeta ], array_map( 'intval', $wpdb->get_col( "SELECT meta_id FROM {$wpdb->commentmeta} WHERE comment_id IN ({$in})" ) ) );
		}
		return $meta;
	}
}
