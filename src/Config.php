<?php
/**
 * Defaults and limits, each behind a filter.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor;

defined( 'ABSPATH' ) || exit;

/**
 * Who may use Block Doctor, what it scans, and how much it does at once.
 *
 * Every value goes through a `block_doctor_*` filter and is checked after it,
 * so a bad filter falls back to the default instead of breaking a scan.
 */
final class Config {

	/**
	 * Post types that never hold block markup, even when they say they support the editor.
	 */
	private const NEVER = array( 'attachment', 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles', 'wp_font_family', 'wp_font_face' );

	/**
	 * Capability for the screen, the REST routes, the read-only abilities and the dashboard widget.
	 *
	 * @return string
	 */
	public function capability(): string {
		/**
		 * Filters who may scan and fix blocks. Every fix and undo also checks `edit_post` for the post itself.
		 *
		 * @param string $capability Default `edit_others_posts`.
		 */
		return self::text( apply_filters( 'block_doctor_capability', 'edit_others_posts' ), 'edit_others_posts' );
	}

	/**
	 * Capability to clear every stored result. Clearing wipes the whole site's results and both scans' progress.
	 *
	 * @return string
	 */
	public function clear_capability(): string {
		/**
		 * Filters who may clear the stored results of every post.
		 *
		 * @param string $capability Default `manage_options`.
		 */
		return self::text( apply_filters( 'block_doctor_clear_capability', 'manage_options' ), 'manage_options' );
	}

	/**
	 * Capability to keep a plugin's dynamic blocks as HTML and to put them back. It changes what visitors see in every post the person can edit, so it asks for the capability that switches the plugin off.
	 *
	 * @return string
	 */
	public function keep_capability(): string {
		/**
		 * Filters who may keep a plugin's dynamic blocks as HTML and put them back. Every post also needs `edit_post`.
		 *
		 * @param string $capability Default `activate_plugins`.
		 */
		return self::text( apply_filters( 'block_doctor_keep_capability', 'activate_plugins' ), 'activate_plugins' );
	}

	/**
	 * Whether the current user may keep dynamic blocks and put them back.
	 *
	 * @return bool
	 */
	public function can_keep(): bool {
		return $this->can_use() && current_user_can( $this->keep_capability() );
	}

	/**
	 * Whether the current user may clear the stored results.
	 *
	 * @return bool
	 */
	public function can_clear(): bool {
		return $this->can_use() && current_user_can( $this->clear_capability() );
	}

	/**
	 * A filtered value as a non-empty string, or the default.
	 *
	 * @param mixed  $value    Filtered value.
	 * @param string $fallback Default.
	 * @return string
	 */
	private static function text( $value, string $fallback ): string {
		return is_string( $value ) && '' !== $value ? $value : $fallback;
	}

	/**
	 * Whether the current user may use Block Doctor.
	 *
	 * @return bool
	 */
	public function can_use(): bool {
		return current_user_can( $this->capability() );
	}

	/**
	 * Post types to scan: REST-enabled with the editor, plus synced patterns, templates and template parts.
	 *
	 * @return string[]
	 */
	public function post_types(): array {
		$types = array();
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			if ( post_type_supports( $type, 'editor' ) && ! in_array( $type, self::NEVER, true ) ) {
				$types[] = (string) $type;
			}
		}
		foreach ( array( 'wp_block', 'wp_template', 'wp_template_part' ) as $type ) {
			if ( post_type_exists( $type ) && ! in_array( $type, $types, true ) ) {
				$types[] = $type;
			}
		}

		/**
		 * Filters the post types Block Doctor scans.
		 *
		 * Types that do not exist, and types that never hold blocks (attachments, menu items, global styles, fonts), are dropped.
		 *
		 * @param string[] $types Default every REST-enabled post type with the editor, plus wp_block, wp_template and wp_template_part.
		 */
		$filtered = (array) apply_filters( 'block_doctor_post_types', $types );

		return array_values(
			array_unique(
				array_filter(
					array_map( 'strval', $filtered ),
					static function ( string $type ): bool {
						return post_type_exists( $type ) && ! in_array( $type, self::NEVER, true );
					}
				)
			)
		);
	}

	/**
	 * Post statuses to scan.
	 *
	 * @return string[]
	 */
	public function post_statuses(): array {
		$default = array( 'publish', 'future', 'draft', 'pending', 'private' );

		/**
		 * Filters the post statuses Block Doctor scans. Statuses that are not registered are dropped.
		 *
		 * @param string[] $statuses Default publish, future, draft, pending and private.
		 */
		$filtered = (array) apply_filters( 'block_doctor_post_statuses', $default );
		$known    = get_post_stati();
		$statuses = array_values(
			array_unique(
				array_filter(
					array_map( 'strval', $filtered ),
					static function ( string $status ) use ( $known ): bool {
						return isset( $known[ $status ] ) && 'auto-draft' !== $status && 'inherit' !== $status;
					}
				)
			)
		);

		return $statuses ? $statuses : $default;
	}

	/**
	 * Posts per scan batch, per server-check batch and per undo request.
	 *
	 * @return int
	 */
	public function batch_size(): int {
		/**
		 * Filters how many posts one scan or fix request handles. The browser can lower it with the `blockDoctor.batchSize` JavaScript filter.
		 *
		 * @param int $size Default 20, from 1 to 100.
		 */
		return max( 1, min( 100, (int) apply_filters( 'block_doctor_batch_size', 20 ) ) );
	}

	/**
	 * Days a fix batch can be undone.
	 *
	 * @return int
	 */
	public function undo_days(): int {
		/**
		 * Filters how long Undo batch stays available. Older batches are forgotten; their revisions stay.
		 *
		 * @param int $days Default 30, from 1 to 365.
		 */
		return max( 1, min( 365, (int) apply_filters( 'block_doctor_undo_days', 30 ) ) );
	}

	/**
	 * Seconds one background (WP-Cron) server scan run may take before it hands over to the next run.
	 *
	 * @return int
	 */
	public function cron_time_limit(): int {
		/**
		 * Filters how long one WP-Cron run of the server-side scan keeps going.
		 *
		 * @param int $seconds Default 20, from 5 to 120.
		 */
		return max( 5, min( 120, (int) apply_filters( 'block_doctor_cron_time_limit', 20 ) ) );
	}

	/**
	 * Index rows read per query when block usage is totalled.
	 *
	 * @return int
	 */
	public function usage_read_size(): int {
		/**
		 * Filters how many usage index rows one query reads while block usage is totalled.
		 *
		 * @param int $size Default 2000, from 100 to 10000.
		 */
		return max( 100, min( 10000, (int) apply_filters( 'block_doctor_usage_read_size', 2000 ) ) );
	}

	/**
	 * Seconds block usage totals are kept before they are counted again.
	 *
	 * @return int
	 */
	public function usage_cache_time(): int {
		/**
		 * Filters how long block usage totals are kept. Any change to the index drops them sooner.
		 *
		 * @param int $seconds Default one hour, from 60 seconds to one day.
		 */
		return max( 60, min( DAY_IN_SECONDS, (int) apply_filters( 'block_doctor_usage_cache_time', HOUR_IN_SECONDS ) ) );
	}

	/**
	 * Whether the block usage index builds itself in the background the first time an editor opens the admin.
	 *
	 * @return bool
	 */
	public function usage_auto_index(): bool {
		/**
		 * Filters whether the block usage index builds itself with WP-Cron when it was never built.
		 * Return false to build it yourself with `wp block-doctor usage --reindex` or on Tools > Block Doctor.
		 *
		 * @param bool $auto Default true.
		 */
		return (bool) apply_filters( 'block_doctor_usage_auto_index', true );
	}

	/**
	 * Rows per page on the Block usage tab and in the post lists.
	 *
	 * @return int
	 */
	public function usage_per_page(): int {
		/**
		 * Filters how many block types or posts one page of the Block usage tab lists.
		 *
		 * @param int $per_page Default 20, from 1 to 100.
		 */
		return max( 1, min( 100, (int) apply_filters( 'block_doctor_usage_per_page', 20 ) ) );
	}

	/**
	 * Block positions listed for one post.
	 *
	 * @return int
	 */
	public function usage_positions(): int {
		/**
		 * Filters how many positions of one block type the post list shows for each post.
		 *
		 * @param int $limit Default 10, from 1 to 100.
		 */
		return max( 1, min( 100, (int) apply_filters( 'block_doctor_usage_positions', 10 ) ) );
	}

	/**
	 * Posts named in the warning before a plugin is turned off.
	 *
	 * @return int
	 */
	public function warning_posts(): int {
		/**
		 * Filters how many of the most affected posts the warning before a plugin is deactivated or deleted lists.
		 *
		 * @param int $limit Default 5, from 1 to 20.
		 */
		return max( 1, min( 20, (int) apply_filters( 'block_doctor_deactivation_top_posts', 5 ) ) );
	}

	/**
	 * Whether Block Doctor looks at the posts that use a plugin's or theme's blocks after it was updated.
	 *
	 * @return bool
	 */
	public function update_check(): bool {
		/**
		 * Filters whether an update of a plugin or theme that provides blocks starts a check of the posts that use them.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'block_doctor_update_check', true );
	}

	/**
	 * Most posts one update check looks at for each plugin or theme.
	 *
	 * @return int
	 */
	public function update_check_limit(): int {
		/**
		 * Filters how many posts the check after an update looks at for each updated plugin or theme. The most used posts come first.
		 *
		 * @param int $limit Default 500, from 1 to 5000.
		 */
		return max( 1, min( 5000, (int) apply_filters( 'block_doctor_update_check_limit', 500 ) ) );
	}

	/**
	 * Whether WP-CLI prints a warning when a plugin with blocks in use is deactivated.
	 *
	 * @return bool
	 */
	public function cli_warning(): bool {
		/**
		 * Filters whether `wp plugin deactivate` prints a warning line when the plugin's blocks are in use. The command is never blocked.
		 *
		 * @param bool $warn Default true.
		 */
		return (bool) apply_filters( 'block_doctor_cli_deactivation_warning', true );
	}

	/**
	 * Most posts one removal preview renders, with and without the plugin's blocks.
	 *
	 * @return int
	 */
	public function preview_posts(): int {
		/**
		 * Filters how many posts a removal preview renders twice. The posts that use the plugin's blocks most are rendered first.
		 *
		 * @param int $posts Default 10, from 1 to 100.
		 */
		return max( 1, min( 100, (int) apply_filters( 'block_doctor_preview_posts', 10 ) ) );
	}

	/**
	 * Capability to convert one block type to another across the site. Each post also needs `edit_post`.
	 *
	 * @return string
	 */
	public function convert_capability(): string {
		/**
		 * Filters who may convert a block type to another across every post they can edit.
		 *
		 * @param string $capability Default `manage_options`.
		 */
		return self::text( apply_filters( 'block_doctor_convert_capability', 'manage_options' ), 'manage_options' );
	}

	/**
	 * Whether the current user may convert block types.
	 *
	 * @return bool
	 */
	public function can_convert(): bool {
		return $this->can_use() && current_user_can( $this->convert_capability() );
	}

	/**
	 * Most posts one conversion previews and shows a diff for.
	 *
	 * @return int
	 */
	public function convert_preview_posts(): int {
		/**
		 * Filters how many posts a conversion preview lists with a before and after.
		 *
		 * @param int $posts Default 20, from 1 to 200.
		 */
		return max( 1, min( 200, (int) apply_filters( 'block_doctor_convert_preview_posts', 20 ) ) );
	}

	/**
	 * How a block type with invalid content is repaired by default.
	 *
	 * @param string $block_name Block name, such as core/paragraph. Empty for the default of every other block.
	 * @return string `recover` (rebuild the block, like Attempt Block Recovery) or `html` (convert to a Custom HTML block).
	 */
	public function fix_strategy( string $block_name ): string {
		/**
		 * Filters the default repair for invalid blocks of one type. The screen can still change it per run.
		 *
		 * @param string $strategy   `recover` (default) or `html`.
		 * @param string $block_name Block name, or '' for blocks the server does not know.
		 */
		$strategy = apply_filters( 'block_doctor_fix_strategy', 'recover', $block_name );

		return 'html' === $strategy ? 'html' : 'recover';
	}

	/**
	 * How dates and times show on the screen, from the site's settings.
	 *
	 * @return string A PHP date format, as wp_date() takes it.
	 */
	public function date_format(): string {
		$default = trim( (string) get_option( 'date_format', 'F j, Y' ) . ' ' . (string) get_option( 'time_format', 'g:i a' ) );

		/**
		 * Filters the date and time format of Block Doctor's screen, its messages and the "Last scan" line.
		 *
		 * @param string $format Default the site's date format and time format from Settings > General.
		 */
		return self::text( apply_filters( 'block_doctor_date_format', $default ), '' !== $default ? $default : 'F j, Y g:i a' );
	}

	/**
	 * Issue kinds the report knows, with labels.
	 *
	 * @return array<string, array{label: string, description: string, fix: string, broken: bool}>
	 */
	public function issue_kinds(): array {
		$kinds = array(
			'invalid'        => array(
				'label'       => __( 'Invalid', 'block-doctor' ),
				'description' => __( 'The saved markup no longer matches what the block produces. The editor shows "This block contains unexpected or invalid content."', 'block-doctor' ),
				'fix'         => 'browser',
				'broken'      => true,
			),
			'missing'        => array(
				'label'       => __( 'Unregistered', 'block-doctor' ),
				'description' => __( 'No plugin registers this block type any more, so the editor cannot edit it.', 'block-doctor' ),
				'fix'         => 'browser',
				'broken'      => true,
			),
			'classic'        => array(
				'label'       => __( 'Classic', 'block-doctor' ),
				'description' => __( 'Content outside blocks, edited in a Classic block. Converting it to blocks is optional.', 'block-doctor' ),
				'fix'         => 'browser',
				'broken'      => false,
			),
			'deprecated'     => array(
				'label'       => __( 'Outdated', 'block-doctor' ),
				'description' => __( 'Saved by an older version of the block. It still works, and the markup changes the next time the post is saved.', 'block-doctor' ),
				'fix'         => 'browser',
				'broken'      => false,
			),
			'broken-comment' => array(
				'label'       => __( 'Broken block comment', 'block-doctor' ),
				'description' => __( 'A block comment is unclosed, crossed or misspelled, so WordPress does not read the blocks as written. Edit the HTML of the post to repair it.', 'block-doctor' ),
				'fix'         => '',
				'broken'      => true,
			),
			'bad-attributes' => array(
				'label'       => __( 'Unreadable settings', 'block-doctor' ),
				'description' => __( 'The settings in a block comment are not valid JSON, so WordPress drops them all.', 'block-doctor' ),
				'fix'         => '',
				'broken'      => true,
			),
			'empty'          => array(
				'label'       => __( 'Emptied', 'block-doctor' ),
				'description' => __( 'The post is empty now, but an earlier revision had blocks.', 'block-doctor' ),
				'fix'         => '',
				'broken'      => true,
			),
			'pattern-ref'    => array(
				'label'       => __( 'Deleted pattern', 'block-doctor' ),
				'description' => __( 'A synced pattern block points to a pattern that was deleted, so it shows nothing.', 'block-doctor' ),
				'fix'         => '',
				'broken'      => true,
			),
			'navigation-ref' => array(
				'label'       => __( 'Deleted menu', 'block-doctor' ),
				'description' => __( 'A Navigation block points to a menu that was deleted.', 'block-doctor' ),
				'fix'         => '',
				'broken'      => true,
			),
			'missing-media'  => array(
				'label'       => __( 'Deleted media', 'block-doctor' ),
				'description' => __( 'An image, cover, video, audio, file or media and text block points to an attachment that was deleted.', 'block-doctor' ),
				'fix'         => '',
				'broken'      => true,
			),
			'hidden'         => array(
				'label'       => __( 'Hidden', 'block-doctor' ),
				'description' => __( 'Hidden with the block visibility setting. Hidden on every screen means WordPress leaves it out of the page. Hidden on some screen sizes is CSS only: the text still ships in the HTML.', 'block-doctor' ),
				'fix'         => '',
				'broken'      => false,
			),
			'error'          => array(
				'label'       => __( 'Not checked', 'block-doctor' ),
				'description' => __( 'The scan hit an error in this post, so its blocks were not checked. Open it in the editor to see what is wrong.', 'block-doctor' ),
				'fix'         => '',
				'broken'      => false,
			),
		);

		/**
		 * Filters the issue kinds the report shows. Remove one to stop reporting it, or add one for your own server check.
		 *
		 * Each kind has `label`, `description`, `fix` (`browser` for the four kinds the screen repairs, '' for the rest) and `broken` (counts in Site Health).
		 *
		 * @param array $kinds Kinds by key.
		 */
		$filtered = (array) apply_filters( 'block_doctor_issue_kinds', $kinds );

		$clean = array();
		foreach ( $filtered as $key => $kind ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key || ! is_array( $kind ) ) {
				continue;
			}
			$clean[ $key ] = array(
				'label'       => isset( $kind['label'] ) && is_string( $kind['label'] ) && '' !== $kind['label'] ? $kind['label'] : $key,
				'description' => isset( $kind['description'] ) && is_string( $kind['description'] ) ? $kind['description'] : '',
				// Only the four kinds the browser knows how to repair can be fixed.
				'fix'         => isset( $kinds[ $key ] ) ? $kinds[ $key ]['fix'] : '',
				'broken'      => ! empty( $kind['broken'] ),
			);
		}

		return $clean;
	}

	/**
	 * How many posts written outside the editor are remembered.
	 *
	 * @return int 1 to 5000, default 1000.
	 */
	public function outside_queue_limit(): int {
		/**
		 * Filters how many posts written outside the editor are remembered. The oldest are dropped first.
		 *
		 * @param int $limit Default 1000. Clamped to 1 to 5000.
		 */
		return max( 1, min( 5000, (int) apply_filters( 'block_doctor_outside_queue_limit', 1000 ) ) );
	}

	/**
	 * How many days a post written outside the editor is remembered.
	 *
	 * @return int 1 to 365, default 30.
	 */
	public function outside_keep_days(): int {
		/**
		 * Filters how many days a post written outside the editor is remembered.
		 *
		 * @param int $days Default 30. Clamped to 1 to 365.
		 */
		return max( 1, min( 365, (int) apply_filters( 'block_doctor_outside_keep_days', 30 ) ) );
	}
}
