'use strict';
const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { readFileSync } = require( 'node:fs' );
const { resolve } = require( 'node:path' );
const { JSDOM } = require( 'jsdom' );
const script = readFileSync( resolve( __dirname, '../../assets/js/form.js' ), 'utf8' );

/* Sendet das Formular; answers sind die Antworten des Servers der Reihe nach. */
async function submitWith( answers ) {
	const dom = new JSDOM( `<form data-mlab-form data-rest="/submit" data-messages="{}">
		<div data-mlab="summary" hidden></div>
		<input name="form_id" value="7"><input name="mlab_ts" value="alt"><input name="mlab_source"><input name="mlab_referrer">
		<button class="mlab-form__submit"></button></form>`, { runScripts: 'outside-only', url: 'https://example.org/' } );
	const tokens = [];
	dom.window.fetch = ( url, options ) => {
		tokens.push( options.body.get( 'mlab_ts' ) );
		const data = answers[ tokens.length - 1 ];
		return Promise.resolve( { json: () => Promise.resolve( data ) } );
	};
	dom.window.eval( script );
	const doc = dom.window.document;
	doc.querySelector( 'form' ).dispatchEvent( new dom.window.Event( 'submit', { cancelable: true } ) );
	await new Promise( ( done ) => setTimeout( done, 20 ) );
	return { doc, tokens };
}

test( 'an expired token is replaced and the form is sent again once', async () => {
	const { doc, tokens } = await submitWith( [ { status: 'blocked', token: 'neu' }, { status: 'success', message: 'Danke' } ] );
	assert.deepEqual( tokens, [ 'alt', 'neu' ] );
	assert.equal( doc.querySelector( '.mlab-form__success' ).textContent, 'Danke' );
} );

test( 'a second expired answer shows the message instead of looping', async () => {
	const { doc, tokens } = await submitWith( [ { status: 'blocked', token: 'neu' }, { status: 'blocked', token: 'neu2', message: 'Blockiert' } ] );
	assert.equal( tokens.length, 2 );
	assert.match( doc.querySelector( '[data-mlab=summary]' ).textContent, /Blockiert/ );
	assert.equal( doc.querySelector( 'button' ).disabled, false );
} );
