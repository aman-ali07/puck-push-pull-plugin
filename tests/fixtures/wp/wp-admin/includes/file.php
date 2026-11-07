<?php
/**
 * Fixture: WP_Filesystem() returns true so upgrade() proceeds to the backup
 * step under test.
 */

declare( strict_types=1 );

if ( ! function_exists( 'WP_Filesystem' ) ) {
	function WP_Filesystem( $args = false, $context = false ) {
		return true;
	}
}

if ( ! function_exists( 'get_filesystem_method' ) ) {
	/**
	 * Reports the method WordPress would use; overridable per test.
	 *
	 * @return string
	 */
	function get_filesystem_method() {
		return isset( $GLOBALS['puck_test_fs_method'] ) ? $GLOBALS['puck_test_fs_method'] : 'direct';
	}
}
