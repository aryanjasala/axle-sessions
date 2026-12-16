/**
 * Axle Sessions: in-place confirm steps, the typed confirm for "Sign everyone out"
 * and spoken results. Everything also works without it: the links go straight to the
 * server-side step.
 *
 * Hooks for other scripts:
 *   wp.hooks.applyFilters( 'axle_sessions.confirm_message', message, link )
 *   wp.hooks.doAction( 'axle_sessions.confirm_opened', link, box )
 */
( function () {
	'use strict';

	const data = window.axleSessionsAdmin || {};
	const wp = window.wp || {};
	let open = null;

	/**
	 * Says something to screen readers.
	 *
	 * @param {string} text       Text to announce.
	 * @param {string} politeness polite or assertive.
	 */
	function speak( text, politeness ) {
		if ( wp.a11y && wp.a11y.speak && text ) {
			wp.a11y.speak( text, politeness || 'polite' );
		}
	}

	/**
	 * Removes the open confirm box and gives focus back to its link.
	 *
	 * @param {boolean} restore Whether to move focus back.
	 */
	function close( restore ) {
		if ( ! open ) {
			return;
		}
		const trigger = open.trigger;
		open.box.parentNode.removeChild( open.box );
		open = null;
		if ( restore && trigger ) {
			trigger.focus();
		}
	}

	/**
	 * Opens the confirm box for a link.
	 *
	 * @param {HTMLAnchorElement} link The link that was activated.
	 */
	function ask( link ) {
		close( false );

		const title = link.getAttribute( 'data-axle-sessions-confirm-title' ) || data.title || '';
		let message = link.getAttribute( 'data-axle-sessions-confirm' ) || '';
		if ( wp.hooks && wp.hooks.applyFilters ) {
			message = wp.hooks.applyFilters( 'axle_sessions.confirm_message', message, link );
		}

		const id = 'axle-sessions-confirm-' + Date.now();
		const box = document.createElement( 'div' );
		box.className = 'axle-confirm axle-confirm--danger axle-sessions-confirm-box';
		box.setAttribute( 'role', 'group' );
		box.setAttribute( 'aria-labelledby', id );

		const heading = document.createElement( 'p' );
		heading.id = id;
		heading.className = 'axle-confirm__title';
		const strong = document.createElement( 'strong' );
		strong.textContent = title;
		heading.appendChild( strong );

		const body = document.createElement( 'p' );
		body.textContent = message;

		const actions = document.createElement( 'p' );
		actions.className = 'axle-actions';

		const yes = document.createElement( 'a' );
		yes.className = 'button axle-button--danger';
		yes.href = link.href;
		yes.textContent = link.getAttribute( 'data-axle-sessions-confirm-button' ) || data.confirm || '';

		const no = document.createElement( 'button' );
		no.type = 'button';
		no.className = 'button-link';
		no.textContent = data.cancel || '';
		no.addEventListener( 'click', function () {
			close( true );
		} );

		actions.appendChild( yes );
		actions.appendChild( no );
		box.appendChild( heading );
		box.appendChild( body );
		box.appendChild( actions );
		box.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key ) {
				event.preventDefault();
				close( true );
			}
		} );

		const anchor = link.closest( '.axle-scroll' ) || link.closest( 'table' ) || link.parentNode;
		anchor.parentNode.insertBefore( box, anchor.nextSibling );
		open = { box, trigger: link };
		yes.focus();
		speak( title + '. ' + message );
		if ( wp.hooks && wp.hooks.doAction ) {
			wp.hooks.doAction( 'axle_sessions.confirm_opened', link, box );
		}
	}

	document.addEventListener( 'click', function ( event ) {
		const link = event.target.closest ? event.target.closest( 'a[data-axle-sessions-confirm]' ) : null;
		if ( ! link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || 0 !== event.button ) {
			return;
		}
		event.preventDefault();
		ask( link );
	} );

	/**
	 * Keeps the "Sign everyone out" button off until the words match. The server checks them too.
	 */
	function typedConfirm() {
		const input = document.querySelector( '[data-axle-sessions-typed]' );
		const button = document.querySelector( '[data-axle-sessions-typed-button]' );
		if ( ! input || ! button ) {
			return;
		}
		const word = input.getAttribute( 'data-axle-sessions-typed' );
		const update = function () {
			const match = input.value.trim() === word;
			button.disabled = ! match;
			button.setAttribute( 'aria-disabled', match ? 'false' : 'true' );
		};
		input.addEventListener( 'input', update );
		update();
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		typedConfirm();
		const notice = document.querySelector( '.axle-sessions-notice' );
		if ( notice ) {
			speak( notice.textContent );
		}
		const progress = document.querySelector( '[data-axle-sessions-progress]' );
		if ( progress ) {
			speak( progress.getAttribute( 'data-axle-sessions-progress' ) );
			const next = document.querySelector( '[data-axle-sessions-continue]' );
			if ( next ) {
				window.setTimeout( function () {
					window.location.assign( next.href );
				}, 600 );
			}
		}
	} );
}() );
