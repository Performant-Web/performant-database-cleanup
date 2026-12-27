<?php
/**
 * Network screen: menu, shell, assets (SPEC §8 F7, §10).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's hooks, fired to test.

namespace Performant\DatabaseCleanup\Tests\Network;

use Performant\DatabaseCleanup\Admin\NetworkScreen;
use WP_UnitTestCase;

/**
 * Covers Admin\NetworkScreen.
 */
class NetworkScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; the multisite PHPUnit run covers it.' );
		}
		$super = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $super );
		wp_set_current_user( $super );
		wp_dequeue_script( 'perfdbc-network' );
		wp_deregister_script( 'perfdbc-network' );
		unset( $GLOBALS['submenu']['settings.php'] );
	}

	private function menu_has_entry(): bool {
		global $submenu;
		NetworkScreen::register();
		foreach ( $submenu['settings.php'] ?? array() as $item ) {
			if ( NetworkScreen::SLUG === $item[2] ) {
				return true;
			}
		}
		return false;
	}

	public function test_submenu_exists_on_a_three_site_network() {
		self::factory()->blog->create_many( 2 );
		update_network_option( null, 'blog_count', 3 );
		$this->assertTrue( $this->menu_has_entry() );
	}

	public function test_no_submenu_on_a_one_site_network() {
		update_network_option( null, 'blog_count', 1 );
		$this->assertFalse( $this->menu_has_entry() );
	}

	public function test_render_prints_the_placeholder_and_no_site_data() {
		self::factory()->blog->create( array( 'domain' => 'secret-site.example.org' ) );
		ob_start();
		NetworkScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Loading…', $html );
		$this->assertStringNotContainsString( 'secret-site', $html );
	}

	public function test_render_prints_the_reminder_and_the_controls() {
		ob_start();
		NetworkScreen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Deleted trash cannot be brought back. Make a database backup first.', $html );
		$this->assertStringContainsString( 'Count all sites', $html );
		$this->assertMatchesRegularExpression( '/<button[^>]*id="perfdbc-network-cancel"[^>]* hidden>/', $html );
		$this->assertMatchesRegularExpression( '/<button[^>]*id="perfdbc-delete-all"[^>]* hidden>/', $html );
	}

	public function test_script_only_on_our_page() {
		NetworkScreen::enqueue( 'index.php' );
		NetworkScreen::enqueue( 'settings_page_other' );
		$this->assertFalse( wp_script_is( 'perfdbc-network', 'enqueued' ) );
		NetworkScreen::enqueue( 'settings_page_' . NetworkScreen::SLUG );
		$this->assertTrue( wp_script_is( 'perfdbc-network', 'enqueued' ) );
	}
}
