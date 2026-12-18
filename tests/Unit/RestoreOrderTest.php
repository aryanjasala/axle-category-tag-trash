<?php
/**
 * Tests for the order of a bulk restore, and the restore lock.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Restorer;
use AryanX\Axle\CategoryTagTrash\Snapshot;

final class RestoreOrderTest extends TestCase {

	/**
	 * A snapshot of a category.
	 *
	 * @param int   $term_id  Term ID.
	 * @param int   $parent   Parent term ID.
	 * @param int[] $children Child term IDs.
	 * @return Snapshot
	 */
	private function term( int $term_id, int $parent = 0, array $children = array() ): Snapshot {
		$snapshot           = new Snapshot();
		$snapshot->term_id  = $term_id;
		$snapshot->taxonomy = 'category';
		$snapshot->parent   = $parent;
		$snapshot->children = $children;

		return $snapshot;
	}

	public function test_a_bulk_restore_brings_parents_back_before_their_children(): void {
		// Deleted children first: each child knows its parent.
		$order = Restorer::parents_first(
			array(
				101 => $this->term( 11, 10 ),
				102 => $this->term( 12, 11 ),
				103 => $this->term( 10 ),
				104 => $this->term( 20 ),
			)
		);

		$this->assertSame( array( 103, 101, 102, 104 ), $order );
	}

	public function test_a_parent_that_lists_a_child_comes_first_even_when_the_child_lost_its_parent(): void {
		// Saved by an older version in a bulk delete: the parent went first, so the
		// child was recorded at the level WordPress had moved it up to.
		$order = Restorer::parents_first(
			array(
				201 => $this->term( 31 ),
				202 => $this->term( 30, 0, array( 31 ) ),
			)
		);

		$this->assertSame( array( 202, 201 ), $order );
	}

	public function test_missing_items_and_loops_keep_their_place(): void {
		$order = Restorer::parents_first(
			array(
				301 => null,
				302 => $this->term( 40, 41 ),
				303 => $this->term( 41, 40 ),
			)
		);

		$this->assertSame( array( 301, 303, 302 ), $order );
	}

	public function test_old_snapshots_move_children_back_from_where_their_parent_was(): void {
		$old         = $this->term( 50, 7 );
		$new         = $this->term( 50, 8 );
		$new->deleted_parent = 7;

		$this->assertSame( 7, $old->children_moved_to(), 'saved before 3.2.0: only the parent is known' );
		$this->assertSame( 7, $new->children_moved_to(), 'the parent at the moment of the delete' );
		$this->assertSame( 7, Snapshot::from_array( $old->to_array() )->children_moved_to() );
	}
}
