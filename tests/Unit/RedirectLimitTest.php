<?php
/**
 * Tests for the warning that the redirect list is full.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Health\SiteHealth;
use AryanX\Axle\CategoryTagTrash\Merger;
use AryanX\Axle\CategoryTagTrash\OldAddresses;
use AryanX\Axle\CategoryTagTrash\Redirects;
use AryanX\Axle\CategoryTagTrash\Settings;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class RedirectLimitTest extends TestCase {

	/**
	 * Saves redirects.
	 *
	 * @param int $count How many.
	 */
	private function save( int $count ): void {
		$map = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$map[ 'category/old-' . $i ] = array(
				'taxonomy' => 'category',
				'term'     => $i,
			);
		}
		$this->options[ Redirects::OPTION ] = $map;
	}

	private function health(): SiteHealth {
		$trash = new Trash( new Settings() );

		return new SiteHealth( $trash, new Merger( $trash ), new OldAddresses( $trash, new Redirects() ) );
	}

	public function test_a_list_below_the_limit_is_not_full(): void {
		$this->save( 9 );
		Filters\expectApplied( 'axle_category_tag_trash_redirect_limit' )->andReturn( 10 );

		$this->assertFalse( Redirects::at_limit() );
		$this->assertSame( 'good', $this->health()->run_redirect_limit()['status'] );
	}

	public function test_a_full_list_is_recommended_in_site_health(): void {
		$this->save( 10 );
		Filters\expectApplied( 'axle_category_tag_trash_redirect_limit' )->andReturn( 10 );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'number_format_i18n' )->returnArg();

		$this->assertTrue( Redirects::at_limit() );
		$result = $this->health()->run_redirect_limit();
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( '10', $result['description'] );
	}

	public function test_nothing_is_reported_when_redirects_are_off(): void {
		$this->save( 10 );
		Filters\expectApplied( 'axle_category_tag_trash_redirects_enabled' )->andReturn( false );
		Filters\expectApplied( 'axle_category_tag_trash_redirect_limit' )->andReturn( 10 );

		$this->assertFalse( Redirects::at_limit() );
	}
}
