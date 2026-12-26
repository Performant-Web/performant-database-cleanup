<?php
/**
 * The run controls and the Log section of the screen (SPEC §9 component 14a).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Admin;

use Performant\DatabaseCleanup\Core\Events;
use Performant\DatabaseCleanup\Core\Jobs;
use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Run\Reminder;

/**
 * Rendering only: a running kind's progress and Cancel, and the table of the newest run lines. The script
 * adds the Delete button after a count and keeps these in step by polling GET /status.
 */
final class Runs {

	private const LOG_LINES = 20;

	/**
	 * Every job's stored state: the one option read the rows share.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function jobs(): array {
		return Jobs::stored();
	}

	/**
	 * Whether a kind's stored state says it is waiting or running.
	 *
	 * @param string                              $key  Kind key.
	 * @param array<string, array<string, mixed>> $jobs Runs::jobs().
	 */
	private static function is_running( string $key, array $jobs ): bool {
		return in_array( $jobs[ 'clean_' . $key ]['state'] ?? 'idle', array( 'pending', 'running' ), true );
	}

	/**
	 * The progress text of a running kind, or an empty string when it is not running.
	 *
	 * @param string                              $key  Kind key.
	 * @param array<string, array<string, mixed>> $jobs Runs::jobs().
	 */
	public static function progress( string $key, array $jobs ): string {
		if ( ! self::is_running( $key, $jobs ) ) {
			return '';
		}
		$state    = $jobs[ 'clean_' . $key ];
		$progress = is_array( $state['progress'] ?? null ) ? $state['progress'] : array();
		$done     = (int) ( $progress['done'] ?? 0 );
		$total    = (int) ( $progress['total'] ?? 0 );
		if ( 0 === $total ) {
			$text = __( 'Starting…', 'performant-database-cleanup' );
			return '<div class="perfdbc-run"><span>' . esc_html( $text ) . '</span> <progress aria-label="' . esc_attr( $text ) . '"></progress></div>';
		}
		$text = sprintf(
			/* translators: 1: rows removed so far, 2: rows to remove. */
			__( 'Removing… %1$s of %2$s', 'performant-database-cleanup' ),
			number_format_i18n( $done ),
			number_format_i18n( $total )
		);
		return '<div class="perfdbc-run"><span>' . esc_html( $text ) . '</span> <progress max="' . (int) $total . '" value="' . (int) $done . '" aria-label="' . esc_attr( $text ) . '"></progress></div>';
	}

	/**
	 * The Cancel button of a running kind, hidden until the script shows it.
	 *
	 * @param string                              $key  Kind key.
	 * @param array<string, array<string, mixed>> $jobs Runs::jobs().
	 */
	public static function cancel_button( string $key, array $jobs ): string {
		if ( ! self::is_running( $key, $jobs ) ) {
			return '';
		}
		return '<button type="button" class="button perfdbc-cancel" data-kind="' . esc_attr( $key ) . '" hidden>' . esc_html__( 'Cancel', 'performant-database-cleanup' ) . '</button>';
	}

	/**
	 * The backup reminder, always; the tick box only until the first run is accepted.
	 */
	public static function render_reminder(): void {
		echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Deleted trash cannot be brought back. Make a database backup first.', 'performant-database-cleanup' );
		if ( ! Reminder::done() ) {
			echo ' <label id="perfdbc-backup-label"><input type="checkbox" id="perfdbc-backup"> ' . esc_html__( 'I have a backup', 'performant-database-cleanup' ) . '</label>';
		}
		echo '</p></div>';
	}

	/**
	 * The Log section: the newest run lines, counts only.
	 */
	public static function render_log(): void {
		$lines = self::lines();
		echo '<h2>' . esc_html__( 'Log', 'performant-database-cleanup' ) . '</h2>';
		echo '<p id="perfdbc-log-empty"' . ( $lines ? ' hidden' : '' ) . '>' . esc_html__( 'No clean-up has run yet.', 'performant-database-cleanup' ) . '</p>';
		echo '<table class="widefat striped" id="perfdbc-log"' . ( $lines ? '' : ' hidden' ) . '><thead><tr>';
		foreach ( array( __( 'Date', 'performant-database-cleanup' ), __( 'Kind', 'performant-database-cleanup' ), __( 'Removed', 'performant-database-cleanup' ), __( 'How it ended', 'performant-database-cleanup' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		foreach ( $lines as $entry ) {
			$data = (array) $entry['data'];
			$kind = Ticket::kind( (string) ( $data['kind'] ?? '' ) );
			$end  = 'failure' === $entry['kind'] ? 'failed' : (string) ( $data['result'] ?? '' );
			echo '<tr><td>' . esc_html( (string) wp_date( $format, (int) $entry['time'] ) ) . '</td>';
			echo '<td>' . esc_html( null === $kind ? (string) ( $data['kind'] ?? '' ) : $kind->label() ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( (int) ( $data['removed'] ?? 0 ) ) ) . '</td>';
			echo '<td>' . esc_html( self::ending( $end ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Words for how a run ended.
	 *
	 * @param string $result done, cancelled or failed.
	 */
	private static function ending( string $result ): string {
		switch ( $result ) {
			case 'done':
				return __( 'Done', 'performant-database-cleanup' );
			case 'cancelled':
				return __( 'Cancelled', 'performant-database-cleanup' );
			default:
				return __( 'Failed', 'performant-database-cleanup' );
		}
	}

	/**
	 * The newest run entries, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function lines(): array {
		$lines = array();
		foreach ( Events::recent( 100 ) as $entry ) {
			if ( 'run' === $entry['type'] ) {
				$lines[] = $entry;
			}
		}
		return array_slice( $lines, 0, self::LOG_LINES );
	}
}
