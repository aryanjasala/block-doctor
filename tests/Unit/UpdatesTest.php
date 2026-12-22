<?php
/**
 * Tests for the check after a plugin or theme with blocks was updated.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

use AryanX\Axle\BlockDoctor\Health\SiteHealth;
use AryanX\Axle\BlockDoctor\Providers;
use AryanX\Axle\BlockDoctor\Updates;
use AryanX\Axle\BlockDoctor\Usage;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class UpdatesTest extends PluginTestCase {

	private const KEY = 'plugin:acme-blocks/acme-blocks.php';

	/**
	 * Installed version of Acme Blocks.
	 *
	 * @var string
	 */
	private $version = '1.0';

	/**
	 * The fake database.
	 *
	 * @var \BD_Test_Db
	 */
	private $db;

	protected function setUp(): void {
		parent::setUp();

		$this->version   = '1.0';
		$this->db        = new \BD_Test_Db();
		$GLOBALS['wpdb'] = $this->db;

		Functions\when( 'get_plugins' )->alias(
			fn() => array( 'acme-blocks/acme-blocks.php' => array( 'Name' => 'Acme Blocks', 'Version' => $this->version ) )
		);
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'parse_blocks' )->alias(
			static fn( $content ) => false !== strpos( (string) $content, 'slider' ) ? array( self::block( 'acme/slider' ) ) : array( self::block( 'core/paragraph' ) )
		);
		Functions\when( 'get_post_type_object' )->alias(
			static fn( $type ) => (object) array(
				'labels' => (object) array( 'singular_name' => ucfirst( (string) $type ) ),
				'cap'    => (object) array( 'edit_others_posts' => 'edit_others_posts' ),
			)
		);

		// The plugin provides acme/slider, which is used in posts 5 and 6.
		\WP_Block_Type_Registry::$names         = array( 'core/image' );
		$this->options[ Providers::REMEMBERED ] = array( 'acme/slider' => array( 'type' => 'plugin', 'slug' => 'acme-blocks', 'name' => 'Acme Blocks', 'basename' => 'acme-blocks/acme-blocks.php' ) );
		$this->options[ Usage::STATE ]          = array( 'status' => 'done', 'finished' => 1700000000 );
		$this->db->vars['COUNT(DISTINCT']       = '2';
		$this->db->rows['GROUP BY m.post_id']   = array( array( 'id' => '5', 'uses' => '9' ), array( 'id' => '6', 'uses' => '3' ) );
		$this->add_post( 'slider', array( 'ID' => 5, 'post_title' => 'Home' ) );
		$this->add_post( 'slider', array( 'ID' => 6, 'post_title' => 'Secret' ) );
		$this->forbidden = array( 6 );
	}

	public function test_the_first_look_only_takes_a_snapshot_of_versions(): void {
		$updates = $this->plugin()['updates'];
		$this->assertSame( array(), $updates->check() );
		$this->assertSame( array( self::KEY => '1.0' ), $this->options[ Updates::VERSIONS ] );
		$this->assertArrayNotHasKey( Updates::UPDATED, $this->options );
	}

	public function test_a_new_version_checks_the_posts_and_lists_the_ones_that_now_have_a_broken_block(): void {
		$updates = $this->plugin()['updates'];
		$updates->check();
		$updates = $this->plugin()['updates'];

		// The update renamed the block: it is not registered any more.
		$this->version = '2.0';
		Actions\expectDone( 'block_doctor_update_checked' )->once()->with( self::KEY, \Mockery::on( static fn( $entry ) => '1.0' === $entry['from'] && '2.0' === $entry['to'] && 2 === $entry['checked'] ) );
		$broke = $updates->check();

		$this->assertSame( array( 5, 6 ), $broke[ self::KEY ]['broken'] );
		$this->assertSame( array( self::KEY => '2.0' ), $this->options[ Updates::VERSIONS ] );
		$this->assertSame( array( 'missing' ), array_column( $this->issues_of( 5 ), 'kind' ) );

		$this->assertSame( array( 5 ), $updates->pending( true )[ self::KEY ]['broken'], 'a post the person cannot edit never shows' );
		$this->assertSame( array( 5, 6 ), $updates->pending()[ self::KEY ]['broken'] );
	}

	public function test_an_update_that_changes_nothing_stores_no_entry(): void {
		$updates = $this->plugin()['updates'];
		$updates->check();

		$this->version                    = '2.0';
		\WP_Block_Type_Registry::$names[] = 'acme/slider';
		$this->assertSame( array(), $this->plugin()['updates']->check() );
		$this->assertArrayNotHasKey( Updates::UPDATED, $this->options );
	}

	public function test_a_post_that_was_already_broken_is_not_blamed_on_the_update(): void {
		$plugin = $this->plugin();
		$plugin['updates']->check();
		$plugin['scanner']->scan_post( $this->posts[5] );

		$this->version = '2.0';
		$plugin        = $this->plugin();
		$broke         = $plugin['updates']->check();

		$this->assertSame( array( 6 ), $broke[ self::KEY ]['broken'] );
	}

	public function test_a_post_that_was_fixed_leaves_the_list(): void {
		$plugin = $this->plugin();
		$plugin['updates']->check();
		$this->version = '2.0';
		$plugin        = $this->plugin();
		$plugin['updates']->check();

		unset( $this->meta[5]['_block_doctor_issues'] );
		$this->assertSame( array( 6 ), $plugin['updates']->pending()[ self::KEY ]['broken'] );
		unset( $this->meta[6]['_block_doctor_issues'] );
		$this->assertSame( array(), $plugin['updates']->pending() );
		$this->assertArrayNotHasKey( Updates::UPDATED, $this->options );
	}

	public function test_nothing_is_checked_before_the_usage_index_is_built_or_when_the_filter_turns_it_off(): void {
		$updates = $this->plugin()['updates'];
		$updates->check();
		$this->version = '2.0';
		$state = $this->options[ Usage::STATE ];
		unset( $this->options[ Usage::STATE ] );
		$this->assertSame( array(), $this->plugin()['updates']->check() );
		$this->assertSame( array( self::KEY => '1.0' ), $this->options[ Updates::VERSIONS ], 'the old version stays, so the update is checked once the index exists' );

		$this->options[ Usage::STATE ] = $state;
		$this->assertArrayHasKey( self::KEY, $this->plugin()['updates']->check() );
		$this->assertSame( array( self::KEY => '2.0' ), $this->options[ Updates::VERSIONS ] );

		Filters\expectApplied( 'block_doctor_update_check' )->andReturn( false );
		$this->assertFalse( $this->plugin()['config']->update_check() );
	}

	public function test_the_limit_is_clamped(): void {
		Filters\expectApplied( 'block_doctor_update_check_limit' )->andReturn( 99999 );
		$this->assertSame( 5000, $this->plugin()['config']->update_check_limit() );
	}

	public function test_an_update_schedules_one_check_for_later(): void {
		$updates = $this->plugin()['updates'];
		$updates->after_upgrade( null, array( 'type' => 'plugin' ) );
		$updates->after_upgrade( null, array( 'type' => 'translation' ) );

		$this->assertSame( array( Updates::CRON ), $this->scheduled );
	}

	public function test_site_health_and_the_notice_count_only_what_they_may_show(): void {
		$plugin = $this->plugin();
		$plugin['updates']->check();
		$this->version = '2.0';
		$plugin        = $this->plugin();
		$plugin['updates']->check();

		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.com/wp-admin/' . $path );
		$health = new SiteHealth( $plugin['report'], $plugin['usage'], $plugin['deactivation'], null, $plugin['updates'] );
		$result = $health->run_updates();
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertSame( '2 posts have a broken block since an update', $result['label'] );
		$this->assertArrayHasKey( 'block_doctor_updates', $health->add_test( array( 'direct' => array() ) )['direct'] );

		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'plugins' ) );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'wp_nonce_url' )->alias( static fn( $url ) => $url . '&_wpnonce=abc' );
		ob_start();
		$plugin['updates']->notices();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Acme Blocks was updated from 1.0 to 2.0, and 1 post that uses its blocks now has a broken block.', $html );
		$this->assertStringNotContainsString( 'Secret', $html );

		unset( $this->meta[5]['_block_doctor_issues'], $this->meta[6]['_block_doctor_issues'] );
		$this->assertSame( 'good', $health->run_updates()['status'] );
	}

	/**
	 * The issues stored for a post.
	 *
	 * @param int $id Post.
	 * @return array
	 */
	private function issues_of( int $id ): array {
		return $this->plugin()['issues']->get( $id )['issues'] ?? array();
	}
}
