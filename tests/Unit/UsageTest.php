<?php
/**
 * Tests for finding what still points at a term.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Usage;
use Brain\Monkey\Functions;

final class UsageTest extends TestCase {

	/**
	 * A term.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return \WP_Term
	 */
	private function term( int $term_id, string $taxonomy = 'category' ): \WP_Term {
		return new \WP_Term(
			array(
				'term_id'  => $term_id,
				'taxonomy' => $taxonomy,
				'name'     => 'Recipes',
			)
		);
	}

	public function test_a_query_loop_that_shows_the_term_is_found_in_both_stored_formats(): void {
		$term = $this->term( 12 );

		$this->assertSame( Usage::QUERY, Usage::query_use( array( 'taxQuery' => array( 'category' => array( 3, 12 ) ) ), $term ), 'before 7.0' );
		$this->assertSame( Usage::QUERY, Usage::query_use( array( 'taxQuery' => array( 'include' => array( 'category' => array( '12' ) ) ) ), $term ), '7.0 and later' );
		$this->assertSame( Usage::QUERY, Usage::query_use( array( 'categoryIds' => array( 12 ) ), $term ), 'the first Query Loop' );
		$this->assertSame( Usage::QUERY_EXCEPT, Usage::query_use( array( 'taxQuery' => array( 'exclude' => array( 'category' => array( 12 ) ) ) ), $term ) );
	}

	public function test_a_query_loop_that_does_not_filter_by_the_term_is_left_alone(): void {
		$term = $this->term( 12 );

		$this->assertSame( '', Usage::query_use( array(), $term ) );
		$this->assertSame( '', Usage::query_use( array( 'taxQuery' => array( 'category' => array( 120 ) ) ), $term ) );
		$this->assertSame( '', Usage::query_use( array( 'taxQuery' => array( 'post_tag' => array( 12 ) ) ), $term ), 'a tag with the same ID' );
		$this->assertSame( '', Usage::query_use( array( 'tagIds' => array( 12 ) ), $term ) );
		$this->assertSame( Usage::QUERY, Usage::query_use( array( 'tagIds' => array( 12 ) ), $this->term( 12, 'post_tag' ) ) );
	}

	public function test_a_navigation_link_to_the_term_is_found_by_its_id_and_type(): void {
		$link = array(
			'kind' => 'taxonomy',
			'type' => 'tag',
			'id'   => 7,
		);

		$this->assertTrue( Usage::links_to( $link, $this->term( 7, 'post_tag' ) ), 'the block calls tags "tag"' );
		$this->assertFalse( Usage::links_to( $link, $this->term( 7, 'category' ) ) );
		$this->assertFalse( Usage::links_to( array( 'kind' => 'post-type' ) + $link, $this->term( 7, 'post_tag' ) ) );
		$this->assertTrue(
			Usage::links_to(
				array(
					'kind' => 'taxonomy',
					'type' => 'genre',
					'id'   => 9,
				),
				$this->term( 9, 'genre' )
			)
		);
	}

	public function test_the_address_is_only_looked_for_with_pretty_permalinks(): void {
		Functions\when( 'get_term_link' )->justReturn( 'https://example.test/blog/category/recipes/' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );

		$this->assertSame( '', Usage::address( $this->term( 12 ) ) );

		$this->options['permalink_structure'] = '/%postname%/';
		$this->assertSame( '/blog/category/recipes/', Usage::address( $this->term( 12 ) ) );

		Functions\when( 'get_term_link' )->justReturn( 'https://example.test/?cat=12' );
		$this->assertSame( '', Usage::address( $this->term( 12 ) ) );
	}

	public function test_a_link_to_the_address_must_be_this_term_on_this_site(): void {
		Functions\when( 'home_url' )->justReturn( 'https://example.test' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		$path = '/category/news/';

		$this->assertTrue( Usage::content_links_to( '<a href="/category/news/">News</a>', $path ) );
		$this->assertTrue( Usage::content_links_to( '<a href="https://example.test/category/news/">News</a>', $path ) );
		$this->assertTrue( Usage::content_links_to( 'see https://example.test/category/news/?page=2 now', $path ) );
		$this->assertFalse( Usage::content_links_to( '<a href="/category/news/politics/">Politics</a>', $path ) );
		$this->assertFalse( Usage::content_links_to( '<a href="https://other-site.com/category/news/">News</a>', $path ) );
		$this->assertFalse( Usage::content_links_to( '<a href="https://example.test.evil.com/category/news/">News</a>', $path ) );
		$this->assertFalse( Usage::content_links_to( 'nothing here', $path ) );
		$this->assertFalse( Usage::content_links_to( '/category/news/', '' ) );
	}

	public function test_every_kind_says_what_happens_and_the_text_can_be_changed(): void {
		$effects = Usage::effects();

		foreach ( array( Usage::QUERY, Usage::QUERY_EXCEPT, Usage::LATEST_POSTS, Usage::NAVIGATION, Usage::MENU, Usage::ADDRESS ) as $kind ) {
			$this->assertNotSame( '', $effects[ $kind ] ?? '', $kind );
		}
	}

	/**
	 * Calls the private place text of a post row.
	 *
	 * @param object $row Row with ID, post_type and post_title.
	 * @return string
	 */
	private function place_of( $row ): string {
		$method = new \ReflectionMethod( Usage::class, 'post_place' );
		$method->setAccessible( true );

		return (string) $method->invoke( null, $row );
	}

	public function test_the_title_of_a_post_the_user_can_read_is_shown(): void {
		Functions\when( 'get_post_type_object' )->justReturn( (object) array( 'labels' => (object) array( 'singular_name' => 'Page' ) ) );
		Functions\when( 'current_user_can' )->justReturn( true );

		$this->assertSame( 'Page "Spring sale"', $this->place_of( (object) array( 'ID' => 4, 'post_type' => 'page', 'post_title' => 'Spring sale' ) ) );
	}

	public function test_the_title_of_a_post_the_user_cannot_read_is_never_printed(): void {
		Functions\when( 'get_post_type_object' )->justReturn( (object) array( 'labels' => (object) array( 'singular_name' => 'Page' ) ) );
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap, $id = 0 ) {
				return 'read_post' !== $cap || 4 !== $id;
			}
		);

		$place = $this->place_of( (object) array( 'ID' => 4, 'post_type' => 'page', 'post_title' => 'Secret launch plan' ) );

		$this->assertSame( 'Page you cannot open', $place );
		$this->assertStringNotContainsString( 'Secret', $place );
	}
}
