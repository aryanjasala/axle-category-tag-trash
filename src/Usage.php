<?php
/**
 * Finds what on the site still points at a term.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash;

defined( 'ABSPATH' ) || exit;

/**
 * Looks for the places that stop working, quietly, when a term is deleted:
 * Query Loops and Latest Posts blocks that filter by its ID, navigation
 * links and menu links to it, and links to its address, in templates,
 * template parts, patterns, navigation menus, posts, pages and widgets.
 *
 * Every search is bounded: templates and the like are few, posts are read
 * from the most recently changed ones only, and only those whose content
 * holds one of the blocks or the term's address.
 */
final class Usage {

	public const QUERY        = 'query';
	public const QUERY_EXCEPT = 'query_exclude';
	public const LATEST_POSTS = 'latest_posts';
	public const NAVIGATION   = 'navigation_link';
	public const MENU         = 'menu_link';
	public const ADDRESS      = 'address_link';

	/**
	 * Post types that hold the site's own design, read before ordinary content.
	 */
	private const SITE_TYPES = array( 'wp_template', 'wp_template_part', 'wp_block', 'wp_navigation' );

	/**
	 * Post types the content pass leaves out: they hold nothing a visitor sees,
	 * or the site pass reads them.
	 */
	private const SKIP_TYPES = array( 'revision', 'nav_menu_item', 'attachment', Trash::POST_TYPE, Checkpoints::POST_TYPE, 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles', 'wp_font_family', 'wp_font_face', 'wp_template', 'wp_template_part', 'wp_block', 'wp_navigation' );

	/**
	 * Block comments that can point at a term, as they start in post content.
	 */
	private const MARKERS = array( '<!-- wp:query ', '<!-- wp:latest-posts ', '<!-- wp:navigation-link ', '<!-- wp:navigation-submenu ' );

	/**
	 * Places that use each term.
	 *
	 * @param \WP_Term[] $terms Terms of one taxonomy, about to be deleted.
	 * @return array{terms: array<int, array<int, array{kind: string, place: string, url: string, effect: string}>>, checked: int, limited: bool}
	 *         Places by term ID (terms used nowhere are left out), how many posts were read, and whether there were more than that.
	 */
	public function find( array $terms ): array {
		/**
		 * Filters how many terms of a bulk delete are checked for places that use them.
		 *
		 * @param int $terms Default 100.
		 */
		$terms = array_slice( array_values( $terms ), 0, max( 1, (int) apply_filters( 'axle_category_tag_trash_usage_terms_checked', 100 ) ) );
		$found = array();
		$paths = array();
		foreach ( $terms as $term ) {
			$found[ (int) $term->term_id ] = array();
			$paths[ (int) $term->term_id ] = self::address( $term );
		}

		if ( ! $terms ) {
			return array(
				'terms'   => array(),
				'checked' => 0,
				'limited' => false,
			);
		}

		/**
		 * Filters how many templates, template parts, patterns and navigation menus are read.
		 *
		 * @param int $limit Default 500, the most recently changed first.
		 */
		$site = $this->candidates( true, max( 1, (int) apply_filters( 'axle_category_tag_trash_usage_templates_checked', 500 ) ), array_filter( $paths ) );

		/**
		 * Filters how many posts, pages and other content are read, the most recently changed first.
		 *
		 * @param int $limit Default 2000.
		 */
		$limit   = max( 1, (int) apply_filters( 'axle_category_tag_trash_usage_posts_checked', 2000 ) );
		$content = $this->candidates( false, $limit, array_filter( $paths ) );

		foreach ( array_merge( $site, $content ) as $row ) {
			$blocks = parse_blocks( (string) $row->post_content );
			foreach ( $terms as $term ) {
				$kinds = $this->kinds_in( $blocks, (string) $row->post_content, $term, $paths[ (int) $term->term_id ] );
				foreach ( $kinds as $kind ) {
					$found[ (int) $term->term_id ][ $kind . ':post:' . $row->ID ] = $this->item( $kind, self::post_place( $row ), self::post_url( (int) $row->ID ) );
				}
			}
		}

		$this->menus( $terms, $paths, $found );
		$this->widgets( $terms, $paths, $found );

		$result = array();
		foreach ( $terms as $term ) {
			/**
			 * Filters the places shown as still using a term before it is deleted.
			 *
			 * @param array    $items Places: `kind`, `place` (what and where, as text), `url` (where to edit it, or empty) and `effect` (what happens after the delete).
			 * @param \WP_Term $term  The term.
			 */
			$items = (array) apply_filters( 'axle_category_tag_trash_usage', array_values( $found[ (int) $term->term_id ] ), $term );
			$clean = array();
			foreach ( $items as $item ) {
				if ( is_array( $item ) && '' !== (string) ( $item['place'] ?? '' ) ) {
					$clean[] = array(
						'kind'   => (string) ( $item['kind'] ?? '' ),
						'place'  => (string) $item['place'],
						'url'    => (string) ( $item['url'] ?? '' ),
						'effect' => (string) ( $item['effect'] ?? '' ),
					);
				}
			}
			if ( $clean ) {
				$result[ (int) $term->term_id ] = $clean;
			}
		}

		$total = $this->content_total( $limit + 1 );

		return array(
			'terms'   => $result,
			'checked' => min( $total, $limit ),
			'limited' => $total > $limit,
		);
	}

	/**
	 * The templates, patterns, navigation menus and content that may hold blocks or links that point at the terms.
	 *
	 * The same bounded set find() reads: the newest posts and the site's templates that mention a block or an address.
	 *
	 * @param \WP_Term[] $terms Terms of one taxonomy.
	 * @return object[] Rows with ID, post_type, post_title and post_content.
	 */
	public function content_rows( array $terms ): array {
		$paths = array();
		foreach ( $terms as $term ) {
			$paths[] = self::address( $term );
		}
		$paths = array_filter( $paths );

		/** This filter is documented in src/Usage.php */
		$site = $this->candidates( true, max( 1, (int) apply_filters( 'axle_category_tag_trash_usage_templates_checked', 500 ) ), $paths );
		/** This filter is documented in src/Usage.php */
		$content = $this->candidates( false, max( 1, (int) apply_filters( 'axle_category_tag_trash_usage_posts_checked', 2000 ) ), $paths );

		return array_merge( $site, $content );
	}

	/**
	 * Places that use each term, for a list longer than one check covers.
	 *
	 * Runs find() on slices of the size the usage_terms_checked filter allows, so no selected term goes unchecked.
	 *
	 * @param \WP_Term[] $terms Terms of one taxonomy, about to be deleted.
	 * @return array{terms: array<int, array<int, array{kind: string, place: string, url: string, effect: string}>>, checked: int, limited: bool}
	 */
	public function find_all( array $terms ): array {
		/** This filter is documented in src/Usage.php */
		$size   = max( 1, (int) apply_filters( 'axle_category_tag_trash_usage_terms_checked', 100 ) );
		$result = array(
			'terms'   => array(),
			'checked' => 0,
			'limited' => false,
		);
		foreach ( array_chunk( array_values( $terms ), $size ) as $slice ) {
			$part              = $this->find( $slice );
			$result['terms']   = $result['terms'] + $part['terms'];
			$result['checked'] = max( $result['checked'], $part['checked'] );
			$result['limited'] = $result['limited'] || $part['limited'];
		}

		return $result;
	}

	/**
	 * IDs of the terms of one taxonomy that blocks on the site filter by or link to.
	 *
	 * One pass over the same bounded set of templates, patterns, navigation menus and
	 * content that find() reads, for callers that have many candidate terms, such as the clean-up.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return array<int, true> Keyed by term ID.
	 */
	public function referenced_ids( string $taxonomy ): array {
		/** This filter is documented in src/Usage.php */
		$site = $this->candidates( true, max( 1, (int) apply_filters( 'axle_category_tag_trash_usage_templates_checked', 500 ) ), array() );
		/** This filter is documented in src/Usage.php */
		$content = $this->candidates( false, max( 1, (int) apply_filters( 'axle_category_tag_trash_usage_posts_checked', 2000 ) ), array() );

		$ids = array();
		foreach ( array_merge( $site, $content ) as $row ) {
			self::collect( parse_blocks( (string) $row->post_content ), $taxonomy, $ids );
		}

		return $ids;
	}

	/**
	 * Collects the term IDs of one taxonomy that blocks show posts from or link to.
	 *
	 * @param array[]          $blocks   Parsed blocks.
	 * @param string           $taxonomy Taxonomy name.
	 * @param array<int, true> $ids      Term IDs as keys, filled in place.
	 */
	public static function collect( array $blocks, string $taxonomy, array &$ids ): void {
		foreach ( $blocks as $block ) {
			$name  = (string) ( $block['blockName'] ?? '' );
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

			if ( 'core/query' === $name ) {
				$query   = is_array( $attrs['query'] ?? null ) ? $attrs['query'] : array();
				$tax     = is_array( $query['taxQuery'] ?? null ) ? $query['taxQuery'] : array();
				$include = $tax && ! array_diff( array_keys( $tax ), array( 'include', 'exclude' ) ) ? (array) ( $tax['include'] ?? array() ) : $tax;
				$used    = (array) ( $include[ $taxonomy ] ?? array() );
				if ( 'category' === $taxonomy ) {
					$used = array_merge( $used, (array) ( $query['categoryIds'] ?? array() ) );
				} elseif ( 'post_tag' === $taxonomy ) {
					$used = array_merge( $used, (array) ( $query['tagIds'] ?? array() ) );
				}
				foreach ( $used as $id ) {
					$ids[ (int) $id ] = true;
				}
			} elseif ( 'core/latest-posts' === $name && 'category' === $taxonomy ) {
				foreach ( (array) ( $attrs['categories'] ?? array() ) as $category ) {
					$ids[ (int) ( is_array( $category ) ? ( $category['id'] ?? 0 ) : $category ) ] = true;
				}
			} elseif ( in_array( $name, array( 'core/navigation-link', 'core/navigation-submenu' ), true ) && 'taxonomy' === ( $attrs['kind'] ?? '' ) ) {
				$types = 'post_tag' === $taxonomy ? array( 'tag', 'post_tag' ) : array( $taxonomy );
				if ( in_array( (string) ( $attrs['type'] ?? '' ), $types, true ) ) {
					$ids[ (int) ( $attrs['id'] ?? 0 ) ] = true;
				}
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				self::collect( $block['innerBlocks'], $taxonomy, $ids );
			}
		}
		unset( $ids[0] );
	}

	/**
	 * Path of a term's archive address, as links on the site would hold it.
	 *
	 * @param \WP_Term $term The term.
	 * @return string Empty without pretty permalinks, or when the term has no archive.
	 */
	public static function address( \WP_Term $term ): string {
		if ( ! get_option( 'permalink_structure' ) ) {
			return '';
		}

		$link = get_term_link( $term );
		if ( ! is_string( $link ) || false !== strpos( $link, '?' ) ) {
			return '';
		}

		$path = (string) wp_parse_url( $link, PHP_URL_PATH );

		return strlen( trim( $path, '/' ) ) > 0 ? $path : '';
	}

	/**
	 * What happens to each kind of place once the term is deleted.
	 *
	 * @return array<string, string>
	 */
	public static function effects(): array {
		$effects = array(
			self::QUERY        => __( 'A Query Loop shows posts from this term. After the delete it no longer finds them.', 'axle-category-tag-trash' ),
			self::QUERY_EXCEPT => __( 'A Query Loop hides posts from this term. After the delete it shows them.', 'axle-category-tag-trash' ),
			self::LATEST_POSTS => __( 'A Latest Posts block shows posts from this term. After the delete it no longer finds them.', 'axle-category-tag-trash' ),
			self::NAVIGATION   => __( 'A navigation link points to this term. After the delete it leads to a page that is not found, unless its address redirects.', 'axle-category-tag-trash' ),
			self::MENU         => __( 'A menu link points to this term. WordPress removes the link with the term, and Undo puts it back.', 'axle-category-tag-trash' ),
			self::ADDRESS      => __( 'Links to the address of this term. After the delete they lead to a page that is not found, unless its address redirects.', 'axle-category-tag-trash' ),
		);

		/**
		 * Filters what the delete check says happens to each kind of place.
		 *
		 * @param array<string, string> $effects Text by kind: query, query_exclude, latest_posts, navigation_link, menu_link and address_link.
		 */
		return (array) apply_filters( 'axle_category_tag_trash_usage_effects', $effects );
	}

	/**
	 * One place.
	 *
	 * @param string $kind  One of the kind constants.
	 * @param string $place What and where, as text.
	 * @param string $url   Where to edit it, or empty.
	 * @return array{kind: string, place: string, url: string, effect: string}
	 */
	private function item( string $kind, string $place, string $url ): array {
		return array(
			'kind'   => $kind,
			'place'  => $place,
			'url'    => $url,
			'effect' => (string) ( self::effects()[ $kind ] ?? '' ),
		);
	}

	/**
	 * Recently changed posts whose content holds one of the blocks or addresses.
	 *
	 * @param bool     $site  Templates, template parts, patterns and navigation menus, or everything else.
	 * @param int      $limit Most posts read.
	 * @param string[] $paths Term addresses to look for.
	 * @return object[] Rows with ID, post_type, post_title and post_content.
	 */
	private function candidates( bool $site, int $limit, array $paths ): array {
		global $wpdb;

		$types  = $site ? self::SITE_TYPES : self::SKIP_TYPES;
		$needle = array_merge( self::MARKERS, array_values( array_unique( $paths ) ) );
		$likes  = array();
		foreach ( $needle as $text ) {
			$likes[] = '%' . $wpdb->esc_like( $text ) . '%';
		}

		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$match = implode( ' OR ', array_fill( 0, count( $likes ), 'recent.post_content LIKE %s' ) );

		// The newest posts first, then only those that mention a block or an address: the
		// LIMIT inside keeps the text search to a fixed number of rows on any site.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders are built from the lists above.
		if ( $site ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT recent.ID, recent.post_type, recent.post_title, recent.post_content FROM (
						SELECT ID, post_type, post_title, post_content FROM {$wpdb->posts}
						WHERE post_type IN ( {$in} ) AND post_status IN ( 'publish', 'future', 'draft', 'pending', 'private' )
						ORDER BY post_modified_gmt DESC LIMIT %d
					) AS recent WHERE {$match}",
					array_merge( $types, array( $limit ), $likes )
				)
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT recent.ID, recent.post_type, recent.post_title, recent.post_content FROM (
						SELECT ID, post_type, post_title, post_content FROM {$wpdb->posts}
						WHERE post_type NOT IN ( {$in} ) AND post_status IN ( 'publish', 'future', 'draft', 'pending', 'private' )
						ORDER BY post_modified_gmt DESC LIMIT %d
					) AS recent WHERE {$match}",
					array_merge( $types, array( $limit ), $likes )
				)
			);
		}
		// phpcs:enable

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Posts, pages and other content that the check could read, up to $limit.
	 *
	 * @param int $limit Count no further than this.
	 * @return int
	 */
	private function content_total( int $limit ): int {
		global $wpdb;

		$in = implode( ',', array_fill( 0, count( self::SKIP_TYPES ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders are built from the list above.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM ( SELECT ID FROM {$wpdb->posts} WHERE post_type NOT IN ( {$in} ) AND post_status IN ( 'publish', 'future', 'draft', 'pending', 'private' ) LIMIT %d ) AS counted",
				array_merge( self::SKIP_TYPES, array( $limit ) )
			)
		);
		// phpcs:enable

		return $total;
	}

	/**
	 * Kinds of use of a term in some content.
	 *
	 * @param array[]  $blocks  Parsed blocks of the content.
	 * @param string   $content The raw content, for links to the address.
	 * @param \WP_Term $term    The term.
	 * @param string   $path    The term's address, or empty.
	 * @return string[]
	 */
	private function kinds_in( array $blocks, string $content, \WP_Term $term, string $path ): array {
		$kinds = array();
		$this->walk( $blocks, $term, $kinds );

		// A navigation link to the term also holds its address: say it once.
		if ( '' !== $path && ! isset( $kinds[ self::NAVIGATION ] ) && self::content_links_to( $content, $path ) ) {
			$kinds[ self::ADDRESS ] = true;
		}

		return array_keys( $kinds );
	}

	/**
	 * Whether some content links to exactly this address on this site.
	 *
	 * "/category/news/" is not found in "/category/news/politics/" or in a link to
	 * another site that happens to use the same path.
	 *
	 * @param string $content The raw content.
	 * @param string $path    The term's address, starting with a slash.
	 * @return bool
	 */
	public static function content_links_to( string $content, string $path ): bool {
		if ( '' === $path || ! preg_match_all( '#' . preg_quote( $path, '#' ) . '(?![\w%.~-])(?!/[\w%~-])#i', $content, $found, PREG_OFFSET_CAPTURE ) ) {
			return false;
		}

		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		foreach ( $found[0] as $match ) {
			$before = substr( $content, 0, (int) $match[1] );
			// A relative link: the address follows a quote, a bracket or a space.
			if ( '' === $before || preg_match( '~[\s"\'(>=]$~', $before ) ) {
				return true;
			}
			// An absolute link: it counts when the host is this site.
			if ( preg_match( '~://([^/\s"\'<>]+)$~', $before, $m ) && strtolower( $m[1] ) === $host ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Walks blocks and their inner blocks for uses of a term.
	 *
	 * @param array[]             $blocks Parsed blocks.
	 * @param \WP_Term            $term   The term.
	 * @param array<string, bool> $kinds  Kinds found, filled in place.
	 */
	private function walk( array $blocks, \WP_Term $term, array &$kinds ): void {
		foreach ( $blocks as $block ) {
			$name  = (string) ( $block['blockName'] ?? '' );
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

			if ( 'core/query' === $name ) {
				$kind = self::query_use( is_array( $attrs['query'] ?? null ) ? $attrs['query'] : array(), $term );
				if ( '' !== $kind ) {
					$kinds[ $kind ] = true;
				}
			} elseif ( 'core/latest-posts' === $name && 'category' === $term->taxonomy ) {
				foreach ( (array) ( $attrs['categories'] ?? array() ) as $category ) {
					if ( (int) ( is_array( $category ) ? ( $category['id'] ?? 0 ) : $category ) === (int) $term->term_id ) {
						$kinds[ self::LATEST_POSTS ] = true;
					}
				}
			} elseif ( in_array( $name, array( 'core/navigation-link', 'core/navigation-submenu' ), true ) && self::links_to( $attrs, $term ) ) {
				$kinds[ self::NAVIGATION ] = true;
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$this->walk( $block['innerBlocks'], $term, $kinds );
			}
		}
	}

	/**
	 * How a Query Loop uses a term: it shows only posts from it, it hides them, or neither.
	 *
	 * Reads both ways WordPress has stored the filter: `{"category":[4]}` and,
	 * since 7.0, `{"include":{"category":[4]},"exclude":{"post_tag":[5]}}`,
	 * plus the early `categoryIds` and `tagIds`.
	 *
	 * @param array    $query The block's query attribute.
	 * @param \WP_Term $term  The term.
	 * @return string QUERY, QUERY_EXCEPT or an empty string.
	 */
	public static function query_use( array $query, \WP_Term $term ): string {
		$tax     = is_array( $query['taxQuery'] ?? null ) ? $query['taxQuery'] : array();
		$include = $tax;
		$exclude = array();
		if ( $tax && ! array_diff( array_keys( $tax ), array( 'include', 'exclude' ) ) ) {
			$include = (array) ( $tax['include'] ?? array() );
			$exclude = (array) ( $tax['exclude'] ?? array() );
		}

		$included = (array) ( $include[ $term->taxonomy ] ?? array() );
		if ( 'category' === $term->taxonomy ) {
			$included = array_merge( $included, (array) ( $query['categoryIds'] ?? array() ) );
		} elseif ( 'post_tag' === $term->taxonomy ) {
			$included = array_merge( $included, (array) ( $query['tagIds'] ?? array() ) );
		}

		$id = (int) $term->term_id;
		if ( in_array( $id, array_map( 'intval', $included ), true ) ) {
			return self::QUERY;
		}

		return in_array( $id, array_map( 'intval', (array) ( $exclude[ $term->taxonomy ] ?? array() ) ), true ) ? self::QUERY_EXCEPT : '';
	}

	/**
	 * Whether a navigation link block points to a term by its ID.
	 *
	 * @param array    $attrs Block attributes.
	 * @param \WP_Term $term  The term.
	 * @return bool
	 */
	public static function links_to( array $attrs, \WP_Term $term ): bool {
		// The block names tags "tag", every other taxonomy by its own name.
		$types = 'post_tag' === $term->taxonomy ? array( 'tag', 'post_tag' ) : array( $term->taxonomy );

		return 'taxonomy' === ( $attrs['kind'] ?? '' )
			&& (int) ( $attrs['id'] ?? 0 ) === (int) $term->term_id
			&& in_array( (string) ( $attrs['type'] ?? '' ), $types, true );
	}

	/**
	 * Classic menus: links to each term, and custom links to its address.
	 *
	 * @param \WP_Term[]                       $terms Terms.
	 * @param array<int, string>               $paths Addresses by term ID.
	 * @param array<int, array<string, array>> $found Places by term ID, filled in place.
	 */
	private function menus( array $terms, array $paths, array &$found ): void {
		$ids = array_map(
			static function ( \WP_Term $term ): string {
				return (string) $term->term_id;
			},
			$terms
		);

		/**
		 * Filters how many menu links are read when looking for links to the terms being deleted.
		 *
		 * @param int $limit Default 200.
		 */
		$limit = max( 1, (int) apply_filters( 'axle_category_tag_trash_usage_menu_links_checked', 200 ) );
		$links = get_posts(
			array(
				'post_type'   => 'nav_menu_item',
				'post_status' => 'any',
				'numberposts' => $limit,
				// Menu items keep their target in meta; there is no other index.
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'   => '_menu_item_type',
						'value' => 'taxonomy',
					),
					array(
						'key'   => '_menu_item_object',
						'value' => $terms[0]->taxonomy,
					),
					array(
						'key'     => '_menu_item_object_id',
						'value'   => $ids,
						'compare' => 'IN',
					),
				),
			)
		);

		foreach ( $links as $link ) {
			$term_id = (int) get_post_meta( $link->ID, '_menu_item_object_id', true );
			if ( isset( $found[ $term_id ] ) ) {
				$menu = self::menu_of( (int) $link->ID );
				if ( $menu ) {
					$found[ $term_id ][ self::MENU . ':menu:' . $menu->term_id ] = $this->item( self::MENU, self::menu_place( $menu ), self::menu_url( $menu ) );
				}
			}
		}

		foreach ( array_filter( $paths ) as $term_id => $path ) {
			$custom = get_posts(
				array(
					'post_type'   => 'nav_menu_item',
					'post_status' => 'any',
					'numberposts' => $limit,
					'fields'      => 'ids',
					// Custom links keep their address in meta.
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'meta_query'  => array(
						array(
							'key'   => '_menu_item_type',
							'value' => 'custom',
						),
						array(
							'key'     => '_menu_item_url',
							'value'   => $path,
							'compare' => 'LIKE',
						),
					),
				)
			);
			foreach ( $custom as $link_id ) {
				$menu = self::menu_of( (int) $link_id );
				if ( $menu ) {
					$found[ $term_id ][ self::ADDRESS . ':menu:' . $menu->term_id ] = $this->item( self::ADDRESS, self::menu_place( $menu ), self::menu_url( $menu ) );
				}
			}
		}
	}

	/**
	 * Widgets in a widget area of the theme that use the terms: block widgets, Text and Custom HTML widgets.
	 *
	 * @param \WP_Term[]                       $terms Terms.
	 * @param array<int, string>               $paths Addresses by term ID.
	 * @param array<int, array<string, array>> $found Places by term ID, filled in place.
	 */
	private function widgets( array $terms, array $paths, array &$found ): void {
		global $wp_registered_sidebars;

		$where = array();
		foreach ( (array) get_option( 'sidebars_widgets', array() ) as $sidebar => $widgets ) {
			// Only widget areas the active theme shows: a block theme has none.
			if ( 'wp_inactive_widgets' === $sidebar || 'array_version' === $sidebar || ! is_array( $widgets ) || ! is_registered_sidebar( (string) $sidebar ) ) {
				continue;
			}
			foreach ( $widgets as $widget_id ) {
				$where[ (string) $widget_id ] = (string) $sidebar;
			}
		}

		foreach ( array(
			'block'       => 'content',
			'text'        => 'text',
			'custom_html' => 'content',
		) as $base => $field ) {
			foreach ( (array) get_option( 'widget_' . $base, array() ) as $number => $instance ) {
				$sidebar = $where[ $base . '-' . $number ] ?? '';
				if ( '' === $sidebar || ! is_array( $instance ) || ! is_string( $instance[ $field ] ?? null ) ) {
					continue;
				}

				$name = is_array( $wp_registered_sidebars ) && isset( $wp_registered_sidebars[ $sidebar ]['name'] ) ? (string) $wp_registered_sidebars[ $sidebar ]['name'] : $sidebar;
				/* translators: %s: widget area name, such as "Footer". */
				$place  = current_user_can( 'edit_theme_options' ) ? sprintf( __( 'Widget in "%s"', 'axle-category-tag-trash' ), $name ) : __( 'A widget', 'axle-category-tag-trash' );
				$url    = current_user_can( 'edit_theme_options' ) ? admin_url( 'widgets.php' ) : '';
				$blocks = parse_blocks( $instance[ $field ] );
				foreach ( $terms as $term ) {
					foreach ( $this->kinds_in( $blocks, $instance[ $field ], $term, $paths[ (int) $term->term_id ] ) as $kind ) {
						$found[ (int) $term->term_id ][ $kind . ':widget:' . $base . '-' . $number ] = $this->item( $kind, $place, $url );
					}
				}
			}
		}
	}

	/**
	 * Menu a menu link belongs to.
	 *
	 * @param int $link_id Menu item ID.
	 * @return \WP_Term|null
	 */
	private static function menu_of( int $link_id ): ?\WP_Term {
		$menus = wp_get_object_terms( $link_id, 'nav_menu' );

		return is_array( $menus ) && isset( $menus[0] ) ? $menus[0] : null;
	}

	/**
	 * A menu, as text.
	 *
	 * @param \WP_Term $menu The menu.
	 * @return string
	 */
	private static function menu_place( \WP_Term $menu ): string {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return __( 'A menu', 'axle-category-tag-trash' );
		}

		/* translators: %s: menu name. */
		return sprintf( __( 'Menu "%s"', 'axle-category-tag-trash' ), $menu->name );
	}

	/**
	 * Where to edit a menu, for people who may.
	 *
	 * @param \WP_Term $menu The menu.
	 * @return string
	 */
	private static function menu_url( \WP_Term $menu ): string {
		return current_user_can( 'edit_theme_options' ) ? admin_url( 'nav-menus.php?action=edit&menu=' . (int) $menu->term_id ) : '';
	}

	/**
	 * A post, template or pattern, as text: its kind and its title.
	 *
	 * @param object $row Row with post_type and post_title.
	 * @return string
	 */
	private static function post_place( $row ): string {
		$type  = get_post_type_object( (string) $row->post_type );
		$label = $type ? (string) $type->labels->singular_name : (string) $row->post_type;

		// Drafts, private posts and the like are not for everyone who may delete a term: name only the kind.
		if ( ! current_user_can( 'read_post', (int) $row->ID ) ) {
			/* translators: %s: kind of content, such as "Page" or "Template". */
			return sprintf( __( '%s you cannot open', 'axle-category-tag-trash' ), $label );
		}

		$title = '' !== trim( (string) $row->post_title ) ? (string) $row->post_title : __( '(no title)', 'axle-category-tag-trash' );

		/* translators: 1: kind of content, such as "Template" or "Page", 2: its title. */
		return sprintf( __( '%1$s "%2$s"', 'axle-category-tag-trash' ), $label, $title );
	}

	/**
	 * Where to edit a post, template or pattern, for people who may.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function post_url( int $post_id ): string {
		return (string) get_edit_post_link( $post_id, 'raw' );
	}
}
