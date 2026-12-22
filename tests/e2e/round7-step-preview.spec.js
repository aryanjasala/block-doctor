// End-to-end test for the Preview button in the step before Deactivate. Acme Events registers dynamic blocks that
// show a list, so without the plugin a post loses that text. Nothing is saved and the plugin stays on.
const { test, expect, wpEval } = require( './utils' );
const { content, installEvents, buildUsage, reset } = require( './seed' );

const PLUGIN = 'acme-events/acme-events.php';

test.describe.serial( 'Preview from the Deactivate step', () => {
	let site;

	test.beforeEach( () => {
		reset();
		site = installEvents();
		buildUsage();
	} );

	test.afterAll( () => {
		reset();
	} );

	test( 'the button lists the posts that would lose text and changes nothing', async ( { page } ) => {
		const before = content( site.ids.page );
		await page.goto( '/wp-admin/plugins.php' );
		await page.locator( 'tr[data-slug="acme-events"] .deactivate a' ).click();

		const step = page.locator( '.block-doctor-warning-row .axle-confirm' );
		await step.getByRole( 'button', { name: 'Preview without it' } ).click();

		const result = step.locator( '.block-doctor-preview-result' );
		await expect( result ).toContainText( 'would lose text they show now' );
		await expect( result.locator( `li[data-status="lost"]` ).first() ).toContainText( 'Loses text' );
		await result.locator( 'summary' ).first().click();
		await expect( result ).toContainText( 'Bake sale' );

		expect( content( site.ids.page ) ).toBe( before );
		expect( wpEval( `echo is_plugin_active( '${ PLUGIN }' ) ? 'on' : 'off';` ) ).toBe( 'on' );
		await step.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( step ).toHaveCount( 0 );
	} );
} );
