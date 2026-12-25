<?php
/**
 * The Copy diagnostics block (CORE C8).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Core;

use Performant\DatabaseCleanup\Core\Diagnostics;
use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Report\Autoload;
use Performant\DatabaseCleanup\Report\Tables;
use WP_UnitTestCase;

/**
 * Covers Diagnostics::text() and fields().
 */
class DiagnosticsTest extends WP_UnitTestCase {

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

	public function test_holds_the_facts_and_none_of_the_content() {
		$admin = self::factory()->user->create_and_get(
			array(
				'role'       => 'administrator',
				'user_login' => 'diagadminname',
				'user_email' => 'diagadmin@example.org',
			)
		);
		wp_set_current_user( $admin->ID );
		update_option(
			'perfdbc_settings',
			array(
				'revisions_days' => 10,
				'revisions_keep' => 2,
			),
			false
		);
		update_option(
			'perfdbc_counts',
			array(
				'auto_drafts' => array(
					'number' => 1234,
					'bytes'  => null,
					'capped' => false,
					'at'     => time(),
				),
			),
			false
		);
		Events::record(
			'run',
			array(
				'kind'    => 'auto_drafts',
				'removed' => 77,
				'result'  => 'done',
			)
		);
		self::factory()->post->create( array( 'post_title' => 'Secret draft title' ) );
		update_option( 'otherplugin_api_key', 'abc123secret', true );
		Autoload::reset();

		$text = Diagnostics::text();

		$this->assertStringContainsString( 'Performant Database Cleanup', $text );
		$this->assertStringContainsString( 'Revisions older than (days): 10', $text );
		$this->assertStringContainsString( 'Revisions kept per post: 2', $text );
		$this->assertStringContainsString( '1,234', $text );
		$this->assertStringContainsString( 'auto_drafts', $text );
		$this->assertStringContainsString( 'removed 77', $text );
		$this->assertStringContainsString( 'Autoload total (KB):', $text );
		$this->assertStringNotContainsString( 'Secret draft title', $text );
		$this->assertStringNotContainsString( 'abc123secret', $text );
		$this->assertStringNotContainsString( 'diagadminname', $text );
		$this->assertStringNotContainsString( 'diagadmin@example.org', $text );
	}

	public function test_holds_the_newest_twenty_log_lines() {
		$entries = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$entries[] = array(
				'time'    => 1700000000 + $i * 100,
				'kind'    => 'event',
				'type'    => 'run',
				'message' => 'run',
				'data'    => array(
					'kind'    => 'auto_drafts',
					'removed' => 1000 + $i,
					'result'  => 'done',
				),
			);
		}
		update_option( Events::OPTION, $entries, false );

		$text = Diagnostics::text();

		$this->assertSame( 20, substr_count( $text, 'removed 10' ) );
		$this->assertStringContainsString( 'removed 1025', $text );
		$this->assertStringContainsString( 'removed 1006', $text );
		$this->assertStringNotContainsString( 'removed 1005', $text );
	}

	public function test_site_health_gets_the_same_fields() {
		Diagnostics::hook();
		$info = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's hook.

		$this->assertArrayHasKey( 'performant-database-cleanup', $info );
		$section = $info['performant-database-cleanup'];
		$this->assertCount( count( Diagnostics::fields() ), $section['fields'] );
		foreach ( Diagnostics::fields() as $key => $field ) {
			$this->assertSame( $field['value'], $section['fields'][ $key ]['value'] );
		}
	}
}
