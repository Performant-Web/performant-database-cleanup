<?php
/**
 * Tools → Database Cleanup (SPEC §9 component 14).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Admin;

use Performant\DatabaseCleanup\Report\Autoload;
use Performant\DatabaseCleanup\Report\Tables;

/**
 * The screen: server-rendered, read-only. Today it shows the Tables and Autoload sections.
 */
final class Screen {

	public const SLUG = 'performant-database-cleanup';

	private const VISIBLE_TABLES = 20;

	/**
	 * Hook the menu. Runs on admin_menu only.
	 */
	public static function hook(): void {
		add_action( 'admin_menu', array( self::class, 'register' ) );
	}

	/**
	 * Add the one submenu entry under Tools.
	 */
	public static function register(): void {
		add_management_page(
			__( 'Database Cleanup', 'performant-database-cleanup' ),
			__( 'Database Cleanup', 'performant-database-cleanup' ),
			'manage_options',
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		echo '<div class="wrap"><h1>' . esc_html__( 'Database Cleanup', 'performant-database-cleanup' ) . '</h1>';
		echo '<p>' . esc_html__( 'Looking at this screen changes nothing.', 'performant-database-cleanup' ) . '</p>';
		self::render_tables( Tables::read() );
		self::render_autoload( Autoload::read() );
		echo '</div>';
	}

	/**
	 * The Tables section.
	 *
	 * @param array<string, mixed> $report Tables::read().
	 */
	private static function render_tables( array $report ): void {
		echo '<h2>' . esc_html__( 'Tables', 'performant-database-cleanup' ) . '</h2>';
		if ( ! $report['available'] ) {
			echo '<p>' . esc_html__( 'Your database user cannot read table sizes (information_schema), so they are not shown. Counting and cleaning still work.', 'performant-database-cleanup' ) . '</p>';
			return;
		}
		$items = $report['items'];
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: size in MB, 2: number of tables. */
				__( 'Total: %1$s MB in %2$s tables', 'performant-database-cleanup' ),
				number_format_i18n( $report['total_bytes'] / MB_IN_BYTES, 1 ),
				number_format_i18n( count( $items ) )
			)
		) . '</p>';
		self::tables_table( array_slice( $items, 0, self::VISIBLE_TABLES ) );
		if ( count( $items ) > self::VISIBLE_TABLES ) {
			echo '<details><summary>' . esc_html(
				sprintf(
					/* translators: %s: number of tables. */
					__( 'Show all %s tables', 'performant-database-cleanup' ),
					number_format_i18n( count( $items ) )
				)
			) . '</summary>';
			self::tables_table( $items );
			echo '</details>';
		}
	}

	/**
	 * One table of tables.
	 *
	 * @param array<int, array<string, mixed>> $items Rows from Tables::read().
	 */
	private static function tables_table( array $items ): void {
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Table', 'performant-database-cleanup' ), __( 'Size', 'performant-database-cleanup' ), __( 'Rows', 'performant-database-cleanup' ), __( 'Belongs to', 'performant-database-cleanup' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $items as $item ) {
			$owner = 'wordpress' === $item['owner'] // phpcs:ignore WordPress.WP.CapitalPDangit -- An id, not text.
				? __( 'WordPress', 'performant-database-cleanup' )
				: __( 'Other (shown only)', 'performant-database-cleanup' );
			echo '<tr><td>' . esc_html( $item['name'] ) . '</td>';
			/* translators: %s: size in MB. */
			echo '<td>' . esc_html( sprintf( __( '%s MB', 'performant-database-cleanup' ), number_format_i18n( $item['bytes'] / MB_IN_BYTES, 1 ) ) ) . '</td>';
			/* translators: %s: estimated number of rows. */
			echo '<td>' . esc_html( sprintf( __( 'about %s', 'performant-database-cleanup' ), number_format_i18n( $item['rows'] ) ) ) . '</td>';
			echo '<td>' . esc_html( $owner ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * The Autoload section.
	 *
	 * @param array<string, mixed> $report Autoload::read().
	 */
	private static function render_autoload( array $report ): void {
		echo '<h2>' . esc_html__( 'Autoload', 'performant-database-cleanup' ) . '</h2>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: total in KB, 2: Site Health limit in KB. */
				__( "Loaded on every page: %1\$s KB. WordPress's Site Health warns above %2\$s KB.", 'performant-database-cleanup' ),
				number_format_i18n( $report['total_bytes'] / KB_IN_BYTES, 1 ),
				number_format_i18n( $report['threshold_bytes'] / KB_IN_BYTES, 1 )
			)
		) . '</p>';
		if ( empty( $report['top'] ) ) {
			echo '<p>' . esc_html__( 'No options load on every page.', 'performant-database-cleanup' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Option', 'performant-database-cleanup' ), __( 'Size', 'performant-database-cleanup' ), __( 'Owner (a guess)', 'performant-database-cleanup' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $report['top'] as $row ) {
			$owner = null === $row['owner']
				? __( 'Unknown', 'performant-database-cleanup' )
				/* translators: %s: plugin name. */
				: sprintf( __( 'Likely: %s', 'performant-database-cleanup' ), $row['owner'] );
			echo '<tr><td>' . esc_html( $row['name'] ) . '</td>';
			/* translators: %s: size in KB. */
			echo '<td>' . esc_html( sprintf( __( '%s KB', 'performant-database-cleanup' ), number_format_i18n( $row['bytes'] / KB_IN_BYTES, 1 ) ) ) . '</td>';
			echo '<td>' . esc_html( $owner ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
