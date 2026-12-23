<?php
/**
 * Abilities: read the scan results and the block usage, for AI agents and other Abilities API clients.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Block Doctor's abilities on WordPress 6.9 and later.
 *
 * Whether a block is invalid is only known in the block editor's JavaScript,
 * so the abilities only read the stored results and the block usage. They
 * change nothing: scans, fixes and Undo batch need Tools > Block Doctor, the
 * REST routes or WP-CLI.
 */
final class Abilities implements Service {

	public const CATEGORY = 'block-doctor';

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
	 * Sets up the abilities.
	 *
	 * @param Config    $config    Defaults and limits.
	 * @param Issues    $issues    Stored results.
	 * @param Report    $report    The report.
	 * @param Usage     $usage     The block usage index.
	 * @param Providers $providers Where each block type comes from.
	 */
	public function __construct( Config $config, Issues $issues, Report $report, Usage $usage, Providers $providers ) {
		$this->config    = $config;
		$this->issues    = $issues;
		$this->report    = $report;
		$this->usage     = $usage;
		$this->providers = $providers;
	}

	/**
	 * Hooks into the Abilities API when WordPress has it.
	 */
	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers the Block Doctor category.
	 */
	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Block Doctor', 'block-doctor' ),
				'description' => __( 'Find invalid, unregistered and broken blocks across the site, and see where each block type is used.', 'block-doctor' ),
			)
		);
	}

	/**
	 * Registers the read-only abilities: the scan summary, the issues and block usage.
	 */
	public function register_abilities(): void {
		$state  = array(
			'type'       => 'object',
			'properties' => array(
				'status'    => array(
					'type' => 'string',
					'enum' => array( 'idle', 'running', 'paused', 'done' ),
				),
				'started'   => array( 'type' => 'integer' ),
				'finished'  => array( 'type' => 'integer' ),
				'done'      => array( 'type' => 'integer' ),
				'skipped'   => array(
					'type'        => 'integer',
					'description' => __( 'Posts the scanning user could not edit, so they were not checked.', 'block-doctor' ),
				),
				'total'     => array( 'type' => 'integer' ),
				'found'     => array( 'type' => 'integer' ),
				'post_type' => array( 'type' => 'string' ),
			),
		);
		$counts = array(
			'type'                 => 'object',
			'description'          => __( 'Issues and posts per kind.', 'block-doctor' ),
			'additionalProperties' => array(
				'type'       => 'object',
				'properties' => array(
					'issues' => array( 'type' => 'integer' ),
					'posts'  => array( 'type' => 'integer' ),
				),
			),
		);
		$kinds  = array_keys( $this->config->issue_kinds() );
		$issue  = array(
			'type'       => 'object',
			'properties' => array(
				'kind'    => array( 'type' => 'string' ),
				'path'    => array(
					'type'  => 'array',
					'items' => array( 'type' => 'integer' ),
				),
				'name'    => array( 'type' => 'string' ),
				'message' => array( 'type' => 'string' ),
				'detail'  => array(
					'type'        => 'string',
					'description' => 'Technical detail, such as the block editor\'s validation message, or empty.',
				),
				'excerpt' => array(
					'type'        => 'string',
					'description' => 'The first words of the block, or empty.',
				),
				'source'  => array( 'type' => 'string' ),
			),
		);

		$this->ability(
			'get-scan-summary',
			__( 'Get scan summary', 'block-doctor' ),
			__( 'Issue counts per kind from the stored results, how many posts have issues and how many have broken blocks, and the state of the last browser scan (Tools > Block Doctor) and server scan. Kinds: invalid (markup the editor rejects), missing (unregistered block type), classic, deprecated (outdated markup), empty, pattern-ref, navigation-ref, missing-media and error (a post the scan could not check).', 'block-doctor' ),
			array(),
			array(
				'type'       => 'object',
				'properties' => array(
					'browser'      => $state,
					'server'       => $state,
					'last_scan'    => array( 'type' => 'integer' ),
					'posts'        => array( 'type' => 'integer' ),
					'broken_posts' => array( 'type' => 'integer' ),
					'counts'       => $counts,
				),
			),
			array( $this, 'get_summary' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$this->ability(
			'list-issues',
			__( 'List issues', 'block-doctor' ),
			__( 'Posts with stored issues, lowest ID first, each with its issues: kind, block path (position from 0, one number per level), block name, message, technical detail and the first words of the block. `stale` means the post changed since it was scanned.', 'block-doctor' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'kind'      => array(
						'type' => 'string',
						'enum' => $kinds,
					),
					'post_type' => array( 'type' => 'string' ),
					'post_id'   => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'page'      => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page'  => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'total' => array( 'type' => 'integer' ),
					'items' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'id'           => array( 'type' => 'integer' ),
								'title'        => array( 'type' => 'string' ),
								'type'         => array( 'type' => 'string' ),
								'status'       => array( 'type' => 'string' ),
								'status_label' => array( 'type' => 'string' ),
								'edit_link'    => array( 'type' => 'string' ),
								'scanned'      => array( 'type' => 'integer' ),
								'stale'        => array( 'type' => 'boolean' ),
								'issues'       => array(
									'type'  => 'array',
									'items' => $issue,
								),
							),
						),
					),
				),
			),
			array( $this, 'list_issues' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$provider = array(
			'type'       => 'object',
			'properties' => array(
				'type'     => array(
					'type' => 'string',
					'enum' => array( 'core', 'plugin', 'mu-plugin', 'theme', 'unknown' ),
				),
				'slug'     => array( 'type' => 'string' ),
				'name'     => array( 'type' => 'string' ),
				'basename' => array( 'type' => 'string' ),
			),
		);

		$this->ability(
			'get-block-usage',
			__( 'Get block usage', 'block-doctor' ),
			__( 'Which block types the site uses, who provides each one (core, a plugin, a theme, or unknown), how many posts use it and how many times. Give block to get the posts that use one block type, with the position of the block in each post, or provider (such as plugin:acme/acme.php) for the posts that use any block of one plugin or theme. Covers posts, pages, other post types, synced patterns, templates and template parts you may edit. Read ready first: false means the index is still being built.', 'block-doctor' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'block'    => array( 'type' => 'string' ),
					'provider' => array( 'type' => 'string' ),
					'filter'   => array(
						'type' => 'string',
						'enum' => array( 'core', 'plugin', 'theme', 'unregistered', 'unused' ),
					),
					'search'   => array( 'type' => 'string' ),
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'ready'  => array( 'type' => 'boolean' ),
					'total'  => array( 'type' => 'integer' ),
					'blocks' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'name'       => array( 'type' => 'string' ),
								'title'      => array( 'type' => 'string' ),
								'provider'   => $provider,
								'registered' => array( 'type' => 'boolean' ),
								'posts'      => array( 'type' => 'integer' ),
								'uses'       => array( 'type' => 'integer' ),
								'last'       => array( 'type' => 'integer' ),
							),
						),
					),
					'posts'  => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'id'        => array( 'type' => 'integer' ),
								'title'     => array( 'type' => 'string' ),
								'type'      => array( 'type' => 'string' ),
								'status'    => array( 'type' => 'string' ),
								'edit_link' => array( 'type' => 'string' ),
								'uses'      => array( 'type' => 'integer' ),
								'positions' => array(
									'type'  => 'array',
									'items' => array(
										'type'  => 'array',
										'items' => array( 'type' => 'integer' ),
									),
								),
							),
						),
					),
				),
			),
			array( $this, 'get_block_usage' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);
	}

	/**
	 * Ability: the summary.
	 *
	 * @return array
	 */
	public function get_summary(): array {
		$summary = $this->report->summary();
		foreach ( array( 'browser', 'server' ) as $source ) {
			unset( $summary[ $source ]['cursor'] );
		}

		return $summary;
	}

	/**
	 * Ability: posts with issues.
	 *
	 * @param array|null $input Ability input.
	 * @return array
	 */
	public function list_issues( $input = null ): array {
		$input = (array) $input;
		$args  = array(
			'kind'      => sanitize_key( (string) ( $input['kind'] ?? '' ) ),
			'post_type' => sanitize_key( (string) ( $input['post_type'] ?? '' ) ),
			'post_id'   => (int) ( $input['post_id'] ?? 0 ),
			'page'      => max( 1, (int) ( $input['page'] ?? 1 ) ),
			'per_page'  => max( 1, min( 100, (int) ( $input['per_page'] ?? 20 ) ) ),
			// Only posts the current user may edit.
			'editable'  => true,
		);
		$found = $this->issues->find( $args );
		$items = array();
		foreach ( $this->issues->rows( $found['ids'], $args['kind'] ) as $row ) {
			unset( $row['type_label'] );
			$items[] = $row;
		}

		return array(
			'total' => $found['total'],
			'items' => $items,
		);
	}

	/**
	 * Ability: block usage.
	 *
	 * @param array|null $input Ability input.
	 * @return array
	 */
	public function get_block_usage( $input = null ): array {
		$input    = (array) $input;
		$types    = $this->usage->visible_types();
		$page     = max( 1, (int) ( $input['page'] ?? 1 ) );
		$per_page = max( 1, min( 100, (int) ( $input['per_page'] ?? 20 ) ) );
		$block    = Issues::block_name( (string) ( $input['block'] ?? '' ) );
		$provider = sanitize_text_field( (string) ( $input['provider'] ?? '' ) );
		$result   = array(
			'ready'  => $this->usage->ready(),
			'total'  => 0,
			'blocks' => array(),
			'posts'  => array(),
		);

		if ( '' !== $block || '' !== $provider ) {
			$names = '' !== $block ? array( $block ) : $this->providers->blocks_of( $provider );
			$found = $this->usage->posts_using( $names, $types, $page, $per_page );
			foreach ( $found['items'] as $item ) {
				$post = get_post( $item['id'] );
				if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
					continue;
				}
				$result['posts'][] = array(
					'id'        => (int) $post->ID,
					'title'     => '' !== $post->post_title ? (string) $post->post_title : (string) $post->post_name,
					'type'      => (string) $post->post_type,
					'status'    => (string) $post->post_status,
					'edit_link' => (string) get_edit_post_link( $post->ID, 'raw' ),
					'uses'      => $item['uses'],
					'positions' => '' !== $block ? $this->usage->positions( $post, $block, $this->config->usage_positions() ) : array(),
				);
			}
			$result['total'] = $found['total'];

			return $result;
		}

		$rows            = $this->usage->blocks(
			array(
				'types'  => $types,
				'search' => sanitize_text_field( (string) ( $input['search'] ?? '' ) ),
				'filter' => sanitize_key( (string) ( $input['filter'] ?? '' ) ),
			)
		);
		$result['total'] = count( $rows );
		foreach ( array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ) as $row ) {
			$result['blocks'][] = $row;
		}

		return $result;
	}

	/**
	 * Permission: the Block Doctor capability.
	 *
	 * @return bool
	 */
	public function can_use(): bool {
		return $this->config->can_use();
	}

	/**
	 * Registers one ability in the Block Doctor category.
	 *
	 * @param string   $name        Name without the namespace.
	 * @param string   $label       Label.
	 * @param string   $description What it does, for people and agents.
	 * @param array    $input       Input schema, empty for none.
	 * @param array    $output      Output schema.
	 * @param callable $execute     Execute callback.
	 * @param array    $annotations readonly, destructive, idempotent.
	 */
	private function ability( string $name, string $label, string $description, array $input, array $output, callable $execute, array $annotations ): void {
		$args = array(
			'label'               => $label,
			'description'         => $description,
			'category'            => self::CATEGORY,
			'output_schema'       => $output,
			'execute_callback'    => $execute,
			'permission_callback' => array( $this, 'can_use' ),
			'meta'                => array(
				'annotations'  => $annotations,
				'show_in_rest' => true,
				// Clients such as the MCP adapter only list abilities marked public:
				// `public` from WordPress 7.1, `mcp.public` for the adapter on 6.9 and 7.0.
				'public'       => true,
				'mcp'          => array( 'public' => true ),
			),
		);
		// An ability without input has no input schema.
		if ( $input ) {
			$args['input_schema'] = $input;
		}

		wp_register_ability( self::CATEGORY . '/' . $name, $args );
	}
}
