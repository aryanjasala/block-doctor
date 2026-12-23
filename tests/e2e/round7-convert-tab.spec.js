// End-to-end tests for the Convert blocks tab. The fixture plugin Acme Events registers acme/events;
// the rule maps it to core/latest-posts. Every test checks the database too.
const { test, expect, wp, logInAs } = require( './utils' );
const { createPost, content, revisions, installEvents, buildUsage, reset } = require( './seed' );

const CONVERT = '/wp-admin/tools.php?page=block-doctor&tab=convert';
const BEFORE = '<!-- wp:acme/events {"count":3} /-->';
const AFTER = '<!-- wp:latest-posts {"postsToShow":3,"displayPostDate":true} /-->';

async function fillRule( page ) {
	await page.locator( '.bdr-convert-from input' ).fill( 'acme/events' );
	await page.locator( '.bdr-convert-to input' ).fill( 'core/latest-posts' );
	await page.locator( '.bdr-convert-rename textarea' ).fill( 'count = postsToShow' );
	await page.locator( '.bdr-convert-set textarea' ).fill( 'displayPostDate = true' );
}

test.describe.serial( 'Convert blocks tab', () => {
	let id;

	test.beforeEach( () => {
		reset();
		// Only the plugin is wanted here: its sample posts use the block too and would be counted.
		const { ids } = installEvents();
		wp( 'post', 'delete', ...Object.values( ids ).map( String ), '--force' );
		id = createPost( 'Events page', BEFORE );
		buildUsage();
	} );

	test.afterAll( () => {
		reset();
	} );

	test( 'the tab previews the change with a diff and saves nothing', async ( { page } ) => {
		await page.goto( CONVERT );
		await expect( page.getByRole( 'link', { name: 'Convert blocks' } ) ).toHaveAttribute( 'aria-current', 'page' );
		await fillRule( page );
		await page.locator( '.bdr-convert-preview' ).click();

		await expect( page.locator( '.bdr-convert-summary' ) ).toContainText( '1 block in 1 post would change' );
		await page.locator( '.bdr-preview-item .bdr-toggle-diff' ).click();
		await expect( page.locator( '.bdr-diff-add' ) ).toContainText( 'wp:latest-posts' );
		expect( content( id ) ).toContain( BEFORE );
	} );

	test( 'apply converts the post, keeps a revision and Undo batch puts it back', async ( { page } ) => {
		const revs = revisions( id );
		await page.goto( CONVERT );
		await fillRule( page );
		await page.locator( '.bdr-convert-preview' ).click();
		await page.locator( '.bdr-convert-apply' ).click();
		await page.locator( '.bdr-confirm-yes' ).click();

		const notice = page.locator( '.bdr-notice' );
		await expect( notice ).toContainText( 'Converted 1 block in 1 post' );
		expect( content( id ) ).toContain( AFTER );
		expect( revisions( id ) ).toBeGreaterThan( revs );

		await notice.getByRole( 'button', { name: 'Undo batch' } ).click();
		await expect( page.locator( '.bdr-notice' ) ).toContainText( 'undone' );
		expect( content( id ) ).toContain( BEFORE );
	} );

	test( 'a target that is not registered shows the error and changes nothing', async ( { page } ) => {
		await page.goto( CONVERT );
		await page.locator( '.bdr-convert-from input' ).fill( 'acme/events' );
		await page.locator( '.bdr-convert-to input' ).fill( 'nope/missing' );
		await page.locator( '.bdr-convert-preview' ).click();

		await expect( page.locator( '.bdr-convert-error' ) ).toContainText( 'not registered' );
		expect( content( id ) ).toContain( BEFORE );
	} );

	test( 'an editor sees the scan tab, not the Convert blocks tab', async ( { browser } ) => {
		wp( 'user', 'create', 'bdr_editor', 'bdr_editor@example.com', '--role=editor', '--user_pass=editor-pass' );
		const { context, page } = await logInAs( browser, 'bdr_editor', 'editor-pass' );
		try {
			await page.goto( CONVERT );
			await expect( page.locator( '.bdr-nav' ) ).toBeVisible();
			await expect( page.getByRole( 'link', { name: 'Convert blocks' } ) ).toHaveCount( 0 );
			await expect( page.locator( '.bdr-convert' ) ).toHaveCount( 0 );
		} finally {
			await context.close();
			wp( 'user', 'delete', 'bdr_editor', '--yes' );
		}
	} );
} );
