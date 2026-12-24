// The "Works well with" line and the one review ask.
const { test, expect, wp } = require( './utils' );
const { expectNoSeriousA11yViolations } = require( './utils/a11y' );

const SCREEN = '/wp-admin/tools.php?page=axle-category-tag-trash';
const META = 'axle_category_tag_trash_review_ask';
const REVIEW = 'https://wordpress.org/support/plugin/axle-category-tag-trash/reviews/';

function forget() {
	wp( 'eval', `delete_metadata( 'user', 0, '${ META }', '', true ); delete_metadata( 'user', 0, 'axle_sessions_review_ask', '', true );` );
}

function state() {
	return JSON.parse( wp( 'eval', `echo wp_json_encode( get_user_meta( get_user_by( 'login', 'admin' )->ID, '${ META }', true ) );` ) );
}

function due() {
	wp( 'eval', `update_user_meta( get_user_by( 'login', 'admin' )->ID, '${ META }', array( 'due' => time(), 'shown' => 0, 'done' => 0 ) );` );
}

/** Deletes a new tag into the trash and restores it from the screen, as a person does. */
async function restoreFromTheScreen( page, name ) {
	const id = wp( 'term', 'create', 'post_tag', name, '--porcelain' );
	wp( 'term', 'delete', 'post_tag', id );
	await page.goto( SCREEN );
	const row = page.locator( '#the-list tr', { hasText: name } );
	await row.hover();
	await row.locator( '.actt-restore' ).click();
	await expect( page.locator( '.actt-restored' ) ).toContainText( name );
}

test.describe.serial( 'Review ask and the Works well with line', () => {
	const ask = ( page ) => page.locator( '.axle-ask' );

	test.beforeAll( () => {
		forget();
		wp( 'axle-category-tag-trash', 'delete', '--all', '--yes' );
	} );

	test.afterAll( () => {
		forget();
		wp( 'axle-category-tag-trash', 'delete', '--all', '--yes' );
	} );

	test( 'the line links the plugin it works with, and nothing is asked yet', async ( { page } ) => {
		await page.goto( SCREEN );
		await expect( page.locator( '.axle-family' ) ).toHaveText( 'Works well with Activity Log with Undo: it lists deleted, merged and restored terms.' );
		await expect( page.locator( '.axle-family a' ) ).toHaveAttribute( 'href', 'https://axlewp.com/plugins/activity-log-with-undo/' );
		await expect( ask( page ) ).toHaveCount( 0 );
	} );

	test( 'a restore from WP-CLI does not count', async ( { page } ) => {
		const id = wp( 'term', 'create', 'post_tag', 'From the shell', '--porcelain' );
		wp( 'term', 'delete', 'post_tag', id );
		wp( 'axle-category-tag-trash', 'restore', wp( 'axle-category-tag-trash', 'list', '--taxonomy=post_tag', '--format=ids' ) );
		await page.goto( SCREEN );
		await expect( ask( page ) ).toHaveCount( 0 );
	} );

	test( 'after a restore the next visit asks, only on this screen', async ( { page } ) => {
		await restoreFromTheScreen( page, 'Asked after' );
		await expect( ask( page ) ).toHaveCount( 0 );

		for ( const url of [ '/wp-admin/plugins.php', '/wp-admin/index.php' ] ) {
			await page.goto( url );
			await expect( ask( page ) ).toHaveCount( 0 );
			await expect( page.locator( '.axle-family' ) ).toHaveCount( 0 );
		}

		// A page with an error does not ask.
		wp( 'eval', `set_transient( 'axle_category_tag_trash_msg_' . get_user_by( 'login', 'admin' )->ID . '_e2eerror', array( 'notes' => array(), 'errors' => array( 'Nope.' ) ), 300 );` );
		await page.goto( `${ SCREEN }&actt_msg=e2eerror` );
		await expect( page.locator( '.notice-error' ) ).toContainText( 'Nope.' );
		await expect( ask( page ) ).toHaveCount( 0 );

		await page.goto( SCREEN );
		await expect( ask( page ) ).toContainText( 'That restore worked. If the plugin helped, a review on WordPress.org helps other people find it.' );
		await expect( ask( page ).getByRole( 'link', { name: /Write a review/ } ) ).toHaveAttribute( 'href', `${ REVIEW }#new-post` );
		await expectNoSeriousA11yViolations( page, { name: 'the ask and the line', include: [ '.axle-ask', '.axle-family' ] } );

		await page.setViewportSize( { width: 360, height: 740 } );
		await expect( ask( page ) ).toBeVisible();
		expect( await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth ) ).toBe( 0 );
	} );

	test( 'No thanks works from the keyboard and ends it for good', async ( { page } ) => {
		await page.goto( SCREEN );
		await ask( page ).getByRole( 'link', { name: /Write a review/ } ).focus();
		await page.keyboard.press( 'Tab' );
		await expect( ask( page ).getByRole( 'button', { name: 'No thanks' } ) ).toBeFocused();
		await page.keyboard.press( 'Enter' );

		await expect( page.locator( '.axle-family' ) ).toBeVisible();
		await expect( ask( page ) ).toHaveCount( 0 );
		expect( state().done ).toBeGreaterThan( 0 );

		await restoreFromTheScreen( page, 'Never again' );
		await page.goto( SCREEN );
		await expect( ask( page ) ).toHaveCount( 0 );
	} );

	test( 'Write a review saves the answer and opens the review form', async ( { page, context } ) => {
		forget();
		due();
		// WordPress.org is not part of the test.
		await context.route( 'https://wordpress.org/**', ( route ) => route.fulfill( { contentType: 'text/html', body: '<title>Reviews</title>' } ) );
		await page.goto( SCREEN );

		const [ popup ] = await Promise.all( [ context.waitForEvent( 'page' ), ask( page ).getByRole( 'link', { name: /Write a review/ } ).click() ] );
		expect( popup.url() ).toContain( REVIEW );
		await expect.poll( () => state().done ).toBeGreaterThan( 0 );

		await page.reload();
		await expect( ask( page ) ).toHaveCount( 0 );
	} );

	test( 'another Axle plugin having asked makes it wait', async ( { page } ) => {
		forget();
		due();
		wp( 'eval', `update_user_meta( get_user_by( 'login', 'admin' )->ID, 'axle_sessions_review_ask', array( 'due' => 1, 'shown' => time() - DAY_IN_SECONDS, 'done' => 0 ) );` );
		await page.goto( SCREEN );
		await expect( page.locator( '.axle-family' ) ).toBeVisible();
		await expect( ask( page ) ).toHaveCount( 0 );
	} );

	test( 'uninstall removes what it stored about people', () => {
		due();
		wp( 'eval', `define( 'WP_UNINSTALL_PLUGIN', 'axle-category-tag-trash/axle-category-tag-trash.php' ); require WP_PLUGIN_DIR . '/axle-category-tag-trash/uninstall.php';` );
		expect( wp( 'eval', `echo count( get_users( array( 'meta_key' => '${ META }', 'fields' => 'ids' ) ) );` ) ).toBe( '0' );
	} );
} );
