<?php
/**
 * Converting one block type to another across the site.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor;

defined( 'ABSPATH' ) || exit;

/**
 * Maps every block of one type to another type in the posts that use it.
 *
 * A rule is a small array (or JSON): `from`, `to`, and optionally `rename`
 * (old attribute name => new name), `set` (attribute => value), `drop`
 * (attributes to remove) and `keep_html` (keep the saved HTML, for a block
 * that only moved to a new namespace and saves the same markup).
 *
 * The server cannot work out the saved HTML of a block that is not dynamic,
 * so the target must be a dynamic block type, or the rule must say
 * `keep_html`. Inner blocks stay where they are. Saving goes through the
 * fixer, so every post gets a revision first and one batch undoes the lot.
 */
final class Converter {

	/**
	 * Defaults and limits.
	 *
	 * @var Config
	 */
	private Config $config;

	/**
	 * Which posts use which blocks.
	 *
	 * @var Usage
	 */
	private Usage $usage;

	/**
	 * Fix batches.
	 *
	 * @var Batches
	 */
	private Batches $batches;

	/**
	 * Saves the converted posts.
	 *
	 * @var Fixer
	 */
	private Fixer $fixer;

	/**
	 * Sets up the converter.
	 *
	 * @param Config  $config  Defaults and limits.
	 * @param Usage   $usage   Which posts use which blocks.
	 * @param Batches $batches Fix batches.
	 * @param Fixer   $fixer   Saves the converted posts.
	 */
	public function __construct( Config $config, Usage $usage, Batches $batches, Fixer $fixer ) {
		$this->config  = $config;
		$this->usage   = $usage;
		$this->batches = $batches;
		$this->fixer   = $fixer;
	}

	/**
	 * Checks a rule and returns it in full.
	 *
	 * @param array|string $raw Rule as an array or JSON.
	 * @return array|\WP_Error `from`, `to`, `rename`, `set`, `drop`, `keep_html`.
	 */
	public function rule( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			return $this->invalid( __( 'The rule must be an object with "from" and "to".', 'block-doctor' ) );
		}

		$from = Issues::block_name( (string) ( $raw['from'] ?? '' ) );
		$to   = Issues::block_name( (string) ( $raw['to'] ?? '' ) );
		if ( ! preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#', $from ) || ! preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#', $to ) ) {
			return $this->invalid( __( 'Both "from" and "to" need a block name such as acme/list.', 'block-doctor' ) );
		}
		if ( $from === $to ) {
			return $this->invalid( __( 'The two block types are the same.', 'block-doctor' ) );
		}

		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $to );
		if ( ! $type ) {
			return $this->invalid( __( 'The target block type is not registered, so it cannot be checked. Turn its plugin on first.', 'block-doctor' ) );
		}

		$rule = array(
			'from'      => $from,
			'to'        => $to,
			'rename'    => self::pairs( (array) ( $raw['rename'] ?? array() ) ),
			'set'       => array_filter(
				(array) ( $raw['set'] ?? array() ),
				'is_string',
				ARRAY_FILTER_USE_KEY
			),
			'drop'      => array_values( array_filter( array_map( 'strval', (array) ( $raw['drop'] ?? array() ) ) ) ),
			'keep_html' => ! empty( $raw['keep_html'] ),
		);
		if ( ! $rule['keep_html'] && ! $type->is_dynamic() ) {
			return $this->invalid( __( 'The target is not a dynamic block, so its saved HTML cannot be made here. If the markup is the same, add "keep_html": true.', 'block-doctor' ) );
		}

		/**
		 * Filters a checked conversion rule before it is used.
		 *
		 * @param array $rule `from`, `to`, `rename`, `set`, `drop`, `keep_html`.
		 */
		return (array) apply_filters( 'block_doctor_convert_rule', $rule );
	}

	/**
	 * Converts the blocks in some content.
	 *
	 * @param string $content Post content.
	 * @param array  $rule    A checked rule.
	 * @return array{content: string, count: int} The new content and how many blocks changed. The content is unchanged when the count is 0.
	 */
	public function convert_content( string $content, array $rule ): array {
		if ( ! has_blocks( $content ) ) {
			return array(
				'content' => $content,
				'count'   => 0,
			);
		}

		$blocks = parse_blocks( $content );
		$count  = 0;
		$blocks = $this->walk( $blocks, $rule, $count );

		return array(
			'content' => $count ? serialize_blocks( $blocks ) : $content,
			'count'   => $count,
		);
	}

	/**
	 * Posts the rule would change, most first, only the ones the user can edit.
	 *
	 * @param array $rule A checked rule.
	 * @return array|\WP_Error `posts` (each `id`, `title`, `count`, `before`, `after`, for the first few), `total`, `blocks`, `skipped`.
	 */
	public function preview( array $rule ) {
		$ids = $this->candidates( $rule );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}

		$limit   = $this->config->convert_preview_posts();
		$posts   = array();
		$total   = 0;
		$blocks  = 0;
		$skipped = 0;
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}
			$result = $this->for_post( $post, $rule );
			if ( null === $result ) {
				++$skipped;
				continue;
			}
			if ( ! $result['count'] ) {
				continue;
			}
			++$total;
			$blocks += $result['count'];
			if ( count( $posts ) < $limit ) {
				$posts[] = array(
					'id'     => (int) $post->ID,
					'title'  => '' !== $post->post_title ? (string) $post->post_title : (string) $post->post_name,
					'count'  => $result['count'],
					'before' => (string) $post->post_content,
					'after'  => $result['content'],
				);
			}
		}

		return array(
			'posts'   => $posts,
			'total'   => $total,
			'blocks'  => $blocks,
			'skipped' => $skipped,
		);
	}

	/**
	 * Converts the next posts of a run and saves them in one batch.
	 *
	 * Call again with the returned `cursor` and `batch` while `done` is false.
	 *
	 * @param array $rule  A checked rule.
	 * @param int   $batch Batch of this run, 0 to start one.
	 * @param int   $after Highest post ID already handled.
	 * @return array|\WP_Error `batch`, `cursor`, `done`, `converted` (posts), `blocks`, `skipped` (post IDs with the reason).
	 */
	public function step( array $rule, int $batch = 0, int $after = 0 ) {
		if ( ! $this->config->can_convert() ) {
			return new \WP_Error( 'block_doctor_forbidden', __( 'Sorry, you are not allowed to convert blocks.', 'block-doctor' ), array( 'status' => 403 ) );
		}
		$ids = $this->candidates( $rule );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		sort( $ids );
		$ids = array_values(
			array_filter(
				$ids,
				static function ( int $id ) use ( $after ): bool {
					return $id > $after;
				}
			)
		);

		if ( ! $batch ) {
			$created = $this->batches->create( array( 'convert' ) );
			$batch   = (int) $created['id'];
		}

		$out    = array(
			'batch'     => $batch,
			'cursor'    => $after,
			'done'      => true,
			'converted' => 0,
			'blocks'    => 0,
			'skipped'   => array(),
		);
		$handle = array_slice( $ids, 0, $this->config->batch_size() );
		foreach ( $handle as $id ) {
			$out['cursor'] = (int) $id;
			$post          = get_post( $id );
			if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}
			$result = $this->for_post( $post, $rule );
			if ( null === $result ) {
				$out['skipped'][] = array(
					'id'     => (int) $id,
					'reason' => __( 'The markup would be rewritten in other places too, so it was left alone.', 'block-doctor' ),
				);
				continue;
			}
			if ( ! $result['count'] ) {
				continue;
			}
			$saved = $this->fixer->fix( (int) $post->ID, $batch, $result['content'], md5( (string) $post->post_content ) );
			if ( is_wp_error( $saved ) ) {
				$out['skipped'][] = array(
					'id'     => (int) $id,
					'reason' => $saved->get_error_message(),
				);
				continue;
			}
			if ( $saved['changed'] ) {
				++$out['converted'];
				$out['blocks'] += $result['count'];

				/**
				 * Fires after the blocks of a post were converted and saved.
				 *
				 * @param int   $post_id Post.
				 * @param int   $batch   Batch, for Undo batch.
				 * @param array $rule    The rule.
				 * @param int   $count   Blocks converted in the post.
				 */
				do_action( 'block_doctor_blocks_converted', (int) $post->ID, $batch, $rule, $result['count'] );
			}
		}
		$out['done'] = count( $ids ) <= count( $handle );

		return $out;
	}

	/**
	 * The converted content of one post, or null when converting it would also rewrite other markup.
	 *
	 * @param \WP_Post $post Post.
	 * @param array    $rule A checked rule.
	 * @return array{content: string, count: int}|null
	 */
	private function for_post( \WP_Post $post, array $rule ): ?array {
		$content = (string) $post->post_content;
		if ( false === strpos( $content, '<!-- wp:' ) ) {
			return array(
				'content' => $content,
				'count'   => 0,
			);
		}
		if ( serialize_blocks( parse_blocks( $content ) ) !== $content ) {
			return null;
		}

		return $this->convert_content( $content, $rule );
	}

	/**
	 * IDs of the posts that use the source block, from the usage index.
	 *
	 * @param array $rule A checked rule.
	 * @return int[]|\WP_Error
	 */
	private function candidates( array $rule ) {
		if ( ! $this->usage->ready() ) {
			return new \WP_Error( 'block_doctor_usage', __( 'The block usage index is not built yet. Build it first.', 'block-doctor' ), array( 'status' => 409 ) );
		}
		$found = $this->usage->posts_using( array( $rule['from'] ), null, 1, 0 );

		return array_map( 'intval', wp_list_pluck( $found['items'], 'id' ) );
	}

	/**
	 * Changes the matching blocks in a tree.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @param array   $rule   A checked rule.
	 * @param int     $count  Blocks changed, added to.
	 * @return array[]
	 */
	private function walk( array $blocks, array $rule, int &$count ): array {
		foreach ( $blocks as $i => $block ) {
			if ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $i ]['innerBlocks'] = $this->walk( $block['innerBlocks'], $rule, $count );
			}
			if ( ( $block['blockName'] ?? null ) !== $rule['from'] ) {
				continue;
			}

			$attrs = (array) $block['attrs'];
			foreach ( $rule['rename'] as $old => $new ) {
				if ( array_key_exists( $old, $attrs ) ) {
					$attrs[ $new ] = $attrs[ $old ];
					unset( $attrs[ $old ] );
				}
			}
			foreach ( $rule['drop'] as $name ) {
				unset( $attrs[ $name ] );
			}
			foreach ( $rule['set'] as $name => $value ) {
				$attrs[ $name ] = $value;
			}

			$blocks[ $i ]['blockName'] = $rule['to'];
			$blocks[ $i ]['attrs']     = $attrs;
			if ( ! $rule['keep_html'] && empty( $block['innerBlocks'] ) ) {
				$blocks[ $i ]['innerHTML']    = '';
				$blocks[ $i ]['innerContent'] = array();
			}
			++$count;
		}

		return $blocks;
	}

	/**
	 * Attribute pairs with only usable names.
	 *
	 * @param array $pairs Old name => new name.
	 * @return array<string, string>
	 */
	private static function pairs( array $pairs ): array {
		$clean = array();
		foreach ( $pairs as $old => $new ) {
			if ( is_string( $old ) && '' !== $old && is_string( $new ) && '' !== $new ) {
				$clean[ $old ] = $new;
			}
		}

		return $clean;
	}

	/**
	 * A rule error.
	 *
	 * @param string $message Message.
	 * @return \WP_Error
	 */
	private function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'block_doctor_rule', $message, array( 'status' => 400 ) );
	}
}
