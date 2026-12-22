<?php
/**
 * Tests for the abilities.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

use AryanX\Axle\BlockDoctor\Abilities;
use Brain\Monkey\Functions;

final class AbilitiesTest extends PluginTestCase {

	/**
	 * Registered abilities by name.
	 *
	 * @var array<string, array>
	 */
	private $abilities = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '_prime_post_caches' )->justReturn( true );
		$this->abilities = array();

		Functions\when( 'wp_register_ability' )->alias(
			function ( $name, $args ) {
				$this->abilities[ $name ] = $args;
				return true;
			}
		);
		Functions\when( 'wp_register_ability_category' )->justReturn( null );
		Functions\when( 'parse_blocks' )->justReturn( array( self::block( null, array(), array(), '<p>classic</p>' ) ) );
	}

	/**
	 * The abilities object, wired to the in-memory site.
	 *
	 * @return Abilities
	 */
	private function abilities(): Abilities {
		$plugin    = $this->plugin();
		$abilities = new Abilities( $plugin['config'], $plugin['issues'], $plugin['report'], $plugin['usage'], $plugin['providers'] );
		$abilities->register();
		$abilities->register_category();
		$abilities->register_abilities();

		return $abilities;
	}

	public function test_only_read_only_public_abilities_are_registered(): void {
		$abilities = $this->abilities();

		$this->assertNotFalse( has_action( 'wp_abilities_api_init', array( $abilities, 'register_abilities' ) ) );
		$this->assertSame( array( 'block-doctor/get-scan-summary', 'block-doctor/list-issues', 'block-doctor/get-block-usage' ), array_keys( $this->abilities ) );

		foreach ( $this->abilities as $name => $ability ) {
			$this->assertTrue( $ability['meta']['annotations']['readonly'], $name );
			$this->assertTrue( $ability['meta']['public'] );
			$this->assertTrue( $ability['meta']['mcp']['public'] );
			$this->assertTrue( $ability['meta']['show_in_rest'] );
		}
		foreach ( array( 'run-server-scan', 'run-usage-index', 'undo-batch', 'keep-blocks', 'put-blocks-back' ) as $removed ) {
			$this->assertArrayNotHasKey( 'block-doctor/' . $removed, $this->abilities );
		}
		$this->assertArrayNotHasKey( 'input_schema', $this->abilities['block-doctor/get-scan-summary'], 'no input' );
		$this->assertContains( 'missing-media', $this->abilities['block-doctor/list-issues']['input_schema']['properties']['kind']['enum'] );
	}

	public function test_permission_is_the_block_doctor_capability(): void {
		$abilities = $this->abilities();
		$this->assertTrue( $abilities->can_use() );

		$this->can_use = false;
		$this->assertFalse( $abilities->can_use() );
	}

	public function test_an_agent_lists_the_issues_and_reads_the_summary(): void {
		$abilities = $this->abilities();
		$plugin    = $this->plugin();
		$post      = $this->add_post( 'classic', array( 'ID' => 5 ) );
		$plugin['scanner']->scan_post( $post );

		$list = $abilities->list_issues( array( 'kind' => 'classic' ) );
		$this->assertSame( 1, $list['total'] );
		$this->assertSame( 5, $list['items'][0]['id'] );
		$this->assertArrayNotHasKey( 'type_label', $list['items'][0] );
		$this->assertSame( 0, $abilities->list_issues( array( 'kind' => 'invalid' ) )['total'] );

		$summary = $abilities->get_summary();
		$this->assertSame( 1, $summary['posts'] );
		$this->assertSame( 0, $summary['broken_posts'] );
		$this->assertArrayNotHasKey( 'cursor', $summary['browser'] );

		$this->forbidden = array( 5 );
		$this->assertSame( 0, $abilities->list_issues( array( 'kind' => 'classic' ) )['total'], 'a post the user cannot edit is not listed' );
	}
}
