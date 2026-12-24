<?php
/**
 * A restored menu link keeps the backslashes in its label.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Restorer;
use AryanX\Axle\CategoryTagTrash\Snapshot;
use Brain\Monkey\Functions;

final class Round8MenuSlashesTest extends TestCase {

	public function test_a_backslash_in_a_menu_label_is_restored(): void {
		$saved = array();

		Functions\when( 'wp_get_nav_menu_object' )->justReturn( (object) array() );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_post_field' )->justReturn( 1 );
		Functions\when( 'add_post_meta' )->justReturn( 1 );
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'wp_slash' )->alias(
			static function ( $value ) {
				return is_array( $value ) ? array_map(
					static function ( $one ) {
						return is_string( $one ) ? addslashes( $one ) : $one;
					},
					$value
				) : addslashes( $value );
			}
		);
		// As core: what it is given is unslashed before it is saved.
		Functions\when( 'wp_update_nav_menu_item' )->alias(
			static function ( $menu_id, $item_id, $data ) use ( &$saved ) {
				$saved = array_map(
					static function ( $one ) {
						return is_string( $one ) ? stripslashes( $one ) : $one;
					},
					$data
				);
				return 20;
			}
		);

		$snapshot             = ( new \ReflectionClass( Snapshot::class ) )->newInstanceWithoutConstructor();
		$snapshot->taxonomy   = 'category';
		$snapshot->menu_items = array(
			array(
				'id'          => 10,
				'menu_id'     => 3,
				'title'       => 'AC\\DC',
				'attr_title'  => '',
				'description' => 'C:\\docs',
				'target'      => '',
				'classes'     => array(),
				'xfn'         => '',
				'position'    => 1,
				'parent_id'   => 0,
				'children'    => array(),
			),
		);

		$restore = new \ReflectionMethod( Restorer::class, 'restore_menu_links' );
		$restore->setAccessible( true );
		$restore->invoke( ( new \ReflectionClass( Restorer::class ) )->newInstanceWithoutConstructor(), $snapshot, 5 );

		$this->assertSame( 'AC\\DC', $saved['menu-item-title'] );
		$this->assertSame( 'C:\\docs', $saved['menu-item-description'] );
	}
}
