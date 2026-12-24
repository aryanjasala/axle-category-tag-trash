<?php
/**
 * The "Works well with" line and the one review ask.
 *
 * Generated from _dev/repo-template by apply-template.py, only for plugins with
 * a "family" section in their config. Do not edit it in a plugin; change the
 * template or the config and re-apply.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Admin;

use AryanX\Axle\CategoryTagTrash\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Prints both above the footer of the plugin's own screens. Neither is an admin
 * notice, and nothing is sent anywhere.
 */
final class FamilyLine implements Service {

	/**
	 * User meta: when the ask became due, was first shown and ended.
	 */
	public const META = 'axle_category_tag_trash_review_ask';

	/**
	 * The admin-post action of both answers, also their nonce.
	 */
	public const ACTION = 'axle_category_tag_trash_review_ask';

	/**
	 * Every Axle plugin that may ask. One person gets one ask among them.
	 */
	private const SIBLINGS = array(
		'axle_read_only_mode',
		'axle_block_restore',
		'axle_staging_guard',
		'axle_category_tag_trash',
		'axle_page_template_usage',
		'axle_review',
		'axle_sessions',
		'axle_license_tracker',
		'axle_agent_approvals',
	);

	/**
	 * Whether this request's page shows an error or the result of the success.
	 *
	 * @var bool
	 */
	private static bool $not_now = false;

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'axle_category_tag_trash_before_footer', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_init', array( $this, 'privacy_policy' ) );

		foreach ( self::success_hooks() as $hook ) {
			add_action( $hook, array( $this, 'succeeded' ), 10, 0 );
		}
	}

	/**
	 * Call it while printing an error, or the result of the action that just
	 * worked: this page does not ask.
	 */
	public static function not_now(): void {
		self::$not_now = true;
	}

	/**
	 * Forgets not_now(), for tests.
	 */
	public static function reset(): void {
		self::$not_now = false;
	}

	/**
	 * One of the plugin's success actions fired.
	 */
	public function succeeded(): void {
		self::mark_success();
	}

	/**
	 * Marks a person as due for the ask. Nothing shows now.
	 *
	 * Cron, WP-CLI, XML-RPC and application passwords never count.
	 *
	 * @param int $user_id Person to ask. 0 means the one signed in.
	 */
	public static function mark_success( int $user_id = 0 ): void {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		if ( $user_id <= 0 || ! self::by_a_person() || ! self::right_site() ) {
			return;
		}

		$state = self::state( $user_id );
		if ( $state['done'] || $state['due'] ) {
			return;
		}

		$state['due'] = time();
		update_user_meta( $user_id, self::META, $state );
	}

	/**
	 * Prints the ask, if it is time, and the line about the other plugin.
	 */
	public function render(): void {
		$this->render_ask();
		$this->render_works_with();
	}

	/**
	 * Stores the answer and goes back.
	 */
	public function handle(): void {
		check_admin_referer( self::ACTION );

		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'axle-category-tag-trash' ), '', array( 'response' => 403 ) );
		}

		$answer = isset( $_POST['answer'] ) ? sanitize_key( wp_unslash( $_POST['answer'] ) ) : '';
		if ( in_array( $answer, array( 'review', 'no' ), true ) ) {
			self::finish( $user_id, $answer );
		}

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	/**
	 * One line for the privacy policy.
	 */
	public function privacy_policy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content(
			'Axle Category & Tag Trash',
			wp_kses_post( '<p>' . __( 'For people who use its screen, the plugin stores when it may ask for a review on WordPress.org, when it asked and when the question ended. It is deleted when the plugin is uninstalled, and nothing is sent anywhere.', 'axle-category-tag-trash' ) . '</p>' )
		);
	}

	/**
	 * The ask.
	 */
	private function render_ask(): void {
		$user_id = get_current_user_id();
		if ( self::$not_now || $user_id <= 0 || ! self::by_a_person() || ! self::right_site() ) {
			return;
		}

		/**
		 * Filters whether the plugin asks for a review.
		 *
		 * @param bool $enabled Default true.
		 */
		if ( ! apply_filters( 'axle_category_tag_trash_review_ask_enabled', true ) ) {
			return;
		}

		$state = self::state( $user_id );
		if ( ! $state['due'] || $state['done'] ) {
			return;
		}

		if ( $state['shown'] ) {
			/**
			 * Filters the days the ask stays once it has been shown.
			 *
			 * @param int $days Default 14, from 1 to 60.
			 */
			$days = max( 1, min( 60, (int) apply_filters( 'axle_category_tag_trash_review_ask_days', 14 ) ) );
			if ( time() - $state['shown'] >= $days * DAY_IN_SECONDS ) {
				self::finish( $user_id, 'expired' );
				return;
			}
		} else {
			if ( self::a_sibling_asked( $user_id ) ) {
				return;
			}

			$state['shown'] = time();
			update_user_meta( $user_id, self::META, $state );

			/**
			 * Fires when a person is asked for the first time.
			 *
			 * @param int $user_id The person.
			 */
			do_action( 'axle_category_tag_trash_review_ask_shown', $user_id );
		}

		$default = __( 'That restore worked. If the plugin helped, a review on WordPress.org helps other people find it.', 'axle-category-tag-trash' );

		/**
		 * Filters the sentence of the review ask.
		 *
		 * @param string $text Plain text. Empty keeps the default.
		 */
		$text = trim( (string) apply_filters( 'axle_category_tag_trash_review_ask_text', $default ) );
		$post = admin_url( 'admin-post.php' );
		?>
		<div class="axle-card axle-ask" role="region" aria-label="<?php esc_attr_e( 'Review request', 'axle-category-tag-trash' ); ?>">
			<p><?php echo esc_html( '' !== $text ? $text : $default ); ?></p>
			<form class="axle-actions" method="post" action="<?php echo esc_url( $post ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<a class="button axle-ask__review" href="<?php echo esc_url( 'https://wordpress.org/support/plugin/axle-category-tag-trash/reviews/#new-post' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Write a review', 'axle-category-tag-trash' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'axle-category-tag-trash' ); ?></span></a>
				<button type="submit" class="button-link" name="answer" value="no"><?php esc_html_e( 'No thanks', 'axle-category-tag-trash' ); ?></button>
			</form>
		</div>
		<?php
		// Saves the answer beside the link, which works with or without this.
		wp_print_inline_script_tag(
			'document.querySelectorAll( ".axle-ask__review" ).forEach( function ( link ) {'
			. 'function save( event ) {'
			. 'if ( "auxclick" === event.type && 1 !== event.button ) { return; }'
			. 'var form = link.closest( "form" ), data = new FormData( form );'
			. 'data.set( "answer", "review" );'
			. 'window.fetch( form.getAttribute( "action" ), { method: "POST", body: data, credentials: "same-origin", keepalive: true, redirect: "manual" } );'
			. '}'
			. 'link.addEventListener( "click", save );'
			. 'link.addEventListener( "auxclick", save );'
			. '} );'
		);
	}

	/**
	 * The line about the plugin this one works with, while that one is not active.
	 */
	private function render_works_with(): void {
		$pair = self::pair();

		if ( $pair && self::is_active( $pair['active'] ) ) {
			$pair = array();
		}

		/**
		 * Filters the "Works well with" line. Return an empty array to hide it.
		 *
		 * @param array $pair name, url and text, where %s in text becomes the linked name.
		 */
		$pair = (array) apply_filters( 'axle_category_tag_trash_works_with', $pair );

		foreach ( array( 'name', 'url', 'text' ) as $key ) {
			if ( empty( $pair[ $key ] ) || ! is_string( $pair[ $key ] ) ) {
				return;
			}
		}

		$link = '<a href="' . esc_url( $pair['url'] ) . '">' . esc_html( $pair['name'] ) . '</a>';

		echo '<p class="axle-muted axle-family">' . wp_kses( str_replace( '%s', $link, esc_html( $pair['text'] ) ), array( 'a' => array( 'href' => array() ) ) ) . '</p>';
	}

	/**
	 * The plugin this one works with, or an empty array.
	 *
	 * @return array<string, string>
	 */
	private static function pair(): array {
		return array(
			'name'   => 'Activity Log with Undo',
			'url'    => 'https://axlewp.com/plugins/activity-log-with-undo/',
			'active' => 'activity-log-with-undo/activity-log-with-undo.php',
			/* translators: %s: name of another plugin, linked. */
			'text'   => __( 'Works well with %s: it lists deleted, merged and restored terms.', 'axle-category-tag-trash' ),
		);
	}

	/**
	 * Whether this plugin is one that works on copies of a site, and so asks there.
	 */
	private static function on_copies(): bool {
		return false;
	}

	/**
	 * The success actions of this plugin.
	 *
	 * @return string[]
	 */
	private static function success_hooks(): array {
		return array(
			'axle_category_tag_trash_restored',
			'axle_category_tag_trash_merge_undone',
		);
	}

	/**
	 * Ends the ask for good.
	 *
	 * @param int    $user_id The person.
	 * @param string $answer  review, no or expired.
	 */
	private static function finish( int $user_id, string $answer ): void {
		$state = self::state( $user_id );
		if ( $state['done'] ) {
			return;
		}

		$state['done'] = time();
		update_user_meta( $user_id, self::META, $state );

		/**
		 * Fires when the ask ends.
		 *
		 * @param string $answer  review, no or expired.
		 * @param int    $user_id The person.
		 */
		do_action( 'axle_category_tag_trash_review_ask_done', $answer, $user_id );
	}

	/**
	 * Whether another Axle plugin asked this person lately.
	 *
	 * @param int $user_id The person.
	 */
	private static function a_sibling_asked( int $user_id ): bool {
		/**
		 * Filters the days between asks of different Axle plugins.
		 *
		 * @param int $days Default 90, from 0 to 3650.
		 */
		$days = max( 0, min( 3650, (int) apply_filters( 'axle_category_tag_trash_review_ask_gap_days', 90 ) ) );

		foreach ( self::SIBLINGS as $prefix ) {
			if ( self::META === $prefix . '_review_ask' ) {
				continue;
			}

			$other = get_user_meta( $user_id, $prefix . '_review_ask', true );
			$shown = is_array( $other ) ? (int) ( $other['shown'] ?? 0 ) : 0;

			if ( $shown && time() - $shown < $days * DAY_IN_SECONDS ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A person's times.
	 *
	 * @param int $user_id The person.
	 * @return array{due: int, shown: int, done: int}
	 */
	private static function state( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::META, true );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'due'   => (int) ( $stored['due'] ?? 0 ),
			'shown' => (int) ( $stored['shown'] ?? 0 ),
			'done'  => (int) ( $stored['done'] ?? 0 ),
		);
	}

	/**
	 * Whether this request is a person in a browser, as far as WordPress can tell.
	 */
	private static function by_a_person(): bool {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}

		return ! ( function_exists( 'rest_get_authenticated_app_password' ) && rest_get_authenticated_app_password() );
	}

	/**
	 * Whether this site is one to ask on.
	 */
	private static function right_site(): bool {
		return self::on_copies() || 'production' === AxleUi::environment_type();
	}

	/**
	 * Whether a plugin is active.
	 *
	 * @param string $plugin Its main file, relative to the plugins folder.
	 */
	private static function is_active( string $plugin ): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active( $plugin );
	}
}
