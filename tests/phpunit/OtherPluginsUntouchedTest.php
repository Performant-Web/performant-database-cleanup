<?php
/**
 * P2 / Must never 2: no write reaches another plugin's tables or a live option (SPEC §6, §7, §12).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests;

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

	private function called_from_other_plugin(): bool {
		$ours   = trailingslashit( dirname( __DIR__, 2 ) );
		$others = defined( 'WP_PLUGIN_DIR' ) ? trailingslashit( WP_PLUGIN_DIR ) : null;
		if ( null === $others ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$file = $frame['file'] ?? '';
			if ( 0 === strpos( $file, $others ) && 0 !== strpos( $file, $ours ) ) {
				return true;
			}
		}
		return false;
	}

	public function test_a_run_writes_only_to_wordpress_tables_and_expired_transient_rows() {
		global $wpdb;

		$this->build_fixture();
		$now     = time();
		$allowed = $this->expired_transient_row_names( $now );
		$this->assertCount( 4, $allowed );
		$tables = array_values( $wpdb->tables( 'all' ) );

		$this->queries = array();
		add_filter( 'query', array( $this, 'record_query' ) );
		$this->count_all_kinds( $now );
		$this->run_all_kinds( $now );
		remove_filter( 'query', array( $this, 'record_query' ) );

		$this->assertNotEmpty( $this->queries, 'The run wrote something.' );

		$failures = array();
		$listed   = array();
		foreach ( $this->queries as $query ) {
			$problem = $this->problem_with( $query['sql'], $tables, $allowed );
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
	 * @param string             $sql     The query.
	 * @param array<int, string> $tables  WordPress's tables.
	 * @param array<int, string> $allowed Option names that were expired transient rows before the run.
	 */
	private function problem_with( string $sql, array $tables, array $allowed ): ?string {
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
		return null;
	}
}
