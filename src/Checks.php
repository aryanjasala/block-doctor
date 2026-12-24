<?php
/**
 * Server-side checks.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor;

defined( 'ABSPATH' ) || exit;

/**
 * What PHP can find in a post on its own, without the block editor:
 * unregistered block types, classic content, posts emptied since a revision
 * with blocks, and references to deleted synced patterns, navigation menus
 * and media. Whether a block's markup is valid is only known in the
 * editor's JavaScript, so that is the browser scan's job.
 */
final class Checks {

	/**
	 * Option with the block types the browser registered at the last browser scan.
	 */
	public const JS_BLOCKS = 'block_doctor_js_blocks';

	/**
	 * Blocks that point at an attachment, and the attribute that holds its ID.
	 */
	private const MEDIA = array(
		'core/image'      => 'id',
		'core/cover'      => 'id',
		'core/video'      => 'id',
		'core/audio'      => 'id',
		'core/file'       => 'id',
		'core/media-text' => 'mediaId',
	);

	/**
	 * A block delimiter, as core's block parser reads it (WP_Block_Parser::next_token()).
	 */
	private const DELIMITER = '/<!--\\s+(?P<closer>\\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\\/)?(?P<name>[a-z][a-z0-9_-]*)\\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\\s+\\/?-->).)*+)?}\\s+)?(?P<void>\\/)?-->/s';

	/**
	 * The most broken comments listed for one post.
	 */
	private const DELIMITER_LIMIT = 20;

	/**
	 * Defaults, for the date format of messages.
	 *
	 * @var Config
	 */
	private Config $config;

	/**
	 * Sets up the checks.
	 *
	 * @param Config|null $config Defaults.
	 */
	public function __construct( ?Config $config = null ) {
		$this->config = $config ?? new Config();
	}

	/**
	 * Every check, by name.
	 *
	 * @return array<string, callable> Each takes ( WP_Post $post, array $blocks ) and returns a list of issues.
	 */
	public function all(): array {
		$checks = array(
			'missing'        => array( $this, 'check_missing' ),
			'classic'        => array( $this, 'check_classic' ),
			'empty'          => array( $this, 'check_empty' ),
			'pattern-ref'    => array( $this, 'check_patterns' ),
			'navigation-ref' => array( $this, 'check_navigation' ),
			'missing-media'  => array( $this, 'check_media' ),
			'hidden'         => array( $this, 'check_hidden' ),
			'comments'       => array( $this, 'check_comments' ),
		);

		/**
		 * Filters the server-side checks. Add your own, or remove one.
		 *
		 * A check is a callable that gets the post and its blocks from parse_blocks(), and returns a list of issues,
		 * each with `kind`, `path` (block position from 0, one number per level), `name` and `message`.
		 * A new kind also needs an entry in `block_doctor_issue_kinds`, or its issues are dropped.
		 *
		 * @param array<string, callable> $checks Checks by name.
		 */
		$filtered = (array) apply_filters( 'block_doctor_server_checks', $checks );

		return array_filter( $filtered, 'is_callable' );
	}

	/**
	 * Runs every check on a post.
	 *
	 * @param \WP_Post $post Post.
	 * @return array[] Issues.
	 */
	public function run( \WP_Post $post ): array {
		$blocks = parse_blocks( $post->post_content );
		$issues = array();

		foreach ( $this->all() as $name => $check ) {
			try {
				$found = call_user_func( $check, $post, $blocks );
			} catch ( \Throwable $error ) {
				// Say so, instead of storing the post as clean.
				$issues[] = array(
					'kind'    => 'error',
					'path'    => array( 0 ),
					'name'    => '',
					/* translators: %s: name of the check, such as missing-media. */
					'message' => sprintf( __( 'The %s check stopped with an error, so this post was not fully checked.', 'block-doctor' ), (string) $name ),
					'detail'  => $error->getMessage(),
				);
				continue;
			}
			foreach ( (array) $found as $issue ) {
				if ( is_array( $issue ) ) {
					$issues[] = $issue;
				}
			}
		}

		return $issues;
	}

	/**
	 * Block types that are registered neither in PHP nor, at the last browser scan, in JavaScript.
	 *
	 * @param \WP_Post $post   Post.
	 * @param array    $blocks Parsed blocks.
	 * @return array[]
	 */
	public function check_missing( \WP_Post $post, array $blocks ): array {
		$registry = \WP_Block_Type_Registry::get_instance();
		$browser  = array_flip( (array) get_option( self::JS_BLOCKS, array() ) );
		$issues   = array();

		self::walk(
			$blocks,
			static function ( array $block, array $path ) use ( $registry, $browser, &$issues ): bool {
				$name = (string) $block['blockName'];
				if ( '' === $name || $registry->is_registered( $name ) || isset( $browser[ $name ] ) ) {
					return true;
				}
				$issues[] = array(
					'kind'    => 'missing',
					'path'    => $path,
					'name'    => $name,
					/* translators: %s: block name, such as acme/widget. */
					'message' => sprintf( __( 'Block type %s is not registered. Its plugin may be inactive or deleted.', 'block-doctor' ), $name ),
					'excerpt' => self::excerpt( (string) $block['innerHTML'] ),
				);
				// The editor keeps an unregistered block whole, with whatever is inside it.
				return false;
			}
		);

		return $issues;
	}

	/**
	 * Content outside blocks: a whole classic post, or HTML between blocks.
	 *
	 * @param \WP_Post $post   Post.
	 * @param array    $blocks Parsed blocks.
	 * @return array[]
	 */
	public function check_classic( \WP_Post $post, array $blocks ): array {
		$issues   = array();
		$position = 0;
		$named    = count( array_filter( wp_list_pluck( $blocks, 'blockName' ) ) );

		foreach ( $blocks as $block ) {
			$html = trim( (string) $block['innerHTML'] );
			if ( null !== $block['blockName'] || '' !== $html ) {
				if ( null === $block['blockName'] ) {
					$issues[] = array(
						'kind'    => 'classic',
						'path'    => array( $position ),
						'name'    => 'core/freeform',
						'message' => $named
							/* translators: %s: start of the text. */
							? sprintf( __( 'Classic content between blocks: "%s"', 'block-doctor' ), self::excerpt( $html ) )
							: __( 'The whole post is classic content, with no blocks.', 'block-doctor' ),
					);
				}
				++$position;
			}
		}

		return $issues;
	}

	/**
	 * A post that is empty now, while a recent revision had blocks.
	 *
	 * @param \WP_Post $post   Post.
	 * @param array    $blocks Parsed blocks.
	 * @return array[]
	 */
	public function check_empty( \WP_Post $post, array $blocks ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Every check gets the same arguments.
		if ( '' !== trim( $post->post_content ) || ! post_type_supports( $post->post_type, 'revisions' ) ) {
			return array();
		}

		foreach ( wp_get_post_revisions( $post->ID, array( 'posts_per_page' => 5 ) ) as $revision ) {
			if ( ! has_blocks( $revision->post_content ) ) {
				continue;
			}
			$count = count( array_filter( wp_list_pluck( parse_blocks( $revision->post_content ), 'blockName' ) ) );

			return array(
				array(
					'kind'    => 'empty',
					'path'    => array( 0 ),
					'name'    => '',
					'message' => sprintf(
						/* translators: 1: date, 2: number of blocks. */
						_n( 'The post is empty, but the revision from %1$s had %2$s block.', 'The post is empty, but the revision from %1$s had %2$s blocks.', $count, 'block-doctor' ),
						mysql2date( $this->config->date_format(), $revision->post_date ),
						number_format_i18n( $count )
					),
				),
			);
		}

		return array();
	}

	/**
	 * Synced pattern blocks whose pattern is gone.
	 *
	 * @param \WP_Post $post   Post.
	 * @param array    $blocks Parsed blocks.
	 * @return array[]
	 */
	public function check_patterns( \WP_Post $post, array $blocks ): array {
		return $this->references(
			$blocks,
			'core/block',
			'wp_block',
			'pattern-ref',
			/* translators: %d: post ID of the pattern. */
			__( 'The synced pattern #%d this block shows was deleted, so it renders nothing.', 'block-doctor' )
		);
	}

	/**
	 * Navigation blocks whose menu is gone.
	 *
	 * @param \WP_Post $post   Post.
	 * @param array    $blocks Parsed blocks.
	 * @return array[]
	 */
	public function check_navigation( \WP_Post $post, array $blocks ): array {
		return $this->references(
			$blocks,
			'core/navigation',
			'wp_navigation',
			'navigation-ref',
			/* translators: %d: post ID of the menu. */
			__( 'The navigation menu #%d this block shows was deleted.', 'block-doctor' )
		);
	}

	/**
	 * Media blocks whose attachment is gone.
	 *
	 * @param \WP_Post $post   Post.
	 * @param array    $blocks Parsed blocks.
	 * @return array[]
	 */
	public function check_media( \WP_Post $post, array $blocks ): array {
		$found = array();
		self::walk(
			$blocks,
			static function ( array $block, array $path ) use ( &$found ): bool {
				$name = (string) $block['blockName'];
				if ( isset( self::MEDIA[ $name ] ) ) {
					$id = (int) ( $block['attrs'][ self::MEDIA[ $name ] ] ?? 0 );
					if ( $id > 0 ) {
						$found[] = array( $id, $path, $name, self::excerpt( (string) $block['innerHTML'] ) );
					}
				}
				return true;
			}
		);

		if ( $found && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_unique( array_column( $found, 0 ) ), false, false );
		}

		$issues = array();
		foreach ( $found as list( $id, $path, $name, $excerpt ) ) {
			$attachment = get_post( $id );
			if ( $attachment && 'attachment' === $attachment->post_type && 'trash' !== $attachment->post_status ) {
				continue;
			}
			$issues[] = array(
				'kind'    => 'missing-media',
				'path'    => $path,
				'name'    => $name,
				'excerpt' => $excerpt,
				/* translators: %d: attachment ID. */
				'message' => sprintf( __( 'Attachment #%d was deleted from the Media Library. The block may still show a copy of the file, or a broken one.', 'block-doctor' ), $id ),
			);
		}

		return $issues;
	}

	/**
	 * Blocks hidden with core's block visibility (WordPress 6.9): `metadata.blockVisibility`.
	 *
	 * `false` hides the block everywhere and WordPress leaves it out of the page. A list of screen sizes hides it with CSS
	 * only, so its HTML and text still reach every visitor and search engine.
	 *
	 * @param \WP_Post $post   Post.
	 * @param array    $blocks Parsed blocks.
	 * @return array[]
	 */
	public function check_hidden( \WP_Post $post, array $blocks ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Every check gets the same arguments.
		if ( false === strpos( $post->post_content, 'blockVisibility' ) ) {
			return array();
		}

		$issues = array();
		self::walk(
			$blocks,
			static function ( array $block, array $path ) use ( &$issues ): bool {
				$visibility = $block['attrs']['metadata']['blockVisibility'] ?? null;
				if ( null === $visibility ) {
					return true;
				}

				$sizes = array();
				if ( is_array( $visibility ) && isset( $visibility['viewport'] ) && is_array( $visibility['viewport'] ) ) {
					foreach ( $visibility['viewport'] as $size => $shown ) {
						if ( false === $shown ) {
							$sizes[] = sanitize_key( (string) $size );
						}
					}
				}
				if ( false !== $visibility && ! $sizes ) {
					return true;
				}

				$issues[] = array(
					'kind'    => 'hidden',
					'path'    => $path,
					'name'    => (string) $block['blockName'],
					'excerpt' => self::excerpt( (string) $block['innerHTML'] ),
					'message' => false === $visibility
						? __( 'Hidden on every screen. WordPress leaves the block out of the page, so visitors never receive its HTML.', 'block-doctor' )
						/* translators: %s: screen sizes, such as mobile, tablet. */
						: sprintf( __( 'Hidden on %s with CSS only. The text is still in the page HTML, so search engines and anyone who reads the source see it.', 'block-doctor' ), implode( ', ', $sizes ) ),
				);

				// What is inside is hidden with it.
				return false;
			}
		);

		return $issues;
	}

	/**
	 * Block comments that core reads differently from how they were written: never closed, closed by the comment of
	 * another block, closed without being opened, not readable as a block at all, or with settings that are not valid
	 * JSON. parse_blocks() hides every one of these, so the raw comments are compared with what it accepts.
	 *
	 * @param \WP_Post $post   Post.
	 * @param array    $blocks Parsed blocks.
	 * @return array[]
	 */
	public function check_comments( \WP_Post $post, array $blocks ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Every check gets the same arguments.
		$content = (string) $post->post_content;
		if ( false === strpos( $content, 'wp:' ) ) {
			return array();
		}
		if ( false === preg_match_all( self::DELIMITER, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			// The content is beyond PCRE's limits. Saying nothing is better than calling a healthy block broken.
			return array();
		}

		$issues = array();
		$broken = static function ( string $kind, array $path, string $name, string $message ) use ( &$issues ): void {
			if ( count( $issues ) < self::DELIMITER_LIMIT ) {
				$issues[] = array(
					'kind'    => $kind,
					'path'    => $path,
					'name'    => $name,
					'message' => $message,
				);
			}
		};

		// Comments that look like block comments but that core does not read as one.
		$spans = array();
		foreach ( $matches as $match ) {
			$spans[] = array( $match[0][1], $match[0][1] + strlen( $match[0][0] ) );
		}
		$unread = array();
		preg_match_all( '/<!--\s*\/?\s*wp:(?:[a-z0-9_-]+\/)?[a-z0-9_]+(?:-[a-z0-9_]+)*/i', $content, $loose, PREG_OFFSET_CAPTURE );
		$span = 0;
		foreach ( $loose[0] as list( $text, $offset ) ) {
			while ( isset( $spans[ $span ] ) && $spans[ $span ][1] <= $offset ) {
				++$span;
			}
			if ( isset( $spans[ $span ] ) && $spans[ $span ][0] <= $offset ) {
				continue;
			}
			$name     = self::full_name( (string) preg_replace( '/^<!--\s*\/?\s*wp:/i', '', $text ) );
			$unread[] = strtolower( $name );
			$broken(
				'broken-comment',
				array( count( $unread ) - 1 ),
				$name,
				/* translators: %s: start of the comment. */
				sprintf( __( 'WordPress does not read this comment as a block: "%s". Check the spaces, the lower case name, the settings and the end of the comment.', 'block-doctor' ), mb_substr( (string) preg_replace( '/\s+/', ' ', substr( $content, $offset, 200 ) ), 0, 60 ) )
			);
		}

		// Pairs openers with closers, the way the parser should have been able to.
		$stack = array();
		$next  = array( 0 );
		foreach ( $matches as $match ) {
			$name   = self::full_name( $match['namespace'][0] . $match['name'][0] );
			$closer = '' !== $match['closer'][0];

			if ( $closer ) {
				$top = $stack ? $stack[ count( $stack ) - 1 ] : null;
				if ( $top && $top['name'] === $name ) {
					array_pop( $stack );
					array_pop( $next );
					continue;
				}
				$open = array_keys( array_column( $stack, 'name' ), $name, true );
				if ( $open ) {
					$crossed = array_splice( $stack, (int) end( $open ) );
					array_splice( $next, count( $stack ) + 1 );
					/* translators: 1: block name, 2: block name. */
					$broken( 'broken-comment', $crossed[0]['path'], $name, sprintf( __( 'The comments of %1$s and %2$s cross: one closes before the block inside it does.', 'block-doctor' ), $name, $crossed[ count( $crossed ) - 1 ]['name'] ) );
				} elseif ( ! in_array( $name, $unread, true ) ) {
					$path = array_column( $stack, 'path' ) ? $stack[ count( $stack ) - 1 ]['path'] : array( max( 0, $next[0] - 1 ) );
					/* translators: %s: block name. */
					$broken( 'broken-comment', $path, $name, sprintf( __( 'A closing comment for %s has no opening comment, so WordPress reads the rest of the post wrongly.', 'block-doctor' ), $name ) );
				}
				continue;
			}

			$level = count( $stack );
			$path  = array_merge( $level ? $stack[ $level - 1 ]['path'] : array(), array( $next[ $level ] ) );
			++$next[ $level ];

			$attrs = trim( (string) ( $match['attrs'][0] ?? '' ) );
			if ( '' !== $attrs ) {
				json_decode( $attrs, true, 512, JSON_INVALID_UTF8_SUBSTITUTE );
				if ( JSON_ERROR_NONE !== json_last_error() ) {
					/* translators: 1: block name, 2: what is wrong, from PHP, such as Syntax error. */
					$broken( 'bad-attributes', $path, $name, sprintf( __( 'The settings of %1$s are not valid JSON (%2$s), so WordPress drops all of them.', 'block-doctor' ), $name, json_last_error_msg() ) );
				}
			}

			if ( '' === ( $match['void'][0] ?? '' ) ) {
				$stack[] = array(
					'name' => $name,
					'path' => $path,
				);
				$next[]  = 0;
			}
		}

		foreach ( $stack as $open ) {
			/* translators: %s: block name. */
			$broken( 'broken-comment', $open['path'], $open['name'], sprintf( __( 'The comment that opens %s is never closed, so WordPress does not know where the block ends.', 'block-doctor' ), $open['name'] ) );
		}

		return $issues;
	}

	/**
	 * A block name with the core namespace spelled out.
	 *
	 * @param string $name Name from a delimiter.
	 * @return string
	 */
	private static function full_name( string $name ): string {
		return false === strpos( $name, '/' ) ? 'core/' . $name : $name;
	}

	/**
	 * Blocks of one type whose `ref` points at a post that is missing, of another type, or in the trash.
	 *
	 * @param array  $blocks    Parsed blocks.
	 * @param string $name      Block name.
	 * @param string $post_type Post type the reference must be.
	 * @param string $kind      Issue kind.
	 * @param string $message   Message with %d for the ID.
	 * @return array[]
	 */
	private function references( array $blocks, string $name, string $post_type, string $kind, string $message ): array {
		$issues = array();
		self::walk(
			$blocks,
			static function ( array $block, array $path ) use ( $name, $post_type, $kind, $message, &$issues ): bool {
				if ( $name !== $block['blockName'] ) {
					return true;
				}
				$ref = (int) ( $block['attrs']['ref'] ?? 0 );
				if ( $ref <= 0 ) {
					return true;
				}
				$target = get_post( $ref );
				if ( ! $target || $post_type !== $target->post_type || 'trash' === $target->post_status ) {
					$issues[] = array(
						'kind'    => $kind,
						'path'    => $path,
						'name'    => $name,
						'message' => sprintf( $message, $ref ),
					);
				}
				return true;
			}
		);

		return $issues;
	}

	/**
	 * Visits every block with its path. Paths count real blocks only: blank lines between blocks are skipped.
	 *
	 * @param array    $blocks Parsed blocks.
	 * @param callable $visit  ( array $block, int[] $path ) => bool, false to skip the inner blocks.
	 * @param int[]    $prefix Path of the parent.
	 */
	public static function walk( array $blocks, callable $visit, array $prefix = array() ): void {
		$position = 0;
		foreach ( $blocks as $block ) {
			if ( null === $block['blockName'] && '' === trim( (string) $block['innerHTML'] ) ) {
				continue;
			}
			$path = array_merge( $prefix, array( $position++ ) );
			if ( null !== $block['blockName'] && $visit( $block, $path ) && ! empty( $block['innerBlocks'] ) ) {
				self::walk( $block['innerBlocks'], $visit, $path );
			}
		}
	}

	/**
	 * The start of some HTML as plain text.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function excerpt( string $html ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $html ) ) );

		return mb_strlen( $text ) > 60 ? mb_substr( $text, 0, 60 ) . '...' : $text;
	}
}
