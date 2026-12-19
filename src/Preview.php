<?php
/**
 * Previewing a plugin removal on the posts that use its blocks.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the posts that use a plugin's or theme's blocks twice, as they are
 * and with that provider's block types unregistered, and compares the output.
 *
 * Unregistering a block type for the length of one render is what switching
 * the plugin off does to the front end of a post: a dynamic block shows
 * nothing, a static block shows its saved HTML without the plugin's styling
 * and scripts. Nothing is saved, and every block type is registered again
 * afterwards. Only a sample of the posts is rendered, the ones that use the
 * blocks most, because rendering is the costly part.
 */
final class Preview {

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
	 * Where each block type comes from.
	 *
	 * @var Providers
	 */
	private Providers $providers;

	/**
	 * Sets up the preview.
	 *
	 * @param Config    $config    Defaults and limits.
	 * @param Usage     $usage     Which posts use which blocks.
	 * @param Providers $providers Where each block type comes from.
	 */
	public function __construct( Config $config, Usage $usage, Providers $providers ) {
		$this->config    = $config;
		$this->usage     = $usage;
		$this->providers = $providers;
	}

	/**
	 * Renders the sample posts with and without a provider's blocks.
	 *
	 * @param string $key Provider key, such as `plugin:acme/acme.php`.
	 * @return array|\WP_Error `name`, `blocks`, `total` (posts using them), `sampled`, `broken` (posts that lose text), `posts` (each `id`, `title`, `edit_link`, `status`, `with`, `without`).
	 */
	public function run( string $key ) {
		$names = $this->providers->blocks_of( $key );
		if ( ! $names ) {
			return new \WP_Error( 'block_doctor_preview_blocks', __( 'That plugin or theme provides no block types.', 'block-doctor' ), array( 'status' => 404 ) );
		}
		if ( ! $this->usage->ready() ) {
			return new \WP_Error( 'block_doctor_usage', __( 'The block usage index is not built yet. Build it first.', 'block-doctor' ), array( 'status' => 409 ) );
		}

		$found   = $this->usage->posts_using( $names, null, 1, $this->config->preview_posts() );
		$posts   = array();
		$broken  = 0;
		$sampled = 0;
		foreach ( $found['items'] as $item ) {
			$post = get_post( $item['id'] );
			if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}
			++$sampled;

			$with    = $this->render( $post, array() );
			$without = $this->render( $post, $names );
			$status  = self::compare( $with, $without );
			if ( 'lost' === $status ) {
				++$broken;
			}
			$posts[] = array(
				'id'        => (int) $post->ID,
				'title'     => '' !== $post->post_title ? (string) $post->post_title : (string) $post->post_name,
				'edit_link' => (string) get_edit_post_link( $post->ID, 'raw' ),
				'status'    => $status,
				'with'      => self::excerpt( $with ),
				'without'   => self::excerpt( $without ),
			);
		}

		$result = array(
			'key'     => $key,
			'blocks'  => $names,
			'total'   => (int) $found['total'],
			'sampled' => $sampled,
			'broken'  => $broken,
			'posts'   => $posts,
		);

		/**
		 * Fires after the posts that use a provider's blocks were rendered with and without them.
		 *
		 * @param string $key    Provider key.
		 * @param array  $result `blocks`, `total`, `sampled`, `broken`, `posts`.
		 */
		do_action( 'block_doctor_removal_previewed', $key, $result );

		return $result;
	}

	/**
	 * How the render without the blocks differs from the render with them.
	 *
	 * @param string $with    HTML with the blocks.
	 * @param string $without HTML without them.
	 * @return string `same`, `changed` (other text or markup) or `lost` (text that was there is gone).
	 */
	public static function compare( string $with, string $without ): string {
		if ( self::normalise( $with ) === self::normalise( $without ) ) {
			return 'same';
		}

		return strlen( self::text( $without ) ) < strlen( self::text( $with ) ) ? 'lost' : 'changed';
	}

	/**
	 * Renders a post's blocks with some block types unregistered, and puts them back.
	 *
	 * @param \WP_Post $post  Post.
	 * @param string[] $names Block types to leave out, none to render as it is.
	 * @return string
	 */
	private function render( \WP_Post $post, array $names ): string {
		$registry = \WP_Block_Type_Registry::get_instance();
		$removed  = array();
		foreach ( $names as $name ) {
			$type = $registry->get_registered( $name );
			if ( $type ) {
				$registry->unregister( $name );
				$removed[ $name ] = $type;
			}
		}

		$previous        = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The blocks render in their post's context, restored below.
		setup_postdata( $post );
		try {
			$html = (string) do_blocks( (string) $post->post_content );
		} catch ( \Throwable $error ) {
			$html = '';
		} finally {
			$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			if ( $previous instanceof \WP_Post ) {
				setup_postdata( $previous );
			} else {
				wp_reset_postdata();
			}
			foreach ( $removed as $type ) {
				$registry->register( $type );
			}
		}

		return $html;
	}

	/**
	 * HTML with whitespace between tags and runs of spaces collapsed, for comparing.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function normalise( string $html ): string {
		return trim( (string) preg_replace( '#\s+#', ' ', (string) preg_replace( '#>\s+<#', '><', $html ) ) );
	}

	/**
	 * The visible text of some HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function text( string $html ): string {
		$html = (string) preg_replace( '#<(script|style)\b.*?</\1>#is', '', $html );

		return self::normalise( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * The start of a render as plain text, for the list.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function excerpt( string $html ): string {
		$text = self::text( $html );

		return mb_strlen( $text ) > 200 ? mb_substr( $text, 0, 200 ) . '...' : $text;
	}
}
