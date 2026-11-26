<?php
/**
 * Update Manager
 *
 * Intercepts WordPress core update transients (themes & plugins), evaluates
 * remote releases and commits, applies the Synthetic Micro-Timestamp SemVer
 * algorithm, hooks into plugins_api for modal views, and hooks into
 * http_request_args for download authentication.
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
 * Checks pinned remote revisions against installed versions and drives the
 * native WordPress update flow.
 *
 * @package Puck_Push_Pull
 */
class Puck_Update_Manager {

	/**
	 * Repository registry.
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
	 * Attaches core update filters and download hooks.
	 */
	public function register_hooks() {
		// Theme update transient hooks.
		add_filter( 'pre_set_site_transient_update_themes', array( $this, 'filter_theme_transient' ) );
		add_filter( 'site_transient_update_themes', array( $this, 'filter_theme_transient' ) );

		// Plugin update transient hooks.
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'filter_plugin_transient' ) );
		add_filter( 'site_transient_update_plugins', array( $this, 'filter_plugin_transient' ) );

		// HTTP download authentication hook.
		add_filter( 'http_request_args', array( $this, 'authenticate_download_request' ), 10, 2 );

		// AWS CodeCommit has no archive endpoint. The package reference is an
		// internal `puck-aws://` locator; build the ZIP before WordPress tries to
		// download it as a URL.
		add_filter( 'upgrader_pre_download', array( $this, 'provide_local_package' ), 5, 3 );

		// Native plugins_api hook for "View version details" modal in plugins.php.
		add_filter( 'plugins_api', array( $this, 'filter_plugins_api' ), 20, 3 );

		// Post upgrade cleanup.
		add_action( 'upgrader_process_complete', array( $this, 'on_upgrade_complete' ), 10, 2 );

		// Attach in-plugin update messages.
		add_action( 'admin_init', array( $this, 'register_plugin_row_notices' ) );
	}

	/**
	 * Registers custom update notices under plugin rows in wp-admin/plugins.php.
	 *
	 * @return void
	 */
	public function register_plugin_row_notices() {
		$plugins = $this->registry->get_by_type( 'plugin' );
		foreach ( $plugins as $repo ) {
			$file = $this->registry->resolve_plugin_file( $repo );
			if ( ! empty( $file ) ) {
				add_action( 'in_plugin_update_message-' . $file, array( $this, 'render_plugin_update_notice' ), 10, 2 );
			}
		}
	}

	/**
	 * Renders custom Git branch update message on the plugins.php table row.
	 *
	 * @param array  $plugin_data Plugin metadata (unused).
	 * @param object $response    Update response object.
	 * @return void
	 */
	public function render_plugin_update_notice( $plugin_data, $response ) {
		$repo = $this->registry->get_by_slug( dirname( $response->plugin ), 'plugin' );
		if ( ! $repo ) {
			$repo = $this->registry->get_by_slug( basename( $response->plugin, '.php' ), 'plugin' );
		}
		if ( ! $repo ) {
			return;
		}

		$branch     = ! empty( $repo['branch'] ) ? $repo['branch'] : 'main';
		$deploy_url = wp_nonce_url(
			admin_url( 'admin.php?page=puck-push-pull&action=deploy&repo=' . $repo['id'] ),
			'puck_deploy_' . $repo['id']
		);

		echo '<br/><span style="display:inline-flex; align-items:center; gap:6px; color:#059669; font-weight:600; margin-top:4px;">';
		echo '<span class="dashicons dashicons-randomize" style="font-size:16px;width:16px;height:16px;"></span> ';
		printf(
			/* translators: 1: Git branch name */
			esc_html__( 'Git Synchronized via Puck Push & Pull (Branch: %1$s).', 'puck-push-pull' ),
			'<code>' . esc_html( $branch ) . '</code>'
		);
		echo '</span>';
	}

	/**
	 * Filters theme update transients.
	 *
	 * @param object $transient Theme update transient.
	 * @return object
	 */
	public function filter_theme_transient( $transient ) {
		if ( empty( $transient ) || ! is_object( $transient ) ) {
			$transient = new stdClass();
		}

		$themes = $this->registry->get_by_type( 'theme' );
		foreach ( $themes as $repo ) {
			$update = $this->check_entity_update( $repo );
			if ( $update && ! empty( $update['has_update'] ) ) {
				$transient->response[ $repo['slug'] ] = array(
					'theme'        => $repo['slug'],
					'new_version'  => $update['new_version'],
					'url'          => $update['url'],
					'package'      => $update['package'],
					'requires'     => '6.0',
					'requires_php' => '7.4',
				);
				if ( isset( $transient->no_update[ $repo['slug'] ] ) ) {
					unset( $transient->no_update[ $repo['slug'] ] );
				}
			} else {
				if ( isset( $transient->response[ $repo['slug'] ] ) ) {
					unset( $transient->response[ $repo['slug'] ] );
				}
				$current_version                       = $this->detect_installed_version( $repo );
				$transient->no_update[ $repo['slug'] ] = array(
					'theme'        => $repo['slug'],
					'new_version'  => $current_version,
					'url'          => $update ? $update['url'] : '',
					'package'      => '',
					'requires'     => '6.0',
					'requires_php' => '7.4',
				);
			}
		}

		return $transient;
	}

	/**
	 * Filters plugin update transients.
	 *
	 * @param object $transient Plugin update transient.
	 * @return object
	 */
	public function filter_plugin_transient( $transient ) {
		if ( empty( $transient ) || ! is_object( $transient ) ) {
			$transient = new stdClass();
		}

		$plugins = $this->registry->get_by_type( 'plugin' );
		foreach ( $plugins as $repo ) {
			$file = $this->registry->resolve_plugin_file( $repo );
			if ( empty( $file ) ) {
				continue;
			}

			$update = $this->check_entity_update( $repo );
			if ( $update && ! empty( $update['has_update'] ) ) {
				$obj               = new stdClass();
				$obj->id           = $repo['id'];
				$obj->slug         = $repo['slug'];
				$obj->plugin       = $file;
				$obj->new_version  = $update['new_version'];
				$obj->url          = $update['url'];
				$obj->package      = $update['package'];
				$obj->requires     = '6.0';
				$obj->requires_php = '7.4';
				$obj->icons        = array( 'default' => plugins_url( 'assets/images/icon.svg', PUCK_PLUGIN_FILE ) );

				$transient->response[ $file ] = $obj;
				if ( isset( $transient->no_update[ $file ] ) ) {
					unset( $transient->no_update[ $file ] );
				}
			} else {
				if ( isset( $transient->response[ $file ] ) ) {
					unset( $transient->response[ $file ] );
				}
				$current_version   = $this->detect_installed_version( $repo );
				$obj               = new stdClass();
				$obj->id           = $repo['id'];
				$obj->slug         = $repo['slug'];
				$obj->plugin       = $file;
				$obj->new_version  = $current_version;
				$obj->url          = $update ? $update['url'] : '';
				$obj->package      = '';
				$obj->requires     = '6.0';
				$obj->requires_php = '7.4';

				$transient->no_update[ $file ] = $obj;
			}
		}

		return $transient;
	}

	/**
	 * Intercepts plugins_api queries for tracked plugins.
	 *
	 * When an admin clicks "View version details" on the Plugins screen,
	 * WordPress queries the plugins_api to populate the lightbox modal.
	 *
	 * @param false|object|array $result Default result.
	 * @param string             $action 'plugin_information'.
	 * @param object             $args Query parameters.
	 * @return false|object
	 */
	public function filter_plugins_api( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) ) {
			return $result;
		}

		$repo = $this->registry->get_by_slug( $args->slug, 'plugin' );
		if ( ! $repo ) {
			return $result;
		}

		$provider = puck_push_pull()->get_provider( $repo['provider'] );
		$update   = $this->check_entity_update( $repo );
		$version  = $update ? $update['new_version'] : $this->detect_installed_version( $repo );

		$res                = new stdClass();
		$res->name          = $repo['name'];
		$res->slug          = $repo['slug'];
		$res->version       = $version;
		$res->author        = sprintf( '<a href="%s">%s</a>', esc_url( $repo['repo_url'] ), esc_html( $repo['owner'] ) );
		$res->homepage      = $repo['repo_url'];
		$res->download_link = $update ? $update['package'] : '';
		$res->requires      = '6.0';
		$res->tested        = '6.7';
		$res->requires_php  = '7.4';
		$res->last_updated  = gmdate( 'Y-m-d' );
		$res->sections      = array(
			'description' => sprintf(
				'<p>%s</p><p><strong>%s:</strong> <code>%s</code></p><p><strong>%s:</strong> <code>%s</code></p>',
				esc_html__( 'Git-managed plugin powered by Puck Push & Pull continuous deployment engine.', 'puck-push-pull' ),
				esc_html__( 'Provider', 'puck-push-pull' ),
				esc_html( ucfirst( $repo['provider'] ) ),
				esc_html__( 'Tracking Branch', 'puck-push-pull' ),
				esc_html( $repo['branch'] )
			),
			'changelog'   => sprintf(
				'<p>%s</p><p><a href="%s" target="_blank" rel="noopener noreferrer">%s &rarr;</a></p>',
				esc_html__( 'View the complete commit history directly on your remote repository:', 'puck-push-pull' ),
				esc_url( $repo['repo_url'] ),
				esc_html__( 'View Git Commits', 'puck-push-pull' )
			),
		);

		return $res;
	}

	/**
	 * Public helper to check update status for a repo ID or repo array.
	 *
	 * @param string|array $repo Repo ID or repo configuration array.
	 * @return array|null
	 */
	public function check_update( $repo ) {
		if ( is_string( $repo ) ) {
			$repo = $this->registry->get( $repo );
		}
		if ( empty( $repo ) || ! is_array( $repo ) ) {
			return null;
		}
		return $this->check_entity_update( $repo );
	}

	/**
	 * Evaluates whether an update is available for a repository entity.
	 *
	 * @param array $repo Repository config.
	 * @return array|null
	 */
	public function check_entity_update( array $repo ) {
		$cache_key = 'puck_update_' . $repo['id'];
		$cached    = get_transient( $cache_key );
		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		$provider = puck_push_pull()->get_provider( $repo['provider'] );
		if ( ! $provider ) {
			return null;
		}

		$current_version = $this->detect_installed_version( $repo );
		$installed_sha   = $this->detect_installed_commit( $repo );

		$update_data = array(
			'has_update'  => false,
			'new_version' => $current_version,
			'url'         => ! empty( $repo['repo_url'] ) ? $repo['repo_url'] : '',
			'package'     => '',
		);

		$release = null;
		if ( 'release' === $repo['channel'] ) {
			$release = $provider->get_latest_release( $repo );
		}

		// Some providers (CodeCommit) have no release objects and return a
		// commit-shaped array without a tag name. Compare the branch head in
		// that case rather than silently reporting "in sync" forever.
		if ( 'release' === $repo['channel'] && ! is_wp_error( $release ) && ! empty( $release['tag_name'] ) ) {
			// Tagged release channel.
			$remote_ver = ltrim( $release['tag_name'], 'v' );
			if ( version_compare( $current_version, $remote_ver, '<' ) ) {
				$archive = $provider->get_archive_package( $repo, $release['tag_name'] );
				$package = ! is_wp_error( $archive ) && ! empty( $archive['url'] ) ? $archive['url'] : '';

				// WordPress renders "Update now" from this flag. Without a
				// package it would offer an update that cannot be installed.
				if ( '' !== $package ) {
					$update_data['has_update']  = true;
					$update_data['new_version'] = $remote_ver;
					$update_data['package']     = $package;
				}
			}
		} else {
			// Continuous commit branch channel (e.g. main).
			$branch = ! empty( $repo['branch'] ) ? $repo['branch'] : 'main';
			$commit = $provider->get_branch_commit( $repo, $branch );

			if ( ! is_wp_error( $commit ) && ! empty( $commit['sha'] ) ) {
				if ( $commit['sha'] !== $installed_sha ) {
					// Synthetic Micro-Timestamp SemVer algorithm.
					$timestamp         = ! empty( $commit['timestamp'] ) ? $commit['timestamp'] : time();
					$synthetic_version = $current_version . '.git.' . gmdate( 'Ymd.Hi', $timestamp );

					$archive = $provider->get_archive_package( $repo, $commit['sha'] );
					$package = ! is_wp_error( $archive ) && ! empty( $archive['url'] ) ? $archive['url'] : '';

					// WordPress renders "Update now" from this flag. Without a
					// package it would offer an update that cannot be installed.
					if ( '' !== $package ) {
						$update_data['has_update']  = true;
						$update_data['new_version'] = $synthetic_version;
						$update_data['package']     = $package;
						$update_data['remote_sha']  = $commit['sha'];
					}
				}
			}
		}

		// Cache check for 10 minutes.
		set_transient( $cache_key, $update_data, 10 * MINUTE_IN_SECONDS );

		return $update_data;
	}

	/**
	 * Detects installed version from style.css or plugin header.
	 *
	 * @param array $repo Repository config.
	 * @return string
	 */
	public function detect_installed_version( array $repo ) {
		$dir = $this->registry->get_entity_path( $repo );

		if ( 'theme' === $repo['type'] ) {
			$style = trailingslashit( $dir ) . 'style.css';
			if ( file_exists( $style ) && function_exists( 'get_file_data' ) ) {
				$data = get_file_data( $style, array( 'Version' => 'Version' ) );
				if ( ! empty( $data['Version'] ) ) {
					return trim( $data['Version'] );
				}
			}
		} else {
			$plugin_file = $this->registry->resolve_plugin_file( $repo );
			$path        = trailingslashit( WP_PLUGIN_DIR ) . $plugin_file;

			if ( file_exists( $path ) && function_exists( 'get_file_data' ) ) {
				$data = get_file_data( $path, array( 'Version' => 'Version' ) );
				if ( ! empty( $data['Version'] ) ) {
					return trim( $data['Version'] );
				}
			}
		}

		return '1.0.0';
	}

	/**
	 * Detects currently installed commit SHA.
	 *
	 * @param array $repo Repository config.
	 * @return string
	 */
	public function detect_installed_commit( array $repo ) {
		if ( ! empty( $repo['last_deployed_sha'] ) ) {
			return $repo['last_deployed_sha'];
		}

		// Legacy records predate the split and only carry `last_commit_sha`.
		if ( ! empty( $repo['last_commit_sha'] ) ) {
			return $repo['last_commit_sha'];
		}

		$dir = $this->registry->get_entity_path( $repo );

		// Check .gitcommit stamp file.
		$stamp = trailingslashit( $dir ) . '.gitcommit';
		if ( file_exists( $stamp ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local stamp file; wp_remote_get() is for remote URLs only.
			$sha = trim( (string) file_get_contents( $stamp ) );
			if ( ! empty( $sha ) ) {
				return $sha;
			}
		}

		// Check local .git/HEAD if cloned.
		$head = trailingslashit( $dir ) . '.git/HEAD';
		if ( file_exists( $head ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the local .git pointer file; wp_remote_get() is for remote URLs only.
			$content = trim( (string) file_get_contents( $head ) );
			if ( 0 === strpos( $content, 'ref:' ) ) {
				$ref_rel  = trim( substr( $content, 4 ) );
				$ref_path = trailingslashit( $dir ) . '.git/' . $ref_rel;
				if ( file_exists( $ref_path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the local .git ref file; wp_remote_get() is for remote URLs only.
					return trim( (string) file_get_contents( $ref_path ) );
				}
			} elseif ( preg_match( '/^[0-9a-f]{40}$/i', $content ) ) {
				return $content;
			}
		}

		return '';
	}

	/**
	 * Supplies a locally built package for providers without an archive URL.
	 *
	 * WordPress applies `upgrader_pre_download` before it requests the package
	 * URL. Returning a filesystem path here makes the normal upgrader install a
	 * package that was assembled from the provider's API, which is how AWS
	 * CodeCommit deploys without pretending an archive endpoint exists.
	 *
	 * @param string|false|WP_Error $reply   Existing reply from an earlier filter.
	 * @param string                $package Package URL.
	 * @param object                $upgrader Upgrader instance (unused).
	 * @return string|false|WP_Error Local path, unchanged reply, or error.
	 */
	public function provide_local_package( $reply, $package, $upgrader = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- signature mandated by the upgrader_pre_download filter.
		if ( false !== $reply ) {
			return $reply;
		}

		$parts = wp_parse_url( (string) $package );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || 'puck-aws' !== strtolower( (string) $parts['scheme'] ) ) {
			return $reply;
		}

		$query = array();
		if ( ! empty( $parts['query'] ) ) {
			parse_str( (string) $parts['query'], $query );
		}

		$repo_id = isset( $query['id'] ) ? sanitize_key( $query['id'] ) : '';
		$ref     = isset( $query['ref'] ) ? sanitize_text_field( (string) $query['ref'] ) : 'main';
		$repo    = $this->registry->get( $repo_id );

		if ( ! $repo || 'aws' !== $repo['provider'] ) {
			return new WP_Error( 'puck_aws_package_repo', 'The CodeCommit package locator does not name a tracked AWS repository.' );
		}

		$provider = puck_push_pull()->get_provider( 'aws' );
		if ( ! $provider instanceof Puck_Provider_AWS ) {
			return new WP_Error( 'puck_aws_package_provider', 'The AWS CodeCommit provider is not available.' );
		}

		return $provider->build_local_archive( $repo, $ref );
	}

	/**
	 * Filters HTTP request arguments during zipball package downloads.
	 *
	 * @param array  $args Request arguments.
	 * @param string $url Download URL.
	 * @return array
	 */
	public function authenticate_download_request( array $args, $url ) {
		$all = $this->registry->get_all();
		foreach ( $all as $repo ) {
			$provider = puck_push_pull()->get_provider( $repo['provider'] );
			if ( $provider ) {
				$args = $provider->filter_http_args( $args, $url, $repo );
			}
		}

		return $args;
	}

	/**
	 * Flushes transients when an upgrader finishes.
	 *
	 * @param WP_Upgrader $upgrader  Upgrader instance (unused; signature-mandated by the hook).
	 * @param array       $hook_extra Hook metadata (unused; signature-mandated by the hook).
	 * @return void
	 */
	public function on_upgrade_complete( $upgrader, array $hook_extra ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature mandated by the upgrader_process_complete hook (2 args).
		$all = $this->registry->get_all();
		foreach ( $all as $repo ) {
			delete_transient( 'puck_update_' . $repo['id'] );
		}
	}
}
