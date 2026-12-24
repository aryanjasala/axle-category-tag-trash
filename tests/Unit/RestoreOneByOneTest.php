<?php
/**
 * Tests for restoring a parent and a child term one after the other.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Restorer;
use AryanX\Axle\CategoryTagTrash\Snapshot;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Functions;

final class RestoreOneByOneTest extends TestCase {

	/** @var mixed */
	private $previous_wpdb;

	/** @var array<int, array<string, array<int, mixed>>> Post meta by post ID and key. */
	private $meta = array();

	/** @var int[] Menu item posts that exist. */
	private $posts = array();

	/** @var int[] Objects the default term was taken from. */
	private $removed = array();

	/** @var int */
	private $next_id = 100;

	protected function setUp(): void {
		parent::setUp();

		global $wpdb;
		$this->previous_wpdb = $wpdb;
		$this->meta          = array();
		$this->posts         = array();
		$this->removed       = array();
		$this->next_id       = 100;

		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'wp_get_nav_menu_object' )->justReturn( (object) array() );
		Functions\when( 'is_object_in_term' )->justReturn( true );
		Functions\when( 'get_post_field' )->justReturn( 1 );
		Functions\when( 'get_post' )->alias(
			function ( $id ) {
				return in_array( (int) $id, $this->posts, true ) ? (object) array( 'ID' => (int) $id ) : null;
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			function ( $id, $key, $single = false ) {
				$values = $this->meta[ (int) $id ][ $key ] ?? array();
				return $single ? ( $values[0] ?? '' ) : $values;
			}
		);
		Functions\when( 'add_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ (int) $id ][ $key ][] = (string) $value;
				return 1;
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ (int) $id ][ $key ] = array( (string) $value );
				return true;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			function ( $id, $key ) {
				unset( $this->meta[ (int) $id ][ $key ] );
				return true;
			}
		);
		Functions\when( 'get_posts' )->alias(
			function ( $args ) {
				$clause = $args['meta_query'][0];
				return array_values(
					array_filter(
						$this->posts,
						function ( $id ) use ( $clause ) {
							return (bool) array_intersect( $this->meta[ $id ][ $clause['key'] ] ?? array(), $clause['value'] );
						}
					)
				);
			}
		);
		Functions\when( 'wp_update_nav_menu_item' )->alias(
			function ( $menu_id, $item_id, $data ) {
				$id            = $this->next_id++;
				$this->posts[] = $id;

				$this->meta[ $id ]['_menu_item_menu_item_parent'] = array( (string) $data['menu-item-parent-id'] );
				return $id;
			}
		);
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;
		parent::tearDown();
	}

	private function link( int $id, int $parent_id, array $children = array() ): array {
		return array(
			'id'          => $id,
			'menu_id'     => 3,
			'title'       => 'Link',
			'attr_title'  => '',
			'description' => '',
			'target'      => '',
			'classes'     => array(),
			'xfn'         => '',
			'position'    => 1,
			'parent_id'   => $parent_id,
			'children'    => $children,
		);
	}

	private function restore_link( array $link ): int {
		$snapshot             = new Snapshot();
		$snapshot->taxonomy   = 'category';
		$snapshot->menu_items = array( $link );

		$method = new \ReflectionMethod( Restorer::class, 'restore_menu_links' );
		$method->setAccessible( true );
		$method->invoke( ( new \ReflectionClass( Restorer::class ) )->newInstanceWithoutConstructor(), $snapshot, 5 );

		return $this->next_id - 1;
	}

	private function parent_of( int $id ): int {
		return (int) $this->meta[ $id ]['_menu_item_menu_item_parent'][0];
	}

	public function test_a_link_restored_first_is_nested_when_its_parent_link_comes_back(): void {
		$sub = $this->restore_link( $this->link( 11, 10 ) );
		$top = $this->restore_link( $this->link( 10, 0, array( 11 ) ) );

		$this->assertSame( $top, $this->parent_of( $sub ) );
		$this->assertArrayNotHasKey( Restorer::MENU_WANTS_META, $this->meta[ $sub ] );
	}

	public function test_a_link_restored_after_its_parent_link_finds_it_under_the_new_id(): void {
		$top = $this->restore_link( $this->link( 10, 0, array( 11 ) ) );
		$sub = $this->restore_link( $this->link( 11, 10 ) );

		$this->assertSame( $top, $this->parent_of( $sub ) );
	}

	public function test_a_link_someone_moved_in_between_stays_where_they_put_it(): void {
		$this->posts[] = 50;
		$sub           = $this->restore_link( $this->link( 11, 10 ) );

		$this->meta[ $sub ]['_menu_item_menu_item_parent'] = array( '50' );
		$this->restore_link( $this->link( 10, 0, array( 11 ) ) );

		$this->assertSame( 50, $this->parent_of( $sub ) );
	}

	/**
	 * Runs the check made after objects are re-attached.
	 *
	 * @param int $holder_item Trash item whose delete gave the default term to object 7.
	 */
	private function restore_item_20( int $holder_item ): void {
		global $wpdb;
		$wpdb = new class( $holder_item ) {
			public $term_relationships = 'wp_term_relationships';
			public $term_taxonomy      = 'wp_term_taxonomy';
			public $postmeta           = 'wp_postmeta';
			public $posts              = 'wp_posts';
			private $holder_item;
			private $after_item = 0;

			public function __construct( int $holder_item ) {
				$this->holder_item = $holder_item;
			}

			public function prepare( $query, ...$args ) {
				if ( false !== strpos( $query, 'm.post_id >' ) ) {
					$this->after_item = (int) $args[ count( $args ) - 2 ];
				}
				return $query;
			}

			public function get_col( $query ) {
				return array( '7' );
			}

			public function get_results( $query, $output = null ) {
				return $this->holder_item > $this->after_item ? array( array( '1', Snapshot::pack_ids( array( 7 ) ) ) ) : array();
			}
		};

		Functions\when( 'get_term' )->justReturn( new \WP_Term() );
		Functions\when( 'wp_remove_object_terms' )->alias(
			function ( $object_id ) {
				$this->removed[] = $object_id;
				return true;
			}
		);

		$snapshot               = new Snapshot();
		$snapshot->taxonomy     = 'category';
		$snapshot->default_term = 1;

		$restorer = ( new \ReflectionClass( Restorer::class ) )->newInstanceWithoutConstructor();
		$property = new \ReflectionProperty( Restorer::class, 'trash' );
		$property->setAccessible( true );
		$property->setValue( $restorer, ( new \ReflectionClass( Trash::class ) )->newInstanceWithoutConstructor() );

		$method = new \ReflectionMethod( Restorer::class, 'drop_later_fallback' );
		$method->setAccessible( true );
		$method->invoke( $restorer, 20, $snapshot, 5, 6, array( 7 ) );
	}

	public function test_the_default_term_a_later_delete_gave_is_taken_back(): void {
		$this->restore_item_20( 21 );

		$this->assertSame( array( 7 ), $this->removed );
	}

	public function test_the_default_term_is_kept_when_only_an_earlier_delete_gave_it(): void {
		$this->restore_item_20( 19 );

		$this->assertSame( array(), $this->removed );
	}
}
