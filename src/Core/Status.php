<?php
/**
 * The status header (CORE C3): green, amber or red lines with cause, fix and a Learn more link.
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Core;

use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Report\Autoload;
use Performant\DatabaseCleanup\Report\Tables;

/**
 * Reads only results the screen already has (Tables, Autoload, the event log): no query of its own.
 */
final class Status {

	private const GUIDES = 'https://performantweb.com/guides/database-cleanup-';

	/**
	 * Every line that applies, red first, then amber; one green line when nothing does.
	 *
	 * @return list<array{ level: string, cause: string, fix: string, link: string }>
	 */
	public static function lines(): array {
		$lines = array_merge( self::failed_runs(), self::amber_lines() );
		if ( array() === $lines ) {
			return array(
				array(
					'level' => 'green',
					'cause' => __( 'Nothing needs your attention.', 'performant-database-cleanup' ),
					'fix'   => '',
					'link'  => '',
				),
			);
		}
		return $lines;
	}

	/**
	 * Print the header.
	 */
	public static function render(): void {
		$classes = array(
			'red'   => array( 'notice-error', __( 'Problem', 'performant-database-cleanup' ) ),
			'amber' => array( 'notice-warning', __( 'Warning', 'performant-database-cleanup' ) ),
			'green' => array( 'notice-success', __( 'OK', 'performant-database-cleanup' ) ),
		);
		echo '<div class="perfdbc-status">';
		foreach ( self::lines() as $line ) {
			list( $class, $word ) = $classes[ $line['level'] ];
			echo '<div class="notice ' . esc_attr( $class ) . ' inline"><p><strong>' . esc_html( $word ) . ':</strong> ' . esc_html( $line['cause'] );
			if ( '' !== $line['fix'] ) {
				echo ' ' . esc_html( $line['fix'] );
			}
			if ( '' !== $line['link'] ) {
				echo ' <a href="' . esc_url( $line['link'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Learn more', 'performant-database-cleanup' ) . '</a>';
			}
			echo '</p></div>';
		}
		echo '</div>';
	}

	/**
	 * One red line per kind whose newest run ended failed.
	 *
	 * @return list<array{ level: string, cause: string, fix: string, link: string }>
	 */
	private static function failed_runs(): array {
		$entries = Events::recent( 100 );
		$lines   = array();
		foreach ( Ticket::kinds() as $key => $kind ) {
			$run = self::newest( $entries, 'run', (string) $key );
			if ( null === $run || 'failed' !== ( $run['data']['result'] ?? '' ) ) {
				continue;
			}
			$failure = self::newest( $entries, 'failure', (string) $key );
			$cause   = (string) ( $failure['data']['cause'] ?? $failure['message'] ?? '' );
			$fix     = (string) ( $failure['data']['fix'] ?? '' );
			$lines[] = array(
				'level' => 'red',
				/* translators: 1: kind label, 2: what went wrong. */
				'cause' => trim( sprintf( __( 'The last clean-up of %1$s stopped: %2$s', 'performant-database-cleanup' ), $kind->label(), $cause ) ),
				'fix'   => $fix,
				'link'  => self::GUIDES . 'run-failed',
			);
		}
		return $lines;
	}

	/**
	 * The newest entry of a type for a kind.
	 *
	 * @param array<int, array<string, mixed>> $entries Newest first.
	 * @param string                           $type    `run`, or `failure` for the run failures.
	 * @param string                           $key     Kind key.
	 * @return array<string, mixed>|null
	 */
	private static function newest( array $entries, string $type, string $key ): ?array {
		foreach ( $entries as $entry ) {
			$is_type = 'failure' === $type ? 'failure' === $entry['kind'] && 'run' === $entry['type'] : 'run' === $entry['type'] && 'event' === $entry['kind'];
			if ( $is_type && ( $entry['data']['kind'] ?? null ) === $key ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Amber lines for autoload size and unreadable table sizes.
	 *
	 * @return list<array{ level: string, cause: string, fix: string, link: string }>
	 */
	private static function amber_lines(): array {
		$lines    = array();
		$autoload = Autoload::read();
		if ( 'amber' === $autoload['level'] ) {
			$lines[] = array(
				'level' => 'amber',
				/* translators: 1: total in KB, 2: limit in KB. */
				'cause' => sprintf( __( "Options loaded on every page add up to %1\$s KB, above the %2\$s KB WordPress's Site Health warns at.", 'performant-database-cleanup' ), number_format_i18n( $autoload['total_bytes'] / KB_IN_BYTES ), number_format_i18n( $autoload['threshold_bytes'] / KB_IN_BYTES ) ),
				'fix'   => __( 'Look at the largest options below. Remove plugins you no longer use; this plugin does not change autoload.', 'performant-database-cleanup' ),
				'link'  => self::GUIDES . 'autoload',
			);
		}
		if ( ! Tables::read()['available'] ) {
			$lines[] = array(
				'level' => 'amber',
				'cause' => __( 'The database did not let this plugin read table sizes (information_schema).', 'performant-database-cleanup' ),
				'fix'   => __( 'Ask your host to allow reading information_schema. The counts and clean-ups still work.', 'performant-database-cleanup' ),
				'link'  => self::GUIDES . 'table-sizes',
			);
		}
		return $lines;
	}
}
