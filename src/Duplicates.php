<?php
/**
 * Near-duplicate terms: finding them, merging them, and stopping new ones.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash;

defined( 'ABSPATH' ) || exit;

/**
 * Groups terms whose names only differ in case, accents, spacing, punctuation or a plural "s".
 *
 * A normalized key per term is kept in one cached index per taxonomy, so a
 * check on a new term does not scan the table. The guard turns "WordPress"
 * into the existing "WordPress": over REST the editor reuses the answer, on
 * the term screen the person sees the existing name.
 */
final class Duplicates implements Service {

	/**
	 * Taxonomies whose list this request dropped, true when more changes followed.
	 *
	 * @var array<string, bool>
	 */
	private array $forgotten = array();

	/**
	 * Option that turns the guard on. Stored as 1 or 0, not autoloaded.
	 */
	public const GUARD_OPTION = 'axle_category_tag_trash_duplicate_guard';

	/**
	 * Transient prefix of the key index of a taxonomy.
	 */
	private const INDEX_PREFIX = 'axle_category_tag_trash_dupe_index_';

	/**
	 * Between a key and the scope that keeps its terms apart in the index.
	 */
	private const SCOPE_SEPARATOR = "\x1f";

	/**
	 * Query var that marks a term_exists() lookup the guard may answer.
	 */
	private const EXISTS_VAR = 'axle_category_tag_trash_near';

	/**
	 * Merging terms.
	 *
	 * @var Merger
	 */
	private Merger $merger;

	/**
	 * Whether find_near() is running, so its own term_exists() call is not answered again.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Sets up the finder.
	 *
	 * @param Merger $merger Merging terms.
	 */
	public function __construct( Merger $merger ) {
		$this->merger = $merger;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'pre_insert_term', array( $this, 'guard_term' ), 20, 2 );
		add_filter( 'rest_pre_dispatch', array( $this, 'guard_rest' ), 10, 3 );
		add_filter( 'term_exists_default_query_args', array( $this, 'mark_exists_query' ), 10, 3 );
		add_filter( 'terms_pre_query', array( $this, 'answer_exists_query' ), 10, 2 );
		add_action( 'created_term', array( $this, 'forget_index' ), 10, 3 );
		add_action( 'edited_term', array( $this, 'forget_index' ), 10, 3 );
		add_action( 'delete_term', array( $this, 'forget_index' ), 10, 3 );
		add_action( 'shutdown', array( $this, 'forget_again' ) );
	}

	/**
	 * Turns a name into the key near-duplicates share.
	 *
	 * @param string $name Term name.
	 * @return string
	 */
	public static function key( string $name ): string {
		$text = remove_accents( html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) );
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		// Keep letters, digits and combining marks of any script, plus "+" and "#" so "C++" and "C#" stay apart.
		$key = preg_replace( '/[^\p{L}\p{M}\p{N}+#]+/u', '', $text );
		$key = is_string( $key ) ? $key : '';

		// One plural "s" on a longer word: "tutorials" and "tutorial". Not "class", "bonus", "analysis", "news" or "lens".
		$min    = self::plural_min_length();
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $key, 'UTF-8' ) : strlen( $key );
		if ( $length > $min && 's' === substr( $key, -1 ) && ! in_array( substr( $key, -2 ), array( 'ss', 'us', 'is' ), true ) ) {
			$key = substr( $key, 0, -1 );
		}

		/**
		 * Filters the key near-duplicate terms share.
		 *
		 * Two terms in one taxonomy with the same key are reported as duplicates.
		 *
		 * @param string $key  Normalized key.
		 * @param string $name The term name.
		 */
		return (string) apply_filters( 'axle_category_tag_trash_duplicate_key', $key, $name );
	}

	/**
	 * The language of a term, from Polylang or WPML, or an empty string.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy name.
	 * @param int    $tt_id    Term taxonomy ID, when already known.
	 * @return string
	 */
	private static function language( int $term_id, string $taxonomy, int $tt_id = 0 ): string {
		if ( self::polylang_translates( $taxonomy ) && function_exists( 'pll_get_term_language' ) ) {
			$language = pll_get_term_language( $term_id, 'slug' );

			return is_string( $language ) ? $language : '';
		}

		if ( ! self::wpml_translates( $taxonomy ) ) {
			return '';
		}

		if ( ! $tt_id ) {
			$term  = get_term( $term_id, $taxonomy );
			$tt_id = $term instanceof \WP_Term ? (int) $term->term_taxonomy_id : 0;
		}

		// https://wpml.org/wpml-hook/wpml_element_language_code/ (for terms, element_id is the term_taxonomy_id).
		if ( ! $tt_id ) {
			return '';
		}

		$args     = array(
			'element_id'   => $tt_id,
			'element_type' => $taxonomy,
		);
		$language = apply_filters( 'wpml_element_language_code', null, $args ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.

		return is_string( $language ) ? $language : '';
	}

	/**
	 * Whether Polylang translates a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	private static function polylang_translates( string $taxonomy ): bool {
		return function_exists( 'pll_is_translated_taxonomy' ) && pll_is_translated_taxonomy( $taxonomy );
	}

	/**
	 * Whether WPML translates a taxonomy. Without WPML nothing answers the hook.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	private static function wpml_translates( string $taxonomy ): bool {
		// https://wpml.org/wpml-hook/wpml_is_translated_taxonomy/.
		return (bool) apply_filters( 'wpml_is_translated_taxonomy', null, $taxonomy ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's public hook.
	}

	/**
	 * Whether Polylang or WPML translates a taxonomy, so its terms in other languages are not duplicates.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	public static function translated( string $taxonomy ): bool {
		return self::polylang_translates( $taxonomy ) || self::wpml_translates( $taxonomy );
	}

	/**
	 * What keeps two terms with the same name apart: their parent and their language.
	 *
	 * Same name under two parents, or in two languages, is two terms on purpose.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy name.
	 * @param int    $parent_id Parent term ID, 0 for a flat taxonomy.
	 * @param int    $tt_id     Term taxonomy ID, when already known.
	 * @return string Empty when nothing keeps them apart.
	 */
	public static function scope( int $term_id, string $taxonomy, int $parent_id, int $tt_id = 0 ): string {
		$scope = array();
		if ( $parent_id > 0 ) {
			$scope[] = 'p' . $parent_id;
		}

		$language = self::language( $term_id, $taxonomy, $tt_id );
		if ( '' !== $language ) {
			$scope[] = 'l' . $language;
		}

		/**
		 * Filters what keeps same-named terms apart when looking for duplicates.
		 *
		 * Terms with the same key and the same scope are one group. Default: the parent and, with
		 * Polylang or WPML, the language. Return another string for another translation plugin.
		 *
		 * @param string $scope    Parent and language, joined.
		 * @param int    $term_id  Term ID.
		 * @param string $taxonomy Taxonomy name.
		 */
		return (string) apply_filters( 'axle_category_tag_trash_duplicate_scope', implode( '|', $scope ), $term_id, $taxonomy );
	}

	/**
	 * Length a name must pass before one trailing "s" is ignored.
	 *
	 * @return int
	 */
	public static function plural_min_length(): int {
		/**
		 * Filters how long a name must be before a trailing "s" counts as a plural.
		 *
		 * Shorter names keep their "s", so "News" and "New" are not one group. Default 4.
		 *
		 * @param int $length Number of characters the name must be longer than.
		 */
		return max( 1, (int) apply_filters( 'axle_category_tag_trash_duplicate_plural_min', 4 ) );
	}

	/**
	 * Most terms read when looking for duplicates in one taxonomy.
	 *
	 * @return int
	 */
	public static function scan_limit(): int {
		/**
		 * Filters how many terms of one taxonomy are checked for duplicates.
		 *
		 * @param int $limit Default 50000.
		 */
		return max( 100, (int) apply_filters( 'axle_category_tag_trash_duplicate_scan_limit', 50000 ) );
	}

	/**
	 * Terms of a taxonomy by normalized key.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return array<string, int[]> Term IDs per key.
	 */
	public function index( string $taxonomy ): array {
		$cached = get_transient( self::INDEX_PREFIX . $taxonomy );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$index = array();
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => self::scan_limit(),
				'orderby'    => 'term_id',
				'fields'     => 'id=>name',
			)
		);

		$parents = array();
		$object  = get_taxonomy( $taxonomy );
		if ( $object && ! empty( $object->hierarchical ) ) {
			$found   = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'number'     => self::scan_limit(),
					'orderby'    => 'term_id',
					'fields'     => 'id=>parent',
				)
			);
			$parents = is_array( $found ) ? $found : array();
		}

		// WPML knows a term's language by its term_taxonomy_id: read them all at once.
		$tt_ids = array();
		if ( self::wpml_translates( $taxonomy ) ) {
			$found = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'number'     => self::scan_limit(),
					'orderby'    => 'term_id',
				)
			);
			foreach ( is_array( $found ) ? $found : array() as $term ) {
				$tt_ids[ (int) $term->term_id ] = (int) $term->term_taxonomy_id;
			}
		}

		foreach ( is_array( $terms ) ? $terms : array() as $term_id => $name ) {
			$key = self::key( (string) $name );
			if ( '' === $key ) {
				continue;
			}

			$scope = self::scope( (int) $term_id, $taxonomy, (int) ( $parents[ $term_id ] ?? 0 ), $tt_ids[ (int) $term_id ] ?? 0 );
			$index[ '' === $scope ? $key : $key . self::SCOPE_SEPARATOR . $scope ][] = (int) $term_id;
		}

		set_transient( self::INDEX_PREFIX . $taxonomy, $index, HOUR_IN_SECONDS );
		unset( $this->forgotten[ $taxonomy ] );

		return $index;
	}

	/**
	 * Drops the cached index of a taxonomy after a term changed.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy name.
	 */
	public function forget_index( $term_id, $tt_id, $taxonomy ): void {
		// Once is enough until this request builds the list again: a bulk delete calls this for every term.
		// On a network the next change can be on another site, which has its own list.
		if ( isset( $this->forgotten[ $taxonomy ] ) && ! is_multisite() ) {
			$this->forgotten[ $taxonomy ] = true;
			return;
		}
		$this->forgotten[ $taxonomy ] = false;
		delete_transient( self::INDEX_PREFIX . $taxonomy );
	}

	/**
	 * Drops lists another request may have built while this one was still changing terms.
	 */
	public function forget_again(): void {
		foreach ( array_keys( array_filter( $this->forgotten ) ) as $taxonomy ) {
			delete_transient( self::INDEX_PREFIX . $taxonomy );
		}
		$this->forgotten = array();
	}

	/**
	 * Groups of near-duplicate terms, the most used one first in each group.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param int    $limit    Most groups returned.
	 * @return array<int, array<int, array{id: int, name: string, slug: string, count: int}>>
	 */
	public function groups( string $taxonomy, int $limit = 50 ): array {
		$groups = array();

		foreach ( $this->index( $taxonomy ) as $ids ) {
			if ( count( $ids ) < 2 ) {
				continue;
			}

			$members = array();
			foreach ( $ids as $term_id ) {
				$term = get_term( $term_id, $taxonomy );
				if ( $term instanceof \WP_Term ) {
					$members[] = array(
						'id'    => (int) $term->term_id,
						'name'  => $term->name,
						'slug'  => $term->slug,
						'count' => (int) $term->count,
					);
				}
			}

			if ( count( $members ) > 1 ) {
				usort(
					$members,
					static function ( array $a, array $b ): int {
						return array( $b['count'], $a['id'] ) <=> array( $a['count'], $b['id'] );
					}
				);
				$groups[] = $members;
			}

			if ( count( $groups ) >= $limit ) {
				break;
			}
		}

		/**
		 * Filters the near-duplicate groups found in a taxonomy.
		 *
		 * @param array  $groups   Groups of terms, each term with id, name, slug and count.
		 * @param string $taxonomy Taxonomy name.
		 */
		return (array) apply_filters( 'axle_category_tag_trash_duplicate_groups', $groups, $taxonomy );
	}

	/**
	 * How many groups a taxonomy has, without loading the terms.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return int
	 */
	public function count_groups( string $taxonomy ): int {
		$count = 0;
		foreach ( $this->index( $taxonomy ) as $ids ) {
			$count += count( $ids ) > 1 ? 1 : 0;
		}

		return $count;
	}

	/**
	 * Merges every other term of a group into one, each with its own trash item.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param int    $target   Term that stays.
	 * @param int[]  $sources  Terms merged away.
	 * @param bool   $now      Move every object in this request.
	 * @return array{items: int[], notes: string[], errors: string[], running: int}
	 */
	public function merge_group( string $taxonomy, int $target, array $sources, bool $now = false ): array {
		$result = array(
			'items'   => array(),
			'notes'   => array(),
			'errors'  => array(),
			'running' => 0,
		);

		if ( ! $now ) {
			$this->merger->share_request_budget();
		}

		foreach ( array_unique( array_map( 'intval', $sources ) ) as $source_id ) {
			if ( $source_id === $target ) {
				continue;
			}

			$merged = $this->merger->merge( $source_id, $target, $taxonomy, array( 'finish_now' => $now ) );
			if ( is_wp_error( $merged ) ) {
				$result['errors'][] = $merged->get_error_message();
				continue;
			}

			$result['notes'] = array_merge( $result['notes'], $merged['notes'] );
			if ( $merged['done'] && $merged['item_id'] ) {
				$result['items'][] = (int) $merged['item_id'];
			} elseif ( ! $merged['done'] ) {
				++$result['running'];
			}
		}

		/**
		 * Fires after a group of near-duplicates was merged.
		 *
		 * @param string $taxonomy Taxonomy name.
		 * @param int    $target   Term that stayed.
		 * @param int[]  $items    Trash item IDs of the merged-away terms. Restore them to undo.
		 */
		do_action( 'axle_category_tag_trash_duplicates_merged', $taxonomy, $target, $result['items'] );

		return $result;
	}

	/**
	 * Whether new near-duplicates are turned away.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	public static function guard_enabled( string $taxonomy ): bool {
		$object = get_taxonomy( $taxonomy );
		$on     = '1' === (string) get_option( self::GUARD_OPTION, '0' ) && $object && empty( $object->hierarchical ) && ! self::translated( $taxonomy );

		/**
		 * Filters whether a new term that nearly repeats an existing one is turned away.
		 *
		 * Off until switched on under Tools > Category & Tag Trash > Duplicates. Hierarchical
		 * taxonomies and taxonomies Polylang or WPML translates are left alone by default, because the same name can sit under two parents or in two languages.
		 *
		 * @param bool   $on       Whether the guard applies.
		 * @param string $taxonomy Taxonomy name.
		 */
		return (bool) apply_filters( 'axle_category_tag_trash_duplicate_guard', $on, $taxonomy );
	}

	/**
	 * The existing term a new name nearly repeats.
	 *
	 * @param string $name     New term name.
	 * @param string $taxonomy Taxonomy name.
	 * @return \WP_Term|null Null when the name is new, or exactly equal to a term (core handles that).
	 */
	public function find_near( string $name, string $taxonomy ): ?\WP_Term {
		$key = self::key( $name );
		if ( '' === $key ) {
			return null;
		}

		$this->busy = true;
		$exact      = term_exists( $name, $taxonomy );
		$this->busy = false;
		if ( $exact ) {
			return null;
		}

		$ids = array();
		foreach ( $this->index( $taxonomy ) as $indexed => $members ) {
			if ( $indexed === $key || 0 === strpos( (string) $indexed, $key . self::SCOPE_SEPARATOR ) ) {
				$ids = array_merge( $ids, $members );
			}
		}
		foreach ( $ids as $term_id ) {
			$term = get_term( (int) $term_id, $taxonomy );
			if ( $term instanceof \WP_Term ) {
				return $term;
			}
		}

		return null;
	}

	/**
	 * Whether the current user may add terms to a taxonomy, so a hint about the existing one is theirs to see.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	private function may_add( string $taxonomy ): bool {
		$object = get_taxonomy( $taxonomy );

		return $object && ! empty( $object->cap->edit_terms ) && current_user_can( $object->cap->edit_terms );
	}

	/**
	 * Turns away a new term that nearly repeats an existing one, on the term screen and in code.
	 *
	 * Over REST guard_rest() answers first, so the editor can reuse the existing term. Saving a post
	 * with tags by name never gets here: answer_exists_query() hands back the existing term first.
	 *
	 * @param mixed  $term     Term name, or an error from an earlier filter.
	 * @param string $taxonomy Taxonomy name.
	 * @return mixed
	 */
	public function guard_term( $term, $taxonomy ) {
		if ( ! is_string( $term ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! self::guard_enabled( (string) $taxonomy ) || ! $this->may_add( (string) $taxonomy ) ) {
			return $term;
		}

		$near = $this->find_near( $term, (string) $taxonomy );
		if ( ! $near ) {
			return $term;
		}

		return new \WP_Error(
			'term_exists',
			sprintf(
				/* translators: %s: name of the existing term. */
				__( 'A term that looks the same already exists: "%s". Use that one.', 'axle-category-tag-trash' ),
				$near->name
			),
			(int) $near->term_id
		);
	}

	/**
	 * Marks the term_exists() lookup of a new name, so a near-duplicate can be answered as the existing term.
	 *
	 * Core asks term_exists() before it creates a term in wp_set_object_terms(), and stops on the first
	 * error from wp_insert_term(). Answering there keeps the rest of the tag list intact.
	 *
	 * @param mixed $defaults Query arguments of the lookup.
	 * @param mixed $term     Term ID, slug or name being looked up.
	 * @param mixed $taxonomy Taxonomy name, or an empty string.
	 * @return mixed
	 */
	public function mark_exists_query( $defaults, $term = '', $taxonomy = '' ) {
		if ( $this->busy || ! is_array( $defaults ) || ! is_string( $term ) || ! is_string( $taxonomy ) || '' === $taxonomy || '' === trim( $term ) ) {
			return $defaults;
		}

		if ( ! self::guard_enabled( $taxonomy ) || ! $this->may_add( $taxonomy ) ) {
			return $defaults;
		}

		$defaults[ self::EXISTS_VAR ] = $term;

		return $defaults;
	}

	/**
	 * Answers a marked lookup with the existing term a new name nearly repeats.
	 *
	 * @param mixed $terms Terms so far, null to run the query.
	 * @param mixed $query The WP_Term_Query.
	 * @return mixed
	 */
	public function answer_exists_query( $terms, $query ) {
		if ( null !== $terms || $this->busy || ! is_object( $query ) || empty( $query->query_vars[ self::EXISTS_VAR ] ) ) {
			return $terms;
		}

		$vars     = $query->query_vars;
		$taxonomy = $vars['taxonomy'] ?? '';
		$taxonomy = is_array( $taxonomy ) ? (string) reset( $taxonomy ) : (string) $taxonomy;
		if ( '' === $taxonomy || 'all' !== ( $vars['fields'] ?? '' ) || ! is_string( $vars[ self::EXISTS_VAR ] ) ) {
			return $terms;
		}

		$near = $this->find_near( wp_unslash( $vars[ self::EXISTS_VAR ] ), $taxonomy );

		return $near ? array( $near ) : $terms;
	}

	/**
	 * Answers a REST request that would create a near-duplicate, the way core answers an exact one.
	 *
	 * The block editor's tag field reads the `term_exists` code and uses the existing term.
	 *
	 * @param mixed            $result  Response so far.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public function guard_rest( $result, $server, $request ) {
		if ( null !== $result || 'POST' !== $request->get_method() ) {
			return $result;
		}

		$taxonomy = $this->taxonomy_of_route( $request->get_route() );
		$name     = $request->get_param( 'name' );
		if ( '' === $taxonomy || ! is_string( $name ) || ! self::guard_enabled( $taxonomy ) || ! $this->may_add( $taxonomy ) ) {
			return $result;
		}

		$near = $this->find_near( wp_unslash( $name ), $taxonomy );
		if ( ! $near ) {
			return $result;
		}

		return new \WP_Error(
			'term_exists',
			__( 'A term that looks the same already exists.', 'axle-category-tag-trash' ),
			array(
				'status'  => 400,
				'term_id' => (int) $near->term_id,
			)
		);
	}

	/**
	 * The taxonomy a REST route creates terms for.
	 *
	 * @param string $route Route, such as /wp/v2/tags.
	 * @return string Taxonomy name, or an empty string.
	 */
	private function taxonomy_of_route( string $route ): string {
		if ( ! preg_match( '#^/wp/v2/([A-Za-z0-9_-]+)/?$#', $route, $match ) ) {
			return '';
		}

		foreach ( get_taxonomies( array( 'show_in_rest' => true ), 'objects' ) as $name => $object ) {
			$base = ! empty( $object->rest_base ) ? $object->rest_base : $name;
			if ( $base === $match[1] ) {
				return (string) $name;
			}
		}

		return '';
	}
}
