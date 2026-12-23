const { test, expect, wp } = require( './utils' );

const term = ( name ) => Number( wp( 'term', 'create', 'post_tag', name, '--porcelain' ) );
const exists = ( id ) => {
	try {
		wp( 'term', 'get', 'post_tag', String( id ), '--field=term_id' );
		return true;
	} catch ( error ) {
		return false;
	}
};

test.describe( 'CLI clean-up asks first', () => {
	test( 'cleanup deletes nothing without --yes and works with it', () => {
		const id = term( 'Round7 cli unused' );

		// With nobody to answer the question, WP-CLI takes it as no and stops without an error code.
		expect( wp( 'axle-category-tag-trash', 'cleanup', '--taxonomy=post_tag' ) ).not.toContain( 'went to the trash' );
		expect( exists( id ) ).toBe( true );

		expect( wp( 'axle-category-tag-trash', 'cleanup', '--taxonomy=post_tag', '--yes' ) ).toContain( 'went to the trash' );
		expect( exists( id ) ).toBe( false );
	} );
} );
