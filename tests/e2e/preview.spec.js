// End-to-end tests for the preview of a plugin removal. The fixture plugin Acme Events registers dynamic blocks that
// show a list: without the plugin they show nothing. The preview renders the posts twice and saves nothing.
const { test, expect, wp, wpEval } = require( './utils' );
const { content, revisions, installEvents, buildUsage, reset } = require( './seed' );

const PLUGIN = 'acme-events/acme-events.php';

test.describe.serial( 'Preview a plugin removal', () => {
	let site;

	test.beforeEach( () => {
		reset();
		site = installEvents();
		buildUsage();
	} );

	test.afterAll( () => {
		reset();
	} );

	test( 'the posts that use the blocks are rendered with and without them, and nothing changes', () => {
		const before = content( site.ids.page );
		const revs = revisions( site.ids.page );

		const rows = JSON.parse( wp( 'block-doctor', 'preview', 'acme-events', '--user=admin', '--format=json' ).split( '\n' ).filter( ( line ) => line.startsWith( '[' ) )[ 0 ] );

		expect( rows.length ).toBeGreaterThan( 0 );
		const page = rows.find( ( row ) => Number( row.id ) === site.ids.page );
		expect( page.status ).toBe( 'lost' );
		expect( page.with ).toContain( 'Bake sale' );
		expect( page.without ).not.toContain( 'Bake sale' );

		expect( content( site.ids.page ) ).toBe( before );
		expect( revisions( site.ids.page ) ).toBe( revs );
		expect( wpEval( `echo is_plugin_active( '${ PLUGIN }' ) ? 'on' : 'off';` ) ).toBe( 'on' );
		expect( wpEval( "echo WP_Block_Type_Registry::get_instance()->is_registered( 'acme/events' ) ? 'yes' : 'no';" ) ).toBe( 'yes' );
	} );

	test( 'a plugin that provides no blocks is refused', () => {
		expect( () => wp( 'block-doctor', 'preview', 'hello-dolly', '--user=admin' ) ).toThrow();
	} );
} );
