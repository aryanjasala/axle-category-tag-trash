<?php
/**
 * Restoring a deleted product attribute from the trash screen.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Admin;

use AryanX\Axle\CategoryTagTrash\Access;
use AryanX\Axle\CategoryTagTrash\Integrations\WooAttributes;
use AryanX\Axle\CategoryTagTrash\Request;
use AryanX\Axle\CategoryTagTrash\Restorer;
use AryanX\Axle\CategoryTagTrash\Service;
use AryanX\Axle\CategoryTagTrash\Trash;
use const AryanX\Axle\CategoryTagTrash\PLUGIN_FILE;
use const AryanX\Axle\CategoryTagTrash\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The preview and restore of a deleted attribute, its result notice, and the
 * line added to WooCommerce's "delete this attribute?" question.
 */
final class AttributeView implements Service {

	/**
	 * Trashed terms.
	 *
	 * @var Trash
	 */
	private Trash $trash;

	/**
	 * Restores attributes.
	 *
	 * @var WooAttributes
	 */
	private WooAttributes $attributes;

	/**
	 * Restores terms.
	 *
	 * @var Restorer
	 */
	private Restorer $restorer;

	/**
	 * Sets up the view.
	 *
	 * @param Trash         $trash      Trashed terms.
	 * @param WooAttributes $attributes Restores attributes.
	 * @param Restorer      $restorer   Restores terms.
	 */
	public function __construct( Trash $trash, WooAttributes $attributes, Restorer $restorer ) {
		$this->restorer   = $restorer;
		$this->trash      = $trash;
		$this->attributes = $attributes;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Address of the preview.
	 *
	 * @param int    $item_id  Trash item of the attribute, or 0 for terms trashed without one.
	 * @param string $taxonomy Attribute taxonomy.
	 * @return string
	 */
	public static function url( int $item_id, string $taxonomy ): string {
		$args = array(
			'page' => TrashPage::SLUG,
			'view' => 'attribute',
		);
		if ( $item_id ) {
			$args['item'] = $item_id;
		} else {
			$args['taxonomy'] = rawurlencode( $taxonomy );
		}

		return add_query_arg( $args, admin_url( 'tools.php' ) );
	}

	/**
	 * Says on Products > Attributes that a delete can be undone.
	 *
	 * @param string $hook_suffix Admin page.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( 'product_page_product_attributes' !== $hook_suffix || ! $this->trash->supports_attributes() ) {
			return;
		}

		$days = $this->trash->settings()->retention_days();
		wp_enqueue_script( 'axle-category-tag-trash-attribute-delete', plugins_url( 'assets/attribute-delete.js', PLUGIN_FILE ), array(), VERSION, true );
		wp_localize_script(
			'axle-category-tag-trash-attribute-delete',
			'axleCategoryTagTrashAttribute',
			array(
				/* translators: %d: number of days. */
				'note' => sprintf( _n( 'You can restore it for %d day, under Tools > Category & Tag Trash.', 'You can restore it for %d days, under Tools > Category & Tag Trash.', $days, 'axle-category-tag-trash' ), $days ),
			)
		);
	}

	/**
	 * Prints what a restore brings back, with the button that does it.
	 */
	public function render(): void {
		// Read-only: the form below has its own nonce.
		$item_id  = Request::int( 'item' );
		$taxonomy = Access::taxonomy_name( Request::text( 'taxonomy' ) );
		$back     = admin_url( 'tools.php?page=' . TrashPage::SLUG );

		$attribute = $item_id ? $this->trash->attribute( $item_id ) : null;
		$children  = array();
		if ( $attribute ) {
			$taxonomy = $attribute['taxonomy'];
		}

		// The same answer for a missing item and for one this user may not see, so nothing leaks.
		if ( 0 === strpos( $taxonomy, 'pa_' ) && Access::can( $taxonomy, Access::LIST ) ) {
			if ( $attribute ) {
				$children = $this->trash->children( $item_id );
			} elseif ( ! $item_id ) {
				$children  = $this->attributes->orphans( $taxonomy );
				$attribute = $children ? WooAttributes::orphan_attribute( $taxonomy ) : null;
			}
		} else {
			$attribute = null;
		}

		if ( ! $attribute ) {
			?>
			<div class="axle-empty">
				<p><strong><?php esc_html_e( 'There is nothing to restore here.', 'axle-category-tag-trash' ); ?></strong></p>
				<p><a class="button" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Back to the trash', 'axle-category-tag-trash' ); ?></a></p>
			</div>
			<?php
			return;
		}

		$preview = $this->attributes->preview( $attribute, $children, $item_id ? (int) get_post_time( 'U', true, $item_id ) : 0 );
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		$products = current_user_can( 'edit_products' );
		$can      = WooAttributes::active() && WooAttributes::user_can_restore( $taxonomy );
		?>
		<section class="axle-card actt-attribute">
			<h2 class="axle-card__title">
				<?php
				echo esc_html(
					$item_id
						/* translators: %s: attribute name. */
						? sprintf( __( 'Restore the "%s" attribute', 'axle-category-tag-trash' ), $attribute['label'] )
						/* translators: %s: attribute slug. */
						: sprintf( __( 'Create the "%s" attribute again', 'axle-category-tag-trash' ), $attribute['slug'] )
				);
				?>
			</h2>
			<p class="actt-attribute__counts">
				<?php
				/* translators: %s: number of terms. */
				echo esc_html( sprintf( _n( 'Brings back %s term.', 'Brings back %s terms.', $preview['terms'], 'axle-category-tag-trash' ), number_format_i18n( $preview['terms'] ) ) );
				if ( $products ) {
					echo ' ';
					/* translators: %s: number of products. */
					echo esc_html( sprintf( _n( 'They were on %s product.', 'They were on %s products.', $preview['products'], 'axle-category-tag-trash' ), number_format_i18n( $preview['products'] ) ) );
				}
				?>
			</p>
			<?php if ( ! $item_id ) : ?>
				<?php /* translators: %s: attribute slug. */ ?>
				<p><?php echo esc_html( sprintf( __( 'Its name and settings were not kept. It is created as "%s", a Select attribute without archives. You can change that under Products > Attributes.', 'axle-category-tag-trash' ), $attribute['slug'] ) ); ?></p>
			<?php endif; ?>
			<?php if ( $preview['existing'] ) : ?>
				<?php /* translators: %s: attribute slug. */ ?>
				<p><?php echo esc_html( sprintf( __( 'An attribute with the slug "%s" exists now. Its settings stay as they are.', 'axle-category-tag-trash' ), $attribute['slug'] ) ); ?></p>
				<?php if ( $preview['matching'] ) : ?>
					<?php /* translators: %s: list of term names. */ ?>
					<p><?php echo esc_html( sprintf( __( 'These terms are there already. Their products get the existing term, and nothing is added twice: %s.', 'axle-category-tag-trash' ), implode( ', ', array_slice( $preview['matching'], 0, 50 ) ) ) ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
			<?php
			if ( $products && $preview['edited'] ) {
				$this->print_edited( $preview['edited'] );
			}
			?>
			<?php if ( ! WooAttributes::active() ) : ?>
				<p class="axle-badge axle-badge--warning"><?php esc_html_e( 'Turn WooCommerce on to restore a product attribute.', 'axle-category-tag-trash' ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( TrashPage::ACTION . '_attribute_restore' ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( TrashPage::ACTION ); ?>">
				<input type="hidden" name="task" value="attribute_restore">
				<input type="hidden" name="item" value="<?php echo esc_attr( (string) $item_id ); ?>">
				<input type="hidden" name="taxonomy" value="<?php echo esc_attr( $taxonomy ); ?>">
				<input type="hidden" name="into" value="<?php echo $preview['existing'] ? '1' : ''; ?>">
				<div class="axle-actions">
					<?php if ( $can ) : ?>
						<button type="submit" class="button button-primary">
							<?php
							if ( $preview['existing'] ) {
								esc_html_e( 'Restore the terms into the existing attribute', 'axle-category-tag-trash' );
							} elseif ( $item_id ) {
								esc_html_e( 'Restore the attribute', 'axle-category-tag-trash' );
							} else {
								esc_html_e( 'Create the attribute and restore', 'axle-category-tag-trash' );
							}
							?>
						</button>
					<?php endif; ?>
					<a class="button-link" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Cancel', 'axle-category-tag-trash' ); ?></a>
				</div>
			</form>
		</section>
		<?php
	}

	/**
	 * Prints the products that need the attribute added again, with links.
	 *
	 * @param int[] $ids Product IDs.
	 */
	private function print_edited( array $ids ): void {
		echo '<p class="actt-edited">' . esc_html( WooAttributes::edited_note( count( $ids ) ) ) . '</p>';
		echo '<ul class="ul-disc">';
		foreach ( array_slice( $ids, 0, 20 ) as $id ) {
			if ( current_user_can( 'edit_post', $id ) ) {
				echo '<li><a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a></li>';
			}
		}
		echo '</ul>';
	}

	/**
	 * Restores from the preview's form. Called after the nonce and capability checks.
	 *
	 * @param string $back The trash screen.
	 */
	public function handle( string $back ): void {
		// The caller checked the nonce.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$item_id  = isset( $_POST['item'] ) ? absint( $_POST['item'] ) : 0;
		$taxonomy = isset( $_POST['taxonomy'] ) ? Access::taxonomy_name( sanitize_text_field( wp_unslash( $_POST['taxonomy'] ) ) ) : '';
		$into     = ! empty( $_POST['into'] );
		// phpcs:enable

		if ( $item_id ) {
			$taxonomy = $this->trash->attribute( $item_id )['taxonomy'] ?? '';
		}
		if ( ! WooAttributes::user_can_restore( $taxonomy ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to restore this attribute.', 'axle-category-tag-trash' ), 403 );
		}

		$result = $item_id ? $this->attributes->restore( $item_id, $into ) : $this->attributes->restore_orphans( $taxonomy );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg( Messages::stash( array(), array( $result->get_error_message() ) ), self::url( $item_id, $taxonomy ) ) );
			exit;
		}

		$this->finish( array( $result ), array( $taxonomy ), $back );
	}

	/**
	 * Restores several attributes, and any terms picked with them. Called after the nonce and capability checks.
	 *
	 * @param int[]  $attribute_ids Trash items of attributes.
	 * @param int[]  $item_ids      Trash items of terms.
	 * @param string $back          Where to return.
	 */
	public function run( array $attribute_ids, array $item_ids, string $back ): void {
		$results    = array();
		$taxonomies = array();
		$errors     = array();

		foreach ( $attribute_ids as $item_id ) {
			$taxonomy = $this->trash->attribute( $item_id )['taxonomy'] ?? '';
			if ( ! WooAttributes::user_can_restore( $taxonomy ) ) {
				$errors[] = __( 'Sorry, you are not allowed to restore this attribute.', 'axle-category-tag-trash' );
				continue;
			}
			$result = $this->attributes->restore( $item_id );
			if ( is_wp_error( $result ) ) {
				$errors[] = $result->get_error_message();
				continue;
			}
			$results[]    = $result;
			$taxonomies[] = $taxonomy;
		}

		if ( $item_ids ) {
			$results[] = $this->restorer->restore_many( $item_ids, Restorer::items_now() );
		}

		$this->finish( $results, $taxonomies, $back, $errors );
	}

	/**
	 * Redirects with the result of one or more restores.
	 *
	 * @param array[]  $results    Results of WooAttributes or Restorer::restore_many().
	 * @param string[] $taxonomies Restored attribute taxonomies.
	 * @param string   $back       Where to return.
	 * @param string[] $errors     Errors so far.
	 */
	private function finish( array $results, array $taxonomies, string $back, array $errors = array() ): void {
		$restored = array();
		$notes    = array();
		$edited   = array();
		$queued   = 0;
		foreach ( $results as $result ) {
			$restored = array_merge( $restored, $result['restored'] );
			$notes    = array_merge( $notes, $result['notes'] );
			$errors   = array_merge( $errors, $result['errors'] );
			$edited   = array_merge( $edited, $result['edited'] ?? array() );
			$queued  += $result['queued'];
		}

		if ( $queued ) {
			$notes[] = sprintf(
				/* translators: %s: number of terms. */
				_n( 'The other %s term is being restored in the background.', 'The other %s terms are being restored in the background.', $queued, 'axle-category-tag-trash' ),
				number_format_i18n( $queued )
			);
		}
		if ( $edited ) {
			set_transient( 'axle_category_tag_trash_edited_' . get_current_user_id(), $edited, 5 * MINUTE_IN_SECONDS );
		}

		$args = array_filter(
			array(
				'actt_restored'  => implode( ',', $restored ),
				'actt_attribute' => $taxonomies ? rawurlencode( implode( ',', $taxonomies ) ) : '',
			)
		);
		wp_safe_redirect( add_query_arg( $args + Messages::stash( $notes, $errors ), $back ) );
		exit;
	}

	/**
	 * Prints "Restored the Colour attribute", after an attribute restore.
	 *
	 * @param string[] $notes Notes to show under it.
	 * @return bool Whether it printed, and so showed the notes.
	 */
	public function print_notice( array $notes ): bool {
		$links = array();
		foreach ( array_filter( explode( ',', Request::text( 'actt_attribute' ) ) ) as $taxonomy ) {
			$object = get_taxonomy( $taxonomy );
			if ( $object && 0 === strpos( $taxonomy, 'pa_' ) && Access::can( $taxonomy, Access::LIST ) ) {
				$links[] = sprintf(
					'<a href="%s">%s</a>',
					esc_url( admin_url( 'edit-tags.php?post_type=product&taxonomy=' . rawurlencode( $taxonomy ) ) ),
					esc_html( $object->labels->singular_name )
				);
			}
		}

		if ( ! $links ) {
			return false;
		}

		echo '<div class="notice notice-success is-dismissible actt-restored-attribute" role="status"><p>';
		/* translators: %s: list of attribute names. */
		printf( esc_html__( 'Restored the attribute %s with its terms.', 'axle-category-tag-trash' ), wp_kses( implode( ', ', $links ), array( 'a' => array( 'href' => array() ) ) ) );
		echo '</p>';
		foreach ( $notes as $note ) {
			echo '<p>' . esc_html( $note ) . '</p>';
		}

		$key    = 'axle_category_tag_trash_edited_' . get_current_user_id();
		$edited = get_transient( $key );
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		if ( is_array( $edited ) && current_user_can( 'edit_products' ) ) {
			delete_transient( $key );
			echo '<ul class="ul-disc">';
			foreach ( $edited as $id ) {
				if ( current_user_can( 'edit_post', (int) $id ) ) {
					echo '<li><a href="' . esc_url( (string) get_edit_post_link( (int) $id ) ) . '">' . esc_html( get_the_title( (int) $id ) ) . '</a></li>';
				}
			}
			echo '</ul>';
		}
		echo '</div>';

		return true;
	}
}
