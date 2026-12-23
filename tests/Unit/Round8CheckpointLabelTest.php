<?php
/**
 * A checkpoint keeps the backslashes in its name.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Checkpoints;
use AryanX\Axle\CategoryTagTrash\Settings;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Functions;

final class Round8CheckpointLabelTest extends TestCase {

	public function test_a_backslash_in_a_checkpoint_name_is_saved(): void {
		defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );
		defined( 'ARRAY_N' ) || define( 'ARRAY_N', 'ARRAY_N' );

		$wpdb                = \Mockery::mock();
		$wpdb->posts         = 'wp_posts';
		$wpdb->terms         = 'wp_terms';
		$wpdb->term_taxonomy = 'wp_term_taxonomy';
		$wpdb->shouldReceive( 'prepare' )->andReturn( '' );
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_var' )->andReturn( 0 );
		$GLOBALS['wpdb'] = $wpdb;

		$title = '';
		Functions\when( 'taxonomy_exists' )->justReturn( true );
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'wp_slash' )->alias( 'addslashes' );
		// As core: what it is given is unslashed before it is saved.
		Functions\when( 'wp_insert_post' )->alias(
			static function ( $post ) use ( &$title ) {
				$title = stripslashes( $post['post_title'] );
				return new \WP_Error( 'stop', 'Far enough.' );
			}
		);
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);

		( new Checkpoints( new Trash( new Settings() ) ) )->take( 'category', 'Before AC\\DC' );
		unset( $GLOBALS['wpdb'] );

		$this->assertSame( 'Before AC\\DC', $title );
	}
}
