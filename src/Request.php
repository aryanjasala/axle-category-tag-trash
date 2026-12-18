<?php
/**
 * Read-only query arguments.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

namespace AryanX\Axle\CategoryTagTrash;

defined( 'ABSPATH' ) || exit;

/**
 * Reads query arguments that only choose what a screen shows: the view, the
 * taxonomy tab, the search, the page number, which notice to print after our
 * own redirect. They never change data, so they carry no nonce. Every handler
 * that changes data checks its own nonce with check_admin_referer() or
 * check_ajax_referer() first, then the capability, and does not use this.
 */
final class Request {

	/**
	 * A query argument as plain text, unslashed and sanitized.
	 *
	 * @param string $key Argument name.
	 * @return string An empty string when it is missing or not a string.
	 */
	public static function text( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state, see the class comment.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * A query argument as a key: lowercase letters, digits, dashes and underscores.
	 *
	 * @param string $key Argument name.
	 * @return string
	 */
	public static function key( string $key ): string {
		return sanitize_key( self::text( $key ) );
	}

	/**
	 * A query argument as a positive whole number.
	 *
	 * @param string $key Argument name.
	 * @return int 0 when it is missing.
	 */
	public static function int( string $key ): int {
		return absint( self::text( $key ) );
	}

	/**
	 * Whether a query argument is there at all.
	 *
	 * @param string $key Argument name.
	 * @return bool
	 */
	public static function has( string $key ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state, see the class comment.
		return isset( $_GET[ $key ] );
	}

	/**
	 * A comma separated query argument as positive whole numbers.
	 *
	 * @param string $key Argument name.
	 * @return int[]
	 */
	public static function ids( string $key ): array {
		return array_values( array_filter( array_map( 'absint', explode( ',', self::text( $key ) ) ) ) );
	}

	/**
	 * A query argument that holds a list of messages, each as plain text.
	 *
	 * @param string $key Argument name.
	 * @return string[]
	 */
	public static function texts( string $key ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state, see the class comment.
		$values = isset( $_GET[ $key ] ) ? map_deep( (array) wp_unslash( $_GET[ $key ] ), 'sanitize_text_field' ) : array();

		return array_values( array_filter( $values, 'is_string' ) );
	}

	/**
	 * Every query argument that is a single value, unslashed and sanitized.
	 * Used to keep tracking parameters such as utm_source on a redirect.
	 *
	 * @return array<string, string>
	 */
	public static function scalars(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, see the class comment. Nothing is stored.
		$values = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' );
		$args   = array();

		foreach ( (array) $values as $key => $value ) {
			if ( is_string( $value ) ) {
				$args[ (string) $key ] = $value;
			}
		}

		return $args;
	}
}
