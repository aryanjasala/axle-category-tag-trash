<?php
/**
 * A command that could not do what it was asked exits with an error.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Cli\Command;
use AryanX\Axle\CategoryTagTrash\Restorer;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/cli.php';

final class Round8CliExitTest extends TestCase {

	/** @var Command */
	private $command;

	protected function setUp(): void {
		parent::setUp();

		// No such trash item.
		Functions\when( 'get_post' )->justReturn( null );
		Functions\when( 'get_post_type' )->justReturn( false );
		Functions\when( 'wp_cache_delete' )->justReturn( true );

		$wpdb          = \Mockery::mock();
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturn( '' );
		$wpdb->shouldReceive( 'query' )->andReturn( 1 );
		$wpdb->shouldReceive( 'delete' )->andReturn( 1 );
		$GLOBALS['wpdb'] = $wpdb;

		$trash    = ( new \ReflectionClass( Trash::class ) )->newInstanceWithoutConstructor();
		$restorer = $this->with( Restorer::class, array( 'trash' => $trash ) );

		$this->command = $this->with(
			Command::class,
			array(
				'trash'    => $trash,
				'restorer' => $restorer,
			)
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function with( string $class_name, array $properties ): object {
		$reflect = new \ReflectionClass( $class_name );
		$made    = $reflect->newInstanceWithoutConstructor();
		foreach ( $properties as $name => $value ) {
			$property = $reflect->getProperty( $name );
			$property->setAccessible( true );
			$property->setValue( $made, $value );
		}

		return $made;
	}

	public function test_restoring_an_item_that_is_not_there_fails(): void {
		$this->expectExceptionMessage( '1 of 1 terms were not restored.' );
		$this->command->restore( array( '999' ) );
	}

	public function test_deleting_an_item_that_is_not_there_fails(): void {
		$this->expectExceptionMessage( '1 of 1 items were not deleted.' );
		$this->command->delete( array( '999' ), array() );
	}
}
