<?php
/**
 * The Clean up, Duplicates and Move tabs.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Admin;

use AryanX\Axle\CategoryTagTrash\Access;
use AryanX\Axle\CategoryTagTrash\Checkpoints;
use AryanX\Axle\CategoryTagTrash\Cleanup;
use AryanX\Axle\CategoryTagTrash\Duplicates;
use AryanX\Axle\CategoryTagTrash\Mover;
use AryanX\Axle\CategoryTagTrash\References;
use AryanX\Axle\CategoryTagTrash\Request;
use AryanX\Axle\CategoryTagTrash\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Three bulk tools that each end in one Undo.
 *
 * Every screen is read-only. A change only happens from a form that carries its own
 * nonce, which TrashPage checks together with the plugin capability before it hands
 * the task to handle().
 */
final class ToolsTabs {

	public const VIEWS = array( 'cleanup', 'duplicates', 'move', 'checkpoints' );

	/**
	 * Tasks that are forms, with a nonce for the task alone.
	 */
	public const FORM_TASKS = array( 'cleanup', 'dup_merge', 'dup_guard', 'move', 'checkpoint_save', 'checkpoint_restore', 'checkpoint_delete' );

	/**
	 * Tasks that are links, with a nonce for the task and the move ID.
	 */
	public const LINK_TASKS = array( 'move_undo' );

	/**
	 * Cleaning up.
	 *
	 * @var Cleanup
	 */
	private Cleanup $cleanup;

	/**
	 * Duplicates.
	 *
	 * @var Duplicates
	 */
	private Duplicates $duplicates;

	/**
	 * Moving.
	 *
	 * @var Mover
	 */
	private Mover $mover;

	/**
	 * The Checkpoints tab.
	 *
	 * @var CheckpointsTab
	 */
	private CheckpointsTab $checkpoints_tab;

	/**
	 * Sets up the tabs.
	 *
	 * @param Cleanup     $cleanup    Clean-up logic.
	 * @param Duplicates  $duplicates Duplicate logic.
	 * @param Mover       $mover       Move logic.
	 * @param Checkpoints $checkpoints Checkpoint logic.
	 */
	public function __construct( Cleanup $cleanup, Duplicates $duplicates, Mover $mover, Checkpoints $checkpoints ) {
		$this->checkpoints_tab = new CheckpointsTab( $checkpoints );
		$this->cleanup         = $cleanup;
		$this->duplicates      = $duplicates;
		$this->mover           = $mover;
	}

	/**
	 * URL of a tab.
	 *
	 * @param string                    $view cleanup, duplicates, move or checkpoints.
	 * @param array<string, string|int> $args Extra query arguments.
	 * @return string
	 */
	public static function url( string $view, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'view' => $view ), $args ), admin_url( 'tools.php?page=' . TrashPage::SLUG ) );
	}

	/**
	 * Prints a tab.
	 *
	 * @param string $view cleanup, duplicates or move.
	 */
	public function render( string $view ): void {
		$this->print_notices();

		if ( 'cleanup' === $view ) {
			$this->render_cleanup();
		} elseif ( 'duplicates' === $view ) {
			$this->render_duplicates();
		} elseif ( 'checkpoints' === $view ) {
			$this->checkpoints_tab->render();
		} else {
			$this->render_move();
		}
	}

	/**
	 * Taxonomies with a screen in the admin that the current user may use for a kind of access.
	 *
	 * @param string $context Access context.
	 * @return \WP_Taxonomy[]
	 */
	private function taxonomies( string $context ): array {
		$list = array();
		foreach ( get_taxonomies( array( 'show_ui' => true ), 'objects' ) as $name => $object ) {
			if ( Access::can( (string) $name, $context ) ) {
				$list[ (string) $name ] = $object;
			}
		}

		return $list;
	}

	/**
	 * Prints a taxonomy select.
	 *
	 * @param string         $id       Field name and ID.
	 * @param string         $selected Selected taxonomy.
	 * @param \WP_Taxonomy[] $options  Taxonomies.
	 * @param string         $label    Label text.
	 */
	private function taxonomy_select( string $id, string $selected, array $options, string $label ): void {
		echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label> ';
		echo '<select name="' . esc_attr( $id ) . '" id="' . esc_attr( $id ) . '">';
		foreach ( $options as $name => $object ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $name ), selected( $selected, $name, false ), esc_html( $object->labels->name ) );
		}
		echo '</select>';
	}

	/**
	 * Opens a form that posts a task.
	 *
	 * @param string $task Task name; the nonce is for the task.
	 */
	private function open_form( string $task ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( TrashPage::ACTION . '_' . $task );
		echo '<input type="hidden" name="action" value="' . esc_attr( TrashPage::ACTION ) . '">';
		echo '<input type="hidden" name="task" value="' . esc_attr( $task ) . '">';
	}

	/**
	 * Opens a form that only changes what the tab shows.
	 *
	 * @param string $view Tab.
	 */
	private function open_view_form( string $view ): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'tools.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( TrashPage::SLUG ) . '">';
		echo '<input type="hidden" name="view" value="' . esc_attr( $view ) . '">';
	}

	/**
	 * Prints the message that says a taxonomy cannot be used.
	 *
	 * @param string $text Message.
	 */
	private function print_empty( string $text ): void {
		echo '<div class="axle-empty"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Notices after a task: counts and keys only, text comes from a per-user transient.
	 */
	private function print_notices(): void {
		$messages = Messages::take();
		$cleaned  = Request::int( 'actt_cleaned' );
		$left     = Request::int( 'actt_left' );
		$undo     = Request::key( 'actt_undo' );
		$moved    = Request::int( 'actt_moved' );
		$move_id  = Request::key( 'actt_move' );
		$merged   = Request::int( 'actt_dupes' );

		if ( $cleaned ) {
			echo '<div class="notice notice-success is-dismissible" role="status"><p>';
			echo esc_html(
				sprintf(
					/* translators: %s: number of terms. */
					_n( '%s unused term went to the trash.', '%s unused terms went to the trash.', $cleaned, 'axle-category-tag-trash' ),
					number_format_i18n( $cleaned )
				)
			);
			if ( $left ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: %s: number of terms. */
						_n( '%s more is left. Run the clean-up again.', '%s more are left. Run the clean-up again.', $left, 'axle-category-tag-trash' ),
						number_format_i18n( $left )
					)
				);
			}
			if ( '' !== $undo ) {
				echo ' <a href="' . esc_url( TrashPage::undo_url( $undo ) ) . '">' . esc_html__( 'Undo', 'axle-category-tag-trash' ) . '</a>';
			}
			echo '</p></div>';
		}

		if ( $merged ) {
			echo '<div class="notice notice-success is-dismissible" role="status"><p>';
			echo esc_html(
				sprintf(
					/* translators: %s: number of terms. */
					_n( '%s duplicate was merged and went to the trash.', '%s duplicates were merged and went to the trash.', $merged, 'axle-category-tag-trash' ),
					number_format_i18n( $merged )
				)
			);
			if ( '' !== $undo ) {
				echo ' <a href="' . esc_url( TrashPage::undo_url( $undo ) ) . '">' . esc_html__( 'Undo', 'axle-category-tag-trash' ) . '</a>';
			}
			echo '</p></div>';
		}

		if ( $moved ) {
			echo '<div class="notice notice-success is-dismissible" role="status"><p>';
			echo esc_html(
				sprintf(
					/* translators: %s: number of terms. */
					_n( '%s term moved. Its old address redirects to the new one.', '%s terms moved. Their old addresses redirect to the new ones.', $moved, 'axle-category-tag-trash' ),
					number_format_i18n( $moved )
				)
			);
			if ( '' !== $move_id && Mover::record( $move_id ) ) {
				echo ' <a href="' . esc_url( self::undo_move_url( $move_id ) ) . '">' . esc_html__( 'Undo', 'axle-category-tag-trash' ) . '</a>';
			}
			echo '</p></div>';
		}

		if ( Request::has( 'actt_move_undone' ) ) {
			echo '<div class="notice notice-success is-dismissible" role="status"><p>' . esc_html__( 'The move was undone. The terms are back where they were.', 'axle-category-tag-trash' ) . '</p></div>';
		}

		if ( Request::has( 'actt_guard_saved' ) ) {
			echo '<div class="notice notice-success is-dismissible" role="status"><p>' . esc_html__( 'Setting saved.', 'axle-category-tag-trash' ) . '</p></div>';
		}

		foreach ( $messages['notes'] as $note ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( $note ) . '</p></div>';
		}
		// Not beside an error, nor on the page that reports what was just done.
		if ( $messages['errors'] || $messages['notes'] ) {
			FamilyLine::not_now();
		}
		foreach ( $messages['errors'] as $error ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $error ) . '</p></div>';
		}
	}

	/**
	 * URL that undoes a move.
	 *
	 * @param string $id Move ID.
	 * @return string
	 */
	public static function undo_move_url( string $id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => TrashPage::ACTION,
					'task'   => 'move_undo',
					'items'  => $id,
				),
				admin_url( 'admin-post.php' )
			),
			TrashPage::ACTION . '_move_undo_' . $id
		);
	}

	/**
	 * Clean up unused terms.
	 */
	private function render_cleanup(): void {
		$options = array();
		foreach ( $this->taxonomies( Access::DELETE ) as $name => $object ) {
			if ( $this->cleanup->allowed( $name ) ) {
				$options[ $name ] = $object;
			}
		}

		?>
		<p class="axle-intro actt-intro"><?php esc_html_e( 'Delete the terms nothing uses, in one go. They go to the trash like any deleted term, and one Undo brings the whole run back. Terms in a menu, with child terms, or that an old address redirects to are kept.', 'axle-category-tag-trash' ); ?></p>
		<?php
		if ( ! $options ) {
			$this->print_empty( __( 'You cannot clean up any taxonomy here.', 'axle-category-tag-trash' ) );
			return;
		}

		$taxonomy = Request::key( 'taxonomy' );
		$taxonomy = isset( $options[ $taxonomy ] ) ? $taxonomy : (string) array_key_first( $options );
		$max      = Cleanup::max_posts( Request::int( 'max' ) );
		$found    = $this->cleanup->find( $taxonomy, $max );
		?>
		<section class="axle-card">
			<h2 class="axle-card__title"><?php esc_html_e( 'What to clean up', 'axle-category-tag-trash' ); ?></h2>
			<?php $this->open_view_form( 'cleanup' ); ?>
				<p>
					<?php $this->taxonomy_select( 'taxonomy', $taxonomy, $options, __( 'Taxonomy', 'axle-category-tag-trash' ) ); ?>
					<label for="actt-max"><?php esc_html_e( 'Terms with', 'axle-category-tag-trash' ); ?></label>
					<select name="max" id="actt-max">
						<option value="0" <?php selected( $max, 0 ); ?>><?php esc_html_e( 'no posts', 'axle-category-tag-trash' ); ?></option>
						<option value="1" <?php selected( $max, 1 ); ?>><?php esc_html_e( 'one post or none', 'axle-category-tag-trash' ); ?></option>
					</select>
					<button type="submit" class="button"><?php esc_html_e( 'Show', 'axle-category-tag-trash' ); ?></button>
				</p>
			</form>

			<?php if ( is_wp_error( $found ) || ! $found['ids'] ) : ?>
				<p><strong><?php esc_html_e( 'Nothing to clean up here.', 'axle-category-tag-trash' ); ?></strong></p>
			<?php else : ?>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of terms. */
							_n( '%s unused term found.', '%s unused terms found.', $found['total'], 'axle-category-tag-trash' ),
							number_format_i18n( $found['total'] )
						)
					);
					if ( $found['total'] > count( $found['ids'] ) ) {
						echo ' ' . esc_html(
							sprintf(
								/* translators: %s: number of terms. */
								__( 'This run deletes the first %s. Run it again for the rest.', 'axle-category-tag-trash' ),
								number_format_i18n( count( $found['ids'] ) )
							)
						);
					}
					?>
				</p>
				<p class="description"><?php esc_html_e( 'A few of them:', 'axle-category-tag-trash' ); ?></p>
				<ul class="actt-sources">
					<?php
					foreach ( array_slice( $found['ids'], 0, 10 ) as $term_id ) {
						$term = get_term( $term_id, $taxonomy );
						if ( $term instanceof \WP_Term ) {
							echo '<li><strong>' . esc_html( $term->name ) . '</strong> <code>' . esc_html( $term->slug ) . '</code></li>';
						}
					}
					?>
				</ul>
				<?php $this->open_form( 'cleanup' ); ?>
					<input type="hidden" name="taxonomy" value="<?php echo esc_attr( $taxonomy ); ?>">
					<input type="hidden" name="max" value="<?php echo esc_attr( (string) $max ); ?>">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Move these terms to the trash', 'axle-category-tag-trash' ); ?></button>
				</form>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Find and merge near-duplicates.
	 */
	private function render_duplicates(): void {
		$options = array();
		foreach ( $this->taxonomies( Access::MERGE ) as $name => $object ) {
			if ( $this->cleanup->allowed( $name ) ) {
				$options[ $name ] = $object;
			}
		}

		?>
		<p class="axle-intro actt-intro"><?php esc_html_e( 'Terms that only differ in capital letters, accents, spaces, punctuation or a plural s. Pick the one to keep in each group. The others are merged into it, and one Undo brings them all back.', 'axle-category-tag-trash' ); ?></p>
		<?php
		if ( ! $options ) {
			$this->print_empty( __( 'You cannot merge terms in any taxonomy here.', 'axle-category-tag-trash' ) );
			return;
		}

		$taxonomy = Request::key( 'taxonomy' );
		$taxonomy = isset( $options[ $taxonomy ] ) ? $taxonomy : (string) array_key_first( $options );
		$groups   = $this->duplicates->groups( $taxonomy, 50 );
		?>
		<section class="axle-card">
			<h2 class="axle-card__title"><?php esc_html_e( 'Duplicate groups', 'axle-category-tag-trash' ); ?></h2>
			<?php $this->open_view_form( 'duplicates' ); ?>
				<p>
					<?php $this->taxonomy_select( 'taxonomy', $taxonomy, $options, __( 'Taxonomy', 'axle-category-tag-trash' ) ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Show', 'axle-category-tag-trash' ); ?></button>
				</p>
			</form>

			<?php if ( ! $groups ) : ?>
				<p><strong><?php esc_html_e( 'No duplicates found.', 'axle-category-tag-trash' ); ?></strong></p>
			<?php else : ?>
				<?php $this->open_form( 'dup_merge' ); ?>
					<input type="hidden" name="taxonomy" value="<?php echo esc_attr( $taxonomy ); ?>">
					<?php foreach ( $groups as $index => $members ) : ?>
						<fieldset class="actt-dupe-group">
							<legend><?php echo esc_html( $members[0]['name'] ); ?></legend>
							<?php foreach ( $members as $position => $member ) : ?>
								<p>
									<label>
										<input type="radio" name="keep[<?php echo esc_attr( (string) $index ); ?>]" value="<?php echo esc_attr( (string) $member['id'] ); ?>" <?php checked( 0, $position ); ?>>
										<?php
										echo esc_html(
											sprintf(
												/* translators: 1: term name, 2: number of posts. */
												_n( 'Keep "%1$s" (%2$s post)', 'Keep "%1$s" (%2$s posts)', $member['count'], 'axle-category-tag-trash' ),
												$member['name'],
												number_format_i18n( $member['count'] )
											)
										);
										?>
										<code><?php echo esc_html( $member['slug'] ); ?></code>
									</label>
									<input type="hidden" name="group[<?php echo esc_attr( (string) $index ); ?>][]" value="<?php echo esc_attr( (string) $member['id'] ); ?>">
								</p>
							<?php endforeach; ?>
							<p>
								<label>
									<input type="checkbox" name="merge[<?php echo esc_attr( (string) $index ); ?>]" value="1">
									<?php esc_html_e( 'Merge this group into the one I keep', 'axle-category-tag-trash' ); ?>
								</label>
							</p>
						</fieldset>
					<?php endforeach; ?>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Merge the checked groups', 'axle-category-tag-trash' ); ?></button>
				</form>
			<?php endif; ?>
		</section>

		<section class="axle-card">
			<h2 class="axle-card__title"><?php esc_html_e( 'Stop new duplicates', 'axle-category-tag-trash' ); ?></h2>
			<?php $this->open_form( 'dup_guard' ); ?>
				<p>
					<label>
						<input type="checkbox" name="guard" value="1" <?php checked( '1', (string) get_option( Duplicates::GUARD_OPTION, '0' ) ); ?>>
						<?php esc_html_e( 'When someone adds a tag that nearly repeats an existing one, use the existing one instead.', 'axle-category-tag-trash' ); ?>
					</label>
				</p>
				<p class="description"><?php esc_html_e( 'The block editor tag field picks the existing tag. On the Tags screen the person sees which tag exists. Categories and other tree-shaped taxonomies are not checked.', 'axle-category-tag-trash' ); ?></p>
				<button type="submit" class="button"><?php esc_html_e( 'Save', 'axle-category-tag-trash' ); ?></button>
			</form>
		</section>
		<?php
	}

	/**
	 * Move terms to another taxonomy.
	 */
	private function render_move(): void {
		$sources = $this->taxonomies( Access::MERGE );
		$targets = $this->taxonomies( Access::REDIRECTS );

		?>
		<p class="axle-intro actt-intro"><?php esc_html_e( 'Turn tags into categories, or the other way round. The terms keep their posts, and the old archive address redirects to the new one. One Undo puts everything back.', 'axle-category-tag-trash' ); ?></p>
		<?php
		if ( ! $sources || count( $targets ) < 1 ) {
			$this->print_empty( __( 'You cannot move terms between taxonomies here.', 'axle-category-tag-trash' ) );
			return;
		}

		$from = Request::key( 'from' );
		$from = isset( $sources[ $from ] ) ? $from : ( isset( $sources['post_tag'] ) ? 'post_tag' : (string) array_key_first( $sources ) );
		$to   = Request::key( 'to' );
		$to   = isset( $targets[ $to ] ) && $to !== $from ? $to : '';
		if ( '' === $to ) {
			foreach ( array_keys( $targets ) as $candidate ) {
				if ( $candidate !== $from ) {
					$to = (string) $candidate;
					break;
				}
			}
		}

		$valid = '' !== $to ? $this->mover->validate( $from, $to ) : new \WP_Error( 'none', __( 'There is no other taxonomy to move to.', 'axle-category-tag-trash' ) );
		?>
		<section class="axle-card">
			<h2 class="axle-card__title"><?php esc_html_e( 'Move from and to', 'axle-category-tag-trash' ); ?></h2>
			<?php $this->open_view_form( 'move' ); ?>
				<p>
					<?php $this->taxonomy_select( 'from', $from, $sources, __( 'From', 'axle-category-tag-trash' ) ); ?>
					<?php $this->taxonomy_select( 'to', $to, $targets, __( 'To', 'axle-category-tag-trash' ) ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Choose terms', 'axle-category-tag-trash' ); ?></button>
				</p>
			</form>
		</section>
		<?php

		if ( is_wp_error( $valid ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $valid->get_error_message() ) . '</p></div>';
			return;
		}

		// Read-only view state: the checked boxes of the picker form. Nothing changes until the confirm form is posted with its nonce.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$chosen = isset( $_GET['terms'] ) && is_array( $_GET['terms'] ) ? array_values( array_filter( array_map( 'absint', wp_unslash( $_GET['terms'] ) ) ) ) : array();
		if ( $chosen ) {
			$this->render_move_preview( $from, $to, $chosen );
			return;
		}

		/** This filter is documented in src/Admin/TrashPage.php */
		$page_size = max( 10, (int) apply_filters( 'axle_category_tag_trash_picker_limit', 200 ) );
		$terms     = get_terms(
			array(
				'taxonomy'   => $from,
				'hide_empty' => false,
				'number'     => min( $page_size, Mover::limit() ),
				'orderby'    => 'name',
			)
		);
		$terms     = is_array( $terms ) ? array_filter(
			$terms,
			static function ( $term ): bool {
				return current_user_can( 'delete_term', $term->term_id );
			}
		) : array();

		if ( ! $terms ) {
			$this->print_empty( __( 'There are no terms to move.', 'axle-category-tag-trash' ) );
			return;
		}
		?>
		<section class="axle-card">
			<h2 class="axle-card__title"><?php esc_html_e( 'Terms to move', 'axle-category-tag-trash' ); ?></h2>
			<?php $this->open_view_form( 'move' ); ?>
				<input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
				<input type="hidden" name="to" value="<?php echo esc_attr( $to ); ?>">
				<fieldset>
					<legend class="screen-reader-text"><?php esc_html_e( 'Terms to move', 'axle-category-tag-trash' ); ?></legend>
					<ul class="actt-sources">
						<?php foreach ( $terms as $term ) : ?>
							<li>
								<label>
									<input type="checkbox" name="terms[]" value="<?php echo esc_attr( (string) $term->term_id ); ?>">
									<?php echo esc_html( $term->name ); ?>
									<code><?php echo esc_html( $term->slug ); ?></code>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: number of posts. */
											_n( '%s post', '%s posts', (int) $term->count, 'axle-category-tag-trash' ),
											number_format_i18n( (int) $term->count )
										)
									);
									?>
								</label>
							</li>
						<?php endforeach; ?>
					</ul>
				</fieldset>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Preview the move', 'axle-category-tag-trash' ); ?></button>
			</form>
		</section>
		<?php
	}

	/**
	 * Step two of a move: what will happen, and the button that does it.
	 *
	 * @param string $from  Source taxonomy.
	 * @param string $to    Target taxonomy.
	 * @param int[]  $chosen Term IDs.
	 */
	private function render_move_preview( string $from, string $to, array $chosen ): void {
		$rows = $this->mover->preview( $from, $to, $chosen );
		if ( is_wp_error( $rows ) || ! $rows ) {
			$this->print_empty( __( 'There is nothing to move.', 'axle-category-tag-trash' ) );
			return;
		}

		$ok       = array();
		$to_label = (string) get_taxonomy( $to )->labels->singular_name;
		?>
		<section class="axle-card">
			<h2 class="axle-card__title"><?php esc_html_e( 'What will happen', 'axle-category-tag-trash' ); ?></h2>
			<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Terms to move', 'axle-category-tag-trash' ); ?>">
				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Term', 'axle-category-tag-trash' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Posts', 'axle-category-tag-trash' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Child terms', 'axle-category-tag-trash' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Old address', 'axle-category-tag-trash' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Result', 'axle-category-tag-trash' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
								<td><strong><?php echo esc_html( $row['name'] ); ?></strong></td>
								<td><?php echo esc_html( number_format_i18n( (int) $row['posts'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( (int) $row['children'] ) ); ?></td>
								<td><code><?php echo esc_html( (string) $row['old_path'] ); ?></code></td>
								<td>
									<?php
									if ( '' === $row['problem'] ) {
										$ok[] = (int) $row['term_id'];
										/* translators: %s: singular taxonomy name, e.g. "Category". */
										echo esc_html( sprintf( __( 'Becomes a %s', 'axle-category-tag-trash' ), $to_label ) );
									} else {
										echo esc_html( (string) $row['problem'] );
									}
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php $this->render_move_uses( $from, $rows ); ?>
			<p class="description"><?php esc_html_e( 'Child terms that stay behind move up one level. A term whose parent moves with it keeps that parent if the new taxonomy has levels.', 'axle-category-tag-trash' ); ?></p>
			<?php if ( $ok ) : ?>
				<?php $this->open_form( 'move' ); ?>
					<input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
					<input type="hidden" name="to" value="<?php echo esc_attr( $to ); ?>">
					<input type="hidden" name="terms" value="<?php echo esc_attr( implode( ',', $ok ) ); ?>">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Move these terms', 'axle-category-tag-trash' ); ?></button>
					<a class="button-link" href="
					<?php
					echo esc_url(
						self::url(
							'move',
							array(
								'from' => $from,
								'to'   => $to,
							) 
						) 
					);
					?>
													"><?php esc_html_e( 'Back', 'axle-category-tag-trash' ); ?></a>
				</form>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Lists what on the site points at the terms about to move: menu links follow, block references do not.
	 *
	 * @param string                           $from Source taxonomy.
	 * @param array<int, array<string, mixed>> $rows Preview rows.
	 */
	private function render_move_uses( string $from, array $rows ): void {
		$terms = array();
		foreach ( $rows as $row ) {
			$term = '' === $row['problem'] ? get_term( (int) $row['term_id'], $from ) : null;
			if ( $term instanceof \WP_Term ) {
				$terms[] = $term;
			}
		}

		$used = $terms ? ( new Usage() )->find( $terms )['terms'] : array();
		if ( ! $used ) {
			return;
		}

		$follow = array( Usage::MENU );
		$stop   = array( Usage::QUERY, Usage::QUERY_EXCEPT, Usage::LATEST_POSTS, Usage::NAVIGATION );
		if ( References::enabled() ) {
			// Query Loops and navigation links are rewritten; a Latest Posts block cannot follow a category out of its taxonomy.
			$follow = array( Usage::MENU, Usage::QUERY, Usage::QUERY_EXCEPT, Usage::NAVIGATION );
			$stop   = array( Usage::LATEST_POSTS );
		}
		?>
		<h3><?php esc_html_e( 'What points at these terms', 'axle-category-tag-trash' ); ?></h3>
		<p class="description">
			<?php
			echo esc_html(
				References::enabled()
					? __( 'Menu links, Query Loops and navigation links follow the term to its new taxonomy, and Undo puts them back. A Latest Posts block still names the old category: pick the new one in the editor.', 'axle-category-tag-trash' )
					: __( 'Menu links follow the term to its new taxonomy. Query Loops, Latest Posts blocks and navigation links name the old taxonomy: after the move they stop matching until you pick the term again in the editor.', 'axle-category-tag-trash' )
			);
			?>
			</p>
		<ul>
			<?php foreach ( $terms as $term ) : ?>
				<?php foreach ( $used[ (int) $term->term_id ] ?? array() as $item ) : ?>
					<?php
					if ( ! in_array( $item['kind'], array_merge( $follow, $stop ), true ) ) {
						continue;
					}
					$text = in_array( $item['kind'], $follow, true ) ? __( 'follows the term', 'axle-category-tag-trash' ) : __( 'stops matching', 'axle-category-tag-trash' );
					?>
					<li>
						<?php
						/* translators: 1: term name, 2: where it is used, 3: what happens to that place. */
						echo esc_html( sprintf( __( '%1$s: %2$s, %3$s', 'axle-category-tag-trash' ), $term->name, $item['place'], $text ) );
						?>
					</li>
				<?php endforeach; ?>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * Runs a task and redirects. Called after the nonce and the plugin capability were checked.
	 *
	 * @param string $task  One of FORM_TASKS or LINK_TASKS.
	 * @param string $items For a link task, its argument.
	 */
	public function handle( string $task, string $items = '' ): void {
		// Form fields are read after TrashPage::handle_action() verified the nonce for this task.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$taxonomy = isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : '';

		if ( in_array( $task, CheckpointsTab::TASKS, true ) ) {
			$this->checkpoints_tab->handle( $task );
			return;
		}

		switch ( $task ) {
			case 'cleanup':
				$this->do_cleanup( $taxonomy, isset( $_POST['max'] ) ? absint( $_POST['max'] ) : 0 );
				break;

			case 'dup_merge':
				$this->do_merge_groups( $taxonomy );
				break;

			case 'dup_guard':
				if ( ! current_user_can( 'manage_options' ) ) {
					wp_die( esc_html__( 'Sorry, you are not allowed to change this setting.', 'axle-category-tag-trash' ), 403 );
				}
				update_option( Duplicates::GUARD_OPTION, ! empty( $_POST['guard'] ) ? '1' : '0', false );
				$this->done( 'duplicates', array( 'actt_guard_saved' => 1 ) );
				break;

			case 'move':
				$this->do_move(
					isset( $_POST['from'] ) ? sanitize_key( wp_unslash( $_POST['from'] ) ) : '',
					isset( $_POST['to'] ) ? sanitize_key( wp_unslash( $_POST['to'] ) ) : '',
					isset( $_POST['terms'] ) ? array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['terms'] ) ) ) ) : array()
				);
				break;

			case 'move_undo':
				$result = $this->mover->undo( sanitize_key( $items ) );
				$this->done(
					'move',
					is_wp_error( $result )
						? Messages::stash( array(), array( $result->get_error_message() ) )
						: array( 'actt_move_undone' => 1 ) + Messages::stash( array(), $result['errors'] )
				);
				break;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Redirects to a tab and stops.
	 *
	 * @param string               $view Tab.
	 * @param array<string, mixed> $args Query arguments.
	 */
	private function done( string $view, array $args ): void {
		wp_safe_redirect( self::url( $view, array_filter( $args ) ) );
		exit;
	}

	/**
	 * Runs the clean-up and returns to its tab with an Undo key.
	 *
	 * @param string $taxonomy  Taxonomy.
	 * @param int    $max_posts At most this many posts.
	 */
	private function do_cleanup( string $taxonomy, int $max_posts ): void {
		$result = $this->cleanup->run( $taxonomy, $max_posts );
		if ( is_wp_error( $result ) ) {
			$this->done( 'cleanup', Messages::stash( array(), array( $result->get_error_message() ) ) );
		}

		$this->done(
			'cleanup',
			array(
				'taxonomy'     => $taxonomy,
				'actt_cleaned' => $result['deleted'],
				'actt_left'    => $result['remaining'],
				'actt_undo'    => $result['items'] ? TrashPage::stash_batch( get_current_user_id(), $result['items'] ) : '',
			)
		);
	}

	/**
	 * Merges the checked groups of near-duplicates.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	private function do_merge_groups( string $taxonomy ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- TrashPage::handle_action() checked the nonce.
		$keep  = isset( $_POST['keep'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['keep'] ) ) : array();
		$group = isset( $_POST['group'] ) ? map_deep( (array) wp_unslash( $_POST['group'] ), 'absint' ) : array();
		$merge = array();
		if ( isset( $_POST['merge'] ) && is_array( $_POST['merge'] ) ) {
			// Only the keys are read, and each one goes through absint().
			$merge = array_map( 'absint', array_keys( $_POST['merge'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$items  = array();
		$notes  = array();
		$errors = array();
		$count  = 0;

		if ( ! Access::can( $taxonomy, Access::MERGE ) ) {
			$this->done( 'duplicates', Messages::stash( array(), array( __( 'You cannot merge terms of this taxonomy.', 'axle-category-tag-trash' ) ) ) );
		}

		foreach ( $merge as $index ) {
			$members = isset( $group[ $index ] ) ? array_filter( (array) $group[ $index ] ) : array();
			$target  = $keep[ $index ] ?? 0;
			if ( ! $target || ! in_array( $target, $members, true ) ) {
				continue;
			}

			$merged = $this->duplicates->merge_group( $taxonomy, (int) $target, $members );
			$items  = array_merge( $items, $merged['items'] );
			$notes  = array_merge( $notes, $merged['notes'] );
			$errors = array_merge( $errors, $merged['errors'] );
			$count += count( $merged['items'] );
		}

		$this->done(
			'duplicates',
			array(
				'taxonomy'   => $taxonomy,
				'actt_dupes' => $count,
				'actt_undo'  => $items ? TrashPage::stash_batch( get_current_user_id(), $items ) : '',
			) + Messages::stash( $notes, $errors )
		);
	}

	/**
	 * Moves the terms and returns to the tab with an Undo key.
	 *
	 * @param string $from  Source taxonomy.
	 * @param string $to    Target taxonomy.
	 * @param int[]  $terms Term IDs.
	 */
	private function do_move( string $from, string $to, array $terms ): void {
		$result = $this->mover->move( $from, $to, $terms );
		if ( is_wp_error( $result ) ) {
			$this->done( 'move', Messages::stash( array(), array( $result->get_error_message() ) ) );
		}

		$this->done(
			'move',
			array(
				'from'       => $from,
				'to'         => $to,
				'actt_moved' => count( $result['moved'] ),
				'actt_move'  => $result['id'],
			) + Messages::stash( $result['notes'], $result['errors'] )
		);
	}
}
