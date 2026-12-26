<?php
/**
 * Must never 3 / SPEC §7: every feature is free, with no licence, account or paid gate (design-guidance 2).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's REST server global.

namespace Performant\DatabaseCleanup\Tests;

use Performant\DatabaseCleanup\Admin\Screen;
use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Tests\Run\RunTestCase;
use WP_REST_Request;

/**
 * With no licence or account option at all, an administrator can use every route and the whole screen; and
 * no file in src/ mentions a licence check, a paid SDK or an upgrade prompt.
 */
class NoPaidGateTest extends RunTestCase {

	/**
	 * Strings that would mean a paid gate was added. Matched case-insensitively.
	 */
	private const GATE_STRINGS = array( 'Licence::', 'License::', 'freemius', 'is_pro', 'upgrade to' );

	/**
	 * Option names a licence or account might be stored under.
	 */
	private const LICENCE_OPTIONS = array( 'perfdbc_license', 'perfdbc_licence', 'perfdbc_license_key', 'perfdbc_licence_key', 'perfdbc_account', 'perfdbc_pro', 'perfdbc_is_pro' );

	/**
	 * The administrator using the screen and the routes.
	 *
	 * @var int
	 */
	private $admin;

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		foreach ( self::LICENCE_OPTIONS as $name ) {
			delete_option( $name );
		}
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function call( string $method, string $route, array $params = array() ): \WP_REST_Response {
		global $wp_rest_server;
		$request = new WP_REST_Request( $method, '/perfdbc/v1/' . $route );
		$request->set_body_params( $params );
		return $wp_rest_server->dispatch( $request );
	}

	public function test_every_route_answers_an_administrator_without_a_licence() {
		$this->auto_drafts( 2 );

		$this->assertContains( $this->call( 'GET', 'report' )->get_status(), array( 200, 202 ), 'GET /report' );
		foreach ( Ticket::KEYS as $kind ) {
			$this->assertContains( $this->call( 'POST', 'count', array( 'kind' => $kind ) )->get_status(), array( 200, 202 ), "POST /count {$kind}" );
		}
		$this->assertContains( $this->call( 'POST', 'count', array( 'kind' => 'orphans' ) )->get_status(), array( 200, 202 ), 'POST /count orphans' );
		// The first run needs the backup tick; it is a prompt, not a gate.
		$run = $this->call(
			'POST',
			'run',
			array(
				'kind'             => 'auto_drafts',
				'backup_confirmed' => true,
			)
		);
		$this->assertContains( $run->get_status(), array( 200, 202 ), 'POST /run after a count' );
		$this->assertContains( $this->call( 'POST', 'cancel', array( 'kind' => 'auto_drafts' ) )->get_status(), array( 200, 202 ), 'POST /cancel while running' );
		$this->assertContains( $this->call( 'GET', 'status' )->get_status(), array( 200, 202 ), 'GET /status' );
	}

	public function test_the_screen_shows_every_section_without_a_licence() {
		ob_start();
		Screen::render();
		$html = (string) ob_get_clean();

		foreach ( array( 'Tables', 'Autoload', 'Clean up', 'Log' ) as $section ) {
			$this->assertStringContainsString( '<h2>' . $section . '</h2>', $html, "The {$section} section is shown." );
		}
	}

	public function test_src_contains_no_paid_gate() {
		$src   = dirname( __DIR__, 2 ) . '/src';
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $src ) );
		$found = array();

		foreach ( $files as $file ) {
			if ( ! $file->isFile() || 'php' !== $file->getExtension() ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads our own source files in a test.
			$code = (string) file_get_contents( $file->getPathname() );
			foreach ( self::GATE_STRINGS as $needle ) {
				if ( false !== stripos( $code, $needle ) ) {
					$found[] = $file->getPathname() . ' contains ' . $needle;
				}
			}
		}

		$this->assertSame( array(), $found, 'No paid gate, licence check or upgrade prompt in src/.' );
	}
}
