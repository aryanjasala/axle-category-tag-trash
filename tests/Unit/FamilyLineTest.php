<?php
/**
 * Tests the "Works well with" line and the review ask.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Admin\FamilyLine;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Due, shown, done, and every reason not to ask.
 */
class FamilyLineTest extends TestCase {

	/**
	 * User meta by user ID and key.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $meta = array();

	/**
	 * The signed-in user.
	 */
	private int $user = 7;

	/**
	 * What wp_get_environment_type() returns.
	 */
	private string $environment = 'production';

	/**
	 * The application password of the request, or null.
	 */
	private ?string $app_password = null;

	/**
	 * Whether the request is WP-Cron.
	 */
	private bool $cron = false;

	/**
	 * Active plugins.
	 *
	 * @var string[]
	 */
	private array $active = array();

	protected function setUp(): void {
		parent::setUp();

		$this->meta         = array();
		$this->user         = 7;
		$this->environment  = 'production';
		$this->app_password = null;
		$this->cron         = false;
		$this->active       = array();
		FamilyLine::reset();

		Functions\when( 'get_current_user_id' )->alias( fn() => $this->user );
		Functions\when( 'get_user_meta' )->alias( fn( $user, $key ) => $this->meta[ $user ][ $key ] ?? '' );
		Functions\when( 'update_user_meta' )->alias(
			function ( $user, $key, $value ) {
				$this->meta[ $user ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_get_environment_type' )->alias( fn() => $this->environment );
		Functions\when( 'rest_get_authenticated_app_password' )->alias( fn() => $this->app_password );
		Functions\when( 'wp_doing_cron' )->alias( fn() => $this->cron );
		Functions\when( 'is_plugin_active' )->alias( fn( $plugin ) => in_array( $plugin, $this->active, true ) );
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'wp_print_inline_script_tag' )->justReturn( null );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
	}

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	/**
	 * What the screen prints above its footer.
	 */
	private function screen(): string {
		ob_start();
		( new FamilyLine() )->render();
		return (string) ob_get_clean();
	}

	/**
	 * The stored times of the signed-in user.
	 *
	 * @return array<string, int>
	 */
	private function state(): array {
		return $this->meta[ $this->user ][ FamilyLine::META ] ?? array();
	}

	private function asks( string $html ): bool {
		return false !== strpos( $html, 'axle-ask__review' );
	}

	public function test_nothing_is_asked_without_a_success(): void {
		$this->assertFalse( $this->asks( $this->screen() ) );
		$this->assertSame( array(), $this->state() );
	}

	public function test_a_success_marks_due_and_the_next_screen_asks(): void {
		Actions\expectDone( 'axle_category_tag_trash_review_ask_shown' )->once();

		FamilyLine::mark_success();
		$this->assertGreaterThan( 0, $this->state()['due'] );
		$this->assertSame( 0, $this->state()['shown'] );

		$this->assertTrue( $this->asks( $this->screen() ) );
		$this->assertGreaterThan( 0, $this->state()['shown'] );
		$this->assertTrue( $this->asks( $this->screen() ), 'It stays until answered.' );
	}

	public function test_no_person_is_marked(): void {
		$this->user = 0;
		FamilyLine::mark_success();

		$this->assertSame( array(), $this->meta );
	}

	public function test_cron_and_application_passwords_are_not_people(): void {
		$this->cron = true;
		FamilyLine::mark_success();
		$this->cron         = false;
		$this->app_password = 'uuid';
		FamilyLine::mark_success();

		$this->assertSame( array(), $this->meta );
	}

	public function test_a_copy_of_a_site_neither_marks_nor_asks(): void {
		$on_copies         = false;
		$this->environment = 'staging';
		FamilyLine::mark_success();
		$this->assertSame( $on_copies, array() !== $this->meta );

		$this->environment = 'production';
		FamilyLine::mark_success();
		$this->environment = 'staging';
		$this->assertSame( $on_copies, $this->asks( $this->screen() ) );
	}

	public function test_a_page_with_an_error_does_not_ask(): void {
		FamilyLine::mark_success();
		FamilyLine::not_now();

		$this->assertFalse( $this->asks( $this->screen() ) );
		$this->assertSame( 0, $this->state()['shown'] );
	}

	public function test_it_ends_after_fourteen_days(): void {
		Actions\expectDone( 'axle_category_tag_trash_review_ask_done' )->once()->with( 'expired', 7 );
		$this->meta[7][ FamilyLine::META ] = array(
			'due'   => time() - 20 * DAY_IN_SECONDS,
			'shown' => time() - 14 * DAY_IN_SECONDS,
			'done'  => 0,
		);

		$this->assertFalse( $this->asks( $this->screen() ) );
		$this->assertGreaterThan( 0, $this->state()['done'] );
	}

	public function test_an_ended_ask_never_comes_back(): void {
		$this->meta[7][ FamilyLine::META ] = array(
			'due'   => 1,
			'shown' => 2,
			'done'  => 3,
		);
		FamilyLine::mark_success();

		$this->assertFalse( $this->asks( $this->screen() ) );
		$this->assertSame( 3, $this->state()['done'] );
	}

	/**
	 * A sibling that is not this plugin.
	 */
	private function sibling_key(): string {
		return 'axle_sessions_review_ask' === FamilyLine::META ? 'axle_review_review_ask' : 'axle_sessions_review_ask';
	}

	public function test_a_sibling_that_asked_lately_makes_it_wait(): void {
		$this->meta[7][ $this->sibling_key() ] = array( 'shown' => time() - 89 * DAY_IN_SECONDS );
		FamilyLine::mark_success();

		$this->assertFalse( $this->asks( $this->screen() ) );
		$this->assertSame( 0, $this->state()['shown'] );

		$this->meta[7][ $this->sibling_key() ] = array( 'shown' => time() - 90 * DAY_IN_SECONDS );
		$this->assertTrue( $this->asks( $this->screen() ) );
	}

	public function test_the_filter_switches_the_ask_off(): void {
		Filters\expectApplied( 'axle_category_tag_trash_review_ask_enabled' )->andReturn( false );
		FamilyLine::mark_success();

		$this->assertFalse( $this->asks( $this->screen() ) );
	}

	public function test_no_thanks_ends_it_for_the_current_user_only(): void {
		Functions\expect( 'check_admin_referer' )->once()->with( FamilyLine::ACTION );
		Functions\when( 'wp_get_referer' )->justReturn( false );
		Functions\when( 'wp_safe_redirect' )->alias(
			function () {
				throw new \RuntimeException( 'redirected' );
			}
		);
		Actions\expectDone( 'axle_category_tag_trash_review_ask_done' )->once()->with( 'no', 7 );
		$_POST = array(
			'answer'  => 'no',
			'user_id' => '9',
		);

		try {
			( new FamilyLine() )->handle();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}

		$this->assertGreaterThan( 0, $this->state()['done'] );
		$this->assertSame( array( 7 ), array_keys( $this->meta ) );
	}

	public function test_the_line_hides_once_the_other_plugin_is_active(): void {
		$pair = array(
			'name'   => 'Activity Log with Undo',
			'url'    => 'https://axlewp.com/plugins/activity-log-with-undo/',
			'active' => 'activity-log-with-undo/activity-log-with-undo.php',
			/* translators: %s: name of another plugin, linked. */
			'text'   => __( 'Works well with %s: it lists deleted, merged and restored terms.', 'axle-category-tag-trash' ),
		);
		if ( ! $pair ) {
			$this->assertStringNotContainsString( 'axle-family', $this->screen() );
			return;
		}

		$this->assertStringContainsString( '<a href="' . $pair['url'] . '">' . $pair['name'] . '</a>', $this->screen() );

		$this->active = array( $pair['active'] );
		$this->assertStringNotContainsString( 'axle-family', $this->screen() );
	}

	public function test_uninstall_removes_the_user_meta(): void {
		$uninstall = (string) file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' );

		$this->assertStringContainsString( "'" . FamilyLine::META . "'", $uninstall );
	}
}
