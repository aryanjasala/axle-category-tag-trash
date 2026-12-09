// Restores that must not go wrong: whole branches, terms a filter let go,
// two restores at once, Undo after a very big delete, and notices only we write.
const { test, expect, wp, wpEval } = require( './utils' );

const TRASH = '/wp-admin/tools.php?page=axle-category-tag-trash';

const id = ( output ) => Number( output );
const parentOf = ( termId ) => id( wp( 'term', 'get', 'category', String( termId ), '--field=parent' ) );

/**
 * Adds a must-use plugin to the test site, or removes it when php is null.
 *
 * @param {string}      name File name without .php.
 * @param {string|null} php  Code after "<?php".
 */
function mu( name, php ) {
	const file = `ABSPATH . 'wp-content/mu-plugins/${ name }.php'`;
	if ( null === php ) {
		wpEval( `@unlink( ${ file } );` );
		return;
	}
	// Base64, so nothing in the code is read as PHP string syntax on the way.
	wpEval( `
		$dir = ABSPATH . 'wp-content/mu-plugins';
		if ( ! is_dir( $dir ) ) { mkdir( $dir ); }
		file_put_contents( ${ file }, base64_decode( '${ Buffer.from( '<?php ' + php ).toString( 'base64' ) }' ) );
	` );
}

/**
 * Gives a term a number of new published posts, with SQL so it stays fast.
 *
 * @param {number} termId   Term ID.
 * @param {string} taxonomy Taxonomy.
 * @param {number} count    Posts.
 */
function attachPosts( termId, taxonomy, count ) {
	wpEval( `
		global $wpdb;
		$tt   = (int) get_term( ${ termId }, '${ taxonomy }' )->term_taxonomy_id;
		$now  = current_time( 'mysql', true );
		$rows = array();
		for ( $i = 0; $i < ${ count }; $i++ ) {
			$rows[] = $wpdb->prepare( "( %s, %s, %s, 'publish', 'post', '', '', '', '' )", 'Attached post ' . $i, $now, $now );
		}
		$wpdb->query( "INSERT INTO {$wpdb->posts} ( post_title, post_date, post_date_gmt, post_status, post_type, post_content, post_excerpt, to_ping, pinged ) VALUES " . implode( ',', $rows ) );
		$first = (int) $wpdb->insert_id;
		$pairs = array();
		for ( $i = 0; $i < ${ count }; $i++ ) {
			$pairs[] = $wpdb->prepare( '( %d, %d, 0 )', $first + $i, $tt );
		}
		$wpdb->query( "INSERT INTO {$wpdb->term_relationships} ( object_id, term_taxonomy_id, term_order ) VALUES " . implode( ',', $pairs ) );
		wp_update_term_count_now( array( $tt ), '${ taxonomy }' );
	` );
}

test.describe( 'Restoring safely', () => {
	test.afterAll( () => {
		mu( 'ctt-e2e-keep', null );
		mu( 'ctt-e2e-gone', null );
		mu( 'ctt-e2e-teams', null );
		wp( 'site', 'empty', '--yes' );
	} );

	test( 'bulk delete a whole branch, then Undo puts every child back under its parent', async ( { page } ) => {
		const top = id( wp( 'term', 'create', 'category', 'Branch top', '--porcelain' ) );
		const parent = id( wp( 'term', 'create', 'category', 'Branch parent', `--parent=${ top }`, '--porcelain' ) );
		const one = id( wp( 'term', 'create', 'category', 'Branch child one', `--parent=${ parent }`, '--porcelain' ) );
		const two = id( wp( 'term', 'create', 'category', 'Branch child two', `--parent=${ parent }`, '--porcelain' ) );
		const grandchild = id( wp( 'term', 'create', 'category', 'Branch grandchild', `--parent=${ one }`, '--porcelain' ) );

		// Core deletes them in table order, the parent first, and moves each child up a level on the way.
		await page.goto( '/wp-admin/edit-tags.php?taxonomy=category' );
		for ( const termId of [ parent, one, two, grandchild ] ) {
			await page.locator( `#cb-select-${ termId }` ).check();
		}
		await page.locator( '#bulk-action-selector-top' ).selectOption( 'delete' );
		await page.locator( '#doaction' ).click();

		const notice = page.locator( '.axle-category-tag-trash-undo' );
		await expect( notice ).toContainText( '4 terms moved to' );
		await notice.getByRole( 'link', { name: 'Undo' } ).click();
		await expect( page.locator( '.actt-restored' ) ).toContainText( 'Branch parent' );

		expect( parentOf( parent ) ).toBe( top );
		expect( parentOf( one ) ).toBe( parent );
		expect( parentOf( two ) ).toBe( parent );
		expect( parentOf( grandchild ) ).toBe( one );
	} );

	test( 'a child restored before its parent moves back under it once the parent is restored', () => {
		const parent = id( wp( 'term', 'create', 'category', 'Order parent', '--porcelain' ) );
		const child = id( wp( 'term', 'create', 'category', 'Order child', `--parent=${ parent }`, '--porcelain' ) );

		// The child goes first, so the parent's snapshot has no children left.
		wp( 'term', 'delete', 'category', String( child ), String( parent ) );
		const [ parentItem, childItem ] = wp( 'axle-category-tag-trash', 'list', '--format=ids' ).split( ' ' );

		wp( 'axle-category-tag-trash', 'restore', childItem );
		expect( parentOf( child ) ).toBe( 0 );
		wp( 'axle-category-tag-trash', 'restore', parentItem );

		expect( parentOf( child ) ).toBe( parent );
	} );

	test( 'a term a filter lets go gets no "moved to the trash" notice and no Undo', async ( { page } ) => {
		mu( 'ctt-e2e-keep', 'add_filter( "axle_category_tag_trash_keep_term", function ( $keep, $term ) { return "let-go" === $term->slug ? false : $keep; }, 10, 2 );' );
		try {
			const tag = id( wp( 'term', 'create', 'post_tag', 'Let go', '--porcelain' ) );
			page.on( 'dialog', ( dialog ) => dialog.accept() );

			await page.goto( '/wp-admin/edit-tags.php?taxonomy=post_tag' );
			const before = await page.locator( '.axle-category-tag-trash-note a' ).textContent();
			const row = page.locator( `#tag-${ tag }` );
			await row.hover();
			await row.locator( '.delete-tag' ).click();
			await expect( row ).toHaveCount( 0 );

			const notice = page.locator( '.axle-category-tag-trash-undo' );
			await expect( notice ).toContainText( '"Let go" was deleted for good.' );
			await expect( notice ).not.toContainText( 'moved to' );
			await expect( notice.getByRole( 'button', { name: 'Undo' } ) ).toHaveCount( 0 );
			await expect( page.locator( '.axle-category-tag-trash-note a' ) ).toHaveText( before );
		} finally {
			mu( 'ctt-e2e-keep', null );
		}
	} );

	test( 'two restores of the same term at once bring it back once', async ( { page } ) => {
		const tag = id( wp( 'term', 'create', 'post_tag', 'Twice', '--porcelain' ) );
		attachPosts( tag, 'post_tag', 300 );
		wp( 'term', 'delete', 'post_tag', String( tag ) );

		await page.goto( TRASH );
		const row = page.locator( '#the-list tr', { hasText: 'Twice' } );
		const href = await row.locator( '.actt-restore' ).getAttribute( 'href' );

		// A double click on the link, or the same Undo in two tabs.
		await Promise.all( [ 0, 1, 2, 3 ].map( () => page.request.get( href, { maxRedirects: 0 } ) ) );

		expect( wp( 'term', 'list', 'post_tag', '--name=Twice', '--format=count' ) ).toBe( '1' );
		expect( id( wp( 'term', 'get', 'post_tag', String( tag ), '--field=count' ) ) ).toBe( 300 );
		expect( wp( 'axle-category-tag-trash', 'list', '--format=count' ) ).toBe( '0' );
	} );

	test( 'Undo after deleting hundreds of terms uses a short link and finishes in the background', async ( { page } ) => {
		test.setTimeout( 300_000 );
		const TERMS = 600;

		// A taxonomy whose plugin removes it right after its terms are deleted, as WooCommerce does with an attribute.
		mu( 'ctt-e2e-gone', 'add_action( "init", function () { register_taxonomy( "ctt_gone", "post", array( "show_ui" => true, "label" => "Gone" ) ); } );' );
		const items = JSON.parse(
			wpEval( `
				for ( $i = 0; $i < ${ TERMS }; $i++ ) {
					$term = wp_insert_term( 'Many ' . $i, 'post_tag' );
					wp_delete_term( $term['term_id'], 'post_tag' );
				}
				for ( $i = 0; $i < 20; $i++ ) {
					$term = wp_insert_term( 'Gone ' . $i, 'ctt_gone' );
					wp_delete_term( $term['term_id'], 'ctt_gone' );
				}
				$items = get_posts( array( 'post_type' => 'axle_ctt_item', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ) );
				// What a bulk delete in wp-admin leaves for the next screen's Undo notice.
				set_transient( 'axle_category_tag_trash_undo_' . get_user_by( 'login', 'admin' )->ID, $items, 300 );
				echo wp_json_encode( $items );
			` )
		);
		expect( items ).toHaveLength( TERMS + 20 );
		mu( 'ctt-e2e-gone', null );

		await page.goto( '/wp-admin/edit-tags.php?taxonomy=post_tag' );
		const notice = page.locator( '.axle-category-tag-trash-undo' );
		await expect( notice ).toContainText( `${ TERMS } terms moved to` );
		const undo = notice.getByRole( 'link', { name: 'Undo' } );
		expect( ( await undo.getAttribute( 'href' ) ).length ).toBeLessThan( 600 );

		await undo.click();
		await expect( page.locator( '.actt-restored' ) ).toContainText( 'are being restored in the background' );

		const count = () => id( wp( 'term', 'list', 'post_tag', '--search=Many', '--format=count' ) );
		expect( count() ).toBeLessThan( TERMS );
		for ( let run = 0; run < 30 && count() < TERMS; run++ ) {
			wp( 'cron', 'event', 'run', 'axle_category_tag_trash_restore_queue' );
		}
		expect( count() ).toBe( TERMS );
		expect( wpEval( "echo get_option( 'axle_category_tag_trash_restore_queue' ) ? 'queued' : 'empty';" ) ).toBe( 'empty' );
	} );

	test( 'notices only show text the plugin wrote, never text from the address', async ( { page } ) => {
		const phrase = 'Your site was hacked, call 555';
		const text = encodeURIComponent( phrase );

		for ( const url of [
			`${ TRASH }&actt_errors[]=${ text }&actt_notes[]=${ text }&actt_merging=1`,
			`${ TRASH }&view=redirects&actt_redirect_error=${ text }`,
			`${ TRASH }&view=redirect-old&item=1&actt_errors[]=${ text }`,
			`/wp-admin/edit-tags.php?taxonomy=category&actt_restored=1&actt_notes[]=${ text }`,
		] ) {
			await page.goto( url );
			await expect( page.locator( '#wpbody-content' ) ).not.toContainText( phrase );
		}
	} );

	test( 'what a restore brings back lists posts only for taxonomies on posts', async ( { page } ) => {
		mu( 'ctt-e2e-teams', 'add_action( "init", function () { register_taxonomy( "ctt_team", "user", array( "show_ui" => true, "public" => false, "label" => "Teams" ) ); } );' );
		try {
			const post = id( wp( 'post', 'create', '--post_title=Unrelated post', '--post_status=publish', '--porcelain' ) );
			// A user taxonomy keeps user IDs. This "user" has the same number as the post.
			wpEval( `$t = wp_insert_term( 'Ops team', 'ctt_team' ); wp_set_object_terms( ${ post }, array( (int) $t['term_id'] ), 'ctt_team' ); wp_delete_term( $t['term_id'], 'ctt_team' );` );

			await page.goto( TRASH );
			const row = page.locator( '#the-list tr', { hasText: 'Ops team' } );
			await expect( row.locator( '.column-attached' ) ).toContainText( '1 item' );
			await expect( row ).not.toContainText( 'Unrelated post' );
		} finally {
			mu( 'ctt-e2e-teams', null );
		}
	} );

	test( 'the merge screen counts the same posts as its preview', async ( { page } ) => {
		const source = id( wp( 'term', 'create', 'post_tag', 'Count source', '--porcelain' ) );
		const target = id( wp( 'term', 'create', 'post_tag', 'Count target', '--porcelain' ) );
		for ( const status of [ 'publish', 'publish', 'draft' ] ) {
			const post = id( wp( 'post', 'create', '--post_title=Count post', `--post_status=${ status }`, '--porcelain' ) );
			wpEval( `wp_set_object_terms( ${ post }, array( ${ source } ), 'post_tag' );` );
		}

		await page.goto( `${ TRASH }&view=merge&taxonomy=post_tag&terms=${ source }` );
		await expect( page.locator( '.actt-sources' ) ).toContainText( '3 posts' );

		await page.goto( `${ TRASH }&view=merge&taxonomy=post_tag&terms=${ source }&target=${ target }` );
		await expect( page.locator( '.actt-sources' ) ).toContainText( '3 posts' );
		await expect( page.getByRole( 'row', { name: /Count source/ } ).getByRole( 'cell' ).first() ).toHaveText( '3' );
	} );
} );
