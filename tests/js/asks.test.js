/**
 * assets/js/sync.js's questions, as built (assets/build/sync.js), asked in
 * the page by sugarcommerce/fields' dialog and never the browser's box: a
 * sync that cannot be undone asks before it starts, yes in its button's
 * words, and starts nothing on no; Cancel on a running sync asks "Stop this
 * sync?", Keep going leaves it running and Stop stops it.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeAll, describe, expect, test, vi } from 'vitest';

const HANDLE = 'sugarcommerce-jobs-sync';
const source = readFileSync(
	resolve( __dirname, '../../assets/build/sync.js' ),
	'utf8'
);
const calls = [];

/** The fetch of a page, held until the test lets it go. */
let release = null;

beforeAll( () => {
	window.SugarCommerceJobs = {
		[ HANDLE ]: {
			syncs: {
				wipe_orders: {
					title: 'Test orders',
					container: '#bar',
					reload_on_complete: false,
					restUrl: '/rest/',
					restNonce: 'n',
					i18n: {
						cancel: 'Cancel',
						stopTitle: 'Stop this sync?',
						stopText: 'What it has done so far is kept.',
						stop: 'Stop',
						keepGoing: 'Keep going',
					},
				},
			},
		},
	};

	window.fetch = vi.fn( ( url ) => {
		calls.push( url.replace( '/rest/', '' ) );

		return new Promise( ( done ) => {
			release = () =>
				done( {
					ok: true,
					json: async () => ( {
						fetched: 0,
						has_more: false,
						total: 0,
					} ),
				} );
		} );
	} );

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
	document.querySelectorAll( 'dialog' ).forEach( ( d ) => d.remove() );
} );

/**
 * The dialog on show.
 *
 * @return {HTMLDialogElement|null} It, or null.
 */
const dialog = () => document.querySelector( 'dialog.sugarcommerce-dialog' );

/**
 * Let the promises settle.
 *
 * @return {Promise} Settled on the next turn.
 */
const tick = () => new Promise( ( done ) => setTimeout( done, 0 ) );

describe( 'a sync that asks first', () => {
	test( 'asks in the page, in its button’s words, and starts only on yes', async () => {
		document.body.innerHTML = `<div id="bar"></div><button class="button sugar-sync-trigger" data-sync-id="wipe_orders" data-sync-build="${ HANDLE }" data-container="#bar" data-sync-confirm="Delete every test order? This cannot be undone.">Delete test orders</button>`;

		const button = document.querySelector( 'button' );

		button.click();
		await tick();

		expect( dialog().querySelector( 'h2' ).textContent ).toBe(
			'Delete every test order? This cannot be undone.'
		);

		const accept = dialog().querySelector(
			'.sugarcommerce-dialog__accept'
		);

		expect( accept.textContent ).toBe( 'Delete test orders' );
		expect( accept.classList ).toContain( 'is-destructive' );

		dialog().querySelector( '.sugarcommerce-dialog__cancel' ).click();
		await tick();
		expect( calls ).toEqual( [] );

		button.click();
		await tick();
		dialog().querySelector( '.sugarcommerce-dialog__accept' ).click();
		await tick();
		expect( calls ).toEqual( [ 'fetch' ] );
	} );
} );

describe( 'cancel on a running sync', () => {
	test( 'Keep going leaves it running; Stop stops it', async () => {
		const stopped = [];

		document.addEventListener( 'sugar-sync:cancelled', ( event ) =>
			stopped.push( event.detail.id )
		);

		// Running from the last test, its page held.
		const cancel = document.querySelector( '.sugar-sync-cancel' );

		cancel.click();
		await tick();
		expect( dialog().querySelector( 'h2' ).textContent ).toBe(
			'Stop this sync?'
		);
		expect( dialog().textContent ).toContain(
			'What it has done so far is kept.'
		);
		expect(
			dialog().querySelector( '.sugarcommerce-dialog__cancel' )
				.textContent
		).toBe( 'Keep going' );

		dialog().querySelector( '.sugarcommerce-dialog__cancel' ).click();
		await tick();

		// Kept going: the page comes back and the run ends, not stopped.
		const completed = [];

		document.addEventListener( 'sugar-sync:complete', ( event ) =>
			completed.push( event.detail.id )
		);
		release();
		for ( let i = 0; i < 5; i++ ) {
			await tick();
		}
		expect( completed ).toEqual( [ 'wipe_orders' ] );
		expect( stopped ).toEqual( [] );

		// Again, and Stop.
		document.querySelector( '.sugar-sync-trigger' ).click();
		await tick();
		dialog().querySelector( '.sugarcommerce-dialog__accept' ).click();
		await tick();
		document.querySelector( '.sugar-sync-cancel' ).click();
		await tick();
		dialog().querySelector( '.sugarcommerce-dialog__accept' ).click();
		await tick();

		release();
		for ( let i = 0; i < 5; i++ ) {
			await tick();
		}
		expect( stopped ).toEqual( [ 'wipe_orders' ] );
	} );
} );
