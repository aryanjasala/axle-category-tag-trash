<?php
/**
 * Tests for the "If this term is deleted" field on the term edit screen.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Admin\RedirectsTab;
use AryanX\Axle\CategoryTagTrash\Redirects;
use Brain\Monkey\Functions;

final class RedirectFieldTest extends TestCase {

	/**
	 * Term meta written or deleted, as [ function, term ID, value ].
	 *
	 * @var array<int, array{0: string, 1: int, 2: mixed}>
	 */
	private array $writes = array();

	protected function setUp(): void {
		parent::setUp();

		$this->writes = array();
		$_POST        = array();

		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return strtolower( (string) $key );
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_taxonomy' )->justReturn(
			(object) array(
				'cap' => (object) array(
					'manage_terms' => 'manage_categories',
					'edit_terms'   => 'manage_categories',
				),
			)
		);
		Functions\when( 'get_term' )->alias(
			static function ( $id ) {
				return in_array( (int) $id, array( 5, 9, 870 ), true ) ? new \WP_Term(
					array(
						'term_id'  => (int) $id,
						'name'     => 'Term ' . $id,
						'taxonomy' => 'post_tag',
					)
				) : null;
			}
		);
		Functions\when( 'update_term_meta' )->alias(
			function ( $term_id, $key, $value ) {
				$this->writes[] = array( 'update', (int) $term_id, $value );
				return true;
			}
		);
		Functions\when( 'delete_term_meta' )->alias(
			function ( $term_id ) {
				$this->writes[] = array( 'delete', (int) $term_id, null );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	public function test_saving_a_term_keeps_a_target_the_list_could_not_show(): void {
		// The tag's target (term 870) sorts after the first 200 choices, so the
		// browser posts the first option, "Do nothing". The form also says what it showed.
		$_POST = array(
			'axle_category_tag_trash_redirect_to_nonce' => 'nonce',
			'axle_category_tag_trash_redirect_to'       => '0',
			'axle_category_tag_trash_redirect_shown'    => '0',
		);

		( new RedirectsTab( new Redirects() ) )->save_field( 5 );

		$this->assertSame( array(), $this->writes, 'Saving the description must not erase the redirect.' );
	}

	public function test_a_changed_choice_is_still_saved_or_cleared(): void {
		$tab   = new RedirectsTab( new Redirects() );
		$_POST = array(
			'axle_category_tag_trash_redirect_to_nonce' => 'nonce',
			'axle_category_tag_trash_redirect_to'       => '9',
			'axle_category_tag_trash_redirect_shown'    => '870',
		);
		$tab->save_field( 5 );

		$_POST['axle_category_tag_trash_redirect_to'] = '0';
		$tab->save_field( 5 );

		$this->assertSame(
			array(
				array( 'update', 5, 9 ),
				array( 'delete', 5, null ),
			),
			$this->writes
		);
	}

	public function test_the_saved_target_is_added_to_the_choices_when_the_list_left_it_out(): void {
		$select = "<select name='x' id='x' class='postform'>\n\t<option value='0'>Do nothing</option>\n\t<option class=\"level-0\" value=\"9\">Term 9</option>\n</select>\n";
		$target = new \WP_Term(
			array(
				'term_id' => 870,
				'name'    => 'Zebra & co',
			)
		);

		$html = RedirectsTab::with_saved_option( $select, $target );

		$this->assertStringContainsString( '<option class="level-0" value="870" selected="selected">Zebra &amp; co</option>', $html );
		$this->assertLessThan( strpos( $html, 'value="9"' ), strpos( $html, 'value="870"' ), 'right after "Do nothing"' );
		$this->assertSame( $select, RedirectsTab::with_saved_option( $select, null ) );
		$this->assertSame( $html, RedirectsTab::with_saved_option( $html, $target ), 'not added twice' );
	}
}
