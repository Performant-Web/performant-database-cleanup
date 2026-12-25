<?php
/**
 * Kind (e): spam comments (SPEC §8 F3).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Kinds;

/**
 * Comments marked as spam, of any age. Order notes are never matched (SPEC §11).
 */
class SpamComments implements Kind {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'spam_comments';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Spam comments', 'performant-database-cleanup' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function describe(): string {
		return __( 'Comments marked as spam, of any age.', 'performant-database-cleanup' );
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
		return Comments::count( $this->where(), $cap );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $now   Unix time of the count.
	 * @param int $limit Rows to return.
	 */
	public function examples( int $now, int $limit = 5 ): array {
		return Comments::examples( $this->where(), $limit );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $now   Unix time of the count.
	 * @param int $limit Rows to return.
	 */
	public function ids( int $now, int $limit ): array {
		return Comments::ids( $this->where(), $limit );
	}

	/**
	 * The WHERE clause on `{$wpdb->comments} c`; it has no values to prepare.
	 *
	 * @return string
	 */
	private function where(): string {
		return "c.comment_approved = 'spam' AND " . Comments::NOT_ORDER_NOTE;
	}
}
