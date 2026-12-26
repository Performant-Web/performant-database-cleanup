<?php
/**
 * The first-run reminder flag (SPEC §8 F4, §9 component 13).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Run;

use Performant\DatabaseCleanup\Run\Reminder;
use WP_UnitTestCase;

/**
 * Covers Reminder.
 */
class ReminderTest extends WP_UnitTestCase {

	public function test_fresh_site_is_not_done_and_mark_done_sets_it() {
		delete_option( 'perfdbc_settings' );
		$this->assertFalse( Reminder::done() );
		Reminder::mark_done();
		$this->assertTrue( Reminder::done() );
		$this->assertArrayNotHasKey( 'perfdbc_settings', wp_load_alloptions( true ) );
	}

	public function test_mark_done_keeps_the_other_settings() {
		update_option( 'perfdbc_settings', array( 'revisions_days' => 30 ), false );
		Reminder::mark_done();
		$this->assertSame( 30, get_option( 'perfdbc_settings' )['revisions_days'] );
	}
}
