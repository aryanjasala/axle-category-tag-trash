<?php
/**
 * Deleting a term with a redirect target takes its blocks along, with Undo.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\References;
use AryanX\Axle\CategoryTagTrash\Snapshot;
use AryanX\Axle\CategoryTagTrash\Snapshotter;
use AryanX\Axle\CategoryTagTrash\Usage;
use Brain\Monkey\Functions;

/**
 * Round 8, issue 282.
 */
final class Round8FollowDeleteTest extends TestCase {

	private const BLOCK = '<!-- wp:query {"query":{"taxQuery":{"category":[7]}}} -->';

	/**
	 * The fake database.
	 *
	 * @var object
	 */
	private $db;

	protected function setUp(): void {
		parent::setUp();
		$terms = array(
			7 => new \WP_Term(
				array(
					'term_id'  => 7,
					'taxonomy' => 'category',
					'name'     => 'Old',
					'slug'     => 'old',
				)
			),
			9 => new \WP_Term(
				array(
					'term_id'  => 9,
					'taxonomy' => 'category',
					'name'     => 'New',
					'slug'     => 'new',
				)
			),
		);
		$this->options['permalink_structure'] = '/%postname%/';
		Functions\when( 'get_term' )->alias( static fn( $id ) => $terms[ (int) $id ] ?? null );
		Functions\when( 'get_term_meta' )->justReturn( '9' );
		Functions\when( 'get_term_link' )->alias( static fn( $term ) => 'https://example.com/category/' . $term->slug . '/' );
		Functions\when( 'get_taxonomy' )->justReturn(
			(object) array(
				'public'  => true,
				'rewrite' => array(),
			)
		);
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'serialize_block_attributes' )->alias( static fn( $attrs ) => json_encode( $attrs ) );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'post_type_supports' )->justReturn( false );
		Functions\when( 'current_time' )->justReturn( '2026-12-23 10:00:00' );
		Functions\when( 'clean_post_cache' )->justReturn( null );
		Functions\when( 'number_format_i18n' )->returnArg();
		Functions\when( 'untrailingslashit' )->alias( static fn( $text ) => rtrim( $text, '/' ) );

		global $wpdb;
		$this->db = new class( self::BLOCK ) {
			public $posts = 'wp_posts';
			public $written = array();
			private $content;

			public function __construct( $content ) {
				$this->content = $content;
			}

			public function esc_like( $text ) {
				return $text;
			}

			public function prepare( $query ) {
				return $query;
			}

			public function get_results( $query ) {
				if ( false !== strpos( $query, 'post_type IN' ) ) {
					return array();
				}
				return array(
					(object) array(
						'ID'           => 3,
						'post_type'    => 'page',
						'post_title'   => 'Home',
						'post_content' => $this->content,
					),
				);
			}

			public function update( $table, $data ) {
				$this->written[] = $data['post_content'];
				return 1;
			}
		};
		$wpdb = $this->db;
	}

	/**
	 * Deletes term 7, which the trash kept.
	 *
	 * @return References
	 */
	private function delete_old(): References {
		$references = new References( new Usage() );
		$references->before_delete( 7, 'category' );
		$snapshot          = ( new \ReflectionClass( Snapshot::class ) )->newInstanceWithoutConstructor();
		$snapshot->term_id = 7;
		$references->note_item( 55, $snapshot );
		$references->after_delete( 7, 1, 'category' );

		return $references;
	}

	public function test_a_delete_with_a_redirect_target_repoints_the_block_and_keeps_an_undo(): void {
		$this->delete_old();

		$this->assertStringContainsString( '"category":[9]', $this->db->written[0] );
		$this->assertArrayHasKey( 'delete:category:7', $this->options[ References::OPTION ] );
	}

	public function test_a_delete_inside_a_merge_is_left_to_the_merge(): void {
		Snapshotter::quiet( true );
		$this->delete_old();
		Snapshotter::quiet( false );

		$this->assertSame( array(), $this->db->written );
	}

	public function test_without_a_trash_item_nothing_is_rewritten(): void {
		$references = new References( new Usage() );
		$references->before_delete( 7, 'category' );
		$references->after_delete( 7, 1, 'category' );

		$this->assertSame( array(), $this->db->written );
	}
}
