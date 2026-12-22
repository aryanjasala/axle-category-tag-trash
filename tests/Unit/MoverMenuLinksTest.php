<?php
/**
 * Tests for how a move carries the menu links of a term.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Mover;
use AryanX\Axle\CategoryTagTrash\Redirects;
use Brain\Monkey\Functions;

final class MoverMenuLinksTest extends TestCase {

	public function test_menu_links_of_the_term_are_pointed_at_the_new_taxonomy(): void {
		$asked = array();
		Functions\when( 'get_posts' )->alias(
			static function ( $args ) use ( &$asked ) {
				$asked = $args;

				return array( 31, 32 );
			}
		);
		$written = array();
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$written ) {
				$written[ $id ] = array( $key, $value );

				return true;
			}
		);

		$method = new \ReflectionMethod( Mover::class, 'retarget_menu_links' );
		$method->setAccessible( true );
		$changed = $method->invoke( new Mover( new Redirects() ), 7, 'post_tag', 'category' );

		$this->assertSame( array( 31, 32 ), $changed );
		$this->assertSame( array( '_menu_item_object', 'category' ), $written[31] );
		$this->assertSame( 'post_tag', $asked['meta_query'][1]['value'] );
		$this->assertSame( 7, $asked['meta_query'][2]['value'] );
	}
}
