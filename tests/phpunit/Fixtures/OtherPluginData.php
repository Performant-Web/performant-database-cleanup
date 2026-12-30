<?php
/**
 * The fixture and the run helper shared by ListIsClosedTest and OtherPluginsUntouchedTest (SPEC §12, P1 and P2).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.SlowDBQuery -- Test code: it builds and reads rows directly; table names come from $wpdb.

namespace Performant\DatabaseCleanup\Tests\Fixtures;

use Performant\DatabaseCleanup\Count\Ticket;

/**
 * WordPress's own clutter beside another plugin's data, and a run of the seven kinds written without the Cleaner.
 *
 * Until Run\Cleaner exists, run_all_kinds() deletes the way SPEC F4 requires: wp_delete_post(), wp_delete_comment(),
 * delete_transient(), delete_metadata_by_mid(). The Cleaner's issue switches both tests to it.
 */
trait OtherPluginData {

	/**
	 * Post types whose rows must never change.
	 *
	 * @var list<string>
	 */
	private $stay_types = array( 'otherplugin_slide', 'otherplugin_item', 'attachment', 'product', 'product_variation', 'shop_order', 'shop_order_refund' );

		/**
		 * Ids of the posts the simulated WooCommerce block made, removed in remove_simulated_woocommerce().
		 *
		 * @var list<int>
		 */
		private $simulated_posts = array();

		/**
		 * Ids of the comments the simulated block made.
		 *
		 * @var list<int>
		 */
		private $simulated_comments = array();

		/**
		 * Whether the simulated block registered the WooCommerce post types itself.
		 *
		 * @var bool
		 */
		private $registered_simulated_types = false;

	/**
	 * Rows the seven kinds match in the fixture, by kind key.
	 *
	 * @var array<string, int>
	 */
	private $expected_matches = array(
		'revisions'          => 3,
		'auto_drafts'        => 1,
		'trashed_posts'      => 1,
		'expired_transients' => 2,
		'spam_comments'      => 1,
		'trashed_comments'   => 1,
		'orphaned_meta'      => 6,
	);

	private function register_other_plugin_types(): void {
		register_post_type( 'otherplugin_slide', array( 'show_ui' => false ) );
		register_post_type( 'otherplugin_item', array( 'show_ui' => true ) );
	}

	private function unregister_other_plugin_types(): void {
		unregister_post_type( 'otherplugin_slide' );
		unregister_post_type( 'otherplugin_item' );
	}

	/**
	 * A post row of $type dated $days_ago days back; trashed ones also get _wp_trash_meta_time.
	 *
	 * @param string $type        Post type.
	 * @param string $status      Post status.
	 * @param int    $days_ago    Age in days (of the date, and of the trashing).
	 * @param int    $post_parent Parent id.
	 * @return int
	 */
	private function make_post( string $type, string $status, int $days_ago = 0, int $post_parent = 0 ): int {
		$time = time() - $days_ago * DAY_IN_SECONDS;
		$id   = wp_insert_post(
			array(
				'post_type'     => $type,
				'post_status'   => $status,
				'post_title'    => "{$type} {$days_ago}",
				'post_name'     => 'inherit' === $status ? "{$post_parent}-revision-v1-{$days_ago}-" . wp_generate_password( 6, false ) : '',
				'post_parent'   => $post_parent,
				'post_date'     => wp_date( 'Y-m-d H:i:s', $time ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $time ),
			)
		);
		if ( 'trash' === $status ) {
			update_post_meta( $id, '_wp_trash_meta_time', $time );
		}
		return $id;
	}

	private function make_comment( int $post_id, string $approved, string $type = 'comment', int $trashed_days_ago = 0 ): int {
		$id = wp_insert_comment(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => $approved,
				'comment_type'     => $type,
				'comment_content'  => 'Fixture',
			)
		);
		if ( $trashed_days_ago ) {
			add_comment_meta( $id, '_wp_trash_meta_time', time() - $trashed_days_ago * DAY_IN_SECONDS );
		}
		return (int) $id;
	}

	/**
	 * Build the clutter that should go and the data that must stay.
	 */
	private function build_fixture(): void {
		global $wpdb;

		$this->register_other_plugin_types();

		// WordPress's clutter.
		$parent = $this->make_post( 'post', 'publish' );
		for ( $i = 0; $i < 8; $i++ ) {
			$this->make_post( 'revision', 'inherit', 40 + $i, $parent );
		}
		$this->make_post( 'post', 'auto-draft', 8 );
		$this->make_post( 'post', 'trash', 31 );
		set_transient( 'perfdbc_fixture_a', 'a', HOUR_IN_SECONDS );
		set_transient( 'perfdbc_fixture_b', 'b', HOUR_IN_SECONDS );
		update_option( '_transient_timeout_perfdbc_fixture_a', time() - 100 );
		update_option( '_transient_timeout_perfdbc_fixture_b', time() - 200 );
		$this->make_comment( $parent, 'spam' );
		$this->make_comment( $parent, 'trash', 'comment', 31 );
		$this->build_meta_fixture( $parent );

		// Another plugin's data.
		$table = $wpdb->prefix . 'otherplugin_data';
		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$table}" );
		$wpdb->query( "CREATE TABLE {$table} ( id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, v VARCHAR(20) NOT NULL ) ENGINE=InnoDB" );
		for ( $i = 0; $i < 10; $i++ ) {
			$wpdb->insert( $table, array( 'v' => "row{$i}" ) );
		}
		update_option( 'otherplugin_settings', array( 'a' => 1 ), true );
		update_option( 'otherplugin_big', str_repeat( 'x', 2000 ), true );
		set_transient( 'otherplugin_cache', 'live', DAY_IN_SECONDS );
		update_option( '_transient_otherplugin_noexpiry', 'value-only', false );

		$this->make_post( 'otherplugin_slide', 'publish' );
		$this->make_post( 'otherplugin_slide', 'publish' );
		$this->make_post( 'otherplugin_slide', 'trash', 40 );
		$this->make_post( 'otherplugin_item', 'publish' );
		$this->make_post( 'otherplugin_item', 'publish' );
		$this->make_post( 'attachment', 'trash', 40 );
	}

	/**
	 * Two orphans in each meta table (one with another plugin's key: the parent is missing, so it goes), and the
	 * meta rows that must stay: of a live post, comment and term, with object id 0, and usermeta.
	 *
	 * @param int $post_id A live post.
	 */
	private function build_meta_fixture( int $post_id ): void {
		global $wpdb;

		$comment = $this->make_comment( $post_id, '1' );
		$term    = (int) wp_insert_term( 'Fixture term ' . wp_generate_password( 6, false ), 'category' )['term_id'];
		add_post_meta( $post_id, 'otherplugin_keep', 'v' );
		add_comment_meta( $comment, 'otherplugin_keep', 'v' );
		add_term_meta( $term, 'otherplugin_keep', 'v' );
		add_user_meta( 1, 'otherplugin_keep', 'v' );

		$tables = array(
			array( $wpdb->postmeta, 'post_id' ),
			array( $wpdb->commentmeta, 'comment_id' ),
			array( $wpdb->termmeta, 'term_id' ),
		);
		foreach ( $tables as $i => $table ) {
			$missing = 990000 + $i;
			$this->insert_meta( $table[0], $table[1], $missing, 'orphan', 'x' );
			$this->insert_meta( $table[0], $table[1], $missing, 'otherplugin_orphan', 'x' );
			$this->insert_meta( $table[0], $table[1], 0, 'otherplugin_keep', 'zero' );
		}
		$this->insert_meta( $wpdb->usermeta, 'user_id', 990000, 'otherplugin_keep', 'x' );
	}

	/**
	 * One meta row, inserted directly: WordPress's API cannot make a row whose parent is missing.
	 *
	 * @param string $table     Meta table.
	 * @param string $column    Object column.
	 * @param int    $object_id Object id.
	 * @param string $key       Meta key.
	 * @param string $value     Meta value.
	 */
	private function insert_meta( string $table, string $column, int $object_id, string $key, string $value ): void {
		global $wpdb;

		$wpdb->insert(
			$table,
			array(
				$column      => $object_id,
				'meta_key'   => $key,
				'meta_value' => $value,
			)
		);
	}

	/**
	 * The WooCommerce cases need WooCommerce. Without it they skip, with the reason, so the report shows it.
	 */
	private function skip_without_woocommerce(): void {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active: the order, product and order-note cases need it (.dev.env WOOCOMMERCE=on).' );
		}
	}

	/**
	 * Products, a live and a trashed order, and order notes. Call only after skip_without_woocommerce().
	 */
	private function build_woocommerce_fixture(): void {
		$product = $this->make_post( 'product', 'publish' );
		$this->make_post( 'product', 'publish' );
		$this->make_post( 'product', 'publish' );
		$this->make_post( 'product_variation', 'publish', 0, $product );

		$live   = wc_create_order();
		$old    = wc_create_order();
		$old_id = $old->get_id();
		$old->delete( false );
		update_post_meta( $old_id, '_wp_trash_meta_time', time() - 40 * DAY_IN_SECONDS );

		$this->make_comment( $live->get_id(), 'spam', 'order_note' );
		$this->make_comment( $live->get_id(), 'trash', 'order_note', 40 );
	}

	/**
	 * Without WooCommerce, the order, refund, product and order-note rows the real cases use. The types are registered
	 * with show_ui true, so only each kind's own exclusion keeps these rows out. Undone by remove_simulated_woocommerce().
	 */
	private function build_simulated_woocommerce_fixture(): void {
		foreach ( array( 'shop_order', 'shop_order_refund', 'product', 'product_variation' ) as $type ) {
			register_post_type( $type, array( 'show_ui' => true ) );
		}
		$this->registered_simulated_types = true;

		$live = $this->simulated_post( 'shop_order', 'publish' );
		$this->simulated_post( 'shop_order', 'trash', 40 );
		$this->simulated_post( 'shop_order', 'auto-draft', 30 );
		$this->simulated_post( 'shop_order_refund', 'auto-draft', 30 );
		$product = $this->simulated_post( 'product', 'publish' );
		$this->simulated_post( 'product', 'publish' );
		$this->simulated_post( 'product_variation', 'publish', 0, $product );

		$this->simulated_comment( $live, 'spam', 'order_note' );
		$this->simulated_comment( $live, 'trash', 'order_note', 40 );
	}

	private function simulated_post( string $type, string $status, int $days_ago = 0, int $post_parent = 0 ): int {
		$id = $this->make_post( $type, $status, $days_ago, $post_parent );

		$this->simulated_posts[] = $id;
		return $id;
	}

	private function simulated_comment( int $post_id, string $approved, string $type, int $trashed_days_ago = 0 ): void {
		$this->simulated_comments[] = $this->make_comment( $post_id, $approved, $type, $trashed_days_ago );
	}

	/**
	 * Removes the simulated rows and unregisters the types the block registered.
	 */
	private function remove_simulated_woocommerce(): void {
		foreach ( $this->simulated_comments as $id ) {
			wp_delete_comment( $id, true );
		}
		foreach ( $this->simulated_posts as $id ) {
			wp_delete_post( $id, true );
		}
		$this->simulated_posts    = array();
		$this->simulated_comments = array();
		if ( $this->registered_simulated_types ) {
			foreach ( array( 'shop_order', 'shop_order_refund', 'product', 'product_variation' ) as $type ) {
				unregister_post_type( $type );
			}
			$this->registered_simulated_types = false;
		}
	}

	/**
	 * Row counts of everything that must stay as it is, for a before and after comparison.
	 *
	 * @return array<string, int>
	 */
	private function snapshot_must_stay(): array {
		global $wpdb;

		$snapshot = array();
		// A temporary table in the test run, so SHOW TABLES cannot list it.
		$own_table              = $wpdb->prefix . 'otherplugin_data';
		$snapshot[ $own_table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$own_table}" );

		$like = array( $wpdb->esc_like( $wpdb->prefix . 'wc_' ) . '%', $wpdb->esc_like( $wpdb->prefix . 'woocommerce_' ) . '%' );
		foreach ( $like as $pattern ) {
			foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pattern ) ) as $table ) {
				$snapshot[ $table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
			}
		}
		foreach ( $this->stay_types as $type ) {
			$snapshot[ "post:{$type}" ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", $type ) );
		}
		$snapshot['comment:order_note']  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_type = 'order_note'" );
		$snapshot['options:otherplugin'] = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				'%' . $wpdb->esc_like( 'otherplugin_' ) . '%',
				'%' . $wpdb->esc_like( '_transient_timeout_otherplugin_' ) . '%'
			)
		);
		foreach ( array( 'postmeta', 'commentmeta', 'termmeta' ) as $name ) {
			$snapshot[ "meta:{$name}:otherplugin_keep" ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->$name} WHERE meta_key = 'otherplugin_keep'" );
		}
		$snapshot['usermeta'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta}" );
		ksort( $snapshot );
		return $snapshot;
	}

	/**
	 * Names of the expired transients' timeout and value rows, before a run.
	 *
	 * @param int $now Unix time.
	 * @return list<string>
	 */
	private function expired_transient_row_names( int $now ): array {
		$kind  = Ticket::kind( 'expired_transients' );
		$names = array();
		foreach ( $kind->ids( $now, 500 ) as $timeout ) {
			$names[] = $timeout;
			$names[] = str_replace( '_timeout_', '_', $timeout );
		}
		return $names;
	}

	/**
	 * The count of each kind.
	 *
	 * @param int $now Unix time.
	 * @return array<string, int>
	 */
	private function count_all_kinds( int $now ): array {
		$counts = array();
		foreach ( Ticket::kinds() as $key => $kind ) {
			$counts[ $key ] = $kind->count( $now )['number'];
		}
		return $counts;
	}

	/**
	 * Run every kind in F3 order (orphaned meta last): batches of 500 ids until none are left, each deleted through WordPress's functions.
	 *
	 * @param int $now Unix time.
	 */
	private function run_all_kinds( int $now ): void {
		foreach ( Ticket::kinds() as $key => $kind ) {
			for ( $batch = 0; $batch < 50; $batch++ ) {
				$ids = $kind->ids( $now, 500 );
				if ( array() === $ids ) {
					continue 2;
				}
				foreach ( $ids as $id ) {
					$this->delete_one( $kind->object_type(), $id );
				}
			}
			$this->fail( "Kind {$key} still matched rows after 50 batches." );
		}
	}

	/**
	 * Delete one matched row the way SPEC F4 says.
	 *
	 * @param string     $type Object type of the kind.
	 * @param int|string $id   Id, or the timeout option name for a transient.
	 */
	private function delete_one( string $type, $id ): void {
		if ( 'meta' === $type ) {
			list( $meta_type, $meta_id ) = explode( ':', (string) $id, 2 );
			delete_metadata_by_mid( $meta_type, (int) $meta_id );
		} elseif ( 'post' === $type ) {
			wp_delete_post( (int) $id, true );
		} elseif ( 'comment' === $type ) {
			wp_delete_comment( (int) $id, true );
		} elseif ( 0 === strpos( (string) $id, '_site_transient_timeout_' ) ) {
			delete_site_transient( substr( (string) $id, strlen( '_site_transient_timeout_' ) ) );
		} else {
			delete_transient( substr( (string) $id, strlen( '_transient_timeout_' ) ) );
		}
	}
}
