const { test, expect, wp } = require( './utils' );

const term = ( taxonomy, name ) => Number( wp( 'term', 'create', taxonomy, name, '--porcelain' ) );
const content = ( id ) => wp( 'post', 'get', String( id ), '--field=post_content' );
const loop = ( taxQuery ) => `<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","taxQuery":${ JSON.stringify( taxQuery ) }}} --><div class="wp-block-query"></div><!-- /wp:query -->`;
const page = ( title, body ) => Number( wp( 'post', 'create', '--post_type=page', '--post_status=publish', `--post_title=${ title }`, `--post_content=${ body }`, '--porcelain' ) );

test.describe( 'What pointed at a term follows it', () => {
	test( 'a merge repoints a Query Loop and a navigation link, and Undo puts them back', () => {
		const source = term( 'category', 'Round7 follow source' );
		const target = term( 'category', 'Round7 follow target' );
		const untouched = term( 'category', 'Round7 follow other' );
		const link = `<!-- wp:navigation-link {"label":"Source","type":"category","id":${ source },"kind":"taxonomy"} /-->`;
		const looped = loop( { category: [ source ] } );
		const loopPage = page( 'Round7 follow loop', looped );
		const navPage = page( 'Round7 follow nav', link );
		const otherPage = page( 'Round7 follow other page', loop( { category: [ untouched ] } ) );
		const otherBefore = content( otherPage );

		const output = wp( 'axle-category-tag-trash', 'merge', String( source ), String( target ), '--taxonomy=category' );
		expect( output ).toContain( 'now use' );

		expect( content( loopPage ) ).toContain( `"category":[${ target }]` );
		expect( content( loopPage ) ).not.toContain( `[${ source }]` );
		expect( content( navPage ) ).toContain( `"id":${ target }` );
		expect( content( otherPage ) ).toBe( otherBefore );

		const item = output.match( /restore (\d+)/ )[ 1 ];
		wp( 'axle-category-tag-trash', 'restore', item );

		expect( content( loopPage ) ).toContain( `"category":[${ source }]` );
		expect( content( navPage ) ).toContain( `"id":${ source }` );
	} );

	test( 'a move repoints a Query Loop to the new taxonomy, and Undo puts it back', () => {
		const tag = term( 'post_tag', 'Round7 follow tag' );
		const body = loop( { post_tag: [ tag ] } );
		const id = page( 'Round7 follow move', body );

		const output = wp( 'axle-category-tag-trash', 'move', String( tag ), '--from=post_tag', '--to=category' );
		const moveId = output.match( /move-undo (\w+)/ )[ 1 ];

		expect( content( id ) ).toContain( `"category":[${ tag }]` );
		expect( content( id ) ).not.toContain( 'post_tag' );

		wp( 'axle-category-tag-trash', 'move-undo', moveId );
		expect( content( id ) ).toContain( `"post_tag":[${ tag }]` );
	} );
} );
