<?php
/**
 * Tests for the checks of block comments and their settings.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

/**
 * What parse_blocks() hides, and what must never be reported.
 */
final class CommentsCheckTest extends PluginTestCase {

	/**
	 * The kind and block of every issue found in some content.
	 *
	 * @param string $content Content.
	 * @return string[]
	 */
	private function found( string $content ): array {
		$post = $this->add_post( $content );

		return array_map(
			static fn( array $issue ): string => $issue['kind'] . ' ' . $issue['name'] . ' @' . implode( '.', $issue['path'] ),
			$this->plugin()['checks']->check_comments( $post, array() )
		);
	}

	/**
	 * Markup WordPress itself writes, and hand-written markup it reads fine.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function healthy(): array {
		return array(
			'plain text'                     => array( 'Just words, no comments.' ),
			'one block'                      => array( "<!-- wp:paragraph -->\n<p>Hi</p>\n<!-- /wp:paragraph -->" ),
			'nested same name'               => array( '<!-- wp:group --><div><!-- wp:group --><div></div><!-- /wp:group --></div><!-- /wp:group -->' ),
			'void with attributes'           => array( '<!-- wp:latest-posts {"postsToShow":3,"query":{"a":{}}} /-->' ),
			'void without attributes'        => array( '<!-- wp:acme/thing /-->' ),
			'core namespace spelled out'     => array( '<!-- wp:core/paragraph --><p></p><!-- /wp:paragraph -->' ),
			'escaped dashes and brackets'    => array( '<!-- wp:acme/a {"t":"\u002d\u002d\u003e } --"} /-->' ),
			'brace inside a string'          => array( '<!-- wp:acme/a {"css":".a{b:c} .d{}"} /-->' ),
			'attributes over several lines'  => array( "<!-- wp:acme/a {\n\t\"a\": [1, 2]\n} /-->" ),
			'more and nextpage'              => array( "<!-- wp:more -->\n<!--more-->\n<!-- /wp:more -->\n<!--nextpage-->" ),
			'ordinary comments'              => array( '<!-- note: wp is great --><p>a</p><!-- /note -->' ),
			'escaped delimiter in a code block' => array( "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>&lt;!-- wp:paragraph --></code></pre>\n<!-- /wp:code -->" ),
			'emoji and accents'              => array( '<!-- wp:acme/a {"t":"Café 🍞"} /-->' ),
		);
	}

	/**
	 * @dataProvider healthy
	 */
	public function test_healthy_markup_is_never_reported( string $content ): void {
		$this->assertSame( array(), $this->found( $content ) );
	}

	/**
	 * Markup parse_blocks() reads differently from how it was written.
	 *
	 * @return array<string, array{0: string, 1: string[]}>
	 */
	public static function broken(): array {
		return array(
			'never closed'              => array( '<!-- wp:paragraph --><p>Hi</p>', array( 'broken-comment core/paragraph @0' ) ),
			'inner never closed'        => array( '<!-- wp:group --><!-- wp:paragraph --><!-- /wp:group -->', array( 'broken-comment core/group @0' ) ),
			'closed without opener'     => array( '<p>Hi</p><!-- /wp:paragraph -->', array( 'broken-comment core/paragraph @0' ) ),
			'crossed'                   => array( '<!-- wp:group --><!-- wp:quote --><!-- /wp:group --><!-- /wp:quote -->', array( 'broken-comment core/group @0', 'broken-comment core/quote @0' ) ),
			'no space before the end'   => array( '<!-- wp:paragraph--><p></p><!-- /wp:paragraph -->', array( 'broken-comment core/paragraph @0' ) ),
			'no space after the start'  => array( '<!--wp:acme/a /-->', array( 'broken-comment acme/a @0' ) ),
			'brace missing'             => array( '<!-- wp:acme/a {"a":1 /-->', array( 'broken-comment acme/a @0' ) ),
			'capital letter'            => array( '<!-- wp:Paragraph --><p></p>', array( 'broken-comment core/Paragraph @0' ) ),
			'bad json'                  => array( '<!-- wp:acme/a {"a":1,} /-->', array( 'bad-attributes acme/a @0' ) ),
			'bad json inside a group'   => array( "<!-- wp:group --><!-- wp:paragraph -->x<!-- /wp:paragraph --><!-- wp:heading {'level':3} -->x<!-- /wp:heading --><!-- /wp:group -->", array( 'bad-attributes core/heading @0.1' ) ),
		);
	}

	/**
	 * @dataProvider broken
	 */
	public function test_broken_markup_is_reported( string $content, array $expected ): void {
		$this->assertSame( $expected, $this->found( $content ) );
	}

	public function test_a_post_with_hundreds_of_broken_comments_lists_twenty(): void {
		$this->assertCount( 20, $this->found( str_repeat( '<!--wp:paragraph -->', 300 ) ) );
	}

	public function test_both_kinds_count_as_broken_and_cannot_be_bulk_fixed(): void {
		$kinds = $this->plugin()['config']->issue_kinds();

		foreach ( array( 'broken-comment', 'bad-attributes' ) as $kind ) {
			$this->assertTrue( $kinds[ $kind ]['broken'] );
			$this->assertSame( '', $kinds[ $kind ]['fix'] );
		}
	}
}
