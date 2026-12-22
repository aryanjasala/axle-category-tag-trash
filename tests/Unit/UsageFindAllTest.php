<?php
/**
 * Tests for checking a long list of terms against what uses them.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Usage;
use Brain\Monkey\Functions;

final class UsageFindAllTest extends TestCase {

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
			public $posts = 'wp_posts';
			/** @var int */
			public $counted = 0;

			public function esc_like( $text ) {
				return $text;
			}

			public function prepare( $query, ...$args ) {
				return $query;
			}

			public function get_results( $query ) {
				return array();
			}

			public function get_var( $query ) {
				++$this->counted;

				return 0;
			}
		};

		Functions\when( 'get_option' )->justReturn( '' );
		Functions\when( 'get_posts' )->justReturn( array() );
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;
		parent::tearDown();
	}

	public function test_every_selected_term_is_checked_in_slices_of_the_allowed_size(): void {
		$terms = array();
		for ( $id = 1; $id <= 250; $id++ ) {
			$terms[] = new \WP_Term(
				array(
					'term_id'  => $id,
					'taxonomy' => 'post_tag',
					'name'     => 'Tag ' . $id,
				)
			);
		}

		global $wpdb;
		( new Usage() )->find_all( $terms );

		$this->assertSame( 3, $wpdb->counted, '250 terms in slices of 100 are three checks' );
	}
}
