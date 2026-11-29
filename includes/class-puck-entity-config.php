<?php
/**
 * Per-Entity Config File
 *
 * Builds and maintains a `puck.json` file inside every tracked theme or plugin.
 * The file travels with the entity to the remote repository so a checkout
 * carries its own sync settings, but it never carries credentials: tokens,
 * webhook secrets and self-hosted endpoint URLs stay in the local registry.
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
 * Reads and writes the portable per-entity configuration file.
 *
 * @package Puck_Push_Pull
 */
class Puck_Entity_Config {

	/**
	 * Config file name, fixed so every client knows where to look.
	 */
	const FILE_NAME = 'puck.json';

	/**
	 * Schema version written to the file and used to reject newer files.
	 */
	const SCHEMA_VERSION = 1;

	/**
	 * Repository registry, used only to resolve entity directories.
	 *
	 * @var Puck_Repository_Registry
	 */
	private $registry;

	/**
	 * Constructor.
	 *
	 * @param Puck_Repository_Registry $registry Repository registry.
	 */
	public function __construct( Puck_Repository_Registry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * Returns the registry this service was built with.
	 *
	 * @return Puck_Repository_Registry
	 */
	public function registry() {
		return $this->registry;
	}

	/**
	 * Resolves the absolute path of the config file for a repository.
	 *
	 * @param array $repo Repository record.
	 * @return string|WP_Error Absolute path, or the registry's error.
	 */
	public function path( array $repo ) {
		$dir = $this->registry->get_entity_path( $repo );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		return trailingslashit( (string) $dir ) . self::FILE_NAME;
	}

	/**
	 * Builds the portable, credential-free config payload for a repository.
	 *
	 * The output is deterministic: no timestamps and no secret-bearing fields.
	 * Only the keys a remote checkout needs to identify and sync the entity are
	 * carried, so the file can be committed safely.
	 *
	 * @param array $repo Repository record.
	 * @return array
	 */
	public function build( array $repo ) {
		$branch  = ! empty( $repo['branch'] ) ? sanitize_text_field( $repo['branch'] ) : 'main';
		$channel = ( ! empty( $repo['channel'] ) && 'release' === $repo['channel'] ) ? 'release' : 'branch';

		return array(
			'schema_version' => self::SCHEMA_VERSION,
			'type'           => sanitize_key( isset( $repo['type'] ) ? $repo['type'] : '' ),
			'slug'           => sanitize_key( isset( $repo['slug'] ) ? $repo['slug'] : '' ),
			'name'           => sanitize_text_field( isset( $repo['name'] ) ? $repo['name'] : '' ),
			'provider'       => sanitize_key( isset( $repo['provider'] ) ? $repo['provider'] : '' ),
			'owner'          => sanitize_text_field( isset( $repo['owner'] ) ? $repo['owner'] : '' ),
			'repo_name'      => sanitize_text_field( isset( $repo['repo_name'] ) ? $repo['repo_name'] : '' ),
			'branch'         => $branch,
			'channel'        => $channel,
			'auto_deploy'    => ! empty( $repo['auto_deploy'] ),
			'auto_push'      => ! empty( $repo['auto_push'] ),
		);
	}

	/**
	 * Writes the config file into the repository's entity directory.
	 *
	 * @param array $repo Repository record.
	 * @return true|WP_Error True on success, WP_Error when it cannot be written.
	 */
	public function write( array $repo ) {
		$json = wp_json_encode( $this->build( $repo ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) || '' === $json ) {
			return new WP_Error( 'puck_config_write_failed', 'The config file could not be encoded.' );
		}

		$path = $this->path( $repo );
		if ( is_wp_error( $path ) ) {
			return $path;
		}

		$dir = dirname( $path );
		if ( ! is_dir( $dir ) && function_exists( 'wp_mkdir_p' ) ) {
			wp_mkdir_p( $dir );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writes a plain config file inside a plugin-owned entity directory; WP_Filesystem adds no capability handling here.
		$written = file_put_contents( $path, $json . "\n" );
		if ( false === $written ) {
			return new WP_Error( 'puck_config_write_failed', 'The config file could not be written to the entity directory.' );
		}

		return true;
	}

	/**
	 * Reads and validates a config file from an entity directory.
	 *
	 * @param string $dir Entity directory.
	 * @return array|WP_Error Decoded config, or WP_Error when it is unusable.
	 */
	public function read( $dir ) {
		$path = trailingslashit( (string) $dir ) . self::FILE_NAME;

		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error( 'puck_config_invalid', 'The config file is missing or unreadable.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local config file; wp_remote_get() is for remote URLs only.
		$raw = file_get_contents( $path );
		if ( ! is_string( $raw ) ) {
			return new WP_Error( 'puck_config_invalid', 'The config file could not be read.' );
		}

		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'puck_config_invalid', 'The config file does not contain a valid JSON object.' );
		}

		if ( ! isset( $data['schema_version'] ) || ! is_numeric( $data['schema_version'] ) ) {
			return new WP_Error( 'puck_config_invalid', 'The config file has no valid schema version.' );
		}

		if ( (int) $data['schema_version'] > self::SCHEMA_VERSION ) {
			return new WP_Error( 'puck_config_unsupported_version', 'The config file was written by a newer version of Puck Push & Pull.' );
		}

		$required = array( 'type', 'slug', 'provider', 'owner', 'repo_name', 'branch' );
		foreach ( $required as $key ) {
			if ( ! isset( $data[ $key ] ) ) {
				return new WP_Error( 'puck_config_invalid', sprintf( 'The config file is missing the "%s" field.', $key ) );
			}
		}

		return $data;
	}

	/**
	 * Whether a relative repository path is the config file itself.
	 *
	 * Used by the single-path push filter, so normalising separators here
	 * matches what the manifest scanner records as keys.
	 *
	 * @param string $relative_path Path relative to the entity directory.
	 * @return bool
	 */
	public function is_config_path( $relative_path ) {
		$normalized = ltrim( str_replace( '\\', '/', (string) $relative_path ), '/' );

		return self::FILE_NAME === $normalized;
	}
}
