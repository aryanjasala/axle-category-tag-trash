<?php
/**
 * Tests for restoring a term whose delete stopped before the term was gone.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Restorer;
use AryanX\Axle\CategoryTagTrash\Settings;
use AryanX\Axle\CategoryTagTrash\Snapshot;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

final class RestoreUnfinishedDeleteTest extends TestCase {

	/** @var mixed */
	private $previous_wpdb;

	protected function setUp(): void {
		parent::setUp();

		global $wpdb;
		$this->previous_wpdb = $wpdb;
		$wpdb                = new class() {
			public $postmeta = 'wp_postmeta';
			public $options  = 'wp_options';
			public $inserted = array();

			public function prepare( $query, ...$args ) {
				return $query;
			}

			public function query( $query ) {
				return 1;
			}

			public function get_var( $query ) {
				return 0;
			}

			public function get_col( $query ) {
				return array();
			}

			public function delete( $table, $where ) {
				return 1;
			}

			public function insert( $table, $row ) {
				$this->inserted[] = $table;
				return 1;
			}
		};
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;
		parent::tearDown();
	}

	public function test_the_term_that_is_still_there_gets_its_meta_back_and_is_not_duplicated(): void {
		global $wpdb;

		$snapshot                   = new Snapshot();
		$snapshot->term_id          = 5;
		$snapshot->term_taxonomy_id = 6;
		$snapshot->taxonomy         = 'post_tag';
		$snapshot->name             = 'Red';
		$snapshot->slug             = 'red';
		$snapshot->meta             = array(
			'colour' => array( 'red' ),
			'many'   => array( 'one', 'two' ),
			'kept'   => array( 'saved' ),
		);

		Functions\when( 'taxonomy_exists' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'get_post_type' )->justReturn( Trash::POST_TYPE );
		Functions\when( 'get_post_status' )->justReturn( Trash::STATUS_TRASHED );
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) use ( $snapshot ) {
				return Trash::SNAPSHOT_KEY === $key ? $snapshot->to_array() : '';
			}
		);
		Functions\when( 'get_term_by' )->justReturn(
			new \WP_Term(
				array(
					'term_id'          => 5,
					'term_taxonomy_id' => 6,
					'slug'             => 'red',
				)
			)
		);
		// One of the two values of "many" was already removed, and "kept" was changed since.
		Functions\when( 'get_term_meta' )->alias(
			static function ( $id, $key ) {
				$there = array(
					'many' => array( 'two' ),
					'kept' => array( 'edited' ),
				);
				return $there[ $key ] ?? array();
			}
		);
		Functions\when( 'maybe_serialize' )->returnArg();
		Functions\when( 'maybe_unserialize' )->returnArg();
		Functions\when( 'wp_slash' )->returnArg();
		$added = array();
		Functions\when( 'add_term_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$added ) {
				$added[] = "$key=$value";
			}
		);
		Functions\expect( 'delete_term_meta' )->once()->with( 5, 'many' );
		Functions\when( 'wp_defer_term_counting' )->justReturn( true );
		Functions\when( 'wp_update_term_count_now' )->justReturn( true );
		Functions\when( 'clean_term_cache' )->justReturn( true );
		Functions\when( 'delete_metadata' )->justReturn( true );
		Functions\when( 'wp_delete_post' )->justReturn( true );
		Actions\expectDone( 'axle_category_tag_trash_restored' )->once();

		$result = ( new Restorer( new Trash( new Settings() ) ) )->restore( 90 );

		$this->assertSame( 5, $result['term_id'] );
		$this->assertSame( array( 'colour=red', 'many=one', 'many=two' ), $added );
		$this->assertSame( array(), $wpdb->inserted );
	}

	public function test_a_menu_link_core_had_only_begun_to_remove_is_cleared_and_added_again(): void {
		Functions\when( 'get_post_type' )->justReturn( 'nav_menu_item' );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'wp_get_object_terms' )->justReturn( array() );
		Functions\expect( 'wp_delete_post' )->once()->with( 21, true );

		$this->assertFalse( $this->survived( 21 ) );
	}

	public function test_a_menu_link_still_in_its_menu_is_not_added_twice(): void {
		Functions\when( 'get_post_type' )->justReturn( 'nav_menu_item' );
		Functions\when( 'get_post_meta' )->justReturn( '5' );
		Functions\when( 'is_object_in_term' )->justReturn( true );
		Functions\expect( 'wp_delete_post' )->never();

		$this->assertTrue( $this->survived( 21 ) );
	}

	private function survived( int $menu_item_id ): bool {
		$method = new \ReflectionMethod( Restorer::class, 'menu_link_survived' );
		$method->setAccessible( true );

		return $method->invoke(
			new Restorer( new Trash( new Settings() ) ),
			array(
				'id'      => $menu_item_id,
				'menu_id' => 3,
			),
			5
		);
	}
}
