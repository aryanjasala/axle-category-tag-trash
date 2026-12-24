<?php
/**
 * Tools > Category & Tag Trash.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Admin;

use AryanX\Axle\CategoryTagTrash\Access;
use AryanX\Axle\CategoryTagTrash\Merger;
use AryanX\Axle\CategoryTagTrash\OldAddresses;
use AryanX\Axle\CategoryTagTrash\Purger;
use AryanX\Axle\CategoryTagTrash\Redirects;
use AryanX\Axle\CategoryTagTrash\Request;
use AryanX\Axle\CategoryTagTrash\Restorer;
use AryanX\Axle\CategoryTagTrash\Service;
use AryanX\Axle\CategoryTagTrash\Settings;
use AryanX\Axle\CategoryTagTrash\Trash;
use const AryanX\Axle\CategoryTagTrash\PLUGIN_FILE;
use const AryanX\Axle\CategoryTagTrash\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The trash screen: list, bulk actions, empty trash and the retention setting.
 */
final class TrashPage implements Service {

	public const SLUG   = 'axle-category-tag-trash';
	public const ACTION = 'axle_category_tag_trash';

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
	 * Purging and emptying.
	 *
	 * @var Purger
	 */
	private Purger $purger;

	/**
	 * Merging terms.
	 *
	 * @var Merger
	 */
	private Merger $merger;

	/**
	 * The Redirects tab.
	 *
	 * @var RedirectsTab
	 */
	private RedirectsTab $redirects_tab;

	/**
	 * The Clean up, Duplicates and Move tabs.
	 *
	 * @var ToolsTabs
	 */
	private ToolsTabs $tools;

	/**
	 * Restoring deleted product attributes.
	 *
	 * @var AttributeView
	 */
	private AttributeView $attributes;

	/**
	 * Visits to the old addresses of trashed terms.
	 *
	 * @var OldAddresses
	 */
	private OldAddresses $old_addresses;

	/**
	 * Old term addresses that redirect.
	 *
	 * @var Redirects
	 */
	private Redirects $redirects;

	/**
	 * Sets up the screen.
	 *
	 * @param Trash         $trash     Trashed terms.
	 * @param Restorer      $restorer  Restore logic.
	 * @param Purger        $purger    Purging and emptying.
	 * @param Merger        $merger    Merging terms.
	 * @param Redirects     $redirects     Old term addresses that redirect.
	 * @param OldAddresses  $old_addresses Visits to the old addresses of trashed terms.
	 * @param ToolsTabs     $tools         The Clean up, Duplicates and Move tabs.
	 * @param AttributeView $attributes    Restoring deleted product attributes.
	 */
	public function __construct( Trash $trash, Restorer $restorer, Purger $purger, Merger $merger, Redirects $redirects, OldAddresses $old_addresses, ToolsTabs $tools, AttributeView $attributes ) {
		$this->attributes    = $attributes;
		$this->tools         = $tools;
		$this->old_addresses = $old_addresses;
		$this->redirects     = $redirects;
		$this->redirects_tab = new RedirectsTab( $redirects );
		$this->trash         = $trash;
		$this->restorer      = $restorer;
		$this->purger        = $purger;
		$this->merger        = $merger;
	}

	/**
	 * Capability needed to open Tools > Category & Tag Trash.
	 *
	 * Each restore and delete still checks the term's own taxonomy.
	 *
	 * @return string
	 */
	public static function capability(): string {
		/**
		 * Filters the capability needed to open Tools > Category & Tag Trash.
		 *
		 * @param string $capability Capability. Default manage_categories.
		 */
		return (string) apply_filters( 'axle_category_tag_trash_capability', 'manage_categories' );
	}

	/**
	 * Adds the menu entry and the action handler.
	 */
	public function register(): void {
		$this->redirects_tab->register();
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_action' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Adds a link to the trash to the plugin's row on the Plugins screen.
	 *
	 * @param array $links Action links.
	 * @return array
	 */
	public function action_links( $links ): array {
		$links = (array) $links;

		if ( current_user_can( self::capability() ) ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Open the trash', 'axle-category-tag-trash' ) . '</a>' );
		}

		return $links;
	}

	/**
	 * URL that runs an action on trash items.
	 *
	 * @param string $task     restore or delete.
	 * @param int[]  $item_ids Trash item IDs.
	 * @param string $back     Where to return afterwards; the trash screen by default.
	 * @return string
	 */
	public static function action_url( string $task, array $item_ids, string $back = '' ): string {
		$ids = implode( ',', array_map( 'intval', $item_ids ) );

		return wp_nonce_url(
			add_query_arg(
				array_filter(
					array(
						'action' => self::ACTION,
						'task'   => $task,
						'items'  => $ids,
						'back'   => $back ? rawurlencode( $back ) : '',
					)
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . $task . '_' . $ids
		);
	}

	/**
	 * URL of the Undo after a bulk delete: a short key for the batch, not every item ID.
	 *
	 * @param string $batch Key from stash_batch().
	 * @param string $back  Where to return afterwards.
	 * @return string
	 */
	public static function undo_url( string $batch, string $back = '' ): string {
		return wp_nonce_url(
			add_query_arg(
				array_filter(
					array(
						'action' => self::ACTION,
						'task'   => 'undo',
						'items'  => $batch,
						'back'   => $back ? rawurlencode( $back ) : '',
					)
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_undo_' . $batch
		);
	}

	/**
	 * Keeps the trash items of a bulk delete for its Undo link, for an hour.
	 *
	 * @param int   $user_id  The user who deleted them.
	 * @param int[] $item_ids Trash item IDs.
	 * @return string Key for undo_url().
	 */
	public static function stash_batch( int $user_id, array $item_ids ): string {
		$key = strtolower( wp_generate_password( 12, false ) );
		set_transient( 'axle_category_tag_trash_batch_' . $user_id . '_' . $key, array_values( array_map( 'intval', $item_ids ) ), HOUR_IN_SECONDS );

		return $key;
	}

	/**
	 * Trash items kept for a user's Undo link.
	 *
	 * @param int    $user_id User ID.
	 * @param string $key     Key from stash_batch().
	 * @return int[]
	 */
	private static function batch( int $user_id, string $key ): array {
		$items = '' !== $key ? get_transient( 'axle_category_tag_trash_batch_' . $user_id . '_' . sanitize_key( $key ) ) : false;

		return is_array( $items ) ? array_values( array_filter( array_map( 'intval', $items ) ) ) : array();
	}

	/**
	 * URL of the merge screen.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param int[]  $term_ids Terms to merge away.
	 * @param int    $target   Term to merge into, once picked.
	 * @param string $search   Search text for the target.
	 * @return string
	 */
	public static function merge_url( string $taxonomy, array $term_ids, int $target = 0, string $search = '' ): string {
		return add_query_arg(
			array_filter(
				array(
					'page'     => self::SLUG,
					'view'     => 'merge',
					'taxonomy' => $taxonomy,
					'terms'    => implode( ',', array_map( 'absint', $term_ids ) ),
					'target'   => $target,
					'q'        => rawurlencode( $search ),
				)
			),
			admin_url( 'tools.php' )
		);
	}

	/**
	 * Registers Tools > Category & Tag Trash, and handles bulk actions before output.
	 */
	public function add_page(): void {
		$hook = add_management_page(
			__( 'Category & Tag Trash', 'axle-category-tag-trash' ),
			__( 'Category & Tag Trash', 'axle-category-tag-trash' ),
			self::capability(),
			self::SLUG,
			array( $this, 'render' )
		);

		if ( $hook ) {
			add_action( "load-{$hook}", array( $this, 'handle_bulk_action' ) );
			add_action( "load-{$hook}", array( $this, 'add_help' ) );
			add_action( "admin_print_styles-{$hook}", array( $this, 'enqueue_styles' ) );
			add_action( "admin_print_scripts-{$hook}", array( $this, 'enqueue_scripts' ) );
		}
	}

	/**
	 * Help tab content for the screen.
	 */
	public function add_help(): void {
		AxleUi::help_tabs(
			array(
				array(
					'id'      => 'overview',
					'title'   => __( 'Overview', 'axle-category-tag-trash' ),
					'content' => '<p>' . esc_html__( 'Deleted categories, tags and other terms wait here, so a wrong delete is not final. Open "What restore brings back" on a row to see its posts, child terms, menu links and description.', 'axle-category-tag-trash' ) . '</p>',
				),
				array(
					'id'      => 'restoring',
					'title'   => __( 'Restoring', 'axle-category-tag-trash' ),
					'content' => '<p>' . esc_html__( 'Restore puts a term back with its original ID, slug, meta, posts, child terms and menu links. A term on many posts is finished in the background, and the screen shows how far it got. If a term is not in the list, it was restored or deleted for good.', 'axle-category-tag-trash' ) . '</p>',
				),
				array(
					'id'      => 'merging',
					'title'   => __( 'Merging', 'axle-category-tag-trash' ),
					'content' => '<p>' . esc_html__( 'To merge terms, choose "Merge into…" on a term or in the bulk actions of Categories, Tags or another term screen. Pick the term to keep and check the preview. The merged-away term lands here.', 'axle-category-tag-trash' ) . '</p><p>' . esc_html__( 'Choose "Undo merge" on it to bring it back. The term you merged into comes off only the posts that got it through the merge. Posts that already had both keep both.', 'axle-category-tag-trash' ) . '</p>',
				),
				array(
					'id'      => 'redirects',
					'title'   => __( 'Redirects', 'axle-category-tag-trash' ),
					'content' => '<p>' . esc_html__( 'When you change the slug of a category or tag, merge it into another, or delete it with a redirect target, its old address is sent to the new one with a 301 redirect. It only happens when the old address would be a 404, so a new term that takes the old slug wins.', 'axle-category-tag-trash' ) . '</p><p>' . esc_html__( 'The Redirects tab lists each old address with how many times it was used. Remove one to show a 404 again, and use Undo right after if that was a mistake. To redirect a term you plan to delete, pick a target under "If this term is deleted" on its edit screen.', 'axle-category-tag-trash' ) . '</p>',
				),
				array(
					'id'      => 'retention',
					'title'   => __( 'Retention and emptying', 'axle-category-tag-trash' ),
					'content' => '<p>' . esc_html__( 'Terms are deleted for good after the number of days set under Retention. "Empty trash" and "Delete permanently" do it now. Neither can be undone.', 'axle-category-tag-trash' ) . '</p>',
				),
			)
		);
	}

	/**
	 * Screen styles.
	 */
	public function enqueue_styles(): void {
		AxleUi::enqueue();
		wp_enqueue_style( 'axle-category-tag-trash-admin', plugins_url( 'assets/admin.css', PLUGIN_FILE ), array( AxleUi::HANDLE ), VERSION );
	}

	/**
	 * Screen script: the in-place confirm steps.
	 */
	public function enqueue_scripts(): void {
		wp_enqueue_script( 'axle-category-tag-trash-trash-screen', plugins_url( 'assets/trash-screen.js', PLUGIN_FILE ), array( 'wp-a11y' ), VERSION, true );
		wp_localize_script(
			'axle-category-tag-trash-trash-screen',
			'axleCategoryTagTrashConfirm',
			array(
				'cancel' => __( 'Cancel', 'axle-category-tag-trash' ),
			)
		);
	}

	/**
	 * Prints the screen.
	 */
	public function render(): void {
		$view = Request::key( 'view' );
		?>
		<div class="wrap axle-ui actt-page">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Category & Tag Trash', 'axle-category-tag-trash' ); ?></h1>
			<hr class="wp-header-end">

			<?php
			if ( ! in_array( $view, array( 'merge', 'redirect-old', 'attribute' ), true ) ) {
				$this->render_tabs( in_array( $view, array_merge( array( 'redirects' ), ToolsTabs::VIEWS ), true ) ? $view : 'trash' );
			}

			if ( 'merge' === $view ) {
				$this->render_merge();
			} elseif ( 'redirect-old' === $view ) {
				$this->render_redirect_old();
			} elseif ( 'attribute' === $view ) {
				$this->render_notices();
				$this->attributes->render();
			} elseif ( 'redirects' === $view ) {
				$this->redirects_tab->render();
			} elseif ( in_array( $view, ToolsTabs::VIEWS, true ) ) {
				$this->tools->render( $view );
			} else {
				$this->render_trash();
			}

			AxleUi::footer();
			?>
		</div>
		<?php
	}

	/**
	 * Prints the tabs: the trash and the redirects.
	 *
	 * @param string $current trash or redirects.
	 */
	private function render_tabs( string $current ): void {
		$tabs = array(
			'trash'       => array( __( 'Trash', 'axle-category-tag-trash' ), admin_url( 'tools.php?page=' . self::SLUG ) ),
			'redirects'   => array( __( 'Redirects', 'axle-category-tag-trash' ), RedirectsTab::url() ),
			'cleanup'     => array( __( 'Clean up', 'axle-category-tag-trash' ), ToolsTabs::url( 'cleanup' ) ),
			'duplicates'  => array( __( 'Duplicates', 'axle-category-tag-trash' ), ToolsTabs::url( 'duplicates' ) ),
			'move'        => array( __( 'Move', 'axle-category-tag-trash' ), ToolsTabs::url( 'move' ) ),
			'checkpoints' => array( __( 'Checkpoints', 'axle-category-tag-trash' ), ToolsTabs::url( 'checkpoints' ) ),
		);

		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Sections', 'axle-category-tag-trash' ) . '">';
		foreach ( $tabs as $id => $tab ) {
			if ( $id === $current ) {
				echo '<a href="' . esc_url( $tab[1] ) . '" class="nav-tab nav-tab-active" aria-current="page">' . esc_html( $tab[0] ) . '</a>';
			} else {
				echo '<a href="' . esc_url( $tab[1] ) . '" class="nav-tab">' . esc_html( $tab[0] ) . '</a>';
			}
		}
		echo '</nav>';
	}

	/**
	 * Prints the trash: notices, running merges, the list and the settings.
	 */
	private function render_trash(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		$table = new TrashListTable( $this->trash, $this->old_addresses );
		$table->prepare_items();
		$days      = $this->trash->settings()->retention_days();
		$total     = array_sum( $this->trash->count_by_taxonomy( Access::LIST ) );
		$deletable = array_sum( $this->trash->count_by_taxonomy( Access::DELETE ) );

		$this->render_notices();
		$this->render_running_merges();
		?>
		<?php $this->render_intro( $days ); ?>

		<?php if ( $total || $table->has_items() ) : ?>
			<form method="get" id="actt-list-form" data-confirm-id="actt-bulk-confirm">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<?php if ( $table->current_taxonomy() ) : ?>
					<input type="hidden" name="taxonomy" value="<?php echo esc_attr( $table->current_taxonomy() ); ?>">
				<?php endif; ?>
				<?php
				// Core's order: the search box floats top right, beside the views.
				$table->search_box( __( 'Search trash', 'axle-category-tag-trash' ), 'axle-category-tag-trash' );
				$table->views();
				?>
				<div id="actt-bulk-confirm" class="axle-confirm axle-confirm--danger" role="group" aria-labelledby="actt-bulk-confirm-text" hidden>
					<p id="actt-bulk-confirm-text"><?php esc_html_e( 'Delete the selected terms for good? They leave the trash. This cannot be undone.', 'axle-category-tag-trash' ); ?></p>
					<div class="axle-actions">
						<button type="button" class="button axle-button--danger actt-confirm-yes"><?php esc_html_e( 'Delete selected terms for good', 'axle-category-tag-trash' ); ?></button>
						<button type="button" class="button-link actt-confirm-no"><?php esc_html_e( 'Cancel', 'axle-category-tag-trash' ); ?></button>
					</div>
				</div>
				<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Trashed terms', 'axle-category-tag-trash' ); ?>">
					<?php $table->display(); ?>
				</div>
			</form>
		<?php else : ?>
			<div class="axle-empty">
				<p><strong><?php esc_html_e( 'The trash is empty.', 'axle-category-tag-trash' ); ?></strong></p>
				<p><?php esc_html_e( 'Categories, tags and other terms you delete will show up here for a while, with everything a restore brings back. You can also merge two terms into one, and undo it from here.', 'axle-category-tag-trash' ); ?></p>
				<p>
					<a class="button" href="<?php echo esc_url( admin_url( 'edit-tags.php?taxonomy=post_tag' ) ); ?>"><?php esc_html_e( 'Go to tags', 'axle-category-tag-trash' ); ?></a>
					<a class="button" href="<?php echo esc_url( admin_url( 'edit-tags.php?taxonomy=category' ) ); ?>"><?php esc_html_e( 'Go to categories', 'axle-category-tag-trash' ); ?></a>
				</p>
			</div>
		<?php endif; ?>

		<?php
		$this->render_empty_card( $deletable );
	}

	/**
	 * Prints the danger card with Empty trash.
	 *
	 * @param int $count Number of trashed terms the user may delete.
	 */
	private function render_empty_card( int $count ): void {
		if ( ! $count ) {
			return;
		}
		?>
		<section class="axle-card axle-card--danger">
			<h2 class="axle-card__title"><?php esc_html_e( 'Empty the trash', 'axle-category-tag-trash' ); ?></h2>
			<p><?php esc_html_e( 'Deletes every term in the trash that you can manage, for good. This cannot be undone.', 'axle-category-tag-trash' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-confirm-id="actt-empty-confirm">
				<?php wp_nonce_field( self::ACTION . '_empty' ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<input type="hidden" name="task" value="empty">
				<div id="actt-empty-confirm" class="axle-confirm axle-confirm--danger" role="group" aria-labelledby="actt-empty-confirm-text" hidden>
					<p id="actt-empty-confirm-text">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of trashed terms. */
								_n( 'Delete %s term for good? This cannot be undone.', 'Delete %s terms for good? This cannot be undone.', $count, 'axle-category-tag-trash' ),
								number_format_i18n( $count )
							)
						);
						?>
					</p>
					<div class="axle-actions">
						<button type="submit" class="button axle-button--danger"><?php esc_html_e( 'Delete everything for good', 'axle-category-tag-trash' ); ?></button>
						<button type="button" class="button-link actt-confirm-no"><?php esc_html_e( 'Cancel', 'axle-category-tag-trash' ); ?></button>
					</div>
				</div>
				<button type="submit" class="button axle-button--danger actt-confirm-open"><?php esc_html_e( 'Empty trash', 'axle-category-tag-trash' ); ?></button>
			</form>
		</section>
		<?php
	}

	/**
	 * Prints a progress card for merges that are still moving posts.
	 */
	private function render_running_merges(): void {
		$jobs = array();
		foreach ( $this->merger->running() as $job_id => $job ) {
			if ( Access::can( (string) $job['taxonomy'], Access::MERGE ) ) {
				$jobs[ $job_id ] = $job;
			}
		}

		if ( ! $jobs ) {
			return;
		}
		?>
		<section class="axle-card actt-running" aria-busy="true">
			<h2 class="axle-card__title"><span class="spinner is-active actt-spinner"></span> <?php esc_html_e( 'Merging in the background', 'axle-category-tag-trash' ); ?></h2>
			<p><?php esc_html_e( 'These merges move posts a batch at a time through WP-Cron. When one finishes, the merged-away term appears in the list below with an Undo link. Reload this page to see how far they got.', 'axle-category-tag-trash' ); ?></p>
			<?php foreach ( $jobs as $job ) : ?>
				<?php
				$percent = $job['total'] > 0 ? (int) min( 100, floor( 100 * $job['moved'] / $job['total'] ) ) : 0;
				$label   = sprintf(
					/* translators: 1: source term name, 2: target term name, 3: posts moved so far, 4: posts in total. */
					__( '%1$s into %2$s: %3$s of %4$s moved', 'axle-category-tag-trash' ),
					$job['source_name'],
					$job['target_name'],
					number_format_i18n( (int) $job['moved'] ),
					number_format_i18n( (int) $job['total'] )
				);
				?>
				<p><?php echo esc_html( $label ); ?> (<?php echo esc_html( (string) $percent ); ?>%)</p>
				<div class="axle-progress" role="progressbar" aria-valuenow="<?php echo esc_attr( (string) $percent ); ?>" aria-valuemin="0" aria-valuemax="100" aria-label="<?php echo esc_attr( $label ); ?>"><span class="axle-progress__bar" style="width:<?php echo esc_attr( (string) $percent ); ?>%"></span></div>
			<?php endforeach; ?>
		</section>
		<?php
	}

	/**
	 * Prints the merge screen: pick the target, then check the preview and confirm.
	 */
	private function render_merge(): void {
		// Read-only: nothing changes until the merge form is posted with its own nonce.
		$taxonomy = Request::key( 'taxonomy' );
		$raw      = Request::ids( 'terms' );
		$target   = Request::int( 'target' );
		$search   = Request::text( 'q' );

		if ( ! $taxonomy || ! get_taxonomy( $taxonomy ) || ! Access::can( $taxonomy, Access::MERGE ) ) {
			FamilyLine::not_now();
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'You cannot merge terms of this taxonomy, or it does not exist.', 'axle-category-tag-trash' ) . '</p></div>';
			return;
		}

		$sources = array();
		foreach ( array_unique( $raw ) as $term_id ) {
			$term = get_term( $term_id, $taxonomy );
			if ( $term instanceof \WP_Term && current_user_can( 'delete_term', $term->term_id ) && ! Merger::is_default_term( $term ) && $term_id !== $target ) {
				$sources[ $term_id ] = $term;
			}
		}

		if ( ! $sources ) {
			FamilyLine::not_now();
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'There is nothing to merge. The terms are gone, are the default term, or you may not delete them.', 'axle-category-tag-trash' ) . ' <a href="' . esc_url( admin_url( 'edit-tags.php?taxonomy=' . $taxonomy ) ) . '">' . esc_html__( 'Back to the terms', 'axle-category-tag-trash' ) . '</a></p></div>';
			return;
		}

		$object = get_taxonomy( $taxonomy );
		?>
		<p class="axle-intro actt-intro">
			<?php esc_html_e( 'Merging moves every post of the terms below to the term you pick. The merged-away terms go to the trash, and Undo brings them back.', 'axle-category-tag-trash' ); ?>
		</p>

		<section class="axle-card">
			<h2 class="axle-card__title">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: taxonomy label, e.g. "Tags". */
						_n( 'Merge away (%s)', 'Merge away (%s)', count( $sources ), 'axle-category-tag-trash' ),
						$object->labels->name
					)
				);
				?>
			</h2>
			<ul class="actt-sources">
				<?php foreach ( $sources as $term ) : ?>
					<li><strong><?php echo esc_html( $term->name ); ?></strong> <code><?php echo esc_html( $term->slug ); ?></code>
						<?php
						// Every post the merge moves, drafts included, as in the preview below.
						$posts = $this->merger->object_count( $term );
						echo esc_html(
							sprintf(
								/* translators: %s: number of posts. */
								_n( '%s post', '%s posts', $posts, 'axle-category-tag-trash' ),
								number_format_i18n( $posts )
							)
						);
						?>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>

		<?php
		if ( $target ) {
			$this->render_merge_preview( $taxonomy, $sources, $target, $search );
		} else {
			$this->render_merge_picker( $taxonomy, $sources, $search );
		}
	}

	/**
	 * Step one: search for the term to merge into.
	 *
	 * @param string               $taxonomy Taxonomy name.
	 * @param array<int, \WP_Term> $sources  Terms to merge away.
	 * @param string               $search   Search text.
	 */
	private function render_merge_picker( string $taxonomy, array $sources, string $search ): void {
		/**
		 * Filters how many terms the merge screen lists as possible targets.
		 *
		 * @param int    $limit    Default 20, at most 100.
		 * @param string $taxonomy Taxonomy name.
		 */
		$limit = max( 1, min( 100, (int) apply_filters( 'axle_category_tag_trash_merge_search_limit', 20, $taxonomy ) ) );
		$found = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'search'     => $search,
				'number'     => $limit + count( $sources ),
				'orderby'    => '' === $search ? 'count' : 'name',
				'order'      => '' === $search ? 'DESC' : 'ASC',
			)
		);
		$found = is_wp_error( $found ) ? array() : array_filter(
			$found,
			static function ( $term ): bool {
				return current_user_can( 'edit_term', $term->term_id );
			}
		);
		// The sources cannot be their own target. Left out here rather than in the query, which would need an exclusion.
		$found  = array_slice(
			array_values(
				array_filter(
					$found,
					static function ( \WP_Term $term ) use ( $sources ): bool {
						return ! isset( $sources[ (int) $term->term_id ] );
					}
				)
			),
			0,
			$limit
		);
		$hidden = array(
			'page'     => self::SLUG,
			'view'     => 'merge',
			'taxonomy' => $taxonomy,
			'terms'    => implode( ',', array_keys( $sources ) ),
		);
		?>
		<section class="axle-card">
			<h2 class="axle-card__title"><?php esc_html_e( 'Merge into', 'axle-category-tag-trash' ); ?></h2>
			<form method="get" class="axle-toolbar" role="search">
				<?php foreach ( $hidden as $name => $value ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
				<?php endforeach; ?>
				<label for="actt-merge-search"><?php esc_html_e( 'Find the term to keep', 'axle-category-tag-trash' ); ?></label>
				<input type="search" id="actt-merge-search" name="q" value="<?php echo esc_attr( $search ); ?>">
				<button type="submit" class="button"><?php esc_html_e( 'Search', 'axle-category-tag-trash' ); ?></button>
			</form>

			<?php if ( ! $found ) : ?>
				<div class="axle-empty">
					<p><?php esc_html_e( 'No term matches. Try a shorter search.', 'axle-category-tag-trash' ); ?></p>
				</div>
			<?php else : ?>
				<form method="get">
					<?php foreach ( $hidden as $name => $value ) : ?>
						<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
					<?php endforeach; ?>
					<input type="hidden" name="q" value="<?php echo esc_attr( $search ); ?>">
					<fieldset>
						<legend><?php echo esc_html( '' === $search ? __( 'Most used terms', 'axle-category-tag-trash' ) : __( 'Matching terms', 'axle-category-tag-trash' ) ); ?></legend>
						<?php foreach ( $found as $index => $term ) : ?>
							<p>
								<label>
									<input type="radio" name="target" value="<?php echo esc_attr( (string) $term->term_id ); ?>" <?php checked( 0, $index ); ?>>
									<strong><?php echo esc_html( $term->name ); ?></strong> <code><?php echo esc_html( $term->slug ); ?></code>
									<span class="axle-muted">
										<?php
										echo esc_html(
											sprintf(
												/* translators: %s: number of posts. */
												_n( '%s post', '%s posts', (int) $term->count, 'axle-category-tag-trash' ),
												number_format_i18n( (int) $term->count )
											)
										);
										?>
									</span>
								</label>
							</p>
						<?php endforeach; ?>
					</fieldset>
					<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Preview the merge', 'axle-category-tag-trash' ); ?></button></p>
				</form>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Step two: what the merge will do, and the confirm step.
	 *
	 * @param string               $taxonomy Taxonomy name.
	 * @param array<int, \WP_Term> $sources  Terms to merge away.
	 * @param int                  $target   Term to merge into.
	 * @param string               $search   Search text, to go back to the list.
	 */
	private function render_merge_preview( string $taxonomy, array $sources, int $target, string $search ): void {
		$children = Request::key( 'children' );
		$previews = array();
		$errors   = array();

		foreach ( $sources as $term_id => $term ) {
			$preview = $this->merger->preview( $term_id, $target, $taxonomy, $children );
			if ( is_wp_error( $preview ) ) {
				$errors[] = $preview->get_error_message();
			} else {
				$previews[ $term_id ] = $preview;
			}
		}

		$change = self::merge_url( $taxonomy, array_keys( $sources ), 0, $search );

		if ( ! $previews ) {
			foreach ( array_unique( $errors ) as $error ) {
				FamilyLine::not_now();
				echo '<div class="notice notice-error inline"><p>' . esc_html( $error ) . '</p></div>';
			}
			echo '<p><a class="button" href="' . esc_url( $change ) . '">' . esc_html__( 'Pick another term', 'axle-category-tag-trash' ) . '</a></p>';
			return;
		}

		$first       = reset( $previews );
		$target_name = $first['target_name'];
		$moving      = array_sum( wp_list_pluck( $previews, 'moving' ) );
		$kids        = array_sum( wp_list_pluck( $previews, 'children' ) );
		$names       = wp_list_pluck( $previews, 'source_name' );
		$policy      = $first['children_policy'];
		?>
		<?php foreach ( array_unique( $errors ) as $error ) : ?>
			<div class="notice notice-warning inline"><p><?php echo esc_html( $error ); ?></p></div>
		<?php endforeach; ?>

		<section class="axle-card">
			<h2 class="axle-card__title"><?php esc_html_e( 'What will change', 'axle-category-tag-trash' ); ?></h2>
			<div class="axle-diff">
				<del><span class="screen-reader-text"><?php esc_html_e( 'Before:', 'axle-category-tag-trash' ); ?></span> <?php echo esc_html( implode( ', ', $names ) ); ?></del>
				<ins><span class="screen-reader-text"><?php esc_html_e( 'After:', 'axle-category-tag-trash' ); ?></span> <?php echo esc_html( $target_name ); ?></ins>
			</div>
			<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Merge preview', 'axle-category-tag-trash' ); ?>">
				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Term', 'axle-category-tag-trash' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Posts', 'axle-category-tag-trash' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Already on the target', 'axle-category-tag-trash' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Posts that move', 'axle-category-tag-trash' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Child terms', 'axle-category-tag-trash' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Menu links', 'axle-category-tag-trash' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $previews as $preview ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( $preview['source_name'] ); ?></th>
								<td><?php echo esc_html( number_format_i18n( $preview['objects'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $preview['already'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $preview['moving'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $preview['children'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $preview['menu_links'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<ul class="actt-notes">
				<li><?php esc_html_e( 'The name, slug, description and meta of the term you keep do not change. The merged-away terms keep theirs in the trash for Undo.', 'axle-category-tag-trash' ); ?></li>
				<li><?php esc_html_e( 'Posts that already have both terms keep one copy of the target.', 'axle-category-tag-trash' ); ?></li>
				<li><?php esc_html_e( 'Menu links to a merged-away term point at the term you keep.', 'axle-category-tag-trash' ); ?></li>
				<?php if ( Redirects::enabled() && Redirects::supports( $taxonomy ) ) : ?>
					<li><?php esc_html_e( 'The archive address of a merged-away term redirects to the term you keep, including its feed and numbered pages.', 'axle-category-tag-trash' ); ?></li>
				<?php endif; ?>
			</ul>
		</section>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( self::ACTION . '_merge' ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<input type="hidden" name="task" value="merge">
			<input type="hidden" name="taxonomy" value="<?php echo esc_attr( $taxonomy ); ?>">
			<input type="hidden" name="terms" value="<?php echo esc_attr( implode( ',', array_keys( $previews ) ) ); ?>">
			<input type="hidden" name="target" value="<?php echo esc_attr( (string) $target ); ?>">

			<?php if ( $kids ) : ?>
				<section class="axle-card">
					<fieldset>
						<legend class="axle-card__title"><?php esc_html_e( 'Child terms', 'axle-category-tag-trash' ); ?></legend>
						<p><label><input type="radio" name="children" value="<?php echo esc_attr( Merger::CHILDREN_TARGET ); ?>" <?php checked( Merger::CHILDREN_TARGET, $policy ); ?>> <?php echo esc_html( sprintf( /* translators: %s: target term name. */ __( 'Move them under "%s"', 'axle-category-tag-trash' ), $target_name ) ); ?></label></p>
						<p><label><input type="radio" name="children" value="<?php echo esc_attr( Merger::CHILDREN_PARENT ); ?>" <?php checked( Merger::CHILDREN_PARENT, $policy ); ?>> <?php esc_html_e( 'Move them up one level, like a normal delete', 'axle-category-tag-trash' ); ?></label></p>
					</fieldset>
				</section>
			<?php endif; ?>

			<div class="axle-confirm" role="group" aria-labelledby="actt-merge-confirm-text">
				<p id="actt-merge-confirm-text">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: number of posts that move, 2: names of the terms merged away, 3: name of the term kept. */
							_n( 'This moves %1$s post from %2$s to "%3$s" and puts the old term in the trash. You can undo it from the trash.', 'This moves %1$s posts from %2$s to "%3$s" and puts the old terms in the trash. You can undo it from the trash.', max( 1, $moving ), 'axle-category-tag-trash' ),
							number_format_i18n( $moving ),
							'"' . implode( '", "', $names ) . '"',
							$target_name
						)
					);
					?>
				</p>
				<div class="axle-actions">
					<button type="submit" class="button button-primary">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: number of terms, 2: name of the term kept. */
								_n( 'Merge %1$s term into "%2$s"', 'Merge %1$s terms into "%2$s"', count( $previews ), 'axle-category-tag-trash' ),
								number_format_i18n( count( $previews ) ),
								$target_name
							)
						);
						?>
					</button>
					<a class="button" href="<?php echo esc_url( $change ); ?>"><?php esc_html_e( 'Pick another term', 'axle-category-tag-trash' ); ?></a>
					<a class="button-link" href="<?php echo esc_url( admin_url( 'edit-tags.php?taxonomy=' . $taxonomy ) ); ?>"><?php esc_html_e( 'Cancel', 'axle-category-tag-trash' ); ?></a>
				</div>
			</div>
		</form>
		<?php
	}

	/**
	 * Prints the intro, with the retention setting as a select that saves when it changes.
	 *
	 * @param int $days Current retention in days.
	 */
	private function render_intro( int $days ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			?>
			<p class="axle-intro actt-intro">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of days. */
						_n( 'Deleted categories, tags and other terms are kept here for %d day, then deleted for good.', 'Deleted categories, tags and other terms are kept here for %d days, then deleted for good.', $days, 'axle-category-tag-trash' ),
						$days
					)
				);
				?>
			</p>
			<?php
			return;
		}
		?>
		<p class="axle-intro actt-intro"><?php esc_html_e( 'Deleted categories, tags and other terms are kept here, then deleted for good.', 'axle-category-tag-trash' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="actt-retention" id="actt-retention-form">
			<?php wp_nonce_field( self::ACTION . '_settings' ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<input type="hidden" name="task" value="settings">
			<label for="actt-retention"><?php esc_html_e( 'Keep deleted terms for', 'axle-category-tag-trash' ); ?></label>
			<select id="actt-retention" name="retention_days" aria-describedby="actt-retention-note">
				<?php foreach ( Settings::retention_choices() as $option ) : ?>
					<option value="<?php echo esc_attr( (string) $option ); ?>" <?php selected( $days, $option ); ?>>
						<?php
						/* translators: %d: number of days. */
						echo esc_html( sprintf( _n( '%d day', '%d days', $option, 'axle-category-tag-trash' ), $option ) );
						?>
					</option>
				<?php endforeach; ?>
			</select>
			<span class="description" id="actt-retention-note"><?php esc_html_e( 'Saves when you change it.', 'axle-category-tag-trash' ); ?></span>
			<noscript><button type="submit" class="button"><?php esc_html_e( 'Save', 'axle-category-tag-trash' ); ?></button></noscript>
		</form>
		<?php
	}

	/**
	 * Prints the screen that redirects the old address of one trashed term.
	 */
	private function render_redirect_old(): void {
		// Read-only: the form below has its own nonce.
		$item_id  = Request::int( 'item' );
		$snapshot = $item_id ? $this->trash->get( $item_id ) : null;
		$back     = admin_url( 'tools.php?page=' . self::SLUG );

		$this->render_notices();

		// The same answer for a missing item and for a taxonomy this user may not change, so nothing about the term leaks.
		if ( ! $snapshot || ! Access::can( $snapshot->taxonomy, Access::REDIRECTS ) || '' === $snapshot->path ) {
			?>
			<div class="axle-empty">
				<p><strong><?php esc_html_e( 'This old address cannot be redirected.', 'axle-category-tag-trash' ); ?></strong></p>
				<p><?php esc_html_e( 'The term may be gone from the trash, its address may not be known, or you may not be allowed to add redirects for it.', 'axle-category-tag-trash' ); ?></p>
				<p><a class="button" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Back to the trash', 'axle-category-tag-trash' ); ?></a></p>
			</div>
			<?php
			return;
		}

		$stats = OldAddresses::stats( $item_id, $snapshot );

		/** This filter is documented in src/Admin/RedirectsTab.php */
		$limit = max( 1, (int) apply_filters( 'axle_category_tag_trash_redirect_choices_limit', 200, $snapshot->taxonomy ) );
		?>
		<section class="axle-card actt-redirect-old">
			<h2 class="axle-card__title">
				<?php
				/* translators: %s: term name. */
				echo esc_html( sprintf( __( 'Redirect the old address of "%s"', 'axle-category-tag-trash' ), $snapshot->name ) );
				?>
			</h2>
			<p>
				<?php esc_html_e( 'Old address:', 'axle-category-tag-trash' ); ?>
				<code><?php echo esc_html( '/' . $snapshot->path . '/' ); ?></code>
				<?php if ( $stats && $stats['week'] ) : ?>
					<span class="axle-muted">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of visits. */
								_n( 'Visited %s time this week.', 'Visited %s times this week.', $stats['week'], 'axle-category-tag-trash' ),
								number_format_i18n( $stats['week'] )
							)
						);
						?>
					</span>
				<?php endif; ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::ACTION . '_old_redirect' ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<input type="hidden" name="task" value="old_redirect">
				<input type="hidden" name="item" value="<?php echo esc_attr( (string) $item_id ); ?>">
				<fieldset class="actt-redirect-old__choice">
					<legend><?php esc_html_e( 'Send visitors to', 'axle-category-tag-trash' ); ?></legend>
					<p>
						<input type="radio" name="target_type" id="actt-target-term" value="term" checked>
						<label for="actt-target-term"><?php esc_html_e( 'Another term', 'axle-category-tag-trash' ); ?></label>
						<br>
						<label class="screen-reader-text" for="actt-target-term-id"><?php esc_html_e( 'Term to send visitors to', 'axle-category-tag-trash' ); ?></label>
						<?php
						wp_dropdown_categories(
							array(
								'taxonomy'          => $snapshot->taxonomy,
								'name'              => 'target_term',
								'id'                => 'actt-target-term-id',
								'hide_empty'        => 0,
								'hierarchical'      => is_taxonomy_hierarchical( $snapshot->taxonomy ),
								'orderby'           => 'name',
								'number'            => $limit,
								'show_option_none'  => __( 'Pick a term', 'axle-category-tag-trash' ),
								'option_none_value' => '0',
							)
						);
						?>
					</p>
					<p>
						<input type="radio" name="target_type" id="actt-target-url" value="url">
						<label for="actt-target-url"><?php esc_html_e( 'An address on this site', 'axle-category-tag-trash' ); ?></label>
						<br>
						<label class="screen-reader-text" for="actt-target-url-text"><?php esc_html_e( 'Address to send visitors to', 'axle-category-tag-trash' ); ?></label>
						<input type="text" class="regular-text" name="target_url" id="actt-target-url-text" placeholder="/blog/" inputmode="url" autocomplete="off">
					</p>
				</fieldset>
				<p class="description"><?php esc_html_e( 'You can undo this right after. The redirect stops on its own if you restore the term.', 'axle-category-tag-trash' ); ?></p>
				<div class="axle-actions">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Add redirect', 'axle-category-tag-trash' ); ?></button>
					<a class="button-link" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Cancel', 'axle-category-tag-trash' ); ?></a>
				</div>
			</form>
		</section>
		<?php
	}

	/**
	 * Adds the redirect from the form, then returns to the trash with an Undo link. Called after the nonce and capability checks.
	 *
	 * @param int                  $item_id Trash item ID.
	 * @param array<string, mixed> $target  `term` or `url`.
	 */
	private function handle_old_redirect( int $item_id, array $target ): void {
		// Checks the rights for the trashed term's own taxonomy.
		$result = $this->old_addresses->redirect( $item_id, $target );

		if ( is_wp_error( $result ) ) {
			if ( 403 === ( $result->get_error_data()['status'] ?? 0 ) ) {
				wp_die( esc_html( $result->get_error_message() ), 403 );
			}

			wp_safe_redirect(
				add_query_arg(
					array(
						'view' => 'redirect-old',
						'item' => $item_id,
					) + Messages::stash( array(), array( $result->get_error_message() ) ),
					admin_url( 'tools.php?page=' . self::SLUG )
				)
			);
			exit;
		}

		wp_safe_redirect( add_query_arg( 'actt_old_redirect', md5( $result['path'] ), admin_url( 'tools.php?page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Takes away a redirect that was just added from the trash. Called after the nonce and capability checks.
	 *
	 * @param string $id Redirect ID, the MD5 of its old path.
	 */
	private function handle_old_redirect_undo( string $id ): void {
		$key   = Redirects::resolve_key( $id );
		$entry = '' !== $key ? ( Redirects::all()[ $key ] ?? null ) : null;
		$args  = array( 'actt_old_redirect_undone' => '1' );

		if ( $entry && ! Access::can( $entry['taxonomy'], Access::REDIRECTS ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to remove redirects of this taxonomy.', 'axle-category-tag-trash' ), 403 );
		}

		if ( ! $entry ) {
			$args = Messages::stash( array(), array( __( 'That redirect is already gone.', 'axle-category-tag-trash' ) ) );
		} else {
			$this->redirects->remove( array( $key ) );
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'tools.php?page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Prints the result of the last action.
	 */
	private function render_notices(): void {
		// Display-only values set by our own redirect.
		// Counts and IDs only: the text of notes and errors waits in a per-user transient,
		// so a link made elsewhere cannot put its own words in a notice.
		$restored = Request::ids( 'actt_restored' );
		$deleted  = Request::int( 'actt_deleted' );
		$saved    = Request::has( 'actt_saved' );
		$notes    = Messages::take()['notes'];
		$errors   = Messages::take()['errors'];
		$merged   = Request::ids( 'actt_merged' );
		$merging  = Request::int( 'actt_merging' );
		$added    = Request::text( 'actt_old_redirect' );
		$taken    = Request::has( 'actt_old_redirect_undone' );

		// Not on an error, and not in the same moment as the restore that just worked.
		if ( $restored || $errors ) {
			FamilyLine::not_now();
		}

		if ( $this->attributes->print_notice( $notes ) ) {
			$restored = array();
			$notes    = array();
		}

		self::print_restored_notice( $restored, $notes );
		$this->print_merged_notice( $merged, $merging, $restored ? array() : $notes );

		if ( $deleted ) {
			/* translators: %d: number of terms. */
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( sprintf( _n( '%d term deleted for good.', '%d terms deleted for good.', $deleted, 'axle-category-tag-trash' ), $deleted ) ) );
		}

		$this->print_old_redirect_notice( $added );

		if ( $taken ) {
			printf( '<div class="notice notice-success is-dismissible" role="status"><p>%s</p></div>', esc_html__( 'Took the redirect away. The old address shows a 404 again.', 'axle-category-tag-trash' ) );
		}

		if ( $saved ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html__( 'Settings saved.', 'axle-category-tag-trash' ) );
		}

		foreach ( $errors as $error ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $error ) );
		}
	}

	/**
	 * Prints "Redirecting ..." with an Undo link, after a redirect was added from the trash.
	 *
	 * @param string $id Redirect ID, the MD5 of its old path.
	 */
	private function print_old_redirect_notice( string $id ): void {
		$key   = '' !== $id ? Redirects::resolve_key( $id ) : '';
		$entry = '' !== $key ? ( Redirects::all()[ $key ] ?? null ) : null;

		// Nothing is shown for a redirect of a taxonomy this user may not change.
		if ( ! $entry || ! Access::can( $entry['taxonomy'], Access::REDIRECTS ) ) {
			return;
		}

		printf(
			'<div class="notice notice-success is-dismissible actt-old-redirect" role="status"><p>%1$s <a href="%2$s" class="button button-small">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: 1: old address, 2: new address. */
					__( 'Redirecting %1$s to %2$s.', 'axle-category-tag-trash' ),
					'/' . $key . '/',
					Redirects::target_url( $key, $entry )
				)
			),
			esc_url( RedirectsTab::action_url( 'old_redirect_undo', md5( $key ) ) ),
			esc_html__( 'Undo', 'axle-category-tag-trash' )
		);
	}

	/**
	 * Prints what a merge did, with an Undo link.
	 *
	 * @param int[]    $item_ids Trash items of the terms that were merged away.
	 * @param int      $running  Merges that carry on in the background.
	 * @param string[] $notes    Notes to show under it.
	 */
	private function print_merged_notice( array $item_ids, int $running, array $notes ): void {
		$lines = array();
		$undo  = array();
		$moved = 0;

		foreach ( $item_ids as $item_id ) {
			$snapshot = $this->trash->get( $item_id );
			$merge    = $snapshot ? $this->trash->merge_info( $item_id ) : null;
			if ( ! $snapshot || ! $merge || ! $this->trash->user_can_manage( $snapshot, Access::RESTORE ) ) {
				continue;
			}
			$undo[]  = $item_id;
			$moved  += (int) $merge['moved'];
			$lines[] = sprintf( '"%s"', $snapshot->name ) . ' &rarr; ' . sprintf( '"%s"', $merge['target_name'] );
		}

		$message = '';
		if ( $undo ) {
			$message = sprintf(
				/* translators: %s: number of terms merged. */
				_n( 'Merged %s term.', 'Merged %s terms.', count( $undo ), 'axle-category-tag-trash' ),
				number_format_i18n( count( $undo ) )
			) . ' ' . sprintf(
				/* translators: %s: number of posts or other items that got the target term. */
				_n( '%s item moved.', '%s items moved.', $moved, 'axle-category-tag-trash' ),
				number_format_i18n( $moved )
			);
			/**
			 * Filters the notice shown after a merge.
			 *
			 * @param string $message Plain text of the notice.
			 * @param int[]  $item_ids Trash items of the merged-away terms.
			 * @param int    $moved    Posts that moved.
			 */
			$message = (string) apply_filters( 'axle_category_tag_trash_merged_notice', $message, $undo, $moved );
		}

		if ( ! $message && ! $running ) {
			return;
		}

		echo '<div class="notice notice-success is-dismissible actt-merged" role="status">';
		if ( $message ) {
			echo '<p>' . esc_html( $message ) . ' ' . wp_kses( implode( ', ', $lines ), array() ) . ' ';
			printf( '<a href="%s" class="button button-small">%s</a></p>', esc_url( self::action_url( 'restore', $undo ) ), esc_html__( 'Undo merge', 'axle-category-tag-trash' ) );
		}
		if ( $running ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: number of merges. */
					_n( '%s merge is big, so it carries on in the background.', '%s merges are big, so they carry on in the background.', $running, 'axle-category-tag-trash' ),
					number_format_i18n( $running )
				)
			) . '</p>';
		}
		foreach ( $notes as $note ) {
			echo '<p>' . esc_html( $note ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Prints "Restored X" with links to the restored terms, plus any notes.
	 *
	 * @param int[]    $term_ids Restored term IDs.
	 * @param string[] $notes    Notes about anything that changed.
	 */
	public static function print_restored_notice( array $term_ids, array $notes ): void {
		$links = array();
		foreach ( $term_ids as $term_id ) {
			$term = get_term( $term_id );
			if ( $term instanceof \WP_Term ) {
				$links[] = sprintf( '<a href="%s">%s</a>', esc_url( (string) get_edit_term_link( $term ) ), esc_html( $term->name ) );
			}
		}

		if ( ! $links ) {
			return;
		}

		echo '<div class="notice notice-success is-dismissible actt-restored"><p>';
		/* translators: %s: list of restored term names. */
		printf( esc_html__( 'Restored %s.', 'axle-category-tag-trash' ), wp_kses( implode( ', ', $links ), array( 'a' => array( 'href' => array() ) ) ) );
		echo '</p>';
		foreach ( $notes as $note ) {
			echo '<p>' . esc_html( $note ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Runs list table bulk actions, then redirects to a clean URL.
	 */
	public function handle_bulk_action(): void {
		// Which bulk action was picked, if any. Nothing changes before the nonce check below.
		$action = Request::key( 'action' );
		if ( ! in_array( $action, array( 'restore', 'delete' ), true ) ) {
			$action = Request::key( 'action2' );
		}

		if ( ! in_array( $action, array( 'restore', 'delete' ), true ) ) {
			return;
		}

		check_admin_referer( 'bulk-axle_category_tag_trash_items' );

		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to use Category & Tag Trash.', 'axle-category-tag-trash' ), 403 );
		}

		$item_ids = isset( $_GET['items'] ) ? array_map( 'absint', (array) wp_unslash( $_GET['items'] ) ) : array();

		// run() checks the rights for each item's own taxonomy.
		$this->run( $action, $item_ids, admin_url( 'tools.php?page=' . self::SLUG ) );
	}

	/**
	 * Handles row actions, Undo links, Empty trash, merges, redirects and the retention setting.
	 *
	 * The nonce is checked first, then the capability for the screen. Each task then
	 * checks the rights for the taxonomy of every term or redirect it touches.
	 */
	public function handle_action(): void {
		$task  = isset( $_REQUEST['task'] ) ? sanitize_key( wp_unslash( $_REQUEST['task'] ) ) : '';
		$items = isset( $_REQUEST['items'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['items'] ) ) : '';
		$form  = in_array( $task, array_merge( array( 'settings', 'old_redirect', 'merge', 'empty', 'attribute_restore' ), ToolsTabs::FORM_TASKS ), true );

		// A form has a nonce for its task, a link one for its task and its items.
		check_admin_referer( self::ACTION . '_' . $task . ( $form ? '' : '_' . $items ) );

		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to use Category & Tag Trash.', 'axle-category-tag-trash' ), 403 );
		}

		$back = admin_url( 'tools.php?page=' . self::SLUG );

		switch ( $task ) {
			case 'settings':
				$this->save_settings( isset( $_POST['retention_days'] ) ? absint( $_POST['retention_days'] ) : 30 );
				break;

			case 'old_redirect':
				$type = isset( $_POST['target_type'] ) ? sanitize_key( wp_unslash( $_POST['target_type'] ) ) : 'term';
				$this->handle_old_redirect(
					isset( $_POST['item'] ) ? absint( $_POST['item'] ) : 0,
					'url' === $type
						? array( 'url' => isset( $_POST['target_url'] ) ? sanitize_text_field( wp_unslash( $_POST['target_url'] ) ) : '' )
						: array( 'term' => isset( $_POST['target_term'] ) ? absint( $_POST['target_term'] ) : 0 )
				);
				break;

			case 'merge':
				$this->run_merge(
					isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : '',
					isset( $_POST['terms'] ) ? array_unique( array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['terms'] ) ) ) ) ) ) : array(),
					isset( $_POST['target'] ) ? absint( $_POST['target'] ) : 0,
					isset( $_POST['children'] ) ? sanitize_key( wp_unslash( $_POST['children'] ) ) : '',
					$back
				);
				break;

			case 'empty':
				$this->empty_trash( $back );
				break;

			case 'attribute_restore':
				$this->attributes->handle( $back );
				break;

			case 'cleanup':
			case 'dup_merge':
			case 'dup_guard':
			case 'move':
			case 'move_undo':
			case 'checkpoint_save':
			case 'checkpoint_restore':
			case 'checkpoint_delete':
				$this->tools->handle( $task, $items );
				break;

			case 'old_redirect_undo':
				$this->handle_old_redirect_undo( $items );
				break;

			case 'redirect_remove':
			case 'redirect_undo':
				$this->redirects_tab->handle( $task, $items );
				break;

			case 'undo':
				// Undo after a bulk delete on a term screen: the link names a batch kept for this user.
				$batch = self::batch( get_current_user_id(), $items );
				if ( ! $batch ) {
					wp_safe_redirect( add_query_arg( Messages::stash( array(), array( __( 'This Undo link has expired. Restore the terms from the trash instead.', 'axle-category-tag-trash' ) ) ), $back ) );
					exit;
				}
				$task  = 'restore';
				$items = implode( ',', $batch );
				break;
		}

		if ( isset( $_REQUEST['back'] ) ) {
			$back = wp_validate_redirect( esc_url_raw( wp_unslash( $_REQUEST['back'] ) ), $back );
		}

		// Restore and delete. run() checks the rights for each item's own taxonomy.
		$this->run( $task, array_map( 'absint', explode( ',', $items ) ), $back );
	}

	/**
	 * Saves the retention setting. Called after the nonce and capability checks.
	 *
	 * @param int $days Days to keep deleted terms.
	 */
	private function save_settings( int $days ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change this setting.', 'axle-category-tag-trash' ), 403 );
		}

		$this->trash->settings()->set_retention_days( $days );
		wp_safe_redirect( add_query_arg( 'actt_saved', '1', admin_url( 'tools.php?page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Empties the trash of what the user may delete. Called after the nonce and capability checks.
	 *
	 * @param string $back The trash screen.
	 */
	private function empty_trash( string $back ): void {
		// Only taxonomies the user may delete from. A user who may delete from all of them
		// also lets the rest go in the background.
		$allowed = $this->trash->accessible_taxonomies( Access::DELETE );
		$all     = count( $allowed ) === count( $this->trash->count_by_taxonomy() ) && current_user_can( 'manage_options' );
		$result  = $this->purger->empty_trash( 200, $all ? null : $allowed );
		$args    = array( 'actt_deleted' => $result['deleted'] );
		$notes   = array();
		if ( $result['remaining'] && ! $all ) {
			$notes[] = __( 'Some terms are left because you cannot delete them. Empty the trash again to delete the rest of what you may.', 'axle-category-tag-trash' );
		}
		if ( $result['remaining'] && $all ) {
			$notes[] = sprintf(
				/* translators: %s: number of trashed terms. */
				_n( 'The last %s term is being deleted in the background.', 'The other %s terms are being deleted in the background.', $result['remaining'], 'axle-category-tag-trash' ),
				number_format_i18n( $result['remaining'] )
			);
		}
		wp_safe_redirect( add_query_arg( array_filter( $args ) + Messages::stash( $notes ), $back ) );
		exit;
	}

	/**
	 * Merges the posted terms into the posted target, then redirects with the result.
	 * Called after the nonce and capability checks. The merge checks the taxonomy and both terms.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param int[]  $sources  Terms to merge away.
	 * @param int    $target   Term to merge into.
	 * @param string $children Child term handling.
	 * @param string $back     The trash screen.
	 */
	private function run_merge( string $taxonomy, array $sources, int $target, string $children, string $back ): void {
		$merged  = array();
		$errors  = array();
		$notes   = array();
		$running = 0;

		$this->merger->share_request_budget();
		foreach ( $sources as $source_id ) {
			if ( $source_id === $target ) {
				continue;
			}

			$result = $this->merger->merge( $source_id, $target, $taxonomy, array( 'children' => $children ) );
			if ( is_wp_error( $result ) ) {
				$errors[] = $result->get_error_message();
				continue;
			}

			$notes = array_merge( $notes, $result['notes'] );
			if ( $result['done'] && $result['item_id'] ) {
				$merged[] = $result['item_id'];
			} elseif ( ! $result['done'] ) {
				++$running;
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array_filter(
					array(
						'actt_merged'  => implode( ',', $merged ),
						'actt_merging' => $running,
					)
				) + Messages::stash( $notes, $errors ),
				$back
			)
		);
		exit;
	}

	/**
	 * Restores or deletes items, then redirects with the result.
	 *
	 * @param string $task     restore or delete.
	 * @param int[]  $item_ids Trash item IDs.
	 * @param string $back     URL to return to.
	 */
	private function run( string $task, array $item_ids, string $back ): void {
		$args       = array();
		$attributes = array();
		foreach ( $item_ids as $key => $item_id ) {
			if ( $this->trash->attribute( $item_id ) ) {
				$attributes[] = $item_id;
				unset( $item_ids[ $key ] );
			}
		}

		if ( 'restore' === $task && $attributes ) {
			$this->attributes->run( $attributes, array_values( $item_ids ), $back );
		}

		if ( 'restore' === $task ) {
			// A big batch (Undo after deleting hundreds of terms) finishes in the background.
			$result = $this->restorer->restore_many( $item_ids, Restorer::items_now() );
			$notes  = $result['notes'];
			if ( $result['queued'] ) {
				$notes[] = sprintf(
					/* translators: %s: number of terms. */
					_n( 'The other %s term is being restored in the background.', 'The other %s terms are being restored in the background.', $result['queued'], 'axle-category-tag-trash' ),
					number_format_i18n( $result['queued'] )
				);
			}
			$args = array( 'actt_restored' => implode( ',', $result['restored'] ) ) + Messages::stash( $notes, $result['errors'] );
		} elseif ( 'delete' === $task ) {
			$deleted = 0;
			foreach ( $item_ids as $item_id ) {
				$snapshot = $this->trash->get( $item_id );
				if ( $snapshot && $this->trash->user_can_manage( $snapshot, Access::DELETE ) ) {
					$deleted += (int) $this->trash->delete( $item_id );
				}
			}
			foreach ( $attributes as $item_id ) {
				$taxonomy = $this->trash->attribute( $item_id )['taxonomy'] ?? '';
				if ( Access::can( $taxonomy, Access::DELETE ) ) {
					$deleted += (int) $this->trash->delete( $item_id );
				}
			}
			$args = array( 'actt_deleted' => $deleted );
		}

		wp_safe_redirect( add_query_arg( array_filter( $args ), $back ) );
		exit;
	}
}
