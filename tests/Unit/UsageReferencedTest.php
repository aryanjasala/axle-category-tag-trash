<?php
/**
 * Tests for collecting the terms that blocks use.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Usage;

final class UsageReferencedTest extends TestCase {

	/**
	 * Term IDs found in some blocks.
	 *
	 * @param array[] $blocks   Parsed blocks.
	 * @param string  $taxonomy Taxonomy.
	 * @return int[]
	 */
	private function ids( array $blocks, string $taxonomy ): array {
		$ids = array();
		Usage::collect( $blocks, $taxonomy, $ids );
		$keys = array_keys( $ids );
		sort( $keys );

		return $keys;
	}

	public function test_a_query_loop_in_either_stored_format_is_collected(): void {
		$blocks = array(
			array( 'blockName' => 'core/query', 'attrs' => array( 'query' => array( 'taxQuery' => array( 'category' => array( 3 ) ) ) ) ),
			array( 'blockName' => 'core/query', 'attrs' => array( 'query' => array( 'taxQuery' => array( 'include' => array( 'category' => array( '7' ), 'post_tag' => array( 9 ) ) ) ) ) ),
		);

		$this->assertSame( array( 3, 7 ), $this->ids( $blocks, 'category' ) );
		$this->assertSame( array( 9 ), $this->ids( $blocks, 'post_tag' ) );
	}

	public function test_blocks_inside_other_blocks_are_read(): void {
		$blocks = array(
			array(
				'blockName'   => 'core/group',
				'attrs'       => array(),
				'innerBlocks' => array(
					array( 'blockName' => 'core/latest-posts', 'attrs' => array( 'categories' => array( array( 'id' => 5 ) ) ) ),
					array( 'blockName' => 'core/navigation-link', 'attrs' => array( 'kind' => 'taxonomy', 'type' => 'category', 'id' => 6 ) ),
					array( 'blockName' => 'core/navigation-link', 'attrs' => array( 'kind' => 'post-type', 'type' => 'page', 'id' => 8 ) ),
				),
			),
		);

		$this->assertSame( array( 5, 6 ), $this->ids( $blocks, 'category' ) );
	}

	public function test_tags_are_linked_by_the_name_tag(): void {
		$blocks = array( array( 'blockName' => 'core/navigation-submenu', 'attrs' => array( 'kind' => 'taxonomy', 'type' => 'tag', 'id' => 11 ) ) );

		$this->assertSame( array( 11 ), $this->ids( $blocks, 'post_tag' ) );
		$this->assertSame( array(), $this->ids( $blocks, 'category' ) );
	}
}
