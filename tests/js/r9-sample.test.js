// Run: npm run test:unit:js
const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const core = require( '../../assets/js/rehearsal-core.js' );

const WORDS = { green: 'Looks safe to update.', amber: 'Check first.', red: 'Do not update yet.', sampleGreen: 'No problem found in the sample.' };

test( 'a green sample never reads as safe to update', () => {
	assert.equal( core.reportHeadline( WORDS, 'green', { posts: 50 } ), WORDS.sampleGreen );
	assert.equal( core.reportHeadline( WORDS, 'green', null ), WORDS.green );
	assert.equal( core.reportHeadline( WORDS, 'red', { posts: 50 } ), WORDS.red );
	assert.equal( core.reportHeadline( WORDS, 'amber', { posts: 50 } ), WORDS.amber );
} );
