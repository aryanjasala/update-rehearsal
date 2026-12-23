// Rehearsing the restore of an UpdraftPlus backup. The backup is written from the test site's own
// database and code, with the file names and SQL layout UpdraftPlus uses.
const https = require( 'https' );
const { test, expect, wp, wpEval } = require( './utils' );

const PAGE = '/wp-admin/tools.php?page=update-rehearsal';
const ID = 'e2e0123456ab';

const WRITE_BACKUP = `
global $wpdb;
$dir = WP_CONTENT_DIR . '/updraft';
wp_mkdir_p( $dir );
$base = $dir . '/backup_2026-12-20-0300_Test_${ ID }-';
$sql  = "# WordPress MySQL database backup\\n# WordPress Version: " . get_bloginfo( 'version' ) . ", running on PHP " . PHP_VERSION . " (test), MySQL 8\\n# Home URL: " . home_url() . "\\n# Table prefix: " . $wpdb->prefix . "\\n# Site info: multisite=0\\n# Site info: end\\n\\n/*!40101 SET NAMES utf8mb4 */;\\n";
foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) as $table ) {
	$create = $wpdb->get_row( "SHOW CREATE TABLE \`$table\`", ARRAY_N );
	$sql   .= "\\nDROP TABLE IF EXISTS \`$table\`;\\n\\n# Table structure of table \`$table\`\\n\\n" . $create[1] . ";\\n";
	$rows = array();
	foreach ( $wpdb->get_results( "SELECT * FROM \`$table\`", ARRAY_A ) as $row ) {
		$values = array();
		foreach ( $row as $value ) {
			$values[] = null === $value ? 'NULL' : "'" . str_replace( array( "\\0", "\\n", "\\r", "\\x1a" ), array( '\\\\0', '\\\\n', '\\\\r', '\\\\Z' ), str_replace( "'", "\\\\'", str_replace( '\\\\', '\\\\\\\\', $value ) ) ) . "'";
		}
		$rows[] = '(' . implode( ', ', $values ) . ')';
	}
	if ( $rows ) {
		$sql .= " \\nINSERT INTO \`$table\` VALUES " . implode( ",\\n ", $rows ) . ";\\n";
	}
}
file_put_contents( $base . 'db.gz', gzencode( $sql ) );
$pack = static function ( $entity, array $folders ) use ( $base ) {
	$zip = new ZipArchive();
	$zip->open( $base . $entity . '.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE );
	foreach ( $folders as $name => $folder ) {
		if ( is_file( $folder ) ) {
			$zip->addFile( $folder, $entity . '/' . $name );
			continue;
		}
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $folder, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$zip->addFile( $file->getPathname(), $entity . '/' . $name . substr( $file->getPathname(), strlen( $folder ) ) );
		}
	}
	$zip->close();
};
$plugins = array();
foreach ( (array) get_option( 'active_plugins' ) as $file ) {
	if ( 0 !== strpos( $file, 'update-rehearsal/' ) ) {
		$folder             = dirname( $file );
		$name               = '.' === $folder ? $file : $folder;
		$plugins[ $name ]   = WP_PLUGIN_DIR . '/' . $name;
	}
}
if ( ! $plugins ) {
	$plugins['index.php'] = WP_PLUGIN_DIR . '/index.php';
}
$pack( 'plugins', $plugins );
$themes = array();
foreach ( array_unique( array( get_stylesheet(), get_template() ) ) as $slug ) {
	$themes[ $slug ] = get_theme_root( $slug ) . '/' . $slug;
}
$pack( 'themes', $themes );
`;

const removeBackup = () => wpEval( "array_map( 'unlink', glob( WP_CONTENT_DIR . '/updraft/backup_*' ) );" );
const siteState = () => wpEval( "global $wpdb; echo md5( wp_json_encode( $wpdb->get_results( \"SELECT ID, post_modified, post_content FROM $wpdb->posts WHERE post_type <> 'upd_rehearsal' ORDER BY ID\" ) ) . get_option( 'siteurl' ) . wp_json_encode( get_option( 'active_plugins' ) ) );" );

function playgroundReachable() {
	if ( process.env.SKIP_NETWORK_TESTS ) {
		return Promise.resolve( false );
	}
	return new Promise( ( resolve ) => {
		const request = https.get( 'https://playground.wordpress.net/remote.html', { timeout: 10000, headers: { 'User-Agent': 'Mozilla/5.0 (update-rehearsal e2e)' } }, ( response ) => {
			response.resume();
			resolve( response.statusCode < 500 );
		} );
		request.on( 'timeout', () => {
			request.destroy();
			resolve( false );
		} );
		request.on( 'error', () => resolve( false ) );
	} );
}

test.describe( 'Update Rehearsal: restore a backup', () => {
	test.beforeAll( () => {
		wpEval( WRITE_BACKUP );
	} );

	test.afterAll( () => {
		removeBackup();
	} );

	test( 'the backup is listed, and Start waits for a choice', async ( { page } ) => {
		expect( wp( 'update-rehearsal', 'backups', '--format=ids' ) ).toBe( ID );

		await page.goto( PAGE );
		await page.getByLabel( 'Restore a backup' ).check();
		await expect( page.locator( '#urh-start' ) ).toBeDisabled();
		await page.getByLabel( /Backup of 2026-12-20 03:00/ ).check();
		await expect( page.locator( '#urh-start' ) ).toBeEnabled();
	} );

	test( 'WP-CLI builds a bundle from the backup', () => {
		const out = wp( 'update-rehearsal', 'bundle', `--backup=${ ID }`, '--output=/tmp/urh-restore.zip' );
		expect( out ).toContain( 'Success' );
	} );

	test( 'the restored copy opens, and the live site is left as it was @network', async ( { page } ) => {
		test.setTimeout( 330_000 );
		test.skip( ! ( await playgroundReachable() ), 'WordPress Playground is not reachable from here.' );
		const before = siteState();

		await page.goto( PAGE );
		await page.getByLabel( 'Restore a backup' ).check();
		await page.getByLabel( /Backup of 2026-12-20 03:00/ ).check();
		await page.locator( '#urh-start' ).click();

		await expect( page.locator( '.urh-verdict' ) ).toBeVisible( { timeout: 300_000 } );
		await expect( page.locator( '.urh-verdict .urh-badge' ) ).toHaveText( /Green|Amber/ );
		await expect( page.locator( '.urh-tables-failed' ) ).toHaveCount( 0 );
		await expect( page.locator( '.urh-meta' ) ).toContainText( 'UpdraftPlus backup of 2026-12-20 03:00' );
		expect( siteState() ).toBe( before );
	} );
} );
