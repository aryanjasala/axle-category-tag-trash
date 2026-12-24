<?php
/**
 * Tests for keeping and restoring a deleted product attribute.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Access;
use AryanX\Axle\CategoryTagTrash\Integrations\WooAttributes;
use AryanX\Axle\CategoryTagTrash\Restorer;
use AryanX\Axle\CategoryTagTrash\Settings;
use AryanX\Axle\CategoryTagTrash\Snapshot;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

final class WooAttributesTest extends TestCase {

	private const PARENT = '_axle_category_tag_trash_parent';

	/** @var mixed */
	private $previous_wpdb;

	/** @var array<int, array<string, mixed>> Posts: type, status and meta, keyed by ID. */
	private $posts = array();

	/** @var bool Whether the attribute's row is still in WooCommerce's table. */
	private $row_exists = true;

	/** @var int[] Capabilities the user has, as names. */
	private $caps = array();

	protected function setUp(): void {
		parent::setUp();

		global $wpdb;
		$this->previous_wpdb = $wpdb;
		$test                = $this;
		$wpdb                = new class( $test ) {
			public $prefix = 'wp_';
			public $posts = 'wp_posts';
			public $postmeta = 'wp_postmeta';
			public $options = 'wp_options';
			public $term_relationships = 'wp_term_relationships';
			public $term_taxonomy = 'wp_term_taxonomy';
			private $test;
			private $args = array();

			public function __construct( $test ) {
				$this->test = $test;
			}

			public function prepare( $query, ...$args ) {
				$this->args = $args;
				return $query;
			}

			public function get_row( $query ) {
				return (object) array(
					'attribute_id'      => 3,
					'attribute_name'    => 'colour',
					'attribute_label'   => 'Colour',
					'attribute_type'    => 'select',
					'attribute_orderby' => 'name',
					'attribute_public'  => 1,
				);
			}

			public function get_var( $query ) {
				if ( false !== strpos( $query, 'woocommerce_attribute_taxonomies' ) ) {
					return $this->test->attribute_row_count();
				}
				if ( false !== strpos( $query, 'COUNT(DISTINCT' ) ) {
					return 2;
				}
				if ( false !== strpos( $query, 'INNER JOIN wp_posts' ) ) {
					return $this->test->linked_count( (int) $this->args[1] );
				}
				return 0;
			}

			public function query( $query ) {
				if ( 0 === strpos( $query, 'INSERT INTO wp_postmeta' ) ) {
					$this->test->store_meta( $this->args[0] );
				}
				return 1;
			}

			public function delete( $table, $where ) {
				return 1;
			}
		};

		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'maybe_serialize' )->alias(
			static function ( $value ) {
				return is_array( $value ) ? serialize( $value ) : $value; // phpcs:ignore
			}
		);
		Functions\when( 'maybe_unserialize' )->alias(
			static function ( $value ) {
				return is_string( $value ) && 0 === strpos( $value, 'a:' ) ? unserialize( $value ) : $value; // phpcs:ignore
			}
		);
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
		Functions\when( 'get_taxonomy' )->alias(
			static function ( $name ) {
				return 'pa_colour' === $name ? (object) array( 'show_ui' => true ) : false;
			}
		);
		Functions\when( 'taxonomy_exists' )->justReturn( false );
		Functions\when( 'current_user_can' )->alias(
			function ( $cap ) {
				return in_array( $cap, $this->caps, true );
			}
		);
		Functions\when( 'wp_insert_post' )->alias(
			function ( $data ) {
				$id                 = count( $this->posts ) + 100;
				$this->posts[ $id ] = array(
					'type'   => $data['post_type'],
					'status' => $data['post_status'],
					'meta'   => array(),
				);
				return $id;
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->posts[ $id ]['meta'][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'add_metadata' )->alias(
			function ( $type, $id, $key, $value ) {
				$this->posts[ $id ]['meta'][ $key ] = $value;
				return 1;
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			function ( $id, $key ) {
				return $this->posts[ $id ]['meta'][ $key ] ?? '';
			}
		);
		Functions\when( 'get_post_type' )->alias(
			function ( $id ) {
				return $this->posts[ $id ]['type'] ?? false;
			}
		);
		Functions\when( 'get_post_status' )->alias(
			function ( $id ) {
				return $this->posts[ $id ]['status'] ?? false;
			}
		);
		Functions\when( 'wp_delete_post' )->alias(
			function ( $id ) {
				unset( $this->posts[ $id ] );
				return true;
			}
		);
		Functions\when( 'wc_delete_attribute' )->justReturn( true );
		Functions\when( 'wc_create_attribute' )->alias(
			static function () {
				throw new \LogicException( 'No attribute may be created here.' );
			}
		);
		Functions\when( 'wc_attribute_taxonomy_id_by_name' )->justReturn( 9 );
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;
		parent::tearDown();
	}

	public function store_meta( array $values ): void {
		foreach ( array_chunk( $values, 3 ) as list( $id, $key, $value ) ) {
			$this->posts[ $id ]['meta'][ $key ] = maybe_unserialize( $value );
		}
	}

	public function attribute_row_count(): int {
		return (int) $this->row_exists;
	}

	public function linked_count( int $parent ): int {
		return count(
			array_filter(
				$this->posts,
				static function ( array $post ) use ( $parent ): bool {
					return (int) ( $post['meta'][ self::PARENT ] ?? 0 ) === $parent;
				}
			)
		);
	}

	private function service( Trash $trash ): WooAttributes {
		return new WooAttributes( $trash, new Restorer( $trash ) );
	}

	private function trashed_term( Trash $trash, string $taxonomy, int $term_id ): array {
		$snapshot           = new Snapshot();
		$snapshot->term_id  = $term_id;
		$snapshot->taxonomy = $taxonomy;
		$snapshot->name     = 'Red';
		$snapshot->slug     = 'red';

		return array( $trash->add( $snapshot ), $snapshot );
	}

	public function test_terms_trashed_during_the_delete_are_filed_under_the_attribute(): void {
		$trash   = new Trash( new Settings() );
		$service = $this->service( $trash );
		Actions\expectDone( 'axle_category_tag_trash_attribute_trashed' )->once();

		$service->capture( 3, 'colour', 'pa_colour' );
		list( $term_item )  = $this->trashed_term( $trash, 'pa_colour', 5 );
		list( $other_item ) = $this->trashed_term( $trash, 'category', 6 );
		$service->commit( 3, 'colour', 'pa_colour' );
		$service->close_open();

		$parent = 100;
		$this->assertSame( 'Colour', $trash->attribute( $parent )['label'] );
		$this->assertSame( 2, $trash->attribute( $parent )['product_count'] );
		$this->assertSame( (string) $parent, $this->posts[ $term_item ]['meta'][ self::PARENT ] );
		$this->assertArrayNotHasKey( self::PARENT, $this->posts[ $other_item ]['meta'] );
		list( $later ) = $this->trashed_term( $trash, 'pa_colour', 7 );
		$this->assertArrayNotHasKey( self::PARENT, $this->posts[ $later ]['meta'] );
	}

	public function test_a_delete_that_never_happened_leaves_no_attribute_behind(): void {
		$trash   = new Trash( new Settings() );
		$service = $this->service( $trash );
		Actions\expectDone( 'axle_category_tag_trash_attribute_trashed' )->never();

		$service->capture( 3, 'colour', 'pa_colour' );
		$service->close_open();

		$this->assertSame( array(), $this->posts );
	}

	public function test_a_delete_that_died_half_way_keeps_the_attribute(): void {
		$trash   = new Trash( new Settings() );
		$service = $this->service( $trash );

		$service->capture( 3, 'colour', 'pa_colour' );
		$this->row_exists = false;
		$service->close_open();

		$this->assertNotNull( $trash->attribute( 100 ) );
	}

	public function test_a_restore_refuses_when_the_slug_is_in_use_and_keeps_the_item(): void {
		$trash   = new Trash( new Settings() );
		$service = $this->service( $trash );
		$service->capture( 3, 'colour', 'pa_colour' );
		$service->commit( 3, 'colour', 'pa_colour' );
		Functions\when( 'get_post_time' )->justReturn( 1000 );
		Functions\when( 'get_posts' )->justReturn( array() );

		$result = $service->restore( 100 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_category_tag_trash_attribute_exists', $result->get_error_code() );
		$this->assertNotNull( $trash->attribute( 100 ) );
	}

	public function test_a_term_of_a_deleted_attribute_asks_for_the_attribute_first(): void {
		$trash = new Trash( new Settings() );
		list( $item ) = $this->trashed_term( $trash, 'pa_colour', 5 );

		$result = ( new Restorer( $trash ) )->restore( $item );

		$this->assertSame( 'axle_category_tag_trash_attribute', $result->get_error_code() );
	}

	public function test_terms_trashed_without_an_attribute_are_found_and_linked_ones_are_not(): void {
		$trash = new Trash( new Settings() );
		list( $old )    = $this->trashed_term( $trash, 'pa_colour', 5 );
		list( $linked ) = $this->trashed_term( $trash, 'pa_colour', 6 );
		$this->posts[ $linked ]['meta'][ self::PARENT ] = '77';
		\WP_Query::$queue = array(
			array(
				'posts'       => array( $old, $linked ),
				'found_posts' => 2,
			),
		);

		$this->assertSame( array( $old ), $this->service( $trash )->orphans( 'pa_colour' ) );
		$this->assertSame( 'colour', WooAttributes::orphan_attribute( 'pa_colour' )['slug'] );
	}

	public function test_people_who_manage_attributes_see_the_terms_of_a_deleted_one(): void {
		$this->caps = array( 'manage_product_terms', 'edit_product_terms' );
		Functions\when( 'get_taxonomy' )->justReturn( false );

		$this->assertTrue( Access::can( 'pa_colour', Access::RESTORE ) );
		$this->assertFalse( Access::can( 'pa_colour', Access::DELETE ) );
		$this->assertFalse( Access::can( 'pa_colour', Access::MERGE ) );
		$this->assertFalse( Access::can( 'other_taxonomy', Access::LIST ) );
	}
}
