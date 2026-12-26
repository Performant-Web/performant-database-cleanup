<?php
/**
 * Test-only mu-plugin for tests/e2e/cancel-and-resume.spec.ts: a clean-up deletes one row per step, and
 * each step of the old auto-drafts job waits a second first, so a 30-row run lasts long enough to reload
 * the screen and press Cancel. Copied into wp-content/mu-plugins/ by the spec and removed after it.
 *
 * The wait is on the step's own hook, so it applies on Action Scheduler (which runs steps back to back in
 * one request) and on WP-Cron alike. After the wait the job state is read fresh, as it would be without
 * the wait, so a Cancel pressed during it is seen by that step.
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- a test-only fixture.

add_filter( 'perfdbc_batch_size', static fn(): int => 1 );

add_action(
	'perfdbc_loaded', // After the plugin registered its jobs, which resets the step hook's actions.
	static function (): void {
		add_action(
			'perfdbc_job_clean_auto_drafts',
			static function (): void {
				sleep( 1 );
				wp_cache_delete( 'perfdbc_jobs', 'options' );
			},
			0
		);
	}
);
