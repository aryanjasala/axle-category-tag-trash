// Round 8: deleting a term with a redirect target repoints its blocks, and a restore puts them back.
const { test, expect, wp } = require( './utils' );

const term = ( name ) => Number( wp( 'term', 'create', 'category', name, '--porcelain' ) );
const content = ( id ) => wp( 'post', 'get', String( id ), '--field=post_content' );

test.describe( 'A deleted term with a redirect target', () => {
	test( 'its Query Loop follows the target and comes back with the term', () => {
		const source = term( 'Round8 delete source' );
		const target = term( 'Round8 delete target' );
		const body = `<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","taxQuery":{"category":[${ source }]}}} --><div class="wp-block-query"></div><!-- /wp:query -->`;
		const id = Number( wp( 'post', 'create', '--post_type=page', '--post_status=publish', '--post_title=Round8 delete loop', `--post_content=${ body }`, '--porcelain' ) );

		wp( 'term', 'meta', 'update', String( source ), 'axle_category_tag_trash_redirect_to', String( target ) );
		wp( 'term', 'delete', 'category', String( source ) );
		expect( content( id ) ).toContain( `"category":[${ target }]` );

		const items = JSON.parse( wp( 'axle-category-tag-trash', 'list', '--format=json' ) );
		const item = items.find( ( row ) => row.name === 'Round8 delete source' );
		wp( 'axle-category-tag-trash', 'restore', String( item.id ) );
		expect( content( id ) ).toContain( `"category":[${ source }]` );
	} );
} );
