/* Lightweight controller test; no browser rendering or network. */
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const vm = require( 'node:vm' );
let handler, callCount = 0, onSuccess, onFailure, closed, dialog, sent;
const document = {};
class Element {
	constructor( tag ) { this.tag = tag; this.children = []; this.attributes = {}; }
	append( ...els ) { this.children.push( ...els ); return this; }
	text( value ) { this.value = value; return this; }
	attr( name, value ) { this.attributes[ name ] = value; return this; }
	removeAttr( name ) { delete this.attributes[ name ]; return this; }
	remove() { this.removed = true; return this; }
	on( event, selector, fn ) { handler = fn; }
}
const $ = ( arg ) => arg instanceof Element ? arg : new Element( arg );
const config = { wgPageName: 'Test', wgArticleId: 10, wgCurRevisionId: 20, wgUserName: 'Admin' };
const mw = {
	msg: ( ...args ) => args.join( ':' ),
	util: { getUrl: ( name ) => '/wiki/' + name },
	config: { get: ( key ) => config[ key ] },
	Api: class {
		postWithToken( token, args ) {
			callCount++;
			sent = { token, ...args };
			return { then: ( success, failure ) => { onSuccess = success; onFailure = failure; } };
		}
		getErrorMessage() { return new Element( 'error' ); }
	}
};
const OO = { ui: { alert: ( body, options ) => {
	dialog = { body, options };
	return { always: ( cb ) => { closed = cb; } };
} } };
vm.runInNewContext( fs.readFileSync( __dirname + '/../resources/refresh.js', 'utf8' ), { $, mw, OO, document } );
const link = new Element( 'a' );
const event = { preventDefault() {} };
handler.call( link, event );
handler.call( link, event );
assert.equal( callCount, 1 );
assert.equal( sent.token, 'csrf' );
assert.equal( sent.pageid, 10 );
assert.equal( sent.revid, 20 );
onSuccess( { refreshpagelinks: { status: 'confirmed', categories: {
	before: 1, after: 1, added: [ 'Category:<test>' ], removed: [ 'Category:Old' ], addedCount: 1, removedCount: 1
} } } );
assert.equal( dialog.options.actions[ 0 ].label, 'refreshpagelinks-close' );
assert.ok( JSON.stringify( dialog.body ).includes( 'Category:<test>' ) );
assert.ok( JSON.stringify( dialog.body ).includes( '/wiki/Test' ) );
closed();
assert.equal( link.attributes[ 'aria-disabled' ], undefined );
handler.call( link, event );
assert.equal( callCount, 2 );
onFailure( 'badtoken', {} );
assert.ok( JSON.stringify( dialog.body ).includes( 'refreshpagelinks-request-failed' ) );
closed();
console.log( 'PASS: request identifiers, duplicate-click protection, result/close/reload, error report' );
