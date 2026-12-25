<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfdbc_like  = '%' . $wpdb->esc_like( 'perfdbc' ) . '%';
$perfdbc_found = array();
$perfdbc_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfdbc_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfdbc_found[] = $where . ':' . $name;
	}
};

$perfdbc_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfdbc_sites as $perfdbc_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfdbc_site );
	}
	$perfdbc_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfdbc_like ) );
	$perfdbc_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfdbc_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfdbc_hooks ) {
		foreach ( array_keys( (array) $perfdbc_hooks ) as $perfdbc_hook ) {
			if ( false !== strpos( (string) $perfdbc_hook, 'perfdbc' ) ) {
				$perfdbc_found[] = 'cron:' . $perfdbc_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfdbc_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfdbc' ) . '%' ) );
	$perfdbc_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfdbc_groups ) ) ) ) {
		$perfdbc_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfdbc_groups} WHERE slug LIKE %s", $perfdbc_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfdbc_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfdbc_like ) );
}
$perfdbc_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfdbc_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfdbc*' ) as $perfdbc_path ) {
	$perfdbc_found[] = 'uploads:' . basename( (string) $perfdbc_path );
}

$perfdbc_found = array_values( array_unique( $perfdbc_found ) );
sort( $perfdbc_found );
echo wp_json_encode( $perfdbc_found );
