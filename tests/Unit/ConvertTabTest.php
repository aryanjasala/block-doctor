<?php
/**
 * Tests for the Convert blocks tab: who sees it and what the screen hands to its script.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

use AryanX\Axle\BlockDoctor\Admin\Page;
use Brain\Monkey\Functions;

final class ConvertTabTest extends PluginTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.com/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args ) );
		Functions\when( 'wp_date' )->justReturn( '23 October 2026' );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
	}

	protected function tearDown(): void {
		unset( $_GET['tab'] );
		parent::tearDown();
	}

	private function page(): Page {
		$p = $this->plugin();

		return new Page( $p['config'], $p['report'], $p['usage'] );
	}

	public function test_the_address_can_ask_for_the_convert_tab(): void {
		$_GET['tab'] = 'convert';
		$this->assertSame( 'convert', Page::tab() );
		$this->assertSame( 'convert', $this->page()->current_tab() );
		$this->assertTrue( $this->page()->data()['canConvert'] );
		$this->assertSame( 'convert', $this->page()->data()['tab'] );
	}

	public function test_someone_who_may_not_convert_gets_the_scan_tab(): void {
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'manage_options' !== $cap );
		$_GET['tab'] = 'convert';

		$page = $this->page();
		$this->assertSame( 'scan', $page->current_tab() );
		$this->assertSame( 'scan', $page->data()['tab'] );
		$this->assertFalse( $page->data()['canConvert'] );
	}

	public function test_the_help_has_a_convert_tab_without_dashes(): void {
		$ids = array_column( $this->page()->help(), 'id' );
		$this->assertContains( 'convert', $ids );
		foreach ( $this->page()->help() as $tab ) {
			$this->assertStringNotContainsString( "\u{2014}", $tab['content'] );
		}
	}
}
