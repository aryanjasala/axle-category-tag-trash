<?php
/**
 * Moving a child term under another parent keeps the HTML in its description.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Restorer;
use AryanX\Axle\CategoryTagTrash\Snapshot;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class Round8ReparentTest extends TestCase {

	public function test_undoing_a_merge_keeps_the_child_description(): void {
		$term              = \Mockery::mock( 'WP_Term' );
		$term->parent      = 7;
		$term->description = '<h2>Guides</h2><p>C:\\docs</p>';
		$keep              = null;
		$saved             = null;

		Functions\when( 'get_term' )->justReturn( $term );
		Functions\when( 'wp_slash' )->alias( 'addslashes' );
		Filters\expectAdded( 'pre_term_description' )->once()->whenHappen(
			static function ( $callback ) use ( &$keep ) {
				$keep = $callback;
			}
		);
		// As core: the description goes through the filters again, without a user wp_filter_kses strips it, then it is unslashed.
		Functions\when( 'wp_update_term' )->alias(
			static function () use ( $term, &$keep, &$saved ) {
				$value = addslashes( strip_tags( $term->description ) );
				$saved = stripslashes( $keep ? $keep( $value ) : $value );
				return array( 'term_id' => 5 );
			}
		);

		$snapshot           = ( new \ReflectionClass( Snapshot::class ) )->newInstanceWithoutConstructor();
		$snapshot->taxonomy = 'category';
		$undo               = new \ReflectionMethod( Restorer::class, 'undo_merge_links' );
		$undo->setAccessible( true );
		$undo->invoke(
			( new \ReflectionClass( Restorer::class ) )->newInstanceWithoutConstructor(),
			array(
				'reparented' => array(
					array(
						'id' => 5,
						'to' => 7,
					),
				),
			),
			$snapshot,
			9
		);

		$this->assertSame( '<h2>Guides</h2><p>C:\\docs</p>', $saved );
	}
}
