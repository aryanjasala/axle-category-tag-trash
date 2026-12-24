<?php
/**
 * Tests for what a bulk delete costs, and what survives when it stops half way.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Duplicates;
use AryanX\Axle\CategoryTagTrash\Merger;
use AryanX\Axle\CategoryTagTrash\OldAddresses;
use AryanX\Axle\CategoryTagTrash\Redirects;
use AryanX\Axle\CategoryTagTrash\Settings;
use AryanX\Axle\CategoryTagTrash\Snapshot;
use AryanX\Axle\CategoryTagTrash\Snapshotter;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Functions;

/**
 * A small site in memory that counts the queries WordPress would run.
 */
final class DeleteCostTest extends TestCase {

	private const SNAPSHOT = '_axle_category_tag_trash_snapshot';
	private const OBJECTS  = '_axle_category_tag_trash_objects';

	/** @var mixed */
	private $previous_wpdb;

	/** @var int Queries the calls made so far would run. */
	public $queries = 0;

	/** @var array<int, array<string, mixed>> Trash items: arguments and meta rows, by ID. */
	public $items = array();

	/** @var array<int, bool> Term taxonomy IDs that are still there. */
	public $terms = array();

	/** @var int[] IDs that menu items point at. */
	public $linked = array();

	/** @var array<string, mixed> */
	private $transients = array();

	/** @var bool */
	private $network = false;

	protected function setUp(): void {
		parent::setUp();

		\Brain\Monkey\Functions\when( 'is_multisite' )->alias(
			function () {
				return $this->network;
			}
		);

		global $wpdb;
		$this->previous_wpdb = $wpdb;
		$wpdb                = new class( $this ) {
			public $postmeta           = 'wp_postmeta';
			public $posts              = 'wp_posts';
			public $term_taxonomy      = 'wp_term_taxonomy';
			public $term_relationships = 'wp_term_relationships';
			private $test;
			private $args = array();

			public function __construct( $test ) {
				$this->test = $test;
			}

			public function prepare( $query, ...$args ) {
				$this->args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
				return $query;
			}

			public function query( $query ) {
				++$this->test->queries;
				foreach ( array_chunk( $this->args, 3 ) as list( $id, $key, $value ) ) {
					$this->test->items[ $id ]['meta'][] = array( $key, $value );
				}
				return 1;
			}

			public function get_var( $query ) {
				++$this->test->queries;
				return (int) isset( $this->test->terms[ $this->args[0] ] );
			}

			public function get_col( $query ) {
				++$this->test->queries;
				return array_map( 'strval', $this->test->linked );
			}

			public function get_results( $query, $output = null ) {
				++$this->test->queries;
				return false === strpos( $query, 'object_id > %d' ) || $this->args[1] ? array() : array( array( 40, 0 ), array( 41, 1 ) );
			}
		};

		Functions\when( 'get_term' )->alias(
			static function ( $id ) {
				return new \WP_Term(
					array(
						'term_id'          => $id,
						'term_taxonomy_id' => $id + 1000,
						'name'             => "Term $id",
						'slug'             => "term-$id",
						'term_group'       => 0,
					)
				);
			}
		);
		Functions\when( 'get_taxonomy' )->justReturn(
			(object) array(
				'show_ui' => true,
				'public'  => false,
				'rewrite' => false,
			)
		);
		Functions\when( 'get_term_meta' )->justReturn( array() );
		Functions\when( 'get_terms' )->justReturn( array() );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'wp_list_pluck' )->alias( 'array_column' );
		Functions\when( 'maybe_serialize' )->alias(
			static function ( $value ) {
				return is_array( $value ) ? serialize( $value ) : $value; // phpcs:ignore
			}
		);
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		// Core: the insert, a look for the guid unless one is given, and the read back.
		Functions\when( 'wp_insert_post' )->alias(
			function ( $data ) {
				$this->queries += empty( $data['guid'] ) ? 4 : 3;
				$id             = count( $this->items ) + 500;
				$this->items[ $id ] = array(
					'args' => $data,
					'meta' => array(),
				);
				return $id;
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->queries                += 3;
				$this->items[ $id ]['meta'][] = array( $key, $value );
				return true;
			}
		);
		Functions\when( 'add_post_meta' )->alias(
			function ( $id, $key, $value ) {
				++$this->queries;
				$this->items[ $id ]['meta'][] = array( $key, $value );
				return true;
			}
		);
		Functions\when( 'get_post_type' )->alias(
			function ( $id ) {
				return isset( $this->items[ $id ] ) ? Trash::POST_TYPE : false;
			}
		);
		Functions\when( 'wp_delete_post' )->alias(
			function ( $id ) {
				unset( $this->items[ $id ] );
				return true;
			}
		);
		Functions\when( 'get_posts' )->alias(
			function () {
				++$this->queries;
				return array();
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( $name ) {
				return $this->transients[ $name ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value ) {
				$this->queries            += 2;
				$this->transients[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $name ) {
				++$this->queries;
				unset( $this->transients[ $name ] );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;
		OldAddresses::save_unsaved();
		parent::tearDown();
	}

	private function snapshotter(): Snapshotter {
		return new Snapshotter( new Trash( new Settings() ) );
	}

	private function delete( Snapshotter $snapshotter, int $id ): void {
		$this->terms[ $id + 1000 ] = true;
		$snapshotter->capture( $id, 'post_tag' );
		// Guarded so the query count can be taken against a build without these methods.
		if ( method_exists( $snapshotter, 'started' ) ) {
			$snapshotter->started( $id );
		}
		unset( $this->terms[ $id + 1000 ] );
		$snapshotter->commit( $id, $id + 1000, 'post_tag' );
	}

	/** @return string[] Keys of the meta stored for an item. */
	private function keys( int $item_id ): array {
		return array_column( $this->items[ $item_id ]['meta'], 0 );
	}

	public function test_a_bulk_delete_takes_few_queries_per_term(): void {
		$snapshotter = $this->snapshotter();
		$duplicates  = new Duplicates( new Merger( new Trash( new Settings() ) ) );

		for ( $id = 1; $id <= 200; $id++ ) {
			$this->delete( $snapshotter, $id );
			$duplicates->forget_index( $id, $id + 1000, 'post_tag' );
		}
		if ( method_exists( $snapshotter, 'finish_request' ) ) {
			$snapshotter->finish_request();
			$duplicates->forget_again();
		}

		// Item (3 in core), its meta (1) and the term's objects (1). Everything else is shared by the whole run.
		$this->assertLessThanOrEqual( 200 * 5 + 30, $this->queries );
		$this->assertCount( 200, $this->transients[ Snapshotter::undo_key( 1 ) ] );
	}

	public function test_a_term_is_stored_whole_before_core_deletes_it(): void {
		$this->snapshotter()->capture( 7, 'post_tag' );

		$this->assertSame( array( self::SNAPSHOT, '_axle_category_tag_trash_taxonomy', '_axle_category_tag_trash_term_id', self::OBJECTS ), $this->keys( 500 ) );
		$this->assertSame( 'Term 7', unserialize( $this->items[500]['meta'][0][1] )['name'] ); // phpcs:ignore
		$this->assertSame( '40:0,41:1', $this->items[500]['meta'][3][1] );
		$this->assertSame( Trash::STATUS_TRASHED, $this->items[500]['args']['post_status'] );
	}

	public function test_every_term_deleted_before_the_request_dies_is_in_the_trash(): void {
		$snapshotter = $this->snapshotter();
		$this->delete( $snapshotter, 1 );
		$this->delete( $snapshotter, 2 );
		// The third dies inside core: no delete_term, no shutdown.
		$snapshotter->capture( 3, 'post_tag' );
		$snapshotter->started( 3 );

		$this->assertCount( 3, $this->items );
		foreach ( array_keys( $this->items ) as $item_id ) {
			$this->assertContains( self::SNAPSHOT, $this->keys( $item_id ) );
			$this->assertContains( self::OBJECTS, $this->keys( $item_id ) );
		}
	}

	public function test_a_delete_another_plugin_stopped_leaves_nothing_behind(): void {
		$snapshotter            = $this->snapshotter();
		$this->terms[ 1004 ]    = true;
		$snapshotter->capture( 4, 'post_tag' );
		$snapshotter->finish_request();

		$this->assertSame( array(), $this->items );
	}

	public function test_a_delete_that_began_or_removed_the_term_keeps_its_item(): void {
		$snapshotter         = $this->snapshotter();
		$this->terms[ 1004 ] = true;
		$snapshotter->capture( 4, 'post_tag' );
		$snapshotter->started( 4 );
		// Gone from the database, but delete_term never reached the plugin.
		$snapshotter->capture( 5, 'post_tag' );
		$snapshotter->finish_request();

		$this->assertCount( 2, $this->items );
	}

	public function test_the_undo_list_is_written_before_a_redirect(): void {
		$snapshotter = $this->snapshotter();
		$this->delete( $snapshotter, 1 );
		$this->delete( $snapshotter, 2 );

		$this->assertSame( 'back', $snapshotter->before_redirect( 'back' ) );
		$this->assertSame( array( 500, 501 ), $this->transients[ Snapshotter::undo_key( 1 ) ] );
	}

	public function test_menu_links_are_looked_up_once_and_again_after_a_menu_changes(): void {
		$snapshotter = $this->snapshotter();
		$lookups     = 0;
		Functions\when( 'get_posts' )->alias(
			static function () use ( &$lookups ) {
				++$lookups;
				return array();
			}
		);

		$this->delete( $snapshotter, 1 );
		$this->delete( $snapshotter, 2 );
		$this->assertSame( 0, $lookups );

		$this->linked = array( 3 );
		$snapshotter->forget_menu_links( 1, 2, '_menu_item_object_id' );
		$this->delete( $snapshotter, 3 );
		$this->assertSame( 1, $lookups );
	}

	public function test_a_dropped_duplicate_list_is_dropped_again_only_after_more_changes(): void {
		$duplicates = new Duplicates( new Merger( new Trash( new Settings() ) ) );

		$duplicates->forget_index( 1, 1, 'post_tag' );
		$duplicates->forget_again();
		$this->assertSame( 1, $this->queries );

		$duplicates->forget_index( 1, 1, 'post_tag' );
		$duplicates->forget_index( 2, 2, 'post_tag' );
		$duplicates->forget_again();
		$this->assertSame( 3, $this->queries );
	}

	public function test_old_addresses_are_written_in_batches_and_all_read(): void {
		$service = new OldAddresses( new Trash( new Settings() ), new Redirects() );
		foreach ( array( 'tag/a', 'tag/b', 'tag/c' ) as $index => $path ) {
			$snapshot       = new Snapshot();
			$snapshot->path = $path;
			$service->add( $index + 1, $snapshot );
		}

		$this->assertSame( array( 'tag/a' => 1 ), $this->options[ OldAddresses::MAP_OPTION ] );
		$this->assertCount( 3, OldAddresses::map() );
		OldAddresses::save_unsaved();
		$this->assertCount( 3, $this->options[ OldAddresses::MAP_OPTION ] );
	}

	public function test_on_a_network_addresses_are_written_at_once(): void {
		$this->network = true;
		$service       = new OldAddresses( new Trash( new Settings() ), new Redirects() );
		foreach ( array( 'tag/a', 'tag/b' ) as $index => $path ) {
			$snapshot       = new Snapshot();
			$snapshot->path = $path;
			$service->add( $index + 1, $snapshot );
		}

		$this->assertCount( 2, $this->options[ OldAddresses::MAP_OPTION ] );
	}

	public function test_an_address_of_digits_keeps_its_key(): void {
		$service = new OldAddresses( new Trash( new Settings() ), new Redirects() );
		foreach ( array( '2024', '2025' ) as $index => $path ) {
			$snapshot       = new Snapshot();
			$snapshot->path = $path;
			$service->add( $index + 1, $snapshot );
		}

		$this->assertSame( array( 2024 => 1, 2025 => 2 ), OldAddresses::map() );
		OldAddresses::save_unsaved();
	}
}
