<?php
/**
 * Tests for rewriting the blocks that name a term.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\References;
use Brain\Monkey\Functions;

final class ReferencesRewriteTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_json_encode' )->alias(
			static function ( $value, $flags = 0 ) {
				return json_encode( $value, $flags );
			}
		);
		// What core's serialize_block_attributes() does.
		Functions\when( 'serialize_block_attributes' )->alias(
			static function ( $attrs ) {
				$json = json_encode( $attrs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES );

				return str_replace( array( '--', '<', '>', '&', '\\"' ), array( '\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022' ), $json );
			}
		);
		Functions\when( 'untrailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/' );
			}
		);
	}

	private function merge_rule(): array {
		return array(
			'from_taxonomy' => 'category',
			'from_id'       => 5,
			'to_taxonomy'   => 'category',
			'to_id'         => 9,
			'from_url'      => 'https://example.com/category/old/',
			'to_url'        => 'https://example.com/category/new/',
			'to_name'       => 'New',
		);
	}

	private function move_rule(): array {
		return array(
			'from_taxonomy' => 'post_tag',
			'from_id'       => 5,
			'to_taxonomy'   => 'category',
			'to_id'         => 5,
			'from_url'      => 'https://example.com/tag/old/',
			'to_url'        => 'https://example.com/category/old/',
		);
	}

	public function test_a_query_loop_in_the_old_format_follows_a_merge(): void {
		$content = 'Intro <!-- wp:query {"queryId":1,"query":{"perPage":3,"taxQuery":{"category":[5,7]}}} --><div></div><!-- /wp:query --> end';

		$result = References::rewrite( $content, $this->merge_rule() );

		$this->assertStringContainsString( '"taxQuery":{"category":[7,9]}', $result['content'] );
		$this->assertStringStartsWith( 'Intro <!-- wp:query {"queryId":1', $result['content'] );
		$this->assertStringEndsWith( '<div></div><!-- /wp:query --> end', $result['content'] );
		$this->assertCount( 1, $result['changes'] );
	}

	public function test_a_term_the_loop_already_shows_is_not_repeated(): void {
		$content = '<!-- wp:query {"query":{"taxQuery":{"category":[5,9]}}} --><!-- /wp:query -->';

		$result = References::rewrite( $content, $this->merge_rule() );

		$this->assertStringContainsString( '"category":[9]', $result['content'] );
	}

	public function test_the_include_and_exclude_format_keeps_each_side(): void {
		$content = '<!-- wp:query {"query":{"taxQuery":{"include":{"category":[5]},"exclude":{"category":[5],"post_tag":[2]}}}} --><!-- /wp:query -->';

		$result = References::rewrite( $content, $this->merge_rule() );

		$this->assertStringContainsString( '"include":{"category":[9]}', $result['content'] );
		$this->assertStringContainsString( '"exclude":{"post_tag":[2],"category":[9]}', $result['content'] );
	}

	public function test_the_early_category_ids_follow_into_the_tax_query(): void {
		$content = '<!-- wp:query {"query":{"categoryIds":[5]}} --><!-- /wp:query -->';

		$result = References::rewrite( $content, $this->merge_rule() );

		$this->assertStringNotContainsString( 'categoryIds', $result['content'] );
		$this->assertStringContainsString( '"taxQuery":{"category":[9]}', $result['content'] );
	}

	public function test_a_move_puts_the_term_under_the_new_taxonomy(): void {
		$content = '<!-- wp:query {"query":{"taxQuery":{"post_tag":[5,6]}}} --><!-- /wp:query -->';

		$result = References::rewrite( $content, $this->move_rule() );

		$this->assertStringContainsString( '"post_tag":[6]', $result['content'] );
		$this->assertStringContainsString( '"category":[5]', $result['content'] );
	}

	public function test_a_loop_that_does_not_use_the_term_is_left_byte_for_byte(): void {
		$content = '<!-- wp:query {"query":{"taxQuery":{"category":[50]},"search":"a--b"}} --><!-- /wp:query -->';

		$result = References::rewrite( $content, $this->merge_rule() );

		$this->assertSame( $content, $result['content'] );
		$this->assertSame( array(), $result['changes'] );
	}

	public function test_a_navigation_link_follows_with_its_address(): void {
		$content = '<!-- wp:navigation-link {"label":"Old","type":"category","id":5,"url":"https://example.com/category/old/","kind":"taxonomy"} /-->';

		$result = References::rewrite( $content, $this->merge_rule() );

		$this->assertStringContainsString( '"id":9', $result['content'] );
		$this->assertStringContainsString( 'https://example.com/category/new/', $result['content'] );
		$this->assertStringContainsString( '"label":"Old"', $result['content'] );
		$this->assertStringEndsWith( ' /-->', $result['content'] );
	}

	public function test_a_navigation_link_to_a_tag_that_moves_becomes_a_category_link(): void {
		$content = '<!-- wp:navigation-link {"label":"Old","type":"tag","id":5,"url":"https://example.com/tag/old/","kind":"taxonomy"} /-->';

		$result = References::rewrite( $content, $this->move_rule() );

		$this->assertStringContainsString( '"type":"category"', $result['content'] );
		$this->assertStringContainsString( 'https://example.com/category/old/', $result['content'] );
	}

	public function test_a_link_with_another_address_keeps_it(): void {
		$content = '<!-- wp:navigation-link {"type":"category","id":5,"url":"https://example.com/custom/","kind":"taxonomy"} /-->';

		$result = References::rewrite( $content, $this->merge_rule() );

		$this->assertStringContainsString( 'https://example.com/custom/', $result['content'] );
		$this->assertStringContainsString( '"id":9', $result['content'] );
	}

	public function test_a_link_to_a_post_with_the_same_id_is_not_touched(): void {
		$content = '<!-- wp:navigation-link {"type":"page","id":5,"kind":"post-type"} /-->';

		$this->assertSame( $content, References::rewrite( $content, $this->merge_rule() )['content'] );
	}

	public function test_latest_posts_follow_a_merge_but_not_a_move_out_of_categories(): void {
		$content = '<!-- wp:latest-posts {"categories":[{"id":5,"value":"Old"}],"postsToShow":3} /-->';

		$merged = References::rewrite( $content, $this->merge_rule() );
		$this->assertStringContainsString( '"id":9', $merged['content'] );
		$this->assertStringContainsString( '"value":"New"', $merged['content'] );

		$rule              = $this->merge_rule();
		$rule['to_taxonomy'] = 'genre';
		$moved             = References::rewrite( $content, $rule );
		$this->assertSame( $content, $moved['content'] );
		$this->assertSame( 1, $moved['left'] );
	}

	public function test_a_block_with_a_similar_name_is_not_read(): void {
		$content = '<!-- wp:query-title {"id":5} /--><!-- wp:navigation {"id":5} /-->';

		$this->assertSame( $content, References::rewrite( $content, $this->merge_rule() )['content'] );
	}

	public function test_the_changes_put_the_old_comment_back(): void {
		$content = 'A <!-- wp:query {"query":{"taxQuery":{"category":[5]}}} --><!-- /wp:query --> B';

		$result = References::rewrite( $content, $this->merge_rule() );
		$back   = $result['content'];
		foreach ( array_reverse( $result['changes'] ) as $change ) {
			$at   = strpos( $back, $change[1] );
			$back = substr_replace( $back, $change[0], $at, strlen( $change[1] ) );
		}

		$this->assertSame( $content, $back );
	}
}
