// Before a term is deleted: what still points at it, on the core term screens.
const { test, expect, wp, wpEval, logInAs, expectNoSeriousA11yViolations } = require( './utils' );

const CATEGORIES = '/wp-admin/edit-tags.php?taxonomy=category';
const MU = 'ctt-e2e-sidebar';

const id = ( output ) => Number( output );

function mu( php ) {
	const file = `ABSPATH . 'wp-content/mu-plugins/${ MU }.php'`;
	if ( null === php ) {
		wpEval( `@unlink( ${ file } );` );
		return;
	}
	wpEval( `
		$dir = ABSPATH . 'wp-content/mu-plugins';
		if ( ! is_dir( $dir ) ) { mkdir( $dir ); }
		file_put_contents( ${ file }, base64_decode( '${ Buffer.from( '<?php ' + php ).toString( 'base64' ) }' ) );
	` );
}

/**
 * A category used in five places: a Query Loop on a page, a navigation link,
 * a classic menu, a Latest Posts widget and a link in a post.
 *
 * @param {string} prefix Unique name prefix.
 * @return {Object} IDs and the term's address.
 */
function seed( prefix ) {
	const slug = `${ prefix.toLowerCase() }-recipes`;
	const cat = id( wp( 'term', 'create', 'category', `${ prefix } Recipes`, `--slug=${ slug }`, '--porcelain' ) );
	const path = `/category/${ slug }/`;
	const loop = `<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","taxQuery":{"category":[${ cat }]}}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->`;
	const page = id( wp( 'post', 'create', '--post_type=page', '--post_status=publish', `--post_title=${ prefix } recipes page`, `--post_content=${ loop }`, '--porcelain' ) );
	const link = `<!-- wp:navigation-link {"label":"Recipes","type":"category","id":${ cat },"url":"http://localhost${ path }","kind":"taxonomy"} /-->`;
	const nav = id( wp( 'post', 'create', '--post_type=wp_navigation', '--post_status=publish', `--post_title=${ prefix } header navigation`, `--post_content=${ link }`, '--porcelain' ) );
	const post = id( wp( 'post', 'create', '--post_status=publish', `--post_title=${ prefix } linking post`, `--post_content=<p>See <a href="${ path }">our recipes</a>.</p>`, '--porcelain' ) );
	const menu = id( wp( 'menu', 'create', `${ prefix } main menu`, '--porcelain' ) );
	wp( 'menu', 'item', 'add-term', String( menu ), 'category', String( cat ) );
	wpEval( `
		update_option( 'widget_block', array( 2 => array( 'content' => '<!-- wp:latest-posts {"categories":[{"id":${ cat },"value":"Recipes"}]} /-->' ), '_multiwidget' => 1 ) );
		update_option( 'sidebars_widgets', array( 'ctt-sidebar' => array( 'block-2' ), 'array_version' => 3 ) );
	` );
	return { cat, page, nav, post, menu, path };
}

test.describe( 'Before you delete: what still points at it', () => {
	test.beforeAll( () => {
		// A widget area, which a block theme does not have.
		mu( 'add_action( "widgets_init", function () { register_sidebar( array( "id" => "ctt-sidebar", "name" => "Test sidebar" ) ); } );' );
	} );

	test.afterAll( () => {
		mu( null );
		wpEval( "delete_option( 'widget_block' ); delete_option( 'sidebars_widgets' );" );
		wp( 'site', 'empty', '--yes' );
	} );

	test( 'deleting a used category from its row shows where it is used, and a redirect picked there is kept', async ( { page, request } ) => {
		const ids = seed( 'Row' );
		const target = id( wp( 'term', 'create', 'category', 'Row news', '--porcelain' ) );
		const dialogs = [];
		page.on( 'dialog', ( dialog ) => {
			dialogs.push( dialog.message() );
			dialog.accept();
		} );

		await page.goto( CATEGORIES );
		const row = page.locator( `#tag-${ ids.cat }` );
		await row.hover();
		await row.locator( '.delete-tag' ).click();

		const box = page.locator( '.actt-usage-row .actt-usage' );
		await expect( box ).toContainText( '"Row Recipes" is still used in 5 places.' );
		await expect( box.getByRole( 'link', { name: 'Page "Row recipes page"' } ) ).toBeVisible();
		await expect( box ).toContainText( 'A Query Loop shows posts from this term. After the delete it no longer finds them.' );
		await expect( box.getByRole( 'link', { name: 'Navigation Menu "Row header navigation"' } ) ).toBeVisible();
		await expect( box ).toContainText( 'A navigation link points to this term.' );
		await expect( box.getByRole( 'link', { name: 'Menu "Row main menu"' } ) ).toBeVisible();
		await expect( box ).toContainText( 'WordPress removes the link with the term, and Undo puts it back.' );
		await expect( box.getByRole( 'link', { name: 'Widget in "Test sidebar"' } ) ).toBeVisible();
		await expect( box ).toContainText( 'A Latest Posts block shows posts from this term.' );
		await expect( box.getByRole( 'link', { name: 'Post "Row linking post"' } ) ).toBeVisible();
		await expect( box ).toContainText( 'Links to the address of this term.' );
		await expect( box.locator( '.actt-usage__title' ) ).toBeFocused();
		await expectNoSeriousA11yViolations( page, { name: 'delete check', include: [ '.actt-usage-row' ] } );

		// Nothing is deleted yet.
		expect( wp( 'term', 'get', 'category', String( ids.cat ), '--field=name' ) ).toBe( 'Row Recipes' );
		expect( dialogs ).toEqual( [] );

		await box.getByLabel( 'Send its address to' ).selectOption( { label: 'Row news' } );
		await box.getByRole( 'button', { name: 'Delete', exact: true } ).click();

		// Core's delete runs, without asking a second time, and the Undo notice follows.
		await expect( row ).toHaveCount( 0 );
		await expect( page.locator( '.actt-usage-row' ) ).toHaveCount( 0 );
		await expect( page.locator( '.axle-category-tag-trash-undo' ) ).toContainText( '"Row Recipes" moved to Category & Tag Trash.' );
		expect( dialogs ).toEqual( [] );

		const old = await request.get( ids.path, { maxRedirects: 0 } );
		expect( old.status() ).toBe( 301 );
		expect( old.headers().location ).toContain( '/category/row-news/' );
		expect( id( wp( 'term', 'get', 'category', String( target ), '--field=term_id' ) ) ).toBe( target );
	} );

	test( 'Cancel keeps the term, and a term used nowhere is deleted the way core does it', async ( { page } ) => {
		const ids = seed( 'Cancel' );
		const unused = id( wp( 'term', 'create', 'category', 'Cancel unused', '--porcelain' ) );
		const dialogs = [];
		page.on( 'dialog', ( dialog ) => {
			dialogs.push( dialog.message() );
			dialog.accept();
		} );

		await page.goto( CATEGORIES );
		const row = page.locator( `#tag-${ ids.cat }` );
		await row.hover();
		await row.locator( '.delete-tag' ).click();
		const box = page.locator( '.actt-usage-row .actt-usage' );
		await expect( box ).toBeVisible();
		await box.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( box ).toHaveCount( 0 );
		await expect( row ).toBeVisible();

		// Escape closes it too.
		await row.hover();
		await row.locator( '.delete-tag' ).click();
		await expect( box ).toBeVisible();
		await page.keyboard.press( 'Escape' );
		await expect( box ).toHaveCount( 0 );
		expect( wp( 'term', 'get', 'category', String( ids.cat ), '--field=name' ) ).toBe( 'Cancel Recipes' );

		const plain = page.locator( `#tag-${ unused }` );
		await plain.hover();
		await plain.locator( '.delete-tag' ).click();
		await expect( plain ).toHaveCount( 0 );
		expect( dialogs ).toHaveLength( 1 );
		await expect( page.locator( '.actt-usage-row' ) ).toHaveCount( 0 );
	} );

	test( 'bulk delete shows which selected terms are still used, then deletes them all', async ( { page } ) => {
		const ids = seed( 'Bulk' );
		const unused = id( wp( 'term', 'create', 'category', 'Bulk unused', '--porcelain' ) );

		await page.goto( CATEGORIES );
		await page.locator( `#cb-select-${ ids.cat }` ).check();
		await page.locator( `#cb-select-${ unused }` ).check();
		await page.locator( '#bulk-action-selector-top' ).selectOption( 'delete' );
		await page.locator( '#doaction' ).click();

		const box = page.locator( '.actt-usage-bulk .actt-usage' );
		await expect( box ).toContainText( '1 of the 2 selected terms is still used.' );
		await expect( box ).toContainText( 'Bulk Recipes' );
		await expect( box ).not.toContainText( 'Bulk unused' );
		await expect( page.locator( `#tag-${ ids.cat }` ) ).toBeVisible();

		await box.getByRole( 'button', { name: 'Delete selected terms' } ).click();
		const notice = page.locator( '.axle-category-tag-trash-undo' );
		await expect( notice ).toContainText( '2 terms moved to Category & Tag Trash.' );
		await expect( page.locator( `#tag-${ ids.cat }` ) ).toHaveCount( 0 );
		await expect( page.locator( `#tag-${ unused }` ) ).toHaveCount( 0 );
	} );

	test( 'the edit screen lists where the term is used, and Delete keeps a redirect picked but not saved', async ( { page, request } ) => {
		const ids = seed( 'Edit' );
		wp( 'term', 'create', 'category', 'Edit news' );
		page.on( 'dialog', ( dialog ) => dialog.accept() );

		await page.goto( `/wp-admin/term.php?taxonomy=category&tag_ID=${ ids.cat }` );
		const field = page.locator( '.actt-usage-field' );
		await expect( field ).toContainText( 'Where it is used' );
		await expect( field.getByRole( 'link', { name: 'Page "Edit recipes page"' } ) ).toBeVisible();
		await expect( field.getByRole( 'link', { name: 'Menu "Edit main menu"' } ) ).toBeVisible();

		await page.locator( '#axle_category_tag_trash_redirect_to' ).selectOption( { label: 'Edit news' } );
		await page.locator( '#delete-link a.delete' ).click();
		await expect( page ).toHaveURL( /edit-tags\.php/ );

		const old = await request.get( ids.path, { maxRedirects: 0 } );
		expect( old.status() ).toBe( 301 );
		expect( old.headers().location ).toContain( '/category/edit-news/' );
	} );

	test( 'a term used nowhere says so on its edit screen', async ( { page } ) => {
		const tag = id( wp( 'term', 'create', 'post_tag', 'Lonely tag', '--porcelain' ) );
		await page.goto( `/wp-admin/term.php?taxonomy=post_tag&tag_ID=${ tag }` );
		await expect( page.locator( '.actt-usage-field' ) ).toContainText( 'Nothing found.' );
	} );

	test( 'a user who cannot read a draft is not shown its title', async ( { browser } ) => {
		const password = 'checker-Pass-123!';
		try {
			wp( 'role', 'create', 'tag_checker', 'Tag checker' );
		} catch ( error ) {
			// Left over from an earlier run.
		}
		wp( 'cap', 'add', 'tag_checker', 'read' );
		wp( 'cap', 'add', 'tag_checker', 'manage_categories' );
		try {
			wp( 'user', 'create', 'checker', 'checker@example.com', '--role=tag_checker', `--user_pass=${ password }` );
		} catch ( error ) {
			// Left over from an earlier run.
		}

		const cat = id( wp( 'term', 'create', 'category', 'Hidden draft category', '--porcelain' ) );
		const loop = `<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","taxQuery":{"category":[${ cat }]}}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->`;
		wp( 'post', 'create', '--post_type=page', '--post_status=draft', '--post_title=Secret launch plan', `--post_content=${ loop }`, '--porcelain' );

		const { context, page } = await logInAs( browser, 'checker', password );
		await page.goto( `/wp-admin/term.php?taxonomy=category&tag_ID=${ cat }` );
		const field = page.locator( '.actt-usage-field' );
		await expect( field ).toContainText( 'Page you cannot open' );
		await expect( field ).not.toContainText( 'Secret launch plan' );
		await context.close();

		try {
			wp( 'user', 'delete', 'checker', '--yes' );
			wp( 'role', 'delete', 'tag_checker' );
		} catch ( error ) {
			// Best effort.
		}
	} );
} );
