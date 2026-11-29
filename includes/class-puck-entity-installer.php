<?php
/**
 * Entity Installer
 *
 * Installs a theme or plugin from a Git repository through WordPress's native
 * upgrader, registers the repository, writes its config file, and establishes a
 * clean manifest baseline.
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
 * Installs a Git-hosted theme or plugin into the live WordPress tree.
 *
 * @package Puck_Push_Pull
 */
class Puck_Entity_Installer {

	/**
	 * Repository registry instance.
	 *
	 * @var Puck_Repository_Registry
	 */
	protected $registry;

	/**
	 * Per-entity config file service.
	 *
	 * @var Puck_Entity_Config
	 */
	protected $config;

	/**
	 * Manifest scanner instance.
	 *
	 * @var Puck_Manifest_Scanner
	 */
	protected $scanner;

	/**
	 * Validated local archive path handed to the native upgrader.
	 *
	 * @var string
	 */
	private $install_package_path = '';

	/**
	 * Slug of the entity being installed, used by the source-normalisation filter.
	 *
	 * @var string
	 */
	private $install_slug = '';

	/**
	 * Provider driver for the in-flight install, used by the download-auth filter.
	 *
	 * @var Puck_Git_Provider_Interface|null
	 */
	private $install_provider = null;

	/**
	 * Provider config for the in-flight install.
	 *
	 * @var array
	 */
	private $install_config = array();

	/**
	 * Archive URL of the in-flight install, so auth args stay scoped to it.
	 *
	 * @var string
	 */
	private $install_archive_url = '';

	/**
	 * Token of the in-flight install, redacted from audit reasons.
	 *
	 * @var string
	 */
	private $install_token = '';

	/**
	 * Extraction/install error WordPress hides behind a NULL upgrader result.
	 *
	 * @var WP_Error|null
	 */
	private $install_package_error = null;

	/**
	 * Constructor.
	 *
	 * @param Puck_Repository_Registry $registry Repository registry.
	 * @param Puck_Entity_Config       $config   Per-entity config file service.
	 * @param Puck_Manifest_Scanner    $scanner  Manifest scanner.
	 */
	public function __construct( Puck_Repository_Registry $registry, Puck_Entity_Config $config, Puck_Manifest_Scanner $scanner ) {
		$this->registry = $registry;
		$this->config   = $config;
		$this->scanner  = $scanner;
	}

	/**
	 * Installs a theme or plugin from a Git repository.
	 *
	 * Every step fails closed: a rejected archive is deleted, a failed install
	 * leaves no target directory, and every failure writes an audit row. Tokens
	 * are used for provider calls and request authentication only — never logged.
	 *
	 * @param array $args Install arguments: type, url or provider/owner/repo_name,
	 *                    branch, token, and optional slug, name, channel.
	 * @return array|WP_Error Install summary, or the failure.
	 */
	public function install( array $args ) {
		$type = isset( $args['type'] ) ? sanitize_key( (string) $args['type'] ) : '';

		if ( ! in_array( $type, array( 'theme', 'plugin' ), true ) ) {
			return $this->fail( '', new WP_Error( 'puck_install_invalid_type', 'The entity type must be "theme" or "plugin".' ) );
		}

		$parsed = array();
		if ( ! empty( $args['url'] ) ) {
			$parsed = Puck_Launch_Providers::parse_repository_url( (string) $args['url'] );
			if ( is_wp_error( $parsed ) ) {
				return $this->fail( '', $parsed );
			}
			if ( ! is_array( $parsed ) ) {
				return $this->fail( '', new WP_Error( 'puck_install_invalid_repo', 'The repository URL could not be parsed.' ) );
			}
		}

		// Explicit fields win over anything the URL parser discovered.
		$provider_id = ! empty( $args['provider'] ) ? sanitize_key( (string) $args['provider'] ) : ( isset( $parsed['provider'] ) ? sanitize_key( (string) $parsed['provider'] ) : '' );

		if ( ! in_array( $provider_id, Puck_Launch_Providers::ids(), true ) ) {
			return $this->fail( '', new WP_Error( 'puck_install_provider_not_supported', sprintf( 'The provider "%s" is not supported for direct installation.', $provider_id ) ) );
		}

		$owner     = ! empty( $args['owner'] ) ? sanitize_text_field( (string) $args['owner'] ) : ( isset( $parsed['owner'] ) ? sanitize_text_field( (string) $parsed['owner'] ) : '' );
		$repo_name = ! empty( $args['repo_name'] ) ? sanitize_text_field( (string) $args['repo_name'] ) : ( isset( $parsed['repo_name'] ) ? sanitize_text_field( (string) $parsed['repo_name'] ) : '' );
		$owner     = trim( $owner );
		$repo_name = trim( $repo_name );

		// Allowlist, not a blacklist: the owner may contain '/' for GitLab
		// subgroups, but neither field may contain traversal or separators.
		if ( 1 !== preg_match( '#^[A-Za-z0-9_.\-/]{1,255}$#', $owner ) || 1 !== preg_match( '#^[A-Za-z0-9_.-]{1,255}$#', $repo_name ) || false !== strpos( $owner, '..' ) || false !== strpos( $repo_name, '..' ) ) {
			return $this->fail( '', new WP_Error( 'puck_install_invalid_repo', 'The repository owner and name must contain only letters, numbers, dots, dashes, and underscores.' ) );
		}

		$slug = sanitize_key( ! empty( $args['slug'] ) ? (string) $args['slug'] : $repo_name );
		if ( '' === $slug || '.' === $slug || '..' === $slug || 1 !== preg_match( '/^[a-z0-9_-]+$/', $slug ) ) {
			return $this->fail( '', new WP_Error( 'puck_install_invalid_repo', 'The entity slug is empty or invalid.' ) );
		}

		$dir     = 'theme' === $type ? trailingslashit( get_theme_root() ) . $slug : trailingslashit( WP_PLUGIN_DIR ) . $slug;
		$repo_id = sanitize_key( $type . '-' . $slug );

		if ( is_dir( $dir ) ) {
			return $this->fail( $repo_id, new WP_Error( 'puck_install_target_exists', sprintf( 'A %s named "%s" already exists; installation will not overwrite it.', $type, $slug ) ) );
		}

		$branch  = ! empty( $args['branch'] ) ? sanitize_text_field( (string) $args['branch'] ) : 'main';
		$channel = ! empty( $args['channel'] ) && 'release' === $args['channel'] ? 'release' : 'branch';
		$token   = isset( $args['token'] ) ? trim( (string) $args['token'] ) : '';
		$name    = ! empty( $args['name'] ) ? sanitize_text_field( (string) $args['name'] ) : $repo_name;

		$metadata = isset( $parsed['metadata'] ) && is_array( $parsed['metadata'] ) ? $parsed['metadata'] : array();

		if ( ! empty( $args['url'] ) ) {
			$repo_url = esc_url_raw( (string) $args['url'] );
		} else {
			$hosts    = array(
				'github'    => 'https://github.com',
				'gitlab'    => 'https://gitlab.com',
				'bitbucket' => 'https://bitbucket.org',
			);
			$base     = ! empty( $metadata['enterprise_url'] ) ? untrailingslashit( (string) $metadata['enterprise_url'] ) : $hosts[ $provider_id ];
			$repo_url = esc_url_raw( $base . '/' . $owner . '/' . $repo_name );
		}

		$provider_config = array(
			'owner'     => $owner,
			'repo_name' => $repo_name,
			'token'     => $token,
			'metadata'  => $metadata,
		);

		$archive         = '';
		$install_started = false;
		$succeeded       = false;

		$this->install_package_path  = '';
		$this->install_slug          = $slug;
		$this->install_provider      = null;
		$this->install_config        = array();
		$this->install_archive_url   = '';
		$this->install_token         = $token;
		$this->install_package_error = null;

		try {
			$plugin   = puck_push_pull();
			$provider = $plugin->get_provider( $provider_id );
			if ( ! $provider ) {
				return $this->fail( $repo_id, new WP_Error( 'puck_provider_not_found', sprintf( 'Provider "%s" is not registered.', $provider_id ) ) );
			}

			$connection = $provider->test_connection( $provider_config );
			if ( is_wp_error( $connection ) ) {
				return $this->fail( $repo_id, new WP_Error( 'puck_install_connection_failed', $this->redact( $connection->get_error_message() ) ) );
			}
			if ( is_array( $connection ) && isset( $connection['success'] ) && false === $connection['success'] ) {
				$reason = isset( $connection['message'] ) ? sanitize_text_field( (string) $connection['message'] ) : 'The provider rejected the credentials or repository access.';
				return $this->fail( $repo_id, new WP_Error( 'puck_install_connection_failed', $this->redact( $reason ) ) );
			}

			$commit = $provider->get_branch_commit( $provider_config, $branch );
			if ( is_wp_error( $commit ) ) {
				return $this->fail( $repo_id, $commit );
			}
			$sha = is_array( $commit ) && isset( $commit['sha'] ) ? sanitize_text_field( (string) $commit['sha'] ) : '';
			if ( '' === $sha ) {
				return $this->fail( $repo_id, new WP_Error( 'puck_install_failed', 'The provider did not report a commit SHA for the branch.' ) );
			}

			// Pin the download to the SHA just read. Fetching by branch would let a
			// commit land between the read and the download, stamping one revision
			// while the files on disk are another. Bitbucket in particular serves
			// a stale branch head for a short window after a push.
			$package = $provider->get_archive_package( $provider_config, $sha );
			if ( is_wp_error( $package ) ) {
				return $this->fail( $repo_id, $package );
			}
			if ( ! is_array( $package ) || empty( $package['url'] ) ) {
				return $this->fail( $repo_id, new WP_Error( 'puck_install_failed', 'The provider did not supply an archive URL.' ) );
			}
			$archive_url = (string) $package['url'];

			require_once ABSPATH . 'wp-admin/includes/file.php';

			// The registry does not know this repository yet, so the globally
			// registered download authenticator cannot help. Scope the driver's
			// own credential filter to this one URL until the install finishes.
			$this->install_provider    = $provider;
			$this->install_config      = $provider_config;
			$this->install_archive_url = $archive_url;
			add_filter( 'http_request_args', array( $this, 'authenticate_install_download' ), 10, 2 );

			$archive = download_url( $archive_url, 300 );
			if ( is_wp_error( $archive ) ) {
				return $this->fail( $repo_id, new WP_Error( 'puck_install_download_failed', $archive->get_error_message() ) );
			}

			$validation = Puck_Archive_Sanitizer::validate( $archive );
			if ( is_wp_error( $validation ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- deletes a rejected temporary download so core can never extract it.
				@unlink( $archive );
				$archive = '';

				return $this->fail( $repo_id, $validation );
			}
			$this->install_package_path = $archive;

			add_filter( 'upgrader_pre_download', array( $this, 'provide_validated_package' ), 10, 4 );
			add_filter( 'upgrader_source_selection', array( $this, 'normalize_install_source' ), 20, 4 );
			add_filter( 'upgrader_install_package_result', array( $this, 'capture_install_error' ), 10, 1 );

			if ( ! WP_Filesystem() ) {
				return $this->fail( $repo_id, new WP_Error( 'puck_fs_init_failure', 'WordPress could not initialise the filesystem API, so the entity cannot be installed.' ) );
			}

			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
			$skin         = new Automatic_Upgrader_Skin();
			$install_args = array(
				'clear_destination' => false,
				'clear_working'     => true,
				// Deliberately no `puck_slug`: the globally registered
				// normalizer must not rename a source our own filter owns.
				'hook_extra'        => array( 'puck_install' => true ),
			);

			$install_started = true;
			if ( 'theme' === $type ) {
				require_once ABSPATH . 'wp-admin/includes/theme.php';
				$result = ( new Theme_Upgrader( $skin ) )->install( $archive, $install_args );
			} else {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
				$result = ( new Plugin_Upgrader( $skin ) )->install( $archive, $install_args );
			}

			if ( is_wp_error( $result ) ) {
				return $this->fail( $repo_id, new WP_Error( 'puck_install_failed', 'WordPress could not install the package: ' . $result->get_error_message() ) );
			}
			if ( true !== $result ) {
				// Theme_Upgrader::install() returns NULL (not its WP_Error) when
				// WordPress rejects a package before the post-install stage. Keep
				// the real reason so the operator can fix the package.
				$reason = 'WordPress reported neither success nor an error for the package, so nothing was installed.';
				if ( is_wp_error( $this->install_package_error ) ) {
					$reason = $this->install_package_error->get_error_message();
					$data   = $this->install_package_error->get_error_data();

					// Core puts the actionable detail ("Template is missing", etc.)
					// in error_data while the message stays generic.
					if ( is_string( $data ) && '' !== $data ) {
						$detail  = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $data ) : $data;
						$reason .= ' ' . $detail;
					}
				}

				return $this->fail( $repo_id, new WP_Error( 'puck_install_failed', $reason ) );
			}

			$health = $plugin->silent_upgrader->check_entity_health( $dir, $type, 'after installation' );
			if ( is_wp_error( $health ) ) {
				return $this->fail( $repo_id, $health );
			}

			$record = array(
				'id'          => $repo_id,
				'type'        => $type,
				'slug'        => $slug,
				'name'        => $name,
				'provider'    => $provider_id,
				'repo_url'    => $repo_url,
				'owner'       => $owner,
				'repo_name'   => $repo_name,
				'branch'      => $branch,
				'channel'     => $channel,
				'token'       => $token,
				'metadata'    => $metadata,
				'auto_deploy' => false,
				'auto_push'   => false,
			);

			$saved = $this->registry->save( $record );
			if ( is_wp_error( $saved ) || false === $saved ) {
				$reason = is_wp_error( $saved ) ? $saved->get_error_message() : 'The repository could not be saved.';

				return $this->fail( $repo_id, new WP_Error( 'puck_install_save_failed', $reason ) );
			}

			$saved_record = $this->registry->get( $repo_id );
			if ( ! is_array( $saved_record ) ) {
				return $this->fail( $repo_id, new WP_Error( 'puck_install_save_failed', 'The saved repository could not be read back.' ) );
			}

			$written = $this->config->write( $saved_record );
			if ( is_wp_error( $written ) ) {
				return $this->fail( $repo_id, $written );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writes a plain local stamp file; WP_Filesystem adds no capability handling for plugin-owned paths.
			$stamp_written = file_put_contents( trailingslashit( $dir ) . '.gitcommit', $sha );
			if ( false === $stamp_written ) {
				return $this->fail( $repo_id, new WP_Error( 'puck_install_failed', 'The installed entity could not be stamped with the commit SHA.' ) );
			}

			$tree = $this->scanner->scan_directory( $dir );
			if ( ! $this->scanner->save_manifest( $repo_id, $sha, $tree ) ) {
				return $this->fail( $repo_id, new WP_Error( 'puck_manifest_write_failed', 'The manifest baseline could not be written.' ) );
			}

			$this->registry->record_revisions(
				$repo_id,
				array(
					'remote_head' => $sha,
					'pushed'      => $sha,
					'deployed'    => $sha,
				)
			);
			$this->registry->update_status( $repo_id, 'in_sync', 'Installed from ' . $provider_id );

			delete_transient( 'puck_update_' . $repo_id );
			delete_transient( 'update_themes' );
			delete_transient( 'update_plugins' );

			if ( 'theme' === $type ) {
				wp_clean_themes_cache();
			} else {
				wp_clean_plugins_cache();
			}

			Puck_Audit_Logger::log(
				$repo_id,
				Puck_Audit_Logger::ACTION_PULL,
				Puck_Audit_Logger::STATUS_SUCCESS,
				sprintf( 'Installed %s %s from %s/%s/%s', $type, $slug, $provider_id, $owner, $repo_name )
			);

			$succeeded = true;

			return array(
				'success'     => true,
				'slug'        => $slug,
				'repo_id'     => $repo_id,
				'commit_sha'  => $sha,
				'config_file' => $this->config->path( $record ),
				'message'     => sprintf( 'Installed %s %s from %s/%s/%s.', $type, $slug, $provider_id, $owner, $repo_name ),
			);
		} finally {
			remove_filter( 'http_request_args', array( $this, 'authenticate_install_download' ), 10 );
			remove_filter( 'upgrader_pre_download', array( $this, 'provide_validated_package' ), 10 );
			remove_filter( 'upgrader_source_selection', array( $this, 'normalize_install_source' ), 20 );
			remove_filter( 'upgrader_install_package_result', array( $this, 'capture_install_error' ), 10 );

			$this->install_package_path  = '';
			$this->install_slug          = '';
			$this->install_provider      = null;
			$this->install_config        = array();
			$this->install_archive_url   = '';
			$this->install_token         = '';
			$this->install_package_error = null;

			if ( ! $succeeded ) {
				if ( is_string( $archive ) && '' !== $archive && is_file( $archive ) ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- removes the temporary download this install created on failure.
					@unlink( $archive );
				}

				if ( $install_started ) {
					$this->delete_directory( $dir );
				}
			}
		}
	}

	/**
	 * Filters HTTP request arguments for the archive download only.
	 *
	 * The provider's own scoping rules decide whether credentials belong on a
	 * request (for example, GitHub strips Authorization on codeload redirects).
	 * The resulting args are never logged: they carry a bearer token.
	 *
	 * @param array  $args Request arguments.
	 * @param string $url  Request URL.
	 * @return array Filtered request arguments.
	 */
	public function authenticate_install_download( $args, $url ) {
		if ( null === $this->install_provider || '' === $this->install_archive_url || $url !== $this->install_archive_url ) {
			return $args;
		}

		return $this->install_provider->filter_http_args( $args, $url, $this->install_config );
	}

	/**
	 * Supplies the already validated archive so core skips its own download.
	 *
	 * @param string|false|WP_Error $reply      Earlier filter reply.
	 * @param string                $package    Package URL or path (unused).
	 * @param object|null           $upgrader   Upgrader instance (unused).
	 * @param array                 $hook_extra Hook context (unused).
	 * @return string|false|WP_Error Validated path, or the earlier reply.
	 */
	public function provide_validated_package( $reply, $package = '', $upgrader = null, $hook_extra = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- signature mandated by upgrader_pre_download.
		if ( '' !== $this->install_package_path ) {
			return $this->install_package_path;
		}

		return $reply;
	}

	/**
	 * Normalises the extracted package folder to the requested entity slug.
	 *
	 * The context passed on contains `puck_slug` only for this scoped filter;
	 * the upgrader itself receives a hook_extra without it so the globally
	 * registered normalizer cannot rename the same source twice.
	 *
	 * @param string      $source        Extracted source directory.
	 * @param string      $remote_source Remote source path.
	 * @param object|null $upgrader      Upgrader instance.
	 * @param array       $hook_extra    Hook context (unused).
	 * @return string|WP_Error Normalised source path.
	 */
	public function normalize_install_source( $source, $remote_source = '', $upgrader = null, $hook_extra = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- signature mandated by upgrader_source_selection.
		// WordPress passes an extraction failure through this filter as a
		// WP_Error. Forward it untouched — a normaliser must never turn an
		// unzip error into a TypeError.
		if ( is_wp_error( $source ) || '' === $this->install_slug ) {
			return $source;
		}

		$normalizer = new Puck_Folder_Normalizer( $this->registry );

		return $normalizer->normalize_source_folder( $source, $remote_source, $upgrader, array( 'puck_slug' => $this->install_slug ) );
	}

	/**
	 * Captures the upgrader's own error before core reduces it to NULL.
	 *
	 * @param array|WP_Error $result WP_Upgrader::install_package() result.
	 * @return array|WP_Error Unchanged result.
	 */
	public function capture_install_error( $result ) {
		if ( is_wp_error( $result ) ) {
			$this->install_package_error = $result;
		}

		return $result;
	}

	/**
	 * Writes a failed-audit row and hands the error back unchanged.
	 *
	 * @param string   $repo_id Best-effort repository ID.
	 * @param WP_Error $error   Failure to report.
	 * @return WP_Error
	 */
	private function fail( $repo_id, WP_Error $error ) {
		Puck_Audit_Logger::log( $repo_id, Puck_Audit_Logger::ACTION_PULL, Puck_Audit_Logger::STATUS_FAILED, $this->redact( $error->get_error_message() ) );

		return $error;
	}

	/**
	 * Removes the in-flight token from a human-readable message.
	 *
	 * Provider-generated errors are outside this plugin's control, so the only
	 * reliable place to keep a credential out of the audit trail is here.
	 *
	 * @param string $message Message to clean.
	 * @return string
	 */
	private function redact( $message ) {
		if ( '' === $this->install_token ) {
			return (string) $message;
		}

		return str_replace( $this->install_token, '[redacted]', (string) $message );
	}

	/**
	 * Removes a partially created entity directory after a failed install.
	 *
	 * @param string $dir Absolute entity directory.
	 * @return void
	 */
	private function delete_directory( $dir ) {
		if ( ! is_string( $dir ) || '' === $dir || ! is_dir( $dir ) ) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- cleanup of a directory this install just created.
				@rmdir( $item->getPathname() );
			} else {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- cleanup of a file this install just created.
				@unlink( $item->getPathname() );
			}
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- cleanup of a directory this install just created.
		@rmdir( $dir );
	}
}
