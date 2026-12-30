<?php
/**
 * The Copy diagnostics block (CORE C8, SPEC §8 F6).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Core;

use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Kinds\Revisions;
use Performant\DatabaseCleanup\Report\Autoload;

/**
 * Versions, the two settings, the seven counts, the autoload total, problems and the last 20 log lines. No option
 * values, titles, user data or table names (SPEC §13). Nothing is sent anywhere: the owner pastes it.
 * Not translated on purpose: support reads it in one language.
 */
final class Diagnostics {

	public const SECTION = 'performant-database-cleanup';
	private const LOG    = 20;

	/**
	 * Add our section to Site Health → Info. Registration only: core calls the filter on its own screen.
	 */
	public static function hook(): void {
		add_filter( 'debug_information', array( self::class, 'add_section' ) );
	}

	/**
	 * The `debug_information` filter.
	 *
	 * @param mixed $info Sections so far.
	 * @return array<string, mixed>
	 */
	public static function add_section( $info ): array {
		$info                  = is_array( $info ) ? $info : array();
		$info[ self::SECTION ] = array(
			'label'  => 'Performant Database Cleanup',
			'fields' => self::fields(),
		);
		return $info;
	}

	/**
	 * The block as plain text, one `key: value` per line.
	 */
	public static function text(): string {
		$lines = array( '### Performant Database Cleanup ###' );
		foreach ( self::fields() as $field ) {
			$lines[] = $field['label'] . ': ' . $field['value'];
		}
		return implode( "\n", $lines );
	}

	/**
	 * The same facts as Site Health fields.
	 *
	 * @return array<string, array{ label: string, value: string }>
	 */
	public static function fields(): array {
		return array_merge(
			self::environment(),
			self::settings(),
			self::counts(),
			self::state(),
			self::log()
		);
	}

	/**
	 * Versions and what the site runs on.
	 *
	 * @return array<string, array{ label: string, value: string }>
	 */
	private static function environment(): array {
		global $wpdb;
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$home   = wp_parse_url( home_url() );
		$theme  = self::theme();
		return self::rows(
			array(
				'wordpress'    => array( 'WordPress version', get_bloginfo( 'version' ) ),
				'php'          => array( 'PHP version', PHP_VERSION ),
				'database'     => array( 'Database', sanitize_text_field( (string) $wpdb->db_server_info() ) ),
				'web_server'   => array( 'Web server', $server ),
				'multisite'    => array( 'Multisite', self::yes( is_multisite() ) ),
				'plugin'       => array( 'Plugin version', PERFDBC_VERSION ),
				'object_cache' => array( 'Persistent object cache', self::yes( (bool) wp_using_ext_object_cache() ) ),
				'scheduler'    => array( 'Action Scheduler', self::yes( function_exists( 'as_schedule_single_action' ) ) ),
				'home'         => array( 'Site address', ( $home['scheme'] ?? '' ) . '://' . ( $home['host'] ?? '' ) ),
				'theme'        => array( 'Theme', $theme ),
				'plugins'      => array( 'Active plugins (this site)', self::active_plugins() ),
			)
		);
	}

	/**
	 * The two settings.
	 *
	 * @return array<string, array{ label: string, value: string }>
	 */
	private static function settings(): array {
		$kind = Revisions::from_settings();
		return self::rows(
			array(
				'revisions_days' => array( 'Revisions older than (days)', (string) $kind->days() ),
				'revisions_keep' => array( 'Revisions kept per post', (string) $kind->keep() ),
			)
		);
	}

	/**
	 * The seven last counts.
	 *
	 * @return array<string, array{ label: string, value: string }>
	 */
	private static function counts(): array {
		$stored = get_option( Ticket::COUNTS_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$rows   = array();
		foreach ( Ticket::KEYS as $key ) {
			$count = $stored[ $key ] ?? null;
			if ( ! is_array( $count ) || ! isset( $count['number'] ) ) {
				$value = 'not counted';
			} else {
				$value = number_format_i18n( (int) $count['number'] ) . ( empty( $count['capped'] ) ? '' : ' or more' );
			}
			$rows[ 'count_' . $key ] = array( 'Last count: ' . $key, $value );
		}
		return self::rows( $rows );
	}

	/**
	 * Autoload total and the status header's lines.
	 *
	 * @return array<string, array{ label: string, value: string }>
	 */
	private static function state(): array {
		$problems = array();
		foreach ( Status::lines() as $line ) {
			if ( 'green' !== $line['level'] ) {
				$problems[] = $line['level'] . ': ' . $line['cause'];
			}
		}
		return self::rows(
			array(
				'autoload' => array( 'Autoload total (KB)', number_format_i18n( Autoload::read()['total_bytes'] / KB_IN_BYTES, 1 ) ),
				'problems' => array( 'Problems', array() === $problems ? 'none' : implode( ' | ', $problems ) ),
			)
		);
	}

	/**
	 * The newest 20 log lines: date, kind, removed, result.
	 *
	 * @return array<string, array{ label: string, value: string }>
	 */
	private static function log(): array {
		$rows = array();
		foreach ( Events::recent( self::LOG ) as $i => $entry ) {
			$data   = (array) $entry['data'];
			$result = 'failure' === $entry['kind'] ? 'failed' : (string) ( $data['result'] ?? $entry['type'] );
			$line   = gmdate( 'Y-m-d H:i', (int) $entry['time'] ) . ' UTC, ' . sanitize_key( (string) ( $data['kind'] ?? '' ) ) . ', removed ' . (int) ( $data['removed'] ?? 0 ) . ', ' . sanitize_key( $result );

			$rows[ 'log_' . $i ] = array( 'Log ' . ( $i + 1 ), $line );
		}
		return self::rows( $rows );
	}

	/**
	 * The theme's name and version from its style.css header. wp_get_theme() and get_stylesheet_directory() each
	 * add option queries; this is a file read.
	 */
	private static function theme(): string {
		$file = get_theme_root() . '/' . get_stylesheet() . '/style.css';
		$head = is_readable( $file ) ? get_file_data(
			$file,
			array(
				'Name'    => 'Theme Name',
				'Version' => 'Version',
			)
		) : array();
		$text = trim( ( $head['Name'] ?? '' ) . ' ' . ( $head['Version'] ?? '' ) );
		return '' === $text ? get_stylesheet() : $text;
	}

	/**
	 * This site's active plugins, names and versions only. Network-active ones would cost a sitemeta query, over the screen's budget.
	 */
	private static function active_plugins(): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = (array) get_option( 'active_plugins', array() );
		$names  = array();
		foreach ( get_plugins() as $file => $plugin ) {
			if ( in_array( $file, $active, true ) ) {
				$names[] = $plugin['Name'] . ' ' . $plugin['Version'];
			}
		}
		return implode( ', ', $names );
	}

	/**
	 * Turn [key => [label, value]] into field arrays.
	 *
	 * @param array<string, array{ 0: string, 1: string }> $pairs Label and value.
	 * @return array<string, array{ label: string, value: string }>
	 */
	private static function rows( array $pairs ): array {
		$rows = array();
		foreach ( $pairs as $key => $pair ) {
			$rows[ $key ] = array(
				'label' => $pair[0],
				'value' => $pair[1],
			);
		}
		return $rows;
	}

	/**
	 * Yes or no.
	 *
	 * @param bool $flag The fact.
	 */
	private static function yes( bool $flag ): string {
		return $flag ? 'yes' : 'no';
	}
}
