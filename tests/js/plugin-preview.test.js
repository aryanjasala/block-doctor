// Unit tests for the sentence above the removal preview on the Plugins screen.
// Run: npm run test:unit:js
const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { previewSummary } = require( '../../assets/js/plugins.js' );

const i18n = {
	__: ( text ) => text,
	_n: ( one, many, count ) => ( count === 1 ? one : many ),
	sprintf: ( text, ...values ) => {
		let at = 0;
		return text.replace( /%(\d\$)?s/g, () => String( values[ at++ ] ) );
	},
};

test( 'says how many posts were compared and how many would lose text', () => {
	assert.equal( previewSummary( { sampled: 10, total: 212, broken: 3 }, i18n ), 'Compared 10 of 212 posts. 3 posts would lose text they show now.' );
	assert.equal( previewSummary( { sampled: 1, total: 1, broken: 1 }, i18n ), 'Compared 1 of 1 post. 1 post would lose text it shows now.' );
} );

test( 'says so when nothing would be lost, or no post can be compared', () => {
	assert.equal( previewSummary( { sampled: 4, total: 4, broken: 0 }, i18n ), 'Compared 4 of 4 posts. No post would lose text it shows now.' );
	assert.match( previewSummary( { sampled: 0, total: 5, broken: 0 }, i18n ), /nothing to compare/ );
} );
