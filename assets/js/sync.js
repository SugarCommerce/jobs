/**
 * Batch sync: the button, the loop and the progress bar.
 *
 * Two phases, so the bar moves visibly:
 *
 * 1. FETCH -- /fetch asks the sync's data callback for a page and keeps it on
 *    the server. It answers how many items it holds.
 * 2. PROCESS -- /process is called until the page is done, a few items at a
 *    time, each call answering what every item came to. The bar and the name
 *    of the item being worked on move after every call. Then the next page is
 *    fetched, if there is one.
 *
 * Every button with the class `sugar-sync-trigger` starts the sync its
 * `data-sync-id` names -- if its `data-sync-build` names this copy. Or from
 * code, with the handle PHP's Sync::script_handle() gives:
 *
 *     window.SugarCommerceJobs[ handle ].start( 'stripe_prices' );
 *     document.addEventListener( 'sugar-sync:complete', ( e ) => e.detail.id );
 *
 * Events, on document, each with `detail.id` and `detail.build` (the handle
 * of the copy that ran it): `sugar-sync:complete` (and `detail.totals`),
 * `sugar-sync:cancelled`, `sugar-sync:error` (and `detail.message`).
 *
 * A sequence (PHP's Sync::sequence()) runs several syncs one after another:
 * its Start button (`sugar-sequence-start`) tells the server a run begins
 * and starts the first step not done, each step's completion starts the
 * next and gives its `[data-sequence-step]` mark the done words, a step that
 * stops swaps Start for Continue (`sugar-sequence-continue`), and after the
 * last -- or a sync of its `finishAfter` -- the server is told it is over
 * and the page reloads.
 *
 * Its questions -- a sync that asks before it starts, and Cancel on a
 * running one -- are asked in the page by sugarcommerce/fields' dialog
 * module, bundled from the sibling package at build time with its look
 * (assets/build/sync.css).
 *
 * @package
 * @since   1.0.0
 */

import '../../../fields/assets/css/dialog.css';
import { ask } from '../../../fields/assets/js/dialog/ask.js';

( function () {
	'use strict';

	/*
	 * This copy's handle, from the id WordPress gives its <script> element:
	 * "{handle}-js". Read while the script runs; afterwards
	 * document.currentScript is null.
	 *
	 * Strauss gives each prefixed copy of the library its own handle, so two
	 * plugins bundling it both load this file. Each copy reads only its own
	 * entry in window.SugarCommerceJobs and answers only the buttons that
	 * name its handle: one plugin's copy never drives another's syncs.
	 */
	const script = document.currentScript;
	const handle = script && script.id ? script.id.replace( /-js$/, '' ) : '';
	const entry = ( window.SugarCommerceJobs || {} )[ handle ];

	// Bound once, should the same copy run twice.
	if ( ! entry || entry.bound ) {
		return;
	}

	entry.bound = true;

	const syncs = entry.syncs || {};

	/** @type {Object<string, boolean>} */
	const cancelled = {};

	/**
	 * A sync's configuration, with its endpoint and strings.
	 *
	 * @param {string} id The sync.
	 * @return {Object} Its configuration.
	 */
	function configFor( id ) {
		return syncs[ id ] || { i18n: {} };
	}

	/**
	 * Escape text for HTML.
	 *
	 * @param {string} text The text.
	 * @return {string} Escaped.
	 */
	function esc( text ) {
		const el = document.createElement( 'div' );
		el.textContent =
			text === null || text === undefined ? '' : String( text );
		return el.innerHTML;
	}

	/**
	 * Tell anyone listening.
	 *
	 * @param {string} name   The event, after `sugar-sync:`.
	 * @param {Object} detail What happened.
	 */
	function announce( name, detail ) {
		document.dispatchEvent(
			new CustomEvent( 'sugar-sync:' + name, {
				detail: { ...detail, build: handle },
			} )
		);
	}

	/**
	 * Whether an element -- a button or a bar -- is this copy's.
	 *
	 * @param {Element} element The element.
	 * @return {boolean} Whether its `data-sync-build` names this copy.
	 */
	function ours( element ) {
		return element.dataset.syncBuild === handle;
	}

	/**
	 * Every trigger button for one of this copy's syncs.
	 *
	 * @param {string} id The sync.
	 * @return {Element[]} The buttons.
	 */
	function triggers( id ) {
		return Array.from(
			document.querySelectorAll( '.sugar-sync-trigger' )
		).filter(
			( button ) => button.dataset.syncId === id && ours( button )
		);
	}

	/**
	 * POST to one of the sync's endpoints.
	 *
	 * @param {string} id       The sync.
	 * @param {string} endpoint `fetch` or `process`.
	 * @param {Object} body     What to send.
	 * @return {Promise<Object>} The answer, or a rejection with a message.
	 */
	function call( id, endpoint, body ) {
		const config = configFor( id );

		return fetch( config.restUrl + endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.restNonce,
			},
			body: JSON.stringify( body ),
		} ).then( ( response ) =>
			response
				.json()
				.catch( () => ( {} ) )
				.then( ( json ) => {
					if ( ! response.ok ) {
						throw new Error(
							json.message || config.i18n.syncFailed
						);
					}
					return json;
				} )
		);
	}

	const api = {
		/**
		 * Start a sync.
		 *
		 * @param {string} id        The sync.
		 * @param {string} container CSS selector the bar goes in front of.
		 *                           The sync's own when left out.
		 */
		start( id, container ) {
			const config = syncs[ id ];

			if ( ! config ) {
				// eslint-disable-next-line no-console
				console.error(
					'[SugarCommerce Jobs] Unknown sync:',
					id,
					handle
				);
				return;
			}

			const selector = container || config.container;
			const target = document.querySelector( selector );

			if ( ! target ) {
				// eslint-disable-next-line no-console
				console.error(
					'[SugarCommerce Jobs] Container not found:',
					selector
				);
				return;
			}

			cancelled[ id ] = false;

			// updating-message is core's own busy state for a button: the
			// spinning glyph, its colour and its reduced-motion handling are
			// already written, on the class core puts on a plugin's Update
			// button.
			triggers( id ).forEach( ( button ) => {
				button.classList.add( 'is-syncing', 'updating-message' );
				button.disabled = true;
			} );

			let bar = target.previousElementSibling;

			if (
				! bar ||
				! bar.classList.contains( 'sugar-sync-bar' ) ||
				bar.dataset.syncId !== id ||
				! ours( bar )
			) {
				bar = this._createBar( id );
				target.before( bar );
			}

			this._resetBar( bar, config );

			this._fetchPage( bar, id, '', {
				created: 0,
				updated: 0,
				skipped: 0,
				failed: 0,
				processed: 0,
				total: null,
				fetched: 0,
				errors: [],
			} );
		},

		/**
		 * Cancel a running sync, after the call in flight.
		 *
		 * @param {string} id The sync.
		 */
		cancel( id ) {
			cancelled[ id ] = true;
		},

		/**
		 * Phase 1: fetch a page.
		 *
		 * @param {Element} bar    The bar.
		 * @param {string}  id     The sync.
		 * @param {string}  cursor Where the page starts.
		 * @param {Object}  totals Running totals.
		 * @private
		 */
		_fetchPage( bar, id, cursor, totals ) {
			if ( cancelled[ id ] ) {
				this._showCancelled( bar, id );
				return;
			}

			const config = configFor( id );

			this._title( bar, config.title + ' — ' + config.i18n.fetching );

			call( id, 'fetch', { sync_id: id, cursor } )
				.then( ( response ) => {
					if ( cancelled[ id ] ) {
						this._showCancelled( bar, id );
						return;
					}

					if ( response.total ) {
						totals.total = response.total;
					}

					this._title(
						bar,
						config.title + ' — ' + config.i18n.syncing
					);

					if ( ! response.fetched ) {
						this._showComplete( bar, id, totals );
						return;
					}

					// Without a total from the other end, what has been
					// fetched so far is the best size there is.
					totals.fetched += response.fetched;

					this._processChunk( bar, id, totals, {
						has_more: response.has_more,
						cursor: response.cursor,
					} );
				} )
				.catch( ( error ) =>
					this._showError(
						bar,
						id,
						error.message || config.i18n.syncFailed
					)
				);
		},

		/**
		 * Phase 2: process the page, a few items a call.
		 *
		 * @param {Element} bar    The bar.
		 * @param {string}  id     The sync.
		 * @param {Object}  totals Running totals.
		 * @param {Object}  page   Where the next page is.
		 * @private
		 */
		_processChunk( bar, id, totals, page ) {
			if ( cancelled[ id ] ) {
				this._showCancelled( bar, id );
				return;
			}

			const config = configFor( id );

			call( id, 'process', { sync_id: id } )
				.then( ( response ) => {
					if ( cancelled[ id ] ) {
						this._showCancelled( bar, id );
						return;
					}

					[
						'created',
						'updated',
						'skipped',
						'failed',
						'processed',
					].forEach( ( key ) => {
						totals[ key ] += response[ key ] || 0;
					} );

					( response.items || [] ).forEach( ( item ) => {
						if ( 'failed' === item.status && item.error ) {
							totals.errors.push( item.name + ': ' + item.error );
						}
					} );

					this._updateProgress(
						bar,
						id,
						totals,
						response.items || []
					);

					if ( ! response.page_done ) {
						this._processChunk( bar, id, totals, page );
					} else if ( page.has_more ) {
						this._fetchPage( bar, id, page.cursor, totals );
					} else {
						this._showComplete( bar, id, totals );
					}
				} )
				.catch( ( error ) =>
					this._showError(
						bar,
						id,
						error.message || config.i18n.syncFailed
					)
				);
		},

		/**
		 * Build the bar.
		 *
		 * @param {string} id The sync.
		 * @return {Element} The bar.
		 * @private
		 */
		_createBar( id ) {
			const config = configFor( id );
			const bar = document.createElement( 'div' );

			// A step's row names it already and is marked done: the bar is
			// drawn as part of the row, and goes once the step has worked.
			bar.className =
				'sugar-sync-bar' +
				( sequencesOf( id, 'steps' ).length ? ' is-step' : '' );
			bar.dataset.syncId = id;
			bar.dataset.syncBuild = handle;
			bar.setAttribute( 'role', 'status' );
			bar.innerHTML = [
				'<div class="sugar-sync-header">',
				'  <div class="sugar-sync-title"></div>',
				'  <button type="button" class="sugar-sync-cancel">' +
					esc( config.i18n.cancel ) +
					'</button>',
				'</div>',
				'<div class="sugar-sync-progress">',
				'  <div class="sugar-sync-track"><div class="sugar-sync-fill"></div></div>',
				'</div>',
				'<div class="sugar-sync-status">',
				'  <span class="sugar-sync-count"></span>',
				'  <span class="sugar-sync-current"></span>',
				'</div>',
				'<div class="sugar-sync-result"></div>',
			].join( '\n' );

			bar.addEventListener( 'click', ( event ) => {
				if ( event.target.closest( '.sugar-sync-cancel' ) ) {
					ask( {
						title: config.i18n.stopTitle,
						text: config.i18n.stopText,
						accept: config.i18n.stop,
						cancel: config.i18n.keepGoing,
						danger: true,
					} ).then( ( stop ) => {
						if ( stop ) {
							this.cancel( id );
						}
					} );
				} else if ( event.target.closest( '.sugar-sync-dismiss' ) ) {
					bar.classList.remove( 'is-active' );
				}
			} );

			return bar;
		},

		/**
		 * Put the bar back to the start of a run.
		 *
		 * @param {Element} bar    The bar.
		 * @param {Object}  config The sync's configuration.
		 * @private
		 */
		_resetBar( bar, config ) {
			bar.classList.remove( 'is-complete', 'is-error', 'has-failures' );
			bar.classList.add( 'is-active' );
			this._title( bar, config.title + ' — ' + config.i18n.fetching );
			bar.querySelector( '.sugar-sync-fill' ).style.width = '0%';
			bar.querySelector( '.sugar-sync-count' ).textContent = '';
			bar.querySelector( '.sugar-sync-current' ).textContent = '';
			bar.querySelector( '.sugar-sync-result' ).innerHTML = '';
		},

		/**
		 * Set the bar's title.
		 *
		 * @param {Element} bar   The bar.
		 * @param {string}  title The title.
		 * @private
		 */
		_title( bar, title ) {
			bar.querySelector( '.sugar-sync-title' ).textContent = title;
		},

		/**
		 * Move the bar on, and name the last item processed.
		 *
		 * @param {Element} bar    The bar.
		 * @param {string}  id     The sync.
		 * @param {Object}  totals Running totals.
		 * @param {Array}   items  What this call processed.
		 * @private
		 */
		_updateProgress( bar, id, totals, items ) {
			const config = configFor( id );
			const size = totals.total || totals.fetched || null;
			const pct = size
				? Math.min(
						100,
						Math.round( ( totals.processed / size ) * 100 )
					)
				: 0;

			bar.querySelector( '.sugar-sync-fill' ).style.width = pct + '%';
			bar.querySelector( '.sugar-sync-count' ).textContent = size
				? totals.processed + ' ' + config.i18n.of + ' ' + size
				: totals.processed + ' ' + config.i18n.items;

			const last = items.length ? items[ items.length - 1 ].name : '';

			if ( last ) {
				bar.querySelector( '.sugar-sync-current' ).textContent = last;
			}
		},

		/**
		 * The run finished: say what came of it.
		 *
		 * @param {Element} bar    The bar.
		 * @param {string}  id     The sync.
		 * @param {Object}  totals Final totals.
		 * @private
		 */
		_showComplete( bar, id, totals ) {
			const config = configFor( id );
			const i18n = config.i18n;
			const total =
				totals.created +
				totals.updated +
				totals.skipped +
				totals.failed;
			const parts = [];

			bar.classList.add( 'is-complete' );
			bar.classList.toggle( 'has-failures', totals.failed > 0 );
			bar.querySelector( '.sugar-sync-fill' ).style.width = '100%';
			this._title( bar, config.title + ' — ' + i18n.complete );

			[ 'created', 'updated', 'skipped' ].forEach( ( key ) => {
				if ( totals[ key ] > 0 ) {
					parts.push( totals[ key ] + ' ' + i18n[ key ] );
				}
			} );

			let html =
				'<span class="sugar-sync-summary">' +
				esc(
					total +
						' ' +
						( 1 === total ? i18n.item : i18n.items ) +
						' ' +
						i18n.synced +
						( parts.length ? ' — ' + parts.join( ', ' ) : '' ) +
						'.'
				) +
				'</span>';

			if ( totals.failed > 0 ) {
				const shown =
					totals.errors.slice( 0, 3 ).join( '; ' ) +
					( totals.errors.length > 3 ? '...' : '' );

				html +=
					'<div class="sugar-sync-error-summary">' +
					esc(
						totals.failed +
							' ' +
							i18n.failed +
							'.' +
							( shown ? ' ' + shown : '' )
					) +
					'</div>';
			}

			if ( false !== config.reload_on_complete ) {
				html +=
					'<span class="sugar-sync-reloading">' +
					esc( i18n.reloading ) +
					'</span>';
			}

			bar.querySelector( '.sugar-sync-result' ).innerHTML = html;

			this._enableTrigger( id );

			announce( 'complete', { id, totals } );

			// After a moment, so the summary can be read.
			if ( false !== config.reload_on_complete ) {
				window.setTimeout( () => window.location.reload(), 1500 );
			}
		},

		/**
		 * The run was cancelled.
		 *
		 * @param {Element} bar The bar.
		 * @param {string}  id  The sync.
		 * @private
		 */
		_showCancelled( bar, id ) {
			this._finish( bar, id, configFor( id ).i18n.cancelled );

			announce( 'cancelled', { id } );
		},

		/**
		 * The run failed.
		 *
		 * @param {Element} bar     The bar.
		 * @param {string}  id      The sync.
		 * @param {string}  message Why.
		 * @private
		 */
		_showError( bar, id, message ) {
			this._finish( bar, id, message );

			announce( 'error', { id, message } );
		},

		/**
		 * Stop the bar with a message and a Dismiss button.
		 *
		 * @param {Element} bar     The bar.
		 * @param {string}  id      The sync.
		 * @param {string}  message What to say.
		 * @private
		 */
		_finish( bar, id, message ) {
			const config = configFor( id );

			bar.classList.add( 'is-error' );
			this._title( bar, config.title );
			bar.querySelector( '.sugar-sync-result' ).innerHTML =
				'<span>' +
				esc( message ) +
				'</span>' +
				'<button type="button" class="sugar-sync-dismiss">' +
				esc( config.i18n.dismiss ) +
				'</button>';

			this._enableTrigger( id );
		},

		/**
		 * Let the buttons be pressed again.
		 *
		 * @param {string} id The sync.
		 * @private
		 */
		_enableTrigger( id ) {
			triggers( id ).forEach( ( button ) => {
				button.classList.remove( 'is-syncing', 'updating-message' );
				button.disabled = false;
			} );
		},
	};

	// The public part, in this copy's own entry.
	entry.start = ( id, container ) => api.start( id, container );
	entry.cancel = ( id ) => api.cancel( id );

	const sequences = entry.sequences || {};

	/**
	 * Tell the server something about a sequence's run.
	 *
	 * @param {string} id   The sequence.
	 * @param {string} what `start` or `finish`.
	 * @return {Promise<Object>} The answer, or a rejection with a message.
	 */
	function tell( id, what ) {
		const config = sequences[ id ];

		return fetch( config.restUrl + 'sequence/' + what, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.restNonce,
			},
			body: JSON.stringify( { sequence_id: id } ),
		} ).then( ( response ) =>
			response
				.json()
				.catch( () => ( {} ) )
				.then( ( json ) => {
					if ( ! response.ok ) {
						throw new Error( json.message || '' );
					}
					return json;
				} )
		);
	}

	/**
	 * A sequence's buttons of one kind.
	 *
	 * @param {string} id   The sequence.
	 * @param {string} kind `start` or `continue`.
	 * @return {Element[]} The buttons.
	 */
	function sequenceButtons( id, kind ) {
		return Array.from(
			document.querySelectorAll( '.sugar-sequence-' + kind )
		).filter(
			( button ) => button.dataset.sequenceId === id && ours( button )
		);
	}

	/**
	 * The run is over: the server told, then the page drawn again.
	 *
	 * @param {string} id The sequence.
	 */
	function finishSequence( id ) {
		const reload = () => window.location.reload();

		tell( id, 'finish' ).then( reload, reload );
	}

	/**
	 * Start a sequence's first step not done, or finish it.
	 *
	 * @param {string} id The sequence.
	 */
	function nextStep( id ) {
		const config = sequences[ id ];
		const step = config.steps.find( ( one ) => ! config.done[ one ] );

		if ( step ) {
			api.start( step );
		} else {
			finishSequence( id );
		}
	}

	/**
	 * The sequences a sync is a step of, or ends.
	 *
	 * @param {string} sync The sync.
	 * @param {string} key  `steps` or `finishAfter`.
	 * @return {string[]} The sequences' ids.
	 */
	function sequencesOf( sync, key ) {
		return Object.keys( sequences ).filter( ( id ) =>
			( sequences[ id ][ key ] || [] ).includes( sync )
		);
	}

	document.addEventListener( 'sugar-sync:complete', ( event ) => {
		if ( event.detail.build !== handle ) {
			return;
		}

		const sync = event.detail.id;

		sequencesOf( sync, 'finishAfter' ).forEach( finishSequence );

		sequencesOf( sync, 'steps' ).forEach( ( id ) => {
			sequences[ id ].done[ sync ] = true;

			document
				.querySelectorAll( '[data-sequence-step]' )
				.forEach( ( mark ) => {
					if ( mark.dataset.sequenceStep === sync ) {
						mark.textContent = sequences[ id ].doneLabel || '';
					}
				} );

			nextStep( id );
		} );
	} );

	/**
	 * A step stopped on an error or was cancelled: Continue in place of
	 * Start, to pick it up from where it was.
	 *
	 * @param {CustomEvent} event A `sugar-sync:error` or `sugar-sync:cancelled`.
	 */
	function stopped( event ) {
		if ( event.detail.build !== handle ) {
			return;
		}

		sequencesOf( event.detail.id, 'steps' ).forEach( ( id ) => {
			sequenceButtons( id, 'start' ).forEach( ( button ) => {
				button.hidden = true;
			} );
			sequenceButtons( id, 'continue' ).forEach( ( button ) => {
				button.hidden = false;
				button.disabled = false;
			} );
		} );
	}

	document.addEventListener( 'sugar-sync:error', stopped );
	document.addEventListener( 'sugar-sync:cancelled', stopped );

	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest
			? event.target.closest(
					'.sugar-sequence-start, .sugar-sequence-continue'
				)
			: null;
		const id = button ? button.dataset.sequenceId : '';

		if ( ! button || ! ours( button ) || ! sequences[ id ] ) {
			return;
		}

		event.preventDefault();

		if ( button.classList.contains( 'sugar-sequence-continue' ) ) {
			sequenceButtons( id, 'continue' ).forEach( ( one ) => {
				one.disabled = true;
			} );
			nextStep( id );
			return;
		}

		button.disabled = true;

		tell( id, 'start' ).then(
			() => {
				sequences[ id ].done = {};
				sequences[ id ].steps.forEach( ( step ) => {
					document
						.querySelectorAll( '[data-sequence-step]' )
						.forEach( ( mark ) => {
							if ( mark.dataset.sequenceStep === step ) {
								mark.textContent = '';
							}
						} );
				} );
				nextStep( id );
			},
			() => {
				button.disabled = false;
			}
		);
	} );

	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest
			? event.target.closest( '.sugar-sync-trigger' )
			: null;

		// Another plugin's copy answers its own buttons.
		if ( ! button || ! ours( button ) ) {
			return;
		}

		event.preventDefault();

		if (
			button.classList.contains( 'is-syncing' ) ||
			! button.dataset.syncId
		) {
			return;
		}

		// A sync that cannot be undone asks first (`confirm`), yes in the
		// button's own words.
		if ( ! button.dataset.syncConfirm ) {
			api.start( button.dataset.syncId, button.dataset.container );

			return;
		}

		ask( {
			title: button.dataset.syncConfirm,
			accept: button.textContent.trim(),
			cancel: configFor( button.dataset.syncId ).i18n.cancel,
			danger: true,
		} ).then( ( yes ) => {
			if ( yes ) {
				api.start( button.dataset.syncId, button.dataset.container );
			}
		} );
	} );
} )();
