<?php
/**
 * Tests for naming the biggest file left out of the copy.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Tests\Unit;

use AryanX\Axle\UpdateRehearsal\Admin\Page;
use AryanX\Axle\UpdateRehearsal\Bundle\Code;
use AryanX\Axle\UpdateRehearsal\Limits;
use AryanX\Axle\UpdateRehearsal\Settings;
use Brain\Monkey\Functions;

/**
 * The estimate says which skipped file is the biggest.
 */
final class Round8SkippedFileTest extends PluginTestCase {

	protected function setUp(): void {
		parent::setUp();

		$this->remove( WP_CONTENT_DIR );
		mkdir( WP_CONTENT_DIR . '/plugins/shop-kit/logs', 0777, true );
		foreach ( array(
			'shop-kit.php'   => 10,
			'debug.log'      => 50,
			'logs/error_log' => 900,
		) as $file => $size ) {
			file_put_contents( WP_CONTENT_DIR . '/plugins/shop-kit/' . $file, str_repeat( 'x', $size ) );
		}

		Functions\when( 'get_plugins' )->justReturn( array( 'shop-kit/shop-kit.php' => array( 'Name' => 'Shop Kit' ) ) );
		Functions\when( 'get_dropins' )->justReturn( array() );
		Functions\when( 'get_stylesheet' )->justReturn( 'none' );
		Functions\when( 'get_template' )->justReturn( 'none' );
		Functions\when( 'get_stylesheet_directory' )->justReturn( WP_CONTENT_DIR . '/themes/none' );
		Functions\when( 'get_template_directory' )->justReturn( WP_CONTENT_DIR . '/themes/none' );
		$this->options['active_plugins'] = array( 'shop-kit/shop-kit.php' );
	}

	protected function tearDown(): void {
		$this->remove( WP_CONTENT_DIR );
		parent::tearDown();
	}

	public function test_the_measurement_names_the_biggest_skipped_file(): void {
		$measurement = ( new Code( new Settings() ) )->measure( true );

		$this->assertSame(
			array(
				'name'  => 'plugins/shop-kit/logs/error_log',
				'bytes' => 900,
			),
			$measurement['skipped']
		);
		$this->assertSame( 10, $measurement['bytes'] );
	}

	public function test_nothing_skipped_names_nothing(): void {
		$biggest = null;
		Code::walk( WP_CONTENT_DIR . '/plugins/shop-kit', 'wp-content/plugins/shop-kit', array(), array(), true, $biggest );
		$this->assertNull( $biggest );

		Code::walk( WP_CONTENT_DIR . '/plugins/shop-kit', 'wp-content/plugins/shop-kit', Limits::skipped_paths(), array(), true, $biggest );
		$this->assertSame( 900, $biggest['bytes'] );
	}

	public function test_the_size_box_names_the_file(): void {
		$html = Page::estimate_html(
			array(
				'pending'        => false,
				'over_limit'     => false,
				'total_bytes'    => 1,
				'database_bytes' => 1,
				'code_bytes'     => 1,
				'max_bytes'      => 100,
				'excluded'       => array(),
				'measured'       => 0,
				'skipped_file'   => array(
					'name'  => 'plugins/shop-kit/error_log',
					'bytes' => 900,
				),
			)
		);

		$this->assertStringContainsString( 'The biggest file left out of the copy is plugins/shop-kit/error_log', $html );
	}
}
