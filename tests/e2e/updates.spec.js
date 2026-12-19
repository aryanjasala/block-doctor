// End-to-end tests for the check after a plugin or theme that provides blocks was updated.
// The fixture plugin Acme Events stands in for the updated plugin: the stored version is older than the installed one,
// and switching the plugin off leaves its blocks unregistered, the way a rename in an update does.
const { test, expect, wp, wpEval } = require( './utils' );
const { installEvents, buildUsage, option, reset } = require( './seed' );

const PLUGIN = 'acme-events/acme-events.php';
const KEY = `plugin:${ PLUGIN }`;

const rows = () => JSON.parse( wp( 'block-doctor', 'updates', '--check', '--format=json' ) );

test.describe.serial( 'Check after an update', () => {
	test.beforeEach( () => {
		reset();
		installEvents();
		buildUsage();
		wpEval( "delete_option( 'block_doctor_versions' ); delete_option( 'block_doctor_updated' );" );
	} );

	test.afterAll( () => {
		reset();
	} );

	test( 'the first look takes a snapshot and reports nothing', async () => {
		expect( rows() ).toEqual( [] );
		expect( option( 'block_doctor_versions' ) ).toHaveProperty( [ KEY ] );
	} );

	test( 'a changed version lists the posts that now have a broken block, and Site Health and the notice say so', async ( { page } ) => {
		rows();
		wpEval( `$v = get_option( 'block_doctor_versions' ); $v['${ KEY }'] = '0.9'; update_option( 'block_doctor_versions', $v );` );
		wp( 'plugin', 'deactivate', 'acme-events' );

		const found = rows();
		expect( found ).toHaveLength( 1 );
		expect( found[ 0 ] ).toMatchObject( { provider: KEY, name: 'Acme Events', from: '0.9' } );
		expect( Number( found[ 0 ].posts ) ).toBeGreaterThan( 0 );

		const health = JSON.parse( wpEval( 'echo wp_json_encode( ( new AryanX\\Axle\\BlockDoctor\\Health\\SiteHealth( AryanX\\Axle\\BlockDoctor\\Plugin::instance()->report(), AryanX\\Axle\\BlockDoctor\\Plugin::instance()->usage(), AryanX\\Axle\\BlockDoctor\\Plugin::instance()->deactivation(), null, AryanX\\Axle\\BlockDoctor\\Plugin::instance()->updates() ) )->run_updates() );' ) );
		expect( health.status ).toBe( 'recommended' );

		await page.goto( '/wp-admin/plugins.php' );
		const notice = page.locator( '.block-doctor-updated' );
		await expect( notice ).toContainText( 'Acme Events was updated from 0.9 to' );
		await notice.getByRole( 'link', { name: 'Dismiss' } ).click();
		await expect( page.locator( '.block-doctor-updated' ) ).toHaveCount( 0 );
		expect( option( 'block_doctor_updated' ) ).toBeFalsy();
	} );
} );
