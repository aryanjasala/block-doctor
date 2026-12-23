<?php
/**
 * The markup Keep stores is the markup Put back gets.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

use AryanX\Axle\BlockDoctor\Keeper;
use Brain\Monkey\Functions;

final class Round8KeptSlashesTest extends PluginTestCase {

	public function test_the_stored_original_keeps_its_backslashes(): void {
		$original = '<!-- wp:acme/events {"title":"Fish \u0026 chips"} /-->';

		Functions\when( 'parse_blocks' )->alias(
			static fn( $markup ) => $markup === $original ? array( self::block( 'acme/events' ) ) : array()
		);
		Functions\when( 'render_block' )->justReturn( '<p>Fair</p>' );
		Functions\when( 'wp_set_current_user' )->justReturn( null );
		Functions\when( 'setup_postdata' )->justReturn( true );
		Functions\when( 'wp_reset_postdata' )->justReturn( null );
		Functions\when( 'wp_check_post_lock' )->justReturn( false );
		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
		Functions\when( 'wp_revisions_enabled' )->justReturn( true );
		Functions\when( 'wp_save_post_revision' )->alias(
			fn( $id ) => $this->add_revision( (int) $id, $this->posts[ $id ]->post_content )->ID
		);
		Functions\when( 'wp_update_post' )->alias(
			function ( $data ) {
				$this->posts[ $data['ID'] ]->post_content = stripslashes( $data['post_content'] );
				return $data['ID'];
			}
		);
		$this->add_post( $original, array( 'ID' => 41 ) );
		$keeper = $this->plugin()['keeper'];
		$run    = array(
			'batch'   => 0,
			'batches' => array(),
			'refused' => array(),
			'kept'    => array(
				'blocks' => 0,
				'posts'  => 0,
			),
			'last'    => array(
				'blocks' => 0,
				'posts'  => 0,
			),
		);

		$method = new \ReflectionMethod( Keeper::class, 'keep_post' );
		$method->setAccessible( true );
		$method->invokeArgs( $keeper, array( 41, array( 'acme/events' ), &$run ) );

		$this->assertSame( array( $original ), array_values( $this->meta[41][ Keeper::META ] ?? array() ) );
	}
}
