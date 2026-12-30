<?php
/**
 * Tools → Database Cleanup (SPEC §9 component 14).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Admin;

use Performant\DatabaseCleanup\Core\Diagnostics;
use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Core\Status;
use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Kinds\Revisions;
use Performant\DatabaseCleanup\Report\Autoload;
use Performant\DatabaseCleanup\Report\Orphans;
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
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		KeepData::hook();
	}

	/**
	 * Load the screen's script on our page only.
	 *
	 * @param string $hook_suffix The admin page being loaded.
	 */
	public static function enqueue( string $hook_suffix ): void {
		if ( 'tools_page_' . self::SLUG !== $hook_suffix ) {
			return;
		}
		wp_enqueue_script( 'perfdbc-screen', plugins_url( 'assets/js/screen.js', PERFDBC_FILE ), array( 'wp-api-fetch', 'wp-i18n', 'wp-a11y' ), PERFDBC_VERSION, true );
		wp_set_script_translations( 'perfdbc-screen', 'performant-database-cleanup' );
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
		// One query for every option of ours the screen reads, to stay within the screen's budget (SPEC §10).
		wp_prime_option_caches( array( Events::OPTION, Revisions::OPTION, Orphans::OPTION, Jobs::OPTION, KeepData::OPTION ) );
		echo '<div class="wrap"><h1>' . esc_html__( 'Database Cleanup', 'performant-database-cleanup' ) . '</h1>';
		Status::render();
		echo '<p>' . esc_html__( 'Looking at this screen changes nothing.', 'performant-database-cleanup' ) . '</p>';
		self::render_tables( Tables::read() );
		self::render_autoload( Autoload::read() );
		self::render_cleanup();
		Runs::render_log();
		KeepData::render();
		self::render_diagnostics();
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

	/**
	 * The Clean up section: one row per kind with its last count and a Count button. Counts nothing itself.
	 */
	private static function render_cleanup(): void {
		$counts = get_option( Orphans::OPTION, array() );
		$counts = is_array( $counts ) ? $counts : array();

		echo '<h2>' . esc_html__( 'Clean up', 'performant-database-cleanup' ) . '</h2>';
		echo '<p>' . esc_html__( 'Counting deletes nothing. Each count is kept for 15 minutes.', 'performant-database-cleanup' ) . '</p>';
		Runs::render_reminder();
		$jobs = Runs::jobs();
		echo '<noscript><p>' . esc_html__( 'Counting needs JavaScript.', 'performant-database-cleanup' ) . '</p></noscript>';
		echo '<table class="widefat striped" id="perfdbc-cleanup"><tbody>';
		foreach ( Ticket::kinds() as $key => $kind ) {
			echo '<tr data-kind="' . esc_attr( $key ) . '"><td><strong>' . esc_html( $kind->label() ) . '</strong><br>' . esc_html( $kind->describe() ) . '</td>';
			echo '<td class="perfdbc-result">' . self::last_count( $counts[ $key ] ?? null, 'items' ) . Runs::progress( $key, $jobs ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped in last_count() and Runs.
			if ( 'revisions' === $key ) {
				self::revision_inputs();
			}
			self::count_button( $key, __( 'Count', 'performant-database-cleanup' ) );
			echo Runs::cancel_button( $key, $jobs ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped in Runs.
		}
		$orphans = $counts['orphans'] ?? null;
		$names   = array(
			'postmeta'    => __( 'Orphaned post meta', 'performant-database-cleanup' ),
			'commentmeta' => __( 'Orphaned comment meta', 'performant-database-cleanup' ),
			'termmeta'    => __( 'Orphaned term meta', 'performant-database-cleanup' ),
		);
		foreach ( $names as $name => $label ) {
			$entry = is_array( $orphans ) && isset( $orphans[ $name ] )
				? array(
					'number' => (int) $orphans[ $name ],
					'capped' => Orphans::is_capped( (int) $orphans[ $name ] ),
					'at'     => $orphans['at'] ?? 0,
				)
				: null;
			echo '<tr data-orphan="' . esc_attr( $name ) . '"><td><strong>' . esc_html( $label ) . '</strong></td>';
			echo '<td class="perfdbc-result">' . self::last_count( $entry, 'rows' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped in last_count().
			if ( 'postmeta' === $name ) {
				echo '<td rowspan="3">';
				self::count_button( 'orphans', __( 'Count orphaned data', 'performant-database-cleanup' ) );
				echo '<p>' . esc_html__( 'Shown per table. To delete them, count and delete Orphaned meta above.', 'performant-database-cleanup' ) . '</p></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * The stored count of a row as escaped HTML.
	 *
	 * @param array<string, mixed>|null $entry Stored count: number, capped, at.
	 * @param string                    $unit  items or rows.
	 */
	private static function last_count( ?array $entry, string $unit ): string {
		if ( null === $entry ) {
			return esc_html__( 'Not counted yet', 'performant-database-cleanup' );
		}
		$number = number_format_i18n( (int) $entry['number'] );
		if ( ! empty( $entry['capped'] ) ) {
			/* translators: %s: a number such as 100,000. */
			$text = sprintf( __( '%s or more', 'performant-database-cleanup' ), $number );
		} else {
			/* translators: 1: number, 2: items or rows. */
			$text = sprintf( __( '%1$s %2$s', 'performant-database-cleanup' ), $number, 'rows' === $unit ? __( 'rows', 'performant-database-cleanup' ) : __( 'items', 'performant-database-cleanup' ) );
		}
		if ( ! empty( $entry['at'] ) ) {
			/* translators: %s: time such as "5 minutes". */
			$text .= ' ' . sprintf( __( '(counted %s ago)', 'performant-database-cleanup' ), human_time_diff( (int) $entry['at'] ) );
		}
		return esc_html( $text );
	}

	/**
	 * A Count button, hidden until the script shows it.
	 *
	 * @param string $key   Kind key or orphans.
	 * @param string $label Button text.
	 */
	private static function count_button( string $key, string $label ): void {
		echo '<button type="button" class="button perfdbc-count" data-kind="' . esc_attr( $key ) . '" hidden>' . esc_html( $label ) . '</button>';
	}

	/**
	 * The two revision settings, prefilled from perfdbc_settings.
	 */
	private static function revision_inputs(): void {
		$settings = get_option( Revisions::OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();
		$days     = (int) ( $settings['revisions_days'] ?? Revisions::DEFAULT_DAYS );
		$keep     = (int) ( $settings['revisions_keep'] ?? Revisions::DEFAULT_KEEP );
		echo '<p class="perfdbc-settings" hidden><label>' . esc_html__( 'Older than', 'performant-database-cleanup' )
			. ' <input type="number" name="revisions_days" min="1" max="' . (int) Revisions::MAX_DAYS . '" value="' . (int) $days . '" class="small-text"> '
			. esc_html__( 'days', 'performant-database-cleanup' ) . '</label><br><label>'
			. esc_html__( 'Keep the newest', 'performant-database-cleanup' )
			. ' <input type="number" name="revisions_keep" min="1" max="' . (int) Revisions::MAX_KEEP . '" value="' . (int) $keep . '" class="small-text"> '
			. esc_html__( 'per post', 'performant-database-cleanup' ) . '</label></p>';
	}

	/**
	 * The Copy diagnostics section: a read-only box that works without JavaScript, and a Copy button the script shows.
	 */
	private static function render_diagnostics(): void {
		echo '<h2>' . esc_html__( 'Copy diagnostics', 'performant-database-cleanup' ) . '</h2>';
		echo '<p>' . esc_html__( 'Paste this when you ask for help. It holds no content of your site.', 'performant-database-cleanup' ) . '</p>';
		echo '<p><textarea id="perfdbc-diagnostics" class="large-text code" rows="12" readonly aria-label="' . esc_attr__( 'Diagnostics', 'performant-database-cleanup' ) . '">' . esc_textarea( Diagnostics::text() ) . '</textarea></p>';
		echo '<p><button type="button" class="button" id="perfdbc-copy" hidden>' . esc_html__( 'Copy', 'performant-database-cleanup' ) . '</button></p>';
	}
}
