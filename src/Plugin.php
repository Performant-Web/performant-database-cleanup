<?php
/**
 * Plugin entry point.
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup;

use Performant\DatabaseCleanup\Admin\NetworkRest;
use Performant\DatabaseCleanup\Admin\NetworkScreen;
use Performant\DatabaseCleanup\Admin\Rest;
use Performant\DatabaseCleanup\Admin\Screen;
use Performant\DatabaseCleanup\Core\Diagnostics;
use Performant\DatabaseCleanup\Network\Sites;
use Performant\DatabaseCleanup\Run\Cleaner;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Screen::hook();
		Rest::hook();
		NetworkRest::hook();
		if ( is_multisite() ) {
			NetworkScreen::hook();
			Sites::hook();
		}
		Cleaner::hook();
		Diagnostics::hook();

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfdbc_loaded' );
	}
}
