<?php
/**
 * Tests for the clean-up limits and the rules of moving terms between taxonomies.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Cleanup;
use AryanX\Axle\CategoryTagTrash\Mover;
use AryanX\Axle\CategoryTagTrash\Redirects;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class CleanupMoveTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'get_taxonomy' )->alias(
			static function ( $taxonomy ) {
				$types = array(
					'post_tag' => array( 'post' ),
					'category' => array( 'post' ),
					'genre'    => array( 'book' ),
				);

				return isset( $types[ $taxonomy ] ) ? (object) array( 'object_type' => $types[ $taxonomy ], 'name' => $taxonomy ) : false;
			}
		);
	}

	private function mover(): Mover {
		return new Mover( new Redirects() );
	}

	public function test_the_cleanup_never_treats_more_than_one_post_as_unused(): void {
		$this->assertSame( 0, Cleanup::max_posts( 0 ) );
		$this->assertSame( 1, Cleanup::max_posts( 1 ) );
		$this->assertSame( 1, Cleanup::max_posts( 50 ) );
	}

	public function test_the_cleanup_ceiling_and_batch_follow_filters(): void {
		Filters\expectApplied( 'axle_category_tag_trash_cleanup_max_posts' )->once()->andReturn( 0 );
		Filters\expectApplied( 'axle_category_tag_trash_cleanup_limit' )->once()->andReturn( 25 );

		$this->assertSame( 0, Cleanup::max_posts( 1 ) );
		$this->assertSame( 25, Cleanup::batch_limit() );
	}

	public function test_a_filter_cannot_make_the_batch_empty(): void {
		Filters\expectApplied( 'axle_category_tag_trash_cleanup_limit' )->once()->andReturn( -4 );

		$this->assertSame( 1, Cleanup::batch_limit() );
	}

	public function test_a_move_needs_two_real_taxonomies(): void {
		$this->assertSame( 'axle_category_tag_trash_taxonomy', $this->mover()->validate( 'post_tag', 'nope' )->get_error_code() );
	}

	public function test_a_move_needs_two_different_taxonomies(): void {
		$this->assertSame( 'axle_category_tag_trash_same_taxonomy', $this->mover()->validate( 'post_tag', 'post_tag' )->get_error_code() );
	}

	public function test_a_move_needs_a_shared_content_type(): void {
		$this->assertSame( 'axle_category_tag_trash_no_shared_type', $this->mover()->validate( 'post_tag', 'genre' )->get_error_code() );
	}

	public function test_tags_can_move_to_categories(): void {
		$result = $this->mover()->validate( 'post_tag', 'category' );

		$this->assertIsArray( $result );
		$this->assertSame( 'post_tag', $result['from']->name );
		$this->assertSame( 'category', $result['to']->name );
	}

	public function test_the_move_limits_follow_filters_and_have_a_floor(): void {
		Filters\expectApplied( 'axle_category_tag_trash_move_limit' )->once()->andReturn( 0 );
		Filters\expectApplied( 'axle_category_tag_trash_move_records' )->once()->andReturn( 5 );

		$this->assertSame( 1, Mover::limit() );
		$this->assertSame( 5, Mover::keep_records() );
	}

	public function test_a_move_that_is_gone_cannot_be_undone(): void {
		$result = $this->mover()->undo( 'abc' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_category_tag_trash_move_gone', $result->get_error_code() );
	}

	public function test_a_record_is_found_by_its_id(): void {
		$this->options[ Mover::OPTION ] = array( 'abc' => array( 'from' => 'post_tag' ) );

		$this->assertSame( array( 'from' => 'post_tag' ), Mover::record( 'abc' ) );
		$this->assertNull( Mover::record( 'zzz' ) );
	}
}
