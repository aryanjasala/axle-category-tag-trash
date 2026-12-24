// A restored term keeps its Polylang language and its link to its translations.
const { test, expect, wp, wpEval } = require( './utils' );

test.describe( 'Polylang', () => {
	let active = false;

	test.beforeAll( () => {
		try {
			wp( 'plugin', 'install', 'polylang', '--activate' );
			active = 'yes' === wpEval( "echo function_exists( 'pll_set_term_language' ) ? 'yes' : 'no';" );
		} catch ( error ) {
			// The current Polylang needs a newer WordPress than the oldest one this plugin supports.
			active = false;
		}
		if ( active ) {
			wpEval( `
				foreach ( array( array( 'English', 'en', 'en_US' ), array( 'Français', 'fr', 'fr_FR' ) ) as $order => $language ) {
					if ( ! PLL()->model->get_language( $language[1] ) ) {
						PLL()->model->add_language( array( 'name' => $language[0], 'slug' => $language[1], 'locale' => $language[2], 'rtl' => false, 'term_group' => $order, 'no_default_cat' => true ) );
					}
				}
			` );
		}
	} );

	test.afterAll( () => {
		try {
			// Once active, Polylang redirects the next admin request to its setup, which ends any `wp plugin` command.
			wp( 'plugin', 'uninstall', 'polylang', '--deactivate', '--skip-plugins=polylang' );
		} catch ( error ) {
			// It was never installed.
		}
		// Polylang adds rewrite rules for its languages.
		wp( 'rewrite', 'flush', '--hard' );
		wp( 'site', 'empty', '--yes' );
		// That removed the languages too, so Polylang must not remember them on a second run.
		wpEval( "delete_transient( 'pll_languages_list' );" );
	} );

	test( 'a restored category keeps its language and its translations', () => {
		test.skip( ! active, 'Polylang could not be activated on this WordPress version.' );

		const ids = JSON.parse(
			wpEval( `
				$en = wp_insert_term( 'Recipes', 'category', array( 'slug' => 'recipes-en' ) );
				$fr = wp_insert_term( 'Recettes', 'category', array( 'slug' => 'recettes-fr' ) );
				pll_set_term_language( $en['term_id'], 'en' );
				pll_set_term_language( $fr['term_id'], 'fr' );
				pll_save_term_translations( array( 'en' => $en['term_id'], 'fr' => $fr['term_id'] ) );
				echo wp_json_encode( array( 'en' => $en['term_id'], 'fr' => $fr['term_id'] ) );
			` )
		);

		wp( 'term', 'delete', 'category', String( ids.fr ) );
		const [ itemId ] = wp( 'axle-category-tag-trash', 'list', '--format=ids' ).split( ' ' );
		wp( 'axle-category-tag-trash', 'restore', itemId );

		const state = JSON.parse(
			wpEval( `
				echo wp_json_encode( array(
					'language'     => pll_get_term_language( ${ ids.fr } ),
					'translations' => pll_get_term_translations( ${ ids.en } ),
				) );
			` )
		);
		expect( state.language ).toBe( 'fr' );
		expect( state.translations ).toEqual( { en: ids.en, fr: ids.fr } );
	} );
} );
