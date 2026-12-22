<?php
/**
 * Tests for comparing a checkpoint with the site and for when one is taken by itself.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Checkpoints;
use AryanX\Axle\CategoryTagTrash\Settings;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class CheckpointsTest extends TestCase {

	/**
	 * A term as a checkpoint holds it.
	 *
	 * @param string $name   Name.
	 * @param int    $parent Parent term ID.
	 * @param int    $tt     Term taxonomy ID.
	 * @return array<string, mixed>
	 */
	private function term( string $name, int $parent, int $tt ): array {
		return array(
			'name'        => $name,
			'slug'        => strtolower( $name ),
			'group'       => 0,
			'tt'          => $tt,
			'parent'      => $parent,
			'description' => '',
		);
	}

	public function test_nothing_differs_when_nothing_changed(): void {
		$state = array(
			'terms' => array( 1 => $this->term( 'News', 0, 11 ) ),
			'links' => array( 11 => array( 5, 6 ) ),
			'max'   => 100,
		);

		$diff = Checkpoints::compare( $state, $state );

		$this->assertSame( 0, Checkpoints::change_count( $diff ) );
		$this->assertSame( array(), $diff['deleted'] );
		$this->assertSame( array(), $diff['added'] );
	}

	public function test_deleted_renamed_and_moved_terms_are_found(): void {
		$then = array(
			'terms' => array(
				1 => $this->term( 'News', 0, 11 ),
				2 => $this->term( 'Sport', 1, 12 ),
				3 => $this->term( 'Music', 1, 13 ),
			),
			'links' => array(),
			'max'   => 100,
		);
		$now  = array(
			'terms' => array(
				1 => $this->term( 'News', 0, 11 ),
				2 => $this->term( 'Games', 0, 12 ),
				9 => $this->term( 'New one', 0, 19 ),
			),
			'links' => array(),
			'max'   => 200,
		);

		$diff = Checkpoints::compare( $then, $now );

		$this->assertSame( array( 3 ), $diff['deleted'] );
		$this->assertSame( array( 9 ), $diff['added'] );
		$this->assertSame( array( 'name', 'slug', 'parent' ), array_keys( $diff['changed'][2] ) );
		$this->assertSame( array( 'Sport', 'Games' ), $diff['changed'][2]['name'] );
		$this->assertSame( array( 1, 0 ), $diff['changed'][2]['parent'] );
		$this->assertArrayNotHasKey( 1, $diff['changed'] );
		$this->assertSame( 2, Checkpoints::change_count( $diff ), 'one deleted term and one changed term' );
	}

	public function test_post_links_count_only_for_posts_that_existed_at_the_checkpoint(): void {
		$then = array(
			'terms' => array( 1 => $this->term( 'News', 0, 11 ) ),
			'links' => array( 11 => array( 5, 6, 7 ) ),
			'max'   => 100,
		);
		$now  = array(
			'terms' => array( 1 => $this->term( 'News', 0, 11 ) ),
			// Post 6 lost the term, post 8 got it, post 500 is new since the checkpoint.
			'links' => array( 11 => array( 5, 7, 8, 500 ) ),
			'max'   => 600,
		);

		$diff = Checkpoints::compare( $then, $now );

		$this->assertSame(
			array(
				1 => array(
					'gain' => 1,
					'lose' => 1,
				),
			),
			$diff['links']
		);
		$this->assertSame( 2, Checkpoints::change_count( $diff ) );
	}

	public function test_a_deleted_term_gets_all_its_posts_back(): void {
		$then = array(
			'terms' => array( 4 => $this->term( 'Old', 0, 14 ) ),
			'links' => array( 14 => array( 1, 2, 3 ) ),
			'max'   => 50,
		);
		$now  = array(
			'terms' => array(),
			'links' => array(),
			'max'   => 60,
		);

		$diff = Checkpoints::compare( $then, $now );

		$this->assertSame( 3, $diff['links'][4]['gain'] );
		$this->assertSame( 4, Checkpoints::change_count( $diff ) );
	}

	public function test_the_limits_follow_filters_and_have_a_floor(): void {
		Filters\expectApplied( 'axle_category_tag_trash_checkpoint_term_limit' )->once()->andReturn( 0 );
		Filters\expectApplied( 'axle_category_tag_trash_checkpoint_link_limit' )->once()->andReturn( -5 );
		Filters\expectApplied( 'axle_category_tag_trash_checkpoint_change_limit' )->once()->andReturn( 0 );
		Filters\expectApplied( 'axle_category_tag_trash_checkpoint_keep' )->once()->andReturn( 0 );
		Filters\expectApplied( 'axle_category_tag_trash_checkpoint_auto_gap' )->once()->andReturn( -1 );

		$this->assertSame( 1, Checkpoints::term_limit() );
		$this->assertSame( 1, Checkpoints::link_limit() );
		$this->assertSame( 1, Checkpoints::change_limit() );
		$this->assertSame( 1, Checkpoints::keep() );
		$this->assertSame( 0, Checkpoints::auto_gap() );
	}

	public function test_a_job_right_after_another_does_not_take_a_second_checkpoint(): void {
		Functions\when( 'taxonomy_exists' )->justReturn( true );
		Functions\when( 'get_posts' )->justReturn( array( 7 ) );
		Functions\when( 'get_post_type' )->justReturn( Checkpoints::POST_TYPE );
		Functions\when( 'get_the_title' )->justReturn( 'Before a merge' );
		Functions\when( 'get_post_meta' )->justReturn(
			array(
				'taxonomy' => 'category',
				'terms'    => 3,
				'links'    => 4,
				'max'      => 10,
				'auto'     => true,
				'time'     => time() - 30,
			)
		);
		Functions\expect( 'wp_insert_post' )->never();

		( new Checkpoints( new Trash( new Settings() ) ) )->auto( 'category', 'a clean-up' );

		$this->addToAssertionCount( 1 );
	}

	public function test_the_automatic_checkpoint_can_be_switched_off(): void {
		Functions\when( 'taxonomy_exists' )->justReturn( true );
		Filters\expectApplied( 'axle_category_tag_trash_checkpoint_auto' )->once()->andReturn( false );
		Functions\expect( 'wp_insert_post' )->never();
		Functions\expect( 'get_posts' )->never();

		( new Checkpoints( new Trash( new Settings() ) ) )->auto( 'category', 'a move' );

		$this->addToAssertionCount( 1 );
	}
}
