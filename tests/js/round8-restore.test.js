// The verdict of a restored backup, which has no "before" to compare with. Run: npm run test:unit:js
const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const core = require( '../../assets/js/rehearsal-core.js' );

const URL_HOME = { path: '/', label: 'Home', admin: false, compare: true };
const page = ( status, html, errors ) => ( { status, ms: 5, html, errors: errors || [] } );

test( 'a page that opens is green', () => {
	const result = core.restorePage( URL_HOME, page( 200, '<p>Hello</p>' ) );
	assert.equal( result.verdict, 'green' );
	assert.deepEqual( result.reasons, [] );
} );

test( 'server errors, blank pages and fatal errors are red', () => {
	assert.equal( core.restorePage( URL_HOME, page( 500, 'x' ) ).verdict, 'red' );
	assert.equal( core.restorePage( URL_HOME, page( 200, '' ) ).verdict, 'red' );
	assert.equal( core.restorePage( URL_HOME, page( 200, '<p>x</p>', [ { key: 'a', fatal: true, level: 'fatal' } ] ) ).verdict, 'red' );
} );

test( 'another status or a warning is amber, and the reason has no "before"', () => {
	const result = core.restorePage( URL_HOME, page( 404, '<p>Not found</p>' ) );
	assert.equal( result.verdict, 'amber' );
	assert.equal( result.reasons[ 0 ].code, 'restore_status' );
	assert.equal( result.reasons[ 0 ].after, 404 );
	assert.equal( core.restorePage( URL_HOME, page( 200, '<p>x</p>', [ { key: 'w', level: 'warning' } ] ) ).verdict, 'amber' );
} );

test( 'missing code and core tables that did not load are red, other tables amber', () => {
	const missing = core.restoreProblems( { missing: [ { type: 'plugin', name: 'gone/gone.php' } ], site: { table_prefix: 'bk_' } }, [] );
	assert.equal( missing.verdict, 'red' );
	assert.equal( missing.reasons[ 0 ].code, 'restore_missing_plugin' );
	const manifest = { missing: [], site: { table_prefix: 'bk_' } };
	assert.equal( core.restoreProblems( manifest, [ { table: 'bk_posts', error: 'x' } ] ).verdict, 'red' );
	assert.equal( core.restoreProblems( manifest, [ { table: 'bk_shop', error: 'x' } ] ).verdict, 'amber' );
	assert.equal( core.restoreProblems( manifest, [] ).verdict, 'green' );
} );
