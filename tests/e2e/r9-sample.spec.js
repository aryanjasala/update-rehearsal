// A site over the size limit, rehearsed with a sample. URH_SAMPLE_POSTS raises the number of posts.
const { test, expect, wp, wpEval } = require( './utils' );
const { FIXTURE, installFixture, removeFixture, offer } = require( './fixtures' );

const PAGE = '/wp-admin/tools.php?page=update-rehearsal';
const POSTS = Number( process.env.URH_SAMPLE_POSTS || 600 );
const KEY = `plugin:${ FIXTURE }`;

// Old posts no list shows: one plain, one with a shortcode nothing else uses.
let plain;
let rare;

test.describe( 'A sample of a big site', () => {
	test.setTimeout( 600_000 );

	test.beforeAll( () => {
		installFixture();
		// Random text, so that it does not shrink to nothing once zipped.
		[ plain, rare ] = JSON.parse(
			wpEval( `
				global $wpdb;
				$ids = array();
				for ( $i = 0; $i < ${ POSTS }; $i += 100 ) {
					$rows = array();
					for ( $j = $i; $j < min( ${ POSTS }, $i + 100 ); $j++ ) {
						$text = base64_encode( random_bytes( 18000 ) );
						if ( 1 === $j ) {
							$text .= ' [recipe_rare]';
						}
						$date   = gmdate( 'Y-m-d H:i:s', 1500000000 + $j * 60 );
						$rows[] = $wpdb->prepare( '(1, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)', $date, $date, $text, "Sample $j", 'publish', "urh-sample-$j", '', '', '', 'post' );
					}
					$wpdb->query( "INSERT INTO {$wpdb->posts} (post_author, post_date, post_date_gmt, post_content, post_title, post_status, post_name, to_ping, pinged, post_content_filtered, post_type) VALUES " . implode( ',', $rows ) );
				}
				$wpdb->query( "ANALYZE TABLE {$wpdb->posts}" );
				foreach ( array( 'urh-sample-0', 'urh-sample-1' ) as $name ) {
					$ids[] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s", $name ) );
				}
				echo wp_json_encode( $ids );
			` )
		);
		const estimate = JSON.parse( wp( 'update-rehearsal', 'estimate', '--fresh', '--format=json' ) )[ 0 ];
		wp( 'option', 'update', 'urh_e2e_cap', String( estimate.code_packed + 1.5 * 1048576 ) );
		offer( '1.4' );
	} );

	test.afterAll( () => {
		wpEval( `
			global $wpdb;
			$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_name LIKE 'urh-sample-%'" );
			delete_option( 'urh_e2e_cap' );
			delete_option( 'update_rehearsal_settings' );
			delete_option( 'update_rehearsal_latest' );
		` );
		removeFixture();
	} );

	test( 'the WP-CLI bundle holds the newest posts and the rare one, and says it is a sample', () => {
		const out = JSON.parse(
			wpEval( `
				$manifest = AryanX\\Axle\\UpdateRehearsal\\Plugin::instance()->builder()->build( array( 'sample' => true ), '/tmp/urh-sample.zip' );
				$zip = new ZipArchive();
				$zip->open( '/tmp/urh-sample.zip' );
				$sql = '';
				for ( $i = 0; $i < $zip->numFiles; $i++ ) {
					if ( 0 === strpos( $zip->getNameIndex( $i ), 'part-' ) ) {
						file_put_contents( '/tmp/urh-part.zip', $zip->getFromIndex( $i ) );
						$part = new ZipArchive();
						$part->open( '/tmp/urh-part.zip' );
						for ( $j = 0; $j < $part->numFiles; $j++ ) {
							if ( 0 === strpos( $part->getNameIndex( $j ), 'database/' ) ) {
								$sql .= $part->getFromIndex( $j );
							}
						}
						$part->close();
					}
				}
				unlink( '/tmp/urh-part.zip' );
				unlink( '/tmp/urh-sample.zip' );
				echo wp_json_encode( array( 'sample' => $manifest['sample'], 'rare' => false !== strpos( $sql, "'urh-sample-1'," ), 'plain' => false !== strpos( $sql, "'urh-sample-0'," ) ) );
			` )
		);

		expect( out.sample.posts_total ).toBeGreaterThanOrEqual( POSTS );
		expect( out.sample.posts ).toBeLessThan( 200 );
		expect( out.rare ).toBe( true );
		expect( out.plain ).toBe( false );
		expect( plain ).toBeLessThan( rare );
	} );

	test( 'the screen offers the sample, and a page with the rare shortcode still breaks in it', async ( { page } ) => {
		wpEval( `update_option( 'update_rehearsal_settings', array( 'extra_urls' => array( '/urh-sample-1/' ) ) );` );
		await page.goto( PAGE );
		await page.locator( `input[value="${ KEY }"]` ).check();
		await expect( page.locator( '.urh-sample-offer' ) ).toContainText( 'Too big to copy whole. Rehearse with a sample', { timeout: 60_000 } );
		await expect( page.locator( '#urh-start' ) ).toBeDisabled();

		await page.locator( '.urh-sample-start' ).click();

		await expect( page.locator( '.urh-verdict' ) ).toHaveClass( /urh-verdict-red/, { timeout: 480_000 } );
		await expect( page.locator( '.urh-sample-note' ) ).toContainText( /Tested on a sample: [\d,]+ of [\d,]+ posts/ );
		expect( wp( 'update-rehearsal', 'list', '--format=json' ) ).toContain( '(sample)' );
	} );
} );
