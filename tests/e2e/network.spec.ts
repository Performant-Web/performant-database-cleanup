import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, testsCli, ourLogLines, readDebugLog } from './utils/debug-log';

const FIXTURE = 'wp-content/plugins/performant-database-cleanup/tests/e2e/fixtures/old-revisions.php';

interface LogEntry {
	type: string;
	data: { kind?: string; removed?: number; result?: string };
}

// The newest entries of one site's event log (F5), read through WP-CLI so the check reads the data, not a page.
function eventLog( siteArgs: string ): LogEntry[] {
	const json = testsCli(
		`wp ${ siteArgs } eval 'echo wp_json_encode( Performant\\DatabaseCleanup\\Core\\Events::recent( 500 ) );'`
	);
	return JSON.parse( json );
}

function revisionRuns( entries: LogEntry[] ): LogEntry[] {
	return entries.filter( ( e ) => e.type === 'run' && e.data.kind === 'revisions' && e.data.removed === 10 );
}

test.describe( 'Network screen', () => {
	// The lab sets MULTISITE=on for bin/dev; the check tool does not pass it into Playwright, so ask the site.
	test.skip(
		process.env.MULTISITE !== 'on' && testsCli( 'wp eval "echo is_multisite() ? 1 : 0;"' ).trim() !== '1',
		'Needs the multisite lab: MULTISITE=on WP_PORT=80 bin/dev'
	);
	test.beforeEach( () => clearDebugLog() );

	test( 'lists sites, counts one and deletes it after the count', async ( { admin, page } ) => {
		testsCli( 'wp site create --slug=perfdbc-net --porcelain >/dev/null 2>&1 || true' );
		const url = testsCli( 'wp site list --field=url | grep perfdbc-net' ).trim();
		testsCli( `wp --url=${ url } option delete perfdbc_settings || true` );
		testsCli( `wp --url=${ url } eval-file ${ FIXTURE }` );
		const mainBefore = revisionRuns( eventLog( '' ) ).length;

		await admin.visitAdminPage( 'network/settings.php?page=performant-database-cleanup-network' );
		const host = new URL( url ).host + new URL( url ).pathname;
		await expect( page.getByRole( 'link', { name: host } ) ).toBeVisible();

		await page.getByRole( 'button', { name: new RegExp( `^Count .*Revisions? on ${ host }`, 'i' ) } ).click();
		await expect( page.getByRole( 'row', { name: new RegExp( host ) } ).getByText( /^10/ ).first() ).toBeVisible( { timeout: 60_000 } );

		await page.getByLabel( 'I have a backup' ).check();
		await page.getByRole( 'button', { name: new RegExp( `^Delete 10: Old revisions · ${ host }` ) } ).click();
		await expect( page.locator( '#perfdbc-network-result' ) ).toContainText( 'done, 10 removed', { timeout: 90_000 } );
		await page.screenshot( { path: test.info().outputPath( 'network-after-delete.png' ) } );

		// F5: the subsite's own log holds the finished run; the main site's log gained none.
		const siteRuns = revisionRuns( eventLog( `--url=${ url }` ) );
		expect( siteRuns.length ).toBeGreaterThan( 0 );
		expect( siteRuns[ 0 ].data ).toMatchObject( { kind: 'revisions', removed: 10, result: 'done' } );
		expect( revisionRuns( eventLog( '' ) ).length ).toBe( mainBefore );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );
} );
