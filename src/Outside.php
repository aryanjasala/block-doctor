<?php
/**
 * Posts written outside the editor.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers the posts written by the REST API, an application password,
 * WP-CLI, WP-Cron, an importer or XML-RPC, and checks them.
 *
 * Saving a post only notes its ID, a hash of its content, where the write came
 * from and who made it. Everything noted in one request is stored once, when
 * the request ends. A cron event a minute later runs the server checks. Block
 * validity needs the block editor's JavaScript, so that half runs the next time
 * someone opens Tools > Block Doctor. Nothing here ever changes a post.
 *
 * The queue is one option that is not autoloaded:
 * `array( 'posts' => array( post ID => array( 'h', 's', 'u', 't', 'php', 'js' ) ), 'dropped' => int )`.
 */
final class Outside implements Service {

	public const OPTION = 'block_doctor_outside_queue';

	public const LOCK = 'block_doctor_outside_lock';

	public const CRON = 'block_doctor_outside_check';

	/**
	 * Server findings that need the browser to confirm them: PHP cannot see blocks that only JavaScript registers.
	 */
	private const BROWSER_ONLY = array( 'missing' );

	/**
	 * Defaults and limits.
	 *
	 * @var Config
	 */
	private Config $config;

	/**
	 * Finds the posts.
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
	 * Scans.
	 *
	 * @var Scanner
	 */
	private Scanner $scanner;

	/**
	 * Server checks.
	 *
	 * @var Checks
	 */
	private Checks $checks;

	/**
	 * What this request changed, per site: blog ID => post ID => entry, or null to take the post out.
	 *
	 * @var array<int, array<int, array|null>>
	 */
	private array $pending = array();

	/**
	 * Whether flush() is waiting for the end of the request.
	 *
	 * @var bool
	 */
	private bool $hooked = false;

	/**
	 * Sets up the queue.
	 *
	 * @param Config  $config  Defaults and limits.
	 * @param Posts   $posts   Finds the posts.
	 * @param Issues  $issues  Stored results.
	 * @param Scanner $scanner Scans.
	 * @param Checks  $checks  Server checks.
	 */
	public function __construct( Config $config, Posts $posts, Issues $issues, Scanner $scanner, Checks $checks ) {
		$this->config  = $config;
		$this->posts   = $posts;
		$this->issues  = $issues;
		$this->scanner = $scanner;
		$this->checks  = $checks;
	}

	/**
	 * Watches saves, runs the checks and answers privacy requests.
	 */
	public function register(): void {
		// After terms and meta, and with the post as it was, so an unchanged save costs one string comparison.
		add_action( 'wp_after_insert_post', array( $this, 'on_save' ), 30, 4 );
		add_action( 'trashed_post', array( $this, 'forget' ) );
		add_action( 'deleted_post', array( $this, 'forget' ) );
		add_action( self::CRON, array( $this, 'run_cron' ) );
		add_action( 'block_doctor_post_browser_checked', array( $this, 'browser_checked' ) );
		add_action( 'admin_init', array( $this, 'privacy_policy' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'erasers' ) );
		$this->issues->outside_view( array( $this, 'problem_ids' ) );
	}

	/**
	 * Notes a write from outside the editor, or takes a post out once a person saved it.
	 *
	 * @param int           $post_id Post.
	 * @param \WP_Post|null $post    Post as saved.
	 * @param bool          $update  Whether it existed before.
	 * @param \WP_Post|null $before  Post as it was.
	 */
	public function on_save( $post_id, $post = null, $update = false, $before = null ): void {
		$post_id = (int) $post_id;
		if ( ! $post instanceof \WP_Post || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_installing() || ! $this->posts->is_scanned( $post ) ) {
			return;
		}

		$context = $this->context();
		$old     = $before instanceof \WP_Post ? (string) $before->post_content : '';
		$changed = (string) $post->post_content !== $old;
		$source  = Fixer::writing() ? '' : self::classify( $context );

		if ( '' !== $source && ! $changed ) {
			return;
		}
		/**
		 * Filters where a write came from. Return an empty string to treat it as written by a person, or a name of
		 * your own to queue a write Block Doctor would not.
		 *
		 * @param string $source  `rest`, `app-password`, `cli`, `cron`, `import`, `xmlrpc`, or '' for the editor and wp-admin.
		 * @param int    $post_id Post.
		 */
		$source = sanitize_key( (string) apply_filters( 'block_doctor_outside_source', $source, $post_id ) );

		if ( '' === $source ) {
			// Only a person takes a post off the list: not a view counter or another plugin saving on the front end.
			if ( Fixer::writing() || ( get_current_user_id() > 0 && ( $context['admin'] || $context['editor'] ) ) ) {
				$this->note( $post_id, null );
			}
			return;
		}
		if ( ! $changed ) {
			return;
		}

		$this->note(
			$post_id,
			array(
				'h'   => md5( (string) $post->post_content ),
				's'   => $source,
				'u'   => (int) get_current_user_id(),
				't'   => time(),
				'php' => false,
				'js'  => false,
			)
		);
	}

	/**
	 * Takes a trashed or deleted post out.
	 *
	 * @param int $post_id Post.
	 */
	public function forget( $post_id ): void {
		$this->note( (int) $post_id, null );
	}

	/**
	 * Where a write came from. An empty string is the block editor, the Site Editor or wp-admin.
	 *
	 * @param array{import: bool, cli: bool, xmlrpc: bool, cron: bool, app_password: bool, rest: bool, editor: bool, admin: bool} $context What the request is.
	 * @return string
	 */
	public static function classify( array $context ): string {
		foreach ( array(
			'import'       => 'import',
			'cli'          => 'cli',
			'xmlrpc'       => 'xmlrpc',
			'cron'         => 'cron',
			'app_password' => 'app-password',
		) as $flag => $source ) {
			if ( ! empty( $context[ $flag ] ) ) {
				return $source;
			}
		}

		// The block editor saves through REST too: it signs in with the login cookie and sends the REST nonce.
		return ! empty( $context['rest'] ) && empty( $context['editor'] ) ? 'rest' : '';
	}

	/**
	 * What this request is.
	 *
	 * @return array{import: bool, cli: bool, xmlrpc: bool, cron: bool, app_password: bool, rest: bool, editor: bool, admin: bool}
	 */
	private function context(): array {
		$rest  = defined( 'REST_REQUEST' ) && REST_REQUEST;
		$nonce = '';
		if ( $rest ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read only to verify it, on the next line.
			if ( isset( $_SERVER['HTTP_X_WP_NONCE'] ) ) {
				$nonce = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] ) );
			} elseif ( isset( $_REQUEST['_wpnonce'] ) ) {
				$nonce = sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) );
			}
			// phpcs:enable
		}

		return array(
			'import'       => defined( 'WP_IMPORTING' ) && WP_IMPORTING,
			'cli'          => defined( 'WP_CLI' ) && WP_CLI,
			'xmlrpc'       => defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST,
			'cron'         => wp_doing_cron(),
			'app_password' => $rest && did_action( 'application_password_did_authenticate' ) > 0,
			'rest'         => $rest,
			'editor'       => $rest && '' !== $nonce && false !== wp_verify_nonce( $nonce, 'wp_rest' ),
			'admin'        => is_admin(),
		);
	}

	/**
	 * Keeps a change until the request ends. The newest write to a post wins.
	 *
	 * @param int        $post_id Post.
	 * @param array|null $entry   Entry, or null to take the post out.
	 */
	private function note( int $post_id, ?array $entry ): void {
		$this->pending[ get_current_blog_id() ][ $post_id ] = $entry;
		if ( ! $this->hooked ) {
			$this->hooked = true;
			add_action( 'shutdown', array( $this, 'flush' ) );
		}
	}

	/**
	 * Stores what this request noted, once per site.
	 */
	public function flush(): void {
		$pending       = $this->pending;
		$this->pending = array();

		foreach ( $pending as $blog => $changes ) {
			$switched = is_multisite() && get_current_blog_id() !== (int) $blog;
			if ( $switched ) {
				switch_to_blog( (int) $blog );
			}
			$this->store( $changes );
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Merges changes into one site's queue.
	 *
	 * @param array<int, array|null> $changes Post ID => entry or null.
	 */
	private function store( array $changes ): void {
		$added = array_filter( $changes );
		// Most saves are a person's, of a post that was never queued: one read, and no write.
		if ( ! $added && ! array_intersect_key( $changes, $this->read()['posts'] ) ) {
			return;
		}

		$queue = $this->mutate(
			static function ( array $queue ) use ( $changes ): array {
				foreach ( $changes as $id => $entry ) {
					unset( $queue['posts'][ $id ] );
					if ( $entry ) {
						$queue['posts'][ $id ] = $entry;
					}
				}
				return $queue;
			}
		);

		if ( ! $added ) {
			return;
		}
		foreach ( array_intersect_key( $added, $queue['posts'] ) as $id => $entry ) {
			/**
			 * Fires after a post written outside the editor was added to the queue.
			 *
			 * @param int    $post_id Post.
			 * @param string $source  Where the write came from.
			 * @param int    $user_id Who made it, 0 for nobody.
			 */
			do_action( 'block_doctor_outside_queued', (int) $id, $entry['s'], $entry['u'] );
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON );
		}
	}

	/**
	 * The queue, without entries past their time.
	 *
	 * @return array{posts: array<int, array>, dropped: int}
	 */
	public function read(): array {
		$queue  = get_option( self::OPTION, array() );
		$posts  = isset( $queue['posts'] ) && is_array( $queue['posts'] ) ? $queue['posts'] : array();
		$oldest = time() - $this->config->outside_keep_days() * DAY_IN_SECONDS;

		return array(
			'posts'   => array_filter( $posts, static fn( $entry ): bool => is_array( $entry ) && (int) ( $entry['t'] ?? 0 ) >= $oldest ),
			'dropped' => (int) ( $queue['dropped'] ?? 0 ),
		);
	}

	/**
	 * Changes the queue while holding a short lock, so two requests writing at once do not lose entries.
	 *
	 * @param callable $change Gets the queue, returns it changed.
	 * @return array The queue as stored.
	 */
	private function mutate( callable $change ): array {
		$locked = $this->lock();
		wp_cache_delete( self::OPTION, 'options' );
		$queue = $change( $this->read() );

		$limit = $this->config->outside_queue_limit();
		if ( count( $queue['posts'] ) > $limit ) {
			// Oldest first out.
			uasort( $queue['posts'], static fn( array $a, array $b ): int => (int) $a['t'] <=> (int) $b['t'] );
			$queue['dropped'] += count( $queue['posts'] ) - $limit;
			$queue['posts']    = array_slice( $queue['posts'], -$limit, null, true );
		}

		if ( $queue['posts'] ) {
			update_option( self::OPTION, $queue, false );
		} else {
			delete_option( self::OPTION );
		}
		if ( $locked ) {
			delete_option( self::LOCK );
		}

		return $queue;
	}

	/**
	 * Takes the lock, waiting up to a fifth of a second. A lock older than 10 seconds was left behind.
	 *
	 * @return bool Whether this request holds it. Without it the write still happens.
	 */
	private function lock(): bool {
		global $wpdb;

		if ( ! isset( $wpdb->options ) ) {
			return false;
		}
		for ( $try = 0; $try < 20; $try++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic insert is the lock, as in WP_Upgrader::create_lock().
			if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::LOCK, (string) time() ) ) ) {
				wp_cache_delete( self::LOCK, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				return true;
			}
			// Another request holds it: read its age from the database, not from a cached "no such option".
			wp_cache_delete( self::LOCK, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			if ( (int) get_option( self::LOCK, 0 ) < time() - 10 ) {
				delete_option( self::LOCK );
			}
			usleep( 10000 );
		}

		return false;
	}

	/**
	 * WP-Cron: runs the server checks on queued posts until the time limit, then schedules the rest.
	 */
	public function run_cron(): void {
		$until = microtime( true ) + $this->config->cron_time_limit();
		$size  = $this->config->batch_size();
		do {
			$waiting = array_keys( array_filter( $this->read()['posts'], static fn( array $entry ): bool => empty( $entry['php'] ) ) );
			$this->check( array_slice( $waiting, 0, $size ) );
			$more = count( $waiting ) > $size;
		} while ( $more && microtime( true ) < $until );

		if ( $more ) {
			wp_schedule_single_event( time(), self::CRON );
		}
	}

	/**
	 * Runs the server checks on queued posts and stores what they find.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, array> Issues now stored, by post ID, for the posts that have any.
	 */
	public function check( array $ids ): array {
		$found = array();
		$done  = array();
		if ( ! $ids ) {
			return $found;
		}

		$this->issues->batch(
			function () use ( $ids, &$found, &$done ): void {
				foreach ( $ids as $id ) {
					$post = get_post( (int) $id );
					if ( ! $post || ! $this->posts->is_scanned( $post ) ) {
						$done[ (int) $id ] = null;
						continue;
					}
					$server = array_values(
						array_filter(
							$this->checks->run( $post ),
							static fn( array $issue ): bool => ! in_array( $issue['kind'] ?? '', self::BROWSER_ONLY, true )
						)
					);
					$stored = $this->issues->save( $post, array( 'server' => $server ), md5( $post->post_content ) );

					$done[ (int) $id ] = md5( $post->post_content );
					if ( $stored ) {
						$found[ (int) $id ] = $stored;
					}
					/**
					 * Fires after the server checks looked at a post written outside the editor.
					 *
					 * @param int   $post_id Post.
					 * @param array $issues  Every issue now stored for the post, empty when none was found.
					 */
					do_action( 'block_doctor_outside_checked', (int) $id, $stored );
				}
			}
		);

		$this->mutate(
			static function ( array $queue ) use ( $done ): array {
				foreach ( $done as $id => $hash ) {
					if ( null === $hash ) {
						unset( $queue['posts'][ $id ] );
					} elseif ( isset( $queue['posts'][ $id ] ) ) {
						$queue['posts'][ $id ]['php'] = true;
						$queue['posts'][ $id ]['h']   = $hash;
					}
				}
				return $queue;
			}
		);

		return $found;
	}

	/**
	 * Marks a queued post as checked in the browser, which covers the server checks too.
	 *
	 * @param int $post_id Post.
	 */
	public function browser_checked( $post_id ): void {
		$this->mark_browser( array( (int) $post_id ) );
	}

	/**
	 * Stores one batch of browser results for queued posts.
	 *
	 * @param array $results `id`, `hash`, `issues` per post, or `id` and `skip` for one a filter left out.
	 */
	public function browser_results( array $results ): void {
		$skipped = array();
		$this->issues->batch(
			function () use ( $results, &$skipped ): void {
				$queued = $this->read()['posts'];
				foreach ( $results as $result ) {
					$id   = (int) ( is_array( $result ) ? ( $result['id'] ?? 0 ) : 0 );
					$post = isset( $queued[ $id ] ) ? get_post( $id ) : null;
					if ( ! $post || ! current_user_can( 'edit_post', $id ) ) {
						continue;
					}
					if ( ! empty( $result['skip'] ) || ! $this->posts->is_scanned( $post ) ) {
						$skipped[] = $id;
						continue;
					}
					$this->scanner->scan_post( $post, (array) ( $result['issues'] ?? array() ), (string) ( $result['hash'] ?? '' ) );
				}
			}
		);
		$this->mark_browser( $skipped );
	}

	/**
	 * Notes that the browser has nothing left to do for some posts.
	 *
	 * @param int[] $ids Post IDs.
	 */
	private function mark_browser( array $ids ): void {
		if ( ! array_intersect( $ids, array_keys( $this->read()['posts'] ) ) ) {
			return;
		}
		$this->mutate(
			static function ( array $queue ) use ( $ids ): array {
				foreach ( $ids as $id ) {
					if ( isset( $queue['posts'][ $id ] ) ) {
						$queue['posts'][ $id ]['php'] = true;
						$queue['posts'][ $id ]['js']  = true;
					}
				}
				return $queue;
			}
		);
	}

	/**
	 * Queued posts the current user may edit. Without a user (WP-CLI, WP-Cron), all of them.
	 *
	 * @return array<int, array> Entries by post ID, newest last.
	 */
	public function entries(): array {
		$posts = $this->read()['posts'];
		if ( ! get_current_user_id() ) {
			return $posts;
		}

		return array_intersect_key( $posts, array_flip( $this->issues->editable( array_keys( $posts ) ) ) );
	}

	/**
	 * Whether a post's stored issues count as a problem.
	 *
	 * Broken kinds do. So does plain HTML with no blocks, unless the post type does not use the block editor, as on a
	 * Classic Editor site. Outdated and hidden blocks do not: they work. Neither does a deleted attachment: patterns
	 * ship with image IDs that never existed on this site, and the block still shows its file. The report lists it.
	 *
	 * @param array{type: string, kinds: array<string, int>} $entry Index entry of the post.
	 * @return bool
	 */
	private function is_problem( array $entry ): bool {
		$kinds = $this->config->issue_kinds();
		foreach ( array_keys( $entry['kinds'] ) as $kind ) {
			if ( 'missing-media' === $kind ) {
				continue;
			}
			if ( ! empty( $kinds[ $kind ]['broken'] ) || ( 'classic' === $kind && self::uses_block_editor( $entry['type'] ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a post type is edited in the block editor.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	private static function uses_block_editor( string $post_type ): bool {
		if ( ! function_exists( 'use_block_editor_for_post_type' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}

		// Patterns and templates are blocks by definition.
		return 0 === strpos( $post_type, 'wp_' ) || use_block_editor_for_post_type( $post_type );
	}

	/**
	 * Queued posts that have a problem and the current user may edit.
	 *
	 * @return int[]
	 */
	public function problem_ids(): array {
		$index = $this->issues->index();
		$ids   = array();
		foreach ( array_keys( $this->entries() ) as $id ) {
			if ( isset( $index[ $id ] ) && $this->is_problem( $index[ $id ] ) ) {
				$ids[] = (int) $id;
			}
		}

		return $ids;
	}

	/**
	 * What the card, Site Health and WP-CLI say, for the current user.
	 *
	 * @return array{total: int, problems: int, waiting: int[], since: int, dropped: int}
	 */
	public function summary(): array {
		$entries = $this->entries();
		$times   = array_map( static fn( array $entry ): int => (int) $entry['t'], $entries );

		return array(
			'total'    => count( $entries ),
			'problems' => count( $this->problem_ids() ),
			// Still to be checked in the browser.
			'waiting'  => array_keys( array_filter( $entries, static fn( array $entry ): bool => empty( $entry['js'] ) ) ),
			'since'    => $times ? min( $times ) : 0,
			'dropped'  => $this->read()['dropped'],
		);
	}

	/**
	 * The card on Tools > Block Doctor: its sentences and the posts the browser still has to check.
	 *
	 * @return array{total: int, problems: int, waiting: int[], headline: string, result: string, dropped: string}
	 */
	public function card(): array {
		$summary = $this->summary();
		$total   = $summary['total'];
		$card    = array(
			'total'    => $total,
			'problems' => $summary['problems'],
			'waiting'  => array_map( 'intval', $summary['waiting'] ),
			'headline' => '',
			'result'   => '',
			'dropped'  => '',
		);
		if ( ! $total ) {
			return $card;
		}

		/* translators: 1: number of posts, 2: since when, such as today, Friday or March 3. */
		$card['headline'] = sprintf( _n( '%1$s post was written outside the editor since %2$s.', '%1$s posts were written outside the editor since %2$s.', $total, 'block-doctor' ), number_format_i18n( $total ), self::since( $summary['since'] ) );
		if ( $summary['problems'] ) {
			/* translators: %s: number of posts. */
			$card['result'] = sprintf( _n( '%s has a problem.', '%s have a problem.', $summary['problems'], 'block-doctor' ), number_format_i18n( $summary['problems'] ) );
		} else {
			$card['result'] = $card['waiting'] ? __( 'No problem found so far.', 'block-doctor' ) : __( 'No problem found.', 'block-doctor' );
		}
		if ( $summary['dropped'] ) {
			/* translators: %s: number of posts. */
			$card['dropped'] = sprintf( _n( '%s older post was dropped from this list because it was full.', '%s older posts were dropped from this list because it was full.', $summary['dropped'], 'block-doctor' ), number_format_i18n( $summary['dropped'] ) );
		}

		return $card;
	}

	/**
	 * A day, the way it is said: today, a weekday name within the last week, a date before that.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	private static function since( int $time ): string {
		if ( wp_date( 'Y-m-d', $time ) === wp_date( 'Y-m-d' ) ) {
			return __( 'today', 'block-doctor' );
		}

		return (string) wp_date( time() - $time < 6 * DAY_IN_SECONDS ? 'l' : (string) get_option( 'date_format', 'F j, Y' ), $time );
	}

	/**
	 * "Written by the REST API, by Mia, 2 hours ago".
	 *
	 * @param array $entry Queue entry.
	 * @return string
	 */
	public static function written( array $entry ): string {
		$labels = array(
			'rest'         => __( 'the REST API', 'block-doctor' ),
			'app-password' => __( 'an application password', 'block-doctor' ),
			'cli'          => __( 'WP-CLI', 'block-doctor' ),
			'cron'         => __( 'a scheduled task', 'block-doctor' ),
			'import'       => __( 'an import', 'block-doctor' ),
			'xmlrpc'       => __( 'XML-RPC', 'block-doctor' ),
		);
		$source = (string) $entry['s'];
		$from   = $labels[ $source ] ?? $source;
		$user   = ! empty( $entry['u'] ) ? get_userdata( (int) $entry['u'] ) : false;
		$ago    = human_time_diff( (int) $entry['t'] );

		if ( $user ) {
			/* translators: 1: where the write came from, such as the REST API, 2: user name, 3: time, such as 2 hours. */
			return sprintf( __( 'Written by %1$s, by %2$s, %3$s ago', 'block-doctor' ), $from, $user->display_name, $ago );
		}

		/* translators: 1: where the write came from, such as WP-CLI, 2: time, such as 2 hours. */
		return sprintf( __( 'Written by %1$s, %2$s ago', 'block-doctor' ), $from, $ago );
	}

	/**
	 * Suggests text for the site's privacy policy.
	 */
	public function privacy_policy(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				__( 'Block Doctor', 'block-doctor' ),
				'<p>' . esc_html__( 'When a post is written outside the editor, for example through the REST API or an import, Block Doctor keeps the user ID of the account that wrote it, with the post ID and the time, for up to 30 days. It is not sent anywhere.', 'block-doctor' ) . '</p>'
			);
		}
	}

	/**
	 * Adds the exporter.
	 *
	 * @param mixed $exporters Exporters.
	 * @return mixed
	 */
	public function exporters( $exporters ) {
		if ( is_array( $exporters ) ) {
			$exporters['block-doctor'] = array(
				'exporter_friendly_name' => __( 'Block Doctor', 'block-doctor' ),
				'callback'               => array( $this, 'export' ),
			);
		}

		return $exporters;
	}

	/**
	 * Adds the eraser.
	 *
	 * @param mixed $erasers Erasers.
	 * @return mixed
	 */
	public function erasers( $erasers ) {
		if ( is_array( $erasers ) ) {
			$erasers['block-doctor'] = array(
				'eraser_friendly_name' => __( 'Block Doctor', 'block-doctor' ),
				'callback'             => array( $this, 'erase' ),
			);
		}

		return $erasers;
	}

	/**
	 * The queued writes of one person.
	 *
	 * @param string $email Email address.
	 * @return array{data: array[], done: bool}
	 */
	public function export( $email ): array {
		$user = get_user_by( 'email', (string) $email );
		$data = array();
		foreach ( $user ? $this->read()['posts'] : array() as $id => $entry ) {
			if ( (int) $entry['u'] !== (int) $user->ID ) {
				continue;
			}
			$data[] = array(
				'group_id'    => 'block-doctor-outside',
				'group_label' => __( 'Block Doctor: posts written outside the editor', 'block-doctor' ),
				'item_id'     => 'block-doctor-outside-' . (int) $id,
				'data'        => array(
					array(
						'name'  => __( 'Post ID', 'block-doctor' ),
						'value' => (int) $id,
					),
					array(
						'name'  => __( 'Written with', 'block-doctor' ),
						'value' => (string) $entry['s'],
					),
					array(
						'name'  => __( 'Time (UTC)', 'block-doctor' ),
						'value' => gmdate( 'Y-m-d H:i:s', (int) $entry['t'] ),
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Takes a person's ID off the queued writes. The posts stay queued, so they are still checked.
	 *
	 * @param string $email Email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public function erase( $email ): array {
		$user    = get_user_by( 'email', (string) $email );
		$removed = false;
		if ( $user && in_array( (int) $user->ID, array_map( 'intval', array_column( $this->read()['posts'], 'u' ) ), true ) ) {
			$id      = (int) $user->ID;
			$removed = true;
			$this->mutate(
				static function ( array $queue ) use ( $id ): array {
					foreach ( $queue['posts'] as $post => $entry ) {
						if ( (int) $entry['u'] === $id ) {
							$queue['posts'][ $post ]['u'] = 0;
						}
					}
					return $queue;
				}
			);
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
