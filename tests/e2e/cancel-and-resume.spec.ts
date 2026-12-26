import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, testsCli, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F4: reopening the screen shows a running clean-up, and Cancel stops it after the current batch.
const FIXTURES = 'wp-content/plugins/performant-database-cleanup/tests/e2e/fixtures';
const SLOW_RUN = 'wp-content/mu-plugins/perfdbc-one-per-batch.php';
const STEP = { timeout: 90_000 };

test.describe( 'Cancel and resume', () => {
	test.beforeEach( () => {
		clearDebugLog();
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ FIXTURES }/one-per-batch.php ${ SLOW_RUN }` );
	} );

	test.afterEach( () => {
		testsCli( `rm -f ${ SLOW_RUN }` );
		expect( testsCli( 'ls wp-content/mu-plugins/ 2>/dev/null || true' ) ).not.toContain( 'perfdbc-one-per-batch.php' );
	} );

	test( 'reopening shows the running job; Cancel stops it after a batch', async ( { admin, page } ) => {
		testsCli( 'wp option delete perfdbc_settings || true' );
		testsCli( `wp eval-file ${ FIXTURES }/many-old-auto-drafts.php` );

		await admin.visitAdminPage( 'tools.php?page=performant-database-cleanup' );
		let row = page.locator( 'tr[data-kind="auto_drafts"]' );
		await row.getByRole( 'button', { name: 'Count' } ).click();
		await page.getByLabel( 'I have a backup' ).check();
		await row.getByRole( 'button', { name: 'Delete 30 items' } ).click();
		await expect( row ).toContainText( /Removing… [1-9]\d* of 30/, STEP );

		await page.reload();
		row = page.locator( 'tr[data-kind="auto_drafts"]' );
		await expect( row ).toContainText( /Removing… \d+ of 30/, STEP );
		await row.getByRole( 'button', { name: 'Cancel' } ).click();

		const result = row.getByText( /Cancelled\. Removed \d+ items\./ );
		await expect( result ).toBeVisible( STEP );
		const removed = Number( ( await result.textContent() )?.match( /Removed (\d+) items/ )?.[ 1 ] );
		expect( removed ).toBeGreaterThanOrEqual( 1 );
		expect( removed ).toBeLessThan( 30 );

		const newest = page.locator( '#perfdbc-log tbody tr' ).first();
		await expect( newest ).toContainText( 'Old auto-drafts' );
		await expect( newest.locator( 'td' ).nth( 2 ) ).toHaveText( String( removed ) );
		await expect( newest ).toContainText( 'Cancelled' );

		const left = testsCli( 'wp post list --post_status=auto-draft --format=count' ).trim();
		expect( Number( left ) ).toBe( 30 - removed );

		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );
} );
