<?php
/**
 * Deletions go through WordPress's own functions (SPEC §8 F4).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests\Run;

use Performant\DatabaseCleanup\Kinds\Posts;

/**
 * Covers the hooks a run fires and the absence of hand-written DELETEs.
 */
class WordPressApiTest extends RunTestCase {

	/**
	 * Hooks seen.
	 *
	 * @var string[]
	 */
	private array $seen = array();

	/**
	 * DELETEs on posts or comments issued from src/Run, or on meta not through delete_metadata_by_mid().
	 *
	 * @var string[]
	 */
	private array $bad = array();

	/**
	 * DELETEs seen with the Cleaner on the stack, so the watch cannot pass by seeing nothing.
	 *
	 * @var int
	 */
	private int $cleaner_deletes = 0;

	/**
	 * Record the core hooks and watch the queries.
	 */
	private function watch(): void {
		foreach ( array( 'before_delete_post', 'deleted_post', 'delete_comment', 'delete_post_meta', 'delete_comment_meta', 'delete_term_meta' ) as $name ) {
			add_action(
				$name,
				function () use ( $name ) {
					$this->seen[] = $name;
				}
			);
		}
		add_filter(
			'query',
			function ( $sql ) {
				$trace = implode( ' ', wp_debug_backtrace_summary( null, 0, false ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				// Frames are class names (Run\Cleaner::delete), not paths. A DELETE under the Cleaner must come from WordPress's own function.
				$by_cleaner = false !== strpos( $trace, 'Run\\Cleaner::' );
				$by_core    = preg_match( '/\b(wp_delete_post|wp_delete_comment|delete_metadata_by_mid)\b/', $trace );
				if ( $by_cleaner && preg_match( '/^\s*DELETE\b/i', $sql ) ) {
					++$this->cleaner_deletes;
				}
				if ( $by_cleaner && ! $by_core && preg_match( '/^\s*DELETE\s+FROM\s+\S*(posts|comments|postmeta|commentmeta|termmeta)\b/i', $sql ) ) {
					$this->bad[] = $sql;
				}
				return $sql;
			}
		);
	}

	/**
	 * Run a kind to its end.
	 *
	 * @param string $key Kind key.
	 */
	private function run_kind( string $key ): void {
		$this->assertGreaterThan( 0, $this->count_and_start( $key ) );
		$this->step_to_end( $key );
	}

	public function test_deleting_fires_core_hooks_and_issues_no_delete_on_posts_or_comments() {
		$old    = time() - 40 * DAY_IN_SECONDS;
		$parent = self::factory()->post->create();
		$post   = self::factory()->post->create( array( 'post_status' => 'trash' ) );
		update_post_meta( $post, '_wp_trash_meta_time', $old );
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $parent,
				'comment_approved' => 'trash',
			)
		);
		update_comment_meta( $comment, '_wp_trash_meta_time', $old );
		for ( $i = 0; $i < 7; $i++ ) {
			self::factory()->post->create(
				array(
					'post_type'   => 'revision',
					'post_status' => 'inherit',
					'post_parent' => $parent,
					'post_date'   => Posts::site_time( $old ),
				)
			);
		}
		$this->watch();

		foreach ( array( 'revisions', 'trashed_posts', 'trashed_comments' ) as $key ) {
			$this->run_kind( $key );
		}
		$this->assertNull( get_post( $post ) );
		$this->assertContains( 'before_delete_post', $this->seen );
		$this->assertContains( 'deleted_post', $this->seen );
		$this->assertContains( 'delete_comment', $this->seen );
		$this->assertGreaterThan( 0, $this->cleaner_deletes );
		$this->assertSame( array(), $this->bad );
	}

	public function test_orphaned_meta_goes_through_delete_metadata_by_mid() {
		$ids = array(
			'post'    => $this->orphan( 'post' ),
			'comment' => $this->orphan( 'comment' ),
			'term'    => $this->orphan( 'term' ),
		);
		$this->watch();

		$this->run_kind( 'orphaned_meta' );

		foreach ( $ids as $type => $meta_id ) {
			$this->assertFalse( $this->meta_exists( $type, $meta_id ) );
			$this->assertContains( "delete_{$type}_meta", $this->seen );
		}
		$this->assertGreaterThanOrEqual( 3, $this->cleaner_deletes );
		$this->assertSame( array(), $this->bad );
	}
}
