<?php
/**
 * Repository Registry
 *
 * Manages tracked WordPress themes and plugins, persistence in wp_options,
 * status states, and secure retrieval of decrypted credentials.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

/**
 * Persists tracked repository configuration as a sanitized option array.
 *
 * @package Puck_Push_Pull
 */
class Puck_Repository_Registry {

	/**
	 * Option key where repository configs are stored.
	 */
	const OPTION_REPOSITORIES = 'puck_repositories';

	/**
	 * In-memory repository cache.
	 *
	 * @var array|null
	 */
	private $repositories = null;

	/**
	 * Loads all registered repositories.
	 *
	 * @return array<string, array>
	 */
	public function get_all() {
		if ( null !== $this->repositories ) {
			return $this->repositories;
		}

		$data = get_option( self::OPTION_REPOSITORIES, array() );
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		$this->repositories = $data;
		return $this->repositories;
	}

	/**
	 * Retrieves a repository by ID.
	 *
	 * @param string $id Unique repository ID.
	 * @return array|null
	 */
	public function get( $id ) {
		$all = $this->get_all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Retrieves a repository by its theme or plugin slug.
	 *
	 * @param string $slug Theme or plugin directory slug.
	 * @param string $type Optional entity type ('theme' or 'plugin').
	 * @return array|null
	 */
	public function get_by_slug( $slug, $type = null ) {
		$all = $this->get_all();
		foreach ( $all as $repo ) {
			if ( $repo['slug'] === $slug ) {
				if ( null === $type || $repo['type'] === $type ) {
					return $repo;
				}
			}
		}
		return null;
	}

	/**
	 * Retrieves all repositories of a given type ('theme' or 'plugin').
	 *
	 * @param string $type 'theme' or 'plugin'.
	 * @return array
	 */
	public function get_by_type( $type ) {
		$all      = $this->get_all();
		$filtered = array();
		foreach ( $all as $id => $repo ) {
			if ( isset( $repo['type'] ) && $repo['type'] === $type ) {
				$filtered[ $id ] = $repo;
			}
		}
		return $filtered;
	}

	/**
	 * Saves or updates a repository.
	 *
	 * @param array $repo Repository data array.
	 * @return bool|WP_Error True on success, WP_Error when the target is already mapped.
	 */
	public function save( array $repo ) {
		if ( empty( $repo['id'] ) ) {
			$repo['id'] = sanitize_key( $repo['type'] . '-' . $repo['slug'] );
		}

		// Sanitize values.
		$id   = sanitize_key( $repo['id'] );
		$type = in_array( $repo['type'], array( 'theme', 'plugin' ), true ) ? $repo['type'] : 'theme';
		$slug = sanitize_file_name( $repo['slug'] );

		// One target may only be mapped once; two configs racing for the same
		// directory would make deployments and update transients ambiguous.
		$all = $this->get_all();
		foreach ( $all as $existing_id => $existing ) {
			if ( $existing_id === $id ) {
				continue;
			}
			if ( isset( $existing['type'], $existing['slug'] ) && $existing['type'] === $type && $existing['slug'] === $slug ) {
				return new WP_Error(
					'puck_duplicate_target',
					sprintf( 'A %s repository is already mapped to "%s".', $type, $slug )
				);
			}
		}

		// Encrypt token if provided in plaintext or newly updated.
		$encrypted_token = isset( $repo['encrypted_token'] ) ? $repo['encrypted_token'] : '';
		if ( ! empty( $repo['token'] ) ) {
			$encrypted_token = Puck_Secret_Vault::encrypt( trim( $repo['token'] ) );
		}

		// Generate random 64-char webhook secret if not already set.
		$webhook_secret = ! empty( $repo['webhook_secret'] ) ? $repo['webhook_secret'] : bin2hex( random_bytes( 32 ) );

		$normalized = array(
			'id'              => $id,
			'type'            => $type,
			'slug'            => $slug,
			'file'            => ! empty( $repo['file'] ) ? sanitize_text_field( $repo['file'] ) : '',
			'name'            => ! empty( $repo['name'] ) ? sanitize_text_field( $repo['name'] ) : $repo['slug'],
			'provider'        => ! empty( $repo['provider'] ) ? sanitize_key( $repo['provider'] ) : 'github',
			'repo_url'        => ! empty( $repo['repo_url'] ) ? esc_url_raw( $repo['repo_url'] ) : '',
			'owner'           => ! empty( $repo['owner'] ) ? sanitize_text_field( $repo['owner'] ) : '',
			'repo_name'       => ! empty( $repo['repo_name'] ) ? sanitize_text_field( $repo['repo_name'] ) : '',
			'branch'          => ! empty( $repo['branch'] ) ? sanitize_text_field( $repo['branch'] ) : 'main',
			'channel'         => ( isset( $repo['channel'] ) && 'release' === $repo['channel'] ) ? 'release' : 'branch',
			'encrypted_token' => $encrypted_token,
			'webhook_secret'  => $webhook_secret,
			'auto_deploy'     => ! empty( $repo['auto_deploy'] ),
			'auto_push'       => ! empty( $repo['auto_push'] ),
			'last_commit_sha' => ! empty( $repo['last_commit_sha'] ) ? sanitize_text_field( $repo['last_commit_sha'] ) : '',
			'last_synced_at'  => ! empty( $repo['last_synced_at'] ) ? sanitize_text_field( $repo['last_synced_at'] ) : '',
			'status'          => ! empty( $repo['status'] ) ? sanitize_key( $repo['status'] ) : 'in_sync',
			'status_message'  => ! empty( $repo['status_message'] ) ? sanitize_text_field( $repo['status_message'] ) : '',
			'metadata'        => isset( $repo['metadata'] ) && is_array( $repo['metadata'] ) ? $repo['metadata'] : array(),
		);

		$all[ $id ] = $normalized;

		$this->repositories = $all;
		return update_option( self::OPTION_REPOSITORIES, $all );
	}

	/**
	 * Deletes a repository from registry.
	 *
	 * @param string $id Repository ID.
	 * @return bool
	 */
	public function delete( $id ) {
		$all = $this->get_all();
		if ( isset( $all[ $id ] ) ) {
			unset( $all[ $id ] );
			$this->repositories = $all;
			return update_option( self::OPTION_REPOSITORIES, $all );
		}
		return false;
	}

	/**
	 * Gets the decrypted authentication token for a repository.
	 *
	 * @param array|string $repo Repository array or ID.
	 * @return string Decrypted plaintext token.
	 */
	public function get_decrypted_token( $repo ) {
		if ( is_string( $repo ) ) {
			$repo = $this->get( $repo );
		}

		if ( empty( $repo ) || ! is_array( $repo ) || empty( $repo['encrypted_token'] ) ) {
			return '';
		}

		return Puck_Secret_Vault::decrypt( (string) $repo['encrypted_token'] );
	}

	/**
	 * Updates the current sync status for a repository.
	 *
	 * @param string $id Repository ID.
	 * @param string $status Status ('in_sync', 'update_available', 'ahead', 'error').
	 * @param string $commit_sha Optional commit SHA.
	 * @param string $message Optional status note.
	 * @return void
	 */
	public function update_status( $id, $status, $commit_sha = '', $message = '' ) {
		$repo = $this->get( $id );
		if ( ! $repo ) {
			return;
		}

		$repo['status']         = sanitize_key( $status );
		$repo['status_message'] = sanitize_text_field( $message );
		$repo['last_synced_at'] = gmdate( 'c' );

		if ( ! empty( $commit_sha ) ) {
			$repo['last_commit_sha'] = sanitize_text_field( $commit_sha );
		}

		$this->save( $repo );
	}

	/**
	 * Resolves local filesystem absolute path for a repository entity.
	 *
	 * @param array $repo Repository entity array.
	 * @return string Absolute directory path.
	 */
	public function get_entity_path( array $repo ) {
		if ( 'theme' === $repo['type'] ) {
			return trailingslashit( get_theme_root() ) . $repo['slug'];
		}
		return trailingslashit( WP_PLUGIN_DIR ) . $repo['slug'];
	}

	/**
	 * Resolves relative plugin file path (e.g. 'slug/slug.php' or 'slug/main-file.php')
	 * needed by WordPress core Plugin_Upgrader, transients, and plugins_api.
	 *
	 * @param array $repo Repository entity array.
	 * @return string Relative plugin file path from WP_PLUGIN_DIR.
	 */
	public function resolve_plugin_file( array $repo ) {
		if ( 'theme' === $repo['type'] ) {
			return '';
		}

		$slug = $repo['slug'];

		// 1. If explicitly configured and valid.
		if ( ! empty( $repo['file'] ) ) {
			$file = ltrim( $repo['file'], '/' );
			if ( false === strpos( $file, '/' ) ) {
				$file = $slug . '/' . $file;
			}
			if ( file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
				return $file;
			}
		}

		// 2. Check get_plugins() registry.
		if ( function_exists( 'get_plugins' ) ) {
			$plugins = get_plugins();
			foreach ( array_keys( $plugins ) as $plugin_file ) {
				if ( 0 === strpos( $plugin_file, $slug . '/' ) || $plugin_file === $slug . '.php' ) {
					return $plugin_file;
				}
			}
		}

		// 3. Scan directory for PHP files containing 'Plugin Name:'.
		$plugin_dir = trailingslashit( WP_PLUGIN_DIR ) . $slug;
		if ( is_dir( $plugin_dir ) ) {
			$files = glob( $plugin_dir . '/*.php' );
			if ( is_array( $files ) ) {
				foreach ( $files as $f ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local plugin header; only the first 8KB is needed.
					$content = file_get_contents( $f, false, null, 0, 8192 );
					if ( preg_match( '/Plugin\s*Name\s*:/i', $content ) ) {
						return $slug . '/' . basename( $f );
					}
				}
			}
		}

		// 4. Default standard fallback.
		return $slug . '/' . $slug . '.php';
	}

	/**
	 * Returns list of installed plugins for UI selection and auto-detection.
	 *
	 * @return array<string, array>
	 */
	public function get_installed_plugins_list() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins = get_plugins();
		$list    = array();

		foreach ( $plugins as $file => $data ) {
			$slug = dirname( $file );
			if ( '.' === $slug ) {
				$slug = basename( $file, '.php' );
			}

			$list[ $slug ] = array(
				'slug'        => $slug,
				'file'        => basename( $file ),
				'plugin_file' => $file,
				'name'        => ! empty( $data['Name'] ) ? $data['Name'] : $slug,
				'version'     => ! empty( $data['Version'] ) ? $data['Version'] : '1.0.0',
				'description' => ! empty( $data['Description'] ) ? $data['Description'] : '',
				'author'      => ! empty( $data['Author'] ) ? $data['Author'] : '',
			);
		}

		return $list;
	}

	/**
	 * Returns list of installed themes for UI selection.
	 *
	 * @return array<string, array>
	 */
	public function get_installed_themes_list() {
		$themes = function_exists( 'wp_get_themes' ) ? wp_get_themes() : array();
		$list   = array();

		foreach ( $themes as $slug => $theme_obj ) {
			$list[ $slug ] = array(
				'slug'    => $slug,
				'name'    => $theme_obj->get( 'Name' ),
				'version' => $theme_obj->get( 'Version' ),
			);
		}

		return $list;
	}
}
