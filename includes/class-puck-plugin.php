<?php
/**
 * Main Plugin Container & Lifecycle Manager
 *
 * Singleton class that wires together all subsystems, provider drivers,
 * REST routes, and admin interfaces.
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
 * Main Plugin Container & Lifecycle Manager.
 *
 * @package Puck_Push_Pull
 */
final class Puck_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Puck_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Repository registry.
	 *
	 * @var Puck_Repository_Registry
	 */
	public $registry;

	/**
	 * Manifest scanner.
	 *
	 * @var Puck_Manifest_Scanner
	 */
	public $scanner;

	/**
	 * Backup manager.
	 *
	 * @var Puck_Backup_Manager
	 */
	public $backup_manager;

	/**
	 * Folder normalizer.
	 *
	 * @var Puck_Folder_Normalizer
	 */
	public $folder_normalizer;

	/**
	 * Silent upgrader.
	 *
	 * @var Puck_Silent_Upgrader
	 */
	public $silent_upgrader;

	/**
	 * Background deploy queue.
	 *
	 * @var Puck_Deploy_Queue
	 */
	public $deploy_queue;

	/**
	 * Update manager.
	 *
	 * @var Puck_Update_Manager
	 */
	public $update_manager;

	/**
	 * Push manager.
	 *
	 * @var Puck_Push_Manager
	 */
	public $push_manager;

	/**
	 * Per-entity config file service.
	 *
	 * @var Puck_Entity_Config
	 */
	public $config;

	/**
	 * Git repository installer.
	 *
	 * @var Puck_Entity_Installer
	 */
	public $installer;

	/**
	 * Webhook controller.
	 *
	 * @var Puck_Webhook_Controller
	 */
	public $webhook_controller;

	/**
	 * Admin REST API.
	 *
	 * @var Puck_Rest_API
	 */
	public $rest_api;

	/**
	 * Admin screens controller.
	 *
	 * @var Puck_Admin
	 */
	public $admin;

	/**
	 * Scheduled maintenance events.
	 *
	 * @var Puck_Cron
	 */
	public $cron;

	/**
	 * Registered Git providers.
	 *
	 * @var array<string, Puck_Git_Provider_Interface>
	 */
	protected $providers = array();

	/**
	 * Access singleton instance.
	 *
	 * @return Puck_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}

		return self::$instance;
	}

	/**
	 * Boots all subsystems and registers hooks.
	 *
	 * @return void
	 */
	private function boot() {
		// Initialize Core Services.
		// The registry owns each repository's manifest baseline, so it is built
		// after the scanner and can purge that derived state on delete or re-target.
		$this->scanner  = new Puck_Manifest_Scanner();
		$this->registry = new Puck_Repository_Registry( $this->scanner );

		$this->backup_manager     = new Puck_Backup_Manager();
		$this->folder_normalizer  = new Puck_Folder_Normalizer( $this->registry );
		$this->silent_upgrader    = new Puck_Silent_Upgrader( $this->registry, $this->backup_manager );
		$this->deploy_queue       = new Puck_Deploy_Queue( $this->registry, $this->silent_upgrader );
		$this->update_manager     = new Puck_Update_Manager( $this->registry );
		$this->push_manager       = new Puck_Push_Manager( $this->registry, $this->scanner );
		$this->config             = new Puck_Entity_Config( $this->registry );
		$this->installer          = new Puck_Entity_Installer( $this->registry, $this->config, $this->scanner );
		$this->webhook_controller = new Puck_Webhook_Controller( $this->registry, $this->deploy_queue );
		$this->rest_api           = new Puck_Rest_API( $this->registry, $this->push_manager, $this->silent_upgrader, $this->backup_manager, $this->deploy_queue );
		$this->admin              = new Puck_Admin( $this->registry, $this->push_manager, $this->update_manager );
		$this->cron               = new Puck_Cron( $this->registry, $this->update_manager, $this->push_manager );

		// Register Provider Drivers.
		$this->register_providers();

		// Attach Hooks.
		$this->folder_normalizer->register_hooks();
		$this->update_manager->register_hooks();
		$this->cron->register_hooks();
		$this->deploy_queue->register_hooks();
		add_action( 'init', array( $this, 'load_textdomain' ) );
		$this->admin->register_hooks();

		add_action( 'rest_api_init', array( $this->webhook_controller, 'register_routes' ) );
		add_action( 'rest_api_init', array( $this->rest_api, 'register_routes' ) );

		// Register fatal error rollback guard on shutdown.
		register_shutdown_function( array( 'Puck_Backup_Manager', 'shutdown_rollback_guard' ) );
	}

	/**
	 * Registers provider instances into the driver SPI registry.
	 *
	 * @return void
	 */
	protected function register_providers() {
		$drivers = array(
			new Puck_Provider_GitHub(),
			new Puck_Provider_GitLab(),
			new Puck_Provider_Bitbucket(),
			new Puck_Provider_Gitea(),
			new Puck_Provider_Codeberg(),
			new Puck_Provider_Azure(),
			new Puck_Provider_AWS(),
		);

		foreach ( $drivers as $driver ) {
			$this->providers[ $driver->get_id() ] = $driver;
		}
	}

	/**
	 * Retrieves a Git provider driver by ID.
	 *
	 * @param string $id Provider identifier ('github', 'gitlab', etc.).
	 * @return Puck_Git_Provider_Interface|null
	 */
	public function get_provider( $id ) {
		return isset( $this->providers[ $id ] ) ? $this->providers[ $id ] : null;
	}

	/**
	 * Returns all registered provider drivers.
	 *
	 * @return array<string, Puck_Git_Provider_Interface>
	 */
	public function get_providers() {
		return $this->providers;
	}

	/**
	 * Loads bundled translations.
	 *
	 * The header declares `Text Domain` and `Domain Path: /languages`, but those
	 * only take effect for plugins distributed through WordPress.org. On a
	 * self-hosted install nothing is loaded unless this runs, so a language pack
	 * dropped into `languages/` would silently do nothing. Hooked to `init`
	 * rather than run at load time, as WP 6.7+ expects.
	 *
	 * @return void
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'puck-push-pull', false, dirname( plugin_basename( PUCK_PLUGIN_FILE ) ) . '/languages' );
	}
}
