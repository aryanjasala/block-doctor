// Unit tests for the rule the Convert blocks tab builds from its fields.
// Run: npm run test:unit:js
const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { buildRule, pairLines } = require( '../../assets/js/doctor.js' );

test( 'the fields become a rule', () => {
	const rule = buildRule( { from: ' acme/events ', to: 'core/latest-posts', rename: 'count=postsToShow\nold = new', set: 'displayPostDate=true\nlabel=Events\nlimit=3', drop: 'legacy, , extra', keepHtml: false } );
	assert.deepEqual( rule, {
		from: 'acme/events',
		to: 'core/latest-posts',
		rename: { count: 'postsToShow', old: 'new' },
		set: { displayPostDate: true, label: 'Events', limit: 3 },
		drop: [ 'legacy', 'extra' ],
		keep_html: false,
	} );
} );

test( 'empty fields give an empty rule', () => {
	assert.deepEqual( buildRule( {} ), { from: '', to: '', rename: {}, set: {}, drop: [], keep_html: false } );
	assert.equal( buildRule( { keepHtml: true } ).keep_html, true );
} );

test( 'lines without a name or an equals sign are skipped', () => {
	assert.deepEqual( pairLines( '=x\nnoequals\nkept=1', false ), { kept: '1' } );
	assert.deepEqual( pairLines( 'a=\nb=', false ), {} );
	assert.deepEqual( pairLines( 'a=', true ), { a: '' } );
} );
