<?php
/**
 * Tests for posts written outside the editor.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

use AryanX\Axle\BlockDoctor\Outside;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Source detection, the queue and the checks.
 */
final class OutsideTest extends PluginTestCase {

	/**
	 * Whether this is a wp-admin request.
	 *
	 * @var bool
	 */
	private $admin = false;

	/**
	 * How many times the queue was written.
	 *
	 * @var int
	 */
	private $writes = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->admin  = false;
		$this->writes = 0;

		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'wp_installing' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		Functions\when( 'is_admin' )->alias( fn() => $this->admin );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'parse_blocks' )->justReturn( array() );
		Functions\when( 'use_block_editor_for_post_type' )->alias( static fn( $type ) => 'note' !== $type );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				if ( Outside::OPTION === $name ) {
					++$this->writes;
				}
				$this->options[ $name ] = $value;
				return true;
			}
		);
	}

	/**
	 * The service under test.
	 */
	private function outside(): Outside {
		$p       = $this->plugin();
		$outside = new Outside( $p['config'], $p['posts'], $p['issues'], $p['scanner'], $p['checks'] );
		$p['issues']->outside_view( array( $outside, 'problem_ids' ) );

		return $outside;
	}

	/**
	 * Every way a write can arrive.
	 *
	 * @return array<string, array{0: array, 1: string}>
	 */
	public static function sources(): array {
		return array(
			'the block editor'                  => array( array( 'rest' => true, 'editor' => true ), '' ),
			'wp-admin, quick edit, bulk edit'   => array( array( 'admin' => true ), '' ),
			'REST without cookie and nonce'     => array( array( 'rest' => true ), 'rest' ),
			'application password'              => array( array( 'rest' => true, 'app_password' => true ), 'app-password' ),
			'WP-CLI'                            => array( array( 'cli' => true ), 'cli' ),
			'WP-Cron'                           => array( array( 'cron' => true ), 'cron' ),
			'importer under WP-CLI'             => array( array( 'import' => true, 'cli' => true ), 'import' ),
			'importer in wp-admin'              => array( array( 'import' => true, 'admin' => true ), 'import' ),
			'XML-RPC'                           => array( array( 'xmlrpc' => true ), 'xmlrpc' ),
		);
	}

	/**
	 * @dataProvider sources
	 */
	public function test_where_a_write_came_from( array $context, string $expected ): void {
		$this->assertSame( $expected, Outside::classify( $context ) );
	}

	public function test_a_save_only_notes_the_post_and_one_request_writes_the_queue_once(): void {
		$outside = $this->outside();
		Functions\expect( 'parse_blocks' )->never();
		Actions\expectDone( 'block_doctor_outside_queued' )->times( 3 )->with( \Mockery::type( 'int' ), \Mockery::type( 'string' ), 1 );

		foreach ( array( 'one', 'two', 'three' ) as $content ) {
			$outside->on_save( $this->add_post( $content )->ID, $this->posts[ array_key_last( $this->posts ) ], false, null );
		}
		$this->assertArrayNotHasKey( Outside::OPTION, $this->options, 'nothing is stored during the save' );
		$outside->flush();

		$this->assertSame( 1, $this->writes );
		$this->assertCount( 3, $outside->read()['posts'] );
		$this->assertSame( array( Outside::CRON ), $this->scheduled );
	}

	public function test_unchanged_content_is_not_queued_and_the_newest_of_two_writes_wins(): void {
		$outside = $this->outside();
		$post    = $this->add_post( 'same' );
		$outside->on_save( $post->ID, $post, true, clone $post );
		$outside->flush();
		$this->assertSame( array(), $outside->read()['posts'] );

		foreach ( array( 'first', 'second' ) as $content ) {
			$before             = clone $post;
			$post->post_content = $content;
			$outside->on_save( $post->ID, $post, true, $before );
		}
		$outside->flush();

		$this->assertSame( md5( 'second' ), $outside->read()['posts'][ $post->ID ]['h'] );
	}

	public function test_a_post_type_block_doctor_does_not_cover_is_left_alone(): void {
		$outside = $this->outside();
		$post    = $this->add_post( 'x', array( 'post_type' => 'revision', 'post_status' => 'inherit' ) );
		$outside->on_save( $post->ID, $post, false, null );
		$outside->flush();

		$this->assertSame( array(), $outside->read()['posts'] );
	}

	public function test_a_person_saving_takes_the_post_out_but_a_front_end_save_does_not(): void {
		$outside = $this->outside();
		$post    = $this->add_post( 'x' );
		$outside->on_save( $post->ID, $post, false, null );
		$outside->flush();
		Filters\expectApplied( 'block_doctor_outside_source' )->andReturn( '' );

		// Another plugin saving on a front-end request.
		$before             = clone $post;
		$post->post_content = 'y';
		$outside->on_save( $post->ID, $post, true, $before );
		$outside->flush();
		$this->assertCount( 1, $outside->read()['posts'] );

		$this->admin        = true;
		$before             = clone $post;
		$post->post_content = 'z';
		$outside->on_save( $post->ID, $post, true, $before );
		$outside->flush();
		$this->assertSame( array(), $outside->read()['posts'] );
	}

	public function test_an_editor_save_of_a_post_that_was_never_queued_writes_nothing(): void {
		Filters\expectApplied( 'block_doctor_outside_source' )->andReturn( '' );
		$this->admin = true;
		$outside     = $this->outside();
		$post        = $this->add_post( 'x' );
		$outside->on_save( $post->ID, $post, false, null );
		$outside->flush();

		$this->assertSame( 0, $this->writes );
	}

	public function test_the_source_filter_can_skip_a_write(): void {
		Filters\expectApplied( 'block_doctor_outside_source' )->once()->andReturn( '' );
		$outside = $this->outside();
		$post    = $this->add_post( 'x' );
		$outside->on_save( $post->ID, $post, false, null );
		$outside->flush();

		$this->assertSame( array(), $outside->read()['posts'] );
	}

	public function test_the_oldest_entries_are_dropped_first_and_counted(): void {
		Filters\expectApplied( 'block_doctor_outside_queue_limit' )->andReturn( 2 );
		$outside = $this->outside();
		$now     = time();

		$this->options[ Outside::OPTION ] = array(
			'posts'   => array(
				5 => array( 'h' => '', 's' => 'cli', 'u' => 0, 't' => $now - 30, 'php' => false, 'js' => false ),
				6 => array( 'h' => '', 's' => 'cli', 'u' => 0, 't' => $now - 20, 'php' => false, 'js' => false ),
			),
			'dropped' => 1,
		);
		$post = $this->add_post( 'x', array( 'ID' => 7 ) );
		$outside->on_save( 7, $post, false, null );
		$outside->flush();

		$this->assertSame( array( 6, 7 ), array_keys( $outside->read()['posts'] ) );
		$this->assertSame( 2, $outside->read()['dropped'] );
	}

	public function test_entries_past_their_time_are_gone(): void {
		$this->options[ Outside::OPTION ] = array(
			'posts' => array( 5 => array( 'h' => '', 's' => 'cli', 'u' => 0, 't' => time() - 31 * 86400, 'php' => true, 'js' => true ) ),
		);

		$this->assertSame( array(), $this->outside()->read()['posts'] );
	}

	public function test_the_cron_check_reports_plain_html_and_broken_comments_but_never_changes_a_post_or_guesses_at_unregistered_blocks(): void {
		$outside = $this->outside();
		$plain   = $this->add_post( '<p>Plain</p>' );
		$broken  = $this->add_post( '<!-- wp:paragraph --><p>Open</p>' );
		$javascript = $this->add_post( 'js only block' );
		$fine    = $this->add_post( 'fine' );
		Functions\when( 'parse_blocks' )->alias(
			function ( $content ) {
				if ( '<p>Plain</p>' === $content ) {
					return array( self::block( null, array(), array(), $content ) );
				}
				return 'js only block' === $content ? array( self::block( 'acme/javascript-only' ) ) : array( self::block( 'core/paragraph' ) );
			}
		);
		Functions\expect( 'wp_update_post' )->never();
		foreach ( array( $plain, $broken, $javascript, $fine ) as $post ) {
			$outside->on_save( $post->ID, $post, false, null );
		}
		$outside->flush();

		$outside->run_cron();

		$this->assertSame( array( $plain->ID, $broken->ID ), $outside->problem_ids() );
		$summary = $outside->summary();
		$this->assertSame( 4, $summary['total'] );
		$this->assertSame( 2, $summary['problems'] );
		$this->assertCount( 4, $summary['waiting'], 'the browser check is still open' );
	}

	public function test_classic_content_is_no_problem_where_the_block_editor_is_not_used(): void {
		$outside = $this->outside();
		$post    = $this->add_post( '<p>Plain</p>', array( 'post_type' => 'note' ) );
		Functions\when( 'parse_blocks' )->justReturn( array( self::block( null, array(), array(), '<p>Plain</p>' ) ) );
		$outside->on_save( $post->ID, $post, false, null );
		$outside->flush();
		$outside->run_cron();

		$this->assertSame( array(), $outside->problem_ids() );
	}

	public function test_a_deleted_attachment_alone_is_not_counted_because_the_block_still_shows_its_file(): void {
		$outside = $this->outside();
		$post    = $this->add_post( 'x' );
		Functions\when( 'parse_blocks' )->justReturn( array( self::block( 'core/image', array( 'id' => 999999 ) ) ) );
		$outside->on_save( $post->ID, $post, false, null );
		$outside->flush();
		$outside->run_cron();

		$this->assertNotSame( array(), $this->meta[ $post->ID ] );
		$this->assertSame( array(), $outside->problem_ids() );
	}

	public function test_only_posts_the_person_can_edit_are_counted(): void {
		$outside = $this->outside();
		$mine    = $this->add_post( 'a' );
		$theirs  = $this->add_post( 'b' );
		foreach ( array( $mine, $theirs ) as $post ) {
			$outside->on_save( $post->ID, $post, false, null );
		}
		$outside->flush();
		$this->forbidden = array( $theirs->ID );

		$this->assertSame( array( $mine->ID ), array_keys( $outside->entries() ) );
		$this->assertSame( 1, $outside->summary()['total'] );
	}

	public function test_browser_results_close_the_check_and_are_refused_for_posts_the_person_cannot_edit(): void {
		$outside = $this->outside();
		$mine    = $this->add_post( 'a' );
		$theirs  = $this->add_post( 'b' );
		foreach ( array( $mine, $theirs ) as $post ) {
			$outside->on_save( $post->ID, $post, false, null );
		}
		$outside->flush();
		$this->forbidden = array( $theirs->ID );
		$invalid         = array( array( 'kind' => 'invalid', 'path' => array( 0 ), 'name' => 'core/heading', 'message' => 'no' ) );

		$outside->browser_results(
			array(
				array( 'id' => $mine->ID, 'hash' => md5( 'a' ), 'issues' => $invalid ),
				array( 'id' => $theirs->ID, 'hash' => md5( 'b' ), 'issues' => $invalid ),
			)
		);
		$queue = $outside->read()['posts'];

		$this->assertArrayNotHasKey( $theirs->ID, $this->meta );
		$this->assertFalse( $queue[ $theirs->ID ]['js'] );
		$this->assertSame( array( $mine->ID ), $outside->problem_ids() );
	}

	/**
	 * The CLI command over a queue.
	 */
	private function command( Outside $outside ): \AryanX\Axle\BlockDoctor\Cli\Command {
		require_once dirname( __DIR__ ) . '/Doubles/round8-format-items.php';
		$p = $this->plugin();

		return new \AryanX\Axle\BlockDoctor\Cli\Command( $p['config'], $p['issues'], $p['scanner'], $p['batches'], $p['fixer'], $p['report'], $p['usage'], $p['providers'], null, null, null, null, $outside );
	}

	public function test_outside_check_exits_with_1_when_a_post_has_a_problem_and_says_the_browser_check_is_open(): void {
		$outside = $this->outside();
		$post    = $this->add_post( '<!-- wp:paragraph --><p>Open</p>' );
		$outside->on_save( $post->ID, $post, false, null );
		$outside->flush();
		\WP_CLI::$out      = array();
		\WP_CLI::$warnings = array();

		try {
			$this->command( $outside )->outside( array( 'check' ), array() );
			$this->fail( 'check did not halt' );
		} catch ( \RuntimeException $halt ) {
			$this->assertSame( 'halt 1', $halt->getMessage() );
		}
		$this->assertStringContainsString( 'browser check is still open', \WP_CLI::$warnings[0] );
	}

	public function test_outside_check_passes_when_nothing_is_wrong(): void {
		$outside       = $this->outside();
		\WP_CLI::$out = array();
		$this->command( $outside )->outside( array( 'check' ), array() );

		$this->assertSame( 'Success: No problem found in 0 posts.', end( \WP_CLI::$out ) );
	}

	public function test_the_privacy_exporter_and_eraser_know_who_wrote_what(): void {
		$outside = $this->outside();
		$post    = $this->add_post( 'a' );
		$outside->on_save( $post->ID, $post, false, null );
		$outside->flush();
		Functions\when( 'get_user_by' )->justReturn( (object) array( 'ID' => 1 ) );

		$this->assertCount( 1, $outside->export( 'a@example.com' )['data'] );
		$this->assertTrue( $outside->erase( 'a@example.com' )['items_removed'] );
		$this->assertSame( 0, $outside->read()['posts'][ $post->ID ]['u'] );
		$this->assertSame( array(), $outside->export( 'a@example.com' )['data'] );
	}
}
