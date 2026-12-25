<?php
/**
 * Uninstall: removes our options, transients and events on every site, unless the site keeps its data (SPEC §14).
 *
 * @package Performant\DatabaseCleanup
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The plugin never ran on PHP below 8.0, so it stored nothing; Lifecycle needs PHP 8.
if ( version_compare( PHP_VERSION, '8.0', '<' ) ) {
	return;
}

require_once __DIR__ . '/src/Lifecycle.php';
Performant\DatabaseCleanup\Lifecycle::uninstall();
