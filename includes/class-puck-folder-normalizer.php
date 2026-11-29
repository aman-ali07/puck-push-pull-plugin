<?php
/**
 * Folder Normalizer
 *
 * Implements the upgrader_source_selection filter to normalize the dynamic,
 * commit-stamped directory names created by Git providers (e.g. repo-main-91fc8ac)
 * into the exact target theme or plugin slug.
 *
 * This file is part of Puck Push & Pull.
 *
 * Puck Push & Pull is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * (at your option) any later version.
 *
 * Puck Push & Pull is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Puck Push & Pull. If not, see <https://www.gnu.org/licenses/>.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the live WordPress entity path for a tracked repository.
 *
 * @package Puck_Push_Pull
 */
class Puck_Folder_Normalizer {

	/**
	 * Repository registry instance.
	 *
	 * @var Puck_Repository_Registry
	 */
	protected $registry;

	/**
	 * Constructor.
	 *
	 * @param Puck_Repository_Registry $registry Repository registry.
	 */
	public function __construct( Puck_Repository_Registry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * Registers upgrader filters.
	 */
	public function register_hooks() {
		add_filter( 'upgrader_source_selection', array( $this, 'normalize_source_folder' ), 10, 4 );
	}

	/**
	 * Filters source selection directory during unzipping.
	 *
	 * @param string      $source File source location.
	 * @param string      $remote_source Remote source location.
	 * @param WP_Upgrader $upgrader Upgrader instance.
	 * @param array       $hook_extra Hook context metadata.
	 * @return string Corrected source path or WP_Error.
	 */
	public function normalize_source_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;

		// Core hands an extraction failure to this filter as a WP_Error. It is
		// the upgrader's error to report, not a path to rename.
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$target_slug = $this->resolve_target_slug( $hook_extra );
		if ( empty( $target_slug ) ) {
			return $source; // Not an entity managed by Puck Push & Pull.
		}

		$target_slug = basename( sanitize_file_name( (string) $target_slug ) );
		if ( '' === $target_slug || '.' === $target_slug || '..' === $target_slug ) {
			return $source;
		}

		$source_dir_name  = basename( untrailingslashit( $source ) );
		$corrected_source = trailingslashit( $remote_source ) . $target_slug . '/';

		// If extracted folder already matches slug, nothing to rename.
		if ( $source === $corrected_source || $source_dir_name === $target_slug ) {
			return $source;
		}

		// Ensure WP_Filesystem is ready.
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		if ( $wp_filesystem->exists( $corrected_source ) ) {
			$wp_filesystem->delete( $corrected_source, true );
		}

		$moved = $wp_filesystem->move( $source, $corrected_source );
		if ( $moved ) {
			return $corrected_source;
		}

		return $source;
	}

	/**
	 * Determines target slug from upgrader hook extra parameters.
	 *
	 * @param array $hook_extra Hook context metadata.
	 * @return string|null Resolved slug, or null when not a Puck-managed entity.
	 */
	protected function resolve_target_slug( array $hook_extra ) {
		// Themes.
		if ( ! empty( $hook_extra['theme'] ) ) {
			$repo = $this->registry->get_by_slug( $hook_extra['theme'], 'theme' );
			if ( $repo ) {
				return $repo['slug'];
			}
		}

		// Plugins.
		if ( ! empty( $hook_extra['plugin'] ) ) {
			$slug = dirname( $hook_extra['plugin'] );
			if ( '.' === $slug ) {
				$slug = basename( $hook_extra['plugin'], '.php' );
			}
			$repo = $this->registry->get_by_slug( $slug, 'plugin' );
			if ( $repo ) {
				return $repo['slug'];
			}

			// Fallback: check all registered plugins against resolve_plugin_file.
			$all_plugins = $this->registry->get_by_type( 'plugin' );
			foreach ( $all_plugins as $r ) {
				if ( $this->registry->resolve_plugin_file( $r ) === $hook_extra['plugin'] ) {
					return $r['slug'];
				}
			}
		}

		// Check custom Puck context if passed directly. The context crosses a
		// filter boundary, so treat it as untrusted input: a slug containing a
		// path separator must never be able to move the extracted tree outside
		// the upgrader's working directory.
		if ( ! empty( $hook_extra['puck_slug'] ) ) {
			$slug = basename( sanitize_file_name( (string) $hook_extra['puck_slug'] ) );
			if ( '' !== $slug && '.' !== $slug && '..' !== $slug ) {
				return $slug;
			}
		}

		return null;
	}
}
