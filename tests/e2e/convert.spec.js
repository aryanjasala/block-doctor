// End-to-end tests for converting one block type to another. The fixture plugin Acme Events registers acme/events;
// the rule maps it to core/latest-posts. Every test checks the database too.
const { test, expect, wp } = require( './utils' );
const { createPost, content, revisions, installEvents, buildUsage, reset } = require( './seed' );

const RULE = JSON.stringify( { from: 'acme/events', to: 'core/latest-posts', rename: { count: 'postsToShow' }, set: { displayPostDate: true } } );
const BEFORE = '<!-- wp:acme/events {"count":3} /-->';
const AFTER = '<!-- wp:latest-posts {"postsToShow":3,"displayPostDate":true} /-->';

test.describe.serial( 'Convert one block type to another', () => {
	let id;

	test.beforeEach( () => {
		reset();
		installEvents();
		id = createPost( 'Events page', `<!-- wp:paragraph -->\n<p>Intro</p>\n<!-- /wp:paragraph -->\n\n${ BEFORE }` );
		buildUsage();
	} );

	test.afterAll( () => {
		reset();
	} );

	test( 'a preview lists the posts and saves nothing', () => {
		const out = wp( 'block-doctor', 'convert', RULE, '--user=admin' );

		expect( out ).toMatch( /\d+ blocks in \d+ posts? would change/ );
		expect( content( id ) ).toContain( BEFORE );
	} );

	test( 'apply maps the block and its attributes, keeps a revision and one batch undoes it', () => {
		const revs = revisions( id );
		const out = wp( 'block-doctor', 'convert', RULE, '--apply', '--user=admin' );
		const batch = Number( /batch (\d+)/.exec( out )[ 1 ] );

		expect( content( id ) ).toContain( AFTER );
		expect( content( id ) ).not.toContain( 'acme/events' );
		expect( revisions( id ) ).toBeGreaterThan( revs );

		expect( wp( 'block-doctor', 'undo-batch', String( batch ) ) ).toContain( `Batch ${ batch } undone` );
		expect( content( id ) ).toContain( BEFORE );
	} );

	test( 'a target that is not registered or not dynamic is refused', () => {
		for ( const to of [ 'nope/missing', 'core/paragraph' ] ) {
			expect( () => wp( 'block-doctor', 'convert', JSON.stringify( { from: 'acme/events', to } ), '--user=admin' ) ).toThrow();
		}
		expect( content( id ) ).toContain( BEFORE );
	} );
} );
