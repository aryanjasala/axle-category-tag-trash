<?php
/**
 * Stand-ins for WP-CLI: warnings do not stop the command, error() does and exits 1.
 *
 * @package AryanX\Axle\CategoryTagTrash
 */

if ( ! class_exists( 'WP_CLI' ) ) {
	class WP_CLI {
		public static function log( $message ) {
		}
		public static function line( $message = '' ) {
		}
		public static function success( $message ) {
		}
		public static function warning( $message ) {
		}
		public static function error( $message ) {
			throw new \RuntimeException( $message );
		}
	}
}
