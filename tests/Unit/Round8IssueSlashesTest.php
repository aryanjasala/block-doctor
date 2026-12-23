<?php
/**
 * Scan results are stored as they were found.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace AryanX\Axle\BlockDoctor\Tests\Unit;

use AryanX\Axle\BlockDoctor\Issues;

final class Round8IssueSlashesTest extends PluginTestCase {

	public function test_an_excerpt_keeps_its_backslashes(): void {
		$issues = $this->plugin()['issues'];
		$record = array(
			'issues' => array(
				array(
					'kind'    => 'invalid',
					'excerpt' => 'C:\new\folder',
				),
			),
		);

		$method = new \ReflectionMethod( Issues::class, 'put' );
		$method->setAccessible( true );
		$method->invoke( $issues, 41, 'post', $record );

		$this->assertSame( $record, $this->meta[41][ Issues::META ] );
	}
}
