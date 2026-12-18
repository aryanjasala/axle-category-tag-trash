<?php
/**
 * Tests that every ability only reads.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Abilities;
use AryanX\Axle\CategoryTagTrash\Merger;
use AryanX\Axle\CategoryTagTrash\Settings;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Functions;

final class AbilitiesTest extends TestCase {

	/**
	 * Abilities registered, keyed by name.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $registered = array();

	protected function setUp(): void {
		parent::setUp();

		$this->registered = array();
		Functions\when( 'wp_register_ability' )->alias(
			function ( $name, $args ) {
				$this->registered[ $name ] = $args;
			}
		);
	}

	public function test_only_read_only_abilities_are_registered(): void {
		$trash = new Trash( new Settings() );
		( new Abilities( $trash, new Merger( $trash ) ) )->register_abilities();

		$names = array_keys( $this->registered );
		sort( $names );
		$this->assertSame( array( 'axle-category-tag-trash/list', 'axle-category-tag-trash/preview-merge' ), $names );

		foreach ( $this->registered as $name => $args ) {
			$this->assertTrue( $args['meta']['annotations']['readonly'], $name . ' is read-only' );
			$this->assertFalse( $args['meta']['annotations']['destructive'] ?? false, $name . ' is not destructive' );
			$this->assertIsCallable( $args['permission_callback'], $name . ' checks permissions' );
		}
	}
}
