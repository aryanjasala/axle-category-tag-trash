<?php
/**
 * Keeps a term's Polylang language and translations through the trash.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Integrations;

use AryanX\Axle\CategoryTagTrash\Service;
use AryanX\Axle\CategoryTagTrash\Snapshot;

defined( 'ABSPATH' ) || exit;

/**
 * Polylang keeps a term's language and its translation group as relationships
 * of the term itself, and removes them as the term is deleted. This reads them
 * just before Polylang does, keeps them with the snapshot, and puts them back
 * through Polylang's own functions after a restore.
 */
final class Polylang implements Service {

	/**
	 * Key in Snapshot::$extra.
	 */
	public const KEY = 'polylang';

	/**
	 * Language and translations of terms being deleted in this request, by term ID.
	 *
	 * @var array<int, array{language: string, translations: array<string, int>}>
	 */
	private array $deleting = array();

	/**
	 * Hooks in when Polylang is active.
	 */
	public function register(): void {
		// Polylang removes the language on pre_delete_term at priority 10.
		add_action( 'pre_delete_term', array( $this, 'remember' ), 1, 2 );
		add_filter( 'axle_category_tag_trash_snapshot_extra', array( $this, 'add_to_snapshot' ), 10, 2 );
		add_action( 'axle_category_tag_trash_restored', array( $this, 'put_back' ), 10, 3 );
	}

	/**
	 * Whether Polylang's functions are there.
	 *
	 * @return bool
	 */
	private static function active(): bool {
		return function_exists( 'pll_get_term_language' ) && function_exists( 'pll_set_term_language' ) && function_exists( 'pll_get_term_translations' ) && function_exists( 'pll_save_term_translations' ) && function_exists( 'pll_is_translated_taxonomy' );
	}

	/**
	 * Reads the language and translations of a term about to be deleted.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy name.
	 */
	public function remember( $term_id, $taxonomy ): void {
		if ( ! self::active() || ! pll_is_translated_taxonomy( (string) $taxonomy ) ) {
			return;
		}

		$language = pll_get_term_language( (int) $term_id, 'slug' );
		if ( ! is_string( $language ) || '' === $language ) {
			return;
		}

		$this->deleting[ (int) $term_id ] = array(
			'language'     => $language,
			'translations' => array_map( 'intval', (array) pll_get_term_translations( (int) $term_id ) ),
		);
	}

	/**
	 * Adds what was read to the snapshot.
	 *
	 * @param mixed $extra Extra data of the snapshot.
	 * @param mixed $term  The term being deleted, a WP_Term.
	 * @return mixed
	 */
	public function add_to_snapshot( $extra, $term ) {
		if ( ! is_array( $extra ) || ! $term instanceof \WP_Term || ! isset( $this->deleting[ (int) $term->term_id ] ) ) {
			return $extra;
		}

		$extra[ self::KEY ] = $this->deleting[ (int) $term->term_id ];
		unset( $this->deleting[ (int) $term->term_id ] );

		return $extra;
	}

	/**
	 * Gives a restored term its language back and links it to its translations again.
	 *
	 * @param int    $term_id  Restored term ID.
	 * @param string $taxonomy Taxonomy name.
	 * @param mixed  $snapshot What was saved, a Snapshot.
	 */
	public function put_back( $term_id, $taxonomy, $snapshot ): void {
		$saved = $snapshot instanceof Snapshot ? ( $snapshot->extra[ self::KEY ] ?? null ) : null;
		if ( ! is_array( $saved ) || empty( $saved['language'] ) || ! self::active() || ! pll_is_translated_taxonomy( (string) $taxonomy ) ) {
			return;
		}

		$term_id  = (int) $term_id;
		$language = (string) $saved['language'];
		pll_set_term_language( $term_id, $language );

		// The translations that are still there, in their own language, plus any added since.
		$group = array();
		foreach ( (array) ( $saved['translations'] ?? array() ) as $slug => $other_id ) {
			$other_id = (int) $other_id;
			if ( $other_id === (int) $snapshot->term_id || $slug === $language || ! get_term( $other_id, (string) $taxonomy ) instanceof \WP_Term ) {
				continue;
			}
			if ( pll_get_term_language( $other_id, 'slug' ) === $slug ) {
				$group                  += array_map( 'intval', (array) pll_get_term_translations( $other_id ) );
				$group[ (string) $slug ] = $other_id;
			}
		}

		// Another term took this language in the group meanwhile: leave the group as it is.
		if ( ! $group || ( isset( $group[ $language ] ) && $group[ $language ] !== $term_id && get_term( $group[ $language ], (string) $taxonomy ) instanceof \WP_Term ) ) {
			return;
		}

		$group[ $language ] = $term_id;
		pll_save_term_translations( $group );
	}
}
