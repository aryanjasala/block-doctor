<?php
/**
 * Long runs give memory back between batches.
 *
 * @package BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

use Brain\Monkey\Functions;

final class MemoryTest extends PluginTestCase {

	public function test_the_report_empties_the_runtime_cache_after_each_chunk(): void {
		Functions\when( 'parse_blocks' )->justReturn( array( self::block( null, array(), array(), '<p>classic</p>' ) ) );
		Functions\when( '_prime_post_caches' )->justReturn( null );
		$plugin = $this->plugin();
		$posts  = array();
		for ( $i = 1; $i <= 101; $i++ ) {
			$posts[] = $this->add_post( 'classic ' . $i );
		}
		\WP_Query::$queue = array( array( 'posts' => $posts ) );
		Functions\when( 'wp_cache_supports' )->justReturn( true );
		$flushed = 0;
		Functions\when( 'wp_cache_flush_runtime' )->alias(
			static function () use ( &$flushed ) {
				++$flushed;
				return true;
			}
		);
		$plugin['scanner']->begin_server();
		$plugin['scanner']->server_batch();
		$flushed = 0;

		$plugin['report']->lines();

		$this->assertSame( 2, $flushed );
	}
}
