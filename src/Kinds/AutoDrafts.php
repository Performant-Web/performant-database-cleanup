<?php
/**
 * Kind (b): old auto-drafts (SPEC §8 F3).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Kinds;

/**
 * Auto-drafts older than 7 days, the age core's wp_delete_auto_drafts() uses. Orders are never matched (SPEC §11).
 */
class AutoDrafts implements Kind {

	const DAYS = 7;

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'auto_drafts';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Old auto-drafts', 'performant-database-cleanup' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function describe(): string {
		return sprintf(
			/* translators: %d: number of days. */
			__( 'Empty drafts WordPress saved automatically more than %d days ago.', 'performant-database-cleanup' ),
			self::DAYS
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
	 * The WHERE clause on `{$wpdb->posts} p`, values prepared.
	 *
	 * @param int $now Unix time of the count.
	 * @return string
	 */
	private function where( int $now ): string {
		global $wpdb;

		return $wpdb->prepare(
			"p.post_status = 'auto-draft' AND p.post_date < %s AND p.post_type NOT IN ( 'shop_order', 'shop_order_refund' )",
			Posts::site_time( $now - self::DAYS * DAY_IN_SECONDS )
		);
	}
}
