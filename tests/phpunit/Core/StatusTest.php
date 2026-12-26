<?php
/**
 * The status header (CORE C3).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Core;

use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Core\Status;
use Performant\DatabaseCleanup\Report\Autoload;
use Performant\DatabaseCleanup\Report\Tables;
use WP_UnitTestCase;

/**
 * Covers Status::lines().
 */
class StatusTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Autoload::reset();
		Tables::forget();
	}

	public function tear_down() {
		Autoload::reset();
		Tables::forget();
		parent::tear_down();
	}

	private function fail_run( string $kind ): void {
		$data = array(
			'kind'  => $kind,
			'cause' => 'Cause.',
			'fix'   => 'Fix.',
		);
		Events::failure( 'run', 'Cause. Fix.', $data );
		Events::record(
			'run',
			array(
				'kind'    => $kind,
				'removed' => 1,
				'result'  => 'failed',
			)
		);
	}

	public function test_no_problem_is_one_green_line() {
		$lines = Status::lines();
		$this->assertCount( 1, $lines );
		$this->assertSame( 'green', $lines[0]['level'] );
		$this->assertSame( 'Nothing needs your attention.', $lines[0]['cause'] );
	}

	public function test_autoload_over_the_limit_is_amber() {
		add_filter( 'site_status_autoloaded_options_size_limit', static fn() => 1 );
		$lines = Status::lines();
		$this->assertSame( 'amber', $lines[0]['level'] );
		$this->assertSame( 'https://performantweb.com/guides/database-cleanup-autoload', $lines[0]['link'] );
	}

	public function test_unreadable_table_sizes_are_amber() {
		$break = static fn( $sql ) => str_contains( $sql, 'information_schema' ) ? 'SELECT FROM WHERE' : $sql;
		add_filter( 'query', $break );
		$lines = Status::lines();
		remove_filter( 'query', $break );
		$this->assertSame( 'amber', $lines[0]['level'] );
		$this->assertStringEndsWith( 'database-cleanup-table-sizes', $lines[0]['link'] );
	}

	public function test_a_failed_run_is_red_and_first_until_a_later_run_is_done() {
		add_filter( 'site_status_autoloaded_options_size_limit', static fn() => 1 );
		$this->fail_run( 'trashed_posts' );

		$lines = Status::lines();
		$this->assertSame( 'red', $lines[0]['level'] );
		$this->assertSame( 'amber', $lines[1]['level'] );
		$this->assertStringContainsString( 'Cause.', $lines[0]['cause'] );
		$this->assertSame( 'Fix.', $lines[0]['fix'] );
		$this->assertStringEndsWith( 'database-cleanup-run-failed', $lines[0]['link'] );

		Events::record(
			'run',
			array(
				'kind'    => 'trashed_posts',
				'removed' => 2,
				'result'  => 'done',
			)
		);
		$this->assertNotContains( 'red', wp_list_pluck( Status::lines(), 'level' ) );
	}

	public function test_a_cancelled_run_clears_red() {
		$this->fail_run( 'trashed_posts' );
		$this->assertSame( 'red', Status::lines()[0]['level'] );

		Events::record(
			'run',
			array(
				'kind'    => 'trashed_posts',
				'removed' => 0,
				'result'  => 'cancelled',
			)
		);
		$this->assertNotContains( 'red', wp_list_pluck( Status::lines(), 'level' ) );
	}
}
