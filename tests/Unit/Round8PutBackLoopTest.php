<?php
/**
 * Put back gets past posts it has to skip.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

use AryanX\Axle\BlockDoctor\Keeper;

final class Round8PutBackLoopTest extends PluginTestCase {

	public function test_calling_until_nothing_remains_ends_when_the_first_posts_are_skipped(): void {
		\Brain\Monkey\Functions\when( 'wp_check_post_lock' )->justReturn( false );
		$this->forbidden = array( 41, 57 );
		$plugin          = $this->plugin();
		$batch           = $plugin['batches']->create( array( 'keep' ) );
		foreach ( array( 41, 57, 90 ) as $id ) {
			$this->add_post( 'x', array( 'ID' => $id ) );
			$this->meta[ $id ][ Keeper::META ] = array( "bdk1-{$id}-1" => '<!-- wp:acme/events /-->' );
			$batch['posts'][]                  = $id;
		}
		$plugin['batches']->update( $batch );
		$this->options[ Keeper::RUNS ] = array(
			'plugin:acme/a.php' => array(
				'name'    => 'Acme',
				'status'  => 'done',
				'batches' => array( $batch['id'] ),
			),
		);

		$calls = 0;
		do {
			$result = $plugin['keeper']->put_back( 'plugin:acme/a.php', 1 );
		} while ( $result['remaining'] > 0 && ++$calls < 10 );

		$this->assertSame( 0, $result['remaining'] );
	}
}
