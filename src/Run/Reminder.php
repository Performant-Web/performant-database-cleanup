<?php
/**
 * The first-run backup reminder (SPEC §8 F4, §9 component 13).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Run;

use Performant\DatabaseCleanup\Kinds\Revisions;

/**
 * Whether this site has had its first real run. The flag is a key inside the settings option the screen
 * already reads when it opens, so it costs no extra query (SPEC §10). Autoload stays off.
 */
final class Reminder {

	private const KEY = 'reminder_done';

	/**
	 * Whether a run was ever accepted on this site.
	 */
	public static function done(): bool {
		return ! empty( self::settings()[ self::KEY ] );
	}

	/**
	 * Remember that the first run was accepted.
	 */
	public static function mark_done(): void {
		$settings              = self::settings();
		$settings[ self::KEY ] = 1;
		update_option( Revisions::OPTION, $settings, false );
	}

	/**
	 * The settings option as an array.
	 *
	 * @return array<string, mixed>
	 */
	private static function settings(): array {
		$settings = get_option( Revisions::OPTION, array() );
		return is_array( $settings ) ? $settings : array();
	}
}
