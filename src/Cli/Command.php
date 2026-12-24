<?php
/**
 * `wp block-doctor` commands.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Cli;

use AryanX\Axle\BlockDoctor\Batches;
use AryanX\Axle\BlockDoctor\Config;
use AryanX\Axle\BlockDoctor\Converter;
use AryanX\Axle\BlockDoctor\Fixer;
use AryanX\Axle\BlockDoctor\Issues;
use AryanX\Axle\BlockDoctor\Keeper;
use AryanX\Axle\BlockDoctor\Outside;
use AryanX\Axle\BlockDoctor\Plugin;
use AryanX\Axle\BlockDoctor\Preview;
use AryanX\Axle\BlockDoctor\Providers;
use AryanX\Axle\BlockDoctor\Report;
use AryanX\Axle\BlockDoctor\Scanner;
use AryanX\Axle\BlockDoctor\Updates;
use AryanX\Axle\BlockDoctor\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the server-side scan, lists stored issues and undoes fix batches.
 *
 * Invalid block markup can only be found and fixed in the browser, on
 * Tools > Block Doctor: block validation exists only in the block editor's
 * JavaScript. These commands cover everything PHP can do on its own.
 */
final class Command {

	/**
	 * Defaults and limits.
	 *
	 * @var Config
	 */
	private Config $config;

	/**
	 * Stored results.
	 *
	 * @var Issues
	 */
	private Issues $issues;

	/**
	 * Scans.
	 *
	 * @var Scanner
	 */
	private Scanner $scanner;

	/**
	 * Fix batches.
	 *
	 * @var Batches
	 */
	private Batches $batches;

	/**
	 * Undo.
	 *
	 * @var Fixer
	 */
	private Fixer $fixer;

	/**
	 * The report.
	 *
	 * @var Report
	 */
	private Report $report;

	/**
	 * The block usage index.
	 *
	 * @var Usage
	 */
	private Usage $usage;

	/**
	 * Where each block type comes from.
	 *
	 * @var Providers
	 */
	private Providers $providers;

	/**
	 * Keeps what a plugin's dynamic blocks show.
	 *
	 * @var Keeper|null
	 */
	private ?Keeper $keeper;

	/**
	 * Previews a plugin removal.
	 *
	 * @var Preview|null
	 */
	private ?Preview $preview;

	/**
	 * Converts one block type to another.
	 *
	 * @var Converter|null
	 */
	private ?Converter $converter;

	/**
	 * Checks the posts after a plugin or theme with blocks was updated.
	 *
	 * @var Updates|null
	 */
	private ?Updates $updates;

	/**
	 * Posts written outside the editor.
	 *
	 * @var Outside|null
	 */
	private ?Outside $outside;

	/**
	 * Sets up the command.
	 *
	 * @param Config    $config    Defaults and limits.
	 * @param Issues    $issues    Stored results.
	 * @param Scanner   $scanner   Scans.
	 * @param Batches   $batches   Fix batches.
	 * @param Fixer     $fixer     Undo.
	 * @param Report    $report    The report.
	 * @param Usage     $usage     The block usage index.
	 * @param Providers $providers Where each block type comes from.
	 * @param Keeper    $keeper    Keeps what a plugin's dynamic blocks show.
	 * @param Preview   $preview   Previews a plugin removal.
	 * @param Converter $converter Converts one block type to another.
	 * @param Updates   $updates   Checks the posts after an update.
	 * @param Outside   $outside   Posts written outside the editor.
	 */
	public function __construct( Config $config, Issues $issues, Scanner $scanner, Batches $batches, Fixer $fixer, Report $report, Usage $usage, Providers $providers, ?Keeper $keeper = null, ?Preview $preview = null, ?Converter $converter = null, ?Updates $updates = null, ?Outside $outside = null ) {
		$this->outside   = $outside;
		$this->updates   = $updates;
		$this->config    = $config;
		$this->issues    = $issues;
		$this->scanner   = $scanner;
		$this->batches   = $batches;
		$this->fixer     = $fixer;
		$this->report    = $report;
		$this->usage     = $usage;
		$this->providers = $providers;
		$this->keeper    = $keeper;
		$this->preview   = $preview;
		$this->converter = $converter;
	}

	/**
	 * Runs the server-side checks on every post and stores the results.
	 *
	 * Finds unregistered block types, classic content, posts emptied since a
	 * revision with blocks, and references to deleted synced patterns,
	 * navigation menus and media. Invalid block markup needs the browser scan
	 * on Tools > Block Doctor, because block validation only exists in the
	 * block editor's JavaScript.
	 *
	 * ## OPTIONS
	 *
	 * [--post_type=<type>]
	 * : Only this post type.
	 *
	 * [--format=<format>]
	 * : How to list the issues found: table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp block-doctor scan
	 *     wp block-doctor scan --post_type=page --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function scan( array $args, array $assoc_args ): void {
		$post_type = (string) ( $assoc_args['post_type'] ?? '' );
		$format    = (string) ( $assoc_args['format'] ?? 'table' );
		if ( '' !== $post_type && ! in_array( $post_type, $this->config->post_types(), true ) ) {
			\WP_CLI::error( sprintf( 'Block Doctor does not scan "%s". It scans: %s.', $post_type, implode( ', ', $this->config->post_types() ) ) );
		}

		$state = $this->scanner->begin_server( $post_type );
		$lines = array();
		$kinds = $this->config->issue_kinds();

		while ( 'running' === $state['status'] ) {
			$batch = $this->scanner->server_batch();
			$state = $batch['state'];
			if ( 'table' === $format && 0 === $state['done'] % ( 10 * $this->config->batch_size() ) ) {
				\WP_CLI::log( sprintf( 'Checked %d of %d posts...', $state['done'], $state['total'] ) );
			}
			foreach ( $batch['found'] as $post_id => $issues ) {
				$post = get_post( $post_id );
				foreach ( $issues as $issue ) {
					if ( $post && isset( $kinds[ $issue['kind'] ?? '' ] ) ) {
						$lines[] = array(
							'post_id'   => $post_id,
							'title'     => $post->post_title,
							'post_type' => $post->post_type,
							'kind'      => $issue['kind'],
							'block'     => $issue['name'] ?? '',
							'path'      => implode( '.', (array) ( $issue['path'] ?? array() ) ),
							'message'   => $issue['message'] ?? '',
						);
					}
				}
			}
			Issues::release_memory();
		}
		\WP_CLI\Utils\format_items( $format, $lines, array( 'post_id', 'title', 'post_type', 'kind', 'block', 'path', 'message' ) );
		if ( 'table' === $format ) {
			\WP_CLI::success( sprintf( 'Checked %d posts: %d issues in %d posts. Invalid blocks need the browser scan on Tools > Block Doctor.', $state['done'], count( $lines ), count( array_unique( array_column( $lines, 'post_id' ) ) ) ) );
		}
	}

	/**
	 * Lists or checks the posts written outside the editor.
	 *
	 * `list` shows the posts noted when they were saved through the REST API, an
	 * application password, WP-CLI, WP-Cron, an importer or XML-RPC. `check` runs
	 * the server checks on them now, lists what they found and exits with code 1
	 * when a post has a problem. Invalid and unregistered blocks need the browser:
	 * those checks run when someone opens Tools > Block Doctor.
	 *
	 * ## OPTIONS
	 *
	 * <list|check>
	 * : What to do.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp block-doctor outside list
	 *     wp block-doctor outside check --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function outside( array $args, array $assoc_args ): void {
		$action = (string) ( $args[0] ?? '' );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( ! $this->outside || ! in_array( $action, array( 'list', 'check' ), true ) ) {
			\WP_CLI::error( 'Use: wp block-doctor outside list, or wp block-doctor outside check.' );
		}

		if ( 'check' === $action ) {
			$this->outside->check( array_keys( $this->outside->entries() ) );
		}
		$entries  = $this->outside->entries();
		$problems = array_flip( $this->outside->problem_ids() );
		$lines    = array();

		foreach ( $entries as $post_id => $entry ) {
			$post = get_post( $post_id );
			if ( ! $post || ( 'check' === $action && ! isset( $problems[ $post_id ] ) ) ) {
				continue;
			}
			$record  = $this->issues->get( $post_id );
			$lines[] = array(
				'post_id'       => $post_id,
				'title'         => $post->post_title,
				'post_type'     => $post->post_type,
				'source'        => $entry['s'],
				'user'          => $entry['u'],
				'written'       => gmdate( 'Y-m-d H:i:s', (int) $entry['t'] ),
				'problem'       => isset( $problems[ $post_id ] ) ? 'yes' : 'no',
				'issues'        => implode( ', ', array_unique( array_column( $record['issues'] ?? array(), 'kind' ) ) ),
				'browser_check' => empty( $entry['js'] ) ? 'open' : 'done',
			);
		}
		\WP_CLI\Utils\format_items( $format, $lines, array( 'post_id', 'title', 'post_type', 'source', 'user', 'written', 'problem', 'issues', 'browser_check' ) );

		$open = count( array_filter( $entries, static fn( array $entry ): bool => empty( $entry['js'] ) ) );
		if ( $open ) {
			\WP_CLI::warning( sprintf( 'The browser check is still open for %d of %d posts: open Tools > Block Doctor to find invalid and unregistered blocks.', $open, count( $entries ) ) );
		}
		if ( 'check' !== $action ) {
			return;
		}
		if ( $problems ) {
			if ( 'table' === $format ) {
				\WP_CLI::log( sprintf( 'Posts with a problem: %d of %d.', count( $problems ), count( $entries ) ) );
			}
			\WP_CLI::halt( 1 );
		}
		if ( 'table' === $format ) {
			\WP_CLI::success( sprintf( 'No problem found in %d posts.', count( $entries ) ) );
		}
	}

	/**
	 * Lists the stored issues, from both the browser scan and the server checks.
	 *
	 * ## OPTIONS
	 *
	 * [--kind=<kind>]
	 * : Only this kind: invalid, missing, classic, deprecated, empty, pattern-ref, navigation-ref or missing-media.
	 *
	 * [--post_type=<type>]
	 * : Only this post type.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp block-doctor report
	 *     wp block-doctor report --kind=invalid --format=csv > invalid.csv
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function report( array $args, array $assoc_args ): void {
		$kind = (string) ( $assoc_args['kind'] ?? '' );
		if ( '' !== $kind && ! isset( $this->config->issue_kinds()[ $kind ] ) ) {
			\WP_CLI::error( sprintf( 'Unknown kind "%s". Kinds: %s.', $kind, implode( ', ', array_keys( $this->config->issue_kinds() ) ) ) );
		}

		$lines = $this->report->lines(
			array(
				'kind'      => $kind,
				'post_type' => (string) ( $assoc_args['post_type'] ?? '' ),
			)
		);
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $lines, array( 'post_id', 'title', 'post_type', 'kind', 'block', 'path', 'message', 'source', 'changed_since_scan' ) );
	}

	/**
	 * Lists every block type with its provider, posts and uses, or the posts that use one block type.
	 *
	 * Counts come from the block usage index, which builds itself in the
	 * background on the site and is built here first when it never was. With
	 * --block or --provider the command lists posts instead of block types.
	 *
	 * ## OPTIONS
	 *
	 * [--block=<name>]
	 * : List the posts that use this block type, with the position of the block in each post.
	 *
	 * [--provider=<key>]
	 * : Only block types of one plugin or theme, such as plugin:acme/acme.php or theme:twentytwentyfive. With no --block, lists the posts that use any of them.
	 *
	 * [--filter=<filter>]
	 * : Only core, plugin, theme, unregistered (used but not registered) or unused (registered, not used) block types.
	 *
	 * [--search=<text>]
	 * : Only block types whose name, title or provider contains this text.
	 *
	 * [--reindex]
	 * : Count the blocks of every post again first.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp block-doctor usage
	 *     wp block-doctor usage --filter=unregistered
	 *     wp block-doctor usage --block=acme/gallery --format=csv
	 *     wp block-doctor usage --provider=plugin:acme/acme.php
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function usage( array $args, array $assoc_args ): void {
		$format   = (string) ( $assoc_args['format'] ?? 'table' );
		$block    = Issues::block_name( (string) ( $assoc_args['block'] ?? '' ) );
		$provider = (string) ( $assoc_args['provider'] ?? '' );
		$filter   = (string) ( $assoc_args['filter'] ?? '' );
		if ( '' !== $filter && ! in_array( $filter, array( 'core', 'plugin', 'theme', 'unregistered', 'unused' ), true ) ) {
			\WP_CLI::error( sprintf( 'Unknown filter "%s". Filters: core, plugin, theme, unregistered, unused.', $filter ) );
		}

		if ( ! empty( $assoc_args['reindex'] ) || ! $this->usage->ready() ) {
			$state = $this->usage->start();
			while ( 'running' === $state['status'] ) {
				$state = $this->usage->step();
				if ( 'table' === $format && 0 === $state['done'] % ( 10 * $this->config->batch_size() ) ) {
					\WP_CLI::log( sprintf( 'Counted the blocks of %d of %d posts...', $state['done'], $state['total'] ) );
				}
			}
			if ( 'table' === $format ) {
				\WP_CLI::log( sprintf( 'Counted the blocks of %d posts.', $state['done'] ) );
			}
		}

		if ( '' !== $block || '' !== $provider ) {
			$names = '' !== $block ? array( $block ) : $this->providers->blocks_of( $provider );
			if ( '' !== $provider && ! $names ) {
				\WP_CLI::error( sprintf( 'No block types are known for "%s". Keys look like plugin:acme/acme.php or theme:twentytwentyfive.', $provider ) );
			}
			$lines = array();
			$page  = 1;
			$more  = true;
			while ( $more ) {
				$found = $this->usage->posts_using( $names, null, $page, 100 );
				foreach ( $found['items'] as $item ) {
					$post = get_post( $item['id'] );
					if ( ! $post ) {
						continue;
					}
					$lines[] = array(
						'post_id'   => $post->ID,
						'title'     => $post->post_title,
						'post_type' => $post->post_type,
						'status'    => $post->post_status,
						'uses'      => $item['uses'],
						'positions' => '' !== $block ? implode( ' ', array_map( static fn( array $path ): string => implode( '.', $path ), $this->usage->positions( $post, $block, $this->config->usage_positions() ) ) ) : '',
					);
				}
				++$page;
				$more = 100 === count( $found['items'] );
			}
			\WP_CLI\Utils\format_items( $format, $lines, array( 'post_id', 'title', 'post_type', 'status', 'uses', 'positions' ) );
			return;
		}

		$lines = array();
		foreach ( $this->usage->blocks(
			array(
				'search' => (string) ( $assoc_args['search'] ?? '' ),
				'filter' => $filter,
			)
		) as $row ) {
			$lines[] = array(
				'block'      => $row['name'],
				'title'      => $row['title'],
				'provider'   => '' !== $row['provider']['name'] ? $row['provider']['name'] : 'unknown',
				'type'       => $row['provider']['type'],
				'registered' => $row['registered'] ? 'yes' : 'no',
				'posts'      => $row['posts'],
				'uses'       => $row['uses'],
				'last_used'  => $row['last'] ? gmdate( 'Y-m-d H:i:s', $row['last'] ) : '',
			);
		}
		\WP_CLI\Utils\format_items( $format, $lines, array( 'block', 'title', 'provider', 'type', 'registered', 'posts', 'uses', 'last_used' ) );
	}

	/**
	 * Lists the plugin and theme updates that left posts with a broken block.
	 *
	 * With --check, first looks at the versions now and checks the posts that use
	 * the blocks of every plugin or theme that changed since the last check.
	 * The server checks cannot see invalid markup: run `wp block-doctor scan`
	 * in the browser or on the Block Doctor screen for that.
	 *
	 * ## OPTIONS
	 *
	 * [--check]
	 * : Check for updates now, instead of waiting for the daily check.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp block-doctor updates --check
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function updates( array $args, array $assoc_args ): void {
		$updates = $this->updates ?? Plugin::instance()->updates();
		if ( isset( $assoc_args['check'] ) ) {
			$updates->check();
		}

		$rows = array();
		foreach ( $updates->pending() as $key => $entry ) {
			$rows[] = array(
				'provider' => $key,
				'name'     => $entry['name'],
				'from'     => $entry['from'],
				'to'       => $entry['to'],
				'posts'    => count( $entry['broken'] ),
				'ids'      => implode( ',', array_slice( $entry['broken'], 0, 20 ) ),
			);
		}

		if ( ! $rows && 'table' === ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::success( 'No update has left posts with a broken block.' );
			return;
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'provider', 'name', 'from', 'to', 'posts', 'ids' ) );
	}

	/**
	 * Lists the fix batches that can still be undone.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function batches( array $args, array $assoc_args ): void {
		$rows = array();
		foreach ( $this->batches->all() as $batch ) {
			$rows[] = array(
				'id'       => $batch['id'],
				'date'     => gmdate( 'Y-m-d H:i:s', (int) $batch['time'] ),
				'kinds'    => implode( ', ', $batch['kinds'] ),
				'posts'    => count( $batch['posts'] ),
				'undone'   => $batch['undone'] ? gmdate( 'Y-m-d H:i:s', (int) $batch['undone'] ) : '',
				'restored' => count( $batch['restored'] ),
				'skipped'  => count( $batch['skipped'] ),
			);
		}

		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'id', 'date', 'kinds', 'posts', 'undone', 'restored', 'skipped' ) );
	}

	/**
	 * Undoes a batch of fixes: every post goes back to its content before the fix.
	 *
	 * Posts edited since the fix are skipped and listed. Fixes are made on
	 * Tools > Block Doctor; `wp block-doctor batches` lists them.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Batch ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp block-doctor undo-batch 3
	 *
	 * @subcommand undo-batch
	 *
	 * @param array $args Positional arguments.
	 */
	public function undo_batch( array $args ): void {
		$result = $this->fixer->undo( (int) $args[0] );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		foreach ( $result['batch']['skipped'] as $post_id => $reason ) {
			\WP_CLI::warning( sprintf( 'Skipped post %d: %s.', $post_id, self::reason( (string) $reason ) ) );
		}
		$message = sprintf( 'Batch %d undone: %d posts restored, %d skipped.', (int) $args[0], count( $result['batch']['restored'] ), count( $result['batch']['skipped'] ) );
		if ( $result['batch']['skipped'] ) {
			\WP_CLI::error( $message );
		}
		\WP_CLI::success( $message );
	}

	/**
	 * Shows what the posts that use a plugin's blocks would look like without them.
	 *
	 * Renders a sample of the posts twice, as they are and with the plugin's
	 * block types left out, the way switching it off would leave them, and says
	 * which posts lose text. Nothing is saved. Needs a user: pass --user.
	 *
	 * ## OPTIONS
	 *
	 * <plugin>
	 * : Plugin file, such as acme-events/acme-events.php, or its folder name.
	 *
	 * [--format=<format>]
	 * : `table` (default), `json` or `csv`.
	 *
	 * ## EXAMPLES
	 *
	 *     wp block-doctor preview acme-events --user=admin
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function preview( array $args, array $assoc_args ): void {
		$key     = $this->plugin_key( (string) $args[0] );
		$preview = $this->preview ?? Plugin::instance()->preview();
		if ( ! get_current_user_id() ) {
			\WP_CLI::error( 'Pass --user=<administrator>, so each post is checked against what that user may edit.' );
		}
		$result = $preview->run( $key );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'table' === $format ) {
			\WP_CLI::log( sprintf( '%d of %d posts rendered, %d lose text without the plugin.', $result['sampled'], $result['total'], $result['broken'] ) );
		}
		\WP_CLI\Utils\format_items( $format, $result['posts'], array( 'id', 'title', 'status', 'with', 'without' ) );
	}

	/**
	 * Saves what a plugin's dynamic blocks show as Custom HTML, while the plugin is still on.
	 *
	 * Each dynamic block is rendered in its post and saved as a Custom HTML block,
	 * a revision first, as one batch that `undo-batch` undoes. Blocks whose output
	 * depends on the visitor (forms, carts, security tokens, user-specific output)
	 * are refused and listed. Posts the user cannot edit are never touched.
	 * Needs a user: pass --user.
	 *
	 * ## OPTIONS
	 *
	 * <plugin>
	 * : Plugin file, such as acme-events/acme-events.php, or its folder name.
	 *
	 * [--dry-run]
	 * : Only count its dynamic blocks and the posts that use them.
	 *
	 * ## EXAMPLES
	 *
	 *     wp block-doctor keep acme-events/acme-events.php --user=admin
	 *     wp block-doctor keep acme-events --dry-run
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function keep( array $args, array $assoc_args ): void {
		$key     = $this->plugin_key( (string) $args[0] );
		$keeper  = $this->keeper ?? Plugin::instance()->keeper();
		$summary = $keeper->summary( $key );
		if ( ! $summary['blocks'] ) {
			\WP_CLI::error( 'That plugin has no dynamic blocks in use, or it is not active.' );
		}
		\WP_CLI::log( sprintf( '%d dynamic block types, used in %d posts.', $summary['blocks'], $summary['posts'] ) );
		if ( isset( $assoc_args['dry-run'] ) ) {
			return;
		}
		if ( ! get_current_user_id() ) {
			\WP_CLI::error( 'Pass --user=<administrator>, so each post is checked against what that user may edit.' );
		}

		$restart = true;
		do {
			$run = $keeper->step( $key, $restart );
			if ( is_wp_error( $run ) ) {
				\WP_CLI::error( $run->get_error_message() );
			}
			$restart = false;
		} while ( 'running' === $run['status'] );

		foreach ( $run['refused'] as $post ) {
			foreach ( $post['blocks'] as $block ) {
				\WP_CLI::warning( sprintf( 'Post %d: %s refused. %s', $post['id'], '' !== $block['name'] ? $block['name'] : 'a block', $block['message'] ) );
			}
		}
		\WP_CLI::success( sprintf( 'Kept %d blocks in %d posts (batch %d). %d refused.', $run['kept'], $run['kept_posts'], $run['batch'], $run['refused_n'] ) );
	}

	/**
	 * Converts every block of one type to another, with a revision first and one batch that `undo-batch` undoes.
	 *
	 * The rule is JSON: `from`, `to`, and optionally `rename` (old attribute => new),
	 * `set` (attribute => value), `drop` (list) and `keep_html` (true when the saved
	 * markup is the same). The target must be a registered dynamic block, or the
	 * rule must say `keep_html`. Without `--apply` it only previews. Needs a user: pass --user.
	 *
	 * ## OPTIONS
	 *
	 * <rule>
	 * : The rule as JSON.
	 *
	 * [--apply]
	 * : Save the conversion. Without it, only list the posts it would change.
	 *
	 * ## EXAMPLES
	 *
	 *     wp block-doctor convert '{"from":"acme/list","to":"core/latest-posts","rename":{"count":"postsToShow"}}'
	 *     wp block-doctor convert '{"from":"acme/list","to":"core/latest-posts"}' --apply --user=admin
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function convert( array $args, array $assoc_args ): void {
		$converter = $this->converter ?? Plugin::instance()->converter();
		$rule      = $converter->rule( (string) $args[0] );
		if ( is_wp_error( $rule ) ) {
			\WP_CLI::error( $rule->get_error_message() );
		}
		if ( ! get_current_user_id() ) {
			\WP_CLI::error( 'Pass --user=<administrator>, so each post is checked against what that user may edit.' );
		}

		$preview = $converter->preview( $rule );
		if ( is_wp_error( $preview ) ) {
			\WP_CLI::error( $preview->get_error_message() );
		}
		\WP_CLI::log( sprintf( '%d blocks in %d posts would change. %d posts are left alone.', $preview['blocks'], $preview['total'], $preview['skipped'] ) );
		if ( ! isset( $assoc_args['apply'] ) ) {
			return;
		}

		$batch  = 0;
		$after  = 0;
		$blocks = 0;
		$posts  = 0;
		do {
			$run = $converter->step( $rule, $batch, $after );
			if ( is_wp_error( $run ) ) {
				\WP_CLI::error( $run->get_error_message() );
			}
			$batch   = $run['batch'];
			$after   = $run['cursor'];
			$blocks += $run['blocks'];
			$posts  += $run['converted'];
			foreach ( $run['skipped'] as $skipped ) {
				\WP_CLI::warning( sprintf( 'Post %d not changed. %s', $skipped['id'], $skipped['reason'] ) );
			}
		} while ( ! $run['done'] );

		\WP_CLI::success( sprintf( 'Converted %d blocks in %d posts (batch %d).', $blocks, $posts, $batch ) );
	}

	/**
	 * Puts the blocks back that `keep` saved as Custom HTML: the exact original markup, a revision first.
	 *
	 * Works on each post as it is now, so edits made since stay. Needs a user: pass --user.
	 *
	 * ## OPTIONS
	 *
	 * <plugin>
	 * : Plugin file, such as acme-events/acme-events.php, or its folder name.
	 *
	 * ## EXAMPLES
	 *
	 *     wp block-doctor put-back acme-events --user=admin
	 *
	 * @subcommand put-back
	 *
	 * @param array $args Positional arguments.
	 */
	public function put_back( array $args ): void {
		if ( ! get_current_user_id() ) {
			\WP_CLI::error( 'Pass --user=<administrator>, so each post is checked against what that user may edit.' );
		}
		$keeper   = $this->keeper ?? Plugin::instance()->keeper();
		$restored = 0;
		$skipped  = array();
		do {
			$result = $keeper->put_back( $this->plugin_key( (string) $args[0] ), $this->config->batch_size() );
			if ( is_wp_error( $result ) ) {
				\WP_CLI::error( $result->get_error_message() );
			}
			$restored += $result['restored'];
			$skipped  += $result['skipped'];
		} while ( $result['remaining'] > 0 );

		foreach ( $skipped as $post_id => $reason ) {
			\WP_CLI::warning( sprintf( 'Skipped post %d: %s.', $post_id, $reason ) );
		}
		$message = sprintf( 'Put the blocks back in %d posts, %d skipped.', $restored, count( $skipped ) );
		if ( $skipped ) {
			\WP_CLI::error( $message );
		}
		\WP_CLI::success( $message );
	}

	/**
	 * A provider key from a plugin file or folder name.
	 *
	 * @param string $plugin Plugin file or folder.
	 * @return string
	 */
	private function plugin_key( string $plugin ): string {
		if ( false === strpos( $plugin, '/' ) ) {
			foreach ( $this->providers->groups() as $group ) {
				if ( 0 === strpos( (string) $group['provider']['basename'], $plugin . '/' ) ) {
					$plugin = (string) $group['provider']['basename'];
					break;
				}
			}
		}

		return 'plugin:' . $plugin;
	}

	/**
	 * Deletes every stored result and both scans' progress. Fix batches stay, so they can still be undone.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask first.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function clear( array $args, array $assoc_args ): void {
		\WP_CLI::confirm( 'Delete every stored Block Doctor result?', $assoc_args );
		$count = $this->issues->clear();
		$this->scanner->reset();
		\WP_CLI::success( sprintf( 'Cleared the results for %d posts.', $count ) );
	}

	/**
	 * Why Undo batch left a post alone, in words.
	 *
	 * @param string $reason Reason code.
	 * @return string
	 */
	private static function reason( string $reason ): string {
		$reasons = array(
			'edited'    => 'it was edited after the fix',
			'deleted'   => 'it was deleted',
			'forbidden' => 'you cannot edit it',
			'nothing'   => 'nothing to undo',
			'revision'  => 'the revision from before the fix is gone',
		);

		return $reasons[ $reason ] ?? $reason;
	}
}
