<?php
/**
 * Kind (f): comments in the trash longer than EMPTY_TRASH_DAYS (SPEC §8 F3).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Comments::NOT_ORDER_NOTE is a constant with no values; table names come from $wpdb.

namespace Performant\DatabaseCleanup\Kinds;

/**
 * Trashed comments whose _wp_trash_meta_time is older than EMPTY_TRASH_DAYS, as core's wp_scheduled_delete() decides.
 * Order notes are never matched (SPEC §11).
 */
class TrashedComments implements Kind {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'trashed_comments';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Comments in the trash', 'performant-database-cleanup' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function describe(): string {
		return sprintf(
			/* translators: %d: number of days. */
			__( 'Comments that have been in the trash for more than %d days.', 'performant-database-cleanup' ),
			TrashedPosts::days()
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function object_type(): string {
		return 'comment';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $now Unix time of the count.
	 * @param int $cap Stop at this many rows.
	 */
	public function count( int $now, int $cap = self::CAP ): array {
		return Comments::count( $this->where( $now ), $cap );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $now   Unix time of the count.
	 * @param int $limit Rows to return.
	 */
	public function examples( int $now, int $limit = 5 ): array {
		return Comments::examples( $this->where( $now ), $limit );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $now   Unix time of the count.
	 * @param int $limit Rows to return.
	 */
	public function ids( int $now, int $limit ): array {
		return Comments::ids( $this->where( $now ), $limit );
	}

	/**
	 * The WHERE clause on `{$wpdb->comments} c`, values prepared.
	 *
	 * @param int $now Unix time of the count.
	 * @return string
	 */
	private function where( int $now ): string {
		global $wpdb;

		// A trashed comment without _wp_trash_meta_time is not matched; core does not delete it either.
		return $wpdb->prepare(
			"c.comment_approved = 'trash' AND " . Comments::NOT_ORDER_NOTE . "
			AND EXISTS ( SELECT 1 FROM {$wpdb->commentmeta} m
				WHERE m.comment_id = c.comment_ID AND m.meta_key = '_wp_trash_meta_time'
				AND CAST( m.meta_value AS UNSIGNED ) < %d )",
			$now - TrashedPosts::days() * DAY_IN_SECONDS
		);
	}
}
