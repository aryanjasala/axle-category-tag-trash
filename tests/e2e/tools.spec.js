const { test, expect, wp, wpEval } = require( './utils' );

const PAGE = '/wp-admin/tools.php?page=axle-category-tag-trash';

const term = ( taxonomy, name, parent = 0 ) => Number( wp( 'term', 'create', taxonomy, name, `--parent=${ parent }`, '--porcelain' ) );
const exists = ( taxonomy, id ) => {
	try {
		wp( 'term', 'get', taxonomy, String( id ), '--field=term_id' );
		return true;
	} catch ( error ) {
		return false;
	}
};
const post = ( title, taxonomy, termIds ) => {
	const id = Number( wp( 'post', 'create', `--post_title=${ title }`, '--post_status=publish', '--porcelain' ) );
	wpEval( `wp_set_object_terms( ${ id }, array( ${ termIds.join( ',' ) } ), '${ taxonomy }' );` );
	return id;
};
const taxonomyOf = ( id ) => wpEval( `global $wpdb; echo $wpdb->get_var( $wpdb->prepare( "SELECT taxonomy FROM {$wpdb->term_taxonomy} WHERE term_id = %d", ${ id } ) );` ).trim();

test.describe( 'Clean up, Duplicates and Move', () => {
	test( 'clean up deletes unused tags, keeps used ones, and one Undo brings them all back', async ( { page } ) => {
		const unusedA = term( 'post_tag', 'Tools unused A' );
		const unusedB = term( 'post_tag', 'Tools unused B' );
		const used = term( 'post_tag', 'Tools used' );
		post( 'Tools cleanup post', 'post_tag', [ used ] );

		await page.goto( `${ PAGE }&view=cleanup&taxonomy=post_tag` );
		await expect( page.locator( '.actt-sources' ) ).toContainText( 'Tools unused A' );
		await expect( page.locator( '.actt-sources' ) ).not.toContainText( 'Tools used' );
		await page.getByRole( 'button', { name: 'Move these terms to the trash' } ).click();

		await expect( page.locator( '.notice-success' ) ).toContainText( 'went to the trash' );
		expect( exists( 'post_tag', unusedA ) ).toBe( false );
		expect( exists( 'post_tag', unusedB ) ).toBe( false );
		expect( exists( 'post_tag', used ) ).toBe( true );

		await page.locator( '.notice-success' ).getByRole( 'link', { name: 'Undo' } ).click();
		await expect( page.locator( '.notice-success' ).first() ).toBeVisible();
		expect( exists( 'post_tag', unusedA ) ).toBe( true );
		expect( exists( 'post_tag', unusedB ) ).toBe( true );
	} );

	test( 'clean up keeps a term that a menu links to', async ( { page } ) => {
		const linked = term( 'post_tag', 'Tools menu tag' );
		wpEval( `$menu = wp_create_nav_menu( 'Tools menu' ); wp_update_nav_menu_item( $menu, 0, array( 'menu-item-object-id' => ${ linked }, 'menu-item-object' => 'post_tag', 'menu-item-type' => 'taxonomy', 'menu-item-status' => 'publish' ) );` );

		await page.goto( `${ PAGE }&view=cleanup&taxonomy=post_tag` );
		await expect( page.locator( '.actt-page' ) ).not.toContainText( 'Tools menu tag' );
		expect( wp( 'axle-category-tag-trash', 'cleanup', '--taxonomy=post_tag', '--dry-run' ) ).toContain( 'unused' );
		expect( exists( 'post_tag', linked ) ).toBe( true );
	} );

	test( 'duplicates are grouped and merged with one Undo', async ( { page } ) => {
		const keep = term( 'post_tag', 'DupeWordPress' );
		const other = term( 'post_tag', 'Dupe Word-Press' );
		post( 'Dupe post 1', 'post_tag', [ keep ] );
		post( 'Dupe post 2', 'post_tag', [ keep ] );
		post( 'Dupe post 3', 'post_tag', [ other ] );

		await page.goto( `${ PAGE }&view=duplicates&taxonomy=post_tag` );
		const group = page.locator( 'fieldset.actt-dupe-group', { hasText: 'DupeWordPress' } );
		await expect( group ).toContainText( 'Dupe Word-Press' );
		await group.getByLabel( 'Merge this group into the one I keep' ).check();
		await page.getByRole( 'button', { name: 'Merge the checked groups' } ).click();

		await expect( page.locator( '.notice-success' ).first() ).toContainText( 'merged' );
		expect( exists( 'post_tag', other ) ).toBe( false );
		expect( wp( 'term', 'get', 'post_tag', String( keep ), '--field=count' ) ).toBe( '3' );

		await page.locator( '.notice-success' ).first().getByRole( 'link', { name: 'Undo' } ).click();
		expect( exists( 'post_tag', other ) ).toBe( true );
	} );

	test( 'the guard sends a near-duplicate tag to the existing one over REST', async ( { page, rest } ) => {
		term( 'post_tag', 'GuardWordPress' );

		await page.goto( `${ PAGE }&view=duplicates&taxonomy=post_tag` );
		await page.getByLabel( /use the existing one instead/ ).check();
		await page.locator( 'form', { has: page.getByLabel( /use the existing one instead/ ) } ).getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Setting saved' );

		const response = await rest( 'POST', '/wp/v2/tags', { name: 'Guard Word Press' } );
		expect( response.status ).toBe( 400 );
		expect( response.body.code ).toBe( 'term_exists' );
		expect( response.body.data.term_id ).toBeGreaterThan( 0 );

		const fresh = await rest( 'POST', '/wp/v2/tags', { name: 'Guard something else' } );
		expect( fresh.body.id ).toBeGreaterThan( 0 );
		wp( 'option', 'delete', 'axle_category_tag_trash_duplicate_guard' );
	} );

	test( 'same-named categories under different parents are not offered as duplicates', async ( { page } ) => {
		const books = term( 'category', 'ScopeBooks' );
		const movies = term( 'category', 'ScopeMovies' );
		term( 'category', 'ScopeReviews', books );
		term( 'category', 'ScopeReviews', movies );
		term( 'category', 'ScopeSame', books );
		term( 'category', 'Scope Same', books );

		await page.goto( `${ PAGE }&view=duplicates&taxonomy=category` );
		await expect( page.locator( 'fieldset.actt-dupe-group', { hasText: 'ScopeSame' } ) ).toHaveCount( 1 );
		await expect( page.locator( 'fieldset.actt-dupe-group', { hasText: 'ScopeReviews' } ) ).toHaveCount( 0 );
	} );

	test( 'a near-duplicate name in a tag list does not drop the other tags', async () => {
		const existing = term( 'post_tag', 'ListGuardTag' );
		wp( 'option', 'update', 'axle_category_tag_trash_duplicate_guard', '1' );
		const id = Number( wp( 'post', 'create', '--post_title=List guard post', '--post_status=publish', '--porcelain' ) );

		wpEval( `wp_set_current_user( 1 ); wp_set_post_terms( ${ id }, array( 'List Guard Tag', 'ListGuardFresh' ), 'post_tag' );` );

		const names = wp( 'post', 'term', 'list', String( id ), 'post_tag', '--field=name' ).split( '\n' ).sort();
		expect( names ).toEqual( [ 'ListGuardFresh', 'ListGuardTag' ] );
		expect( wp( 'post', 'term', 'list', String( id ), 'post_tag', '--field=term_id' ).split( '\n' ) ).toContain( String( existing ) );
		wp( 'option', 'delete', 'axle_category_tag_trash_duplicate_guard' );
	} );

	test( 'tags move to categories with their posts, the old address redirects, and Undo reverses it', async ( { page } ) => {
		wp( 'rewrite', 'structure', '/%postname%/' );
		const id = term( 'post_tag', 'Moved section' );
		const p = post( 'Moved post', 'post_tag', [ id ] );

		await page.goto( `${ PAGE }&view=move&from=post_tag&to=category` );
		await page.getByLabel( /Moved section/ ).check();
		await page.getByRole( 'button', { name: 'Preview the move' } ).click();
		await expect( page.locator( '.actt-page table.widefat' ) ).toContainText( 'Becomes a Category' );
		await page.getByRole( 'button', { name: 'Move these terms' } ).click();

		await expect( page.locator( '.notice-success' ).first() ).toContainText( 'moved' );
		expect( taxonomyOf( id ) ).toBe( 'category' );
		expect( wp( 'post', 'term', 'list', String( p ), 'category', '--field=term_id' ).split( '\n' ).map( Number ) ).toContain( id );

		const response = await page.request.get( '/tag/moved-section/', { maxRedirects: 0 } );
		expect( response.status() ).toBe( 301 );
		expect( response.headers().location ).toContain( '/category/moved-section/' );

		await page.locator( '.notice-success' ).first().getByRole( 'link', { name: 'Undo' } ).click();
		await expect( page.locator( '.notice-success' ).first() ).toContainText( 'undone' );
		expect( taxonomyOf( id ) ).toBe( 'post_tag' );
		const back = await page.request.get( '/tag/moved-section/', { maxRedirects: 0 } );
		expect( back.status() ).toBe( 200 );
	} );

	test( 'a move is refused for a term that clashes with one in the new taxonomy', async () => {
		const tag = term( 'post_tag', 'Clash name' );
		term( 'category', 'Clash name' );

		const output = wp( 'axle-category-tag-trash', 'move', String( tag ), '--from=post_tag', '--to=category', '--dry-run' );
		expect( output ).toContain( 'skipped' );
		expect( taxonomyOf( tag ) ).toBe( 'post_tag' );
	} );
} );
