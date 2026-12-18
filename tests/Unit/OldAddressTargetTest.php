<?php
/**
 * Tests for the address typed as a redirect target for a deleted term.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\OldAddresses;
use AryanX\Axle\CategoryTagTrash\Redirects;
use AryanX\Axle\CategoryTagTrash\Settings;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Functions;

final class OldAddressTargetTest extends TestCase {

	/**
	 * Cleans a typed address on a site whose address is $home.
	 *
	 * @param string $home Site address.
	 * @param string $url  What the person typed.
	 * @return string
	 */
	private function clean( string $home, string $url ): string {
		Functions\when( 'home_url' )->alias(
			static function ( $path = '' ) use ( $home ) {
				return $home . $path;
			}
		);
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'esc_url_raw' )->returnArg();

		$addresses = new OldAddresses( new Trash( new Settings() ), new Redirects() );
		$clean     = new \ReflectionMethod( $addresses, 'clean_url' );
		$clean->setAccessible( true );

		return (string) $clean->invoke( $addresses, $url );
	}

	public function test_a_path_pasted_from_the_address_bar_of_a_site_in_a_folder_keeps_one_folder(): void {
		$this->assertSame( 'https://example.test/blog/news/', $this->clean( 'https://example.test/blog', '/blog/news/' ) );
		$this->assertSame( 'https://example.test/blog', $this->clean( 'https://example.test/blog', '/blog' ) );
	}

	public function test_a_path_inside_the_site_is_still_relative_to_the_site(): void {
		$this->assertSame( 'https://example.test/blog/news/', $this->clean( 'https://example.test/blog', '/news/' ) );
		$this->assertSame( 'https://example.test/blogroll/', $this->clean( 'https://example.test', '/blogroll/' ) );
		$this->assertSame( 'https://example.test/blog/blogroll/', $this->clean( 'https://example.test/blog', '/blogroll/' ), 'a path that only starts with the same letters' );
		$this->assertSame( 'http://example.test:8080/blog/news/', $this->clean( 'http://example.test:8080/blog', '/blog/news/' ) );
	}
}
