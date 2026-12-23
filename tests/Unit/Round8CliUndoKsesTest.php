<?php
/**
 * Undo from WP-CLI puts back the content as it was.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

use Brain\Monkey\Functions;

final class Round8CliUndoKsesTest extends PluginTestCase {

	public function test_undo_without_a_user_keeps_an_embed(): void {
		$old = '<!-- wp:html --><iframe src="https://example.com/map"></iframe><!-- /wp:html -->';

		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'kses_remove_filters' )->alias(
			static function () {
				remove_filter( 'content_save_pre', 'wp_filter_post_kses' );
			}
		);
		Functions\when( 'kses_init_filters' )->alias(
			static function () {
				add_filter( 'content_save_pre', 'wp_filter_post_kses' );
			}
		);
		Functions\when( 'wp_update_post' )->alias(
			function ( $data ) {
				$content = stripslashes( $data['post_content'] );
				// What core does to content while its filters are on.
				if ( false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' ) ) {
					$content = preg_replace( '#<iframe.*?</iframe>#s', '', $content );
				}
				$this->posts[ $data['ID'] ]->post_content = $content;
				return $data['ID'];
			}
		);
		// kses_init() adds this for anyone without unfiltered_html, which includes no user at all.
		add_filter( 'content_save_pre', 'wp_filter_post_kses' );

		$this->add_post( 'fixed', array( 'ID' => 41 ) );
		$plugin           = $this->plugin();
		$batch            = $plugin['batches']->create( array( 'invalid' ) );
		$batch['posts'][] = 41;
		$plugin['batches']->update( $batch );
		$plugin['batches']->set_undo_data(
			41,
			$batch['id'],
			array(
				'content' => $old,
				'hash'    => md5( 'fixed' ),
				'issues'  => null,
			)
		);
		Functions\when( 'parse_blocks' )->justReturn( array() );

		$plugin['fixer']->undo( $batch['id'] );

		$this->assertSame( $old, $this->posts[41]->post_content );
		$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'The filters are back on afterwards.' );
	}
}
