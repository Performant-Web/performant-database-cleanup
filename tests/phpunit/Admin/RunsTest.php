<?php
/**
 * The run controls and Log section (SPEC §8 F4, F5, §9 component 14a).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Admin;

use Performant\DatabaseCleanup\Admin\Screen;
use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Run\Reminder;
use WP_UnitTestCase;

/**
 * Covers what Screen::render() shows of runs.
 */
class RunsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Jobs::use_runner( 'wp-cron' );
		delete_option( Jobs::OPTION );
		delete_option( Events::OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		Jobs::unschedule_all();
		Jobs::use_runner( null );
		parent::tear_down();
	}

	private function render(): string {
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	public function test_running_kind_shows_progress_and_cancel() {
		Jobs::start( 'clean_trashed_posts' );
		Jobs::set_progress( 'clean_trashed_posts', 400, 1200 );
		$html = $this->render();

		$this->assertStringContainsString( 'Removing… 400 of 1,200', $html );
		$this->assertMatchesRegularExpression( '/<progress max="1200" value="400"/', $html );
		$this->assertMatchesRegularExpression( '/class="button perfdbc-cancel" data-kind="trashed_posts"[^>]*>Cancel</', $html );
	}

	public function test_pending_job_with_no_total_says_starting() {
		Jobs::start( 'clean_trashed_posts' );
		$html = $this->render();

		$this->assertStringContainsString( 'Starting…', $html );
		$this->assertStringNotContainsString( '0 of 0', $html );
		$this->assertDoesNotMatchRegularExpression( '/<progress [^>]*value=/', $html );
	}

	public function test_reminder_always_and_box_until_done() {
		delete_option( 'perfdbc_settings' );
		$html = $this->render();
		$this->assertStringContainsString( 'Deleted trash cannot be brought back. Make a database backup first.', $html );
		$this->assertStringContainsString( 'id="perfdbc-backup"', $html );

		Reminder::mark_done();
		$html = $this->render();
		$this->assertStringContainsString( 'Deleted trash cannot be brought back.', $html );
		$this->assertStringNotContainsString( 'id="perfdbc-backup"', $html );
	}

	public function test_no_delete_button_on_opening() {
		$this->assertStringNotContainsString( 'perfdbc-delete', $this->render() );
		Jobs::start( 'clean_trashed_posts' );
		$this->assertStringNotContainsString( 'perfdbc-delete', $this->render() );
	}

	public function test_log_lists_newest_first_with_four_columns() {
		$now = time();
		update_option(
			Events::OPTION,
			array(
				array(
					'time'    => $now - 300,
					'kind'    => 'event',
					'type'    => 'run',
					'message' => 'run',
					'data'    => array(
						'kind'    => 'auto_drafts',
						'removed' => 2,
						'result'  => 'done',
					),
				),
				array(
					'time'    => $now - 100,
					'kind'    => 'failure',
					'type'    => 'run',
					'message' => 'It broke.',
					'data'    => array(
						'kind'    => 'trashed_posts',
						'removed' => 1500,
					),
				),
				array(
					'time'    => $now - 200,
					'kind'    => 'event',
					'type'    => 'run',
					'message' => 'run',
					'data'    => array(
						'kind'    => 'spam_comments',
						'removed' => 7,
						'result'  => 'cancelled',
					),
				),
			),
			false
		);
		$html = $this->render();

		$this->assertStringContainsString( '<h2>Log</h2>', $html );
		$this->assertMatchesRegularExpression( '/id="perfdbc-log-empty" hidden/', $html );
		$this->assertSame( 1, preg_match( '/id="perfdbc-log".*?<\/table>/s', $html, $m ) );
		$this->assertSame( 4, substr_count( $m[0], '<th scope="col">' ) );
		$this->assertSame( 3, substr_count( $m[0], '<tr><td>' ) );
		$this->assertMatchesRegularExpression( '/Posts in the trash.*?1,500.*?Failed.*?Spam comments.*?<td>7<\/td><td>Cancelled.*?<td>2<\/td><td>Done/s', $m[0] );
	}

	public function test_empty_log_says_so() {
		$html = $this->render();
		$this->assertStringContainsString( 'No clean-up has run yet.', $html );
		$this->assertMatchesRegularExpression( '/<table[^>]*id="perfdbc-log" hidden/', $html );
	}
}
