<?php
/**
 * Tests for keeping WPML languages apart in the Duplicates tab.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Duplicates;
use AryanX\Axle\CategoryTagTrash\Merger;
use AryanX\Axle\CategoryTagTrash\Settings;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Same name in two languages is two terms. Without WPML nothing changes.
 */
final class Round8WpmlDuplicatesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'remove_accents' )->returnArg();
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'get_taxonomy' )->justReturn( (object) array( 'hierarchical' => false ) );
		Functions\when( 'get_terms' )->alias(
			static function ( $args ) {
				if ( 'id=>name' === ( $args['fields'] ?? '' ) ) {
					return array(
						10 => 'Blog',
						11 => 'Blog',
					);
				}
				$terms = array();
				foreach ( array( 10 => 100, 11 => 110 ) as $term_id => $tt_id ) {
					$term                   = new \WP_Term();
					$term->term_id          = $term_id;
					$term->term_taxonomy_id = $tt_id;
					$terms[]                = $term;
				}
				return $terms;
			}
		);
	}

	public function test_same_name_in_two_wpml_languages_is_not_a_duplicate(): void {
		Filters\expectApplied( 'wpml_is_translated_taxonomy' )->andReturn( true );
		Filters\expectApplied( 'wpml_element_language_code' )->andReturnUsing(
			static function ( $code, $args ) {
				return array(
					100 => 'en',
					110 => 'fr',
				)[ $args['element_id'] ];
			}
		);

		$index = ( new Duplicates( new Merger( new Trash( new Settings() ) ) ) )->index( 'post_tag' );

		$this->assertSame( array( array( 10 ), array( 11 ) ), array_values( $index ) );
		$this->assertTrue( Duplicates::translated( 'post_tag' ) );
	}

	public function test_without_wpml_they_still_group(): void {
		$index = ( new Duplicates( new Merger( new Trash( new Settings() ) ) ) )->index( 'post_tag' );

		$this->assertSame( array( array( 10, 11 ) ), array_values( $index ) );
		$this->assertFalse( Duplicates::translated( 'post_tag' ) );
	}
}
