<?php
/**
 * The "Keep data" tick box (SPEC §14, §9 component 14b).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Admin;

use Performant\DatabaseCleanup\Lifecycle;

/**
 * A plain admin form (no JavaScript, no REST route): whether uninstall keeps this site's settings and log.
 */
final class KeepData {

	public const OPTION = Lifecycle::KEEP_DATA_OPTION;
	public const ACTION = 'perfdbc_keep_data';

	/**
	 * Hook the form handler. admin-post.php only; nothing on a page view.
	 */
	public static function hook(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'save' ) );
	}

	/**
	 * Save the tick box and go back to the screen.
	 */
	public static function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change this.', 'performant-database-cleanup' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$ticked = isset( $_POST[ self::OPTION ] ) && '1' === sanitize_text_field( wp_unslash( $_POST[ self::OPTION ] ) );
		if ( $ticked ) {
			update_option( self::OPTION, '1', false );
		} else {
			delete_option( self::OPTION );
		}
		$back = array(
			'page'          => Screen::SLUG,
			'perfdbc_saved' => '1',
		);
		wp_safe_redirect( add_query_arg( $back, admin_url( 'tools.php' ) ) );
		exit;
	}

	/**
	 * The section, printed before Copy diagnostics.
	 */
	public static function render(): void {
		$ticked = '1' === get_option( self::OPTION );
		echo '<h2>' . esc_html__( 'When you delete this plugin', 'performant-database-cleanup' ) . '</h2>';
		echo '<p>' . esc_html__( 'Deleting the plugin removes its settings, counts and log unless you tick this box. Your posts, comments and other data are never touched.', 'performant-database-cleanup' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<p><label><input type="checkbox" name="' . esc_attr( self::OPTION ) . '" value="1"' . ( $ticked ? ' checked' : '' ) . '> '
			. esc_html__( "Keep this plugin's settings and log when the plugin is deleted", 'performant-database-cleanup' ) . '</label></p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Save', 'performant-database-cleanup' ) . '</button>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only: shows "Saved." after our own redirect.
		if ( isset( $_GET['perfdbc_saved'] ) ) {
			echo ' <span role="status">' . esc_html__( 'Saved.', 'performant-database-cleanup' ) . '</span>';
		}
		echo '</p></form>';
	}
}
