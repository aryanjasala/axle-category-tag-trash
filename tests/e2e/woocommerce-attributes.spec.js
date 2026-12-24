// Deleting a WooCommerce product attribute, and getting it, its terms and its products back.
const { test, expect, wp, wpEval } = require( './utils' );

const TRASH = '/wp-admin/tools.php?page=axle-category-tag-trash';
const ATTRIBUTES = '/wp-admin/edit.php?post_type=product&page=product_attributes';

/** WooCommerce's newest release needs the newest WordPress; the older legs use 9.0. */
function installWooCommerce() {
	const [ major, minor ] = wp( 'core', 'version' ).split( '.' ).map( Number );
	const version = major > 7 || ( 7 === major && minor >= 1 ) ? [] : [ '--version=9.0.0' ];
	wp( 'plugin', 'install', 'woocommerce', ...version, '--force', '--activate' );
	// Its setup wizard would take over the first admin page.
	wpEval( "delete_transient( '_wc_activation_redirect' ); update_option( 'woocommerce_onboarding_profile', array( 'skipped' => true ) );" );
}

/**
 * A "Finish" attribute with three terms, on two simple products and one variable one.
 *
 * @return {Object} attribute ID and product IDs.
 */
function shop() {
	return JSON.parse(
		wpEval( `
			// A retry starts over.
			$old = wc_attribute_taxonomy_id_by_name( 'finish' );
			if ( $old ) {
				if ( ! taxonomy_exists( 'pa_finish' ) ) { register_taxonomy( 'pa_finish', 'product' ); }
				foreach ( get_terms( array( 'taxonomy' => 'pa_finish', 'hide_empty' => false, 'fields' => 'ids' ) ) as $term ) { wp_delete_term( $term, 'pa_finish' ); }
				wc_delete_attribute( $old );
				foreach ( get_posts( array( 'post_type' => 'axle_ctt_item', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $item ) { wp_delete_post( $item, true ); }
			}
			$id = wc_create_attribute( array( 'name' => 'Finish', 'slug' => 'finish', 'order_by' => 'name' ) );
			if ( ! taxonomy_exists( 'pa_finish' ) ) { register_taxonomy( 'pa_finish', 'product' ); }
			$terms = array();
			foreach ( array( 'Matte', 'Gloss', 'Satin' ) as $name ) {
				$terms[] = wp_insert_term( $name, 'pa_finish' )['term_id'];
			}
			$line = function ( $options, $variation = false ) use ( $id ) {
				$a = new WC_Product_Attribute();
				$a->set_id( $id );
				$a->set_name( 'pa_finish' );
				$a->set_options( $options );
				$a->set_visible( true );
				$a->set_variation( $variation );
				return $a;
			};
			$ids = array();
			foreach ( array( 'Frame' => array( $terms[0] ), 'Lamp' => array( $terms[1], $terms[2] ) ) as $name => $options ) {
				$p = new WC_Product_Simple();
				$p->set_name( $name );
				$p->set_attributes( array( $line( $options ) ) );
				$ids[] = $p->save();
			}
			$v = new WC_Product_Variable();
			$v->set_name( 'Table' );
			$v->set_attributes( array( $line( array( $terms[0], $terms[1] ), true ) ) );
			$ids[] = $v->save();
			$one = new WC_Product_Variation();
			$one->set_parent_id( $ids[2] );
			$one->set_attributes( array( 'pa_finish' => 'gloss' ) );
			$one->set_regular_price( '10' );
			$ids[] = $one->save();
			echo wp_json_encode( array( 'attribute' => $id, 'products' => $ids ) );
		` ).split( '\n' ).pop()
	);
}

/** Terms, product assignments and the chosen variation, as one comparable object. */
function state( ids ) {
	return JSON.parse(
		wpEval( `
			$out = array( 'terms' => array(), 'products' => array() );
			if ( taxonomy_exists( 'pa_finish' ) ) {
				foreach ( get_terms( array( 'taxonomy' => 'pa_finish', 'hide_empty' => false, 'orderby' => 'id' ) ) as $t ) {
					$out['terms'][] = array( $t->term_id, $t->slug, $t->name, $t->count );
				}
				foreach ( array( ${ ids.slice( 0, 3 ).join( ',' ) } ) as $id ) {
					$out['products'][] = wp_get_object_terms( $id, 'pa_finish', array( 'fields' => 'slugs' ) );
				}
			}
			$out['variation'] = wc_get_product( ${ ids[ 3 ] } )->get_attributes();
			echo wp_json_encode( $out );
		` ).split( '\n' ).pop()
	);
}

/** Row actions sit off the screen until their row is hovered, and scrolling to them can end the hover. */
async function rowAction( row, selector ) {
	await expect( async () => {
		await row.hover();
		await row.locator( selector ).click( { timeout: 5000 } );
	} ).toPass( { timeout: 30_000 } );
}

const items = () => JSON.parse( wp( 'axle-category-tag-trash', 'list', '--format=json' ) || '[]' );

test.describe( 'WooCommerce product attributes', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeAll( () => {
		test.setTimeout( 300_000 );
		installWooCommerce();
		wp( 'axle-category-tag-trash', 'delete', '--all', '--yes' );
	} );

	test.afterAll( () => {
		wp( 'axle-category-tag-trash', 'delete', '--all', '--yes' );
		wp( 'plugin', 'deactivate', 'woocommerce' );
	} );

	let data;
	let before;

	test( 'deleting an attribute is one row, and restoring it brings everything back', async ( { page } ) => {
		data = shop();
		before = state( data.products );
		expect( before.terms ).toHaveLength( 3 );

		await page.goto( ATTRIBUTES );
		let question = '';
		page.once( 'dialog', async ( dialog ) => {
			question = dialog.message();
			await dialog.accept();
		} );
		await rowAction( page.locator( 'tr', { hasText: 'Finish' } ), 'a.delete' );
		await expect.poll( () => items().length ).toBe( 1 );
		expect( question ).toContain( 'You can restore it for 30 days' );

		await page.goto( TRASH );
		const row = page.locator( '#the-list tr', { hasText: 'Finish' } );
		await expect( row ).toContainText( 'Product attribute' );
		await expect( row ).toContainText( '3 terms, 3 products' );
		await expect( page.locator( '#the-list tr', { hasText: 'Matte' } ) ).toHaveCount( 0 );

		await rowAction( row, '.actt-restore-attribute' );
		await expect( page.locator( '.actt-attribute' ) ).toContainText( 'Brings back 3 terms. They were on 3 products.' );
		await page.getByRole( 'button', { name: 'Restore the attribute' } ).click();
		await expect( page.locator( '.actt-restored-attribute' ) ).toContainText( 'Finish' );

		expect( state( data.products ) ).toEqual( before );
		expect( items() ).toHaveLength( 0 );
	} );

	test( 'terms trashed without their attribute get it created again', async ( { page } ) => {
		// What versions before attributes were kept left behind.
		wpEval( `
			add_filter( 'axle_category_tag_trash_keep_attribute', '__return_false' );
			wc_delete_attribute( wc_attribute_taxonomy_id_by_name( 'finish' ) );
		` );
		expect( items() ).toHaveLength( 3 );

		await page.goto( TRASH );
		await rowAction( page.locator( '#the-list tr', { hasText: 'Matte' } ), '.actt-restore-attribute' );
		await expect( page.locator( '.actt-attribute' ) ).toContainText( 'It is created as "finish"' );
		await page.getByRole( 'button', { name: 'Create the attribute and restore' } ).click();
		await expect( page.locator( '.actt-restored-attribute' ) ).toBeVisible();

		expect( state( data.products ) ).toEqual( before );
	} );

	test( 'a taken slug restores into the existing attribute, and WP-CLI restores one', async ( { page } ) => {
		wpEval( "wc_delete_attribute( wc_attribute_taxonomy_id_by_name( 'finish' ) );" );
		const item = items()[ 0 ];
		expect( item.kind ).toBe( 'attribute' );

		wpEval( "wc_create_attribute( array( 'name' => 'Finish', 'slug' => 'finish' ) );" );
		wpEval( "wp_insert_term( 'Matte', 'pa_finish' );" );

		await page.goto( `${ TRASH }&view=attribute&item=${ item.id }` );
		await expect( page.locator( '.actt-attribute' ) ).toContainText( 'nothing is added twice: Matte' );
		await page.getByRole( 'button', { name: 'Restore the terms into the existing attribute' } ).click();
		await expect( page.locator( '.actt-restored-attribute' ) ).toBeVisible();

		let now = state( data.products );
		expect( now.products ).toEqual( before.products );
		expect( now.terms.map( ( term ) => term[ 1 ] ).sort() ).toEqual( [ 'gloss', 'matte', 'satin' ] );

		wpEval( "wc_delete_attribute( wc_attribute_taxonomy_id_by_name( 'finish' ) );" );
		wp( 'axle-category-tag-trash', 'restore', String( items()[ 0 ].id ) );
		now = state( data.products );
		expect( now.products ).toEqual( before.products );
		expect( now.variation ).toEqual( before.variation );
	} );
} );
