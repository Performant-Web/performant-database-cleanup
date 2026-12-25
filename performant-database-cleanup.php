<?php
/**
 * Plugin Name:       Performant Database Cleanup
 * Description:       See what is bloating your database, then clean old revisions, drafts, trash and expired transients in small safe batches, with a count first.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-database-cleanup
 *
 * @package Performant\DatabaseCleanup
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFDBC_VERSION', '0.1.0' );
define( 'PERFDBC_FILE', __FILE__ );
define( 'PERFDBC_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\DatabaseCleanup\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\DatabaseCleanup\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\DatabaseCleanup\Autoloader::register( __DIR__ . '/src' );

register_deactivation_hook( PERFDBC_FILE, array( Performant\DatabaseCleanup\Lifecycle::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Performant\DatabaseCleanup\Plugin::class, 'boot' ) );
