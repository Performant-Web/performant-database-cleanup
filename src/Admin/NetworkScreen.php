<?php
/**
 * Network Admin → Settings → Database Cleanup, read only (SPEC §9 component 19, F7).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Admin;

use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Network\Overview;

/**
 * The shell is printed by PHP; network.js fills the rows from GET network/overview. Nothing is counted,
 * written or queried per site when the page opens.
 */
final class NetworkScreen {

	public const SLUG = 'performant-database-cleanup-network';

	/**
	 * Hook the menu and assets. Multisite only; the callers decide.
	 */
	public static function hook(): void {
		add_action( 'network_admin_menu', array( self::class, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Add the menu entry, on a network of more than one site (get_blog_count() is a cached network option).
	 */
	public static function register(): void {
		if ( get_blog_count() <= 1 ) {
			return;
		}
		add_submenu_page(
			'settings.php',
			__( 'Database Cleanup', 'performant-database-cleanup' ),
			__( 'Database Cleanup', 'performant-database-cleanup' ),
			'manage_network_options',
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * Load the script on our page only.
	 *
	 * @param string $hook_suffix The admin page being loaded.
	 */
	public static function enqueue( string $hook_suffix ): void {
		if ( 'settings_page_' . self::SLUG !== $hook_suffix ) {
			return;
		}
		wp_enqueue_script( 'perfdbc-network', plugins_url( 'assets/js/network.js', PERFDBC_FILE ), array( 'wp-api-fetch', 'wp-i18n', 'wp-a11y' ), PERFDBC_VERSION, true );
		wp_set_script_translations( 'perfdbc-network', 'performant-database-cleanup' );
		$labels = array();
		foreach ( Ticket::kinds() as $key => $kind ) {
			$labels[ $key ] = $kind->label();
		}
		wp_add_inline_script( 'perfdbc-network', 'window.perfdbcNetwork = ' . wp_json_encode( array( 'labels' => $labels ) ) . ';', 'before' );
	}

	/**
	 * Print the page shell: no site data.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-database-cleanup' ), 403 );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Database Cleanup', 'performant-database-cleanup' ) . '</h1>';
		echo '<div id="perfdbc-network-notes"></div>';
		echo '<div class="tablenav top"><div class="tablenav-pages" id="perfdbc-network-pages"></div></div>';
		echo '<table class="widefat striped" id="perfdbc-network"><thead><tr>';
		$heads = array( __( 'Site', 'performant-database-cleanup' ), __( 'Size (MB)', 'performant-database-cleanup' ) );
		foreach ( Ticket::kinds() as $kind ) {
			$heads[] = $kind->label();
		}
		$heads[] = __( 'State', 'performant-database-cleanup' );
		foreach ( $heads as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody><tr><td colspan="' . esc_attr( (string) count( $heads ) ) . '">' . esc_html__( 'Loading…', 'performant-database-cleanup' ) . '</td></tr></tbody></table>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: sites per page. */
				__( '%s sites a page. Looking at this screen counts and changes nothing.', 'performant-database-cleanup' ),
				number_format_i18n( Overview::PER_PAGE )
			)
		) . '</p></div>';
	}
}
