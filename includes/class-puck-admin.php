<?php
/**
 * Admin Screen Controller
 *
 * Implements the administration user interface for Puck Push & Pull,
 * mirroring the Romeo Redirect Manager and Juliet Just Masks design system
 * (Poppins typography, 52px rounded inputs, black focus rings, lifted cards,
 * emerald toggle switches, and tabbed workflow).
 *
 * Fully supports bidirectional continuous synchronization for both
 * WordPress Themes and WordPress Plugins.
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
 * Registers and renders the plugin's admin dashboard (5-tab SPA shell).
 *
 * @package Puck_Push_Pull
 */
class Puck_Admin {

	/**
	 * Top-level menu slug.
	 */
	const PAGE_SLUG = 'puck-push-pull';

	/**
	 * Repository registry.
	 *
	 * @var Puck_Repository_Registry
	 */
	protected $registry;

	/**
	 * Push manager.
	 *
	 * @var Puck_Push_Manager
	 */
	protected $push_manager;

	/**
	 * Update manager.
	 *
	 * @var Puck_Update_Manager
	 */
	protected $update_manager;

	/**
	 * Constructor.
	 *
	 * @param Puck_Repository_Registry $registry       Repository registry.
	 * @param Puck_Push_Manager        $push_manager   Push manager.
	 * @param Puck_Update_Manager      $update_manager Update manager.
	 */
	public function __construct(
		Puck_Repository_Registry $registry,
		Puck_Push_Manager $push_manager,
		Puck_Update_Manager $update_manager
	) {
		$this->registry       = $registry;
		$this->push_manager   = $push_manager;
		$this->update_manager = $update_manager;
	}

	/**
	 * Registers admin hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_head', array( $this, 'admin_menu_icon_css' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'render_install_notices' ) );
		add_action( 'wp_dashboard_setup', array( $this, 'register_dashboard_widget' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PUCK_PLUGIN_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Adds quick settings link on plugins.php page.
	 *
	 * @param array $links Existing plugin action links.
	 * @return array
	 */
	public function action_links( array $links ) {
		$custom = sprintf(
			'<a href="%s" style="color:#059669;font-weight:600;">%s</a>',
			esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ),
			esc_html__( 'Puck Sync', 'puck-push-pull' )
		);
		array_unshift( $links, $custom );
		return $links;
	}

	/**
	 * Registers WordPress top-level admin menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_menu_page(
			__( 'Puck Push & Pull', 'puck-push-pull' ),
			__( 'Puck Sync', 'puck-push-pull' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			plugins_url( 'assets/images/icon.svg', PUCK_PLUGIN_FILE ),
			59
		);

		// Native "add new" entry points. These live under Appearance and Plugins
		// so the install action is where an operator already looks for it.
		// The guards keep the class loadable on lightweight admin stubs.
		if ( function_exists( 'add_theme_page' ) ) {
			add_theme_page(
				__( 'Add Theme from Git', 'puck-push-pull' ),
				__( 'Add Theme from Git', 'puck-push-pull' ),
				'manage_options',
				'puck-add-theme',
				array( $this, 'render_add_theme_page' )
			);
		}

		if ( function_exists( 'add_plugins_page' ) ) {
			add_plugins_page(
				__( 'Add Plugin from Git', 'puck-push-pull' ),
				__( 'Add Plugin from Git', 'puck-push-pull' ),
				'manage_options',
				'puck-add-plugin',
				array( $this, 'render_add_plugin_page' )
			);
		}
	}

	/**
	 * Renders the "Appearance > Themes > Add Theme from Git" screen.
	 *
	 * @return void
	 */
	public function render_add_theme_page() {
		$this->render_install_page( 'theme' );
	}

	/**
	 * Renders the "Plugins > Add Plugin from Git" screen.
	 *
	 * @return void
	 */
	public function render_add_plugin_page() {
		$this->render_install_page( 'plugin' );
	}

	/**
	 * Renders the shared install form for both entity types.
	 *
	 * @param string $type Entity type ('theme' or 'plugin').
	 * @return void
	 */
	private function render_install_page( $type ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized access.', 'puck-push-pull' ) );
		}

		$is_theme = 'theme' === $type;
		$heading  = $is_theme ? __( 'Add Theme from Git', 'puck-push-pull' ) : __( 'Add Plugin from Git', 'puck-push-pull' );
		$submit   = $is_theme ? __( 'Install theme', 'puck-push-pull' ) : __( 'Install plugin', 'puck-push-pull' );
		$overview = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		?>
		<div class="puck-wrap">
			<div class="puck-card puck-install-card">
				<header class="puck-card-header">
					<h1><?php echo esc_html( $heading ); ?></h1>
					<p class="puck-install-intro">
						<?php esc_html_e( 'Paste a GitHub, GitLab or Bitbucket repository URL to install a theme or plugin. Everything else is optional. To track something already installed, use Connect Repository in Puck Sync.', 'puck-push-pull' ); ?>
					</p>
					<p class="puck-install-intro">
						<a href="<?php echo esc_url( $overview ); ?>"><?php esc_html_e( 'Already installed? Connect an existing theme or plugin', 'puck-push-pull' ); ?></a>
					</p>
				</header>

				<form id="puck-install-form" data-type="<?php echo esc_attr( $type ); ?>" class="puck-form">
					<div class="puck-install-grid">
						<div class="puck-field-group puck-install-field puck-install-url-field">
							<label for="puck_install_url"><?php esc_html_e( 'Repository URL', 'puck-push-pull' ); ?> <span class="puck-required">*</span></label>
							<input type="url" id="puck_install_url" name="url" class="puck-input" placeholder="https://github.com/owner/repo" required spellcheck="false" autocomplete="url" aria-describedby="puck_install_url_hint puck_install_url_error" />
							<p id="puck_install_url_hint" class="puck-install-hint"><?php esc_html_e( 'Paste a GitHub, GitLab or Bitbucket repository URL. We read the provider, owner and name from it.', 'puck-push-pull' ); ?></p>
							<p id="puck_install_detect" class="puck-install-detect" aria-live="polite"></p>
							<p id="puck_install_url_error" class="puck-install-error-text" role="alert" hidden></p>
						</div>
					</div>

					<button type="button" id="puck_install_advanced_toggle" class="puck-install-advanced-toggle" aria-expanded="false" aria-controls="puck-install-advanced"><?php esc_html_e( 'Adjust repository details', 'puck-push-pull' ); ?></button>

					<div id="puck-install-advanced" class="puck-install-advanced" hidden>
						<div class="puck-field-group puck-install-field">
							<label for="puck_install_provider"><?php esc_html_e( 'Provider', 'puck-push-pull' ); ?></label>
							<select id="puck_install_provider" name="provider" class="puck-select">
								<option value=""><?php esc_html_e( 'Detect from URL', 'puck-push-pull' ); ?></option>
								<option value="github"><?php esc_html_e( 'GitHub', 'puck-push-pull' ); ?></option>
								<option value="gitlab"><?php esc_html_e( 'GitLab', 'puck-push-pull' ); ?></option>
								<option value="bitbucket"><?php esc_html_e( 'Bitbucket', 'puck-push-pull' ); ?></option>
							</select>
							<p class="puck-install-hint"><?php esc_html_e( 'We detect this from the URL. Change it only if we picked the wrong platform.', 'puck-push-pull' ); ?></p>
						</div>

						<div class="puck-field-group puck-install-field">
							<label for="puck_install_owner"><?php esc_html_e( 'Repository Owner', 'puck-push-pull' ); ?></label>
							<input type="text" id="puck_install_owner" name="owner" class="puck-input" />
							<p class="puck-install-hint"><?php esc_html_e( 'Filled from the URL. GitLab groups can be written as group/subgroup.', 'puck-push-pull' ); ?></p>
						</div>

						<div class="puck-field-group puck-install-field">
							<label for="puck_install_repo_name"><?php esc_html_e( 'Repository Name', 'puck-push-pull' ); ?></label>
							<input type="text" id="puck_install_repo_name" name="repo_name" class="puck-input" />
							<p class="puck-install-hint"><?php esc_html_e( 'Filled from the URL.', 'puck-push-pull' ); ?></p>
						</div>

						<div class="puck-field-group puck-install-field">
							<label for="puck_install_branch"><?php esc_html_e( 'Branch', 'puck-push-pull' ); ?></label>
							<input type="text" id="puck_install_branch" name="branch" class="puck-input" />
							<p class="puck-install-hint"><?php esc_html_e( 'Use your repository\'s default branch. Change this if it is master or another name.', 'puck-push-pull' ); ?></p>
						</div>

						<div class="puck-field-group puck-install-field">
							<label for="puck_install_name"><?php esc_html_e( 'Display Name (optional)', 'puck-push-pull' ); ?></label>
							<input type="text" id="puck_install_name" name="name" class="puck-input" />
							<p class="puck-install-hint"><?php esc_html_e( 'Optional. Defaults to the repository name.', 'puck-push-pull' ); ?></p>
						</div>

						<div class="puck-field-group puck-install-field">
							<label for="puck_install_slug"><?php esc_html_e( 'Directory Slug (optional)', 'puck-push-pull' ); ?></label>
							<input type="text" id="puck_install_slug" name="slug" class="puck-input" />
							<p class="puck-install-hint"><?php esc_html_e( 'Optional. Folder name; defaults to the repository name. Existing folders are never overwritten.', 'puck-push-pull' ); ?></p>
						</div>

						<div class="puck-field-group puck-install-field">
							<label for="puck_install_token"><?php esc_html_e( 'Access Token (optional)', 'puck-push-pull' ); ?></label>
							<input type="password" id="puck_install_token" name="token" class="puck-input" autocomplete="off" />
							<p class="puck-install-hint"><?php esc_html_e( 'Required for private repositories. Stored encrypted; needs read access.', 'puck-push-pull' ); ?></p>
						</div>
					</div>

					<p class="puck-install-note">
						<?php esc_html_e( 'Puck writes a puck.json file into the installed entity so it is ready for Git-based updates. You can push that configuration to the repository later with the Push config action.', 'puck-push-pull' ); ?>
					</p>

					<div class="puck-install-actions">
						<button type="submit" id="puck-btn-install" class="puck-btn puck-btn-primary puck-btn-lg">
							<span class="dashicons dashicons-download" aria-hidden="true"></span>
							<?php echo esc_html( $submit ); ?>
							<span class="puck-spinner" aria-hidden="true"></span>
						</button>
						<span id="puck-install-status" role="status" aria-live="polite"></span>
					</div>
					<p id="puck-install-error" class="puck-install-error-summary" role="alert" hidden></p>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Shows a compact add-from-Git hint on the native themes and plugins lists.
	 *
	 * @return void
	 */
	public function render_install_notices() {
		global $pagenow;

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$page   = isset( $pagenow ) && is_string( $pagenow ) ? $pagenow : '';
		if ( is_object( $screen ) && ! empty( $screen->base ) ) {
			$page = $screen->base;
		}

		// $pagenow carries the file name, while WP_Screen::base is the short
		// screen id ("themes"/"plugins"). Accept both so the notice shows up
		// whether or not the screen API has been initialised yet.
		if ( in_array( $page, array( 'themes.php', 'themes' ), true ) ) {
			$url   = admin_url( 'admin.php?page=puck-add-theme' );
			$label = __( 'Add Theme from Git', 'puck-push-pull' );
		} elseif ( in_array( $page, array( 'plugins.php', 'plugins' ), true ) ) {
			$url   = admin_url( 'admin.php?page=puck-add-plugin' );
			$label = __( 'Add Plugin from Git', 'puck-push-pull' );
		} else {
			return;
		}
		?>
		<div class="notice notice-info is-dismissible puck-install-notice">
			<p>
				<span class="dashicons dashicons-download" aria-hidden="true"></span>
				<?php esc_html_e( 'Install a theme or plugin directly from a Git repository with Puck Sync:', 'puck-push-pull' ); ?>
				<a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Injects CSS into the admin head across all admin pages to ensure the
	 * Puck Push & Pull sidebar menu icon scales strictly to the standard 20x20px dimension.
	 *
	 * @return void
	 */
	public function admin_menu_icon_css() {
		?>
		<style id="puck-admin-menu-icon-css">
			#toplevel_page_puck-push-pull .wp-menu-image {
				display: flex !important;
				align-items: center !important;
				justify-content: center !important;
			}
			#toplevel_page_puck-push-pull .wp-menu-image img,
			#toplevel_page_puck-push-pull .wp-menu-image svg {
				width: 20px !important;
				height: 20px !important;
				max-width: 20px !important;
				max-height: 20px !important;
				padding: 0 !important;
				margin: 0 !important;
				box-sizing: border-box !important;
				object-fit: contain !important;
				vertical-align: middle !important;
				opacity: 0.7;
				transition: opacity 0.15s ease-in-out;
			}
			#toplevel_page_puck-push-pull:hover .wp-menu-image img,
			#toplevel_page_puck-push-pull.wp-has-current-submenu .wp-menu-image img,
			#toplevel_page_puck-push-pull.current .wp-menu-image img {
				opacity: 1 !important;
			}
		</style>
		<?php
	}

	/**
	 * Registers Puck Sync WordPress Dashboard Widget.
	 *
	 * @return void
	 */
	public function register_dashboard_widget() {
		wp_add_dashboard_widget(
			'puck_sync_dashboard_widget',
			__( 'Puck Sync', 'puck-push-pull' ),
			array( $this, 'render_dashboard_widget' )
		);
	}

	/**
	 * Renders Puck Sync WordPress Dashboard Widget.
	 *
	 * @return void
	 */
	public function render_dashboard_widget() {
		$repos        = $this->registry->get_all();
		$repo_count   = count( $repos );
		$update_count = 0;

		$repo_items = array();
		foreach ( $repos as $id => $repo ) {
			$update     = $this->update_manager->check_update( $id );
			$has_update = ! empty( $update['has_update'] );
			if ( $has_update ) {
				++$update_count;
			}

			$version   = $this->update_manager->detect_installed_version( $repo );
			$commit    = $this->update_manager->detect_installed_commit( $repo );
			$short_sha = ! empty( $commit ) ? substr( $commit, 0, 7 ) : '';
			$last_sync = ! empty( $repo['last_synced_at'] ) ? human_time_diff( strtotime( $repo['last_synced_at'] ), time() ) . ' ' . __( 'ago', 'puck-push-pull' ) : __( 'Never', 'puck-push-pull' );

			$repo_items[] = array(
				'id'         => $id,
				'name'       => $repo['name'],
				'type'       => $repo['type'],
				'provider'   => ucfirst( $repo['provider'] ),
				'branch'     => $repo['branch'],
				'version'    => $version,
				'short_sha'  => $short_sha,
				'last_sync'  => $last_sync,
				'has_update' => $has_update,
				'studio_url' => admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=push&repo=' . $id ),
			);
		}
		?>
		<div class="puck-dashboard-widget-content">
			<div class="puck-widget-stats-row">
				<div class="puck-widget-brand-badge">
					<img src="<?php echo esc_url( plugins_url( 'assets/images/icon.svg', PUCK_PLUGIN_FILE ) ); ?>" class="puck-widget-logo-icon" alt="<?php esc_attr_e( 'Puck Sync Logo', 'puck-push-pull' ); ?>" />
				</div>
				<div class="puck-widget-metrics-group">
					<div class="puck-widget-stat">
						<span class="puck-widget-stat-val"><?php echo esc_html( (string) $repo_count ); ?></span>
						<span class="puck-widget-stat-lbl"><?php esc_html_e( 'Tracked', 'puck-push-pull' ); ?></span>
					</div>
					<span class="puck-widget-stat-sep" aria-hidden="true">•</span>
					<div class="puck-widget-stat">
						<span class="puck-widget-stat-val <?php echo $update_count > 0 ? 'puck-text-amber' : 'puck-text-emerald'; ?>">
							<?php echo esc_html( (string) $update_count ); ?>
						</span>
						<span class="puck-widget-stat-lbl"><?php esc_html_e( 'Updates', 'puck-push-pull' ); ?></span>
					</div>
				</div>
			</div>

			<?php if ( empty( $repo_items ) ) : ?>
				<div class="puck-widget-empty">
					<div class="puck-widget-empty-icon">
						<span class="dashicons dashicons-randomize" aria-hidden="true"></span>
					</div>
					<p><?php esc_html_e( 'No Git repositories connected yet.', 'puck-push-pull' ); ?></p>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ); ?>" class="puck-btn puck-btn-sm puck-btn-primary">
						<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
						<?php esc_html_e( 'Connect Repository', 'puck-push-pull' ); ?>
					</a>
				</div>
			<?php else : ?>
				<div class="puck-widget-list">
					<?php foreach ( $repo_items as $item ) : ?>
						<div class="puck-widget-item">
							<div class="puck-widget-item-header">
								<div class="puck-widget-item-title-box">
									<span class="puck-widget-item-name"><?php echo esc_html( $item['name'] ); ?></span>
									<span class="puck-type-badge-<?php echo esc_attr( $item['type'] ); ?> puck-widget-pill">
										<?php echo esc_html( ucfirst( $item['type'] ) ); ?>
									</span>
								</div>
								<div class="puck-widget-item-status-box">
									<?php if ( ! empty( $item['has_update'] ) ) : ?>
										<span class="puck-badge puck-badge-amber">
											<span class="puck-dot" aria-hidden="true"></span> <?php esc_html_e( 'Update Ready', 'puck-push-pull' ); ?>
										</span>
									<?php else : ?>
										<span class="puck-badge puck-badge-emerald">
											<span class="puck-dot" aria-hidden="true"></span> <?php esc_html_e( 'In Sync', 'puck-push-pull' ); ?>
										</span>
									<?php endif; ?>
								</div>
							</div>

							<div class="puck-widget-item-details-row">
								<div class="puck-widget-detail-chip" title="<?php esc_attr_e( 'Active Branch', 'puck-push-pull' ); ?>">
									<svg class="puck-meta-svg" viewBox="0 0 16 16" width="12" height="12" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="5" y1="3" x2="5" y2="13"></line><circle cx="5" cy="3" r="2"></circle><circle cx="5" cy="13" r="2"></circle><circle cx="11" cy="7" r="2"></circle><path d="M5 9a3.5 3.5 0 0 0 3.5-3"></path></svg>
									<code><?php echo esc_html( $item['branch'] ); ?></code>
								</div>
								<div class="puck-widget-detail-chip" title="<?php esc_attr_e( 'Version', 'puck-push-pull' ); ?>">
									<svg class="puck-meta-svg" viewBox="0 0 16 16" width="12" height="12" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 8.5L8.5 15L15 8.5V2H8.5L2 8.5Z"></path><circle cx="12" cy="5" r="1.5" fill="currentColor"></circle></svg>
									<span>v<?php echo esc_html( $item['version'] ); ?></span>
								</div>
								<?php if ( ! empty( $item['short_sha'] ) ) : ?>
									<div class="puck-widget-detail-chip" title="<?php esc_attr_e( 'Commit Hash', 'puck-push-pull' ); ?>">
										<svg class="puck-meta-svg" viewBox="0 0 16 16" width="12" height="12" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="8" cy="8" r="3"></circle><line x1="1" y1="8" x2="5" y2="8"></line><line x1="11" y1="8" x2="15" y2="8"></line></svg>
										<code><?php echo esc_html( $item['short_sha'] ); ?></code>
									</div>
								<?php endif; ?>
								<div class="puck-widget-detail-chip" title="<?php esc_attr_e( 'Last Sync', 'puck-push-pull' ); ?>">
									<svg class="puck-meta-svg" viewBox="0 0 16 16" width="12" height="12" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="8" cy="8" r="6.5"></circle><polyline points="8 4.5 8 8 10.5 9.5"></polyline></svg>
									<span><?php echo esc_html( $item['last_sync'] ); ?></span>
								</div>
							</div>

							<div class="puck-widget-item-actions">
								<button type="button" class="puck-widget-btn-deploy <?php echo ! empty( $item['has_update'] ) ? 'puck-widget-btn-primary' : 'puck-widget-btn-secondary'; ?>" data-id="<?php echo esc_attr( $item['id'] ); ?>" title="<?php esc_attr_e( 'Deploy latest commit from remote Git repository', 'puck-push-pull' ); ?>">
									<svg class="puck-action-svg" viewBox="0 0 16 16" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v9M4.5 7.5L8 11l3.5-3.5M2.5 14h11"></path></svg>
									<span><?php echo ! empty( $item['has_update'] ) ? esc_html__( 'Deploy Update', 'puck-push-pull' ) : esc_html__( 'Deploy Latest', 'puck-push-pull' ); ?></span>
								</button>
								<a href="<?php echo esc_url( $item['studio_url'] ); ?>" class="puck-widget-btn-studio" title="<?php esc_attr_e( 'Open Push Studio to commit & push changes', 'puck-push-pull' ); ?>">
									<svg class="puck-action-svg" viewBox="0 0 16 16" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 11V2M4.5 5.5L8 2l3.5 3.5M2.5 14h11"></path></svg>
									<span><?php esc_html_e( 'Push Studio', 'puck-push-pull' ); ?></span>
								</a>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Returns array of all synced repositories formatted for native integration.
	 *
	 * @return array
	 */
	public function get_synced_repositories_data() {
		$repos = $this->registry->get_all();
		$data  = array();

		foreach ( $repos as $id => $repo ) {
			$update     = $this->update_manager->check_update( $id );
			$has_update = ! empty( $update['has_update'] );

			$data[ $repo['slug'] ] = array(
				'id'         => $id,
				'name'       => $repo['name'],
				'type'       => $repo['type'],
				'slug'       => $repo['slug'],
				'provider'   => ucfirst( $repo['provider'] ),
				'branch'     => $repo['branch'],
				'status'     => isset( $repo['status'] ) ? $repo['status'] : 'in_sync',
				'has_update' => $has_update,
				'version'    => isset( $update['new_version'] ) ? $update['new_version'] : '',
				'icon'       => plugins_url( 'assets/images/icon.svg', PUCK_PLUGIN_FILE ),
				'studio_url' => admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=push&repo=' . $id ),
				'manage_url' => admin_url( 'admin.php?page=' . self::PAGE_SLUG ),
			);
		}

		return $data;
	}

	/**
	 * Enqueues admin stylesheet and JavaScript controller.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		$install_hooks = array( 'appearance_page_puck-add-theme', 'plugins_page_puck-add-plugin' );
		if ( ! in_array( $hook, array_merge( array( 'toplevel_page_' . self::PAGE_SLUG, 'themes.php', 'plugins.php', 'index.php' ), $install_hooks ), true ) ) {
			return;
		}

		wp_enqueue_style(
			'puck-admin-css',
			plugins_url( 'assets/css/puck-admin.css', PUCK_PLUGIN_FILE ),
			array(),
			PUCK_VERSION
		);

		// Serves assets/css/puck-admin-rtl.css in place of the LTR sheet when the
		// admin language is RTL; WordPress resolves the sibling filename itself.
		wp_style_add_data( 'puck-admin-css', 'rtl', 'replace' );

		if ( 'toplevel_page_' . self::PAGE_SLUG === $hook ) {
			wp_enqueue_script(
				'puck-admin-js',
				plugins_url( 'assets/js/puck-admin.js', PUCK_PLUGIN_FILE ),
				array( 'jquery' ),
				PUCK_VERSION,
				true
			);

			wp_localize_script(
				'puck-admin-js',
				'puckData',
				array(
					'restUrl'          => esc_url_raw( rest_url( 'puck/v1/admin' ) ),
					'nonce'            => wp_create_nonce( 'wp_rest' ),
					'installedPlugins' => $this->registry->get_installed_plugins_list(),
					'installedThemes'  => $this->registry->get_installed_themes_list(),
					'strings'          => array(
						'confirmDelete'      => __( 'Are you sure you want to remove this repository from Puck?', 'puck-push-pull' ),
						'confirmPull'        => __( 'Deploy the latest remote commit to your site now?', 'puck-push-pull' ),
						'confirmPush'        => __( 'Commit and push local changes to remote repository?', 'puck-push-pull' ),
						'confirmRollback'    => __( 'Roll back this theme/plugin to the previous backup snapshot?', 'puck-push-pull' ),
						'editRepository'     => __( 'Configure Repository', 'puck-push-pull' ),
						'connectRepository'  => __( 'Connect Git Repository', 'puck-push-pull' ),
						'testing'            => __( 'Testing connection...', 'puck-push-pull' ),
						'deploying'          => __( 'Deploying update...', 'puck-push-pull' ),
						'pushing'            => __( 'Pushing to remote...', 'puck-push-pull' ),
						'checking'           => __( 'Checking updates...', 'puck-push-pull' ),
						'checkingChanges'    => __( 'Checking changes...', 'puck-push-pull' ),
						'noChanges'          => __( 'No local changes to push.', 'puck-push-pull' ),
						'pushConfigProgress' => __( 'Updating puck.json...', 'puck-push-pull' ),
						'rotateAction'       => __( 'Re-encrypt and re-verify', 'puck-push-pull' ),
						'rotating'           => __( 'Re-encrypting and verifying...', 'puck-push-pull' ),
						'rotateNone'         => __( 'Enter a token for at least one repository.', 'puck-push-pull' ),
						'rotateVerified'     => __( 'token stored and the connection verified.', 'puck-push-pull' ),
						'rotateRejected'     => __( 'token stored, but the provider rejected it:', 'puck-push-pull' ),
						'rotateNotSaved'     => __( 'token could not be stored:', 'puck-push-pull' ),
						'rotateFailed'       => __( 'The recovery request failed.', 'puck-push-pull' ),
					),
				)
			);
		}

		// The install screens need the admin controller for their form, but not
		// the dashboard payload: give them a small, dedicated data object.
		if ( in_array( $hook, $install_hooks, true ) ) {
			wp_enqueue_script(
				'puck-admin-js',
				plugins_url( 'assets/js/puck-admin.js', PUCK_PLUGIN_FILE ),
				array( 'jquery' ),
				PUCK_VERSION,
				true
			);

			$provider_labels = array(
				'github'    => __( 'GitHub', 'puck-push-pull' ),
				'gitlab'    => __( 'GitLab', 'puck-push-pull' ),
				'bitbucket' => __( 'Bitbucket', 'puck-push-pull' ),
			);
			$providers       = array();
			foreach ( Puck_Launch_Providers::ids() as $provider_id ) {
				$providers[ $provider_id ] = isset( $provider_labels[ $provider_id ] ) ? $provider_labels[ $provider_id ] : ucfirst( $provider_id );
			}

			wp_localize_script(
				'puck-admin-js',
				'puckInstallData',
				array(
					'restUrl'     => esc_url_raw( rest_url( 'puck/v1/admin' ) ),
					'nonce'       => wp_create_nonce( 'wp_rest' ),
					'providers'   => $providers,
					'overviewUrl' => esc_url_raw( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ),
					'strings'     => array(
						'installing'           => __( 'Installing from Git...', 'puck-push-pull' ),
						'success'              => __( 'Installed successfully.', 'puck-push-pull' ),
						'error'                => __( 'Installation failed.', 'puck-push-pull' ),
						'pushConfig'           => __( 'Puck: update puck.json', 'puck-push-pull' ),
						'enterUrl'             => __( 'Enter a repository URL to install.', 'puck-push-pull' ),
						'unsupportedHost'      => __( 'Use a GitHub, GitLab or Bitbucket repository URL.', 'puck-push-pull' ),
						'readingInstalling'    => __( 'Reading repository details and installing...', 'puck-push-pull' ),
						// translators: %1$s: provider name, %2$s: owner or group, %3$s: repository name.
						'detected'             => __( 'Detected: %1$s · %2$s/%3$s', 'puck-push-pull' ),
						// translators: %1$s: installed theme slug.
						'installedTheme'       => __( 'Theme "%1$s" installed successfully.', 'puck-push-pull' ),
						// translators: %1$s: installed plugin slug.
						'installedPlugin'      => __( 'Plugin "%1$s" installed successfully.', 'puck-push-pull' ),
						'activateTheme'        => __( 'Activate theme', 'puck-push-pull' ),
						'activatePlugin'       => __( 'Activate plugin', 'puck-push-pull' ),
						'viewOverview'         => __( 'View in Puck Sync', 'puck-push-pull' ),
						'targetExistsHint'     => __( 'That folder already exists. Open Adjust repository details and choose a different directory slug.', 'puck-push-pull' ),
						'connectionFailedHint' => __( 'Check the repository URL and, for private repositories, add an access token under Adjust repository details.', 'puck-push-pull' ),
						'pushConfigProgress'   => __( 'Updating puck.json...', 'puck-push-pull' ),
						'checkingChanges'      => __( 'Checking changes...', 'puck-push-pull' ),
						'noChanges'            => __( 'No local changes to push.', 'puck-push-pull' ),
					),
				)
			);
		}

		// Enqueue native sync overlay card script on themes.php and plugins.php.
		wp_enqueue_script(
			'puck-native-sync-js',
			plugins_url( 'assets/js/puck-native-sync.js', PUCK_PLUGIN_FILE ),
			array( 'jquery' ),
			PUCK_VERSION,
			true
		);

		wp_localize_script(
			'puck-native-sync-js',
			'puckNativeData',
			array(
				'restUrl'     => esc_url_raw( rest_url( 'puck/v1/admin' ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'syncedRepos' => $this->get_synced_repositories_data(),
				'strings'     => array(
					'syncedWithPuck'   => __( 'Synced with Puck Sync', 'puck-push-pull' ),
					'inSync'           => __( 'In Sync', 'puck-push-pull' ),
					'updateReady'      => __( 'Update Available', 'puck-push-pull' ),
					'deployUpdate'     => __( 'Deploy Update', 'puck-push-pull' ),
					'deployLatest'     => __( 'Deploy Latest', 'puck-push-pull' ),
					'deploying'        => __( 'Deploying...', 'puck-push-pull' ),
					'openStudio'       => __( 'Push Studio', 'puck-push-pull' ),
					'successDeploy'    => __( 'Update deployed successfully!', 'puck-push-pull' ),
					'errorDeploy'      => __( 'Deployment failed', 'puck-push-pull' ),
					'addThemeFromGit'  => __( 'Add Theme from Git', 'puck-push-pull' ),
					'addPluginFromGit' => __( 'Add Plugin from Git', 'puck-push-pull' ),
				),
			)
		);
	}

	/**
	 * Renders main administrative screen.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized access.', 'puck-push-pull' ) );
		}

		$repositories      = $this->registry->get_all();
		$logs              = Puck_Audit_Logger::get_recent( 25 );
		$installed_plugins = $this->registry->get_installed_plugins_list();
		$installed_themes  = $this->registry->get_installed_themes_list();

		$plugin_count = count( $this->registry->get_by_type( 'plugin' ) );
		$theme_count  = count( $this->registry->get_by_type( 'theme' ) );

		// System Health indicators.
		$has_openssl_gcm = function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true );

		// Active tab.
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="puck-wrap">
			<!-- Header / Brand Section (Romeo & Juliet design style) -->
			<header class="puck-header">
				<div class="puck-brand">
					<div class="puck-logo-icon">
						<img src="<?php echo esc_url( plugins_url( 'assets/images/icon.svg', PUCK_PLUGIN_FILE ) ); ?>" alt="Puck Push & Pull" />
					</div>
					<div>
						<h1>
							<span>Puck Push & Pull</span>
							<span class="puck-version">v<?php echo esc_html( PUCK_VERSION ); ?></span>
						</h1>
						<small>
							<?php esc_html_e( 'Multi-Platform Git Sync & Continuous Deployment for Themes & Plugins by', 'puck-push-pull' ); ?>
							<a href="https://harsh98trivedi.github.io/" target="_blank" rel="noopener noreferrer">Harsh Trivedi</a>
						</small>
					</div>
				</div>

				<div class="puck-header-actions">
					<button type="button" class="puck-btn puck-btn-subtle" id="puck-btn-purge-cache" data-puck-tooltip="<?php esc_attr_e( 'Check Remote Updates & Purge Cache', 'puck-push-pull' ); ?>" aria-label="<?php esc_attr_e( 'Check Remote Updates & Purge Cache', 'puck-push-pull' ); ?>">
						<span class="dashicons dashicons-update"></span>
						<?php esc_html_e( 'Check Updates & Purge Cache', 'puck-push-pull' ); ?>
					</button>
					<button type="button" class="puck-btn puck-btn-primary" id="puck-btn-open-add-modal" data-puck-tooltip="<?php esc_attr_e( 'Connect New Repository', 'puck-push-pull' ); ?>" aria-label="<?php esc_attr_e( 'Connect New Repository', 'puck-push-pull' ); ?>">
						<span class="dashicons dashicons-plus-alt2"></span>
						<?php esc_html_e( 'Connect Repository', 'puck-push-pull' ); ?>
					</button>
				</div>
			</header>

			<!-- Quick Diagnostics Banner -->
			<div class="puck-diagnostics-bar">
				<div class="puck-diag-item <?php echo $has_openssl_gcm ? 'puck-diag-good' : 'puck-diag-warn'; ?>">
					<span class="puck-dot"></span>
					<strong><?php esc_html_e( 'Vault Encryption:', 'puck-push-pull' ); ?></strong>
					<?php echo $has_openssl_gcm ? esc_html__( 'AES-256-GCM Active', 'puck-push-pull' ) : esc_html__( 'AES-256-CBC Fallback', 'puck-push-pull' ); ?>
				</div>
				<div class="puck-diag-item puck-diag-good">
					<span class="puck-dot"></span>
					<strong><?php esc_html_e( 'Plugin Updates Engine:', 'puck-push-pull' ); ?></strong>
					<?php esc_html_e( 'Active (Native Core & Silent)', 'puck-push-pull' ); ?>
				</div>
				<div class="puck-diag-item puck-diag-good">
					<span class="puck-dot"></span>
					<strong><?php esc_html_e( 'Theme Updates Engine:', 'puck-push-pull' ); ?></strong>
					<?php esc_html_e( 'Active', 'puck-push-pull' ); ?>
				</div>
				<div class="puck-diag-item puck-diag-good">
					<span class="puck-dot"></span>
					<strong><?php esc_html_e( 'Connected Trackers:', 'puck-push-pull' ); ?></strong>
					<?php
					// translators: %1$d: plugin count, %2$d: theme count.
					printf( esc_html__( '%1$d Plugins, %2$d Themes', 'puck-push-pull' ), (int) $plugin_count, (int) $theme_count );
					?>
				</div>
			</div>

			<!-- Navigation Tabs -->
			<nav class="puck-tabs-nav">
				<a href="?page=<?php echo esc_attr( self::PAGE_SLUG ); ?>&tab=overview" class="puck-tab-link <?php echo 'overview' === $active_tab ? 'active' : ''; ?>">
					<span class="dashicons dashicons-networking"></span>
					<?php esc_html_e( 'Tracked Repositories', 'puck-push-pull' ); ?>
					<span class="puck-tab-badge"><?php echo count( $repositories ); ?></span>
				</a>
				<a href="?page=<?php echo esc_attr( self::PAGE_SLUG ); ?>&tab=push" class="puck-tab-link <?php echo 'push' === $active_tab ? 'active' : ''; ?>">
					<span class="dashicons dashicons-upload"></span>
					<?php esc_html_e( 'Commit & Push Studio', 'puck-push-pull' ); ?>
				</a>
				<a href="?page=<?php echo esc_attr( self::PAGE_SLUG ); ?>&tab=webhooks" class="puck-tab-link <?php echo 'webhooks' === $active_tab ? 'active' : ''; ?>">
					<span class="dashicons dashicons-rest-api"></span>
					<?php esc_html_e( 'Webhooks & Auto-Deploy', 'puck-push-pull' ); ?>
				</a>
				<a href="?page=<?php echo esc_attr( self::PAGE_SLUG ); ?>&tab=logs" class="puck-tab-link <?php echo 'logs' === $active_tab ? 'active' : ''; ?>">
					<span class="dashicons dashicons-list-view"></span>
					<?php esc_html_e( 'Audit & History', 'puck-push-pull' ); ?>
				</a>
				<a href="?page=<?php echo esc_attr( self::PAGE_SLUG ); ?>&tab=settings" class="puck-tab-link <?php echo 'settings' === $active_tab ? 'active' : ''; ?>">
					<span class="dashicons dashicons-admin-settings"></span>
					<?php esc_html_e( 'Settings & Vault', 'puck-push-pull' ); ?>
				</a>
			</nav>

			<!-- TAB 1: OVERVIEW -->
			<?php if ( 'overview' === $active_tab ) : ?>
				<div class="puck-tab-pane">
					<?php if ( empty( $repositories ) ) : ?>
						<div class="puck-card puck-empty-card">
							<div class="puck-empty-icon">
								<span class="dashicons dashicons-cloud" aria-hidden="true"></span>
							</div>
							<h3><?php esc_html_e( 'Nothing tracked yet', 'puck-push-pull' ); ?></h3>
							<p><?php esc_html_e( 'Track a theme or plugin you already have installed to push local changes and deploy updates from Git. Or install one straight from a repository URL.', 'puck-push-pull' ); ?></p>
							<button type="button" class="puck-btn puck-btn-primary puck-btn-lg" id="puck-btn-empty-add">
								<?php esc_html_e( 'Connect an installed theme or plugin', 'puck-push-pull' ); ?>
							</button>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=puck-add-theme' ) ); ?>" class="puck-btn puck-btn-subtle puck-btn-lg">
								<?php esc_html_e( 'Install a theme or plugin from Git', 'puck-push-pull' ); ?>
							</a>
						</div>
					<?php else : ?>
						<!-- Entity Filter Bar (All / Plugins / Themes) -->
						<div class="puck-filter-bar">
							<div class="puck-filter-pills">
								<button type="button" class="puck-filter-btn active" data-filter="all">
									<?php esc_html_e( 'All', 'puck-push-pull' ); ?> (<?php echo count( $repositories ); ?>)
								</button>
								<button type="button" class="puck-filter-btn" data-filter="plugin">
									<span class="dashicons dashicons-admin-plugins"></span>
									<?php esc_html_e( 'Plugins', 'puck-push-pull' ); ?> (<?php echo esc_html( (string) $plugin_count ); ?>)
								</button>
								<button type="button" class="puck-filter-btn" data-filter="theme">
									<span class="dashicons dashicons-admin-appearance"></span>
									<?php esc_html_e( 'Themes', 'puck-push-pull' ); ?> (<?php echo esc_html( (string) $theme_count ); ?>)
								</button>
							</div>
						</div>

						<div class="puck-grid-cards">
							<?php
							foreach ( $repositories as $repo ) :
								$update      = $this->update_manager->check_entity_update( $repo );
								$has_update  = ! empty( $update['has_update'] );
								$version     = $this->update_manager->detect_installed_version( $repo );
								$commit      = $this->update_manager->detect_installed_commit( $repo );
								$is_plugin   = 'plugin' === $repo['type'];
								$plugin_file = $is_plugin ? $this->registry->resolve_plugin_file( $repo ) : '';
								?>
								<div class="puck-card puck-repo-card" data-repo-id="<?php echo esc_attr( $repo['id'] ); ?>" data-type="<?php echo esc_attr( $repo['type'] ); ?>">
									<div class="puck-repo-card-top">
										<div class="puck-repo-title-box">
											<span class="puck-provider-tag puck-provider-<?php echo esc_attr( $repo['provider'] ); ?>">
												<?php echo esc_html( ucfirst( $repo['provider'] ) ); ?>
											</span>
											<h3><?php echo esc_html( $repo['name'] ); ?></h3>
											<span class="puck-type-badge puck-type-badge-<?php echo esc_attr( $repo['type'] ); ?>">
												<span class="dashicons <?php echo $is_plugin ? 'dashicons-admin-plugins' : 'dashicons-admin-appearance'; ?>" style="font-size:14px;width:14px;height:14px;vertical-align:middle;"></span>
												<?php echo esc_html( ucfirst( $repo['type'] ) ); ?> &bull; <code><?php echo esc_html( $repo['slug'] ); ?></code>
											</span>
										</div>
										<div class="puck-sync-status">
											<?php if ( $has_update ) : ?>
												<span class="puck-badge puck-badge-amber">
													<span class="puck-dot"></span>
													<?php echo $is_plugin ? esc_html__( 'Plugin Update Available', 'puck-push-pull' ) : esc_html__( 'Theme Update Available', 'puck-push-pull' ); ?>
												</span>
											<?php else : ?>
												<span class="puck-badge puck-badge-emerald">
													<span class="puck-dot"></span>
													<?php esc_html_e( 'In Sync', 'puck-push-pull' ); ?>
												</span>
											<?php endif; ?>
										</div>
									</div>

									<div class="puck-repo-details-grid">
										<div class="puck-detail-col">
											<span class="puck-detail-label"><?php esc_html_e( 'Target Branch', 'puck-push-pull' ); ?></span>
											<span class="puck-detail-value">
												<span class="dashicons dashicons-randomize"></span>
												<code><?php echo esc_html( $repo['branch'] ); ?></code>
											</span>
										</div>
										<div class="puck-detail-col">
											<span class="puck-detail-label"><?php esc_html_e( 'Installed Version', 'puck-push-pull' ); ?></span>
											<span class="puck-detail-value">
												<code>v<?php echo esc_html( $version ); ?></code>
											</span>
										</div>
										<?php if ( $is_plugin ) : ?>
											<div class="puck-detail-col" style="grid-column: span 2;">
												<span class="puck-detail-label"><?php esc_html_e( 'Main Plugin File', 'puck-push-pull' ); ?></span>
												<span class="puck-detail-value">
													<code><?php echo esc_html( $plugin_file ); ?></code>
												</span>
											</div>
										<?php endif; ?>
										<div class="puck-detail-col">
											<span class="puck-detail-label"><?php esc_html_e( 'Installed Commit', 'puck-push-pull' ); ?></span>
											<span class="puck-detail-value">
												<code><?php echo ! empty( $commit ) ? esc_html( substr( $commit, 0, 8 ) ) : '—'; ?></code>
											</span>
										</div>
										<div class="puck-detail-col">
											<span class="puck-detail-label"><?php esc_html_e( 'Auto-Deploy', 'puck-push-pull' ); ?></span>
											<span class="puck-detail-value">
												<?php echo ! empty( $repo['auto_deploy'] ) ? '<span class="puck-text-emerald">&#10003; Enabled</span>' : '<span class="puck-text-muted">Disabled</span>'; ?>
											</span>
										</div>
										<div class="puck-detail-col">
											<span class="puck-detail-label"><?php esc_html_e( 'Auto-Push', 'puck-push-pull' ); ?></span>
											<span class="puck-detail-value">
												<?php echo ! empty( $repo['auto_push'] ) ? '<span class="puck-text-emerald">&#10003; ' . esc_html__( 'Enabled', 'puck-push-pull' ) . '</span>' : '<span class="puck-text-muted">' . esc_html__( 'Disabled', 'puck-push-pull' ) . '</span>'; ?>
											</span>
										</div>
									</div>

									<?php if ( ! empty( $repo['repo_url'] ) ) : ?>
										<div class="puck-repo-url-link">
											<a href="<?php echo esc_url( $repo['repo_url'] ); ?>" target="_blank" rel="noopener noreferrer">
												<span class="dashicons dashicons-external"></span>
												<?php echo esc_html( $repo['owner'] . '/' . $repo['repo_name'] ); ?>
											</a>
										</div>
									<?php endif; ?>

									<div class="puck-repo-card-footer">
										<button type="button" class="puck-btn puck-btn-subtle puck-btn-sm puck-action-test" data-id="<?php echo esc_attr( $repo['id'] ); ?>" data-provider="<?php echo esc_attr( $repo['provider'] ); ?>" data-puck-tooltip="<?php esc_attr_e( 'Test Git Connection', 'puck-push-pull' ); ?>" aria-label="<?php esc_attr_e( 'Test Git Connection', 'puck-push-pull' ); ?>">
											<span class="dashicons dashicons-admin-generic"></span>
											<?php esc_html_e( 'Test Access', 'puck-push-pull' ); ?>
										</button>
										<button type="button" class="puck-btn puck-btn-secondary<?php echo $has_update ? ' puck-btn-has-update' : ''; ?> puck-btn-sm puck-action-pull" data-id="<?php echo esc_attr( $repo['id'] ); ?>" data-puck-tooltip="<?php echo $is_plugin ? esc_attr__( 'Pull & Deploy Latest Plugin', 'puck-push-pull' ) : esc_attr__( 'Pull & Deploy Latest Theme', 'puck-push-pull' ); ?>" aria-label="<?php echo $is_plugin ? esc_attr__( 'Deploy Plugin', 'puck-push-pull' ) : esc_attr__( 'Deploy Theme', 'puck-push-pull' ); ?>">
											<span class="dashicons dashicons-download"></span>
											<?php echo $is_plugin ? esc_html__( 'Deploy Plugin', 'puck-push-pull' ) : esc_html__( 'Deploy Theme', 'puck-push-pull' ); ?>
										</button>
										<a href="?page=<?php echo esc_attr( self::PAGE_SLUG ); ?>&tab=push&repo=<?php echo esc_attr( $repo['id'] ); ?>" class="puck-btn puck-btn-secondary puck-btn-sm puck-action-push" data-puck-tooltip="<?php esc_attr_e( 'Commit & Push Studio', 'puck-push-pull' ); ?>" aria-label="<?php esc_attr_e( 'Commit & Push Studio', 'puck-push-pull' ); ?>">
											<span class="dashicons dashicons-upload"></span>
											<?php esc_html_e( 'Push Studio', 'puck-push-pull' ); ?>
										</a>
										<button type="button" class="puck-btn puck-btn-subtle puck-btn-sm puck-action-push-config" data-id="<?php echo esc_attr( $repo['id'] ); ?>" data-puck-tooltip="<?php esc_attr_e( 'Write puck.json into this entity and push only that file', 'puck-push-pull' ); ?>" aria-label="<?php esc_attr_e( 'Push config', 'puck-push-pull' ); ?>">
											<span class="dashicons dashicons-admin-settings"></span>
											<?php esc_html_e( 'Push config', 'puck-push-pull' ); ?>
										</button>
										<div class="puck-repo-card-actions">
											<button type="button" class="puck-btn puck-btn-subtle puck-btn-sm puck-action-edit"
												data-id="<?php echo esc_attr( $repo['id'] ); ?>"
												data-type="<?php echo esc_attr( $repo['type'] ); ?>"
												data-slug="<?php echo esc_attr( $repo['slug'] ); ?>"
												data-name="<?php echo esc_attr( $repo['name'] ); ?>"
												data-file="<?php echo esc_attr( isset( $repo['file'] ) ? $repo['file'] : '' ); ?>"
												data-provider="<?php echo esc_attr( $repo['provider'] ); ?>"
												data-owner="<?php echo esc_attr( $repo['owner'] ); ?>"
												data-repo-name="<?php echo esc_attr( $repo['repo_name'] ); ?>"
												data-branch="<?php echo esc_attr( $repo['branch'] ); ?>"
												data-channel="<?php echo esc_attr( $repo['channel'] ); ?>"
												data-auto-deploy="<?php echo ! empty( $repo['auto_deploy'] ) ? '1' : '0'; ?>"
												data-auto-push="<?php echo ! empty( $repo['auto_push'] ) ? '1' : '0'; ?>"
												data-enterprise-url="<?php echo esc_attr( isset( $repo['metadata']['enterprise_url'] ) ? $repo['metadata']['enterprise_url'] : '' ); ?>"
												data-project="<?php echo esc_attr( isset( $repo['metadata']['project'] ) ? $repo['metadata']['project'] : '' ); ?>"
												data-region="<?php echo esc_attr( isset( $repo['metadata']['region'] ) ? $repo['metadata']['region'] : '' ); ?>"
												data-sns-topic-arn="<?php echo esc_attr( isset( $repo['metadata']['sns_topic_arn'] ) ? $repo['metadata']['sns_topic_arn'] : '' ); ?>"
												data-puck-tooltip="<?php esc_attr_e( 'Configure Repository', 'puck-push-pull' ); ?>" aria-label="<?php esc_attr_e( 'Configure Repository', 'puck-push-pull' ); ?>">
												<span class="dashicons dashicons-edit"></span>
											</button>
											<button type="button" class="puck-btn puck-btn-danger-subtle puck-btn-sm puck-action-delete" data-id="<?php echo esc_attr( $repo['id'] ); ?>" data-puck-tooltip="<?php esc_attr_e( 'Disconnect Repository', 'puck-push-pull' ); ?>" aria-label="<?php esc_attr_e( 'Disconnect Repository', 'puck-push-pull' ); ?>">
												<span class="dashicons dashicons-trash"></span>
											</button>
										</div>
									</div>
								</div>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
				</div>

			<!-- TAB 2: PUSH & COMMIT STUDIO -->
			<?php elseif ( 'push' === $active_tab ) : ?>
				<?php
				$selected_id = isset( $_GET['repo'] ) ? sanitize_key( $_GET['repo'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( empty( $selected_id ) && ! empty( $repositories ) ) {
					$first_repo  = reset( $repositories );
					$selected_id = $first_repo['id'];
				}
				$selected_repo = $this->registry->get( $selected_id );
				?>
				<div class="puck-tab-pane">
					<div class="puck-push-studio-layout">
						<!-- Studio Sidebar: Selector -->
						<aside class="puck-card puck-studio-sidebar">
							<h4><?php esc_html_e( 'Select Target Entity', 'puck-push-pull' ); ?></h4>
							<ul class="puck-studio-repo-list">
								<?php foreach ( $repositories as $r ) : ?>
									<li>
										<a href="?page=<?php echo esc_attr( self::PAGE_SLUG ); ?>&tab=push&repo=<?php echo esc_attr( $r['id'] ); ?>" class="puck-studio-repo-item <?php echo $selected_id === $r['id'] ? 'active' : ''; ?>">
											<strong>
												<span class="dashicons <?php echo 'plugin' === $r['type'] ? 'dashicons-admin-plugins' : 'dashicons-admin-appearance'; ?>" style="font-size:14px;width:14px;height:14px;vertical-align:middle;color:#059669;"></span>
												<?php echo esc_html( $r['name'] ); ?>
											</strong>
											<small><?php echo esc_html( ucfirst( $r['type'] ) ); ?> &bull; <?php echo esc_html( $r['provider'] ); ?> &bull; <?php echo esc_html( $r['branch'] ); ?></small>
										</a>
									</li>
								<?php endforeach; ?>
							</ul>
						</aside>

						<!-- Studio Main Panel -->
						<main class="puck-studio-main">
							<?php if ( ! $selected_repo ) : ?>
								<div class="puck-card">
									<p><?php esc_html_e( 'Please select or connect a plugin or theme to commit changes.', 'puck-push-pull' ); ?></p>
								</div>
							<?php else : ?>
								<div class="puck-card">
									<div class="puck-card-header">
										<div>
											<h2>
											<?php
											// translators: %s: repository name.
											printf( esc_html__( 'Outbound Commit Studio — %s', 'puck-push-pull' ), esc_html( $selected_repo['name'] ) );
											?>
											</h2>
											<p>
											<?php
											// translators: %1$s: entity type, %2$s: slug, %3$s: branch name.
											printf( esc_html__( 'Committing changes from local %1$s "%2$s" directly to remote branch "%3$s".', 'puck-push-pull' ), esc_html( $selected_repo['type'] ), esc_html( $selected_repo['slug'] ), esc_html( $selected_repo['branch'] ) );
											?>
											</p>
										</div>
										<button type="button" class="puck-btn puck-btn-subtle" id="puck-btn-refresh-diff" data-id="<?php echo esc_attr( $selected_repo['id'] ); ?>">
											<span class="dashicons dashicons-update"></span>
											<?php esc_html_e( 'Rescan Files', 'puck-push-pull' ); ?>
										</button>
									</div>

									<!-- Differential Inspector Area -->
									<div id="puck-diff-container" data-id="<?php echo esc_attr( $selected_repo['id'] ); ?>">
										<div class="puck-loading-spinner">
											<span class="dashicons dashicons-update spin" aria-hidden="true"></span>
											<?php esc_html_e( 'Checking changes...', 'puck-push-pull' ); ?>
										</div>
									</div>

									<!-- Commit Form -->
									<form id="puck-push-form" class="puck-form" style="margin-top:24px;">
										<input type="hidden" name="repo_id" value="<?php echo esc_attr( $selected_repo['id'] ); ?>" />

										<div class="puck-field-group">
											<label for="puck_commit_message"><?php esc_html_e( 'Commit Message', 'puck-push-pull' ); ?> <span class="puck-required">*</span></label>
											<div class="puck-input-group">
												<div class="puck-prefix-box">
													<span class="dashicons dashicons-edit"></span>
												</div>
												<input type="text" id="puck_commit_message" name="message" class="puck-input" placeholder="<?php esc_attr_e( 'e.g. Added new webhook handler and fixed settings schema', 'puck-push-pull' ); ?>" required />
											</div>
										</div>

										<div class="puck-form-row puck-studio-form-row">
											<div class="puck-field-group">
												<label for="puck_target_branch"><?php esc_html_e( 'Target Branch', 'puck-push-pull' ); ?></label>
												<div class="puck-input-group">
													<div class="puck-prefix-box">
														<span class="dashicons dashicons-randomize"></span>
													</div>
													<input type="text" id="puck_target_branch" name="branch" class="puck-input" value="<?php echo esc_attr( $selected_repo['branch'] ); ?>" />
												</div>
											</div>
											<div class="puck-field-group puck-field-force-push">
												<label class="puck-checkbox-label">
													<input type="checkbox" name="force" value="1" />
													<span><?php esc_html_e( 'Force push (overwrite remote history)', 'puck-push-pull' ); ?></span>
												</label>
											</div>
										</div>

										<div class="puck-form-actions">
											<button type="submit" class="puck-btn puck-btn-primary puck-btn-lg" id="puck-btn-submit-push">
												<span class="dashicons dashicons-upload"></span>
												<?php
												// translators: %s: entity type (Plugin or Theme).
												printf( esc_html__( 'Commit & Push %s to Remote', 'puck-push-pull' ), esc_html( ucfirst( $selected_repo['type'] ) ) );
												?>
											</button>
										</div>
									</form>
								</div>
							<?php endif; ?>
						</main>
					</div>
				</div>

			<!-- TAB 3: WEBHOOKS & CD -->
			<?php elseif ( 'webhooks' === $active_tab ) : ?>
				<div class="puck-tab-pane">
					<div class="puck-card">
						<h2><?php esc_html_e( 'Continuous Deployment Webhooks', 'puck-push-pull' ); ?></h2>
						<p><?php esc_html_e( 'Configure these webhook endpoints in your Git provider repository settings to trigger automatic, instant deployment whenever code is pushed to your monitored branch.', 'puck-push-pull' ); ?></p>

						<div class="puck-webhooks-list">
							<?php
							foreach ( $repositories as $repo ) :
								$webhook_url    = rest_url( 'puck/v1/webhook/' . $repo['id'] );
								$webhook_secret = $this->registry->get_decrypted_webhook_secret( $repo );
								$sns_topic_arn  = isset( $repo['metadata']['sns_topic_arn'] ) ? $repo['metadata']['sns_topic_arn'] : '';
								?>
								<div class="puck-webhook-item">
									<div class="puck-webhook-info">
										<h3>
											<span class="dashicons <?php echo 'plugin' === $repo['type'] ? 'dashicons-admin-plugins' : 'dashicons-admin-appearance'; ?>" style="color:#059669;"></span>
											<?php echo esc_html( $repo['name'] ); ?>
											(<code><?php echo esc_html( ucfirst( $repo['type'] ) ); ?> &bull; <?php echo esc_html( $repo['provider'] ); ?></code>)
										</h3>
										<p><?php esc_html_e( 'Monitored branch:', 'puck-push-pull' ); ?> <strong><?php echo esc_html( $repo['branch'] ); ?></strong> &bull; <?php esc_html_e( 'Auto-Deploy:', 'puck-push-pull' ); ?> <strong><?php echo ! empty( $repo['auto_deploy'] ) ? esc_html__( 'Active (Auto-Upgrades on Push)', 'puck-push-pull' ) : esc_html__( 'Inactive', 'puck-push-pull' ); ?></strong></p>
									</div>

									<div class="puck-webhook-fields">
										<div class="puck-field-group">
											<label><?php esc_html_e( 'Payload URL', 'puck-push-pull' ); ?></label>
											<div class="puck-input-group">
												<input type="text" class="puck-input puck-copy-field" readonly value="<?php echo esc_url( $webhook_url ); ?>" />
												<button type="button" class="puck-btn puck-btn-subtle puck-btn-copy" data-text="<?php echo esc_url( $webhook_url ); ?>"><?php esc_html_e( 'Copy', 'puck-push-pull' ); ?></button>
											</div>
										</div>

										<?php if ( 'aws' === $repo['provider'] ) : ?>
											<div class="puck-field-group">
												<label><?php esc_html_e( 'SNS Topic ARN', 'puck-push-pull' ); ?></label>
												<div class="puck-input-group">
													<input type="text" class="puck-input puck-copy-field" readonly value="<?php echo esc_attr( $sns_topic_arn ); ?>" />
													<button type="button" class="puck-btn puck-btn-subtle puck-btn-copy" data-text="<?php echo esc_attr( $sns_topic_arn ); ?>"><?php esc_html_e( 'Copy', 'puck-push-pull' ); ?></button>
												</div>
												<small class="puck-hint"><?php esc_html_e( 'Set this when editing the repository. SNS deliveries whose TopicArn does not match are rejected.', 'puck-push-pull' ); ?></small>
											</div>
										<?php else : ?>
											<div class="puck-field-group">
												<label><?php esc_html_e( 'Secret Key (HMAC-SHA256)', 'puck-push-pull' ); ?></label>
												<div class="puck-input-group">
													<input type="password" class="puck-input puck-copy-field" readonly autocomplete="off" value="<?php echo esc_attr( $webhook_secret ); ?>" />
													<button type="button" class="puck-btn puck-btn-subtle puck-btn-copy" data-text="<?php echo esc_attr( $webhook_secret ); ?>"><?php esc_html_e( 'Copy', 'puck-push-pull' ); ?></button>
												</div>
												<small class="puck-hint"><?php esc_html_e( 'Use this value in the provider webhook settings. It is never placed in the payload URL.', 'puck-push-pull' ); ?></small>
											</div>
										<?php endif; ?>
									</div>
								</div>
							<?php endforeach; ?>
						</div>
					</div>
				</div>

			<!-- TAB 4: AUDIT LOGS -->
			<?php elseif ( 'logs' === $active_tab ) : ?>
				<div class="puck-tab-pane">
					<div class="puck-card">
						<div class="puck-card-header">
							<h2><?php esc_html_e( 'Synchronization & Deployment History', 'puck-push-pull' ); ?></h2>
						</div>

						<div class="puck-table-responsive">
							<table class="puck-table">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Timestamp (UTC)', 'puck-push-pull' ); ?></th>
										<th><?php esc_html_e( 'Entity', 'puck-push-pull' ); ?></th>
										<th><?php esc_html_e( 'Action', 'puck-push-pull' ); ?></th>
										<th><?php esc_html_e( 'Status', 'puck-push-pull' ); ?></th>
										<th><?php esc_html_e( 'Commit SHA', 'puck-push-pull' ); ?></th>
										<th><?php esc_html_e( 'Details', 'puck-push-pull' ); ?></th>
										<th><?php esc_html_e( 'Actions', 'puck-push-pull' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php if ( empty( $logs ) ) : ?>
										<tr>
											<td colspan="7" style="text-align:center; padding:30px; color:#64748b;">
												<?php esc_html_e( 'No activity logged yet.', 'puck-push-pull' ); ?>
											</td>
										</tr>
									<?php else : ?>
										<?php foreach ( $logs as $l ) : ?>
											<tr>
												<td><code><?php echo esc_html( $l['created_at'] ); ?></code></td>
												<td><strong><?php echo esc_html( $l['repo_id'] ); ?></strong></td>
												<td><span class="puck-tag puck-tag-action-<?php echo esc_attr( $l['action'] ); ?>"><?php echo esc_html( strtoupper( $l['action'] ) ); ?></span></td>
												<td>
													<span class="puck-status-badge puck-status-<?php echo esc_attr( $l['status'] ); ?>">
														<?php echo esc_html( ucfirst( $l['status'] ) ); ?>
													</span>
												</td>
												<td><code><?php echo ! empty( $l['commit_sha'] ) ? esc_html( substr( $l['commit_sha'], 0, 8 ) ) : '—'; ?></code></td>
												<td><?php echo esc_html( $l['message'] ); ?></td>
												<td>
													<?php if ( in_array( $l['action'], array( 'pull', 'webhook' ), true ) ) : ?>
														<button type="button" class="puck-btn puck-btn-subtle puck-btn-xs puck-action-rollback" data-id="<?php echo esc_attr( $l['repo_id'] ); ?>">
															<?php esc_html_e( 'Rollback', 'puck-push-pull' ); ?>
														</button>
													<?php endif; ?>
												</td>
											</tr>
										<?php endforeach; ?>
									<?php endif; ?>
								</tbody>
							</table>
						</div>
					</div>
				</div>

			<!-- TAB 5: SETTINGS & VAULT -->
			<?php elseif ( 'settings' === $active_tab ) : ?>
				<div class="puck-tab-pane">
					<div class="puck-card">
						<h2><?php esc_html_e( 'Cryptographic Vault & Security Settings', 'puck-push-pull' ); ?></h2>
						<p><?php esc_html_e( 'Puck Push & Pull encrypts all Personal Access Tokens and App Passwords using authenticated AES-256-GCM encryption before storing them in the WordPress options table.', 'puck-push-pull' ); ?></p>

						<div class="puck-vault-info-box">
							<div class="puck-vault-badge">
								<span class="dashicons dashicons-shield"></span>
								<div>
									<h4><?php esc_html_e( 'AES-256-GCM Authenticated Encryption Active', 'puck-push-pull' ); ?></h4>
									<p><?php esc_html_e( 'Keys derived from AUTH_KEY, SECURE_AUTH_KEY, and LOGGED_IN_SALT. Tokens are never stored in plaintext.', 'puck-push-pull' ); ?></p>
								</div>
							</div>
						</div>

						<div class="puck-form-row" style="margin-top:24px;">
							<div class="puck-field-group">
								<label><?php esc_html_e( 'Pre-Update Backup Retention Count', 'puck-push-pull' ); ?></label>
								<div class="puck-input-group">
									<input type="number" min="1" max="10" class="puck-input" value="3" readonly />
								</div>
								<small class="puck-hint"><?php esc_html_e( 'Snapshots are saved to a protected, randomly named folder under wp-content/uploads/ before every deployment of themes and plugins.', 'puck-push-pull' ); ?></small>
							</div>
						</div>
					</div>

					<?php $this->render_rotation_card(); ?>
				</div>
			<?php endif; ?>
		</div>

		<!-- MODAL: ADD / EDIT REPOSITORY -->
		<div id="puck-repo-modal" class="puck-modal-backdrop" style="display:none;">
			<div class="puck-modal-window" role="dialog" aria-modal="true" aria-labelledby="puck-modal-title" tabindex="-1">
				<div class="puck-modal-header">
					<h3 id="puck-modal-title"><?php esc_html_e( 'Connect Git Repository', 'puck-push-pull' ); ?></h3>
					<button type="button" class="puck-modal-close">&times;</button>
				</div>
				<form id="puck-repo-form">
					<input type="hidden" id="puck_edit_id" name="id" value="" />

					<div class="puck-modal-body">
						<!-- Auto-picker for installed plugins/themes -->
						<div class="puck-field-group">
							<label for="puck_installed_picker"><?php esc_html_e( 'Quick Setup: Pick an Installed Plugin or Theme', 'puck-push-pull' ); ?></label>
							<select id="puck_installed_picker" class="puck-select">
								<option value="">— Or select an installed plugin/theme to auto-fill —</option>
								<optgroup label="<?php esc_attr_e( 'Installed Plugins', 'puck-push-pull' ); ?>">
									<?php foreach ( $installed_plugins as $p_slug => $p_data ) : ?>
										<option value="plugin:<?php echo esc_attr( $p_slug ); ?>" data-type="plugin" data-slug="<?php echo esc_attr( $p_slug ); ?>" data-name="<?php echo esc_attr( $p_data['name'] ); ?>" data-file="<?php echo esc_attr( $p_data['file'] ); ?>">
											<?php echo esc_html( $p_data['name'] ); ?> (plugin: <?php echo esc_html( $p_slug ); ?>)
										</option>
									<?php endforeach; ?>
								</optgroup>
								<optgroup label="<?php esc_attr_e( 'Installed Themes', 'puck-push-pull' ); ?>">
									<?php foreach ( $installed_themes as $t_slug => $t_data ) : ?>
										<option value="theme:<?php echo esc_attr( $t_slug ); ?>" data-type="theme" data-slug="<?php echo esc_attr( $t_slug ); ?>" data-name="<?php echo esc_attr( $t_data['name'] ); ?>" data-file="">
											<?php echo esc_html( $t_data['name'] ); ?> (theme: <?php echo esc_html( $t_slug ); ?>)
										</option>
									<?php endforeach; ?>
								</optgroup>
							</select>
							<small class="puck-hint"><?php esc_html_e( 'Fills the type, directory slug, repository name and main plugin file. You still need the repository URL; add a token for private repositories.', 'puck-push-pull' ); ?></small>
						</div>

						<div class="puck-form-row">
							<div class="puck-field-group" style="flex:1;">
								<label for="puck_entity_type"><?php esc_html_e( 'Entity Type', 'puck-push-pull' ); ?></label>
								<select id="puck_entity_type" name="type" class="puck-select">
									<option value="plugin"><?php esc_html_e( 'Plugin', 'puck-push-pull' ); ?></option>
									<option value="theme"><?php esc_html_e( 'Theme', 'puck-push-pull' ); ?></option>
								</select>
							</div>
							<div class="puck-field-group" style="flex:2;">
								<label for="puck_entity_slug"><?php esc_html_e( 'Directory Slug', 'puck-push-pull' ); ?> <span class="puck-required">*</span></label>
								<div class="puck-input-group">
									<input type="text" id="puck_entity_slug" name="slug" class="puck-input" placeholder="e.g. juliet-just-mask" required />
								</div>
							</div>
						</div>

						<!-- Plugin main file (visible only for plugins) -->
						<div class="puck-field-group" id="puck_file_group">
							<label for="puck_plugin_file"><?php esc_html_e( 'Main Plugin Entry File (Optional)', 'puck-push-pull' ); ?></label>
							<div class="puck-input-group">
								<input type="text" id="puck_plugin_file" name="file" class="puck-input" placeholder="e.g. juliet-just-mask.php (Leave blank for auto-detection)" />
							</div>
							<small class="puck-hint"><?php esc_html_e( 'File inside the plugin directory containing "Plugin Name:". Auto-detected if left blank.', 'puck-push-pull' ); ?></small>
						</div>

						<div class="puck-field-group">
							<label for="puck_provider_select"><?php esc_html_e( 'Git Platform Provider', 'puck-push-pull' ); ?></label>
							<select id="puck_provider_select" name="provider" class="puck-select">
								<option value="github">GitHub (.com & Enterprise)</option>
								<option value="gitlab">GitLab (.com & Self-Hosted)</option>
								<option value="bitbucket">Atlassian Bitbucket Cloud</option>
								<option value="gitea">Gitea & Forgejo</option>
								<option value="codeberg">Codeberg</option>
								<option value="azure">Microsoft Azure DevOps Repos</option>
								<option value="aws">AWS CodeCommit</option>
							</select>
							<small class="puck-hint" id="puck_provider_hint"></small>
						</div>

						<!-- Provider-specific settings; only the fields for the selected provider are shown. -->
						<div class="puck-form-row" id="puck_meta_row" style="display:none;">
							<div class="puck-field-group" id="puck_meta_enterprise_group" style="flex:1;display:none;">
								<label for="puck_meta_enterprise_url"><?php esc_html_e( 'Self-Hosted API URL', 'puck-push-pull' ); ?></label>
								<div class="puck-input-group">
									<input type="url" id="puck_meta_enterprise_url" class="puck-input" placeholder="https://git.example.com" />
								</div>
								<small class="puck-hint"><?php esc_html_e( 'Base URL of a GitHub Enterprise, self-hosted GitLab, or Gitea instance.', 'puck-push-pull' ); ?></small>
							</div>
							<div class="puck-field-group" id="puck_meta_project_group" style="flex:1;display:none;">
								<label for="puck_meta_project"><?php esc_html_e( 'Azure DevOps Project', 'puck-push-pull' ); ?></label>
								<div class="puck-input-group">
									<input type="text" id="puck_meta_project" class="puck-input" placeholder="MyProject" />
								</div>
								<small class="puck-hint"><?php esc_html_e( 'Defaults to the organization name when left blank.', 'puck-push-pull' ); ?></small>
							</div>
							<div class="puck-field-group" id="puck_meta_region_group" style="flex:1;display:none;">
								<label for="puck_meta_region"><?php esc_html_e( 'AWS Region', 'puck-push-pull' ); ?></label>
								<div class="puck-input-group">
									<input type="text" id="puck_meta_region" class="puck-input" placeholder="us-east-1" />
								</div>
								<small class="puck-hint"><?php esc_html_e( 'For CodeCommit, "Owner" is the Access Key ID and "Token" is the Secret Access Key.', 'puck-push-pull' ); ?></small>
							</div>
							<div class="puck-field-group" id="puck_meta_sns_group" style="flex:1;display:none;">
								<label for="puck_meta_sns_topic_arn"><?php esc_html_e( 'SNS Topic ARN', 'puck-push-pull' ); ?></label>
								<div class="puck-input-group">
									<input type="text" id="puck_meta_sns_topic_arn" class="puck-input" placeholder="arn:aws:sns:us-east-1:123456789012:puck" />
								</div>
								<small class="puck-hint"><?php esc_html_e( 'Required for CodeCommit webhooks: deliveries from any other SNS topic are rejected.', 'puck-push-pull' ); ?></small>
							</div>
						</div>

						<div class="puck-form-row">
							<div class="puck-field-group" style="flex:1;">
								<label for="puck_repo_owner"><?php esc_html_e( 'Owner / Org / Workspace', 'puck-push-pull' ); ?> <span class="puck-required">*</span></label>
								<div class="puck-input-group">
									<input type="text" id="puck_repo_owner" name="owner" class="puck-input" placeholder="e.g. harsh98trivedi" required />
								</div>
							</div>
							<div class="puck-field-group" style="flex:1;">
								<label for="puck_repo_name"><?php esc_html_e( 'Repository Name / Slug', 'puck-push-pull' ); ?> <span class="puck-required">*</span></label>
								<div class="puck-input-group">
									<input type="text" id="puck_repo_name" name="repo_name" class="puck-input" placeholder="e.g. juliet-just-mask" required />
								</div>
							</div>
						</div>

						<div class="puck-form-row">
							<div class="puck-field-group" style="flex:1;">
								<label for="puck_repo_branch"><?php esc_html_e( 'Tracking Branch', 'puck-push-pull' ); ?></label>
								<div class="puck-input-group">
									<input type="text" id="puck_repo_branch" name="branch" class="puck-input" value="main" />
								</div>
							</div>
							<div class="puck-field-group" style="flex:1;">
								<label for="puck_repo_channel"><?php esc_html_e( 'Update Channel', 'puck-push-pull' ); ?></label>
								<select id="puck_repo_channel" name="channel" class="puck-select">
									<option value="branch"><?php esc_html_e( 'Continuous (Every Commit on Branch)', 'puck-push-pull' ); ?></option>
									<option value="release"><?php esc_html_e( 'SemVer Releases (Git Tags Only)', 'puck-push-pull' ); ?></option>
								</select>
							</div>
						</div>

						<div class="puck-field-group">
							<label for="puck_repo_token"><?php esc_html_e( 'Personal Access Token / App Password', 'puck-push-pull' ); ?></label>
							<div class="puck-input-group">
								<div class="puck-prefix-box">
									<span class="dashicons dashicons-lock"></span>
								</div>
								<input type="password" id="puck_repo_token" name="token" class="puck-input" placeholder="ghp_... or glpat-... (Leave blank to keep existing)" />
							</div>
							<small class="puck-hint"><?php esc_html_e( 'Encrypted with AES-256-GCM. Requires repository read & write permissions.', 'puck-push-pull' ); ?></small>
						</div>

						<div class="puck-form-row" style="margin-top:16px;">
							<label class="puck-toggle-card">
								<input type="checkbox" id="puck_auto_deploy" name="auto_deploy" value="1" />
								<div class="puck-toggle-card-body">
									<strong><?php esc_html_e( 'Automatic Deployment on Push', 'puck-push-pull' ); ?></strong>
									<small><?php esc_html_e( 'Silently update local plugin or theme whenever Webhook receives a push.', 'puck-push-pull' ); ?></small>
								</div>
							</label>
						</div>

						<div class="puck-form-row">
							<label class="puck-toggle-card">
								<input type="checkbox" id="puck_auto_push" name="auto_push" value="1" />
								<div class="puck-toggle-card-body">
									<strong><?php esc_html_e( 'Automatic Push on Change', 'puck-push-pull' ); ?></strong>
									<small><?php esc_html_e( 'Scheduled with your sync interval. Commits local file changes to the monitored branch. Off by default; never force-pushes.', 'puck-push-pull' ); ?></small>
								</div>
							</label>
						</div>

						<div id="puck-test-result" style="display:none; margin-top:16px;"></div>
					</div>

					<div class="puck-modal-footer">
						<button type="button" class="puck-btn puck-btn-subtle" id="puck-btn-test-modal">
							<span class="dashicons dashicons-admin-generic"></span>
							<?php esc_html_e( 'Test Connection', 'puck-push-pull' ); ?>
						</button>
						<button type="submit" class="puck-btn puck-btn-primary">
							<?php esc_html_e( 'Save & Track Repository', 'puck-push-pull' ); ?>
						</button>
					</div>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the salt-rotation recovery card on the settings tab.
	 *
	 * The vault key is derived from the WordPress salts. Rotate them and every
	 * stored token stops decrypting: the ciphertext is intact, the key no longer
	 * matches it. Recovery needs the plaintext again, which only the operator
	 * has, so the card asks for the tokens once for the whole install and the
	 * endpoint re-encrypts and re-verifies them in the same pass.
	 *
	 * Rendered server-side rather than fetched, so the operator sees which
	 * repositories are affected without triggering an action first.
	 *
	 * @return void
	 */
	public function render_rotation_card() {
		$needing_token = $this->registry->get_repositories_needing_token();
		?>
		<div class="puck-card" style="margin-top:24px;">
			<h2><?php esc_html_e( 'Salt Rotation Recovery', 'puck-push-pull' ); ?></h2>

			<?php if ( empty( $needing_token ) ) : ?>
				<p class="puck-hint">
					<?php esc_html_e( 'Every stored token decrypts with the current salts. Nothing to recover.', 'puck-push-pull' ); ?>
				</p>
			<?php else : ?>
				<p>
					<?php esc_html_e( 'These repositories have a stored token that the current salts cannot decrypt, which happens when AUTH_KEY, SECURE_AUTH_KEY, LOGGED_IN_KEY or LOGGED_IN_SALT in wp-config.php has changed. Re-enter each token below: it is encrypted with the current key and tested against the provider in one pass. Only the plaintext you have is recoverable — a token you no longer know must be regenerated at the provider.', 'puck-push-pull' ); ?>
				</p>

				<form id="puck-rotate-form">
					<?php foreach ( $needing_token as $repo_id => $repo ) : ?>
						<div class="puck-field-group">
							<label for="puck_rotate_<?php echo esc_attr( $repo_id ); ?>">
								<?php
								printf(
									/* translators: 1: repository slug, 2: provider name. */
									esc_html__( '%1$s (%2$s)', 'puck-push-pull' ),
									esc_html( isset( $repo['slug'] ) ? $repo['slug'] : $repo_id ),
									esc_html( isset( $repo['provider'] ) ? $repo['provider'] : 'github' )
								);
								?>
							</label>
							<div class="puck-input-group">
								<div class="puck-prefix-box">
									<span class="dashicons dashicons-lock"></span>
								</div>
								<input
									type="password"
									id="puck_rotate_<?php echo esc_attr( $repo_id ); ?>"
									class="puck-input puck-rotate-token"
									data-repo-id="<?php echo esc_attr( $repo_id ); ?>"
									placeholder="<?php esc_attr_e( 'ghp_... or glpat-...', 'puck-push-pull' ); ?>"
									autocomplete="off"
								/>
							</div>
						</div>
					<?php endforeach; ?>

					<button type="submit" class="puck-btn puck-btn-primary">
						<?php esc_html_e( 'Re-encrypt and re-verify', 'puck-push-pull' ); ?>
					</button>
				</form>
			<?php endif; ?>

			<div id="puck-rotate-feedback" style="display:none; margin-top:16px;"></div>
		</div>
		<?php
	}
}
