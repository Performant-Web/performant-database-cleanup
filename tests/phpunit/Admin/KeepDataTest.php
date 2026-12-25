<?php
/**
 * The "Keep data" tick box (SPEC §14).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Admin;

use Performant\DatabaseCleanup\Admin\KeepData;
use Performant\DatabaseCleanup\Admin\Screen;
use RuntimeException;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers KeepData::save() and the screen's section.
 */
class KeepDataTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		add_filter( 'wp_redirect', array( $this, 'stop_at_redirect' ) );
	}

	public function tear_down() {
		remove_filter( 'wp_redirect', array( $this, 'stop_at_redirect' ) );
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Throw instead of redirecting, so the handler's exit is never reached.
	 *
	 * @param string $location Redirect target.
	 * @throws RuntimeException Always.
	 */
	public function stop_at_redirect( $location ) {
		throw new RuntimeException( esc_url_raw( (string) $location ) );
	}

	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * Post the form and return the redirect target, or the wp_die message.
	 *
	 * @param bool   $ticked Whether the box is ticked.
	 * @param string $nonce  The nonce sent.
	 */
	private function post( bool $ticked, string $nonce ): string {
		$_POST    = array( '_wpnonce' => $nonce );
		$_POST   += $ticked ? array( 'perfdbc_keep_data' => '1' ) : array();
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
		try {
			KeepData::save();
		} catch ( RuntimeException $e ) {
			return 'redirect:' . $e->getMessage();
		} catch ( WPDieException $e ) {
			return 'die:' . $e->getMessage();
		}
		return '';
	}

	private function autoload_of( string $name ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_administrator_ticking_the_box_saves_it_not_autoloaded() {
		$this->as_role( 'administrator' );

		$result = $this->post( true, wp_create_nonce( KeepData::ACTION ) );

		$this->assertStringStartsWith( 'redirect:', $result );
		$this->assertStringContainsString( 'perfdbc_saved=1', $result );
		$this->assertSame( '1', get_option( KeepData::OPTION ) );
		$this->assertContains( $this->autoload_of( KeepData::OPTION ), array( 'no', 'off', 'auto-off' ) );
	}

	public function test_administrator_unticking_the_box_removes_it() {
		$this->as_role( 'administrator' );
		update_option( KeepData::OPTION, '1', false );

		$this->post( false, wp_create_nonce( KeepData::ACTION ) );

		$this->assertFalse( get_option( KeepData::OPTION ) );
	}

	public function test_editor_changes_nothing() {
		$this->as_role( 'editor' );

		$result = $this->post( true, wp_create_nonce( KeepData::ACTION ) );

		$this->assertStringStartsWith( 'die:', $result );
		$this->assertFalse( get_option( KeepData::OPTION ) );
	}

	public function test_bad_nonce_changes_nothing() {
		$this->as_role( 'administrator' );
		update_option( KeepData::OPTION, '1', false );

		$result = $this->post( false, 'not-a-nonce' );

		$this->assertStringStartsWith( 'die:', $result );
		$this->assertSame( '1', get_option( KeepData::OPTION ) );
	}

	public function test_screen_renders_the_box_ticked_when_the_option_is_set() {
		$this->as_role( 'administrator' );
		update_option( KeepData::OPTION, '1', false );

		ob_start();
		Screen::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'When you delete this plugin', $html );
		$this->assertMatchesRegularExpression( '/name="perfdbc_keep_data" value="1" checked/', $html );
		$this->assertStringContainsString( 'name="action" value="perfdbc_keep_data"', $html );
		$this->assertLessThan( strpos( $html, 'perfdbc-diagnostics' ), strpos( $html, 'When you delete this plugin' ) );
	}

	public function test_screen_renders_the_box_unticked_by_default_and_shows_saved() {
		$this->as_role( 'administrator' );
		$_GET['perfdbc_saved'] = '1';

		ob_start();
		Screen::render();
		$html = (string) ob_get_clean();
		unset( $_GET['perfdbc_saved'] );

		$this->assertDoesNotMatchRegularExpression( '/name="perfdbc_keep_data" value="1" checked/', $html );
		$this->assertStringContainsString( 'Saved.', $html );
	}

	public function test_the_admin_post_action_is_hooked() {
		$this->assertNotFalse( has_action( 'admin_post_' . KeepData::ACTION, array( KeepData::class, 'save' ) ) );
	}
}
