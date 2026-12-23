<?php
/**
 * Undo data is stored as it was handed over.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

final class Round8UndoSlashesTest extends PluginTestCase {

	public function test_the_content_to_go_back_to_keeps_its_backslashes(): void {
		$content = '<!-- wp:acme/events {"title":"Fish \u0026 chips"} /-->';
		$batches = $this->plugin()['batches'];
		$batch   = $batches->create( array( 'invalid' ) );

		$batches->set_undo_data( 41, $batch['id'], array( 'content' => $content ) );

		$this->assertSame( $content, $batches->undo_data( 41, $batch['id'] )['content'] );
	}
}
