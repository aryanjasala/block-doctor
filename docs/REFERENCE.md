# Reference

## How a scan works

Whether a block's markup is valid is only known in the block editor's JavaScript: the editor runs the block's `save()` and compares the result with what is stored. So the main scan runs in the browser, on **Tools > Block Doctor**.

The screen loads `wp-blocks`, `wp-block-library`, `wp-format-library` and `wp-block-editor`, adds the server-side block definitions and categories the way the post editor does, and fires `enqueue_block_editor_assets`, so blocks that plugins register there register here too. It also counts as a block editor screen (`should_load_block_editor_scripts_and_styles`) and loads the editor scripts of every block type registered in PHP, so blocks registered from `block.json` with an `editorScript`, such as WooCommerce's Cart and Checkout, register as they do in the post editor. No post is opened.

The scan then asks for posts in ID order, 20 at a time, with their raw content. For each post it finds every block delimiter with the same tokenizer as WordPress's default block parser, parses each block with `wp.blocks.parse()` and walks the inner blocks:

| Kind | Found by | Means |
| --- | --- | --- |
| `invalid` | browser | `isValid` is false. The message says the saved markup no longer matches what the block produces; the first specific validation issue, such as "Expected tag name `h3`, instead saw `h2`.", is kept as the technical `detail` |
| `missing` | browser and server | The block type is not registered (the editor shows it as `core/missing`). A block type the server registry knows is never reported, even when its editor script does not load on the screen |
| `classic` | browser and server | HTML between top-level blocks, or a whole post without blocks |
| `deprecated` | browser | The block is valid only through a deprecation: its saved markup is not what the block saves now, so the next save rewrites it |
| `empty` | server | The post is empty, and one of its five newest revisions had blocks |
| `pattern-ref` | server | A `core/block` points to a synced pattern that is missing or in the trash |
| `navigation-ref` | server | A `core/navigation` points to a menu that is missing or in the trash |
| `missing-media` | server | A `core/image`, `core/cover`, `core/video`, `core/audio`, `core/file` (`id`) or `core/media-text` (`mediaId`) points to a deleted attachment |
| `broken-comment` | browser and server | A block comment that is never closed, crosses another, closes a block that was never opened, or is written so that WordPress does not read it at all (such as `<!--wp:paragraph -->`). `parse_blocks()` hides all of these, so the raw comments are compared with what it accepts. Not fixable here |
| `bad-attributes` | browser and server | The settings in a block comment are not valid JSON, so WordPress drops all of them. Not fixable here |
| `hidden` | server | A block hidden with core's block visibility (6.9). Hidden on every screen means WordPress leaves it out of the page. Hidden on some screen sizes is CSS only: its HTML and text still ship to every visitor. Not counted as broken, and not fixable here |
| `error` | browser and server | The scan hit an error in this post, such as a block type whose attributes make the parser throw, or a server check that threw. The post was not checked, so it is never stored as clean. Not counted as broken |

Each issue has `kind`, `path`, `name`, `message`, `detail` (technical text, or empty), `excerpt` (the block's first words, or empty) and `source`. The screen shows the block's title with its name second, its first words and its position, and groups a post's issues by kind.

Each batch of results goes back to the server, which runs its own checks on the same posts and stores both. The results index is written once per batch, not once per post. The server checks for unregistered blocks also know the block types the browser registered at the last browser scan, so blocks registered only in JavaScript are not reported as missing.

A path counts real blocks from 0, one number per level, like `parse_blocks()`: `[2]` is the third top-level block and `[2, 0]` the first block inside it. Classic content between blocks counts as a block, blank lines do not. The screen shows paths from 1.

The scan's progress is saved after every batch. Pause it, close the tab or reload, and **Resume scan** carries on from the last post ID. Posts the user cannot edit are skipped.

Scanned: every post type with `show_in_rest` and editor support, plus `wp_block`, `wp_template` and `wp_template_part`, in the statuses publish, future, draft, pending and private. Attachments, menu items, global styles and fonts never are. Templates and template parts are scanned when they are saved in the database; the theme's own files are not.

## How a fix works

1. **Preview.** The browser loads the selected posts and works out the repaired content, then shows a diff per post. Nothing is saved yet.
2. **Repair.** Only the chosen kinds are touched, and only the blocks with issues change; every other byte of the post stays as it was.
   - `invalid`: rebuilt with `createBlock( name, attributes, innerBlocks )`, exactly like Attempt Block Recovery, then saved again. Or, per block type, turned into a Custom HTML block with the markup kept as it is (`block_doctor_fix_strategy`, and a choice in the preview).
   - `missing`: kept (default), or turned into a Custom HTML block with the original markup. A block with no saved HTML, such as every dynamic block (`<!-- wp:acme/latest /-->`), is never converted: the Custom HTML block would be empty and the block gone. It stays as it is, and the preview says why. The same goes for an invalid block repaired as Custom HTML.
   - `classic`: converted with `wp.blocks.rawHandler()`, like Convert to blocks. Only when you tick it.
   - `deprecated`: saved again with the block's current markup.
3. **Save.** Each post is saved with `wp_update_post()` through `POST /block-doctor/v1/fix`. Before that, a revision with the exact current content is made if there is none, so the content before the fix is always in a revision. The save is refused when the post changed since the preview (the content hash differs), someone has it open in the editor, or the new content has more empty Custom HTML blocks than the old one. When every save of a run is refused, for example during a site freeze, the preview stays open with the error, and nothing is listed as a batch.
4. **Batch.** A run of fixes is one batch with a number. **Undo batch** restores each post's revision from before the fix, newest first, and skips posts edited since, listing them. For post types without revisions, the content before the fix is kept with the batch instead.

## Posts written outside the editor

Core only validates blocks in the browser, when someone opens a post. Content written by a script is the content nobody opens, so Block Doctor notes it as it is saved.

| Source | A write is this when |
| --- | --- |
| `import` | `WP_IMPORTING` is set |
| `cli` | WP-CLI |
| `xmlrpc` | XML-RPC |
| `cron` | WP-Cron |
| `app-password` | A REST request signed in with an application password |
| `rest` | A REST request without both the login cookie and a valid REST nonce |

The block editor and the Site Editor also save through REST, with the cookie and the nonce, so they do not count. Neither do quick edit, bulk edit or anything else in wp-admin. Saves that leave the content unchanged, autosaves, revisions and trashed posts are skipped. Block Doctor's own fixes, undos and conversions never count.

The save itself notes only the post ID, an md5 of the content, the source and the user. Everything noted in one request is stored once, when the request ends, so an import of 20,000 posts writes the list once. A WP-Cron event a minute later runs the server checks. Block validity needs the browser: the next time someone who can edit those posts opens Tools > Block Doctor, the screen checks them first, 10 at a time. Nothing in this changes a post.

Until the browser has looked, a block that PHP does not know is not reported, because a plugin can register blocks in JavaScript only.

A card on the screen says how many posts were written outside the editor and how many have a problem, and the report has a view of those. A problem is any broken kind, or plain HTML with no blocks. Plain HTML does not count on a post type that does not use the block editor, as on a Classic Editor site. A deleted attachment alone does not count either: patterns ship with image IDs that never existed on your site, and the block still shows its file. The report still lists it under Deleted media.

A post leaves the list when a person saves it in the editor or wp-admin, when it is trashed, or after 30 days. The list holds 1,000 posts. The oldest are dropped first, and the card says how many.

## Block usage

The **Block usage** tab on Tools > Block Doctor lists every block type the site uses or registers: its provider, how many posts use it, how many times in all, and when a post using it last changed.

### The index

The counts come from an index kept on the server. Each post has one post meta row, `_block_doctor_usage`, holding a small JSON map of block name to how many times the post uses it (blocks inside other blocks count too). A site with 100,000 posts holds 100,000 rows, however many block types it uses. Totals are counted by reading those rows in batches of 2,000 (`block_doctor_usage_read_size`) and are kept for an hour (`block_doctor_usage_cache_time`), or until a post is saved or deleted. Sites that ran an older version rebuild the index once, and the old one-row-per-block-type rows are removed as each post is indexed again.

- It covers what the scans cover: the post types and statuses from `block_doctor_post_types` and `block_doctor_post_statuses`, so synced patterns, templates and template parts saved in the database too.
- It builds itself in the background with WP-Cron the first time someone who may use Block Doctor opens the Dashboard, Plugins, Themes or Block Doctor screen (`block_doctor_usage_auto_index`), in batches in ID order. **Count now** on the tab, and `wp block-doctor usage --reindex` build it too. A build can stop and carry on from its last post ID.
- After that, saving a post updates its rows, and trashing or deleting one removes them. Revisions and autosaves are skipped.
- A block used only inside a synced pattern counts for the pattern, not for each post that shows the pattern.

### Who provides a block

Block Doctor traces a block type through facts, never a guess:

- A block registered in PHP: through its editor script, view script and stylesheets (their URLs sit inside a plugin or theme folder), then through the file of its render callback.
- A block registered only in JavaScript: through the script that registered it. The browser scan notes each script's URL as blocks register, so run **Scan site** once to learn it. A block registered in a callback that runs later has no script to name, and stays unknown.
- `core/` blocks are WordPress. Anything else stays **Unknown**.

What is found is remembered (`block_doctor_providers`), so a block keeps its plugin after that plugin is switched off. That is how a block shows as "Unregistered, provided by Acme Gallery" once Acme Gallery is off.

### Before you switch a plugin off

On the Plugins screen, Deactivate and Delete for a plugin whose blocks posts use show a step in place first: how many block types and posts, the most affected posts, a link to the full list, and **Deactivate anyway** or **Cancel**. Nothing is blocked: if the check fails, Continue still works. The index must be built first.

- **Bulk deactivate and theme switches** cannot show a step. They leave a notice on the Plugins, Themes and Block Doctor screens instead: "Acme Gallery is off, and its 3 block types are still used in 212 posts", with links to the posts and to the fixes (keep as Custom HTML, convert). **Dismiss** removes it, and so does turning the plugin back on or fixing the posts.
- **WP-CLI** deactivation is never held back. `wp plugin deactivate` prints one warning line, which `block_doctor_cli_deactivation_warning` turns off.
- **Site Health** has a test, "Blocks of plugins and themes that are off", that lists the posts still using blocks nothing registers any more.

### Keep what the blocks show

A dynamic block (`<!-- wp:acme/events /-->`) has no saved HTML: the plugin's code draws it each time the page loads. Once the plugin is off it shows nothing, and the fixes above cannot convert it, because there is nothing to keep. The step on the Plugins screen says how many of the plugin's block types in use are dynamic, and, while the plugin is on, offers a third button: **Keep what they show, then deactivate** (or **then delete**).

1. Every post that uses one of the plugin's dynamic blocks is visited, 20 at a time. Each block is rendered with `render_block()` in its own post's context, as a visitor, and saved as a Custom HTML block.
2. The save goes through the same fixer as every other fix: a revision with the exact content first, then one batch (kind `keep`) that **Undo batch** undoes.
3. A block whose output depends on the visitor is **refused** and left as it is. Each one is listed in the step with the post and the reason. A block is refused when its name has a part such as form, cart, checkout, login, account, order, payment, subscribe or comment (`block_doctor_keep_denylist`), when it renders differently for a visitor and a logged-in user, when two renders in a row differ, when the output has a form, a security token or an Interactivity API directive, when it is empty, or when `block_doctor_keep_refuse` says so. On sites where the person may not post unfiltered HTML, a block whose output core's filter would cut is refused too.
4. A post the person cannot edit is never read or changed, and never named: the step only counts how many were left alone.
5. When nothing was refused, the plugin is switched off straight away. Otherwise the step lists what stays dynamic and waits for the person to choose.

Every block that was replaced is kept word for word in the post's `_block_doctor_kept` meta. While the plugin is on, a notice on the Plugins screen and a Site Health test offer **Put the blocks back**: the Custom HTML blocks Block Doctor made are replaced with the exact original block markup, a revision first, in the post as it is now, so edits made since stay. A Custom HTML block that was removed has nothing to put back. Undo batch also works, until the post is edited.

Kept blocks are frozen: they show what they showed then and no longer follow the plugin. Blocks inside a synced pattern are rendered in the pattern's own context. The step is not offered on the network Plugins screen, because content is per site.

### Preview a plugin removal

The step on the Plugins screen says how many posts use a plugin's blocks. **Preview without it** shows what they would look like, and lists each post as same, changes or loses text, with its text before and after. For the posts that use the blocks most, Block Doctor renders the blocks twice in the post's own context: as they are, and with the plugin's or theme's block types unregistered for the length of the render, which is what switching it off does to the front end. Dynamic blocks show nothing without the plugin; static blocks keep their saved HTML.

Each post is `same`, `changed` (other markup or text) or `lost` (text that was there is gone). Only posts the person may edit (`edit_post`) are rendered, and only a sample, the most used first (`block_doctor_preview_posts`, default 10), so a big site stays fast. Nothing is saved, and every block type is registered again afterwards. The text shown is plain text, cut to 200 characters. Blocks render as the person running the preview, not as a visitor. Run `wp block-doctor preview <plugin> --user=<admin>` or call `GET /preview?provider=`.

### Convert one block type to another

Replace the block of an old plugin with another block across the site. A rule is a small JSON object:

```json
{ "from": "acme/list", "to": "core/latest-posts", "rename": { "count": "postsToShow" }, "set": { "displayPostDate": true }, "drop": [ "legacy" ] }
```

- `from` and `to` are block names. `rename` maps an old attribute name to a new one, `set` gives an attribute a value, `drop` removes attributes. Inner blocks stay where they are.
- The server cannot work out the saved HTML of a block that is not dynamic, so the target must be a registered dynamic block, such as `core/latest-posts`, `core/query` or a plugin's server-rendered block. When only the namespace changes and the saved markup is the same, add `"keep_html": true` and the markup is kept as it is.
- The posts come from the block usage index, so build it first. Only posts the person may edit (`edit_post`) are listed and saved, and the person needs `manage_options` (`block_doctor_convert_capability`).
- Every post is saved through the fixer: a revision first, refused when the post changed or someone has it open, and the whole run is one batch that **Undo batch** undoes. A post whose markup would be rewritten in other places by parsing and saving it again is left alone and listed.
- A preview lists the posts and blocks that would change, with the content before and after for the first few (`block_doctor_convert_preview_posts`). Nothing is saved until you apply.
- The **Convert blocks** tab on Tools > Block Doctor does the same with a form: the two block names, rename and set as one `name = value` per line, remove as a comma list, and a box to keep the saved HTML. **Preview the change** shows each post with a diff, **Convert the blocks** asks once more and runs in steps, and the notice that follows has **Undo batch**. The tab only shows for people who pass `block_doctor_convert_capability`.

### Who sees what

The tab and its CSV only count and list post types the person may edit other people's posts in (the post type's own `edit_others_posts` capability), and each listed post also needs `edit_post`. An editor never sees titles, counts or edit links for a post type with capabilities of its own. The scan report, its CSV and the `list-issues` ability only list posts the person may edit, as the fixes always did. The server scan started from the screen checks and stores only posts the person may edit (a scan carried on by WP-Cron keeps the starter's rights), and the counts in the summary cover those posts too. WP-CLI has no user, so it checks every post.

## Hooks

| Hook | Type | Use |
| --- | --- | --- |
| `block_doctor_capability` | filter | `( string $capability )`. Who may scan and fix, on the screen, the REST routes, the abilities and the dashboard widget. Default `edit_others_posts`. Every fix and undo also checks `edit_post` for the post |
| `block_doctor_post_types` | filter | `( string[] $types )`. Post types to scan. Types that do not exist, and attachments, menu items, global styles and fonts, are dropped |
| `block_doctor_post_statuses` | filter | `( string[] $statuses )`. Statuses to scan. Default publish, future, draft, pending, private. Unregistered statuses are dropped |
| `block_doctor_batch_size` | filter | `( int $size )`. Posts per scan request, server batch and undo request. Default 20, from 1 to 100 |
| `block_doctor_server_checks` | filter | `( array $checks )`. Name => callable that gets `( WP_Post $post, array $blocks )` and returns issues (`kind`, `path`, `name`, `message`). Add your own or remove one |
| `block_doctor_issue_kinds` | filter | `( array $kinds )`. Kinds the report knows: `label`, `description`, `fix`, `broken`. Remove one to stop reporting it; a custom check needs its kind here. Only the four built-in browser kinds can be fixed |
| `block_doctor_fix_strategy` | filter | `( string $strategy, string $block_name )`. `recover` or `html`, the default repair for invalid blocks of one type. `$block_name` is '' for the default of blocks the server does not know |
| `block_doctor_undo_days` | filter | `( int $days )`. How long a batch can be undone. Default 30, from 1 to 365 |
| `block_doctor_cron_time_limit` | filter | `( int $seconds )`. How long one WP-Cron run of the background server scan keeps going. Default 20, from 5 to 120 |
| `block_doctor_date_format` | filter | `( string $format )`. PHP date format for dates on the screen and in messages. Default the site's date format and time format from Settings > General, in the site's time zone. Anything but a non-empty string falls back to the default |
| `block_doctor_outside_source` | filter | `( string $source, int $post_id )`. Where a write came from: `rest`, `app-password`, `cli`, `cron`, `import`, `xmlrpc`, or '' for a person. Return '' to skip a write, or a name of your own to queue one Block Doctor would not |
| `block_doctor_outside_queue_limit` | filter | `( int $posts )`. How many posts written outside the editor are remembered. Default 1000, from 1 to 5000 |
| `block_doctor_outside_keep_days` | filter | `( int $days )`. How long they are remembered. Default 30, from 1 to 365 |
| `block_doctor_usage_auto_index` | filter | `( bool $auto )`. Whether the block usage index builds itself with WP-Cron the first time it is needed. Default true |
| `block_doctor_usage_read_size` | filter | `( int $size )`. Usage index rows read per query while block usage is totalled. Default 2000, from 100 to 10000 |
| `block_doctor_usage_cache_time` | filter | `( int $seconds )`. How long block usage totals are kept before they are counted again. Any change to the index drops them sooner. Default one hour, from 60 seconds to one day |
| `block_doctor_usage_per_page` | filter | `( int $per_page )`. Block types or posts per page on the Block usage tab. Default 20, from 1 to 100 |
| `block_doctor_usage_positions` | filter | `( int $limit )`. Positions of one block type listed for each post. Default 10, from 1 to 100 |
| `block_doctor_block_provider` | filter | `( array $provider, string $name )`. The plugin or theme a block type is attributed to: `type` (core, plugin, mu-plugin, theme or unknown), `slug`, `name` and `basename` (plugin file, empty for themes) |
| `block_doctor_update_check` | filter | `( bool $enabled )`. Whether an update of a plugin or theme that provides blocks starts a check of the posts that use them. Default `true` |
| `block_doctor_update_check_limit` | filter | `( int $limit )`. Most posts checked for each updated plugin or theme, most used first. Default 500, from 1 to 5000 |
| `block_doctor_update_notice` | filter | `( string $text, array $entry, string $key )`. The sentence in the notice after an update left posts with a broken block |
| `block_doctor_deactivation_top_posts` | filter | `( int $limit )`. Most affected posts named in the warning before Deactivate or Delete. Default 5, from 1 to 20 |
| `block_doctor_deactivation_message` | filter | `( string $message, array $warning )`. The sentence in the warning, default "Its 3 block types are used in 212 posts." |
| `block_doctor_deactivation_warning` | filter | `( array $warning, string $key )`. The whole warning for one plugin or theme (`key` such as `plugin:acme/acme.php`): `name`, `blocks`, `block_count`, `posts`, `top`, `url`, `message`. Return an empty array to show none |
| `block_doctor_orphans_notice` | filter | `( string $text, array $group, string $key )`. The sentence in the notice after a plugin or theme with blocks in use was switched off |
| `block_doctor_cli_deactivation_warning` | filter | `( bool $warn )`. Whether `wp plugin deactivate` prints a warning line when the plugin's blocks are in use. Default true. It never blocks |
| `block_doctor_clear_capability` | filter | `( string $capability )`. Who may clear every stored result (Clear results, `DELETE /results`). Default `manage_options` |
| `block_doctor_preview_posts` | filter | `( int $posts )`. Posts a removal preview renders twice. The posts that use the plugin's blocks most come first. Default 10, from 1 to 100 |
| `block_doctor_convert_capability` | filter | `( string $capability )`. Who may convert a block type to another across the posts they can edit (`POST /convert`, `wp block-doctor convert`). Every post also needs `edit_post`. Default `manage_options` |
| `block_doctor_convert_preview_posts` | filter | `( int $posts )`. Posts a conversion preview lists with the content before and after. Default 20, from 1 to 200 |
| `block_doctor_convert_rule` | filter | `( array $rule )`. A checked conversion rule before it is used: `from`, `to`, `rename`, `set`, `drop`, `keep_html` |
| `block_doctor_keep_capability` | filter | `( string $capability )`. Who may keep a plugin's dynamic blocks as HTML and put them back (`POST /keep`, `POST /keep/put-back`, the Put the blocks back button). Every post also needs `edit_post`. Default `activate_plugins` |
| `block_doctor_keep_denylist` | filter | `( string[] $parts )`. Lower case parts of a block name (split at `/`, `-` and `_`) that always refuse a block when keeping what it shows, such as `form` or `cart` |
| `block_doctor_keep_refuse` | filter | `( string $reason, string $name, string $html, WP_Post $post )`. Why a dynamic block may not be kept as HTML, '' when it passed. Return a reason to refuse it, or '' to allow it |
| `block_doctor_kept_notice` | filter | `( string $text, array $run, string $key )`. The sentence in the notice that offers Put the blocks back |
| `block_doctor_keep_started` | action | `( string $key, array $run )`. A keep run started for a plugin |
| `block_doctor_keep_finished` | action | `( string $key, array $run )`. A keep run went through every post |
| `block_doctor_blocks_kept` | action | `( int $post_id, int $batch_id, string[] $names )`. The dynamic blocks of a post were saved as Custom HTML |
| `block_doctor_blocks_put_back` | action | `( int $post_id, int $batch_id, string $key )`. A post got its original blocks back |
| `block_doctor_scan_started` | action | `( string $source, array $state )`. A scan started. `$source` is `browser` or `server` |
| `block_doctor_outside_queued` | action | `( int $post_id, string $source, int $user_id )`. A post written outside the editor was added to the list, at the end of the request |
| `block_doctor_outside_checked` | action | `( int $post_id, array $issues )`. The server checks looked at such a post. `$issues` is empty when nothing was found |
| `block_doctor_post_browser_checked` | action | `( int $post_id, array $issues )`. The browser checked a post's blocks and the result was stored |
| `block_doctor_scan_finished` | action | `( string $source, array $state )`. A scan reached the last post. `$state` has `done`, `total` and `found` (posts with issues) |
| `block_doctor_issues_found` | action | `( int $post_id, array $issues )`. A post has issues after a scan or a fix. `$issues` is every issue stored for it |
| `block_doctor_post_fixed` | action | `( int $post_id, int $batch_id, int $revision_id, string[] $kinds )`. A fixed post was saved. `$revision_id` holds the content before the fix, 0 when the post type keeps no revisions |
| `block_doctor_batch_undone` | action | `( int $batch_id, int[] $restored, array $skipped )`. Undo batch handled every post. `$skipped` is post ID => `edited`, `deleted`, `forbidden`, `nothing` or `revision` |
| `block_doctor_usage_index_started` | action | `( array $state )`. The block usage index started building |
| `block_doctor_usage_index_finished` | action | `( array $state )`. The index covered every post |
| `block_doctor_post_indexed` | action | `( int $post_id, array $counts )`. A post's block usage was written. `$counts` is block name => uses, empty when the post is not scanned or has no blocks |
| `block_doctor_removal_previewed` | action | `( string $key, array $result )`. The sample posts of a plugin or theme were rendered with and without its blocks. `$result` has `blocks`, `total`, `sampled`, `broken` and `posts` |
| `block_doctor_blocks_converted` | action | `( int $post_id, int $batch, array $rule, int $count )`. The blocks of a post were converted and saved. `$batch` is the batch Undo batch undoes |
| `block_doctor_blocks_orphaned` | action | `( string $source, string $key, array $warning )`. A plugin or theme was switched off while posts use its blocks. `$source` is `plugin` or `theme` |
| `block_doctor_update_checked` | action | `( string $key, array $entry )`. The posts that use an updated plugin's or theme's blocks were checked. `$entry` has `name`, `from`, `to`, `blocks`, `total`, `checked` and `broken` (IDs of posts with a block that broke) |

```php
// Only administrators may scan and fix.
add_filter( 'block_doctor_capability', fn() => 'manage_options' );

// A slider plugin whose old markup cannot be recovered: keep it as Custom HTML.
add_filter( 'block_doctor_fix_strategy', function ( $strategy, $block ) {
	return 'acme/slider' === $block ? 'html' : $strategy;
}, 10, 2 );

// Report shortcodes left in block content, as a kind of its own.
add_filter( 'block_doctor_issue_kinds', function ( $kinds ) {
	$kinds['shortcode'] = array( 'label' => 'Shortcode', 'description' => 'A shortcode in a paragraph.', 'broken' => false );
	return $kinds;
} );
add_filter( 'block_doctor_server_checks', function ( $checks ) {
	$checks['shortcode'] = function ( WP_Post $post, array $blocks ) {
		$issues = array();
		AryanX\Axle\BlockDoctor\Checks::walk( $blocks, function ( $block, $path ) use ( &$issues ) {
			if ( 'core/paragraph' === $block['blockName'] && preg_match( '/\[[a-z_]+/', $block['innerHTML'] ) ) {
				$issues[] = array( 'kind' => 'shortcode', 'path' => $path, 'name' => 'core/paragraph', 'message' => 'Shortcode in a paragraph.' );
			}
			return true;
		} );
		return $issues;
	};
	return $checks;
} );

// Tell the team when a scan finds broken blocks.
add_action( 'block_doctor_scan_finished', function ( $source, $state ) {
	if ( $state['found'] ) {
		my_slack_alert( sprintf( 'Block Doctor: %d posts with issues.', $state['found'] ) );
	}
}, 10, 2 );
```

### JavaScript hooks

The screen reads these through `wp.hooks` when it uses them, so any script on the screen can add them, for example one enqueued on `enqueue_block_editor_assets`.

| Hook | Type | Use |
| --- | --- | --- |
| `blockDoctor.batchSize` | filter | `( size )`. Posts per scan request. Default from `block_doctor_batch_size`, clamped to 1 to 100 |
| `blockDoctor.shouldScanPost` | filter | `( true, post )`. Return false to skip a post; its stored results stay. `post` has `id`, `type`, `status`, `title`, `hash`, `content` |
| `blockDoctor.fixBlock` | filter | `( result, block, context )`. Change one repair. Return a block, an array of blocks, block markup, or null to leave the block alone. `context` has `kind`, `strategy`, `source` (original markup), `path`, `post` and `reason`: `empty` when the block has no saved HTML to convert, so `result` is null |
| `blockDoctor.issueFound` | action | `( issue, post )`. Every issue the browser scan finds |
| `blockDoctor.postFixed` | action | `( post, result, batchId )`. After each fixed post is saved. `result` has `post_id`, `changed`, `revision`, `issues` |
| `blockDoctor.usageRows` | filter | `( rows )`. The rows of the Block usage tab after they load: `name`, `title`, `provider`, `registered`, `posts`, `uses`, `last` |
| `blockDoctor.usageOpened` | action | `( block, provider )`. Someone opened the posts that use a block type (`block`), or the blocks of one plugin or theme (`provider`, a key such as `plugin:acme/acme.php`) |
| `blockDoctor.deactivationContinue` | action | `( plugin, action )`. On the Plugins screen: someone chose Deactivate anyway or Delete anyway. `action` is `deactivate` or `delete` |

```js
// A custom repair: rebuild acme/notice blocks from their text only.
wp.hooks.addFilter( 'blockDoctor.fixBlock', 'my-plugin', ( result, block, context ) => {
	if ( block && block.name === 'acme/notice' && context.kind === 'invalid' ) {
		return wp.blocks.createBlock( 'acme/notice', { text: block.attributes.text } );
	}
	return result;
} );

// Leave drafts out of the browser scan.
wp.hooks.addFilter( 'blockDoctor.shouldScanPost', 'my-plugin', ( scan, post ) => scan && post.status !== 'draft' );
```

## Abilities

On WordPress 6.9 and later, Block Doctor registers [abilities](https://developer.wordpress.org/apis/abilities/), which AI agents find and run through the [MCP adapter](https://github.com/WordPress/mcp-adapter) and anything else through the REST API under `/wp-abilities/v1/`. Each one is marked public, which the MCP adapter needs before it lists an ability. All of them need the Block Doctor capability.

Abilities only read. Scans, fixes, keeping blocks and Undo batch change posts, so they are on Tools > Block Doctor, the REST routes and WP-CLI, not here. Invalid markup can only be found in the browser, so the abilities cover the stored results and block usage.

| Ability | Does |
| --- | --- |
| `block-doctor/get-scan-summary` | Read-only. Issue and post counts per kind, posts with broken blocks, and the state of the last browser and server scans |
| `block-doctor/list-issues` | Read-only. Posts with issues that the user may edit, with filters `kind`, `post_type`, `post_id`, `page`, `per_page` (up to 100). Each post has `status_label`, its issues (with `detail` and `excerpt`) and `stale` when it changed since the scan |
| `block-doctor/get-block-usage` | Read-only. Block types with their provider, posts, uses and last use, filtered by `filter` (core, plugin, theme, unregistered, unused), `search` or `provider`. With `block`, or `provider`, the posts that use it, with the position of the block in each. Only post types and posts the user may edit. `ready` is false while the index is still building |

## WP-CLI

```sh
wp block-doctor scan [--post_type=<type>] [--format=table|csv|json|yaml|count]
wp block-doctor report [--kind=<kind>] [--post_type=<type>] [--format=...]
wp block-doctor usage [--block=<name>] [--provider=<key>] [--filter=<filter>] [--search=<text>] [--reindex] [--format=...]
wp block-doctor outside <list|check> [--format=...]
wp block-doctor batches [--format=...]
wp block-doctor undo-batch <id>
wp block-doctor keep <plugin> [--dry-run]
wp block-doctor put-back <plugin>
wp block-doctor preview <plugin> [--format=<format>]
wp block-doctor convert <rule> [--apply]
wp block-doctor updates [--check] [--format=...]
wp block-doctor clear [--yes]
```

`keep` saves what the dynamic blocks of an active plugin show as Custom HTML, a revision first and one batch, and lists the blocks it refused; `--dry-run` only counts. `put-back` restores the original markup. Both need `--user` so each post is checked against what that user may edit. `updates` lists the plugin and theme updates that left posts with a broken block; `--check` looks at the versions now instead of waiting for the daily check. `scan` runs the server-side checks on every post and lists what they found. It cannot see invalid markup: that needs the browser scan on Tools > Block Doctor. `report` lists everything stored, from both scans. `usage` lists every block type with its provider, posts and uses, or with `--block` or `--provider` the posts that use it, with the position of the block in each. It builds the block usage index first when it was never built, and `--reindex` counts every post again. `--filter` takes core, plugin, theme, unregistered (used, not registered) or unused (registered, not used). `clear` deletes the stored results and scan progress; batches stay, so they can still be undone.

`outside list` shows the posts written outside the editor, and whether the browser check is still open. `outside check` runs the server checks on them now, lists the ones with a problem and exits with code 1 when there is one.

`convert` takes the rule as JSON and only previews unless you add `--apply`. It needs `--user`, like `keep`, and prints each post it left alone.

`preview` renders a sample of the posts with and without the plugin's blocks and lists each post's result. It needs `--user`, like `keep`, and saves nothing.

## REST API

The screen uses these routes under `/block-doctor/v1/`, all behind the Block Doctor capability:

| Route | Does |
| --- | --- |
| `GET /posts?after=&per_page=` or `?include[]=` | Posts to scan, with raw content and an md5 `hash` |
| `GET /scan`, `POST /scan` (`action`: start, pause, resume, `sources` with the scripts that registered each block) | Summary and the browser scan's state |
| `POST /results`, `DELETE /results` | Store one batch of browser results, or clear everything (administrators only, `block_doctor_clear_capability`) |
| `POST /server-scan` | Run the next server batch, starting a scan when none is running |
| `GET /issues?kind=&post_type=&page=&per_page=` | Report rows, or `ids_only=1` for every matching post ID. Only posts the user may edit |
| `GET /batches`, `POST /batches` | List batches, or start one |
| `GET /keep?provider=`, `POST /keep` (`provider`, `restart`) | The dynamic blocks of a plugin and the last keep run, or the next chunk of a run. Call again while `status` is `running` |
| `POST /keep/put-back` (`provider`) | Put the original blocks back in the next posts. Call again while `remaining` is above 0 |
| `GET /preview?provider=` | The sample posts of a plugin or theme rendered with and without its blocks, each `same`, `changed` or `lost` |
| `POST /convert` (`rule`, `apply`, `batch`, `after`) | Previews a block conversion, or with `apply` converts the next posts. Call again with the returned `batch` and `cursor` as `after` while `done` is false. Needs `manage_options` |
| `GET /outside` | The card for posts written outside the editor |
| `POST /outside/results` (`blocks`, `results`) | Store the browser check of queued posts, without touching the scan's progress |
| `POST /fix` | Save one fixed post: `post_id`, `batch`, `content`, `hash`, `issues` |
| `POST /batches/<id>/undo` | Undo the next posts of a batch |
| `GET /usage?search=&filter=&provider=&page=&per_page=` | Block types for the Block usage tab, with `ready`, `state`, `providers` and `stats` |
| `GET /usage/posts?block=` or `?provider=&page=&per_page=` | Posts that use one block type, or any block of one plugin or theme, with `positions` for one block type |
| `POST /usage/index` (`restart`) | Index the next batch of posts, starting a build when none is running |
| `GET /usage/warning?provider=` | What switching off one plugin or theme does to the blocks in use |
| `POST /steps` (`dismissed`) | Hide or show the Get started card for the current user |

## PHP API

```php
$plugin = AryanX\Axle\BlockDoctor\Plugin::instance();

$plugin->scanner()->scan_post( get_post( 42 ) ); // run the server checks on one post and store them
$plugin->scanner()->start_server( 'page', true ); // a server scan of every page, in the background
$plugin->issues()->get( 42 );                     // [ 'hash' => ..., 'time' => ..., 'issues' => [ ... ] ]
$plugin->issues()->counts();                      // [ 'invalid' => [ 'issues' => 5, 'posts' => 4 ], ... ]
$plugin->report()->summary();                     // counts and the state of both scans
$plugin->usage()->blocks( array( 'filter' => 'unregistered' ) ); // block types with posts, uses and provider
$plugin->usage()->posts_using( array( 'acme/gallery' ) );        // posts that use a block type
$plugin->providers()->for_block( 'acme/gallery' );               // the plugin or theme behind it
$plugin->fixer()->undo( 3 );                      // undo batch 3
$plugin->outside()->summary();                    // posts written outside the editor
```

## Data

| Where | Contents |
| --- | --- |
| `_block_doctor_issues` post meta | The post's issues and the md5 of the content they were found in |
| `_block_doctor_undo` post meta | Per batch: the revision before the fix, the content hash after it, the issues before it, and the old content when the post type keeps no revisions |
| `block_doctor_index` option | Which posts have issues of which kind, for counts and the report. Written once per batch of posts, and once per request when posts are deleted |
| `block_doctor_scan`, `block_doctor_server_scan` options | Progress of the last browser and server scan |
| `block_doctor_batches` option | Fix batches inside the undo window |
| `_block_doctor_kept` post meta | Marker => the original markup of each dynamic block kept as Custom HTML in this post, until it is put back |
| `block_doctor_keep` option | Per plugin: progress of the keep run, what was kept, the refused blocks, and the batches to put back |
| `block_doctor_js_blocks` option | Block types the browser registered at the last browser scan |
| `_block_doctor_usage` post meta | A JSON map of block name to how many times the post uses it. One row per post, in the block usage index |
| `block_doctor_usage_totals` option | Block usage totals, kept for an hour or until the index changes |
| `block_doctor_usage_format` option | Which format the index is in, so an index from an older version is rebuilt once |
| `block_doctor_usage_scan` option | Progress of the last block usage index build |
| `block_doctor_providers` option | Plugin or theme found for each registered block type, remembered so it is still known after the plugin is off |
| `block_doctor_js_sources` option | Plugin or theme of blocks registered only in JavaScript, from the browser scan |
| `block_doctor_affected` option | Plugins and themes switched off while their blocks were in use, until the notice is dismissed |
| `block_doctor_outside_queue` option | Posts written outside the editor: post ID, content hash, source, user ID and time. At most 1,000, for 30 days. The user ID is in the personal data exporter and eraser |
| `block_doctor_steps_dismissed` user meta | The person hid the Get started card |

None of it is autoloaded. The `block_doctor_outside_check` event runs a minute after a write from outside the editor. The `block_doctor_server_scan` and `block_doctor_usage_index` cron events only run during a background build. Uninstalling removes all of the above on every site of a network. On multisite each site has its own index. Fixed posts stay fixed, and their revisions stay.

## Limits

- A block type registered in PHP is never reported as unregistered. When its editor script still does not load on the screen, its own markup is not validated; the blocks inside it are.
- A block that registers only in JavaScript inside the post editor screen itself, not on `enqueue_block_editor_assets`, shows up as unregistered. Most plugins use that hook or `block.json`.
- Recovery rebuilds a block from the attributes the editor can read from its markup, like Attempt Block Recovery. When the markup is too far off, content can be lost: check the diff, or pick Custom HTML for that block type.
- Templates and template parts that only exist as theme files are not scanned. Fixing one would create a customized copy in the database.
- Markup with unbalanced block comments is reported, and otherwise read the way WordPress's parser reads it.
- A script that signs in with the login cookie and sends the REST nonce looks like the editor. So does a plugin that saves posts from a front-end form: add it with `block_doctor_outside_source` if you want those checked.
- Block usage counts blocks in post content. Blocks that only come from a template file in a theme, or from PHP, are not in any post and are not counted.
- A block registered in JavaScript inside a callback that runs after the script loads cannot be traced to its plugin. It shows as Unknown until a filter (`block_doctor_block_provider`) says otherwise.
- The warning before Deactivate works from the Plugins screen. Plugins removed through the REST API, an updater or the file system, and network-wide deactivation on multisite, get the notice and the Site Health test, not the step.
