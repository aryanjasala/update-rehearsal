/**
 * Puts a rehearsal mark next to each update on Dashboard > Updates.
 */
( function () {
	'use strict';

	const ICONS = { green: 'yes-alt', amber: 'warning', red: 'dismiss' };

	const link = ( url, text ) => {
		const a = document.createElement( 'a' );
		a.href = url;
		a.textContent = text;
		return a;
	};

	// Where a mark goes: the name in the plugin or theme table, or the core update form.
	const place = ( mark ) => {
		if ( mark.type === 'core' ) {
			const version = Array.from( document.querySelectorAll( 'form[name="upgrade"] input[name="version"]' ) ).find( ( input ) => input.value === mark.to );
			return version ? version.closest( 'form' ) : null;
		}
		const form = mark.type === 'theme' ? 'upgrade-themes' : 'upgrade-plugins';
		const box = Array.from( document.querySelectorAll( 'form[name="' + form + '"] input[name="checked[]"]' ) ).find( ( input ) => input.value === mark.id );
		const row = box ? box.closest( 'tr' ) : null;
		return row ? row.querySelector( '.plugin-title p' ) : null;
	};

	( window.updateRehearsalMarks || [] ).forEach( ( mark ) => {
		const target = place( mark );
		if ( ! target ) {
			return;
		}
		const note = document.createElement( 'span' );
		note.className = 'urh-mark urh-mark-' + ( mark.verdict || 'none' );
		const icon = document.createElement( 'span' );
		// A check mark reads as a full pass, which a sample is not.
		icon.className = 'dashicons dashicons-' + ( mark.sample && mark.verdict === 'green' ? 'info' : ICONS[ mark.verdict ] || 'marker' );
		icon.setAttribute( 'aria-hidden', 'true' );
		note.appendChild( icon );
		note.appendChild( link( mark.url, mark.text ) );
		if ( mark.cancelUrl ) {
			note.appendChild( document.createTextNode( ' ' ) );
			note.appendChild( link( mark.cancelUrl, mark.cancelText ) );
		}
		target.appendChild( note );
	} );
}() );
