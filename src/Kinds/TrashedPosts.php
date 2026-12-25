<?php
/**
 * Kind (c): posts in the trash longer than EMPTY_TRASH_DAYS (SPEC §8 F3).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is prepared by Posts::in_list(); table names come from $wpdb.

namespace Performant\DatabaseCleanup\Kinds;

/**
 * Trashed posts whose _wp_trash_meta_time is older than EMPTY_TRASH_DAYS, as core's wp_scheduled_delete() decides.
 */
class TrashedPosts implements Kind {

	/**
	 * Never matched: orders (SPEC §11), and attachments, whose deletion removes their files (Must never 1).
	 */
	const EXCLUDED_TYPES = array( 'shop_order', 'shop_order_refund', 'attachment' );

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'trashed_posts';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Posts in the trash', 'performant-database-cleanup' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function describe(): string {
		return sprintf(
			/* translators: %d: number of days. */
			__( 'Posts and pages that have been in the trash for more than %d days.', 'performant-database-cleanup' ),
			self::days()
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function object_type(): string {
		return 'post';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $now Unix time of the count.
	 * @param int $cap Stop at this many rows.
	 */
	public function count( int $now, int $cap = self::CAP ): array {
		return Posts::count( $this->where( $now ), $cap );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $now   Unix time of the count.
	 * @param int $limit Rows to return.
	 */
	public function examples( int $now, int $limit = 5 ): array {
		return Posts::examples( $this->where( $now ), $limit );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $now   Unix time of the count.
	 * @param int $limit Rows to return.
	 */
	public function ids( int $now, int $limit ): array {
		return Posts::ids( $this->where( $now ), $limit );
	}

	/**
	 * Days a post stays in the trash: EMPTY_TRASH_DAYS, or core's 30 when it is not defined.
	 *
	 * @return int
	 */
	public static function days(): int {
		return defined( 'EMPTY_TRASH_DAYS' ) ? (int) EMPTY_TRASH_DAYS : 30;
	}

	/**
	 * Post types with an admin screen, read at count time (SPEC §11, §15 item 3), minus the excluded ones.
	 *
	 * @return list<string>
	 */
	public static function post_types(): array {
		$types = get_post_types( array( 'show_ui' => true ) );
		return array_values( array_diff( array_values( $types ), self::EXCLUDED_TYPES ) );
	}

	/**
	 * The WHERE clause on `{$wpdb->posts} p`, values prepared.
	 *
	 * @param int $now Unix time of the count.
	 * @return string
	 */
	private function where( int $now ): string {
		global $wpdb;

		$types = self::post_types();
		if ( array() === $types ) {
			return '1 = 0';
		}
		$in = Posts::in_list( $types );

		// A trashed post without _wp_trash_meta_time is not matched; core does not delete it either.
		return $wpdb->prepare(
			"p.post_status = 'trash' AND p.post_type IN {$in}
			AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m
				WHERE m.post_id = p.ID AND m.meta_key = '_wp_trash_meta_time'
				AND CAST( m.meta_value AS UNSIGNED ) < %d )",
			$now - self::days() * DAY_IN_SECONDS
		);
	}
}
