import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, testsCli, ourLogLines, readDebugLog } from './utils/debug-log';

test.describe( 'Delete', () => {
	test.beforeEach( () => clearDebugLog() );

	// The orphaned meta fixture leaves a post_id 0 row on purpose (the plugin must not delete it). Remove it here, so
	// the lifecycle spec's leftover scan after uninstall (QUALITY §3.1) does not find our prefix in postmeta.
	test.afterAll( () => {
		testsCli(
			'wp db query "DELETE FROM $(wp config get table_prefix)postmeta WHERE post_id = 0 AND meta_key = \'perfdbc_zero\'"'
		);
	} );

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

	test( 'count, delete, result and log line for orphaned meta; object id 0 survives', async ( { admin, page } ) => {
		testsCli( 'wp option delete perfdbc_settings' );
		testsCli( 'wp eval-file wp-content/plugins/performant-database-cleanup/tests/e2e/fixtures/orphaned-meta.php' );

		await admin.visitAdminPage( 'tools.php?page=performant-database-cleanup' );
		const row = page.locator( '#perfdbc-cleanup tr[data-kind="orphaned_meta"]' );
		await row.getByRole( 'button', { name: 'Count' } ).click();
		await expect( row ).toContainText( '2 items' );
		await expect( row ).toContainText( 'perfdbc_orphan_a (Post meta)' );
		await expect( row ).not.toContainText( 'Post meta,' );

		await page.getByLabel( 'I have a backup' ).check();
		await row.getByRole( 'button', { name: 'Delete 2 items' } ).click();
		await expect( row.getByText( 'Removed 2 items.' ) ).toBeVisible( { timeout: 90_000 } );

		const first = page.locator( '#perfdbc-log tbody tr' ).first();
		await expect( first ).toContainText( 'Orphaned meta' );
		await expect( first ).toContainText( '2' );
		await expect( first ).toContainText( 'Done' );

		const kept = testsCli(
			'wp db query "SELECT COUNT(*) FROM $(wp config get table_prefix)postmeta WHERE post_id = 0 AND meta_key = \'perfdbc_zero\'" --skip-column-names'
		).trim();
		expect( kept ).toBe( '1' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );
} );
