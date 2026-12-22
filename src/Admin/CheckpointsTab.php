<?php
/**
 * The Checkpoints tab.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Admin;

use AryanX\Axle\CategoryTagTrash\Access;
use AryanX\Axle\CategoryTagTrash\Checkpoints;
use AryanX\Axle\CategoryTagTrash\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Save a checkpoint of a taxonomy, compare it with now, and go back to it.
 *
 * Every screen is read-only. A change only happens from a form with its own nonce, which TrashPage checks
 * together with the plugin capability before it hands the task to handle().
 */
final class CheckpointsTab {

	/**
	 * Tasks that are forms.
	 */
	public const TASKS = array( 'checkpoint_save', 'checkpoint_restore', 'checkpoint_delete' );

	/**
	 * Rows of each list shown on the compare screen.
	 */
	private const ROWS = 50;

	/**
	 * Checkpoints.
	 *
	 * @var Checkpoints
	 */
	private Checkpoints $checkpoints;

	/**
	 * Sets up the tab.
	 *
	 * @param Checkpoints $checkpoints Checkpoint logic.
	 */
	public function __construct( Checkpoints $checkpoints ) {
		$this->checkpoints = $checkpoints;
	}

	/**
	 * Taxonomies the current user may list.
	 *
	 * @return \WP_Taxonomy[]
	 */
	private function taxonomies(): array {
		$list = array();
		foreach ( get_taxonomies( array( 'show_ui' => true ), 'objects' ) as $name => $object ) {
			if ( Access::can( (string) $name, Access::LIST ) ) {
				$list[ (string) $name ] = $object;
			}
		}

		return $list;
	}

	/**
	 * Opens a form that changes something.
	 *
	 * @param string $task Task.
	 */
	private function open_form( string $task ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( TrashPage::ACTION . '_' . $task );
		echo '<input type="hidden" name="action" value="' . esc_attr( TrashPage::ACTION ) . '">';
		echo '<input type="hidden" name="task" value="' . esc_attr( $task ) . '">';
	}

	/**
	 * Prints the tab.
	 */
	public function render(): void {
		$options = $this->taxonomies();
		if ( ! $options ) {
			echo '<div class="axle-empty"><p>' . esc_html__( 'You cannot use checkpoints for any taxonomy.', 'axle-category-tag-trash' ) . '</p></div>';
			return;
		}

		$taxonomy = Request::key( 'taxonomy' );
		if ( ! isset( $options[ $taxonomy ] ) ) {
			$taxonomy = isset( $options['category'] ) ? 'category' : (string) key( $options );
		}

		$compare = Request::int( 'checkpoint' );
		?>
		<p class="axle-intro actt-intro"><?php esc_html_e( 'A checkpoint saves the terms of one taxonomy, with their names, slugs and parents, and which posts have which term. Save one before a big job, compare it with the site as it is now, and go back to it if the job went wrong. One is also saved before a clean-up, a merge or a move.', 'axle-category-tag-trash' ); ?></p>

		<section class="axle-card">
			<form method="get" action="<?php echo esc_url( admin_url( 'tools.php' ) ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( TrashPage::SLUG ); ?>">
				<input type="hidden" name="view" value="checkpoints">
				<p>
					<label for="taxonomy"><?php esc_html_e( 'Taxonomy', 'axle-category-tag-trash' ); ?></label>
					<select name="taxonomy" id="taxonomy">
						<?php foreach ( $options as $name => $object ) : ?>
							<option value="<?php echo esc_attr( $name ); ?>" <?php selected( $taxonomy, $name ); ?>><?php echo esc_html( $object->labels->name ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="button"><?php esc_html_e( 'Show', 'axle-category-tag-trash' ); ?></button>
				</p>
			</form>
		</section>
		<?php

		if ( $compare ) {
			$this->render_compare( $compare, $taxonomy );
			return;
		}

		$this->render_list( $taxonomy );
	}

	/**
	 * Prints the form to save a checkpoint and the list.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	private function render_list( string $taxonomy ): void {
		$list    = $this->checkpoints->all( $taxonomy );
		$can_use = Access::can( $taxonomy, Access::MERGE );
		?>
		<section class="axle-card">
			<h2 class="axle-card__title"><?php esc_html_e( 'Save a checkpoint', 'axle-category-tag-trash' ); ?></h2>
			<?php $this->open_form( 'checkpoint_save' ); ?>
				<input type="hidden" name="taxonomy" value="<?php echo esc_attr( $taxonomy ); ?>">
				<p>
					<label for="actt-checkpoint-label"><?php esc_html_e( 'Name', 'axle-category-tag-trash' ); ?></label>
					<input type="text" class="regular-text" name="label" id="actt-checkpoint-label" maxlength="100" placeholder="<?php esc_attr_e( 'Before the import', 'axle-category-tag-trash' ); ?>">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save a checkpoint', 'axle-category-tag-trash' ); ?></button>
				</p>
			</form>
		</section>

		<section class="axle-card">
			<h2 class="axle-card__title"><?php esc_html_e( 'Checkpoints', 'axle-category-tag-trash' ); ?></h2>
			<?php if ( ! $list ) : ?>
				<p><?php esc_html_e( 'No checkpoints of this taxonomy yet.', 'axle-category-tag-trash' ); ?></p>
			<?php else : ?>
				<div class="axle-scroll" tabindex="0">
					<table class="widefat striped">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Name', 'axle-category-tag-trash' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Saved', 'axle-category-tag-trash' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Terms', 'axle-category-tag-trash' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Post links', 'axle-category-tag-trash' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Actions', 'axle-category-tag-trash' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $list as $one ) : ?>
								<tr>
									<td><?php echo esc_html( $one['title'] ); ?><?php echo $one['auto'] ? ' <span class="description">' . esc_html__( '(automatic)', 'axle-category-tag-trash' ) . '</span>' : ''; ?></td>
									<td><?php echo esc_html( AxleUi::relative_time( $one['time'] ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $one['terms'] ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $one['links'] ) ); ?></td>
									<td>
										<a href="
										<?php
										echo esc_url(
											ToolsTabs::url(
												'checkpoints',
												array(
													'taxonomy' => $taxonomy,
													'checkpoint' => $one['id'],
												) 
											) 
										);
										?>
													"><?php esc_html_e( 'Compare with now', 'axle-category-tag-trash' ); ?></a>
										<?php if ( $can_use ) : ?>
											<?php $this->open_form( 'checkpoint_delete' ); ?>
												<input type="hidden" name="checkpoint" value="<?php echo esc_attr( (string) $one['id'] ); ?>">
												<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Delete', 'axle-category-tag-trash' ); ?></button>
											</form>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Prints what differs between a checkpoint and now, with the button to go back.
	 *
	 * @param int    $id       Checkpoint ID.
	 * @param string $taxonomy Taxonomy chosen on the screen.
	 */
	private function render_compare( int $id, string $taxonomy ): void {
		$summary = $this->checkpoints->summary( $id );
		$back    = ToolsTabs::url( 'checkpoints', array( 'taxonomy' => $taxonomy ) );
		if ( ! $summary || $summary['taxonomy'] !== $taxonomy ) {
			echo '<div class="axle-empty"><p>' . esc_html__( 'That checkpoint no longer exists.', 'axle-category-tag-trash' ) . '</p><p><a class="button" href="' . esc_url( $back ) . '">' . esc_html__( 'Back', 'axle-category-tag-trash' ) . '</a></p></div>';
			return;
		}

		$diff = $this->checkpoints->diff( $id );
		?>
		<section class="axle-card">
			<h2 class="axle-card__title">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: name of the checkpoint. */
						__( 'Checkpoint "%s" compared with now', 'axle-category-tag-trash' ),
						$summary['title']
					)
				);
				?>
			</h2>
			<?php
			if ( is_wp_error( $diff ) ) {
				echo '<p>' . esc_html( $diff->get_error_message() ) . '</p>';
			} else {
				$this->print_diff( $diff );
				$count = Checkpoints::change_count( $diff );
				if ( ! $count ) {
					echo '<p>' . esc_html__( 'Nothing to go back to: the terms and their posts are as they were.', 'axle-category-tag-trash' ) . '</p>';
				} elseif ( Access::can( $taxonomy, Access::MERGE ) ) {
					if ( $count > Checkpoints::change_limit() ) {
						echo '<p class="description">' . esc_html__( 'Too many changes for one request. Go back with WP-CLI: wp axle-category-tag-trash checkpoint restore', 'axle-category-tag-trash' ) . ' ' . esc_html( (string) $id ) . '</p>';
					} else {
						$this->open_form( 'checkpoint_restore' );
						echo '<input type="hidden" name="checkpoint" value="' . esc_attr( (string) $id ) . '">';
						echo '<p class="description">' . esc_html__( 'A checkpoint of now is saved first, so you can go back to it.', 'axle-category-tag-trash' ) . '</p>';
						echo '<p><button type="submit" class="button button-primary">';
						echo esc_html(
							sprintf(
								/* translators: %s: number of changes. */
								_n( 'Go back to this checkpoint (%s change)', 'Go back to this checkpoint (%s changes)', $count, 'axle-category-tag-trash' ),
								number_format_i18n( $count )
							)
						);
						echo '</button> <a class="button-link" href="' . esc_url( $back ) . '">' . esc_html__( 'Cancel', 'axle-category-tag-trash' ) . '</a></p></form>';
					}
				}
			}
			?>
		</section>
		<?php
	}

	/**
	 * Prints the lists of differences.
	 *
	 * @param array $diff Result of Checkpoints::diff().
	 */
	private function print_diff( array $diff ): void {
		$then = (array) $diff['then'];

		$this->print_list(
			__( 'Deleted terms that come back', 'axle-category-tag-trash' ),
			array_map(
				static function ( int $term_id ) use ( $then ): string {
					return (string) $then[ $term_id ]['name'];
				},
				$diff['deleted']
			)
		);

		$changed = array();
		foreach ( $diff['changed'] as $term_id => $fields ) {
			$names = array();
			foreach ( array( 'name', 'slug', 'parent', 'description', 'group' ) as $field ) {
				if ( isset( $fields[ $field ] ) ) {
					$names[] = $field;
				}
			}
			$term      = $then[ $term_id ] ?? array();
			$changed[] = sprintf(
				/* translators: 1: term name as it was, 2: what changed since, such as "name, parent". */
				__( '%1$s: %2$s changed', 'axle-category-tag-trash' ),
				(string) ( $term['name'] ?? $term_id ),
				implode( ', ', $this->field_names( $names ) )
			);
		}
		$this->print_list( __( 'Terms changed since', 'axle-category-tag-trash' ), $changed );

		$links = array();
		foreach ( $diff['links'] as $term_id => $change ) {
			$links[] = sprintf(
				/* translators: 1: term name, 2: posts that get it back, 3: posts that lose it. */
				__( '%1$s: %2$s posts get it back, %3$s lose it', 'axle-category-tag-trash' ),
				(string) ( $then[ $term_id ]['name'] ?? $term_id ),
				number_format_i18n( $change['gain'] ),
				number_format_i18n( $change['lose'] )
			);
		}
		$this->print_list( __( 'Posts that change term', 'axle-category-tag-trash' ), $links );

		if ( $diff['added'] ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: number of terms. */
					_n( '%s term was made since. It stays as it is.', '%s terms were made since. They stay as they are.', count( $diff['added'] ), 'axle-category-tag-trash' ),
					number_format_i18n( count( $diff['added'] ) )
				)
			) . '</p>';
		}
	}

	/**
	 * Readable names for the fields of a term.
	 *
	 * @param string[] $fields Field keys.
	 * @return string[]
	 */
	private function field_names( array $fields ): array {
		$labels = array(
			'name'        => __( 'name', 'axle-category-tag-trash' ),
			'slug'        => __( 'slug', 'axle-category-tag-trash' ),
			'parent'      => __( 'parent', 'axle-category-tag-trash' ),
			'description' => __( 'description', 'axle-category-tag-trash' ),
			'group'       => __( 'group', 'axle-category-tag-trash' ),
		);

		return array_map(
			static function ( string $field ) use ( $labels ): string {
				return $labels[ $field ] ?? $field;
			},
			$fields
		);
	}

	/**
	 * Prints a heading and the first rows of a list.
	 *
	 * @param string   $title Heading.
	 * @param string[] $rows  Rows.
	 */
	private function print_list( string $title, array $rows ): void {
		if ( ! $rows ) {
			return;
		}

		echo '<h3>' . esc_html( sprintf( '%s (%s)', $title, number_format_i18n( count( $rows ) ) ) ) . '</h3><ul>';
		foreach ( array_slice( $rows, 0, self::ROWS ) as $row ) {
			echo '<li>' . esc_html( $row ) . '</li>';
		}
		if ( count( $rows ) > self::ROWS ) {
			echo '<li>' . esc_html(
				sprintf(
					/* translators: %s: number of rows not shown. */
					__( 'and %s more', 'axle-category-tag-trash' ),
					number_format_i18n( count( $rows ) - self::ROWS )
				)
			) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Runs a task and redirects. Called after the nonce and the plugin capability were checked.
	 *
	 * @param string $task One of TASKS.
	 */
	public function handle( string $task ): void {
		// Form fields are read after TrashPage::handle_action() verified the nonce for this task.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$taxonomy = isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : '';
		$id       = isset( $_POST['checkpoint'] ) ? absint( $_POST['checkpoint'] ) : 0;
		$label    = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( 'checkpoint_save' === $task ) {
			if ( ! Access::can( $taxonomy, Access::LIST ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'axle-category-tag-trash' ), 403 );
			}

			$made = $this->checkpoints->take( $taxonomy, mb_substr( $label, 0, 100 ) );
			$this->done(
				$taxonomy,
				is_wp_error( $made )
					? Messages::stash( array(), array( $made->get_error_message() ) )
					: Messages::stash( array( __( 'Checkpoint saved.', 'axle-category-tag-trash' ) ) )
			);
		}

		// Going back and deleting check the taxonomy of the checkpoint itself, not the one in the form.
		$summary  = $this->checkpoints->summary( $id );
		$taxonomy = $summary ? $summary['taxonomy'] : $taxonomy;
		if ( ! $summary || ! Access::can( $taxonomy, Access::MERGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'axle-category-tag-trash' ), 403 );
		}

		if ( 'checkpoint_delete' === $task ) {
			$this->checkpoints->delete( $id );
			$this->done( $taxonomy, Messages::stash( array( __( 'Checkpoint deleted.', 'axle-category-tag-trash' ) ) ) );
		}

		$result = $this->checkpoints->restore( $id );
		if ( is_wp_error( $result ) ) {
			$this->done( $taxonomy, Messages::stash( array(), array( $result->get_error_message() ) ) );
		}

		$notes = array_merge(
			array(
				sprintf(
					/* translators: 1: terms brought back, 2: terms changed, 3: post links added, 4: post links removed. */
					__( 'Went back to the checkpoint: %1$s terms brought back, %2$s changed, %3$s post links added and %4$s removed. A checkpoint of how it was is saved, so you can go back to it.', 'axle-category-tag-trash' ),
					number_format_i18n( $result['recreated'] ),
					number_format_i18n( $result['updated'] ),
					number_format_i18n( $result['gained'] ),
					number_format_i18n( $result['lost'] )
				),
			),
			$result['notes']
		);
		$this->done( $taxonomy, Messages::stash( $notes ) );
	}

	/**
	 * Redirects to the tab and stops.
	 *
	 * @param string               $taxonomy Taxonomy.
	 * @param array<string, mixed> $args     Query arguments.
	 */
	private function done( string $taxonomy, array $args ): void {
		wp_safe_redirect( ToolsTabs::url( 'checkpoints', array( 'taxonomy' => $taxonomy ) + $args ) );
		exit;
	}
}
