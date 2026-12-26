import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, testsCli, ourLogLines, readDebugLog } from './utils/debug-log';

test.describe( 'Delete', () => {
	test.beforeEach( () => clearDebugLog() );

	test( 'count, delete, result and log line for old auto-drafts', async ( { admin, page } ) => {
		testsCli( 'wp option delete perfdbc_settings' );
		testsCli( 'wp eval-file wp-content/plugins/performant-database-cleanup/tests/e2e/fixtures/old-auto-drafts.php' );

		await admin.visitAdminPage( 'tools.php?page=performant-database-cleanup' );
		const row = page.getByRole( 'row', { name: /Old auto-drafts/ } );
		await row.getByRole( 'button', { name: 'Count' } ).click();
		await page.getByLabel( 'I have a backup' ).check();
		await row.getByRole( 'button', { name: 'Delete 2 items' } ).click();
		await expect( row.getByText( 'Removed 2 items.' ) ).toBeVisible( { timeout: 90_000 } );

		const first = page.locator( '#perfdbc-log tbody tr' ).first();
		await expect( first ).toContainText( 'Old auto-drafts' );
		await expect( first ).toContainText( '2' );
		await expect( first ).toContainText( 'Done' );

		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );
} );
