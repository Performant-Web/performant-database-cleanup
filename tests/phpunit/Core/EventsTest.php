<?php
/**
 * The event log (CORE C6).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Core;

use Performant\DatabaseCleanup\Core\Events;
use WP_UnitTestCase;

/**
 * Covers Events.
 */
class EventsTest extends WP_UnitTestCase {

	/**
	 * An entry 181 days old is dropped on the next write.
	 */
	public function test_old_entries_are_dropped(): void {
		update_option(
			Events::OPTION,
			array(
				array(
					'time'    => time() - 181 * DAY_IN_SECONDS,
					'kind'    => 'event',
					'type'    => 'old',
					'message' => 'old',
					'data'    => array(),
				),
			),
			false
		);
		Events::record( 'new', array( 'count' => 3 ) );
		$types = wp_list_pluck( Events::recent( 10 ), 'type' );
		$this->assertSame( array( 'new' ), $types );
	}

	/**
	 * 505 writes keep the newest 500; recent() is newest first.
	 */
	public function test_cap_and_order(): void {
		$base = time() - 1000;
		$rows = array();
		for ( $i = 0; $i < 505; $i++ ) {
			$rows[] = array(
				'time'    => $base + $i,
				'kind'    => 'event',
				'type'    => 't' . $i,
				'message' => 't',
				'data'    => array(),
			);
		}
		update_option( Events::OPTION, array_slice( $rows, 0, 4 ), false );
		foreach ( array_slice( $rows, 4 ) as $row ) {
			$stored   = get_option( Events::OPTION );
			$stored[] = $row;
			update_option( Events::OPTION, $stored, false );
		}
		Events::record( 'last' );
		$this->assertCount( 500, get_option( Events::OPTION ) );
		$recent = Events::recent( 5 );
		$this->assertSame( 'last', $recent[0]['type'] );
		$this->assertSame( 't504', $recent[1]['type'] );
		$this->assertCount( 5, $recent );
	}

	/**
	 * Failures carry the message; non-scalar data is dropped.
	 */
	public function test_failure_and_scalar_data(): void {
		$data = array(
			'ok'  => 1,
			'bad' => array( 'x' ),
		);
		Events::failure( 'cleaner', 'Fix it.', $data );
		$entry = Events::recent( 1 )[0];
		$this->assertSame( 'failure', $entry['kind'] );
		$this->assertSame( 'Fix it.', $entry['message'] );
		$this->assertSame( array( 'ok' => 1 ), $entry['data'] );
	}

	/**
	 * Neither option is autoloaded.
	 */
	public function test_not_autoloaded(): void {
		Events::record( 'x' );
		update_option( 'perfdbc_jobs', array( 'a' => array() ), false );
		wp_cache_delete( 'alloptions', 'options' );
		$all = wp_load_alloptions();
		$this->assertArrayNotHasKey( 'perfdbc_events', $all );
		$this->assertArrayNotHasKey( 'perfdbc_jobs', $all );
	}
}
