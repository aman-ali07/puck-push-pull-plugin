<?php
/**
 * Plugin Name:       Puck Push & Pull
 * Plugin URI:        https://github.com/aman-ali07/Puck-Push-Pull
 * Description:       Multi-platform bidirectional Git synchronization engine for WordPress. Push and deploy themes and plugins across GitHub, GitLab, Bitbucket, Gitea, Azure DevOps, and AWS CodeCommit.
 * Version:           1.1.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Harsh Trivedi
 * Author URI:        https://harsh98trivedi.github.io/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       puck-push-pull
 * Domain Path:       /languages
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
 * @package           Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

// Plugin Core Constants.
define( 'PUCK_VERSION', '1.1.1' );
define( 'PUCK_DB_VERSION', '1.1.1' );
define( 'PUCK_PLUGIN_FILE', __FILE__ );
define( 'PUCK_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

// Load Subsystems.
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-secret-vault.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-audit-logger.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-webhook-event-store.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-operation-lock.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-cron.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-repository-registry.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-manifest-scanner.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-backup-manager.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-folder-normalizer.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-archive-sanitizer.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-launch-providers.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-entity-config.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-entity-installer.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-silent-upgrader.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-deploy-queue.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-update-manager.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-push-manager.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-webhook-controller.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-rest-api.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-admin.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-activator.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-deactivator.php';
require_once PUCK_PLUGIN_DIR . 'includes/class-puck-plugin.php';

// Provider SPI & Drivers.
require_once PUCK_PLUGIN_DIR . 'providers/interface-puck-provider.php';
require_once PUCK_PLUGIN_DIR . 'providers/class-puck-abstract-provider.php';
require_once PUCK_PLUGIN_DIR . 'providers/class-puck-provider-github.php';
require_once PUCK_PLUGIN_DIR . 'providers/class-puck-provider-gitlab.php';
require_once PUCK_PLUGIN_DIR . 'providers/class-puck-provider-bitbucket.php';
require_once PUCK_PLUGIN_DIR . 'providers/class-puck-provider-gitea.php';
require_once PUCK_PLUGIN_DIR . 'providers/class-puck-provider-codeberg.php';
require_once PUCK_PLUGIN_DIR . 'providers/class-puck-provider-azure.php';
require_once PUCK_PLUGIN_DIR . 'providers/class-puck-provider-aws.php';

// WP-CLI Support.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once PUCK_PLUGIN_DIR . 'includes/class-puck-cli.php';
}

// Lifecycle Hooks.
register_activation_hook( __FILE__, array( 'Puck_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Puck_Deactivator', 'deactivate' ) );

// Apply schema changes to existing installations without re-activation.
add_action( 'plugins_loaded', array( 'Puck_Activator', 'maybe_upgrade' ) );

// Provision a site created after network activation. The activation hook runs
// once for the network; without this, a newly created site would have no tables
// until its first request, and no settings at all until `maybe_upgrade()` ran.
add_action( 'wp_initialize_site', array( 'Puck_Activator', 'initialize_site' ) );

/**
 * Boots the master plugin container on plugins_loaded.
 *
 * @return Puck_Plugin
 */
function puck_push_pull() {
	return Puck_Plugin::instance();
}

add_action(
	'plugins_loaded',
	static function () {
		puck_push_pull();
	}
);
