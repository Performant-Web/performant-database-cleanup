import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// Every figure the screen prints, compared with SQL on a known state (issue #115, QUALITY §9).
const FIXTURE = 'wp-content/plugins/performant-database-cleanup/tests/e2e/fixtures/accuracy-state.php';
const SCREEN = 'tools.php?page=performant-database-cleanup';

function sql( query: string ): string {
	return testsCli( `wp db query "${ query }" --skip-column-names` ).trim();
}

function num( query: string ): number {
	return Number( sql( query ) || 0 );
}

/** The first number in a result cell such as "10 items (3.1 KB …)", "1,234 rows" or "100,000 or more". */
function firstNumber( text: string ): number {
	return Number( ( text.match( /^[\d,]+/ ) ?? [ '' ] )[ 0 ].replace( /,/g, '' ) );
}

/** One decimal, half up, with thousands separators: what number_format_i18n( $n, 1 ) prints. */
function oneDecimal( value: number ): string {
	return ( Math.round( value * 10 ) / 10 ).toLocaleString( 'en-US', { minimumFractionDigits: 1, maximumFractionDigits: 1 } );
}

test.describe( 'Accuracy: the screen against SQL', () => {
	let added: Record< string, number >;
	let prefix: string;

	test.beforeAll( () => {
		added = JSON.parse( testsCli( `wp eval-file ${ FIXTURE } make` ) );
		prefix = testsCli( 'wp config get table_prefix' ).trim();
	} );

	test.afterAll( () => {
		testsCli( `wp eval-file ${ FIXTURE } clean` );
	} );

	test( 'each kind shows the count its rule gives in SQL', async ( { admin, page } ) => {
		const p = `${ prefix }posts`;
		const c = `${ prefix }comments`;
		const o = `${ prefix }options`;
		const m = `${ prefix }postmeta`;
		const cm = `${ prefix }commentmeta`;
		const cutoff = ( days: number ) => `NOW() - INTERVAL ${ days } DAY`;
		const trashed = `UNIX_TIMESTAMP() - 30 * 86400`;
		const expected: Record< string, number > = {
			revisions: num(
				`SELECT COUNT(*) FROM ${ p } p WHERE p.post_type = 'revision' AND p.post_date < ${ cutoff( 30 ) } AND ( SELECT COUNT(*) FROM ${ p } n WHERE n.post_parent = p.post_parent AND n.post_type = 'revision' AND ( n.post_date > p.post_date OR ( n.post_date = p.post_date AND n.ID > p.ID ) ) ) >= 5`
			),
			auto_drafts: num( `SELECT COUNT(*) FROM ${ p } WHERE post_status = 'auto-draft' AND post_date < ${ cutoff( 7 ) } AND post_type NOT IN ('shop_order','shop_order_refund')` ),
			trashed_posts: num( `SELECT COUNT(*) FROM ${ p } p WHERE p.post_status = 'trash' AND p.post_type NOT IN ('attachment','shop_order','shop_order_refund') AND EXISTS ( SELECT 1 FROM ${ m } x WHERE x.post_id = p.ID AND x.meta_key = '_wp_trash_meta_time' AND CAST( x.meta_value AS UNSIGNED ) < ${ trashed } )` ),
			expired_transients: num( `SELECT COUNT(*) FROM ${ o } WHERE ( option_name LIKE '\\\\_transient\\\\_timeout\\\\_%' OR option_name LIKE '\\\\_site\\\\_transient\\\\_timeout\\\\_%' ) AND CAST( option_value AS UNSIGNED ) < UNIX_TIMESTAMP()` ),
			spam_comments: num( `SELECT COUNT(*) FROM ${ c } WHERE comment_approved = 'spam' AND comment_type <> 'order_note'` ),
			trashed_comments: num( `SELECT COUNT(*) FROM ${ c } c WHERE c.comment_approved = 'trash' AND c.comment_type <> 'order_note' AND EXISTS ( SELECT 1 FROM ${ cm } x WHERE x.comment_id = c.comment_ID AND x.meta_key = '_wp_trash_meta_time' AND CAST( x.meta_value AS UNSIGNED ) < ${ trashed } )` ),
		};
		const floor: Record< string, number > = {
			revisions: added.revisions,
			auto_drafts: added.auto_drafts,
			trashed_posts: added.trashed_posts,
			expired_transients: added.transients,
			spam_comments: added.spam_comments,
			trashed_comments: added.trashed_comments,
		};

		await admin.visitAdminPage( SCREEN );
		for ( const key of Object.keys( expected ) ) {
			const row = page.locator( `tr[data-kind="${ key }"]` );
			await row.getByRole( 'button', { name: 'Count' } ).click();
			await expect( row.locator( '.perfdbc-result' ) ).toContainText( /^[\d,]+ (items|or more)/ );
			const shown = firstNumber( ( await row.locator( '.perfdbc-result' ).textContent() ) ?? '' );
			expect( shown, `${ key } on screen against SQL` ).toBe( expected[ key ] );
			expect( shown, `${ key } holds at least the fixture's rows` ).toBeGreaterThanOrEqual( floor[ key ] );
		}
	} );

	test( 'orphaned meta rows equal SQL', async ( { admin, page } ) => {
		const orphans = ( meta: string, key: string, parent: string, parentKey: string ) =>
			num( `SELECT COUNT(*) FROM ${ prefix }${ meta } m LEFT JOIN ${ prefix }${ parent } p ON p.${ parentKey } = m.${ key } WHERE p.${ parentKey } IS NULL` );
		const expected = {
			postmeta: orphans( 'postmeta', 'post_id', 'posts', 'ID' ),
			commentmeta: orphans( 'commentmeta', 'comment_id', 'comments', 'comment_ID' ),
			termmeta: orphans( 'termmeta', 'term_id', 'terms', 'term_id' ),
		};

		await admin.visitAdminPage( SCREEN );
		await page.getByRole( 'button', { name: 'Count orphaned data' } ).click();
		for ( const name of Object.keys( expected ) as Array< keyof typeof expected > ) {
			const cell = page.locator( `tr[data-orphan="${ name }"] .perfdbc-result` );
			await expect( cell ).toHaveText( /^[\d,]+$/ );
			const shown = firstNumber( ( await cell.textContent() ) ?? '' );
			expect( shown, `${ name } on screen against SQL` ).toBe( expected[ name ] );
			expect( shown ).toBeGreaterThanOrEqual( added[ name ] );
		}
	} );

	test( 'autoload total and the largest option equal SQL', async ( { admin, page } ) => {
		const autoloaded = `autoload IN ('yes','on','auto','auto-on')`;
		const total = num( `SELECT SUM(LENGTH(option_value)) FROM ${ prefix }options WHERE ${ autoloaded }` );
		const largest = sql( `SELECT option_name, LENGTH(option_value) FROM ${ prefix }options WHERE ${ autoloaded } ORDER BY LENGTH(option_value) DESC, option_name ASC LIMIT 1` ).split( /\s+/ );

		await admin.visitAdminPage( SCREEN );
		await expect( page.getByText( `Loaded on every page: ${ oneDecimal( total / 1024 ) } KB.` ) ).toBeVisible();
		const first = page.locator( 'h2:has-text("Autoload") ~ table' ).first().locator( 'tbody tr' ).first();
		await expect( first.locator( 'td' ).nth( 0 ) ).toHaveText( largest[ 0 ] );
		await expect( first.locator( 'td' ).nth( 1 ) ).toHaveText( `${ oneDecimal( Number( largest[ 1 ] ) / 1024 ) } KB` );
		expect( largest[ 0 ] ).toBe( 'perfdbc_accuracy_big_0' );
	} );

	test( 'the Tables total equals information_schema', async ( { admin, page } ) => {
		const like = `${ prefix.replace( /_/g, '\\\\_' ) }%`;
		const where = `TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '${ like }'`;
		let bytes = 0;
		let tables = 0;
		try {
			bytes = num( `SELECT SUM(DATA_LENGTH + INDEX_LENGTH) FROM information_schema.TABLES WHERE ${ where }` );
			tables = num( `SELECT COUNT(*) FROM information_schema.TABLES WHERE ${ where }` );
		} catch {
			// Handled below.
		}
		test.skip( ! tables, 'No information_schema access for this database user: the table size cannot be compared' );

		await admin.visitAdminPage( SCREEN );
		const line = ( await page.getByText( /^Total: .* MB in .* tables$/ ).textContent() ) ?? '';
		const [ , mb, count ] = line.match( /^Total: ([\d,.]+) MB in ([\d,]+) tables$/ ) ?? [];
		expect( Number( count.replace( /,/g, '' ) ) ).toBe( tables );
		// The sizes are estimates the database refreshes on its own, so one rounding step of slack.
		expect( Math.abs( Number( mb.replace( /,/g, '' ) ) - bytes / 1048576 ) ).toBeLessThanOrEqual( 0.11 );
	} );
} );
