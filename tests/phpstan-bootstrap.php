<?php
/**
 * What PHPStan needs to know about besides WordPress: the Polylang functions
 * the Polylang integration calls, each only after function_exists().
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

// phpcs:disable

if ( ! function_exists( 'pll_get_term_language' ) ) {
	/**
	 * @param int    $term_id Term ID.
	 * @param string $field   Field.
	 * @return string|false
	 */
	function pll_get_term_language( $term_id, $field = 'slug' ) {
		return false;
	}

	/**
	 * @param int    $id   Term ID.
	 * @param string $lang Language slug.
	 * @return bool
	 */
	function pll_set_term_language( $id, $lang ) {
		return true;
	}

	/**
	 * @param int $term_id Term ID.
	 * @return array<string, int>
	 */
	function pll_get_term_translations( $term_id ) {
		return array();
	}

	/**
	 * @param array<string, int> $arr Term IDs by language slug.
	 * @return array<string, int>
	 */
	function pll_save_term_translations( $arr ) {
		return $arr;
	}

	/**
	 * @param string $tax Taxonomy name.
	 * @return bool
	 */
	function pll_is_translated_taxonomy( $tax ) {
		return false;
	}
}

// The WooCommerce functions the attribute integration calls, only when WooCommerce is on.
if ( ! function_exists( 'wc_create_attribute' ) ) {
	/**
	 * @param array<string, mixed> $args Attribute.
	 * @return int|WP_Error
	 */
	function wc_create_attribute( $args ) {
		return 0;
	}

	/**
	 * @param int $id Attribute ID.
	 * @return bool
	 */
	function wc_delete_attribute( $id ) {
		return true;
	}

	/**
	 * @param string $name Slug.
	 * @return int
	 */
	function wc_attribute_taxonomy_id_by_name( $name ) {
		return 0;
	}

	/**
	 * @param int $post_id Product ID.
	 * @return void
	 */
	function wc_delete_product_transients( $post_id = 0 ) {}

	/**
	 * @return object
	 */
	function wc_get_container() {
		return new stdClass();
	}

	/**
	 * @param int                  $timestamp When.
	 * @param string               $hook      Hook.
	 * @param array<int, mixed>    $args      Arguments.
	 * @return int
	 */
	function as_schedule_single_action( $timestamp, $hook, $args = array() ) {
		return 0;
	}

	/**
	 * @param string            $hook Hook.
	 * @param array<int, mixed> $args Arguments.
	 * @return bool
	 */
	function as_has_scheduled_action( $hook, $args = null ) {
		return false;
	}
}
