import { randomUUID } from 'node:crypto';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Browser, BrowserContext } from '@playwright/test';
import { securityProbe, testsCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';
import { submitLoginForm } from '../utils/login';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. A new entry point (a REST route,
// an admin-ajax or admin-post action) is listed here, and gets the same refusals: anonymous, a subscriber
// with their own valid nonce, and the administrator with a missing or wrong one. tests/e2e/fixtures/security-probe.php
// lists our hooks and routes, and gives a user's own nonce for an action (`nonce_for`).
const REST: string[] = [ '/perfdbc/v1', '/perfdbc/v1/report', '/perfdbc/v1/count', '/perfdbc/v1/run', '/perfdbc/v1/cancel', '/perfdbc/v1/status' ];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [ 'admin_post_perfdbc_keep_data' ];

// The namespace index (`/perfdbc/v1`) is WordPress's own and lists route names only; every other route is ours.
const PROTECTED: { method: 'GET' | 'POST'; route: string; data?: Record< string, string > }[] = [
	{ method: 'GET', route: 'report' },
	{ method: 'POST', route: 'count', data: { kind: 'revisions' } },
	{ method: 'POST', route: 'run', data: { kind: 'revisions' } },
	{ method: 'POST', route: 'cancel', data: { kind: 'revisions' } },
	{ method: 'GET', route: 'status' },
];

const SUBSCRIBER = { login: 'perfdbc_e2e_subscriber', password: randomUUID() };

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );
} );

/** Everything of ours the database holds: options and transients named perfdbc_*, with their values. */
function ourRows(): string {
	return testsCli( "wp option list --search='*perfdbc_*' --fields=option_name,option_value --format=json" );
}

function url( route: string ): string {
	return `/?rest_route=${ encodeURIComponent( `/perfdbc/v1/${ route }` ) }`;
}

async function subscriberContext( browser: Browser ): Promise< { context: BrowserContext; nonce: string; formNonce: string } > {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	const page = await context.newPage();
	await submitLoginForm( page, SUBSCRIBER.login, SUBSCRIBER.password );
	const nonceFor = async ( action: string ) => {
		const probe = await context.request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ action }` );
		return ( ( await probe.json() ) as Probe ).nonce;
	};
	return { context, nonce: await nonceFor( 'wp_rest' ), formNonce: await nonceFor( 'perfdbc_keep_data' ) };
}

test.describe( 'Org pain suite: our REST routes refuse', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
		testsCli( `wp user delete ${ SUBSCRIBER.login } --yes 2>/dev/null || true` );
		testsCli( `wp user create ${ SUBSCRIBER.login } ${ SUBSCRIBER.login }@example.test --role=subscriber --user_pass=${ SUBSCRIBER.password }` );
	} );

	test.afterAll( () => {
		securityProbe( 'off' );
		testsCli( `wp user delete ${ SUBSCRIBER.login } --yes 2>/dev/null || true` );
	} );

	test( 'anonymous users, subscribers, and the administrator without a valid nonce; nothing changes', async ( { browser, page } ) => {
		const before = ourRows();
		const anonymous = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const subscriber = await subscriberContext( browser );
		expect( subscriber.nonce, "the subscriber's own wp_rest nonce" ).not.toBe( '' );

		for ( const { method, route, data } of PROTECTED ) {
			const label = `${ method } ${ route }`;
			const options = { method, data };
			expect( ( await anonymous.request.fetch( url( route ), options ) ).status(), `${ label }: anonymous` ).toBe( 401 );
			const asSubscriber = await subscriber.context.request.fetch( url( route ), { ...options, headers: { 'X-WP-Nonce': subscriber.nonce } } );
			expect( asSubscriber.status(), `${ label }: subscriber with a valid nonce` ).toBe( 403 );
			// Cookies without a nonce: core treats the request as not logged in.
			expect( [ 401, 403 ], `${ label }: administrator without a nonce` ).toContain( ( await page.request.fetch( url( route ), options ) ).status() );
			const wrong = await page.request.fetch( url( route ), { ...options, headers: { 'X-WP-Nonce': 'notanonce' } } );
			expect( wrong.status(), `${ label }: administrator with a wrong nonce` ).toBe( 403 );
		}

		// The Keep data form (admin-post.php): ticking it must not reach the option.
		const form = ( nonce: string ) => ( { method: 'POST' as const, maxRedirects: 0, form: { action: 'perfdbc_keep_data', perfdbc_keep_data: '1', _wpnonce: nonce } } );
		const keepData = '/wp-admin/admin-post.php';
		expect( ( await anonymous.request.fetch( keepData, form( subscriber.formNonce ) ) ).status(), 'Keep data: anonymous' ).toBeGreaterThanOrEqual( 400 );
		expect( ( await subscriber.context.request.fetch( keepData, form( subscriber.formNonce ) ) ).status(), 'Keep data: subscriber with a valid nonce' ).toBe( 403 );
		expect( ( await page.request.fetch( keepData, form( '' ) ) ).status(), 'Keep data: administrator without a nonce' ).toBe( 403 );
		expect( ( await page.request.fetch( keepData, form( 'notanonce' ) ) ).status(), 'Keep data: administrator with a wrong nonce' ).toBe( 403 );

		await anonymous.close();
		await subscriber.context.close();
		expect( ourRows(), 'refused requests change nothing' ).toBe( before );
	} );
} );
