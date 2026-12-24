<?php
/**
 * Uninstall on multisite.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Tests\Unit;

use Brain\Monkey\Functions;

final class UninstallMultisiteTest extends TestCase {

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_every_site_is_cleaned(): void {
		define( 'WP_UNINSTALL_PLUGIN', 'update-rehearsal/update-rehearsal.php' );
		$blog    = 1;
		$deleted = array();
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_main_site_id' )->justReturn( 1 );
		Functions\when( 'get_sites' )->justReturn( array( 1, 2, 3 ) );
		Functions\when( 'switch_to_blog' )->alias(
			static function ( int $id ) use ( &$blog ) {
				$blog = $id;
			}
		);
		Functions\when( 'restore_current_blog' )->justReturn( true );
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'delete_option' )->alias(
			static function ( string $name ) use ( &$blog, &$deleted ) {
				if ( 'update_rehearsal_settings' === $name ) {
					$deleted[] = $blog;
				}
			}
		);
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'delete_metadata' )->justReturn( true );
		Functions\when( 'wp_unschedule_hook' )->justReturn( 0 );
		Functions\when( 'wp_upload_dir' )->justReturn( array( 'basedir' => '/nonexistent' ) );
		Functions\when( 'get_temp_dir' )->justReturn( '/nonexistent/' );
		Functions\when( 'trailingslashit' )->alias( static fn( $path ) => rtrim( $path, '/' ) . '/' );
		Functions\when( 'untrailingslashit' )->alias( static fn( $path ) => rtrim( $path, '/' ) );

		require dirname( __DIR__, 2 ) . '/uninstall.php';

		$this->assertSame( array( 1, 2, 3 ), $deleted );
	}
}
