<?php
/**
 * The readme's quoted screen messages and defaults match the code (issue #115, QUALITY §9).
 *
 * @package Performant\DatabaseCleanup
 */

namespace Performant\DatabaseCleanup\Tests;

use Performant\DatabaseCleanup\Count\Ticket;
use Performant\DatabaseCleanup\Kinds\AutoDrafts;
use Performant\DatabaseCleanup\Kinds\Revisions;
use WP_UnitTestCase;

/**
 * Reads readme.txt, so it cannot drift from what the screens say and the defaults do.
 */
class ReadmeClaimsTest extends WP_UnitTestCase {

	private function readme(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file in a test.
	}

	/**
	 * Everything the plugin can print, from the PHP and JS sources (curly quotes included as typed).
	 */
	private function sources(): string {
		$root = dirname( __DIR__, 2 );
		$text = '';
		foreach ( array( '/src', '/assets/js' ) as $dir ) {
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( in_array( $file->getExtension(), array( 'php', 'js' ), true ) ) {
					$text .= file_get_contents( $file->getPathname() ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local files in a test.
				}
			}
		}
		return $text;
	}

	/**
	 * Quoted messages in the FAQ headings and answers.
	 *
	 * @return list<string>
	 */
	private function quoted_messages(): array {
		$readme = $this->readme();
		$start  = strpos( $readme, '== Frequently Asked Questions ==' );
		$end    = strpos( $readme, '== Privacy ==' );
		$faq    = substr( $readme, $start, $end - $start );
		preg_match_all( '/"([^"\n]+)"|“([^”\n]+)”/u', $faq, $found, PREG_SET_ORDER );
		$messages = array();
		foreach ( $found as $match ) {
			$messages[] = '' !== $match[1] ? $match[1] : $match[2];
		}
		return array_values( array_unique( $messages ) );
	}

	public function test_the_faq_quotes_messages_the_code_prints() {
		$sources  = $this->sources();
		$messages = $this->quoted_messages();
		$this->assertContains( 'Nothing counted in the last 15 minutes. Count first.', $messages, 'The parser reads the FAQ.' );

		foreach ( $messages as $message ) {
			// Messages with a placeholder (<plugin>) or a number, and the "100,000 or more" example, are matched on their fixed words.
			$parts = array_map( 'trim', preg_split( '/<[^>]+>|[\d,]{4,}/', $message ) );
			usort( $parts, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
			$fixed = rtrim( $parts[0], ':.' );
			$this->assertNotSame( '', $fixed );
			$this->assertTrue(
				false !== stripos( $sources, $fixed ) || false !== stripos( $sources, str_replace( array( '“', '”' ), '', $fixed ) ),
				"The readme quotes \"$message\" but it is not in src/ or assets/js/."
			);
		}
	}

	/**
	 * Issue #141: the readme says orphaned meta is deleted as the seventh kind, not only counted.
	 */
	public function test_the_readme_names_seven_deleted_kinds_and_no_longer_says_orphaned_meta_is_only_counted() {
		$readme = $this->readme();

		$this->assertCount( 7, Ticket::KEYS );
		$this->assertStringContainsString( 'Only seven kinds of WordPress\'s own clutter are ever deleted', $readme );
		$this->assertStringContainsString( 'post, comment and term meta whose post, comment or term no longer exists (rows with id 0 are never touched)', $readme );
		$this->assertStringNotContainsString( 'Only six kinds', $readme );
		$this->assertStringNotContainsString( 'only counts them', $readme );
		$this->assertStringNotContainsString( 'only counted', $readme );
	}

	/**
	 * Issue #142: 0.1.0 ships the seventh kind, so its changelog entry says so and there is no Unreleased heading.
	 */
	public function test_the_0_1_0_changelog_names_seven_kinds_and_orphaned_meta() {
		$readme = $this->readme();
		$start  = strpos( $readme, '= 0.1.0 =' );
		$entry  = substr( $readme, $start, strlen( $readme ) - $start );

		$this->assertStringNotContainsString( '= Unreleased =', $readme );
		$this->assertStringNotContainsString( 'six kinds', $readme );
		$this->assertStringContainsString( 'cleans seven kinds', $entry );
		$this->assertStringContainsString( 'orphaned', $entry );
	}

	public function test_the_readme_defaults_are_the_codes() {
		$readme = $this->readme();

		$this->assertSame( 30, Revisions::DEFAULT_DAYS );
		$this->assertSame( 5, Revisions::DEFAULT_KEEP );
		$this->assertSame( 7, AutoDrafts::DAYS );
		$this->assertSame( 900, Ticket::TTL );

		$this->assertStringContainsString( sprintf( 'revisions older than %d days (the newest %d of each post are kept)', Revisions::DEFAULT_DAYS, Revisions::DEFAULT_KEEP ), $readme );
		$this->assertStringContainsString( sprintf( 'auto-drafts older than %d days', AutoDrafts::DAYS ), $readme );
		$this->assertStringContainsString( sprintf( 'count is kept for %d minutes', Ticket::TTL / MINUTE_IN_SECONDS ), $readme );
		$this->assertStringContainsString( sprintf( 'in the last %d minutes', Ticket::TTL / MINUTE_IN_SECONDS ), $readme );
	}
}
