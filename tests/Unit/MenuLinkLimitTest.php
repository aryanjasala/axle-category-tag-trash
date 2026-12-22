<?php
/**
 * Tests for how many menu links of one term a delete or a merge carries.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Snapshotter;
use Brain\Monkey\Filters;

final class MenuLinkLimitTest extends TestCase {

	public function test_the_default_covers_a_term_with_hundreds_of_menu_links(): void {
		$this->assertSame( 500, Snapshotter::menu_link_limit() );
	}

	public function test_the_limit_follows_a_filter_and_never_drops_below_one(): void {
		Filters\expectApplied( 'axle_category_tag_trash_menu_links_limit' )->once()->andReturn( 2000 );
		$this->assertSame( 2000, Snapshotter::menu_link_limit() );

		Filters\expectApplied( 'axle_category_tag_trash_menu_links_limit' )->once()->andReturn( -3 );
		$this->assertSame( 1, Snapshotter::menu_link_limit() );
	}
}
