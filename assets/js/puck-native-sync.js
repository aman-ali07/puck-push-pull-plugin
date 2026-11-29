/**
 * Puck Push & Pull — Native Admin Integration (themes.php & plugins.php)
 *
 * Injects a sleek, minimal floating Puck Sync card on native WordPress theme cards
 * and plugin table rows when managed by Puck Sync, with one-click update/deploy capability.
 *
 * @package Puck_Push_Pull
 */

(function($) {
	'use strict';

	if (typeof puckNativeData === 'undefined' || !puckNativeData.syncedRepos) {
		return;
	}

	var syncedRepos = puckNativeData.syncedRepos;

	/**
	 * Main Native Controller.
	 */
	var PuckNativeSync = {

		init: function() {
			var self = this;

			$(document).ready(function() {
				self.injectInstallLinks();
				self.processThemesPage();
				self.processPluginsPage();
				self.bindEvents();

				// Observe dynamic Backbone rendering on themes.php
				if ($('.theme-browser').length) {
					self.observeThemes();
				}
			});
		},

		/**
		 * Adds a compact "add from Git" link to the native list screens.
		 *
		 * These links point at the dedicated admin pages; the deploy handler
		 * below is intentionally left untouched.
		 *
		 * @return {void}
		 */
		injectInstallLinks: function() {
			var strings = (puckNativeData.strings && typeof puckNativeData.strings === 'object')
				? puckNativeData.strings
				: {};
			var themeLabel = strings.addThemeFromGit || 'Add Theme from Git';

			// Themes allow a link before the browser. Plugins use the PHP admin
			// notice instead: #the-list lives inside <tbody>, where an <a> would
			// be invalid markup.
			if ($('.theme-browser').length && !$('.puck-add-theme-from-git').length) {
				$('<a>', {
					'class': 'page-title-action puck-add-theme-from-git',
					'href': 'admin.php?page=puck-add-theme',
					'text': themeLabel
				}).insertBefore($('.theme-browser').first());
			}
		},

		/**
		 * Processes themes.php cards.
		 */
		processThemesPage: function() {
			var self = this;
			$('.theme-browser .theme, .theme-browser div[data-slug]').each(function() {
				var $card = $(this);
				var slug = $card.attr('data-slug');

				if (!slug) {
					// Fallback: search slug from heading or class
					var idAttr = $card.attr('id') || '';
					if (idAttr.indexOf('theme-') === 0) {
						slug = idAttr.replace('theme-', '');
					}
				}

				if (slug && syncedRepos[slug] && !$card.find('.puck-native-sync-card').length) {
					self.injectThemeCard($card, syncedRepos[slug]);
				}
			});

			// Process Theme Overlay Modal if open
			self.processThemeOverlay();
		},

		/**
		 * Injects ultra-minimal floating Puck Sync pill badge onto a theme card.
		 */
		injectThemeCard: function($themeCard, repo) {
			var isUpdate = !!repo.has_update;
			var statusClass = isUpdate ? 'puck-native-has-update' : 'puck-native-in-sync';
			var badgeClass = isUpdate ? 'puck-badge-amber' : 'puck-badge-emerald';
			var statusText = isUpdate ? puckNativeData.strings.updateReady : puckNativeData.strings.inSync;
			var btnText = isUpdate ? puckNativeData.strings.deployUpdate : puckNativeData.strings.deployLatest;

			var html = [
				'<div class="puck-native-sync-card ' + statusClass + '" data-id="' + repo.id + '">',
					'<div class="puck-native-pill-content">',
						'<svg width="14" height="14" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" class="puck-native-svg-icon">',
							'<circle cx="10" cy="10" r="9" fill="#059669" />',
							'<path d="M6 10l3 3 5-5" stroke="#ffffff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />',
						'</svg>',
						'<span class="puck-native-pill-title">Puck Sync</span>',
						'<span class="puck-badge ' + badgeClass + ' puck-native-pill-status">',
							'<span class="puck-dot"></span> ',
							statusText,
						'</span>',
					'</div>',
					'<div class="puck-native-pill-action">',
						'<button type="button" class="puck-btn puck-btn-xs puck-btn-primary puck-native-btn-deploy" data-id="' + repo.id + '" title="' + (isUpdate ? 'Deploy update from Git' : 'Update / Pull latest commit') + '">',
							'<span class="dashicons dashicons-download" aria-hidden="true"></span> ',
							btnText,
						'</button>',
					'</div>',
				'</div>'
			].join('');

			// Ensure theme card is relative positioning target
			if ($themeCard.css('position') === 'static') {
				$themeCard.css('position', 'relative');
			}

			// Clean existing if any
			$themeCard.find('.puck-native-sync-card').remove();

			var $screenshot = $themeCard.find('.theme-screenshot');
			if ($screenshot.length) {
				$screenshot.append(html);
			} else {
				$themeCard.prepend(html);
			}
		},

		/**
		 * Processes Theme Modal Overlay (.theme-overlay).
		 */
		processThemeOverlay: function() {
			var self = this;
			$('.theme-overlay').each(function() {
				var $overlay = $(this);
				var slug = $overlay.find('.theme-name').text().toLowerCase().replace(/\s+/g, '-');
				
				// Try data attribute
				var activeSlug = $('.theme.active').attr('data-slug');
				if (activeSlug && syncedRepos[activeSlug]) {
					slug = activeSlug;
				}

				if (slug && syncedRepos[slug] && !$overlay.find('.puck-native-overlay-bar').length) {
					var repo = syncedRepos[slug];
					var isUpdate = !!repo.has_update;
					var statusClass = isUpdate ? 'puck-badge-amber' : 'puck-badge-emerald';
					var statusText = isUpdate ? puckNativeData.strings.updateReady : puckNativeData.strings.inSync;

					var barHtml = [
						'<div class="puck-native-overlay-bar">',
							'<span class="puck-native-brand">',
								'<img src="' + repo.icon + '" class="puck-native-logo" alt="Puck" />',
								'<strong>Puck Sync:</strong>',
							'</span>',
							'<span class="puck-badge ' + statusClass + '"><span class="puck-dot"></span> ' + statusText + '</span>',
							'<span class="puck-native-meta">' + repo.provider + ' &bull; <code>' + repo.branch + '</code></span>',
							'<button type="button" class="puck-btn puck-btn-xs puck-btn-secondary puck-native-btn-deploy" data-id="' + repo.id + '">',
								'<span class="dashicons dashicons-download" aria-hidden="true"></span> ' + (isUpdate ? puckNativeData.strings.deployUpdate : puckNativeData.strings.deployLatest),
							'</button>',
						'</div>'
					].join('');

					$overlay.find('.theme-actions').prepend(barHtml);
				}
			});
		},

		/**
		 * Processes plugins.php table rows.
		 */
		processPluginsPage: function() {
			var self = this;
			$('#the-list tr[data-slug], #the-list tr[data-plugin]').each(function() {
				var $row = $(this);
				var slug = $row.attr('data-slug') || $row.attr('data-plugin') || '';
				if (slug.indexOf('/') !== -1) {
					slug = slug.split('/')[0];
				}

				if (slug && syncedRepos[slug] && !$row.find('.puck-native-plugin-badge').length) {
					var repo = syncedRepos[slug];
					var isUpdate = !!repo.has_update;
					var badgeClass = isUpdate ? 'puck-badge-amber' : 'puck-badge-emerald';
					var statusText = isUpdate ? puckNativeData.strings.updateReady : puckNativeData.strings.inSync;

					var badgeHtml = [
						'<div class="puck-native-plugin-badge">',
							'<span class="puck-badge ' + badgeClass + '">',
								'<img src="' + repo.icon + '" class="puck-native-logo" alt="Puck" />',
								'<span class="puck-dot"></span> Puck Sync: ' + statusText,
							'</span>',
							'<button type="button" class="puck-btn puck-btn-xs puck-btn-secondary puck-native-btn-deploy" data-id="' + repo.id + '">',
								'<span class="dashicons dashicons-download" aria-hidden="true"></span> ' + (isUpdate ? puckNativeData.strings.deployUpdate : puckNativeData.strings.deployLatest),
							'</button>',
						'</div>'
					].join('');

					$row.find('.plugin-title strong').append(badgeHtml);
				}
			});
		},

		/**
		 * MutationObserver for dynamic Backbone theme card rendering.
		 */
		observeThemes: function() {
			var self = this;
			var target = document.querySelector('.theme-browser');
			if (!target) return;

			var observer = new MutationObserver(function() {
				self.processThemesPage();
			});

			observer.observe(target, { childList: true, subtree: true });

			// Periodic fallback check
			setInterval(function() {
				self.processThemesPage();
			}, 1000);
		},

		/**
		 * Binds AJAX deployment action events.
		 */
		bindEvents: function() {
			var self = this;

			$(document).on('click', '.puck-native-btn-deploy, .puck-widget-btn-deploy', function(e) {
				e.preventDefault();
				e.stopPropagation();

				var $btn = $(this);
				var repoId = $btn.attr('data-id');
				if (!repoId) return;

				var originalHtml = $btn.html();
				$btn.prop('disabled', true).html('<span class="dashicons dashicons-update spin" aria-hidden="true"></span> ' + puckNativeData.strings.deploying);

				$.ajax({
					url: puckNativeData.restUrl + '/pull',
					method: 'POST',
					beforeSend: function(xhr) {
						xhr.setRequestHeader('X-WP-Nonce', puckNativeData.nonce);
					},
					contentType: 'application/json',
					data: JSON.stringify({ repo_id: repoId }),
					success: function() {
						$btn.html('<span class="dashicons dashicons-yes" aria-hidden="true"></span> ' + puckNativeData.strings.successDeploy);
						setTimeout(function() {
							location.reload();
						}, 600);
					},
					error: function(xhr) {
						var msg = (xhr.responseJSON && xhr.responseJSON.error) ? xhr.responseJSON.error : puckNativeData.strings.errorDeploy;
						alert('Error: ' + msg);
						$btn.prop('disabled', false).html(originalHtml);
					}
				});
			});
		}
	};

	PuckNativeSync.init();

})(jQuery);
