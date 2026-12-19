<?php
/**
 * Tests for the removal preview.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

use AryanX\Axle\BlockDoctor\Preview;
use AryanX\Axle\BlockDoctor\Providers;
use AryanX\Axle\BlockDoctor\Usage;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class PreviewTest extends PluginTestCase {

	private const KEY = 'plugin:acme-blocks/acme-blocks.php';

	/**
	 * The fake database.
	 *
	 * @var \BD_Test_Db
	 */
	private $db;

	protected function setUp(): void {
		parent::setUp();

		$this->db        = new \BD_Test_Db();
		$GLOBALS['wpdb'] = $this->db;

		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_edit_post_link' )->alias( static fn( $id ) => 'https://example.com/wp-admin/post.php?post=' . $id );
		Functions\when( 'setup_postdata' )->justReturn( true );
		Functions\when( 'wp_reset_postdata' )->justReturn( true );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'get_post_type_object' )->alias(
			static fn( $type ) => (object) array( 'cap' => (object) array( 'edit_others_posts' => 'edit_others_posts' ) )
		);
		// A dynamic block shows its list while it is registered and nothing when it is not. A static block keeps its HTML.
		Functions\when( 'do_blocks' )->alias(
			static function ( $content ) {
				return \WP_Block_Type_Registry::get_instance()->is_registered( 'acme/slider' ) ? '<p>Hello</p><ul><li>Slide</li></ul>' . $content : '<p>Hello</p>' . $content;
			}
		);

		\WP_Block_Type_Registry::$names         = array( 'acme/slider' );
		$this->options[ Providers::REMEMBERED ] = array( 'acme/slider' => array( 'type' => 'plugin', 'slug' => 'acme-blocks', 'name' => 'Acme Blocks', 'basename' => 'acme-blocks/acme-blocks.php' ) );
		$this->options[ Usage::STATE ]          = array( 'status' => 'done', 'finished' => 1700000000 );
		$this->db->vars['COUNT(DISTINCT']       = '3';
		$this->db->rows['GROUP BY m.post_id']   = array( array( 'id' => '5', 'uses' => '9' ), array( 'id' => '6', 'uses' => '3' ), array( 'id' => '7', 'uses' => '2' ) );
		$this->add_post( 'x', array( 'ID' => 5, 'post_title' => 'Home' ) );
		$this->add_post( 'x', array( 'ID' => 6, 'post_title' => 'About' ) );
		$this->add_post( 'x', array( 'ID' => 7, 'post_title' => 'Secret' ) );
		$this->forbidden = array( 7 );
	}

	protected function tearDown(): void {
		\WP_Block_Type_Registry::$names = array();
		parent::tearDown();
	}

	public function test_compare_tells_same_from_changed_from_lost(): void {
		$this->assertSame( 'same', Preview::compare( "<p>A</p>\n<p>B</p>", '<p>A</p> <p>B</p>' ) );
		$this->assertSame( 'lost', Preview::compare( '<p>Hello</p><ul><li>Slide</li></ul>', '<p>Hello</p>' ) );
		$this->assertSame( 'changed', Preview::compare( '<p>Hello</p><div class="a"></div>', '<p>Hello</p>' ) );
	}

	public function test_a_provider_without_block_types_is_refused(): void {
		$this->assertSame( 'block_doctor_preview_blocks', $this->plugin()['preview']->run( 'plugin:other/other.php' )->get_error_code() );
	}

	public function test_the_posts_render_with_and_without_the_blocks_and_the_blocks_come_back(): void {
		Actions\expectDone( 'block_doctor_removal_previewed' )->once();

		$result = $this->plugin()['preview']->run( self::KEY );

		$this->assertSame( 3, $result['total'] );
		$this->assertSame( 2, $result['sampled'], 'a post the person cannot edit is never rendered' );
		$this->assertSame( 2, $result['broken'] );
		$this->assertSame( array( 5, 6 ), array_column( $result['posts'], 'id' ) );
		$this->assertSame( 'lost', $result['posts'][0]['status'] );
		$this->assertSame( 'HelloSlidex', $result['posts'][0]['with'] );
		$this->assertSame( 'Hellox', $result['posts'][0]['without'] );
		$this->assertTrue( \WP_Block_Type_Registry::get_instance()->is_registered( 'acme/slider' ), 'the block type is registered again' );
	}

	public function test_the_sample_size_is_filtered_and_clamped(): void {
		Filters\expectApplied( 'block_doctor_preview_posts' )->andReturn( 5000 );

		$this->assertSame( 100, $this->plugin()['config']->preview_posts() );
	}
}
