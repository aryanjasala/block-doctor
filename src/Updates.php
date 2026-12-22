<?php
/**
 * What an update of a plugin or theme does to the posts that use its blocks.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor;

use AryanX\Axle\BlockDoctor\Admin\Page;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers the version of every plugin and theme that provides blocks. When one
 * changes, the posts that use its blocks are checked on the server in the
 * background (WP-Cron runs after the new code is loaded), and the ones that now
 * have a broken block are listed in a notice, in Site Health and on WP-CLI.
 *
 * The server cannot see invalid markup, which only the editor in the browser
 * can tell, so the notice also asks for a browser scan.
 */
final class Updates implements Service {

	/**
	 * Option with the last seen version of each provider: provider key => version.
	 */
	public const VERSIONS = 'block_doctor_versions';

	/**
	 * Option with the updates that broke blocks: provider key => entry.
	 */
	public const UPDATED = 'block_doctor_updated';

	/**
	 * Cron hook that runs the check.
	 */
	public const CRON = 'block_doctor_daily_update_check';

	public const DISMISS = 'block_doctor_dismiss_updated';

	/**
	 * Most post IDs kept for one update.
	 */
	private const KEEP = 200;

	/**
	 * Defaults and limits.
	 *
	 * @var Config
	 */
	private Config $config;

	/**
	 * Which posts are looked at.
	 *
	 * @var Posts
	 */
	private Posts $posts;

	/**
	 * Stored results.
	 *
	 * @var Issues
	 */
	private Issues $issues;

	/**
	 * Checks one post and stores what it finds.
	 *
	 * @var Scanner
	 */
	private Scanner $scanner;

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
	 * Sets up the check.
	 *
	 * @param Config    $config    Defaults and limits.
	 * @param Posts     $posts     Which posts are looked at.
	 * @param Issues    $issues    Stored results.
	 * @param Scanner   $scanner   Checks one post.
	 * @param Usage     $usage     The block usage index.
	 * @param Providers $providers Where each block type comes from.
	 */
	public function __construct( Config $config, Posts $posts, Issues $issues, Scanner $scanner, Usage $usage, Providers $providers ) {
		$this->config    = $config;
		$this->posts     = $posts;
		$this->issues    = $issues;
		$this->scanner   = $scanner;
		$this->usage     = $usage;
		$this->providers = $providers;
	}

	/**
	 * Hooks into updates, the daily check and the notice.
	 */
	public function register(): void {
		add_action( 'upgrader_process_complete', array( $this, 'after_upgrade' ), 10, 2 );
		add_action( self::CRON, array( $this, 'run_cron' ) );
		add_action( 'admin_init', array( $this, 'schedule' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'admin_post_' . self::DISMISS, array( $this, 'dismiss' ) );
	}

	/**
	 * Schedules the daily check, and takes the first snapshot of versions.
	 */
	public function schedule(): void {
		if ( ! $this->config->can_use() || ! $this->config->update_check() ) {
			return;
		}
		if ( false === get_option( self::VERSIONS ) ) {
			$this->snapshot();
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/**
	 * After an update: look soon, in a new request, so the new code is loaded and its blocks are registered.
	 *
	 * @param mixed $upgrader Upgrader.
	 * @param mixed $options  What was updated: `type` is plugin or theme.
	 */
	public function after_upgrade( $upgrader, $options = array() ): void {
		unset( $upgrader );
		if ( ! is_array( $options ) || ! in_array( $options['type'] ?? '', array( 'plugin', 'theme' ), true ) || ! $this->config->update_check() ) {
			return;
		}
		if ( ! wp_next_scheduled( self::CRON ) || wp_next_scheduled( self::CRON ) > time() + 60 ) {
			wp_schedule_single_event( time() + 30, self::CRON );
		}
	}

	/**
	 * The cron callback.
	 */
	public function run_cron(): void {
		if ( $this->config->update_check() ) {
			$this->check();
		}
	}

	/**
	 * Compares the versions with the last snapshot and checks the posts of every provider that changed.
	 *
	 * @return array<string, array> The updates that broke blocks, by provider key.
	 */
	public function check(): array {
		$this->providers->remember();

		$seen    = $this->versions();
		$current = $this->current();
		$broke   = array();
		$waiting = array();

		foreach ( $current as $key => $info ) {
			if ( ! isset( $seen[ $key ] ) || $seen[ $key ] === $info['version'] ) {
				continue;
			}
			$entry = $this->recheck( $key, $info['provider'], $info['blocks'], $seen[ $key ], $info['version'] );
			if ( null === $entry ) {
				// Nothing could be checked yet (no usage index), so keep the old version and look again next time.
				$waiting[ $key ] = true;
				continue;
			}
			if ( $entry['broken'] ) {
				$broke[ $key ] = $entry;
			}
		}

		$versions = $seen;
		foreach ( $current as $key => $info ) {
			if ( ! isset( $waiting[ $key ] ) ) {
				$versions[ $key ] = $info['version'];
			}
		}
		update_option( self::VERSIONS, $versions, false );

		if ( $broke ) {
			update_option( self::UPDATED, array_merge( $this->stored(), $broke ), false );
		}

		return $broke;
	}

	/**
	 * Updates that left posts with a broken block, keeping only the posts that are still broken.
	 *
	 * @param bool $editable Only posts the current user may edit, and no update without one.
	 * @return array<string, array>
	 */
	public function pending( bool $editable = false ): array {
		$stored  = $this->stored();
		$pending = array();
		$changed = false;

		foreach ( $stored as $key => $entry ) {
			$ids = array_values( array_filter( array_map( 'intval', $entry['broken'] ), array( $this, 'still_broken' ) ) );
			if ( $ids !== $entry['broken'] ) {
				$changed = true;
			}
			if ( ! $ids ) {
				unset( $stored[ $key ] );
				continue;
			}
			$entry['broken'] = $ids;
			$stored[ $key ]  = $entry;
			if ( $editable ) {
				$entry['broken'] = array_values(
					array_filter(
						$ids,
						static function ( int $id ): bool {
							return current_user_can( 'edit_post', $id );
						}
					)
				);
				if ( ! $entry['broken'] ) {
					continue;
				}
			}
			$pending[ $key ] = $entry;
		}

		if ( $changed ) {
			if ( $stored ) {
				update_option( self::UPDATED, $stored, false );
			} else {
				delete_option( self::UPDATED );
			}
		}

		return $pending;
	}

	/**
	 * The notice after an update left posts with a broken block.
	 */
	public function notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'themes', 'tools_page_block-doctor' ), true ) || ! $this->config->can_use() ) {
			return;
		}

		foreach ( $this->pending( true ) as $key => $entry ) {
			$text = sprintf(
				/* translators: 1: plugin or theme name, 2: old version, 3: new version, 4: number of posts. */
				_n( '%1$s was updated from %2$s to %3$s, and %4$s post that uses its blocks now has a broken block. The editor may show more, so run a browser scan too.', '%1$s was updated from %2$s to %3$s, and %4$s posts that use its blocks now have a broken block. The editor may show more, so run a browser scan too.', count( $entry['broken'] ), 'block-doctor' ),
				$entry['name'],
				$entry['from'],
				$entry['to'],
				number_format_i18n( count( $entry['broken'] ) )
			);

			/**
			 * Filters the notice shown after an update left posts with a broken block.
			 *
			 * @param string $text  The sentence.
			 * @param array  $entry The update: name, type, from, to, time, blocks, total, checked, broken (post IDs).
			 * @param string $key   Provider key.
			 */
			$text    = (string) apply_filters( 'block_doctor_update_notice', $text, $entry, (string) $key );
			$dismiss = wp_nonce_url(
				add_query_arg(
					array(
						'action' => self::DISMISS,
						'key'    => rawurlencode( (string) $key ),
					),
					admin_url( 'admin-post.php' )
				),
				self::DISMISS
			);

			printf(
				'<div class="notice notice-warning block-doctor-updated"><p>%1$s</p><p><a href="%2$s">%3$s</a> &middot; <a href="%4$s">%5$s</a></p></div>',
				esc_html( $text ),
				esc_url( Page::url() ),
				esc_html__( 'Open Block Doctor to look and fix', 'block-doctor' ),
				esc_url( $dismiss ),
				esc_html__( 'Dismiss', 'block-doctor' )
			);
		}
	}

	/**
	 * Dismisses one notice.
	 */
	public function dismiss(): void {
		if ( ! $this->config->can_use() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to use Block Doctor.', 'block-doctor' ), 403 );
		}
		check_admin_referer( self::DISMISS );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified just above.
		$key    = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$stored = $this->stored();
		unset( $stored[ $key ] );
		if ( $stored ) {
			update_option( self::UPDATED, $stored, false );
		} else {
			delete_option( self::UPDATED );
		}

		wp_safe_redirect( wp_get_referer() ? (string) wp_get_referer() : Page::url() );
		exit;
	}

	/**
	 * Checks the posts that use one updated provider's blocks.
	 *
	 * @param string   $key      Provider key.
	 * @param array    $provider Provider.
	 * @param string[] $blocks   Its block types.
	 * @param string   $from     Old version.
	 * @param string   $to       New version.
	 * @return array|null Null when there is no index to know which posts use its blocks.
	 */
	private function recheck( string $key, array $provider, array $blocks, string $from, string $to ): ?array {
		if ( ! $this->usage->ready() ) {
			return null;
		}

		$found   = $this->usage->posts_using( $blocks, null, 1, $this->config->update_check_limit() );
		$kinds   = array_keys( array_filter( wp_list_pluck( $this->config->issue_kinds(), 'broken' ) ) );
		$stop    = microtime( true ) + max( 30, $this->config->cron_time_limit() );
		$checked = 0;
		$broken  = array();

		foreach ( $found['items'] as $item ) {
			if ( microtime( true ) > $stop ) {
				break;
			}
			$post = get_post( $item['id'] );
			if ( ! $post || ! $this->posts->is_scanned( $post ) ) {
				continue;
			}
			$before = $this->broken_of( $this->issues->get( (int) $post->ID ), $kinds );
			$after  = $this->broken_of( array( 'issues' => $this->scanner->scan_post( $post ) ), $kinds );
			++$checked;
			if ( array_diff( $after, $before ) ) {
				$broken[] = (int) $post->ID;
			}
		}

		$entry = array(
			'key'     => $key,
			'name'    => $provider['name'],
			'type'    => $provider['type'],
			'from'    => $from,
			'to'      => $to,
			'time'    => time(),
			'blocks'  => count( $blocks ),
			'total'   => (int) $found['total'],
			'checked' => $checked,
			'broken'  => array_slice( $broken, 0, self::KEEP ),
		);

		/**
		 * Fires after the posts that use an updated plugin's or theme's blocks were checked.
		 *
		 * @param string $key   Provider key, such as `plugin:acme/acme.php`.
		 * @param array  $entry key, name, type, from, to, time, blocks, total (posts that use its blocks), checked, broken (IDs of posts with a block that broke).
		 */
		do_action( 'block_doctor_update_checked', $key, $entry );

		return $entry;
	}

	/**
	 * The broken issues of a stored record as `kind|path` strings.
	 *
	 * @param array|null $record Record with `issues`.
	 * @param string[]   $kinds  Kinds that count as broken.
	 * @return string[]
	 */
	private function broken_of( ?array $record, array $kinds ): array {
		$found = array();
		foreach ( (array) ( $record['issues'] ?? array() ) as $issue ) {
			if ( in_array( $issue['kind'], $kinds, true ) ) {
				$found[] = $issue['kind'] . '|' . implode( '.', (array) $issue['path'] );
			}
		}

		return $found;
	}

	/**
	 * Whether a post still has a broken block.
	 *
	 * @param int $id Post.
	 * @return bool
	 */
	private function still_broken( int $id ): bool {
		$kinds = array_keys( array_filter( wp_list_pluck( $this->config->issue_kinds(), 'broken' ) ) );

		return (bool) $this->broken_of( $this->issues->get( $id ), $kinds );
	}

	/**
	 * Providers with blocks, their versions and block types.
	 *
	 * @return array<string, array{provider: array, version: string, blocks: string[]}>
	 */
	private function current(): array {
		$current = array();
		foreach ( $this->providers->groups() as $key => $group ) {
			$version = $this->providers->version( $group['provider'] );
			if ( '' !== $version ) {
				$current[ $key ] = array(
					'provider' => $group['provider'],
					'version'  => $version,
					'blocks'   => $group['blocks'],
				);
			}
		}

		return $current;
	}

	/**
	 * Stores the versions seen now, without checking anything.
	 */
	private function snapshot(): void {
		$this->providers->remember();
		$versions = array();
		foreach ( $this->current() as $key => $info ) {
			$versions[ $key ] = $info['version'];
		}
		update_option( self::VERSIONS, $versions, false );
	}

	/**
	 * The stored versions.
	 *
	 * @return array<string, string>
	 */
	private function versions(): array {
		$value = get_option( self::VERSIONS, array() );

		return is_array( $value ) ? array_map( 'strval', $value ) : array();
	}

	/**
	 * The stored updates, each with every field set.
	 *
	 * @return array<string, array>
	 */
	private function stored(): array {
		$value  = get_option( self::UPDATED, array() );
		$stored = array();
		foreach ( is_array( $value ) ? $value : array() as $key => $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$entry          += array(
				'key'     => (string) $key,
				'name'    => (string) $key,
				'type'    => 'plugin',
				'from'    => '',
				'to'      => '',
				'time'    => 0,
				'blocks'  => 0,
				'total'   => 0,
				'checked' => 0,
				'broken'  => array(),
			);
			$entry['broken'] = array_map( 'intval', (array) $entry['broken'] );

			$stored[ (string) $key ] = $entry;
		}

		return $stored;
	}
}
