// Fixtures for the end-to-end tests, the screenshots and the demo: posts with
// deliberately broken blocks, a JavaScript-only block from a small must-use
// plugin, and a clean slate between tests.
const { wp, wpEval } = require( './utils' );

const OPTIONS = [ 'block_doctor_index', 'block_doctor_scan', 'block_doctor_server_scan', 'block_doctor_batches', 'block_doctor_js_blocks', 'block_doctor_usage_scan', 'block_doctor_providers', 'block_doctor_js_sources', 'block_doctor_affected', 'block_doctor_keep', 'block_doctor_versions', 'block_doctor_updated', 'block_doctor_outside_queue' ];

// Markup that is broken the same way on WordPress 6.6, 6.9 and 7.x.
const MARKUP = {
	paragraph: ( text ) => `<!-- wp:paragraph -->\n<p>${ text }</p>\n<!-- /wp:paragraph -->`,
	// The heading says level 3, the HTML is an h2.
	badHeading: '<!-- wp:heading {"level":3} -->\n<h2 class="wp-block-heading">Opening hours</h2>\n<!-- /wp:heading -->',
	goodHeading: '<!-- wp:heading {"level":3} -->\n<h3 class="wp-block-heading">Opening hours</h3>\n<!-- /wp:heading -->',
	// An image block saved as a div instead of a figure.
	badImage: '<!-- wp:image -->\n<div class="wp-block-image"><img src="https://example.com/storefront.jpg" alt="Storefront"/></div>\n<!-- /wp:image -->',
	goodImage: '<!-- wp:image -->\n<figure class="wp-block-image"><img src="https://example.com/storefront.jpg" alt="Storefront"/></figure>\n<!-- /wp:image -->',
	widget: '<!-- wp:acme/widget {"color":"red"} -->\n<div class="acme-widget">Order online</div>\n<!-- /wp:acme/widget -->',
	classic: '<p>We bake <strong>sourdough</strong> every morning.</p>\n<p>Ask about gluten-free loaves.</p>',
	// A heading saved before WordPress added the wp-block-heading class.
	oldHeading: '<!-- wp:heading -->\n<h2>Our story</h2>\n<!-- /wp:heading -->',
	notice: '<!-- wp:acme/notice -->\n<div class="wp-block-acme-notice acme-notice"><p>Closed on Mondays</p></div>\n<!-- /wp:acme/notice -->',
	// Saved before the plugin's block got its generated class name.
	badNotice: '<!-- wp:acme/notice -->\n<div class="acme-notice"><p>Closed on Mondays</p></div>\n<!-- /wp:acme/notice -->',
	nested: '<!-- wp:group {"layout":{"type":"constrained"}} -->\n<div class="wp-block-group"><!-- wp:paragraph -->\n<p>Inside a group</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:heading {"level":4} -->\n<h2 class="wp-block-heading">Wrong level inside</h2>\n<!-- /wp:heading --></div>\n<!-- /wp:group -->',
};

// A block registered only in JavaScript, on enqueue_block_editor_assets, like many plugins do.
const MU_PLUGIN = `<?php
add_action( 'enqueue_block_editor_assets', function () {
	wp_register_script( 'acme-notice', false, array( 'wp-blocks', 'wp-element' ), '1', true );
	wp_enqueue_script( 'acme-notice' );
	wp_add_inline_script( 'acme-notice', "wp.blocks.registerBlockType( 'acme/notice', { title: 'Notice', category: 'text', attributes: { text: { type: 'string', source: 'html', selector: 'p' } }, edit: function () { return null; }, save: function ( props ) { return wp.element.createElement( 'div', { className: 'acme-notice' }, wp.element.createElement( 'p', null, props.attributes.text ) ); } } );" );
} );
`;

const b64 = ( text ) => Buffer.from( String( text ), 'utf8' ).toString( 'base64' );

// The fixtures are written with WP-CLI. Without this they would all count as posts written outside the editor.
const BY_HAND = "add_filter( 'block_doctor_outside_source', '__return_empty_string' );";

/**
 * Creates a post with raw content, past kses, and returns its ID.
 *
 * @param {string} title   Title.
 * @param {string} content Block markup.
 * @param {Object} fields  Other wp_insert_post() fields.
 * @return {number} Post ID.
 */
function createPost( title, content, { outside = false, ...fields } = {} ) {
	const extra = Object.entries( fields )
		.map( ( [ key, value ] ) => `'${ key }' => base64_decode( '${ b64( value ) }' ),` )
		.join( ' ' );
	return Number(
		wpEval( `${ outside ? '' : BY_HAND } kses_remove_filters();
			echo wp_insert_post( wp_slash( array( 'post_title' => base64_decode( '${ b64( title ) }' ), 'post_content' => base64_decode( '${ b64( content ) }' ), 'post_status' => 'publish', ${ extra } ) ) );` )
	);
}

/** The raw content of a post. */
const content = ( id ) => wpEval( `echo get_post( ${ id } )->post_content;` );

/** A post's stored issues as kind@path strings. */
const issues = ( id ) =>
	JSON.parse( wpEval( `$r = get_post_meta( ${ id }, '_block_doctor_issues', true ); echo wp_json_encode( $r ? $r['issues'] : array() );` ) ).map( ( issue ) => `${ issue.kind }@${ issue.path.join( '.' ) }` );

/** An option as JSON. */
const option = ( name ) => JSON.parse( wpEval( `echo wp_json_encode( get_option( '${ name }', null ) );` ) );

/** How many revisions a post has. */
const revisions = ( id ) => Number( wpEval( `echo count( wp_get_post_revisions( ${ id } ) );` ) );

// A plugin block registered the usual way, from block.json with an editor script file, and a
// block registered only in PHP (rendered on the server, no editor script at all).
const SHELF = {
	'acme-shelf/block.json': JSON.stringify( {
		apiVersion: 3,
		name: 'acme/shelf',
		title: 'Shelf',
		category: 'text',
		attributes: { label: { type: 'string', source: 'html', selector: 'p' } },
		editorScript: 'file:./index.js',
	} ),
	'acme-shelf/index.js':
		"wp.blocks.registerBlockType( 'acme/shelf', { edit: function () { return null; }, save: function ( props ) { return wp.element.createElement( 'div', { className: 'acme-shelf' }, wp.element.createElement( 'p', null, props.attributes.label ) ); } } );",
	'acme-shelf/index.asset.php': "<?php return array( 'dependencies' => array( 'wp-blocks', 'wp-element' ), 'version' => '1' );",
	'acme-shelf.php': `<?php
add_action( 'init', function () {
	register_block_type( __DIR__ . '/acme-shelf' );
	register_block_type( 'acme/clock', array( 'render_callback' => function () { return '<p>Open now</p>'; } ) );
} );
`,
};

// A real plugin: a block.json block with an editor script, a block registered in PHP with a
// render callback, and a block registered only in JavaScript from a script file. Its blocks
// show where each kind of block gets its plugin from.
const ACME = {
	'acme-gallery/acme-gallery.php': `<?php
/**
 * Plugin Name: Acme Gallery
 */
function acme_gallery_ticker() {
	return '<p>Ticker</p>';
}
add_action( 'init', function () {
	register_block_type( __DIR__ . '/block' );
	register_block_type( 'acme/ticker', array( 'render_callback' => 'acme_gallery_ticker' ) );
} );
add_action( 'enqueue_block_editor_assets', function () {
	wp_enqueue_script( 'acme-gallery-js', plugins_url( 'js-only.js', __FILE__ ), array( 'wp-blocks', 'wp-element' ), '1', true );
} );
`,
	'acme-gallery/block/block.json': JSON.stringify( { apiVersion: 3, name: 'acme/gallery', title: 'Acme gallery', category: 'media', editorScript: 'file:./index.js' } ),
	'acme-gallery/block/index.js': "wp.blocks.registerBlockType( 'acme/gallery', { edit: function () { return null; }, save: function () { return null; } } );",
	'acme-gallery/block/index.asset.php': "<?php return array( 'dependencies' => array( 'wp-blocks', 'wp-element' ), 'version' => '1' );",
	'acme-gallery/js-only.js': "wp.blocks.registerBlockType( 'acme/js-only', { title: 'Acme JS only', category: 'text', edit: function () { return null; }, save: function () { return null; } } );",
};

// A plugin with dynamic blocks (no saved HTML, the plugin's code draws them): one that renders in its post's
// context, one that greets the logged-in user by name, one with a security token, and a contact form.
const EVENTS = {
	'acme-events/acme-events.php': `<?php
/**
 * Plugin Name: Acme Events
 * Version: 1.0
 */
add_action( 'init', function () {
	register_block_type( 'acme/events', array( 'render_callback' => function () {
		return '<ul class="acme-events" data-for="' . esc_attr( get_the_title() ) . '"><li>Bake sale</li><li>Open day</li></ul>';
	} ) );
	register_block_type( 'acme/greeting', array( 'render_callback' => function () {
		return is_user_logged_in() ? '<p>Hello ' . esc_html( wp_get_current_user()->display_name ) . '</p>' : '<p>Hello guest</p>';
	} ) );
	register_block_type( 'acme/poll', array( 'render_callback' => function () {
		return '<div class="acme-poll" data-token="' . esc_attr( wp_create_nonce( 'acme-poll' ) ) . '">Vote</div>';
	} ) );
	register_block_type( 'acme/contact-form', array( 'render_callback' => function () {
		return '<p>Write to us</p>';
	} ) );
} );
`,
};

// A post type with capabilities of its own, which editors do not have.
const SECRET_TYPE = `<?php
add_action( 'init', function () {
	register_post_type( 'bd_secret', array( 'label' => 'Secrets', 'public' => true, 'show_in_rest' => true, 'supports' => array( 'title', 'editor' ), 'capability_type' => array( 'bd_secret', 'bd_secrets' ), 'map_meta_cap' => true ) );
	$admin = get_role( 'administrator' );
	foreach ( array( 'edit_bd_secrets', 'edit_others_bd_secrets', 'edit_published_bd_secrets', 'edit_private_bd_secrets', 'read_private_bd_secrets', 'publish_bd_secrets', 'delete_bd_secrets' ) as $cap ) {
		$admin->add_cap( $cap );
	}
} );
`;

// Counts the writes of Block Doctor's results index.
const INDEX_COUNTER = `<?php
function bdr_e2e_count_index_write() {
	update_option( 'bdr_e2e_index_writes', (int) get_option( 'bdr_e2e_index_writes', 0 ) + 1, false );
}
add_action( 'add_option_block_doctor_index', 'bdr_e2e_count_index_write' );
add_action( 'update_option_block_doctor_index', 'bdr_e2e_count_index_write' );
add_action( 'delete_option_block_doctor_index', 'bdr_e2e_count_index_write' );
`;

// Every must-use file the tests write, so reset() can remove them.
const MU_FILES = [ 'acme-notice.php', 'acme-shelf.php', 'acme-shelf/block.json', 'acme-shelf/index.js', 'acme-shelf/index.asset.php', 'bdr-index-counter.php', 'bd-secret-type.php', 'bdr-app-passwords.php' ];

/**
 * Writes files into wp-content/mu-plugins.
 *
 * @param {Object<string, string>} files Path inside mu-plugins => contents.
 */
function installMuFiles( files ) {
	const php = Object.entries( files )
		.map( ( [ file, text ] ) => `wp_mkdir_p( dirname( WPMU_PLUGIN_DIR . '/${ file }' ) ); file_put_contents( WPMU_PLUGIN_DIR . '/${ file }', base64_decode( '${ b64( text ) }' ) );` )
		.join( ' ' );
	wpEval( php );
}

/**
 * Writes files into wp-content/plugins.
 *
 * @param {Object<string, string>} files Path inside plugins => contents.
 */
function installPluginFiles( files ) {
	const php = Object.entries( files )
		.map( ( [ file, text ] ) => `wp_mkdir_p( dirname( WP_PLUGIN_DIR . '/${ file }' ) ); file_put_contents( WP_PLUGIN_DIR . '/${ file }', base64_decode( '${ b64( text ) }' ) );` )
		.join( ' ' );
	wpEval( php );
}

/** Installs the Acme Gallery plugin, active, and posts that use its blocks. Returns the post IDs. */
function installAcme() {
	installPluginFiles( ACME );
	wp( 'plugin', 'activate', 'acme-gallery' );
	const gallery = ( extra = '' ) => `<!-- wp:acme/gallery /-->${ extra }`;
	const ids = {};
	ids.galleryA = createPost( 'Gallery page', `<!-- wp:group -->\n<div class="wp-block-group">${ gallery() }\n\n${ gallery() }</div>\n<!-- /wp:group -->`, { post_type: 'page' } );
	ids.galleryB = createPost( 'Photos', gallery() );
	ids.galleryC = createPost( 'Summer photos', MARKUP.paragraph( 'Summer.' ) + '\n\n' + gallery() );
	ids.jsOnly = createPost( 'JS block post', '<!-- wp:acme/js-only /-->' );
	ids.ticker = createPost( 'Ticker post', '<!-- wp:acme/ticker /-->' );
	return ids;
}

/** Removes the Acme Gallery and Acme Events plugins. */
function removeAcme() {
	wpEval( `require_once ABSPATH . 'wp-admin/includes/plugin.php'; foreach ( array( 'acme-gallery', 'acme-events' ) as $slug ) { $dir = WP_PLUGIN_DIR . '/' . $slug; if ( ! is_dir( $dir ) ) { continue; } if ( is_plugin_active( $slug . '/' . $slug . '.php' ) ) { deactivate_plugins( $slug . '/' . $slug . '.php', true ); } $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ); foreach ( $it as $f ) { $f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() ); } rmdir( $dir ); }` );
}

/** Notes that Acme Gallery was switched off with its blocks in use, as turning it off on the Plugins screen does. */
function markAffected() {
	wpEval( "update_option( 'block_doctor_affected', array( 'plugin:acme-gallery/acme-gallery.php' => time() ), false );" );
}

// The block markup the Acme Events posts start from. Spacing and attribute order are deliberately odd: Put the blocks back must return them byte for byte.
const EVENTS_MARKUP = {
	events: '<!-- wp:acme/events {"count":3,   "layout":{"type":"grid"}} /-->',
	voidEvents: '<!-- wp:acme/events /-->',
	greeting: '<!-- wp:acme/greeting /-->',
	poll: '<!-- wp:acme/poll {"id":7} /-->',
	form: '<!-- wp:acme/contact-form /-->',
};

/**
 * Installs the Acme Events plugin, active, and posts with its blocks. Returns the post IDs and the exact content of each.
 *
 * @return {{ids: Object<string, number>, original: Object<string, string>}} IDs and original content by name.
 */
function installEvents() {
	installPluginFiles( EVENTS );
	wp( 'plugin', 'activate', 'acme-events' );
	const para = MARKUP.paragraph;
	const original = {
		page: [ para( 'Intro.' ), EVENTS_MARKUP.events, para( 'Outro.' ) ].join( '\n\n' ),
		nested: `<!-- wp:group -->\n<div class="wp-block-group">${ para( 'Inside.' ) }\n\n${ EVENTS_MARKUP.voidEvents }</div>\n<!-- /wp:group -->`,
		mixed: [ EVENTS_MARKUP.greeting, EVENTS_MARKUP.events, EVENTS_MARKUP.poll ].join( '\n\n' ),
		poll: EVENTS_MARKUP.poll,
		form: EVENTS_MARKUP.form,
		secret: [ para( 'Secret.' ), EVENTS_MARKUP.events ].join( '\n\n' ),
	};
	const ids = {
		page: createPost( 'Gallery page', original.page, { post_type: 'page' } ),
		nested: createPost( 'Nested events', original.nested ),
		mixed: createPost( 'Mixed blocks', original.mixed ),
		poll: createPost( 'Poll only', original.poll ),
		form: createPost( 'Contact', original.form ),
	};
	return { ids, original, secret: () => createPost( 'Secret events', original.secret, { post_type: 'bd_secret' } ) };
}

/** Counts the blocks of every post, now. */
function buildUsage() {
	wp( 'block-doctor', 'usage', '--reindex', '--format=count' );
}

/** Installs the post type with capabilities of its own. */
function installSecretType() {
	installMuFiles( { 'bd-secret-type.php': SECRET_TYPE } );
}

/** Installs the must-use plugin with the JavaScript-only block. */
function installNoticeBlock() {
	installMuFiles( { 'acme-notice.php': MU_PLUGIN } );
}

/** Lets the test site hand out application passwords over plain HTTP. */
function allowAppPasswords() {
	installMuFiles( { 'bdr-app-passwords.php': "<?php add_filter( 'wp_is_application_passwords_available', '__return_true' );" } );
}

/** Forgets the posts noted as written outside the editor, for tests that write a fixture by hand. */
const forgetOutside = () => wpEval( "delete_option( 'block_doctor_outside_queue' );" );

/** Two posts written outside the editor, one with a comment that is never closed. */
function seedOutside() {
	return {
		plain: createPost( 'Written by a script', MARKUP.classic, { outside: true } ),
		unclosed: createPost( 'Cut off halfway', '<!-- wp:paragraph -->\n<p>The rest never arrived', { outside: true } ),
	};
}

/** Installs the block.json block with an editor script, and the PHP-only block. */
function installShelfBlocks() {
	installMuFiles( SHELF );
}

/** Installs the counter of results index writes, and zeroes it. */
function installIndexCounter() {
	installMuFiles( { 'bdr-index-counter.php': INDEX_COUNTER } );
	wpEval( "delete_option( 'bdr_e2e_index_writes' );" );
}

/** How many times the results index was written since installIndexCounter(). */
const indexWrites = () => Number( wpEval( "echo (int) get_option( 'bdr_e2e_index_writes', 0 );" ) );

/** Empties the site and forgets everything Block Doctor stored. */
function reset() {
	removeAcme();
	wp( 'site', 'empty', '--yes' );
	const list = OPTIONS.map( ( name ) => `'${ name }'` ).join( ', ' );
	const files = MU_FILES.map( ( name ) => `'${ name }'` ).join( ', ' );
	wpEval(
		`delete_metadata( 'user', 0, 'block_doctor_steps_dismissed', '', true ); foreach ( array( ${ list }, 'bdr_e2e_index_writes' ) as $o ) { delete_option( $o ); } wp_clear_scheduled_hook( 'block_doctor_server_scan' ); foreach ( array( ${ files } ) as $f ) { if ( file_exists( WPMU_PLUGIN_DIR . '/' . $f ) ) { unlink( WPMU_PLUGIN_DIR . '/' . $f ); } } if ( is_dir( WPMU_PLUGIN_DIR . '/acme-shelf' ) ) { rmdir( WPMU_PLUGIN_DIR . '/acme-shelf' ); }`
	);
}

/**
 * The posts most tests start from. Returns their IDs by name.
 *
 * @return {Object<string, number>} IDs.
 */
function seed() {
	installNoticeBlock();
	const ids = {};
	ids.hours = createPost( 'Opening hours', [ MARKUP.paragraph( 'Come and visit.' ), MARKUP.badHeading, MARKUP.badImage ].join( '\n\n' ) );
	ids.order = createPost( 'Order online', [ MARKUP.paragraph( 'Order ahead and skip the queue.' ), MARKUP.widget ].join( '\n\n' ) );
	ids.classic = createPost( 'About the bakery', MARKUP.classic );
	ids.story = createPost( 'Our story', [ MARKUP.oldHeading, MARKUP.paragraph( 'It started with one oven.' ) ].join( '\n\n' ) );
	ids.nested = createPost( 'Seasonal menu', MARKUP.nested, { post_type: 'page' } );
	ids.notice = createPost( 'Holiday notice', MARKUP.notice );
	ids.badNotice = createPost( 'Old notice', MARKUP.badNotice );
	ids.refs = createPost( 'Footer links', [ '<!-- wp:block {"ref":99999} /-->', '<!-- wp:navigation {"ref":99998} /-->', '<!-- wp:image {"id":99997} -->\n<figure class="wp-block-image"><img src="https://example.com/old.jpg" alt="" class="wp-image-99997"/></figure>\n<!-- /wp:image -->' ].join( '\n\n' ) );
	ids.pattern = createPost( 'Call to action', MARKUP.badHeading, { post_type: 'wp_block' } );
	ids.healthy = createPost( 'Healthy post', MARKUP.paragraph( 'Nothing wrong here.' ) );
	ids.empty = Number(
		wpEval( `kses_remove_filters();
			${ BY_HAND }
			$id = wp_insert_post( wp_slash( array( 'post_title' => 'Emptied post', 'post_status' => 'publish', 'post_content' => base64_decode( '${ b64( MARKUP.paragraph( 'This text was lost.' ) ) }' ) ) ) );
			wp_save_post_revision( $id );
			wp_update_post( array( 'ID' => $id, 'post_content' => '' ) );
			echo $id;` )
	);
	return ids;
}

module.exports = { MARKUP, OPTIONS, EVENTS_MARKUP, installEvents, installAcme, removeAcme, buildUsage, markAffected, installSecretType, createPost, content, issues, option, revisions, installNoticeBlock, installShelfBlocks, installIndexCounter, indexWrites, reset, seed, allowAppPasswords, forgetOutside, seedOutside };
