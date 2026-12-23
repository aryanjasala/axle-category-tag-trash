<?php
/**
 * Tests for the limit that merges of one request share.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Merger;
use AryanX\Axle\CategoryTagTrash\Settings;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Filters;

final class MergerRequestBudgetTest extends TestCase {

	private function budget( Merger $merger ) {
		$property = new \ReflectionProperty( Merger::class, 'request_budget' );
		$property->setAccessible( true );

		return $property->getValue( $merger );
	}

	public function test_no_shared_limit_until_a_bulk_merge_asks_for_one(): void {
		$this->assertNull( $this->budget( new Merger( new Trash( new Settings() ) ) ) );
	}

	public function test_the_shared_limit_defaults_to_one_batch_and_follows_a_filter(): void {
		$merger = new Merger( new Trash( new Settings() ) );
		$merger->share_request_budget();
		$this->assertSame( 5000, $this->budget( $merger ) );

		$other = new Merger( new Trash( new Settings() ) );
		Filters\expectApplied( 'axle_category_tag_trash_merge_request_budget' )->once()->andReturn( 1200 );
		$other->share_request_budget();
		$this->assertSame( 1200, $this->budget( $other ) );
	}

	public function test_a_second_call_in_the_same_request_keeps_what_is_left(): void {
		$merger = new Merger( new Trash( new Settings() ) );
		Filters\expectApplied( 'axle_category_tag_trash_merge_request_budget' )->once()->andReturn( 300 );
		$merger->share_request_budget();
		$merger->share_request_budget();

		$this->assertSame( 300, $this->budget( $merger ) );
	}
}
