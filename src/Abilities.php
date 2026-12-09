<?php
/**
 * Abilities: read-only views of the trash for AI agents and other Abilities API clients.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash;

use AryanX\Axle\CategoryTagTrash\Admin\TrashPage;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Axle Category & Tag Trash's abilities on WordPress 6.9 and later.
 *
 * They only read: what is in the trash, and what a merge would do. Restoring,
 * deleting, merging and redirects happen in wp-admin or with WP-CLI, never
 * through an ability.
 */
final class Abilities implements Service {

	public const CATEGORY = 'axle-category-tag-trash';

	/**
	 * Trashed terms.
	 *
	 * @var Trash
	 */
	private Trash $trash;

	/**
	 * Merge logic.
	 *
	 * @var Merger
	 */
	private Merger $merger;

	/**
	 * Sets up the abilities.
	 *
	 * @param Trash  $trash  Trashed terms.
	 * @param Merger $merger Merge logic.
	 */
	public function __construct( Trash $trash, Merger $merger ) {
		$this->trash  = $trash;
		$this->merger = $merger;
	}

	/**
	 * Hooks into the Abilities API when WordPress has it.
	 */
	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers the Axle Category & Tag Trash category.
	 */
	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Axle Category & Tag Trash', 'axle-category-tag-trash' ),
				'description' => __( 'Deleted categories, tags and custom terms, kept for a while so they can be restored.', 'axle-category-tag-trash' ),
			)
		);
	}

	/**
	 * Registers the read-only list and preview-merge abilities.
	 */
	public function register_abilities(): void {
		$this->ability(
			'list',
			__( 'List trashed terms', 'axle-category-tag-trash' ),
			__( 'Deleted categories, tags and other terms that can still be restored, newest first, with what a restore brings back.', 'axle-category-tag-trash' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'taxonomy' => array(
						'type'        => 'string',
						'description' => __( 'Only this taxonomy, such as category or post_tag.', 'axle-category-tag-trash' ),
					),
					'search'   => array(
						'type'        => 'string',
						'description' => __( 'Name contains this text.', 'axle-category-tag-trash' ),
					),
					'limit'    => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			array(
				'type'       => 'object',
				'properties' => array(
					'total' => array( 'type' => 'integer' ),
					'items' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'id'          => array( 'type' => 'integer' ),
								'term_id'     => array( 'type' => 'integer' ),
								'name'        => array( 'type' => 'string' ),
								'slug'        => array( 'type' => 'string' ),
								'taxonomy'    => array( 'type' => 'string' ),
								'objects'     => array( 'type' => 'integer' ),
								'children'    => array( 'type' => 'integer' ),
								'menu_links'  => array( 'type' => 'integer' ),
								'deleted_at'  => array( 'type' => 'string' ),
								'merged_into' => array(
									'type'        => 'integer',
									'description' => __( 'Term ID this term was merged into, or 0 when it was deleted.', 'axle-category-tag-trash' ),
								),
							),
						),
					),
				),
			),
			array( $this, 'list_items' ),
			array( $this, 'can_list' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		$preview_input = array(
			'type'                 => 'object',
			'properties'           => array(
				'taxonomy' => array(
					'type'        => 'string',
					'description' => __( 'Taxonomy of both terms, such as post_tag or category.', 'axle-category-tag-trash' ),
				),
				'source'   => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'Term ID that would be merged away.', 'axle-category-tag-trash' ),
				),
				'target'   => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'Term ID that would receive all the posts.', 'axle-category-tag-trash' ),
				),
				'children' => array(
					'type'        => 'string',
					'enum'        => Merger::children_policies(),
					'description' => __( '"target" moves the source\'s child terms under the target. "parent" moves them up one level.', 'axle-category-tag-trash' ),
				),
			),
			'required'             => array( 'taxonomy', 'source', 'target' ),
			'additionalProperties' => false,
		);

		$this->ability(
			'preview-merge',
			__( 'Preview a term merge', 'axle-category-tag-trash' ),
			__( 'Shows what merging one term into another would do: how many posts move, how many already have the target, and what happens to child terms and menu links. Changes nothing. A person runs the merge in wp-admin or with WP-CLI.', 'axle-category-tag-trash' ),
			$preview_input,
			array(
				'type'       => 'object',
				'properties' => array(
					'source_id'       => array( 'type' => 'integer' ),
					'source_name'     => array( 'type' => 'string' ),
					'target_id'       => array( 'type' => 'integer' ),
					'target_name'     => array( 'type' => 'string' ),
					'objects'         => array( 'type' => 'integer' ),
					'already'         => array( 'type' => 'integer' ),
					'moving'          => array( 'type' => 'integer' ),
					'children'        => array( 'type' => 'integer' ),
					'children_policy' => array( 'type' => 'string' ),
					'menu_links'      => array( 'type' => 'integer' ),
				),
			),
			array( $this, 'preview_merge' ),
			array( $this, 'can_merge' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);
	}

	/**
	 * Ability: trashed terms.
	 *
	 * @param array|null $input Ability input.
	 * @return array{total: int, items: array[]}
	 */
	public function list_items( $input = null ): array {
		$input    = (array) $input;
		$taxonomy = Access::taxonomy_name( $input['taxonomy'] ?? '' );
		$found    = $this->trash->find(
			array(
				// Only taxonomies the user may manage, so counts and pages never include the rest.
				'taxonomies' => '' !== $taxonomy ? array( $taxonomy ) : $this->trash->accessible_taxonomies( Access::LIST ),
				'search'     => sanitize_text_field( (string) ( $input['search'] ?? '' ) ),
				'per_page'   => max( 1, min( 100, (int) ( $input['limit'] ?? 20 ) ) ),
				'page'       => max( 1, (int) ( $input['page'] ?? 1 ) ),
			)
		);

		$items = array();
		foreach ( $found['ids'] as $item_id ) {
			$snapshot = $this->trash->get( $item_id );
			if ( ! $snapshot || ! $this->trash->user_can_manage( $snapshot ) ) {
				continue;
			}
			$merge   = $this->trash->merge_info( $item_id );
			$items[] = array(
				'id'          => $item_id,
				'term_id'     => $snapshot->term_id,
				'name'        => $snapshot->name,
				'slug'        => $snapshot->slug,
				'taxonomy'    => $snapshot->taxonomy,
				'objects'     => $snapshot->total_objects(),
				'children'    => count( $snapshot->children ),
				'menu_links'  => count( $snapshot->menu_items ),
				'deleted_at'  => gmdate( 'c', (int) strtotime( (string) get_post_field( 'post_date_gmt', $item_id ) . ' UTC' ) ),
				'merged_into' => $merge ? (int) $merge['target_id'] : 0,
			);
		}

		return array(
			'total' => $found['total'],
			'items' => $items,
		);
	}

	/**
	 * Ability: previews a merge.
	 *
	 * @param array|null $input Ability input.
	 * @return array|\WP_Error
	 */
	public function preview_merge( $input = null ) {
		$input = (array) $input;

		return $this->merger->preview( (int) ( $input['source'] ?? 0 ), (int) ( $input['target'] ?? 0 ), Access::taxonomy_name( $input['taxonomy'] ?? '' ), (string) ( $input['children'] ?? '' ) );
	}

	/**
	 * Permission for listing: the screen's capability, and `manage_terms` of the taxonomy when one is asked for.
	 *
	 * Without a taxonomy, list_items() holds only the taxonomies the user may manage,
	 * so an empty trash is an empty list, not a refusal.
	 *
	 * @param array|null $input Ability input.
	 * @return bool
	 */
	public function can_list( $input = null ): bool {
		$taxonomy = Access::taxonomy_name( ( (array) $input )['taxonomy'] ?? '' );

		return current_user_can( TrashPage::capability() ) && ( '' === $taxonomy || Access::can( $taxonomy, Access::LIST ) );
	}

	/**
	 * Permission to merge: the screen's capability, the taxonomy's own capabilities and the two terms' own.
	 *
	 * @param array|null $input Ability input.
	 * @return bool
	 */
	public function can_merge( $input = null ): bool {
		$input    = (array) $input;
		$taxonomy = Access::taxonomy_name( $input['taxonomy'] ?? '' );
		$source   = (int) ( $input['source'] ?? 0 );
		$target   = (int) ( $input['target'] ?? 0 );

		if ( ! current_user_can( TrashPage::capability() ) || ! Access::can( $taxonomy, Access::MERGE ) ) {
			return false;
		}

		// A missing term is reported by the ability itself. The terms that exist must be ones this user may change.
		return ( ! $source || current_user_can( 'delete_term', $source ) ) && ( ! $target || current_user_can( 'edit_term', $target ) );
	}

	/**
	 * Registers one ability in the Axle Category & Tag Trash category.
	 *
	 * @param string   $name        Name without the namespace.
	 * @param string   $label       Label.
	 * @param string   $description What it does, for people and agents.
	 * @param array    $input       Input schema.
	 * @param array    $output      Output schema.
	 * @param callable $execute     Execute callback.
	 * @param callable $permission  Permission callback.
	 * @param array    $annotations readonly, destructive, idempotent.
	 */
	private function ability( string $name, string $label, string $description, array $input, array $output, callable $execute, callable $permission, array $annotations ): void {
		wp_register_ability(
			self::CATEGORY . '/' . $name,
			array(
				'label'               => $label,
				'description'         => $description,
				'category'            => self::CATEGORY,
				'input_schema'        => $input,
				'output_schema'       => $output,
				'execute_callback'    => $execute,
				'permission_callback' => $permission,
				'meta'                => array(
					'annotations'  => $annotations,
					'show_in_rest' => true,
					// Clients such as the MCP adapter only list abilities marked public:
					// `public` from WordPress 7.1, `mcp.public` for the adapter on 6.9 and 7.0.
					'public'       => true,
					'mcp'          => array( 'public' => true ),
				),
			)
		);
	}
}
