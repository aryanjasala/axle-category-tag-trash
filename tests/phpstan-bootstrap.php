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
