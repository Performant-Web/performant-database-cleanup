<?php
/**
 * The interface of one clean-up kind (SPEC §9 component 4, §8 F3).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Kinds;

/**
 * One kind of WordPress's own leftover rows: its criteria, a capped count, examples and batches of ids.
 * No method writes anything.
 */
interface Kind {

	/**
	 * Every count stops at this many rows (SPEC §10).
	 */
	const CAP = 100000;

	/**
	 * The kind's key: the REST `kind` value and the key in perfdbc_counts and perfdbc_ticket_<kind>.
	 *
	 * @return string
	 */
	public function key(): string;

	/**
	 * Translated short name, e.g. "Old revisions".
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * One plain translated sentence with the criteria and their current numbers.
	 *
	 * @return string
	 */
	public function describe(): string;

	/**
	 * The kind of object the ids are (`post`, `comment`, `transient`); the Cleaner picks the delete function by it.
	 *
	 * @return string
	 */
	public function object_type(): string;

	/**
	 * Matching rows, in one query capped at $cap rows.
	 *
	 * @param int $now Unix time the count is made at; every age is measured against it.
	 * @param int $cap Stop counting at this many rows.
	 * @return array{ number: int, bytes: int|null } Rows matched and the bytes they hold, null when the database cannot tell.
	 * @throws \RuntimeException When the query fails.
	 */
	public function count( int $now, int $cap = self::CAP ): array;

	/**
	 * Up to $limit matching rows, oldest first, to show before a run.
	 *
	 * @param int $now   Unix time the count is made at.
	 * @param int $limit Rows to return.
	 * @return list<array{ title: string, date: string, type: string }>
	 */
	public function examples( int $now, int $limit = 5 ): array;

	/**
	 * The next batch of matching ids, in ascending order.
	 *
	 * @param int $now   Unix time the count was made at.
	 * @param int $limit Batch size (500 or fewer).
	 * @return list<int|string>
	 */
	public function ids( int $now, int $limit ): array;
}
