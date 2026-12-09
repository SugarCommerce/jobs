/**
 * A sequence in a real browser: Start tells the server a run begins, each
 * step's bar runs and its mark says Done before the next starts, a step
 * that fails swaps Start for Continue, and after the last the server is
 * told and the page reloads; and a sync that asks before it starts asks
 * in the page, starting nothing on no. The REST API is answered here,
 * and the script is its build (assets/build/sync.js).
 *
 * Run:
 *   npm run test:browser
 *
 * Environment:
 *   PHP_BINARY   The PHP that draws the buttons (default `php`).
 *   PW_CHANNEL   The browser channel (default `chrome`).
 */
import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const pkg = resolve( dirname( fileURLToPath( import.meta.url ) ), '../..' );
const drawn = JSON.parse(
	execFileSync( process.env.PHP_BINARY ?? 'php', [
		join( pkg, 'tests/browser/sequence.php' ),
	] ).toString()
);
const SITE = 'https://example.test/';

const page = `<!doctype html><html><head><meta charset="utf-8">
<style>${ readFileSync( join( pkg, 'assets/build/sync.css' ), 'utf8' ) }</style>
<style>${ readFileSync( join( pkg, 'assets/css/sync.css' ), 'utf8' ) }</style></head>
<body><ul>${ [ 'import_products', 'import_orders' ]
	.map(
		( id ) =>
			`<li id="${ id }">${ id } <span data-sequence-step="${ id }">12</span><div class="bar"></div></li>`
	)
	.join( '' ) }</ul>
<p>${ drawn.buttons }</p>
<div id="wipe_orders">${ drawn.asks }<div class="bar"></div></div>
<script>${ drawn.inline.join( '\n' ) }</script>
<script id="${ drawn.handle }-js" src="${ SITE }sync.js"></script>
</body></html>`;

/**
 * Serve the page and the script, and answer the REST API, keeping what it
 * was asked.
 *
 * @param {import('@playwright/test').Page} browser The page.
 * @param {Object}                          [fail]  `{ step: message }` a fetch to refuse.
 * @return {Promise<string[]>} What the REST API was asked, as it is asked.
 */
async function serve( browser, fail = {} ) {
	const asked = [];

	await browser.route( `${ SITE }**`, ( route ) => {
		const url = route.request().url();

		if ( url === SITE ) {
			return route.fulfill( { contentType: 'text/html', body: page } );
		}

		if ( url.endsWith( 'sync.js' ) ) {
			return route.fulfill( {
				contentType: 'text/javascript',
				body: readFileSync(
					join( pkg, 'assets/build/sync.js' ),
					'utf8'
				),
			} );
		}

		const body = JSON.parse( route.request().postData() || '{}' );
		const endpoint = url.replace( /.*\/wp-json\/[^/]+\/[^/]+\//, '' );

		asked.push( endpoint + ( body.sync_id ? ':' + body.sync_id : '' ) );

		if ( 'fetch' === endpoint && fail[ body.sync_id ] ) {
			return route.fulfill( {
				status: 500,
				json: { message: fail[ body.sync_id ] },
			} );
		}

		return route.fulfill( {
			json: {
				fetch: { fetched: 1, has_more: false, total: 1 },
				process: {
					created: 1,
					processed: 1,
					page_done: true,
					items: [ { name: 'One', status: 'created' } ],
				},
			}[ endpoint ] || { success: true },
		} );
	} );

	return asked;
}

test( 'Start runs each step in turn, marks it done, and reloads at the end', async ( {
	page: browser,
} ) => {
	const asked = await serve( browser );

	await browser.goto( SITE );
	await browser.click( '.sugar-sequence-start' );
	await browser.waitForEvent( 'load' );

	expect( asked ).toEqual( [
		'sequence/start',
		'fetch:import_products',
		'process:import_products',
		'fetch:import_orders',
		'process:import_orders',
		'sequence/finish',
	] );
} );

test( 'a step that fails swaps Start for Continue, which goes on from it', async ( {
	page: browser,
} ) => {
	const asked = await serve( browser, {
		import_orders: 'The store is down.',
	} );

	await browser.goto( SITE );
	await browser.click( '.sugar-sequence-start' );

	await expect( browser.locator( '.sugar-sequence-continue' ) ).toBeVisible();
	await expect( browser.locator( '.sugar-sequence-start' ) ).toBeHidden();
	await expect(
		browser.locator( '[data-sequence-step="import_products"]' )
	).toHaveText( 'Done' );
	// Start cleared the marks of a run before.
	await expect(
		browser.locator( '[data-sequence-step="import_orders"]' )
	).toHaveText( '' );
	await expect(
		browser.locator( '#import_orders .sugar-sync-bar' )
	).toContainText( 'The store is down.' );

	await browser.unroute( `${ SITE }**` );
	asked.length = 0;

	const again = await serve( browser );

	await browser.click( '.sugar-sequence-continue' );
	await browser.waitForEvent( 'load' );

	expect( again ).toEqual( [
		'fetch:import_orders',
		'process:import_orders',
		'sequence/finish',
	] );
} );

test( 'a sync that asks first asks in the page, and starts only on yes', async ( {
	page: browser,
} ) => {
	const asked = await serve( browser );
	const dialog = browser.locator( 'dialog.sugarcommerce-dialog' );

	await browser.goto( SITE );
	await browser.click( '#wipe_orders .sugar-sync-trigger' );

	await expect( dialog ).toBeVisible();
	await expect( dialog.locator( 'h2' ) ).toHaveText(
		'Delete every test order? This cannot be undone.'
	);
	await expect(
		dialog.locator( '.sugarcommerce-dialog__accept' )
	).toHaveText( 'Delete test orders' );
	// The answer that loses nothing has the focus.
	await expect(
		dialog.locator( '.sugarcommerce-dialog__cancel' )
	).toBeFocused();

	await browser.keyboard.press( 'Escape' );
	await expect( dialog ).toHaveCount( 0 );
	expect( asked ).toEqual( [] );

	await browser.click( '#wipe_orders .sugar-sync-trigger' );
	await dialog.locator( '.sugarcommerce-dialog__accept' ).click();
	await expect(
		browser.locator( '#wipe_orders .sugar-sync-bar' )
	).toContainText( 'Sync complete!' );
	expect( asked ).toEqual( [ 'fetch:wipe_orders', 'process:wipe_orders' ] );
} );
