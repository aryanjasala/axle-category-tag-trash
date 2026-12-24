// A parent and a child term deleted together and restored one by one: posts and
// menu links end up as they were, whichever order is used.
const { test, expect, wp, wpEval } = require( './utils' );

const id = ( output ) => Number( output );

/**
 * A parent and a child category, three posts and a menu that nests the child's link under the parent's.
 *
 * @param {string} name Prefix that keeps runs apart.
 * @return {Object} IDs.
 */
function build( name ) {
	const parent = id( wp( 'term', 'create', 'category', `${ name } parent`, '--porcelain' ) );
	const child = id( wp( 'term', 'create', 'category', `${ name } child`, `--parent=${ parent }`, '--porcelain' ) );
	const posts = [ [ parent ], [ child ], [ parent, child ] ].map( ( terms, index ) => {
		const post = id( wp( 'post', 'create', `--post_title=${ name } post ${ index }`, '--post_status=publish', '--porcelain' ) );
		wp( 'post', 'term', 'set', String( post ), 'category', ...terms.map( String ), '--by=id' );
		return post;
	} );
	const menu = id( wp( 'menu', 'create', `${ name } menu`, '--porcelain' ) );
	const top = id( wp( 'menu', 'item', 'add-term', String( menu ), 'category', String( parent ), '--title=Top', '--porcelain' ) );
	const sub = id( wp( 'menu', 'item', 'add-term', String( menu ), 'category', String( child ), '--title=Sub', `--parent-id=${ top }`, '--porcelain' ) );

	return { parent, child, posts, menu, top, sub };
}

/**
 * What a visitor would see: each post's categories, and each menu link with the link it sits under.
 *
 * @param {Object} site From build().
 * @return {Object} State.
 */
function state( site ) {
	return JSON.parse(
		wpEval( `
			$out = array( 'posts' => array(), 'menu' => array() );
			foreach ( array( ${ site.posts.join( ',' ) } ) as $post ) {
				$names = wp_list_pluck( get_the_category( $post ), 'name' );
				sort( $names );
				$out['posts'][] = $names;
			}
			$items  = wp_get_nav_menu_items( ${ site.menu } ) ?: array();
			$titles = wp_list_pluck( $items, 'title', 'ID' );
			foreach ( $items as $item ) {
				$out['menu'][] = $item->title . ' under ' . ( $titles[ (int) $item->menu_item_parent ] ?? 'nothing' );
			}
			sort( $out['menu'] );
			echo wp_json_encode( $out );
		` )
	);
}

const remove = ( termId ) => wp( 'term', 'delete', 'category', String( termId ) );

function restore( termId ) {
	const item = wpEval( `echo AryanX\\Axle\\CategoryTagTrash\\Plugin::instance()->trash()->find_latest_for_term( ${ termId }, 'category' );` );
	wp( 'axle-category-tag-trash', 'restore', item );
}

test.describe( 'Restoring a parent and a child one by one', () => {
	test.afterAll( () => {
		wp( 'site', 'empty', '--yes' );
	} );

	for ( const deleted of [ 'parent', 'child' ] ) {
		for ( const restored of [ 'parent', 'child' ] ) {
			test( `${ deleted } deleted first, ${ restored } restored first`, () => {
				const site = build( `Order ${ deleted } ${ restored }` );
				const before = state( site );
				const other = ( key ) => ( 'parent' === key ? 'child' : 'parent' );

				remove( site[ deleted ] );
				remove( site[ other( deleted ) ] );
				restore( site[ restored ] );
				restore( site[ other( restored ) ] );

				expect( state( site ) ).toEqual( before );
			} );
		}
	}

	test( 'what a person changed in between is left as they set it', () => {
		const site = build( 'Edited' );
		const extra = id( wp( 'term', 'create', 'category', 'Edited extra', '--porcelain' ) );
		const elsewhere = id( wp( 'menu', 'item', 'add-custom', String( site.menu ), 'Elsewhere', 'https://example.org/', '--porcelain' ) );

		remove( site.parent );
		// The person moves the child's link under another one, then the child goes too.
		wpEval( `update_post_meta( ${ site.sub }, '_menu_item_menu_item_parent', '${ elsewhere }' );` );
		remove( site.child );
		// And files the post that had both under one more category, keeping the default one.
		wp( 'post', 'term', 'add', String( site.posts[ 2 ] ), 'category', String( extra ), '--by=id' );

		restore( site.parent );
		restore( site.child );

		const after = state( site );
		expect( after.posts[ 2 ] ).toEqual( [ 'Edited child', 'Edited extra', 'Edited parent', 'Uncategorized' ] );
		expect( after.menu ).toContain( 'Sub under Elsewhere' );
	} );
} );
