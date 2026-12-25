import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog } from './utils/debug-log';

test.describe( 'Report', () => {
	test.beforeEach( () => clearDebugLog() );

	test( 'Tools → Database Cleanup shows the Tables and Autoload sections', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'tools.php' );
		await page.locator( '#menu-tools' ).getByRole( 'link', { name: 'Database Cleanup' } ).click();

		await expect( page.getByRole( 'heading', { level: 1, name: 'Database Cleanup' } ) ).toBeVisible();
		await expect( page.getByRole( 'heading', { name: 'Tables' } ) ).toBeVisible();
		await expect( page.getByRole( 'row', { name: /posts .*WordPress/ } ).first() ).toBeVisible();
		await expect( page.getByRole( 'heading', { name: 'Autoload' } ) ).toBeVisible();
		await expect( page.getByText( /Loaded on every page: [\d.,]+ KB/ ) ).toBeVisible();

		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'Count on Old auto-drafts shows a number in its row', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'tools.php?page=performant-database-cleanup' );
		const row = page.getByRole( 'row', { name: /Old auto-drafts/ } );
		await row.getByRole( 'button', { name: 'Count' } ).click();
		await expect( row.getByText( /^\d[\d,.]* items/ ) ).toBeVisible();

		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );
} );
