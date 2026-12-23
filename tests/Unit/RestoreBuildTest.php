<?php
/**
 * Tests for building a rehearsal copy from an UpdraftPlus backup.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Tests\Unit;

use AryanX\Axle\UpdateRehearsal\Bundle\Builder;
use AryanX\Axle\UpdateRehearsal\Bundle\Code;
use AryanX\Axle\UpdateRehearsal\Bundle\Database;
use AryanX\Axle\UpdateRehearsal\Bundle\Estimate;
use AryanX\Axle\UpdateRehearsal\Restore\Restorer;
use AryanX\Axle\UpdateRehearsal\Restore\Updraft;
use AryanX\Axle\UpdateRehearsal\Settings;
use AryanX\Axle\UpdateRehearsal\TestUrls;
use AryanX\Axle\UpdateRehearsal\Updates;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;

/**
 * The whole path: find the set, read it, write the bundle.
 */
final class RestoreBuildTest extends PluginTestCase {

	private string $folder;

	private Builder $builder;

	private Updraft $updraft;

	protected function setUp(): void {
		parent::setUp();

		$this->folder                 = $this->tmp . '/updraft';
		$this->options['updraft_dir'] = $this->folder;
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'size_format' )->alias( static fn( $bytes ) => $bytes . ' B' );
		Functions\when( 'wp_date' )->alias( static fn( $format, $time = null ) => gmdate( 'Y-m-d H:i', (int) $time ) );
		Functions\when( 'number_format_i18n' )->returnArg();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'plugin_basename' )->justReturn( 'update-rehearsal/update-rehearsal.php' );
		Functions\when( 'home_url' )->justReturn( 'https://example.test' );
		Functions\when( 'get_bloginfo' )->justReturn( '7.2' );

		Functions\when( 'get_plugins' )->justReturn( array() );
		Functions\when( 'get_stylesheet' )->justReturn( 'live' );
		Functions\when( 'get_template' )->justReturn( 'live' );
		$theme = Mockery::mock( 'WP_Theme_Double' );
		$theme->shouldReceive( 'get' )->andReturn( '' );
		Functions\when( 'wp_get_theme' )->justReturn( $theme );

		$settings = new Settings();
		$urls     = Mockery::mock( TestUrls::class );
		$urls->shouldReceive( 'all' )->andReturn( array( array( 'path' => '/', 'label' => 'Home' ) ) );
		$this->updraft = new Updraft();
		$database      = new Database( $settings );
		$this->builder = new Builder( $settings, $database, Mockery::mock( Code::class ), Mockery::mock( Updates::class ), Mockery::mock( Estimate::class ), $urls, new Restorer( $settings, $database, $this->updraft ) );
	}

	/**
	 * Builds a bundle and returns its progress, manifest, SQL and files.
	 */
	private function build(): array {
		$state = $this->builder->create( array( 'backup' => BackupFixture::NONCE, 'user' => 1 ) );
		if ( $state instanceof \WP_Error ) {
			return array( 'error' => $state );
		}
		$turns = 0;
		while ( ! $state['done'] && 'failed' !== $state['phase'] && $turns++ < 50 ) {
			$state = $this->builder->step( $state['id'] );
		}
		if ( ! $state['done'] ) {
			return array( 'state' => $state );
		}
		$sql   = '';
		$files = array();
		foreach ( $state['files'] as $file ) {
			if ( 0 === strpos( $file['name'], 'part-' ) ) {
				$zip = new \ZipArchive();
				$zip->open( $this->builder->file( $state['id'], $file['name'] ) );
				for ( $i = 0; $i < $zip->count(); $i++ ) {
					$name = $zip->getNameIndex( $i );
					if ( 0 === strpos( $name, 'database/' ) ) {
						$sql .= $zip->getFromIndex( $i );
					} else {
						$files[] = $name;
					}
				}
				$zip->close();
			}
		}
		sort( $files );

		return array(
			'state'    => $state,
			'sql'      => $sql,
			'files'    => $files,
			'manifest' => json_decode( file_get_contents( $this->builder->file( $state['id'], 'manifest.json' ) ), true ),
		);
	}

	public function test_lists_the_sets_in_the_updraftplus_folder(): void {
		BackupFixture::write( $this->folder );
		file_put_contents( $this->folder . '/backup_2026-12-21-0300_My_Site_ffffffffffff-db.gz.crypt', 'x' );
		file_put_contents( $this->folder . '/notes.txt', 'x' );

		$sets = $this->updraft->sets();

		$this->assertSame( array( 'ffffffffffff', BackupFixture::NONCE ), array_keys( $sets ) );
		$this->assertSame( '', $sets[ BackupFixture::NONCE ]['problem'] );
		$this->assertStringContainsString( 'encrypted', $sets['ffffffffffff']['problem'] );
	}

	public function test_copy_keeps_secrets_and_messages_out(): void {
		BackupFixture::write( $this->folder );

		$sql = $this->build()['sql'];

		foreach ( array( 'sk_live_abc', 'hunter', 'real@person.test', 'hashhash', 'tok\'', 'sender@person.test', 'private message', '10.0.0.1', '_transient_x', '999' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $sql );
		}
		$this->assertStringContainsString( "-- table: bk_options\n", $sql );
		$this->assertStringContainsString( "'semi; colon, \\'quote\\' and \\\\ slash\\nnext'", $sql );
		$this->assertStringContainsString( 'CREATE TABLE `bk_gf_entry`', $sql );
		$this->assertStringNotContainsString( 'INSERT INTO `bk_gf_entry`', $sql );
		$this->assertStringNotContainsString( 'SET NAMES', $sql );
	}

	public function test_copy_takes_code_and_leaves_junk_secrets_and_dropins(): void {
		BackupFixture::write( $this->folder );

		$this->assertSame(
			array( 'wp-content/mu-plugins/must.php', 'wp-content/plugins/shop/shop.php', 'wp-content/themes/plain/style.css' ),
			$this->build()['files']
		);
	}

	public function test_manifest_describes_the_backup(): void {
		BackupFixture::write( $this->folder );

		$result   = $this->build();
		$manifest = $result['manifest'];

		$this->assertSame( 'restore', $manifest['kind'] );
		$this->assertSame( '6.9', $manifest['wp_branch'] );
		$this->assertSame( '8.3', $manifest['php'] );
		$this->assertSame( 'bk_', $manifest['site']['table_prefix'] );
		$this->assertSame( 'plain', $manifest['theme']['stylesheet'] );
		$this->assertSame( 'Shop', $manifest['plugins'][0]['name'] );
		$this->assertSame( 'restore:' . BackupFixture::NONCE, $manifest['updates'][0]['key'] );
		$this->assertSame( array( array( 'type' => 'plugin', 'name' => 'gone/gone.php' ) ), $manifest['missing'] );
		$this->assertContains( 'uploads', array_column( $manifest['not_covered'], 'id' ) );
	}

	public function test_the_bundle_leaves_nothing_but_its_own_folder_and_the_backup_is_untouched(): void {
		BackupFixture::write( $this->folder );
		$before = array_map( 'md5_file', glob( $this->folder . '/*' ) );

		$id = $this->build()['state']['id'];
		$this->builder->delete( $id );

		$this->assertSame( $before, array_map( 'md5_file', glob( $this->folder . '/*' ) ) );
		$this->assertSame( array(), glob( $this->tmp . '/uploads/update-rehearsal/*', GLOB_ONLYDIR ) );
	}

	/**
	 * @dataProvider bad_names
	 */
	public function test_an_archive_that_reaches_outside_its_folder_is_refused( string $name ): void {
		BackupFixture::write( $this->folder, array( 'plugins' => array( $name => 'x' ), 'themes' => BackupFixture::archives()['themes'] ) );

		$result = $this->build();

		$this->assertSame( 'update_rehearsal_backup_unsafe', $result['error']->get_error_code() );
	}

	public static function bad_names(): array {
		return array( array( 'plugins/../../wp-config.php' ), array( '../x.php' ), array( '/etc/x' ), array( 'plugins\\..\\x.php' ) );
	}

	public function test_a_database_without_a_core_table_does_not_pass(): void {
		BackupFixture::write( $this->folder, null, str_replace( 'bk_postmeta', 'bk_other', BackupFixture::sql() ) );

		$state = $this->build()['state'];

		$this->assertSame( 'failed', $state['phase'] );
		$this->assertStringContainsString( 'bk_postmeta', $state['error'] );
	}

	public function test_a_damaged_archive_says_which_file(): void {
		BackupFixture::write( $this->folder );
		file_put_contents( $this->folder . '/' . BackupFixture::BASE . 'uploads.zip', 'not a zip' );

		$result = $this->build();

		$this->assertStringContainsString( 'uploads.zip', $result['error']->get_error_message() );
	}

	public function test_a_database_over_the_limit_stops_with_a_message(): void {
		BackupFixture::write( $this->folder );
		Filters\expectApplied( 'update_rehearsal_backup_max_sql_bytes' )->andReturn( 1048576 );
		BackupFixture::write( $this->folder, null, BackupFixture::sql() . str_repeat( "# padding\n", 110000 ) . "DROP TABLE `x`;\n" );

		$state = $this->build()['state'];

		$this->assertSame( 'failed', $state['phase'] );
		$this->assertStringContainsString( 'update_rehearsal_backup_max_sql_bytes', $state['error'] );
	}

	public function test_someone_without_the_restore_capability_is_refused(): void {
		BackupFixture::write( $this->folder );
		Functions\when( 'user_can' )->justReturn( false );

		$this->assertSame( 'update_rehearsal_forbidden', $this->build()['error']->get_error_code() );
	}

	public function test_a_backup_of_a_network_is_refused(): void {
		BackupFixture::write( $this->folder, null, str_replace( 'multisite=0', 'multisite=1', BackupFixture::sql() ) );

		$this->assertSame( 'update_rehearsal_backup_multisite', $this->build()['error']->get_error_code() );
	}

	public function test_an_empty_archive_is_refused_and_left_where_it_is(): void {
		BackupFixture::write( $this->folder );
		$empty = $this->folder . '/' . BackupFixture::BASE . 'uploads.zip';
		file_put_contents( $empty, '' );

		$this->assertSame( 'update_rehearsal_backup_damaged', $this->build()['error']->get_error_code() );
		$this->assertFileExists( $empty );
	}

	public function test_a_report_of_a_restore_offers_nothing_to_do_for_real(): void {
		$this->assertSame(
			array(),
			\AryanX\Axle\UpdateRehearsal\Operations::real_links(
				array(
					array(
						'type' => 'restore',
						'key'  => 'restore:' . BackupFixture::NONCE,
					),
				)
			)
		);
	}

	public function test_an_unknown_backup_id_is_refused(): void {
		BackupFixture::write( $this->folder );

		$this->assertSame( 'update_rehearsal_no_backup', $this->builder->create( array( 'backup' => '../../x', 'user' => 1 ) )->get_error_code() );
	}
}
