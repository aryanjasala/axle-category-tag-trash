<?php
/**
 * Tests for the parent a term gets back when a move is undone.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Mover;
use AryanX\Axle\CategoryTagTrash\Redirects;
use Brain\Monkey\Functions;

final class MoverUndoParentTest extends TestCase {

	/**
	 * The $wpdb in place before the test.
	 *
	 * @var mixed
	 */
	private $previous_wpdb;

	/**
	 * Rows written to term_taxonomy, in order.
	 *
	 * @var array<int, array>
	 */
	private $updates = array();

	protected function setUp(): void {
		parent::setUp();

		global $wpdb;
		$this->previous_wpdb = $wpdb;
		$this->updates       = array();
		$test                = $this;
		$wpdb                = new class( $test ) {
			/** @var string */
			public $term_taxonomy = 'wp_term_taxonomy';
			/** @var object */
			private $test;

			public function __construct( $test ) {
				$this->test = $test;
			}

			public function update( $table, $data, $where ) {
				$this->test->wrote( $data, $where );

				return 1;
			}
		};

		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'clean_term_cache' )->justReturn( null );
		Functions\when( 'wp_update_term_count_now' )->justReturn( true );
		Functions\when( 'wp_list_pluck' )->alias(
			static function ( $list, $field ) {
				return array_column( $list, $field );
			}
		);
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;
		parent::tearDown();
	}

	/**
	 * Records a write from the fake database.
	 *
	 * @param array $data  Columns written.
	 * @param array $where Row matched.
	 */
	public function wrote( array $data, array $where ): void {
		$this->updates[] = array( $data, $where );
	}

	/**
	 * Stores a move of one term and answers get_term() for the given term IDs.
	 *
	 * @param int   $parent Parent the term had before the move.
	 * @param int[] $exists Term IDs that exist in the source taxonomy.
	 */
	private function prepare( int $parent, array $exists ): void {
		$this->options[ Mover::OPTION ] = array(
			'm1' => array(
				'from'  => 'category',
				'to'    => 'post_tag',
				'terms' => array(
					array(
						'term_id' => 5,
						'tt_id'   => 50,
						'parent'  => $parent,
						'stayed'  => array(),
						'path'    => '',
					),
				),
			),
		);
		Functions\when( 'get_term' )->alias(
			static function ( $id, $taxonomy ) use ( $exists ) {
				if ( 'post_tag' === $taxonomy && 5 === (int) $id ) {
					return new \WP_Term(
						array(
							'term_id'          => 5,
							'term_taxonomy_id' => 50,
							'taxonomy'         => 'post_tag',
						)
					);
				}

				return 'category' === $taxonomy && in_array( (int) $id, $exists, true ) ? new \WP_Term( array( 'term_id' => (int) $id ) ) : false;
			}
		);
	}

	public function test_a_parent_deleted_since_the_move_is_not_written_back(): void {
		$this->prepare( 9, array() );

		$result = ( new Mover( new Redirects() ) )->undo( 'm1' );

		$this->assertSame( array( 5 ), $result['restored'] );
		$this->assertSame( 0, $this->updates[0][0]['parent'] );
		$this->assertCount( 1, $result['errors'] );
	}

	public function test_a_parent_that_still_exists_comes_back(): void {
		$this->prepare( 9, array( 9 ) );

		$result = ( new Mover( new Redirects() ) )->undo( 'm1' );

		$this->assertSame( 9, $this->updates[0][0]['parent'] );
		$this->assertSame( array(), $result['errors'] );
	}
}
