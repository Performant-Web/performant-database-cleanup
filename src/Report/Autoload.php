<?php
/**
 * Autoload report: what WordPress loads from the options table on every request (SPEC F2).
 *
 * Read-only by design: nothing here changes an option or its autoload value (SPEC §7).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Report;

/**
 * The autoload total, its 20 largest options with an owner guess, and the green/amber level.
 */
final class Autoload {

	private const TOP = 20;

	/**
	 * The result of the first read in this request.
	 *
	 * @var array{ total_bytes: int, threshold_bytes: int, level: string, top: list<array{ name: string, bytes: int, owner: string|null }> }|null
	 */
	private static $cache = null;

	/**
	 * Read the report. Two queries on the first call, none after.
	 *
	 * @return array{ total_bytes: int, threshold_bytes: int, level: string, top: list<array{ name: string, bytes: int, owner: string|null }> }
	 */
	public static function read(): array {
		if ( null === self::$cache ) {
			self::$cache = self::build();
		}
		return self::$cache;
	}

	/**
	 * Forget the stored read (tests, and any caller that changed options).
	 */
	public static function reset(): void {
		self::$cache = null;
	}

	/**
	 * Run the two queries and assemble the result.
	 *
	 * @return array{ total_bytes: int, threshold_bytes: int, level: string, top: list<array{ name: string, bytes: int, owner: string|null }> }
	 */
	private static function build(): array {
		global $wpdb;

		$values       = wp_autoload_values_to_autoload();
		$placeholders = implode( ', ', array_fill( 0, count( $values ), '%s' ) );

		// $placeholders holds only %s markers; the table name is core's.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
		$total = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT SUM( LENGTH( option_value ) ) FROM {$wpdb->options} WHERE autoload IN ( {$placeholders} )", $values )
		);
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, LENGTH( option_value ) AS bytes FROM {$wpdb->options} WHERE autoload IN ( {$placeholders} ) ORDER BY bytes DESC, option_name ASC LIMIT %d",
				array_merge( $values, array( self::TOP ) )
			)
		);
		// phpcs:enable

		$owners = self::owner_names();
		$top    = array();
		foreach ( (array) $rows as $row ) {
			$top[] = array(
				'name'  => (string) $row->option_name,
				'bytes' => (int) $row->bytes,
				'owner' => self::guess_owner( (string) $row->option_name, $owners ),
			);
		}

		/**
		 * The limit WordPress's Site Health autoload test uses (default 800000 bytes, as in core).
		 *
		 * @param int $limit Autoloaded options threshold size.
		 */
		$threshold = (int) apply_filters( 'site_status_autoloaded_options_size_limit', 800000 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		return array(
			'total_bytes'     => $total,
			'threshold_bytes' => $threshold,
			'level'           => $total > $threshold ? 'amber' : 'green',
			'top'             => $top,
		);
	}

	/**
	 * Installed plugin names keyed by their lower-cased slug (and the slug with `-` as `_`).
	 *
	 * @return array<string,string>
	 */
	private static function owner_names(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$names = array();
		foreach ( get_plugins() as $file => $data ) {
			$slug = strtolower( false === strpos( $file, '/' ) ? basename( $file, '.php' ) : dirname( $file ) );
			$name = (string) $data['Name'];
			if ( '' === $slug || '' === $name ) {
				continue;
			}
			$names[ $slug ]                          = $name;
			$names[ str_replace( '-', '_', $slug ) ] = $name;
		}
		return $names;
	}

	/**
	 * The plugin whose slug the option name starts with; the longest slug wins.
	 *
	 * @param string               $option Option name.
	 * @param array<string,string> $owners Names keyed by slug.
	 * @return string|null
	 */
	private static function guess_owner( string $option, array $owners ): ?string {
		$option = strtolower( $option );
		$best   = null;
		$length = 0;
		foreach ( $owners as $slug => $name ) {
			$slug = (string) $slug;
			if ( strlen( $slug ) > $length && 0 === strpos( $option, $slug ) ) {
				$best   = $name;
				$length = strlen( $slug );
			}
		}
		return $best;
	}
}
