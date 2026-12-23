const { test, expect, wp } = require( './utils' );

test.describe( 'Where it is used loads after the edit screen', () => {
	test( 'lists the places through an ajax call, and says when nothing uses the term', async ( { page } ) => {
		const used = Number( wp( 'term', 'create', 'category', 'Round7 b8 used', '--porcelain' ) );
		const unused = Number( wp( 'term', 'create', 'category', 'Round7 b8 unused', '--porcelain' ) );
		const loop = `<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","taxQuery":{"category":[${ used }]}}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->`;
		wp( 'post', 'create', '--post_type=page', '--post_status=publish', '--post_title=Round7 b8 page', `--post_content=${ loop }`, '--porcelain' );

		const requests = [];
		page.on( 'request', ( request ) => {
			if ( request.url().includes( 'admin-ajax.php' ) && ( request.postData() || '' ).includes( 'axle_category_tag_trash_usage_field' ) ) {
				requests.push( request );
			}
		} );

		await page.goto( `/wp-admin/term.php?taxonomy=category&tag_ID=${ used }` );
		await expect( page.locator( '.actt-usage-field' ).getByRole( 'link', { name: /Round7 b8 page/ } ) ).toBeVisible();
		expect( requests.length ).toBe( 1 );

		await page.goto( `/wp-admin/term.php?taxonomy=category&tag_ID=${ unused }` );
		await expect( page.locator( '.actt-usage-field' ) ).toContainText( 'Nothing found' );
	} );
} );
