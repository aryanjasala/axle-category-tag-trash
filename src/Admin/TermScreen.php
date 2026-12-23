<?php
/**
 * Undo notices and the trash link on Categories, Tags and other term screens.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Admin;

use AryanX\Axle\CategoryTagTrash\Access;
use AryanX\Axle\CategoryTagTrash\Merger;
use AryanX\Axle\CategoryTagTrash\References;
use AryanX\Axle\CategoryTagTrash\Request;
use AryanX\Axle\CategoryTagTrash\Restorer;
use AryanX\Axle\CategoryTagTrash\Service;
use AryanX\Axle\CategoryTagTrash\Snapshotter;
use AryanX\Axle\CategoryTagTrash\Trash;
use const AryanX\Axle\CategoryTagTrash\PLUGIN_FILE;
use const AryanX\Axle\CategoryTagTrash\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * Offers Undo right after a term is deleted.
 *
 * Single deletes on term screens happen over ajax, so a small script shows
 * the Undo notice. Bulk deletes reload the page, so the notice comes from a
 * short-lived per-user list of what was just deleted.
 */
final class TermScreen implements Service {

	private const AJAX_UNDO = 'axle_category_tag_trash_undo';
	private const AJAX_KEPT = 'axle_category_tag_trash_kept';

	/**
	 * Trashed terms.
	 *
	 * @var Trash
	 */
	private Trash $trash;

	/**
	 * Restore logic.
	 *
	 * @var Restorer
	 */
	private Restorer $restorer;

	/**
	 * Sets up the term screen additions.
	 *
	 * @param Trash    $trash    Trashed terms.
	 * @param Restorer $restorer Restore logic.
	 */
	public function __construct( Trash $trash, Restorer $restorer ) {
		$this->trash    = $trash;
		$this->restorer = $restorer;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'add_table_notes' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_notices', array( $this, 'bulk_undo_notice' ) );
		add_action( 'wp_ajax_' . self::AJAX_UNDO, array( $this, 'ajax_undo' ) );
		add_action( 'wp_ajax_' . self::AJAX_KEPT, array( $this, 'ajax_kept' ) );
	}

	/**
	 * Adds the Category & Tag Trash link, and the merge actions, to each supported term list.
	 */
	public function add_table_notes(): void {
		foreach ( get_taxonomies( array( 'show_ui' => true ) ) as $taxonomy ) {
			if ( $this->trash->supports( $taxonomy ) ) {
				add_action( "after-{$taxonomy}-table", array( $this, 'table_note' ) );
				add_filter( "{$taxonomy}_row_actions", array( $this, 'row_actions' ), 10, 2 );
				add_filter( "bulk_actions-edit-{$taxonomy}", array( $this, 'bulk_actions' ) );
				add_filter( "handle_bulk_actions-edit-{$taxonomy}", array( $this, 'handle_bulk_merge' ), 10, 3 );
			}
		}
	}

	/**
	 * Whether the current user may start a merge from a term of a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	private function can_merge_in( string $taxonomy ): bool {
		return current_user_can( TrashPage::capability() ) && Access::can( $taxonomy, Access::MERGE );
	}

	/**
	 * Adds "Merge into…" to a term's row actions.
	 *
	 * @param array $actions Row actions.
	 * @param mixed $term    The term.
	 * @return array
	 */
	public function row_actions( $actions, $term ): array {
		$actions = (array) $actions;

		if ( $term instanceof \WP_Term && $this->can_merge_in( $term->taxonomy ) && current_user_can( 'delete_term', $term->term_id ) && ! Merger::is_default_term( $term ) ) {
			$actions['axle_merge'] = sprintf(
				'<a href="%s" aria-label="%s">%s</a>',
				esc_url( TrashPage::merge_url( $term->taxonomy, array( (int) $term->term_id ) ) ),
				/* translators: %s: term name. */
				esc_attr( sprintf( __( 'Merge "%s" into another term', 'axle-category-tag-trash' ), $term->name ) ),
				esc_html__( 'Merge into…', 'axle-category-tag-trash' )
			);
		}

		return $actions;
	}

	/**
	 * Adds "Merge into…" to the bulk actions.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public function bulk_actions( $actions ): array {
		$actions = (array) $actions;
		$screen  = get_current_screen();

		if ( $screen && $this->can_merge_in( (string) $screen->taxonomy ) ) {
			$actions['axle_merge'] = __( 'Merge into…', 'axle-category-tag-trash' );
		}

		return $actions;
	}

	/**
	 * Sends the selected terms to the merge screen. Core has already checked the bulk nonce.
	 *
	 * @param string $location Where core redirects to.
	 * @param string $action   The bulk action.
	 * @param array  $term_ids Selected term IDs.
	 * @return string
	 */
	public function handle_bulk_merge( $location, $action, $term_ids ): string {
		$location = (string) $location;
		$screen   = get_current_screen();

		if ( 'axle_merge' !== $action || ! $screen || ! $this->can_merge_in( (string) $screen->taxonomy ) ) {
			return $location;
		}

		$term_ids = array_values( array_filter( array_map( 'absint', (array) $term_ids ) ) );

		return $term_ids ? TrashPage::merge_url( (string) $screen->taxonomy, $term_ids ) : $location;
	}

	/**
	 * Prints a link to Category & Tag Trash below the terms table.
	 *
	 * @param string $taxonomy Taxonomy of the screen.
	 */
	public function table_note( string $taxonomy ): void {
		if ( ! current_user_can( TrashPage::capability() ) || ! Access::can( $taxonomy, Access::LIST ) ) {
			return;
		}

		$count = $this->trash->count_by_taxonomy()[ $taxonomy ] ?? 0;

		printf(
			'<p class="axle-category-tag-trash-note description"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %s <a href="%s">%s</a></p>',
			esc_html(
				sprintf(
					/* translators: %d: number of days. */
					_n( 'Anything deleted here stays in Category & Tag Trash for %d day.', 'Anything deleted here stays in Category & Tag Trash for %d days.', $this->trash->settings()->retention_days(), 'axle-category-tag-trash' ),
					$this->trash->settings()->retention_days()
				)
			),
			esc_url( add_query_arg( 'taxonomy', $taxonomy, admin_url( 'tools.php?page=' . TrashPage::SLUG ) ) ),
			esc_html(
				sprintf(
					/* translators: %d: number of trashed terms. */
					_n( 'View Category & Tag Trash (%d)', 'View Category & Tag Trash (%d)', $count, 'axle-category-tag-trash' ),
					$count
				)
			)
		);
	}

	/**
	 * Loads the Undo script on term list screens.
	 *
	 * @param string $hook_suffix Admin page.
	 */
	public function enqueue( string $hook_suffix ): void {
		$screen = get_current_screen();
		if ( 'edit-tags.php' !== $hook_suffix || ! $screen || ! $this->trash->supports( (string) $screen->taxonomy ) ) {
			return;
		}

		wp_enqueue_script( 'axle-category-tag-trash-term-screen', plugins_url( 'assets/term-screen.js', PLUGIN_FILE ), array( 'jquery', 'wp-a11y' ), VERSION, true );
		wp_localize_script(
			'axle-category-tag-trash-term-screen',
			'axleCategoryTagTrashScreen',
			array(
				'action'     => self::AJAX_UNDO,
				'nonce'      => wp_create_nonce( self::AJAX_UNDO ),
				'keptAction' => self::AJAX_KEPT,
				'keptNonce'  => wp_create_nonce( self::AJAX_KEPT ),
				'i18n'       => array(
					/* translators: %s: term name. */
					'moved'     => __( '"%s" moved to Category & Tag Trash.', 'axle-category-tag-trash' ),
					/* translators: %s: term name. */
					'gone'      => __( '"%s" was deleted for good. It did not go to the trash, so it cannot be restored.', 'axle-category-tag-trash' ),
					'undo'      => __( 'Undo', 'axle-category-tag-trash' ),
					'restoring' => __( 'Restoring…', 'axle-category-tag-trash' ),
					/* translators: %s: term name. */
					'restored'  => __( '"%s" restored.', 'axle-category-tag-trash' ),
					'failed'    => __( 'Could not restore the term.', 'axle-category-tag-trash' ),
					'retry'     => __( 'Open the trash and restore it from there.', 'axle-category-tag-trash' ),
				),
			)
		);
		wp_enqueue_style( 'axle-category-tag-trash-admin', plugins_url( 'assets/admin.css', PLUGIN_FILE ), array(), VERSION );
	}

	/**
	 * Says whether the term the user just deleted over ajax went to the trash.
	 *
	 * Core answers its own delete request with "1" either way, so the screen
	 * asks here before it offers Undo.
	 */
	public function ajax_kept(): void {
		check_ajax_referer( self::AJAX_KEPT );

		$term_id  = isset( $_POST['term_id'] ) ? absint( $_POST['term_id'] ) : 0;
		$taxonomy = isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : '';
		$object   = get_taxonomy( $taxonomy );

		// The person just deleted a term of this taxonomy, so they may delete its terms.
		if ( ! $object || ! current_user_can( $object->cap->delete_terms ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to do that.', 'axle-category-tag-trash' ) ), 403 );
		}

		$item_id = Snapshotter::take_kept( get_current_user_id(), $term_id, $taxonomy );

		wp_send_json_success(
			array(
				'kept' => (bool) $item_id,
				'item' => $item_id,
				'undo' => $item_id && Access::can( $taxonomy, Access::RESTORE ),
				'note' => $item_id ? implode( ' ', References::take_delete_notes( $taxonomy . ':' . $term_id ) ) : '',
			)
		);
	}

	/**
	 * Restores the term deleted over ajax a moment ago.
	 */
	public function ajax_undo(): void {
		check_ajax_referer( self::AJAX_UNDO );

		$item_id  = isset( $_POST['item'] ) ? absint( $_POST['item'] ) : 0;
		$snapshot = $item_id ? $this->trash->get( $item_id ) : null;

		if ( ! $snapshot ) {
			wp_send_json_error( array( 'message' => __( 'That term is no longer in Category & Tag Trash.', 'axle-category-tag-trash' ) ), 404 );
		}

		if ( ! $this->trash->user_can_manage( $snapshot, Access::RESTORE ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to restore this term.', 'axle-category-tag-trash' ) ), 403 );
		}

		$result = $this->restorer->restore( $item_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 500 );
		}

		wp_send_json_success(
			array(
				'term_id' => $result['term_id'],
				'name'    => $snapshot->name,
				'notes'   => $result['notes'],
			)
		);
	}

	/**
	 * After a bulk delete, offers to undo all of it.
	 */
	public function bulk_undo_notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'edit-tags' !== $screen->base ) {
			return;
		}

		$user_id  = get_current_user_id();
		$item_ids = array_filter( array_map( 'intval', (array) get_transient( Snapshotter::undo_key( $user_id ) ) ) );
		delete_transient( Snapshotter::undo_key( $user_id ) );

		// Term IDs set by our own redirect after Undo; any notes wait in a per-user transient.
		TrashPage::print_restored_notice( Request::ids( 'actt_restored' ), Messages::take()['notes'] );

		foreach ( References::take_delete_notes() as $note ) {
			printf( '<div class="notice notice-info is-dismissible"><p>%s</p></div>', esc_html( $note ) );
		}

		// Terms of a taxonomy that is gone (a WooCommerce attribute deleted with all its
		// terms) cannot be restored, so they are not offered.
		$item_ids = array_keys( array_filter( $this->trash->taxonomies_of( $item_ids ), 'taxonomy_exists' ) );

		if ( ! $item_ids ) {
			return;
		}

		$back = add_query_arg( 'taxonomy', $screen->taxonomy, admin_url( 'edit-tags.php' ) );
		if ( 'post' !== $screen->post_type ) {
			$back = add_query_arg( 'post_type', $screen->post_type, $back );
		}

		printf(
			'<div class="notice notice-success is-dismissible axle-category-tag-trash-undo"><p>%s <a href="%s">%s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of terms. */
					_n( '%s term moved to Category & Tag Trash.', '%s terms moved to Category & Tag Trash.', count( $item_ids ), 'axle-category-tag-trash' ),
					number_format_i18n( count( $item_ids ) )
				)
			),
			// The link carries a short key, not every ID: a bulk delete of thousands of
			// terms would make an address too long for the web server.
			esc_url( TrashPage::undo_url( TrashPage::stash_batch( $user_id, $item_ids ), $back ) ),
			esc_html__( 'Undo', 'axle-category-tag-trash' )
		);
	}
}
