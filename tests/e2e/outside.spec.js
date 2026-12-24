// End-to-end tests for posts written outside the editor: what is noted, what is flagged, and that nothing healthy is.
const { test, expect, wp, wpEval, openEditor, appPasswordClient } = require( './utils' );
const { MARKUP, content, issues, option, reset, allowAppPasswords } = require( './seed' );

const SCREEN = '/wp-admin/tools.php?page=block-doctor';
const queue = () => Object.keys( option( 'block_doctor_outside_queue' )?.posts || {} ).map( Number );

/**
 * Creates a published post through the REST API.
 *
 * @param {Object} client Client from appPasswordClient().
 * @param {string} title  Title.
 * @param {string} markup Content.
 * @return {Promise<number>} Post ID.
 */
async function write( client, title, markup ) {
	const response = await client.call( 'POST', '/wp/v2/posts', { title, content: markup, status: 'publish' } );
	expect( response.status ).toBe( 201 );
	return response.body.id;
}

test.describe.serial( 'Posts written outside the editor', () => {
	let client;

	test.beforeEach( async () => {
		reset();
		allowAppPasswords();
		client = await appPasswordClient( 'admin', 'bdr-outside' );
	} );

	test.afterEach( async () => {
		await client.dispose();
	} );

	test.afterAll( () => {
		reset();
	} );

	test( 'writes are queued, the broken ones are flagged, and a fix can be undone', async ( { page } ) => {
		const valid = await write( client, 'Valid', MARKUP.paragraph( 'All good.' ) );
		const plain = await write( client, 'Plain HTML', MARKUP.classic );
		const unclosed = await write( client, 'Unclosed', '<!-- wp:paragraph -->\n<p>Cut off' );
		const heading = await write( client, 'Wrong heading', MARKUP.badHeading );
		const before = content( heading );
		expect( queue().sort() ).toEqual( [ valid, plain, unclosed, heading ].sort() );

		wp( 'cron', 'event', 'run', 'block_doctor_outside_check' );
		expect( issues( valid ) ).toEqual( [] );
		expect( issues( plain ) ).toEqual( [ 'classic@0' ] );
		expect( issues( unclosed ) ).toEqual( [ 'broken-comment@0' ] );

		// The screen runs the browser check, which finds the invalid heading.
		await page.goto( SCREEN );
		const card = page.locator( '.bdr-outside' );
		await expect( card ).toContainText( '4 posts were written outside the editor since today. 3 have a problem.', { timeout: 30_000 } );
		expect( content( heading ) ).toBe( before );

		await card.locator( '.bdr-outside-show' ).click();
		await expect( page.locator( '.bdr-table tbody tr' ) ).toHaveCount( 3 );
		await expect( page.locator( `.bdr-table tr[data-post="${ heading }"] .bdr-written` ) ).toContainText( 'Written by an application password, by admin' );

		await page.locator( `.bdr-table tr[data-post="${ heading }"] input[type="checkbox"]` ).check();
		await page.locator( '.bdr-fix-selected' ).click();
		await page.locator( '.bdr-apply' ).click();
		await expect( page.locator( '.bdr-modal .components-notice' ) ).toBeVisible();
		expect( content( heading ) ).not.toBe( before );
		// A fixed post has been seen by a person.
		expect( queue() ).not.toContain( heading );

		await page.locator( '.bdr-close' ).click();
		await page.locator( '.bdr-batches .bdr-undo' ).click();
		await page.locator( '.bdr-batches .axle-confirm .bdr-confirm-yes' ).click();
		await expect.poll( () => content( heading ) ).toBe( before );
	} );

	test( 'a save in the editor is not queued, and takes a queued post off the list', async ( { page, rest } ) => {
		const queued = await write( client, 'From a script', MARKUP.paragraph( 'One.' ) );
		const typed = await rest( 'POST', '/wp/v2/posts', { title: 'Typed', content: '<p>Cookie and nonce</p>', status: 'publish' } );
		expect( typed.status ).toBe( 201 );
		expect( queue() ).toEqual( [ queued ] );

		await openEditor( page, queued );
		await page.evaluate( async () => {
			window.wp.data.dispatch( 'core/editor' ).editPost( { title: 'Seen by a person' } );
			await window.wp.data.dispatch( 'core/editor' ).savePost();
		} );
		await expect.poll( queue ).toEqual( [] );
	} );

	test( 'blocks the editor itself writes are never reported', async ( { page } ) => {
		await page.goto( SCREEN );
		await page.waitForFunction( () => window.wp.blocks.getBlockType( 'core/paragraph' ) );
		const markup = await page.evaluate( () => {
			const { createBlock, serialize } = window.wp.blocks;
			return serialize( [
				createBlock( 'core/paragraph', { content: 'Text with <strong>bold</strong> and --> in it' } ),
				createBlock( 'core/heading', { content: 'Title', level: 3 } ),
				createBlock( 'core/list', {}, [ createBlock( 'core/list-item', { content: 'One' } ) ] ),
				createBlock( 'core/quote', {}, [ createBlock( 'core/paragraph', { content: 'Quoted' } ) ] ),
				createBlock( 'core/image', { url: 'https://example.com/a.jpg', alt: 'A' } ),
				createBlock( 'core/buttons', {}, [ createBlock( 'core/button', { text: 'Go', url: 'https://example.com/?a=1&b=2' } ) ] ),
				createBlock( 'core/columns', {}, [ createBlock( 'core/column', {}, [ createBlock( 'core/group', {}, [ createBlock( 'core/separator' ) ] ) ] ) ] ),
				createBlock( 'core/code', { content: '&lt;!-- wp:paragraph -->' } ),
				createBlock( 'core/more' ),
				createBlock( 'core/spacer', { height: '20px' } ),
				createBlock( 'core/latest-posts', { postsToShow: 3 } ),
				createBlock( 'core/html', { content: '<style>.a{b:c}</style>' } ),
			] );
		} );
		const id = await write( client, 'Healthy', markup );
		wp( 'cron', 'event', 'run', 'block_doctor_outside_check' );

		await page.reload();
		await expect( page.locator( '.bdr-outside' ) ).toContainText( 'No problem found.', { timeout: 30_000 } );
		expect( issues( id ) ).toEqual( [] );
		expect( wpEval( `echo get_post_status( ${ id } );` ) ).toBe( 'publish' );
	} );
} );
