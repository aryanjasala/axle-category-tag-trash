<?php
/**
 * Tests for the daily clean-up.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Purger;
use AryanX\Axle\CategoryTagTrash\Settings;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Functions;

final class PurgerTest extends TestCase {

	public function test_an_expired_item_with_a_damaged_snapshot_is_still_deleted(): void {
		// Items 7 and 8 are past their retention period; 8's snapshot can no longer be read.
		$items   = array( 7, 8 );
		$queries = 0;

		Functions\when( 'get_posts' )->alias(
			static function () use ( &$items, &$queries ) {
				++$queries;
				return $items;
			}
		);
		Functions\when( 'get_post_type' )->alias(
			static function ( $id ) use ( &$items ) {
				return in_array( (int) $id, $items, true ) ? Trash::POST_TYPE : false;
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id ) {
				return 7 === (int) $id
					? array(
						'term_id'  => 3,
						'taxonomy' => 'post_tag',
					)
					: 'not a snapshot';
			}
		);
		Functions\when( 'wp_delete_post' )->alias(
			static function ( $id ) use ( &$items ) {
				$items = array_values( array_diff( $items, array( (int) $id ) ) );
				return true;
			}
		);

		$deleted = ( new Purger( new Trash( new Settings() ) ) )->purge();

		$this->assertSame( 2, $deleted );
		$this->assertSame( array(), $items );
		$this->assertLessThanOrEqual( 2, $queries, 'The same items are not fetched again and again.' );
	}

	public function test_a_batch_that_deletes_nothing_ends_the_run(): void {
		$queries = 0;

		Functions\when( 'get_posts' )->alias(
			static function () use ( &$queries ) {
				++$queries;
				return array( 7 );
			}
		);
		Functions\when( 'get_post_type' )->justReturn( Trash::POST_TYPE );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'wp_delete_post' )->justReturn( false );

		$this->assertSame( 0, ( new Purger( new Trash( new Settings() ) ) )->purge() );
		$this->assertSame( 1, $queries );
	}
}
