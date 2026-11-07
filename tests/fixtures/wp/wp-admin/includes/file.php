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
