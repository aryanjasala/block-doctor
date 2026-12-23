<?php
/**
 * With --format=json the preview prints the list and nothing else.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

use AryanX\Axle\BlockDoctor\Cli\Command;
use AryanX\Axle\BlockDoctor\Providers;
use AryanX\Axle\BlockDoctor\Usage;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Doubles/round8-format-items.php';

final class Round8PreviewFormatTest extends PluginTestCase {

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

	public function test_preview_as_json_is_only_json(): void {
		$GLOBALS['wpdb'] = new \BD_Test_Db();
		\WP_CLI::$out    = array();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_post_type_object' )->alias(
			static fn( $type ) => (object) array( 'cap' => (object) array( 'edit_others_posts' => 'edit_others_posts' ) )
		);
		$this->options[ Providers::REMEMBERED ] = array(
			'acme/slider' => array(
				'type'     => 'plugin',
				'slug'     => 'acme-blocks',
				'name'     => 'Acme Blocks',
				'basename' => 'acme-blocks/acme-blocks.php',
			),
		);
		$this->options[ Usage::STATE ]          = array(
			'status'   => 'done',
			'finished' => 1700000000,
		);
		$plugin                                 = $this->plugin();

		$this->command(
			array(
				'preview'   => $plugin['preview'],
				'providers' => $plugin['providers'],
			)
		)->preview( array( 'acme-blocks/acme-blocks.php' ), array( 'format' => 'json' ) );

		$this->assertSame( array( '[]' ), \WP_CLI::$out );
	}
}
