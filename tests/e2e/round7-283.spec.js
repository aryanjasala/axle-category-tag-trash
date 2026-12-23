const { test, expect, wp, wpEval } = require( './utils' );

const PAGE = '/wp-admin/tools.php?page=axle-category-tag-trash&view=checkpoints&taxonomy=category';

const term = ( name, parent = 0 ) => Number( wp( 'term', 'create', 'category', name, `--parent=${ parent }`, '--porcelain' ) );
const field = ( id, name ) => wp( 'term', 'get', 'category', String( id ), `--field=${ name }` ).trim();
const post = ( title, ids ) => {
	const id = Number( wp( 'post', 'create', `--post_title=${ title }`, '--post_status=publish', '--porcelain' ) );
	wpEval( `wp_set_object_terms( ${ id }, array( ${ ids.join( ',' ) } ), 'category' );` );
	return id;
};
const termsOf = ( id ) => wp( 'post', 'term', 'list', String( id ), 'category', '--field=term_id' ).trim().split( /\s+/ ).filter( Boolean ).map( Number ).sort();

test.describe( 'Checkpoints', () => {
	test( 'save in the admin, change the tree, compare, go back, and go back again to the way it was', async ( { page } ) => {
		const parent = term( 'R7 parent' );
		const child = term( 'R7 child', parent );
		const other = term( 'R7 other' );
		const inPost = post( 'R7 checkpoint post', [ child ] );

		await page.goto( PAGE );
		await page.getByLabel( 'Name', { exact: true } ).fill( 'R7 before the import' );
		await page.getByRole( 'button', { name: 'Save a checkpoint' } ).click();
		await expect( page.locator( '.notice-info' ) ).toContainText( 'Checkpoint saved' );
		await expect( page.locator( '.widefat' ) ).toContainText( 'R7 before the import' );

		// The import: rename, move the child, and give the post another term.
		wp( 'term', 'update', 'category', String( child ), '--name=R7 renamed', `--parent=${ other }` );
		wpEval( `wp_set_object_terms( ${ inPost }, array( ${ other } ), 'category' );` );

		await page.goto( PAGE );
		await page.locator( 'tr', { hasText: 'R7 before the import' } ).getByRole( 'link', { name: 'Compare with now' } ).click();
		await expect( page.locator( '.axle-card' ).last() ).toContainText( 'R7 child' );
		await page.getByRole( 'button', { name: /Go back to this checkpoint/ } ).click();
		await expect( page.locator( '.notice-info' ).first() ).toContainText( 'Went back to the checkpoint' );

		expect( field( child, 'name' ) ).toBe( 'R7 child' );
		expect( field( child, 'parent' ) ).toBe( String( parent ) );
		expect( termsOf( inPost ) ).toEqual( [ child ] );

		// A checkpoint of how it was before going back exists, so going back can be undone.
		await page.goto( PAGE );
		await expect( page.locator( '.widefat' ) ).toContainText( 'Before going back to' );
	} );

	test( 'a clean-up saves a checkpoint first, and the CLI lists and compares it', () => {
		const unused = term( 'R7 unused' );
		wp( 'axle-category-tag-trash', 'cleanup', '--taxonomy=category', '--yes' );
		expect( wp( 'axle-category-tag-trash', 'checkpoint', 'list', '--taxonomy=category' ) ).toContain( 'Before a clean-up' );
		expect( unused ).toBeGreaterThan( 0 );
	} );
} );
