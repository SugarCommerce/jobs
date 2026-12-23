/**
 * assets/js/sync.js's sequences, as built (assets/build/sync.js), in a jsdom page: Start tells the server a
 * run begins and runs each step as the one before completes, marking it
 * done; a step that stops swaps Start for Continue, which picks it up; and
 * after the last step, or a sync that ends it, the server is told and the
 * page reloads.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeAll, describe, expect, test, vi } from 'vitest';

const HANDLE = 'sugarcommerce-jobs-sync';
const source = readFileSync(
	resolve( __dirname, '../../assets/build/sync.js' ),
	'utf8'
);

// Each step: one page of one item, which comes back created.
const steps = [ 'import_products', 'import_orders', 'import_retry' ];
const calls = [];
const answers = {};
let reloads = 0;

beforeAll( () => {
	window.SugarCommerceJobs = {
		[ HANDLE ]: {
			syncs: Object.fromEntries(
				steps.map( ( id ) => [
					id,
					{
						title: id,
						container: '#bar-' + id,
						reload_on_complete: false,
						restUrl: '/rest/',
						restNonce: 'n',
						i18n: {},
					},
				] )
			),
			sequences: {
				shop_import: {
					steps: [ 'import_products', 'import_orders' ],
					done: {},
					finishAfter: [ 'import_retry' ],
					doneLabel: 'Done',
					restUrl: '/rest/',
					restNonce: 'n',
				},
			},
		},
	};

	window.fetch = vi.fn( async ( url, options ) => {
		const body = JSON.parse( options.body );
		const endpoint = url.replace( '/rest/', '' );
		const said = answers[ endpoint + ':' + ( body.sync_id || '' ) ];

		calls.push( endpoint + ( body.sync_id ? ':' + body.sync_id : '' ) );

		const json =
			said ||
			{
				'sequence/start': { success: true },
				'sequence/finish': { success: true },
				fetch: { fetched: 1, has_more: false, total: 1 },
				process: {
					created: 1,
					processed: 1,
					page_done: true,
					items: [ { name: 'One', status: 'created' } ],
				},
			}[ endpoint ];

		return {
			ok: ! json.error,
			json: async () => json,
		};
	} );

	Object.defineProperty( window, 'location', {
		value: { reload: () => reloads++ },
		configurable: true,
	} );

	// Run as WordPress would: a script element with the handle's id.
	const script = document.createElement( 'script' );

	script.id = HANDLE + '-js';
	Object.defineProperty( document, 'currentScript', {
		value: script,
		configurable: true,
	} );
	new Function( source )();
} );

afterEach( () => {
	calls.length = 0;
	reloads = 0;
	Object.keys( answers ).forEach( ( key ) => delete answers[ key ] );
} );

/**
 * The page: a bar's place and a mark for each step, and the buttons.
 *
 * @param {boolean} running Whether a run is under way.
 */
function page( running = false ) {
	document.body.innerHTML =
		steps
			.map(
				( id ) =>
					`<div><span data-sequence-step="${ id }">12</span><div id="bar-${ id }"></div></div>`
			)
			.join( '' ) +
		`<button class="sugar-sequence-start" data-sequence-id="shop_import" data-sync-build="${ HANDLE }"${
			running ? ' hidden' : ''
		}>Start</button>` +
		`<button class="sugar-sequence-continue" data-sequence-id="shop_import" data-sync-build="${ HANDLE }"${
			running ? '' : ' hidden'
		}>Continue</button>`;
}

/**
 * Wait for the page to have reloaded so many times.
 *
 * @param {number} times How many.
 * @return {Promise<void>} Settles once it has.
 */
const reloaded = ( times = 1 ) =>
	vi.waitFor( () => expect( reloads ).toBe( times ) );

describe( 'a sequence', () => {
	test( 'a step is drawn as part of its row, and says only what failed', async () => {
		answers[ 'process:import_orders' ] = {
			failed: 1,
			processed: 1,
			page_done: true,
			items: [ { name: 'Two', status: 'failed', error: 'No price' } ],
		};
		page();
		document.querySelector( '.sugar-sequence-start' ).click();

		await reloaded();

		const [ products, orders ] = document.querySelectorAll(
			'.sugar-sync-bar.is-step.is-complete'
		);

		expect( products.classList.contains( 'has-failures' ) ).toBe( false );
		expect( orders.classList.contains( 'has-failures' ) ).toBe( true );
		expect(
			orders.querySelector( '.sugar-sync-error-summary' ).textContent
		).toContain( 'Two: No price' );
	} );

	test( 'Start runs every step in turn, then tells the server and reloads', async () => {
		page();
		document.querySelector( '.sugar-sequence-start' ).click();

		await reloaded();

		expect( calls ).toEqual( [
			'sequence/start',
			'fetch:import_products',
			'process:import_products',
			'fetch:import_orders',
			'process:import_orders',
			'sequence/finish',
		] );
		expect(
			document.querySelector( '[data-sequence-step="import_orders"]' )
				.textContent
		).toBe( 'Done' );
		expect(
			document.querySelector( '[data-sequence-step="import_retry"]' )
				.textContent
		).toBe( '12' );
	} );

	test( 'a step that fails swaps Start for Continue, which goes on from it', async () => {
		page();
		answers[ 'fetch:import_orders' ] = {
			error: true,
			message: 'Lemon Squeezy is down.',
		};

		document.querySelector( '.sugar-sequence-start' ).click();

		const start = document.querySelector( '.sugar-sequence-start' );
		const resume = document.querySelector( '.sugar-sequence-continue' );

		await vi.waitFor( () => expect( resume.hidden ).toBe( false ) );

		expect( start.hidden ).toBe( true );
		expect( calls ).not.toContain( 'sequence/finish' );

		// The products are done: Continue starts with the orders.
		delete answers[ 'fetch:import_orders' ];
		calls.length = 0;
		resume.click();

		expect( resume.disabled ).toBe( true );

		await reloaded();

		expect( calls ).toEqual( [
			'fetch:import_orders',
			'process:import_orders',
			'sequence/finish',
		] );
	} );

	test( 'a start the server refuses runs nothing', async () => {
		page();
		answers[ 'sequence/start:' ] = {
			error: true,
			message: 'Connect first.',
		};

		const start = document.querySelector( '.sugar-sequence-start' );

		start.click();

		await vi.waitFor( () => expect( start.disabled ).toBe( false ) );

		expect( calls ).toEqual( [ 'sequence/start' ] );
	} );

	test( 'a sync that ends it finishes it', async () => {
		page( true );
		window.SugarCommerceJobs[ HANDLE ].start( 'import_retry' );

		await reloaded();

		expect( calls ).toEqual( [
			'fetch:import_retry',
			'process:import_retry',
			'sequence/finish',
		] );
	} );
} );
