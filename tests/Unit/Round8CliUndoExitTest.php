<?php
/**
 * An undo that leaves posts behind fails on the command line.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

use AryanX\Axle\BlockDoctor\Cli\Command;
use AryanX\Axle\BlockDoctor\Keeper;
use Brain\Monkey\Functions;

final class Round8CliUndoExitTest extends PluginTestCase {

	private function command( array $parts ): Command {
		$class   = new \ReflectionClass( Command::class );
		$command = $class->newInstanceWithoutConstructor();
		foreach ( $parts as $name => $part ) {
			$property = $class->getProperty( $name );
			$property->setAccessible( true );
			$property->setValue( $command, $part );
		}
		return $command;
	}

	public function test_undo_batch_with_a_skipped_post_is_an_error(): void {
		$plugin           = $this->plugin();
		$batch            = $plugin['batches']->create( array( 'invalid' ) );
		$batch['posts'][] = 41;
		$plugin['batches']->update( $batch );
		// The post is gone, so it cannot be restored.

		$this->expectExceptionMessage( '0 posts restored, 1 skipped.' );

		$this->command(
			array(
				'fixer'   => $plugin['fixer'],
				'batches' => $plugin['batches'],
			)
		)->undo_batch( array( (string) $batch['id'] ) );
	}

	public function test_put_back_with_a_skipped_post_is_an_error(): void {
		Functions\when( 'wp_check_post_lock' )->justReturn( false );
		$plugin           = $this->plugin();
		$batch            = $plugin['batches']->create( array( 'keep' ) );
		$batch['posts'][] = 41;
		$plugin['batches']->update( $batch );
		$this->add_post( 'Edited by hand.', array( 'ID' => 41 ) );
		$this->meta[41][ Keeper::META ]                   = array( 'bdk1-41-1' => '<!-- wp:acme/events /-->' );
		$this->options[ Keeper::RUNS ]['plugin:acme/a.php'] = array(
			'name'    => 'Acme',
			'status'  => 'done',
			'batches' => array( $batch['id'] ),
		);

		$this->expectExceptionMessage( '0 posts, 1 skipped.' );

		$this->command(
			array(
				'keeper' => $plugin['keeper'],
				'config' => $plugin['config'],
			)
		)->put_back( array( 'acme/a.php' ) );
	}
}
