<?php
/**
 * Tests for how the clean-up loads the terms it looks at.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Cleanup;
use AryanX\Axle\CategoryTagTrash\Settings;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Functions;

final class CleanupFindTest extends TestCase {

	/**
	 * The $wpdb in place before the test.
	 *
	 * @var mixed
	 */
	private $previous_wpdb;

	protected function setUp(): void {
		parent::setUp();

		global $wpdb;
		$this->previous_wpdb = $wpdb;
		$wpdb                = new class() {
			/** @var string */
			public $postmeta = 'wp_postmeta';
			/** @var string */
			public $term_taxonomy = 'wp_term_taxonomy';
			/** @var string */
			public $term_relationships = 'wp_term_relationships';

			public function prepare( $query, ...$args ) {
				return $query;
			}

			public $posts = 'wp_posts';

			public function esc_like( $text ) {
				return $text;
			}

			public function get_results( $query ) {
				return array();
			}

			public function get_col( $query ) {
				// The candidate query returns 1,200 unused terms; the menu query none.
				return false !== strpos( $query, 'term_taxonomy tt' ) ? array_map( 'strval', range( 1, 1200 ) ) : array();
			}
		};

		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'taxonomy_exists' )->justReturn( true );
		Functions\when( 'get_taxonomy' )->justReturn( (object) array( 'show_ui' => true, 'name' => 'post_tag' ) );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'get_term' )->alias(
			static function ( $id, $taxonomy ) {
				return new \WP_Term( array( 'term_id' => $id, 'taxonomy' => $taxonomy ) );
			}
		);
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;

		parent::tearDown();
	}

	public function test_terms_are_loaded_in_chunks_of_500_not_one_by_one(): void {
		$chunks = array();
		Functions\when( '_prime_term_caches' )->alias(
			static function ( $ids ) use ( &$chunks ) {
				$chunks[] = count( $ids );
			}
		);

		$found = ( new Cleanup( new Trash( new Settings() ) ) )->find( 'post_tag', 0, 5000 );

		$this->assertSame( array( 500, 500, 200 ), $chunks );
		$this->assertCount( 1200, $found['ids'] );
	}
}
