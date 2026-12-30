<?php
/**
 * The large fixture: 100,000 old revisions and a 500,000-row options table, built in bulk (SPEC §10, §12).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Test code: it writes rows directly, because wp_insert_post would take too long; table names come from $wpdb.

namespace Performant\DatabaseCleanup\Tests\Fixtures;

/**
 * Multi-row INSERTs of 1,000 rows. Only tests write these rows; the test case's transaction rolls them back,
 * and remove_large_data() deletes them explicitly as well, so a run without rollback leaves nothing.
 */
trait LargeData {

	const POSTS            = 1000;
	const PER_POST         = 105; // With the newest 5 of each post kept, exactly 100,000 are old enough to match.
	const OPTIONS_TOTAL    = 500000;
	const EXPIRED_PAIRS    = 5000;
	const AUTOLOADED       = 1000;
	const INSERT_ROWS      = 1000;
	const OPTION_MARKER    = 'perfdbc_large_';
	const REVISION_PARENTS = 'perfdbc-large-parent';
	const ORPHAN_POSTMETA  = 120000;
	const ORPHAN_OTHER     = 1000;
	const ORPHAN_KEY       = 'perfdbc_large_orphan';

	/**
	 * Revisions of 1,000 parent posts, all older than 30 days.
	 */
	private function build_revisions(): void {
		global $wpdb;

		$parents = array();
		for ( $i = 0; $i < self::POSTS; $i++ ) {
			$parents[] = $this->post_row( 'post', 0, $i, time() - 100 * DAY_IN_SECONDS, self::REVISION_PARENTS . "-$i" );
		}
		$this->insert_posts( $parents );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name LIKE %s ORDER BY ID", self::REVISION_PARENTS . '-%' ) );

		$base = time() - 60 * DAY_IN_SECONDS;
		$rows = array();
		foreach ( $ids as $n => $parent ) {
			for ( $v = 0; $v < self::PER_POST; $v++ ) {
				$rows[] = $this->post_row( 'revision', (int) $parent, $v, $base - ( self::PER_POST - $v ) * 60, "$parent-revision-v$v" );
				if ( count( $rows ) >= self::INSERT_ROWS ) {
					$this->insert_posts( $rows );
					$rows = array();
				}
			}
		}
		$this->insert_posts( $rows );
	}

	/**
	 * One VALUES tuple for the posts table.
	 *
	 * @param string $type   Post type.
	 * @param int    $post_parent Parent id.
	 * @param int    $n      Number, for the title.
	 * @param int    $time   Unix time of the date.
	 * @param string $name   Post name.
	 */
	private function post_row( string $type, int $post_parent, int $n, int $time, string $name ): string {
		global $wpdb;

		$date = gmdate( 'Y-m-d H:i:s', $time );
		return $wpdb->prepare(
			"( 1, %s, %s, 'Large fixture content', %s, '', %s, '', '', %s, %s, %s, '', %d, %s )",
			$date,
			$date,
			"Large fixture $n",
			'revision' === $type ? 'inherit' : 'publish',
			$name,
			$date,
			$date,
			$post_parent,
			$type
		);
	}

	/**
	 * Insert VALUES tuples built by post_row().
	 *
	 * @param string[] $rows Tuples.
	 */
	private function insert_posts( array $rows ): void {
		global $wpdb;

		if ( array() === $rows ) {
			return;
		}
		$wpdb->query(
			"INSERT INTO {$wpdb->posts} ( post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, to_ping, pinged, post_name, post_modified, post_modified_gmt, post_content_filtered, post_parent, post_type ) VALUES " . implode( ',', $rows )
		);
		$this->assertSame( '', $wpdb->last_error );
	}

	/**
	 * Fill the options table up to 500,000 rows, with expired transient pairs and autoloaded rows among them.
	 */
	private function build_options(): void {
		global $wpdb;

		$filler = max( 0, self::OPTIONS_TOTAL - (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" ) - 2 * self::EXPIRED_PAIRS - self::AUTOLOADED );
		$rows   = array();
		$add    = function ( string $name, string $value, string $autoload ) use ( &$rows ): void {
			global $wpdb;
			$rows[] = $wpdb->prepare( '( %s, %s, %s )', $name, $value, $autoload );
			if ( count( $rows ) >= self::INSERT_ROWS ) {
				$this->insert_options( $rows );
				$rows = array();
			}
		};

		$past = (string) ( time() - DAY_IN_SECONDS );
		for ( $i = 0; $i < self::EXPIRED_PAIRS; $i++ ) {
			$add( "_transient_timeout_perfdbc_large_$i", $past, 'no' );
			$add( "_transient_perfdbc_large_$i", str_repeat( 'x', 50 ), 'no' );
		}
		for ( $i = 0; $i < self::AUTOLOADED; $i++ ) {
			$add( self::OPTION_MARKER . "auto_$i", str_repeat( 'a', 100 ), 'yes' );
		}
		for ( $i = 0; $i < $filler; $i++ ) {
			$add( self::OPTION_MARKER . "filler_$i", 'value', 'no' );
		}
		$this->insert_options( $rows );
		wp_cache_flush();
	}

	/**
	 * Insert VALUES tuples into the options table.
	 *
	 * @param string[] $rows Tuples.
	 */
	private function insert_options( array $rows ): void {
		global $wpdb;

		if ( array() === $rows ) {
			return;
		}
		$wpdb->query( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES " . implode( ',', $rows ) );
		$this->assertSame( '', $wpdb->last_error );
	}

	/**
	 * Orphaned meta: 120,000 postmeta rows, 1,000 commentmeta and 1,000 termmeta rows whose object does not exist,
	 * and 1,000 postmeta rows with post_id 0 (which are never matched).
	 */
	private function build_orphaned_meta(): void {
		global $wpdb;

		$above = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ) + 1000000;
		$this->insert_meta( $wpdb->postmeta, 'post_id', self::ORPHAN_POSTMETA, $above );
		$this->insert_meta( $wpdb->postmeta, 'post_id', self::ORPHAN_OTHER, 0, true );
		$this->insert_meta( $wpdb->commentmeta, 'comment_id', self::ORPHAN_OTHER, (int) $wpdb->get_var( "SELECT MAX(comment_ID) FROM {$wpdb->comments}" ) + 1000000 );
		$this->insert_meta( $wpdb->termmeta, 'term_id', self::ORPHAN_OTHER, (int) $wpdb->get_var( "SELECT MAX(term_id) FROM {$wpdb->terms}" ) + 1000000 );
	}

	/**
	 * Multi-row INSERT of meta rows.
	 *
	 * @param string $table  Meta table.
	 * @param string $column Object id column.
	 * @param int    $count  Rows.
	 * @param int    $first  Object id of the first row (every row when $same).
	 * @param bool   $same   Give every row the same object id.
	 */
	private function insert_meta( string $table, string $column, int $count, int $first, bool $same = false ): void {
		global $wpdb;

		for ( $done = 0; $done < $count; $done += self::INSERT_ROWS ) {
			$rows = array();
			$end  = min( $count, $done + self::INSERT_ROWS );
			for ( $i = $done; $i < $end; $i++ ) {
				$rows[] = $wpdb->prepare( '( %d, %s, %s )', $same ? $first : $first + $i, self::ORPHAN_KEY, 'v' );
			}
			$wpdb->query( "INSERT INTO {$table} ( {$column}, meta_key, meta_value ) VALUES " . implode( ',', $rows ) );
			$this->assertSame( '', $wpdb->last_error );
		}
	}

	/**
	 * Delete every row the fixture wrote.
	 */
	private function remove_large_data(): void {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%perfdbc\\_large\\_%'" );
		$wpdb->query( "DELETE r FROM {$wpdb->posts} r INNER JOIN {$wpdb->posts} p ON r.post_parent = p.ID WHERE p.post_name LIKE 'perfdbc-large-parent-%'" );
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_name LIKE 'perfdbc-large-parent-%'" );
		foreach ( array( $wpdb->postmeta, $wpdb->commentmeta, $wpdb->termmeta ) as $table ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE meta_key = %s", self::ORPHAN_KEY ) );
		}
		wp_cache_flush();
	}

	/**
	 * Row counts of the posts and options tables.
	 *
	 * @return array{ posts: int, options: int }
	 */
	private function table_rows(): array {
		global $wpdb;

		return array(
			'posts'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ),
			'options' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" ),
		);
	}

	/**
	 * Row counts of the two tables before the class's first test.
	 *
	 * @var array<string, int>
	 */
	private static $rows_before_class = array();

	/**
	 * Row counts of the tables the fixture writes to.
	 *
	 * @return array<string, int>
	 */
	private static function all_rows(): array {
		global $wpdb;
		$rows = array();
		foreach ( array( 'posts', 'options', 'postmeta', 'commentmeta', 'termmeta' ) as $name ) {
			$rows[ $name ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->$name}" );
		}
		return $rows;
	}

	/**
	 * Call from set_up_before_class().
	 */
	private static function remember_rows(): void {
		global $wpdb;
		self::$rows_before_class = self::all_rows();
	}

	/**
	 * Call from tear_down_after_class(): the fixture left nothing behind.
	 *
	 * @throws \PHPUnit\Framework\AssertionFailedError When rows remain.
	 */
	private static function assert_nothing_left(): void {
		global $wpdb;
		$after = self::all_rows();
		if ( $after !== self::$rows_before_class ) {
			throw new \PHPUnit\Framework\AssertionFailedError( 'The large-data fixture left rows behind: ' . wp_json_encode( $after ) . ' instead of ' . wp_json_encode( self::$rows_before_class ) );
		}
	}

	/**
	 * Print a measurement for the nightly run (stderr: PHPUnit fails on output during a test).
	 *
	 * @param string $label   What was measured.
	 * @param float  $seconds Seconds.
	 */
	private function record_time( string $label, float $seconds ): void {
		fwrite( STDERR, sprintf( "\n[large-data] %s: %.3f s", $label, $seconds ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}
}
