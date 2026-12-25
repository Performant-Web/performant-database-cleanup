<?php
/**
 * Kind (a): old revisions, keeping the newest few of each post (SPEC §8 F3).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- A capped count of core's own rows; nothing to cache, the count must be live.

namespace Performant\DatabaseCleanup\Kinds;

/**
 * Revisions older than N days, except the newest M revisions of each post whatever their age.
 */
class Revisions implements Kind {

	const OPTION       = 'perfdbc_settings';
	const DEFAULT_DAYS = 30;
	const DEFAULT_KEEP = 5;
	const MAX_DAYS     = 3650;
	const MAX_KEEP     = 100;

	/**
	 * Age in days a revision must pass.
	 *
	 * @var int
	 */
	private $days;

	/**
	 * Newest revisions kept per post.
	 *
	 * @var int
	 */
	private $keep;

	/**
	 * Out-of-range values fall back to the defaults.
	 *
	 * @param int $days Age in days (1–3650).
	 * @param int $keep Newest revisions kept per post (1–100).
	 */
	public function __construct( int $days = self::DEFAULT_DAYS, int $keep = self::DEFAULT_KEEP ) {
		$this->days = ( $days >= 1 && $days <= self::MAX_DAYS ) ? $days : self::DEFAULT_DAYS;
		$this->keep = ( $keep >= 1 && $keep <= self::MAX_KEEP ) ? $keep : self::DEFAULT_KEEP;
	}

	/**
	 * Age in days a revision must pass.
	 */
	public function days(): int {
		return $this->days;
	}

	/**
	 * Newest revisions kept per post.
	 */
	public function keep(): int {
		return $this->keep;
	}

	/**
	 * The kind with N and M from perfdbc_settings.
	 *
	 * @return self
	 */
	public static function from_settings(): self {
		$settings = get_option( self::OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();
		$days     = isset( $settings['revisions_days'] ) && is_numeric( $settings['revisions_days'] ) ? (int) $settings['revisions_days'] : self::DEFAULT_DAYS;
		$keep     = isset( $settings['revisions_keep'] ) && is_numeric( $settings['revisions_keep'] ) ? (int) $settings['revisions_keep'] : self::DEFAULT_KEEP;
		return new self( $days, $keep );
	}

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'revisions';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Old revisions', 'performant-database-cleanup' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function describe(): string {
		return sprintf(
			/* translators: 1: number of days, 2: number of revisions kept per post. */
			__( 'Revisions older than %1$d days, keeping the newest %2$d of each post.', 'performant-database-cleanup' ),
			$this->days,
			$this->keep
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
	 * Why a correlated EXISTS with OFFSET M-1: it reads the post's revisions through the post_parent index
	 * and stops at the M-th newer one instead of counting them all, and it runs on every MySQL and
	 * MariaDB version we support (window functions need MySQL 8). A revision is matched only when at
	 * least M revisions of the same post are newer (later post_date, then higher ID), so the newest M of
	 * every post are always kept, whatever their age. Newest ids first, as newer revisions mostly have
	 * higher ids, so the M newer ones are usually the first M read.
	 *
	 * @param int $now Unix time of the count.
	 * @return string
	 */
	private function where( int $now ): string {
		global $wpdb;

		return $wpdb->prepare(
			"p.post_type = 'revision' AND p.post_date < %s
			AND EXISTS ( SELECT 1 FROM {$wpdb->posts} n
				WHERE n.post_parent = p.post_parent AND n.post_type = 'revision'
				AND ( n.post_date > p.post_date OR ( n.post_date = p.post_date AND n.ID > p.ID ) )
				ORDER BY n.ID DESC LIMIT 1 OFFSET %d )",
			Posts::site_time( $now - $this->days * DAY_IN_SECONDS ),
			$this->keep - 1
		);
	}
}
