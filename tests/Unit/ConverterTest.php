<?php
/**
 * Tests for converting one block type to another.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

use AryanX\Axle\BlockDoctor\Converter;
use Brain\Monkey\Functions;

final class ConverterTest extends PluginTestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_Block_Type_Registry::$names                  = array( 'core/latest-posts', 'acme/static', 'acme/dynamic' );
		\WP_Block_Type_Registry::$props['acme/dynamic']      = array( 'render_callback' => 'strlen' );
		\WP_Block_Type_Registry::$props['core/latest-posts'] = array( 'render_callback' => 'strlen' );
	}

	protected function tearDown(): void {
		\WP_Block_Type_Registry::$names = array();
		\WP_Block_Type_Registry::$props = array();
		parent::tearDown();
	}

	private function converter(): Converter {
		$p = $this->plugin();

		return new Converter( $p['config'], $p['usage'], $p['batches'], $p['fixer'] );
	}

	public function test_a_rule_needs_two_different_block_names_and_a_registered_target(): void {
		$c = $this->converter();

		$this->assertSame( 'block_doctor_rule', $c->rule( 'not json' )->get_error_code() );
		$this->assertSame( 'block_doctor_rule', $c->rule( array( 'from' => 'list', 'to' => 'core/latest-posts' ) )->get_error_code() );
		$this->assertSame( 'block_doctor_rule', $c->rule( array( 'from' => 'core/latest-posts', 'to' => 'core/latest-posts' ) )->get_error_code() );
		$this->assertSame( 'block_doctor_rule', $c->rule( array( 'from' => 'old/list', 'to' => 'nope/missing' ) )->get_error_code() );
	}

	public function test_the_target_must_be_dynamic_unless_the_markup_stays(): void {
		$c = $this->converter();

		$this->assertSame( 'block_doctor_rule', $c->rule( array( 'from' => 'old/list', 'to' => 'acme/static' ) )->get_error_code() );

		$rule = $c->rule( array( 'from' => 'old/list', 'to' => 'acme/static', 'keep_html' => true ) );
		$this->assertTrue( $rule['keep_html'] );

		$rule = $c->rule( '{"from":"old/list","to":"core/latest-posts","rename":{"count":"postsToShow","":"x"},"set":{"displayPostDate":true},"drop":["old"]}' );
		$this->assertSame( array( 'count' => 'postsToShow' ), $rule['rename'] );
		$this->assertSame( array( 'displayPostDate' => true ), $rule['set'] );
		$this->assertSame( array( 'old' ), $rule['drop'] );
	}

	public function test_the_rule_filter_gets_the_last_word(): void {
		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				if ( 'block_doctor_convert_rule' === $hook ) {
					$value['drop'][] = 'extra';
				}
				return $value;
			}
		);

		$rule = $this->converter()->rule( array( 'from' => 'old/list', 'to' => 'acme/dynamic' ) );

		$this->assertSame( array( 'extra' ), $rule['drop'] );
	}

	public function test_content_without_blocks_is_left_alone(): void {
		Functions\when( 'has_blocks' )->justReturn( false );

		$out = $this->converter()->convert_content( '<p>Plain</p>', array( 'from' => 'old/list', 'to' => 'acme/dynamic' ) );

		$this->assertSame( array( 'content' => '<p>Plain</p>', 'count' => 0 ), $out );
	}

	public function test_blocks_are_renamed_everywhere_with_their_attributes_mapped(): void {
		$rule = array(
			'from'      => 'old/list',
			'to'        => 'core/latest-posts',
			'rename'    => array( 'count' => 'postsToShow' ),
			'set'       => array( 'displayPostDate' => true ),
			'drop'      => array( 'legacy' ),
			'keep_html' => false,
		);
		$tree = array(
			array(
				'blockName'    => 'core/group',
				'attrs'        => array(),
				'innerBlocks'  => array(
					array(
						'blockName'    => 'old/list',
						'attrs'        => array( 'count' => 5, 'legacy' => 'x', 'keep' => 1 ),
						'innerBlocks'  => array(),
						'innerHTML'    => '<ul></ul>',
						'innerContent' => array( '<ul></ul>' ),
					),
				),
				'innerHTML'    => '<div></div>',
				'innerContent' => array( '<div>', null, '</div>' ),
			),
			array(
				'blockName'    => 'core/paragraph',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '<p>Hi</p>',
				'innerContent' => array( '<p>Hi</p>' ),
			),
		);
		Functions\when( 'has_blocks' )->justReturn( true );
		Functions\when( 'parse_blocks' )->justReturn( $tree );
		Functions\when( 'serialize_blocks' )->alias( static fn( $blocks ) => wp_json_encode( $blocks ) );

		$out    = $this->converter()->convert_content( 'x', $rule );
		$blocks = json_decode( $out['content'], true );
		$inner  = $blocks[0]['innerBlocks'][0];

		$this->assertSame( 1, $out['count'] );
		$this->assertSame( 'core/latest-posts', $inner['blockName'] );
		$this->assertSame( array( 'keep' => 1, 'postsToShow' => 5, 'displayPostDate' => true ), $inner['attrs'] );
		$this->assertSame( '', $inner['innerHTML'], 'a dynamic target has no saved HTML' );
		$this->assertSame( 'core/paragraph', $blocks[1]['blockName'] );
	}

	public function test_keep_html_leaves_the_saved_markup(): void {
		$tree = array(
			array(
				'blockName'    => 'old/list',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '<ul></ul>',
				'innerContent' => array( '<ul></ul>' ),
			),
		);
		Functions\when( 'has_blocks' )->justReturn( true );
		Functions\when( 'parse_blocks' )->justReturn( $tree );
		Functions\when( 'serialize_blocks' )->alias( static fn( $blocks ) => wp_json_encode( $blocks ) );

		$out = $this->converter()->convert_content( 'x', array( 'from' => 'old/list', 'to' => 'acme/static', 'rename' => array(), 'set' => array(), 'drop' => array(), 'keep_html' => true ) );

		$this->assertSame( '<ul></ul>', json_decode( $out['content'], true )[0]['innerHTML'] );
	}

	public function test_a_run_needs_the_convert_capability_and_a_built_usage_index(): void {
		$rule = array( 'from' => 'old/list', 'to' => 'acme/dynamic', 'rename' => array(), 'set' => array(), 'drop' => array(), 'keep_html' => false );

		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertSame( 'block_doctor_forbidden', $this->converter()->step( $rule )->get_error_code() );

		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertSame( 'block_doctor_usage', $this->converter()->step( $rule )->get_error_code() );
		$this->assertSame( 'block_doctor_usage', $this->converter()->preview( $rule )->get_error_code() );
	}
}
