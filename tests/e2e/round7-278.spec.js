// Clean up keeps terms that Query Loops, Latest Posts blocks and navigation links use.
const { test, expect, wp } = require( './utils' );

const PAGE = '/wp-admin/tools.php?page=axle-category-tag-trash';

const term = ( name ) => Number( wp( 'term', 'create', 'category', name, '--porcelain' ) );
const exists = ( id ) => {
	try {
		wp( 'term', 'get', 'category', String( id ), '--field=term_id' );
		return true;
	} catch ( error ) {
		return false;
	}
};

test.describe( 'Clean up and block references', () => {
	test( 'a category used by a Query Loop or a navigation link is kept', async ( { page } ) => {
		const unused = term( 'R7 truly unused' );
		const looped = term( 'R7 used by a loop' );
		const linked = term( 'R7 used by a link' );

		const loop = `<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","taxQuery":{"category":[${ looped }]}}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->`;
		wp( 'post', 'create', '--post_type=page', '--post_status=publish', '--post_title=R7 loop page', `--post_content=${ loop }`, '--porcelain' );
		const link = `<!-- wp:navigation-link {"label":"Linked","type":"category","id":${ linked },"url":"http://localhost/category/r7/","kind":"taxonomy"} /-->`;
		wp( 'post', 'create', '--post_type=wp_navigation', '--post_status=publish', '--post_title=R7 navigation', `--post_content=${ link }`, '--porcelain' );

		await page.goto( `${ PAGE }&view=cleanup&taxonomy=category` );
		await expect( page.locator( '.actt-sources' ) ).toContainText( 'R7 truly unused' );
		await expect( page.locator( '.actt-page' ) ).not.toContainText( 'R7 used by a loop' );
		await expect( page.locator( '.actt-page' ) ).not.toContainText( 'R7 used by a link' );

		await page.getByRole( 'button', { name: 'Move these terms to the trash' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'went to the trash' );

		expect( exists( unused ) ).toBe( false );
		expect( exists( looped ) ).toBe( true );
		expect( exists( linked ) ).toBe( true );
	} );
} );
