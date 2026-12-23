<?php
/**
 * Tests for the near-duplicate key and the guard against new duplicates.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Tests\Unit;

use AryanX\Axle\CategoryTagTrash\Duplicates;
use AryanX\Axle\CategoryTagTrash\Merger;
use AryanX\Axle\CategoryTagTrash\Settings;
use AryanX\Axle\CategoryTagTrash\Trash;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class DuplicatesTest extends TestCase {

	/**
	 * Whether the current user may add terms.
	 *
	 * @var bool
	 */
	private bool $may_add = true;

	/**
	 * Names that exist exactly, which core handles itself.
	 *
	 * @var string[]
	 */
	private array $exact = array();

	protected function setUp(): void {
		parent::setUp();

		$this->may_add = true;
		$this->exact   = array();
		Functions\when( 'remove_accents' )->alias(
			static function ( $text ) {
				return strtr( (string) $text, array( 'é' => 'e', 'è' => 'e', 'ü' => 'u', 'ñ' => 'n' ) );
			}
		);
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'get_taxonomy' )->alias(
			static function ( $taxonomy ) {
				return in_array( $taxonomy, array( 'post_tag', 'category' ), true )
					? (object) array(
						'hierarchical' => 'category' === $taxonomy,
						'cap'          => (object) array( 'edit_terms' => 'manage_categories' ),
					)
					: false;
			}
		);
		Functions\when( 'current_user_can' )->alias(
			function () {
				return $this->may_add;
			}
		);
		Functions\when( 'term_exists' )->alias(
			function ( $name ) {
				return in_array( $name, $this->exact, true ) ? 1 : null;
			}
		);
		Functions\when( 'get_terms' )->justReturn(
			array(
				10 => 'WordPress',
				11 => 'Word Press',
				12 => 'Tutorials',
				13 => 'Café',
			)
		);
		Functions\when( 'get_term' )->alias(
			static function ( $id ) {
				return new \WP_Term(
					array(
						'term_id' => (int) $id,
						'name'    => 'WordPress',
					)
				);
			}
		);
	}

	private function duplicates(): Duplicates {
		return new Duplicates( new Merger( new Trash( new Settings() ) ) );
	}

	public function test_names_that_differ_in_case_spacing_and_punctuation_share_a_key(): void {
		$this->assertSame( Duplicates::key( 'WordPress' ), Duplicates::key( 'Word Press' ) );
		$this->assertSame( Duplicates::key( 'WordPress' ), Duplicates::key( 'word-press' ) );
		$this->assertSame( Duplicates::key( 'Cafe' ), Duplicates::key( 'Café' ) );
	}

	public function test_one_plural_s_is_ignored_but_not_in_words_that_end_so(): void {
		$this->assertSame( Duplicates::key( 'Tutorial' ), Duplicates::key( 'Tutorials' ) );
		$this->assertNotSame( Duplicates::key( 'Class' ), Duplicates::key( 'Clas' ) );
		$this->assertSame( 'bonus', Duplicates::key( 'Bonus' ) );
		$this->assertSame( 'cs', Duplicates::key( 'CS' ) );
	}

	public function test_short_words_keep_their_s_so_news_and_new_are_not_duplicates(): void {
		$this->assertNotSame( Duplicates::key( 'News' ), Duplicates::key( 'New' ) );
		$this->assertNotSame( Duplicates::key( 'Lens' ), Duplicates::key( 'Len' ) );
		$this->assertSame( Duplicates::key( 'Jeans' ), Duplicates::key( 'Jean' ) );
	}

	public function test_the_plural_length_can_be_changed_by_a_filter(): void {
		Filters\expectApplied( 'axle_category_tag_trash_duplicate_plural_min' )->once()->andReturn( 2 );

		$this->assertSame( 'new', Duplicates::key( 'News' ) );
	}

	public function test_plus_and_hash_stay_part_of_the_key(): void {
		$this->assertNotSame( Duplicates::key( 'C++' ), Duplicates::key( 'C#' ) );
		$this->assertNotSame( Duplicates::key( 'C++' ), Duplicates::key( 'C' ) );
		$this->assertNotSame( Duplicates::key( '.NET' ), Duplicates::key( 'NET Core' ) );
	}

	public function test_names_in_other_scripts_keep_their_own_key(): void {
		$this->assertNotSame( Duplicates::key( '東京 2020' ), Duplicates::key( '大阪 2020' ) );
		$this->assertNotSame( Duplicates::key( 'ब्लॉग 2024' ), Duplicates::key( 'समाचार 2024' ) );
		$this->assertNotSame( '', Duplicates::key( 'ब्लॉग' ) );
		$this->assertSame( Duplicates::key( '東京 2020' ), Duplicates::key( '東京-2020' ) );
	}

	public function test_the_key_can_be_changed_by_a_filter(): void {
		Filters\expectApplied( 'axle_category_tag_trash_duplicate_key' )->once()->andReturn( 'custom' );

		$this->assertSame( 'custom', Duplicates::key( 'Anything' ) );
	}

	public function test_the_guard_is_off_until_it_is_switched_on(): void {
		$this->assertFalse( Duplicates::guard_enabled( 'post_tag' ) );

		$this->options[ Duplicates::GUARD_OPTION ] = '1';
		$this->assertTrue( Duplicates::guard_enabled( 'post_tag' ) );
	}

	public function test_the_guard_leaves_hierarchical_taxonomies_alone(): void {
		$this->options[ Duplicates::GUARD_OPTION ] = '1';

		$this->assertFalse( Duplicates::guard_enabled( 'category' ) );
	}

	public function test_a_near_duplicate_is_turned_away_with_the_existing_term(): void {
		$this->options[ Duplicates::GUARD_OPTION ] = '1';

		$result = $this->duplicates()->guard_term( 'word press', 'post_tag' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'term_exists', $result->get_error_code() );
		$this->assertSame( 10, $result->get_error_data() );
	}

	public function test_a_new_name_passes_the_guard(): void {
		$this->options[ Duplicates::GUARD_OPTION ] = '1';

		$this->assertSame( 'Plugins', $this->duplicates()->guard_term( 'Plugins', 'post_tag' ) );
	}

	public function test_an_exact_match_is_left_to_core(): void {
		$this->options[ Duplicates::GUARD_OPTION ] = '1';
		$this->exact                               = array( 'WordPress' );

		$this->assertSame( 'WordPress', $this->duplicates()->guard_term( 'WordPress', 'post_tag' ) );
	}

	public function test_the_guard_says_nothing_to_someone_who_cannot_add_terms(): void {
		$this->options[ Duplicates::GUARD_OPTION ] = '1';
		$this->may_add                             = false;

		$this->assertSame( 'word press', $this->duplicates()->guard_term( 'word press', 'post_tag' ) );
	}

	public function test_the_guard_can_be_forced_by_a_filter(): void {
		Filters\expectApplied( 'axle_category_tag_trash_duplicate_guard' )->once()->andReturn( true );

		$this->assertTrue( Duplicates::guard_enabled( 'post_tag' ) );
	}

	public function test_groups_hold_only_terms_that_share_a_key(): void {
		$groups = $this->duplicates()->groups( 'post_tag' );

		$this->assertCount( 1, $groups );
		$this->assertCount( 2, $groups[0] );
		$this->assertSame( 1, $this->duplicates()->count_groups( 'post_tag' ) );
	}

	public function test_same_name_under_different_parents_is_not_a_group(): void {
		Functions\when( 'get_terms' )->alias(
			static function ( $args ) {
				if ( 'id=>parent' === $args['fields'] ) {
					return array( 20 => 1, 21 => 2, 22 => 1 );
				}

				return array(
					20 => 'Reviews',
					21 => 'Reviews',
					22 => 'Review',
				);
			}
		);

		$groups = $this->duplicates()->groups( 'category' );

		$this->assertCount( 1, $groups );
		$this->assertSame( array( 20, 22 ), array_map( static fn( $member ) => $member['id'], $groups[0] ) );
	}

	public function test_the_scope_can_be_changed_by_a_filter(): void {
		Filters\expectApplied( 'axle_category_tag_trash_duplicate_scope' )->once()->andReturn( 'fr' );

		$this->assertSame( 'fr', Duplicates::scope( 5, 'post_tag', 0 ) );
	}

	public function test_a_flat_taxonomy_has_no_scope(): void {
		$this->assertSame( '', Duplicates::scope( 5, 'post_tag', 0 ) );
		$this->assertSame( 'p7', Duplicates::scope( 5, 'category', 7 ) );
	}

	public function test_the_guard_still_finds_a_near_duplicate_under_any_parent(): void {
		Functions\when( 'get_terms' )->alias(
			static function ( $args ) {
				return 'id=>parent' === $args['fields'] ? array( 20 => 4 ) : array( 20 => 'Reviews' );
			}
		);

		$this->assertSame( 20, $this->duplicates()->find_near( 'Re views', 'category' )->term_id );
	}

	public function test_a_lookup_of_a_new_name_is_marked_when_the_guard_is_on(): void {
		$this->options[ Duplicates::GUARD_OPTION ] = '1';

		$defaults = $this->duplicates()->mark_exists_query( array( 'number' => 1 ), 'word press', 'post_tag' );

		$this->assertSame( 'word press', $defaults['axle_category_tag_trash_near'] );
	}

	public function test_a_lookup_is_left_alone_when_the_guard_is_off_or_there_is_no_taxonomy(): void {
		$defaults = array( 'number' => 1 );

		$this->assertSame( $defaults, $this->duplicates()->mark_exists_query( $defaults, 'word press', 'post_tag' ) );

		$this->options[ Duplicates::GUARD_OPTION ] = '1';
		$this->assertSame( $defaults, $this->duplicates()->mark_exists_query( $defaults, 'word press', '' ) );
		$this->assertSame( $defaults, $this->duplicates()->mark_exists_query( $defaults, 12, 'post_tag' ) );
	}

	public function test_a_marked_lookup_is_answered_with_the_existing_term_so_the_tag_list_survives(): void {
		$this->options[ Duplicates::GUARD_OPTION ] = '1';
		$query                                     = (object) array(
			'query_vars' => array(
				'taxonomy'                    => array( 'post_tag' ),
				'fields'                      => 'all',
				'axle_category_tag_trash_near' => 'word press',
			),
		);

		$answer = $this->duplicates()->answer_exists_query( null, $query );

		$this->assertIsArray( $answer );
		$this->assertCount( 1, $answer );
		$this->assertSame( 10, $answer[0]->term_id );
	}

	public function test_an_unmarked_or_already_answered_lookup_is_not_touched(): void {
		$plain = (object) array( 'query_vars' => array( 'taxonomy' => 'post_tag', 'fields' => 'all' ) );

		$this->assertNull( $this->duplicates()->answer_exists_query( null, $plain ) );
		$this->assertSame( array( 'x' ), $this->duplicates()->answer_exists_query( array( 'x' ), $plain ) );
	}

	public function test_a_marked_lookup_of_a_new_name_runs_normally(): void {
		$this->options[ Duplicates::GUARD_OPTION ] = '1';
		$query                                     = (object) array(
			'query_vars' => array(
				'taxonomy'                    => 'post_tag',
				'fields'                      => 'all',
				'axle_category_tag_trash_near' => 'Plugins',
			),
		);

		$this->assertNull( $this->duplicates()->answer_exists_query( null, $query ) );
	}
}
