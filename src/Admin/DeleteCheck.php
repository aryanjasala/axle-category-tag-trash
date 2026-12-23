<?php
/**
 * "Before you delete": what still points at a term, on the core term screens.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Admin;

use AryanX\Axle\CategoryTagTrash\Access;
use AryanX\Axle\CategoryTagTrash\Redirects;
use AryanX\Axle\CategoryTagTrash\References;
use AryanX\Axle\CategoryTagTrash\Service;
use AryanX\Axle\CategoryTagTrash\Trash;
use AryanX\Axle\CategoryTagTrash\Usage;
use const AryanX\Axle\CategoryTagTrash\PLUGIN_FILE;
use const AryanX\Axle\CategoryTagTrash\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * Before a term is deleted from Categories, Tags or another term screen, row
 * action or bulk action, shows the Query Loops, navigation links, menus and
 * widgets that use it, and lets the person pick a redirect for its address
 * right there. When nothing uses it, core's own delete runs as before.
 *
 * The term edit screen lists the same places, above "If this term is deleted".
 */
final class DeleteCheck implements Service {

	private const AJAX_USAGE = 'axle_category_tag_trash_usage';
	private const AJAX_PLAN  = 'axle_category_tag_trash_plan_redirect';
	private const AJAX_FIELD = 'axle_category_tag_trash_usage_field';
	private const NONCE      = 'axle_category_tag_trash_delete_check';

	/**
	 * Trashed terms.
	 *
	 * @var Trash
	 */
	private Trash $trash;

	/**
	 * Finds the places.
	 *
	 * @var Usage
	 */
	private Usage $usage;

	/**
	 * Sets up the check.
	 *
	 * @param Trash $trash Trashed terms.
	 * @param Usage $usage Finds the places.
	 */
	public function __construct( Trash $trash, Usage $usage ) {
		$this->trash = $trash;
		$this->usage = $usage;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'add_fields' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::AJAX_USAGE, array( $this, 'ajax_usage' ) );
		add_action( 'wp_ajax_' . self::AJAX_PLAN, array( $this, 'ajax_plan' ) );
		add_action( 'wp_ajax_' . self::AJAX_FIELD, array( $this, 'ajax_field' ) );
	}

	/**
	 * Whether the check runs for a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	public function enabled( string $taxonomy ): bool {
		/**
		 * Filters whether deleting a term of a taxonomy first shows what still uses it.
		 *
		 * @param bool   $enabled  Default true for every taxonomy whose deleted terms go to the trash.
		 * @param string $taxonomy Taxonomy name.
		 */
		return (bool) apply_filters( 'axle_category_tag_trash_delete_check', $this->trash->supports( $taxonomy ), $taxonomy );
	}

	/**
	 * Adds "Where it is used" to each supported taxonomy's edit screen.
	 */
	public function add_fields(): void {
		foreach ( get_taxonomies( array( 'show_ui' => true ) ) as $taxonomy ) {
			if ( $this->enabled( $taxonomy ) ) {
				// Just above "If this term is deleted", which is at 20.
				add_action( "{$taxonomy}_edit_form_fields", array( $this, 'term_field' ), 19, 2 );
			}
		}
	}

	/**
	 * Loads the check on term list and term edit screens.
	 *
	 * @param string $hook_suffix Admin page.
	 */
	public function enqueue( string $hook_suffix ): void {
		$screen   = get_current_screen();
		$taxonomy = $screen ? (string) $screen->taxonomy : '';
		if ( ! in_array( $hook_suffix, array( 'edit-tags.php', 'term.php' ), true ) || '' === $taxonomy || ! $this->enabled( $taxonomy ) ) {
			return;
		}

		wp_enqueue_style( 'axle-category-tag-trash-admin', plugins_url( 'assets/admin.css', PLUGIN_FILE ), array(), VERSION );
		wp_enqueue_script( 'axle-category-tag-trash-delete-check', plugins_url( 'assets/delete-check.js', PLUGIN_FILE ), array( 'jquery', 'wp-a11y' ), VERSION, true );
		wp_localize_script(
			'axle-category-tag-trash-delete-check',
			'axleCategoryTagTrashDeleteCheck',
			array(
				'usageAction' => self::AJAX_USAGE,
				'planAction'  => self::AJAX_PLAN,
				'fieldAction' => self::AJAX_FIELD,
				'nonce'       => wp_create_nonce( self::NONCE ),
				'taxonomy'    => $taxonomy,
				'i18n'        => array(
					'checking'     => __( 'Checking where it is used…', 'axle-category-tag-trash' ),
					'nothing'      => __( 'Nothing found. No Query Loop, Latest Posts block, navigation link, menu link, widget or link to its address uses it.', 'axle-category-tag-trash' ),
					'kept'         => __( 'If you delete it, these stop working until it comes back. Undo, or a restore from the trash, brings it back with the same ID.', 'axle-category-tag-trash' ),
					'fieldFailed'  => __( 'The check could not run. Reload the page to try again.', 'axle-category-tag-trash' ),
					'undo'         => __( 'It goes to the trash. Undo, or a restore later, brings it back with the same ID, and these work again.', 'axle-category-tag-trash' ),
					'undoMany'     => __( 'They go to the trash. Undo, or a restore later, brings them back with the same IDs, and these work again.', 'axle-category-tag-trash' ),
					'redirectOne'  => __( 'Send its address to', 'axle-category-tag-trash' ),
					'redirectMany' => __( 'Send their addresses to', 'axle-category-tag-trash' ),
					'follows'      => References::enabled() ? __( 'Query Loops, Latest Posts blocks and navigation links that use it will then use the term you pick. Undo puts them back.', 'axle-category-tag-trash' ) : '',
					'noRedirect'   => __( 'Do nothing, the old address shows a 404', 'axle-category-tag-trash' ),
					'deleteOne'    => __( 'Delete', 'axle-category-tag-trash' ),
					'deleteMany'   => __( 'Delete selected terms', 'axle-category-tag-trash' ),
					'cancel'       => __( 'Cancel', 'axle-category-tag-trash' ),
					'planFailed'   => __( 'The redirect could not be saved, so nothing was deleted. Try again, or pick "Do nothing".', 'axle-category-tag-trash' ),
				),
			)
		);
	}

	/**
	 * Prints "Where it is used" on a term's edit screen.
	 *
	 * @param mixed  $term     The term being edited, a WP_Term.
	 * @param string $taxonomy Taxonomy name.
	 */
	public function term_field( $term, $taxonomy ): void {
		if ( ! $term instanceof \WP_Term || ! current_user_can( 'edit_term', $term->term_id ) ) {
			return;
		}

		// The content scan runs in an ajax call after the screen is shown, so opening the screen stays quick.
		?>
		<tr class="form-field actt-usage-field">
			<th scope="row"><?php esc_html_e( 'Where it is used', 'axle-category-tag-trash' ); ?></th>
			<td>
				<div class="actt-usage-field__body" data-term="<?php echo esc_attr( (string) $term->term_id ); ?>" aria-live="polite">
					<p><?php esc_html_e( 'Checking where it is used…', 'axle-category-tag-trash' ); ?></p>
				</div>
			</td>
		</tr>
		<?php
	}

	/**
	 * Answers what uses one term, for the "Where it is used" field of its edit screen.
	 */
	public function ajax_field(): void {
		check_ajax_referer( self::NONCE );

		$taxonomy = isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : '';
		$term_id  = isset( $_POST['term'] ) ? absint( wp_unslash( $_POST['term'] ) ) : 0;
		$term     = $term_id ? get_term( $term_id, $taxonomy ) : null;
		if ( ! $term instanceof \WP_Term || ! $this->enabled( $taxonomy ) || ! current_user_can( 'edit_term', $term_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to do that.', 'axle-category-tag-trash' ) ), 403 );
		}

		$found = $this->usage->find( array( $term ) );
		$items = array();
		foreach ( $found['terms'][ $term_id ] ?? array() as $item ) {
			$items[] = array(
				'place'  => self::plain( $item['place'] ),
				'url'    => esc_url_raw( $item['url'] ),
				'effect' => $item['effect'],
			);
		}

		wp_send_json_success(
			array(
				'items' => $items,
				'note'  => $found['limited'] ? self::limited_note( $found['checked'] ) : '',
			)
		);
	}

	/**
	 * Says that only the newest posts were read.
	 *
	 * @param int $checked Posts read.
	 * @return string
	 */
	private static function limited_note( int $checked ): string {
		return sprintf(
			/* translators: %s: number of posts. */
			_n( 'Templates, patterns, menus and widgets were all checked, and posts only up to the %s most recently changed one.', 'Templates, patterns, menus and widgets were all checked, and posts only up to the %s most recently changed ones.', $checked, 'axle-category-tag-trash' ),
			number_format_i18n( $checked )
		);
	}

	/**
	 * The terms of an ajax request the user may delete.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param string $cap      delete_term or edit_term.
	 * @return \WP_Term[]
	 */
	private static function posted_terms( string $taxonomy, string $cap ): array {
		// Only called after the nonce check.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$ids   = isset( $_POST['terms'] ) ? array_unique( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['terms'] ) ) ) ) : array();
		$terms = array();
		foreach ( array_slice( $ids, 0, 1000 ) as $term_id ) {
			$term = get_term( $term_id, $taxonomy );
			if ( $term instanceof \WP_Term && current_user_can( $cap, $term_id ) ) {
				$terms[] = $term;
			}
		}

		return $terms;
	}

	/**
	 * Answers what still uses the terms about to be deleted.
	 */
	public function ajax_usage(): void {
		check_ajax_referer( self::NONCE );

		$taxonomy = isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : '';
		$object   = get_taxonomy( $taxonomy );
		if ( ! $object || ! $this->enabled( $taxonomy ) || ! current_user_can( $object->cap->delete_terms ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to do that.', 'axle-category-tag-trash' ) ), 403 );
		}

		$terms = self::posted_terms( $taxonomy, 'delete_term' );
		$found = $this->usage->find_all( $terms );
		$names = wp_list_pluck( $terms, 'name', 'term_id' );
		$used  = array();
		foreach ( $found['terms'] as $term_id => $items ) {
			$used[] = array(
				'id'    => (int) $term_id,
				'name'  => self::plain( (string) ( $names[ $term_id ] ?? '' ) ),
				'items' => array_map(
					static function ( array $item ): array {
						return array(
							'place'  => self::plain( $item['place'] ),
							'url'    => esc_url_raw( $item['url'] ),
							'effect' => $item['effect'],
						);
					},
					$items
				),
			);
		}

		if ( ! $used ) {
			wp_send_json_success( array( 'terms' => array() ) );
		}

		if ( 1 === count( $terms ) ) {
			$title = sprintf(
				/* translators: 1: term name, 2: number of places. */
				_n( '"%1$s" is still used in %2$s place.', '"%1$s" is still used in %2$s places.', count( $used[0]['items'] ), 'axle-category-tag-trash' ),
				$used[0]['name'],
				number_format_i18n( count( $used[0]['items'] ) )
			);
		} else {
			$title = sprintf(
				/* translators: 1: number of terms still used, 2: number of selected terms. */
				_n( '%1$s of the %2$s selected terms is still used.', '%1$s of the %2$s selected terms are still used.', count( $used ), 'axle-category-tag-trash' ),
				number_format_i18n( count( $used ) ),
				number_format_i18n( count( $terms ) )
			);
		}

		$redirect = Redirects::enabled() && Redirects::supports( $taxonomy ) && Access::can( $taxonomy, Access::REDIRECTS );
		$target   = 1 === count( $terms ) ? (int) get_term_meta( $terms[0]->term_id, Redirects::TARGET_META, true ) : 0;

		wp_send_json_success(
			array(
				'terms'    => $used,
				'title'    => $title,
				'note'     => $found['limited'] ? self::limited_note( $found['checked'] ) : '',
				'redirect' => $redirect,
				'choices'  => $redirect ? self::choices( $taxonomy, $terms, $target ) : array(),
				'target'   => $redirect ? $target : 0,
			)
		);
	}

	/**
	 * Terms the address can be sent to: the first ones by name, never one being deleted.
	 *
	 * @param string     $taxonomy Taxonomy name.
	 * @param \WP_Term[] $deleting Terms being deleted.
	 * @param int        $target   The saved target, kept in the list.
	 * @return array<int, array{0: int, 1: string}>
	 */
	private static function choices( string $taxonomy, array $deleting, int $target ): array {
		$skip = array_map( 'intval', wp_list_pluck( $deleting, 'term_id' ) );

		/** This filter is documented in src/Admin/RedirectsTab.php */
		$limit = max( 1, (int) apply_filters( 'axle_category_tag_trash_redirect_choices_limit', 200, $taxonomy ) );
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'orderby'    => 'name',
				'number'     => $limit + count( $skip ),
				'fields'     => 'id=>name',
			)
		);

		$choices = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term_id => $name ) {
			if ( ! in_array( (int) $term_id, $skip, true ) && count( $choices ) < $limit ) {
				$choices[ (int) $term_id ] = array( (int) $term_id, self::plain( (string) $name ) );
			}
		}

		if ( $target && ! isset( $choices[ $target ] ) && ! in_array( $target, $skip, true ) ) {
			$saved = get_term( $target, $taxonomy );
			if ( $saved instanceof \WP_Term ) {
				$choices[ $target ] = array( $target, self::plain( $saved->name ) );
			}
		}

		return array_values( $choices );
	}

	/**
	 * Text for the script, which sets it with textContent: term names are stored with entities.
	 *
	 * @param string $text Text that may hold entities.
	 * @return string
	 */
	private static function plain( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Saves the redirect picked for the terms about to be deleted.
	 */
	public function ajax_plan(): void {
		check_ajax_referer( self::NONCE );

		$taxonomy = isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : '';
		if ( ! taxonomy_exists( $taxonomy ) || ! Redirects::enabled() || ! Redirects::supports( $taxonomy ) || ! Access::can( $taxonomy, Access::REDIRECTS ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to change redirects of this taxonomy.', 'axle-category-tag-trash' ) ), 403 );
		}

		$target = isset( $_POST['target'] ) ? absint( $_POST['target'] ) : 0;
		$terms  = self::posted_terms( $taxonomy, 'edit_term' );
		$ids    = array_map( 'intval', wp_list_pluck( $terms, 'term_id' ) );
		$found  = $target ? get_term( $target, $taxonomy ) : null;

		if ( $target && ( ! $found instanceof \WP_Term || in_array( $target, $ids, true ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Pick a term that stays.', 'axle-category-tag-trash' ) ), 400 );
		}

		foreach ( $ids as $term_id ) {
			if ( $target ) {
				update_term_meta( $term_id, Redirects::TARGET_META, $target );
			} else {
				delete_term_meta( $term_id, Redirects::TARGET_META );
			}
		}

		wp_send_json_success( array( 'saved' => count( $ids ) ) );
	}
}
