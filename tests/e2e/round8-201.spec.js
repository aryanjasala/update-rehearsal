const { test, expect, wpEval } = require( './utils' );
const { FIXTURE, installFixture, removeFixture, offer } = require( './fixtures' );

const PAGE = '/wp-admin/tools.php?page=update-rehearsal';

// The queue turned on and nothing remembered. Each test acts well inside the 10 second countdown.
const reset = () => {
	wpEval( "delete_option( 'update_rehearsal_queue' ); delete_option( 'update_rehearsal_latest' ); delete_site_transient( 'update_plugins' ); update_option( 'update_rehearsal_settings', array( 'queue_updates' => true ) );" );
};

test.describe( 'Queued rehearsals', () => {
	test.beforeAll( () => {
		installFixture();
	} );

	test.beforeEach( () => {
		reset();
		offer( '1.1' );
	} );

	test.afterAll( () => {
		wpEval( "delete_option( 'update_rehearsal_queue' ); delete_option( 'update_rehearsal_settings' );" );
		removeFixture();
	} );

	test( 'the Updates screen marks a queued update and can cancel it', async ( { page } ) => {
		await page.goto( '/wp-admin/update-core.php' );
		const row = page.locator( 'form[name="upgrade-plugins"] tr', { has: page.locator( `input[value="${ FIXTURE }"]` ) } );
		await expect( row.locator( '.urh-mark' ) ).toContainText( 'Queued' );

		await row.getByRole( 'link', { name: 'Cancel' } ).click();
		await expect( row.locator( '.urh-mark' ) ).toContainText( 'Not rehearsed' );
	} );

	test( 'the queued rehearsal can be cancelled before it starts and stays cancelled', async ( { page } ) => {
		await page.goto( PAGE );
		await page.getByRole( 'button', { name: 'Cancel queued rehearsal' } ).click();
		await expect( page.locator( '.urh-queue' ) ).toHaveCount( 0 );

		await page.reload();
		await expect( page.locator( '.urh-queue' ) ).toHaveCount( 0 );
	} );

	test( 'a link to one item does not start the queue', async ( { page } ) => {
		await page.goto( `${ PAGE }&rehearse=${ encodeURIComponent( 'plugin:' + FIXTURE ) }` );
		await expect( page.locator( '#urh-start' ) ).toBeVisible();
		await expect( page.locator( '.urh-queue' ) ).toHaveCount( 0 );
	} );
} );
