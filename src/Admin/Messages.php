<?php
/**
 * Notes and errors carried across our own redirects.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash\Admin;

use AryanX\Axle\CategoryTagTrash\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the text of a notice in a short-lived per-user transient and puts
 * only its key in the address, the way core uses message codes. A link
 * someone else made can then never show its own text in a notice.
 */
final class Messages {

	/**
	 * Query argument that holds the key.
	 */
	public const ARG = 'actt_msg';

	/**
	 * Messages already read in this request, so two notices can share them.
	 *
	 * @var array{notes: string[], errors: string[]}|null
	 */
	private static ?array $taken = null;

	/**
	 * Stores notes and errors for the current user's next screen.
	 *
	 * @param string[] $notes  Notes.
	 * @param string[] $errors Errors.
	 * @return array<string, string> Query arguments to add to the redirect, empty when there is nothing to say.
	 */
	public static function stash( array $notes, array $errors = array() ): array {
		$user_id = get_current_user_id();
		$notes   = array_values( array_filter( array_map( 'strval', $notes ) ) );
		$errors  = array_values( array_filter( array_map( 'strval', $errors ) ) );

		if ( ! $user_id || ( ! $notes && ! $errors ) ) {
			return array();
		}

		$key = strtolower( wp_generate_password( 12, false ) );
		set_transient(
			self::transient( $user_id, $key ),
			array(
				'notes'  => $notes,
				'errors' => $errors,
			),
			5 * MINUTE_IN_SECONDS
		);

		return array( self::ARG => $key );
	}

	/**
	 * Notes and errors stored for the key in the current address, read once.
	 *
	 * @return array{notes: string[], errors: string[]}
	 */
	public static function take(): array {
		if ( null !== self::$taken ) {
			return self::$taken;
		}

		self::$taken = array(
			'notes'  => array(),
			'errors' => array(),
		);

		$user_id = get_current_user_id();
		$key     = Request::key( self::ARG );
		if ( ! $user_id || '' === $key ) {
			return self::$taken;
		}

		$stored = get_transient( self::transient( $user_id, $key ) );
		delete_transient( self::transient( $user_id, $key ) );

		if ( is_array( $stored ) ) {
			self::$taken = array(
				'notes'  => array_values( array_filter( (array) ( $stored['notes'] ?? array() ), 'is_string' ) ),
				'errors' => array_values( array_filter( (array) ( $stored['errors'] ?? array() ), 'is_string' ) ),
			);
		}

		return self::$taken;
	}

	/**
	 * Forgets what was read, for tests.
	 */
	public static function reset(): void {
		self::$taken = null;
	}

	/**
	 * Name of the transient for a user and key.
	 *
	 * @param int    $user_id User ID.
	 * @param string $key     Key.
	 * @return string
	 */
	private static function transient( int $user_id, string $key ): string {
		return 'axle_category_tag_trash_msg_' . $user_id . '_' . $key;
	}
}
