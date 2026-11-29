/**
 * Puck Push & Pull — Admin JavaScript Controller
 *
 * Implements AJAX actions: connection testing, differential scanning,
 * push and pull triggers for both Themes and Plugins, modal controllers,
 * installed entity auto-filling, and clipboard handlers.
 *
 * @package Puck_Push_Pull
 */

(function($) {
	'use strict';

	/**
	 * Escapes a value before it is concatenated into an HTML string.
	 *
	 * File paths come from the local filesystem and error messages come from
	 * remote provider responses; neither is trusted markup.
	 *
	 * @param {*} value Value to escape.
	 * @return {string} Escaped text.
	 */
	var escapeHtml = function(value) {
		return $('<div>').text(value == null ? '' : String(value)).html();
	};

	/**
	 * Returns the localized config object available on the current screen.
	 *
	 * The dashboard localizes puckData, while the standalone install pages
	 * localize only puckInstallData. Handlers shared by both screens resolve
	 * their endpoint and nonce through here.
	 *
	 * @return {Object} Localized config, or an empty object when neither is present.
	 */
	var puckConfig = function() {
		if (typeof puckInstallData !== 'undefined' && puckInstallData) {
			return puckInstallData;
		}
		if (typeof puckData !== 'undefined' && puckData) {
			return puckData;
		}
		return {};
	};

	var PuckApp = {
		init: function() {
			this.bindEvents();
			this.initDiffViewer();
		},

		bindEvents: function() {
			var self = this;

			// Entity type switch (show/hide plugin main file field)
			$('#puck_entity_type').on('change', function() {
				if ($(this).val() === 'plugin') {
					$('#puck_file_group').slideDown(150);
					$('#puck_entity_slug').attr('placeholder', 'e.g. juliet-just-mask');
				} else {
					$('#puck_file_group').slideUp(150);
					$('#puck_entity_slug').attr('placeholder', 'e.g. harsh-trivedi');
				}
			});

			// Provider switch (show only the settings that provider understands)
			$('#puck_provider_select').on('change', function() {
				self.updateProviderFields();
			});

			// Installed Plugins/Themes Auto-Fill Picker
			$('#puck_installed_picker').on('change', function() {
				var selected = $(this).find(':selected');
				if (!selected.val()) {
					return;
				}

				var type = selected.data('type');
				var slug = selected.data('slug');
				var name = selected.data('name');
				var file = selected.data('file');

				$('#puck_entity_type').val(type).trigger('change');
				$('#puck_entity_slug').val(slug);
				$('#puck_repo_name').val(slug);
				if (file) {
					$('#puck_plugin_file').val(file);
				}
			});

			// Entity Filter Pills (All / Plugins / Themes)
			$('.puck-filter-btn').on('click', function(e) {
				e.preventDefault();
				$('.puck-filter-btn').removeClass('active');
				$(this).addClass('active');

				var filter = $(this).data('filter');
				if (filter === 'all') {
					$('.puck-repo-card').fadeIn(150);
				} else {
					$('.puck-repo-card').hide();
					$('.puck-repo-card[data-type="' + filter + '"]').fadeIn(150);
				}
			});

			// Open Add Modal
			$('#puck-btn-open-add-modal, #puck-btn-empty-add').on('click', function(e) {
				e.preventDefault();
				self.openRepoModal();
			});

			// Open Edit Modal
			$('.puck-action-edit').on('click', function(e) {
				e.preventDefault();
				self.editRepository($(this));
			});

			// Close Modal
			$('.puck-modal-close, .puck-modal-backdrop').on('click', function(e) {
				if ($(e.target).hasClass('puck-modal-backdrop') || $(e.target).hasClass('puck-modal-close')) {
					$('#puck-repo-modal').fadeOut(150);
				}
			});

			// Prevent modal window click propagation
			$('.puck-modal-window').on('click', function(e) {
				e.stopPropagation();
			});

			// Test Connection inside Modal
			$('#puck-btn-test-modal').on('click', function(e) {
				e.preventDefault();
				self.testConnectionModal();
			});

			// Save Repository Form
			$('#puck-repo-form').on('submit', function(e) {
				e.preventDefault();
				self.saveRepositoryForm();
			});

			// Salt-rotation recovery: re-encrypt every token entered in the
			// settings card and re-verify each connection in the same pass.
			$('#puck-rotate-form').on('submit', function(e) {
				e.preventDefault();
				self.rotateTokens();
			});

			// Delete Repository Action
			$('.puck-action-delete').on('click', function(e) {
				e.preventDefault();
				var id = $(this).data('id');
				if (confirm(puckData.strings.confirmDelete)) {
					self.deleteRepository(id);
				}
			});

			// Quick Test Connection from Card
			$('.puck-action-test').on('click', function(e) {
				e.preventDefault();
				var id = $(this).data('id');
				var btn = $(this);
				btn.prop('disabled', true).text(puckData.strings.testing);

				$.ajax({
					url: puckData.restUrl + '/test-connection',
					method: 'POST',
					beforeSend: function(xhr) {
						xhr.setRequestHeader('X-WP-Nonce', puckData.nonce);
					},
					contentType: 'application/json',
					data: JSON.stringify({ id: id, provider: btn.data('provider') || 'github' }),
					success: function(res) {
						alert(res.message);
					},
					error: function(xhr) {
						var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Connection failed';
						alert('Error: ' + msg);
					},
					complete: function() {
						btn.prop('disabled', false).html('<span class="dashicons dashicons-admin-generic"></span> Test Access');
					}
				});
			});

			// Deploy Latest (Pull) Action (Supports both Plugin and Theme Upgrades)
			$('.puck-action-pull').on('click', function(e) {
				e.preventDefault();
				var id = $(this).data('id');
				if (confirm(puckData.strings.confirmPull)) {
					self.deployPull(id, $(this));
				}
			});

			// Rollback Action
			$('.puck-action-rollback').on('click', function(e) {
				e.preventDefault();
				var id = $(this).data('id');
				if (confirm(puckData.strings.confirmRollback)) {
					self.executeRollback(id);
				}
			});

			// Check Updates & Purge Transients Button
			$('#puck-btn-purge-cache, #puck-btn-check-all-updates').on('click', function(e) {
				e.preventDefault();
				var btn = $(this);
				btn.prop('disabled', true).text(puckData.strings.checking);

				$.ajax({
					url: puckData.restUrl + '/purge-cache',
					method: 'POST',
					beforeSend: function(xhr) {
						xhr.setRequestHeader('X-WP-Nonce', puckData.nonce);
					},
					success: function() {
						location.reload();
					},
					complete: function() {
						btn.prop('disabled', false);
					}
				});
			});

			// Rescan Differential in Studio
			$('#puck-btn-refresh-diff').on('click', function(e) {
				e.preventDefault();
				var id = $(this).data('id');
				self.loadDiff(id);
			});

			// Submit Push in Studio
			$('#puck-push-form').on('submit', function(e) {
				e.preventDefault();
				if (confirm(puckData.strings.confirmPush)) {
					self.submitPushForm();
				}
			});

			// Copy Buttons
			$('.puck-btn-copy').on('click', function(e) {
				e.preventDefault();
				var text = $(this).data('text');
				var btn = $(this);
				navigator.clipboard.writeText(text).then(function() {
					var original = btn.text();
					btn.text('Copied!');
					setTimeout(function() {
						btn.text(original);
					}, 1800);
				});
			});

			// Install from Git on the native "add new" screens.
			$('#puck-install-form').on('submit', function(e) {
				e.preventDefault();
				self.installFromGit($(this));
			});

			// Write and push puck.json for a tracked repository.
			$(document).on('click', '.puck-action-push-config', function(e) {
				e.preventDefault();
				self.pushConfig($(this));
			});
		},

		openRepoModal: function() {
			$('#puck-repo-form')[0].reset();
			$('#puck_edit_id').val('');
			$('#puck-test-result').hide().empty();
			$('#puck_file_group').show(); // Default to plugin file group visible
			$('#puck-modal-title').text('Connect Git Repository');
			this.updateProviderFields();
			$('#puck-repo-modal').fadeIn(150);
		},

		editRepository: function(btn) {
			var data = btn.data();

			$('#puck-repo-form')[0].reset();
			$('#puck_edit_id').val(data.id || '');
			$('#puck_entity_type').val(data.type || 'plugin').trigger('change');
			$('#puck_entity_slug').val(data.slug || '');
			$('#puck_plugin_file').val(data.file || '');
			$('#puck_provider_select').val(data.provider || 'github');
			$('#puck_repo_owner').val(data.owner || '');
			$('#puck_repo_name').val(data.repoName || '');
			$('#puck_repo_branch').val(data.branch || 'main');
			$('#puck_repo_channel').val(data.channel || 'branch');
			$('#puck_auto_deploy').prop('checked', String(data.autoDeploy) === '1');
			$('#puck_auto_push').prop('checked', String(data.autoPush) === '1');
			$('#puck_meta_enterprise_url').val(data.enterpriseUrl || '');
			$('#puck_meta_project').val(data.project || '');
			$('#puck_meta_region').val(data.region || '');
			$('#puck_meta_sns_topic_arn').val(data.snsTopicArn || '');
			$('#puck-test-result').hide().empty();
			$('#puck-modal-title').text(puckData.strings.editRepository || 'Configure Repository');
			this.updateProviderFields();
			$('#puck-repo-modal').fadeIn(150);
		},

		/**
		 * Shows the provider-specific settings that apply to the current choice.
		 *
		 * @return {void}
		 */
		updateProviderFields: function() {
			var provider = $('#puck_provider_select').val();
			var selfHosted = provider === 'github' || provider === 'gitlab' || provider === 'gitea';
			var hints = {
				aws: 'Owner is the Access Key ID; Token is the Secret Access Key.',
				azure: 'Owner is the Azure DevOps organization.',
				bitbucket: 'Use an App Password; Token may be "username:app_password".'
			};

			$('#puck_meta_enterprise_group').toggle(selfHosted);
			$('#puck_meta_project_group').toggle(provider === 'azure');
			$('#puck_meta_region_group').toggle(provider === 'aws');
			$('#puck_meta_sns_group').toggle(provider === 'aws');
			$('#puck_meta_row').toggle(selfHosted || provider === 'azure' || provider === 'aws');
			$('#puck_provider_hint').text(hints[provider] || '');
		},

		/**
		 * Collects only the settings the selected provider understands.
		 *
		 * Sending unrelated keys would let an edit overwrite another provider's
		 * stored metadata with an empty string.
		 *
		 * @return {Object} Metadata payload.
		 */
		metadataPayload: function() {
			var provider = $('#puck_provider_select').val();
			var meta = {};

			if (provider === 'github' || provider === 'gitlab' || provider === 'gitea') {
				meta.enterprise_url = $.trim($('#puck_meta_enterprise_url').val());
			}
			if (provider === 'azure') {
				meta.project = $.trim($('#puck_meta_project').val());
			}
			if (provider === 'aws') {
				meta.region          = $.trim($('#puck_meta_region').val());
				meta.sns_topic_arn   = $.trim($('#puck_meta_sns_topic_arn').val());
			}

			return meta;
		},

		testConnectionModal: function() {
			var resultBox = $('#puck-test-result');
			resultBox.show().html('<div class="puck-loading-spinner"><span class="dashicons dashicons-update spin"></span> Validating credentials...</div>');

			var payload = {
				id: $('#puck_edit_id').val(),
				provider: $('#puck_provider_select').val(),
				owner: $('#puck_repo_owner').val(),
				repo_name: $('#puck_repo_name').val(),
				token: $('#puck_repo_token').val(),
				metadata: this.metadataPayload()
			};

			$.ajax({
				url: puckData.restUrl + '/test-connection',
				method: 'POST',
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', puckData.nonce);
				},
				contentType: 'application/json',
				data: JSON.stringify(payload),
				success: function(res) {
					if (res.success) {
						resultBox.html('<div class="puck-badge puck-badge-emerald" style="width:100%;padding:10px;justify-content:center;">&#10003; ' + escapeHtml(res.message) + '</div>');
					} else {
						resultBox.html('<div class="puck-badge puck-badge-amber" style="width:100%;padding:10px;justify-content:center;">&times; ' + escapeHtml(res.message) + '</div>');
					}
				},
				error: function(xhr) {
					var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Connection test failed';
					resultBox.html('<div class="puck-badge puck-badge-amber" style="width:100%;padding:10px;justify-content:center;">&times; ' + escapeHtml(msg) + '</div>');
				}
			});
		},

		saveRepositoryForm: function() {
			var data = {
				id: $('#puck_edit_id').val(),
				type: $('#puck_entity_type').val(),
				slug: $('#puck_entity_slug').val(),
				file: $('#puck_plugin_file').val(),
				provider: $('#puck_provider_select').val(),
				owner: $('#puck_repo_owner').val(),
				repo_name: $('#puck_repo_name').val(),
				branch: $('#puck_repo_branch').val(),
				channel: $('#puck_repo_channel').val(),
				token: $('#puck_repo_token').val(),
				auto_deploy: $('#puck_auto_deploy').is(':checked'),
				auto_push: $('#puck_auto_push').is(':checked'),
				metadata: this.metadataPayload()
			};

			$.ajax({
				url: puckData.restUrl + '/save-repo',
				method: 'POST',
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', puckData.nonce);
				},
				contentType: 'application/json',
				data: JSON.stringify(data),
				success: function(res) {
					$('#puck-repo-modal').fadeOut(150);
					location.reload();
				},
				error: function(xhr) {
					var msg = (xhr.responseJSON && xhr.responseJSON.error) ? xhr.responseJSON.error : 'Save failed';
					alert('Error: ' + msg);
				}
			});
		},

		rotateTokens: function() {
			var tokens = {};
			var filled = 0;

			$('.puck-rotate-token').each(function() {
				var value = $.trim($(this).val());
				if (!value) {
					return;
				}
				tokens[$(this).data('repo-id')] = value;
				filled++;
			});

			var feedback = $('#puck-rotate-feedback');

			if (!filled) {
				feedback.text(puckData.strings.rotateNone).show();
				return;
			}

			var btn = $('#puck-rotate-form button[type="submit"]');
			btn.prop('disabled', true).text(puckData.strings.rotating);
			feedback.hide().empty();

			$.ajax({
				url: puckData.restUrl + '/rotate-tokens',
				method: 'POST',
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', puckData.nonce);
				},
				contentType: 'application/json',
				data: JSON.stringify({ tokens: tokens }),
				success: function(res) {
					var list = $('<ul>');

					(res.results || []).forEach(function(result) {
						// .text() escapes, so the provider's message is inserted
						// as text rather than markup.
						var label = result.slug || result.id;

						// A saved token that the provider rejected is a
						// different failure from a token that could not be
						// stored, and both differ from "no token supplied".
						var outcome = result.success
							? puckData.strings.rotateVerified
							: (result.saved ? puckData.strings.rotateRejected : puckData.strings.rotateNotSaved);

						list.append(
							$('<li>').append(
								$('<strong>').text(label + ': '),
								document.createTextNode(outcome + ' ' + (result.message || ''))
							)
						);
					});

					feedback.empty().append(list).show();
					$('.puck-rotate-token').val('');
				},
				error: function(xhr) {
					var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : puckData.strings.rotateFailed;
					feedback.text(msg).show();
				},
				complete: function() {
					btn.prop('disabled', false).text(puckData.strings.rotateAction);
				}
			});
		},

		deleteRepository: function(id) {
			$.ajax({
				url: puckData.restUrl + '/delete-repo',
				method: 'POST',
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', puckData.nonce);
				},
				contentType: 'application/json',
				data: JSON.stringify({ id: id }),
				success: function() {
					location.reload();
				},
				error: function() {
					alert('Could not delete repository.');
				}
			});
		},

		deployPull: function(id, btn) {
			btn.prop('disabled', true).text(puckData.strings.deploying);

			$.ajax({
				url: puckData.restUrl + '/pull',
				method: 'POST',
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', puckData.nonce);
				},
				contentType: 'application/json',
				data: JSON.stringify({ repo_id: id }),
				success: function(res) {
					alert('Update deployed successfully!');
					location.reload();
				},
				error: function(xhr) {
					var msg = (xhr.responseJSON && xhr.responseJSON.error) ? xhr.responseJSON.error : 'Deployment failed';
					alert('Error: ' + msg);
				},
				complete: function() {
					var isPlugin = btn.closest('.puck-repo-card').data('type') === 'plugin';
					btn.prop('disabled', false).html('<span class="dashicons dashicons-download"></span> ' + (isPlugin ? 'Deploy Plugin' : 'Deploy Theme'));
				}
			});
		},

		executeRollback: function(id) {
			$.ajax({
				url: puckData.restUrl + '/rollback',
				method: 'POST',
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', puckData.nonce);
				},
				contentType: 'application/json',
				data: JSON.stringify({ repo_id: id }),
				success: function(res) {
					alert(res.message);
					location.reload();
				},
				error: function(xhr) {
					var msg = (xhr.responseJSON && xhr.responseJSON.error) ? xhr.responseJSON.error : 'Rollback failed';
					alert('Error: ' + msg);
				}
			});
		},

		initDiffViewer: function() {
			var container = $('#puck-diff-container');
			if (container.length) {
				var id = container.data('id');
				if (id) {
					this.loadDiff(id);
				}
			}
		},

		loadDiff: function(id) {
			var container = $('#puck-diff-container');
			container.html('<div class="puck-loading-spinner"><span class="dashicons dashicons-update spin"></span> Computing differential SHA-256 tree...</div>');

			$.ajax({
				url: puckData.restUrl + '/diff/' + id,
				method: 'GET',
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', puckData.nonce);
				},
				success: function(delta) {
					if (delta.total_changes === 0) {
						container.html('<div class="puck-diff-box"><p style="margin:0;color:#059669;font-weight:600;">&#10003; Local filesystem matches remote baseline manifest perfectly. No pending file modifications.</p></div>');
						$('#puck-btn-submit-push').prop('disabled', true);
						return;
					}

					$('#puck-btn-submit-push').prop('disabled', false);

					var html = '<div class="puck-diff-box"><ul class="puck-diff-list">';

					// Modified
					if (delta.modified && delta.modified.length) {
						delta.modified.forEach(function(f) {
							html += '<li class="puck-diff-item puck-diff-mod"><span class="puck-diff-badge">MODIFIED</span> ' + escapeHtml(f) + '</li>';
						});
					}

					// Added
					if (delta.added && delta.added.length) {
						delta.added.forEach(function(f) {
							html += '<li class="puck-diff-item puck-diff-add"><span class="puck-diff-badge">ADDED</span> ' + escapeHtml(f) + '</li>';
						});
					}

					// Deleted
					if (delta.deleted && delta.deleted.length) {
						delta.deleted.forEach(function(f) {
							html += '<li class="puck-diff-item puck-diff-del"><span class="puck-diff-badge">DELETED</span> ' + escapeHtml(f) + '</li>';
						});
					}

					html += '</ul></div>';
					container.html(html);
				},
				error: function(xhr) {
					var msg = (xhr.responseJSON && xhr.responseJSON.error) ? xhr.responseJSON.error : 'Failed to scan files';
					container.html('<div class="puck-diff-box"><p style="margin:0;color:#f43f5e;">&times; ' + escapeHtml(msg) + '</p></div>');
				}
			});
		},

		submitPushForm: function() {
			var form = $('#puck-push-form');
			var btn = $('#puck-btn-submit-push');
			btn.prop('disabled', true).text(puckData.strings.pushing);

			var payload = {
				repo_id: form.find('[name="repo_id"]').val(),
				message: form.find('[name="message"]').val(),
				branch: form.find('[name="branch"]').val(),
				force: form.find('[name="force"]').is(':checked')
			};

			$.ajax({
				url: puckData.restUrl + '/push',
				method: 'POST',
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', puckData.nonce);
				},
				contentType: 'application/json',
				data: JSON.stringify(payload),
				success: function(res) {
					alert('Successfully committed and pushed ' + res.files_count + ' file(s) with commit ' + res.new_commit_sha.substring(0, 8) + '!');
					location.reload();
				},
				error: function(xhr) {
					var msg = (xhr.responseJSON && xhr.responseJSON.error) ? xhr.responseJSON.error : 'Push failed';
					alert('Push Error: ' + msg);
					btn.prop('disabled', false).html('<span class="dashicons dashicons-upload"></span> Commit & Push Changes to Remote');
				}
			});
		},

		/**
		 * Submits the "Add from Git" form. Server text is escaped and the
		 * operator is pointed at the overview instead of being redirected.
		 *
		 * @param {Object} $form jQuery-wrapped install form.
		 * @return {void}
		 */
		installFromGit: function($form) {
			var cfg    = puckConfig();
			var btn    = $('#puck-btn-install');
			var status = $('#puck-install-status');
			var strings = cfg.strings || {};

			var payload = {
				type: $form.data('type'),
				url: $.trim($('#puck_install_url').val() || ''),
				provider: $('#puck_install_provider').val(),
				owner: $.trim($('#puck_install_owner').val() || ''),
				repo_name: $.trim($('#puck_install_repo_name').val() || ''),
				branch: $.trim($('#puck_install_branch').val() || ''),
				name: $.trim($('#puck_install_name').val() || ''),
				slug: $.trim($('#puck_install_slug').val() || ''),
				token: $.trim($('#puck_install_token').val() || '')
			};

			btn.prop('disabled', true);
			status.removeClass('puck-install-error puck-install-success')
				.addClass('puck-install-progress')
				.text(strings.installing || 'Installing from Git...');

			$.ajax({
				url: cfg.restUrl + '/install',
				method: 'POST',
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', cfg.nonce);
				},
				contentType: 'application/json',
				data: JSON.stringify(payload),
				success: function(res) {
					var message = (res && res.message) ? res.message : (strings.success || 'Installed successfully.');
					status.removeClass('puck-install-progress').addClass('puck-install-success');
					status.html('<span class="dashicons dashicons-yes"></span> ' + escapeHtml(message));

					if (res && res.repo_id) {
						var overview = 'admin.php?page=puck-push-pull&tab=overview';
						status.append(document.createTextNode(' '));
						status.append($('<a>').attr('href', overview).text(strings.viewOverview || 'View in overview'));
						status.append(document.createTextNode(' — ' + escapeHtml(res.repo_id)));
					}
				},
				error: function(xhr) {
					var msg = (xhr.responseJSON && (xhr.responseJSON.error || xhr.responseJSON.message))
						? (xhr.responseJSON.error || xhr.responseJSON.message)
						: (strings.error || 'Installation failed.');
					status.removeClass('puck-install-progress').addClass('puck-install-error').text(msg);
				},
				complete: function() {
					btn.prop('disabled', false);
				}
			});
		},

		/**
		 * Writes puck.json into a tracked entity and pushes only that file.
		 *
		 * @param {Object} $btn jQuery-wrapped push-config button.
		 * @return {void}
		 */
		pushConfig: function($btn) {
			var self    = this;
			var cfg     = puckConfig();
			var strings = cfg.strings || {};
			var id      = $btn.data('id');
			if (!id) {
				return;
			}

			$btn.prop('disabled', true).text(strings.installing || 'Updating...');

			$.ajax({
				url: cfg.restUrl + '/push-config',
				method: 'POST',
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', cfg.nonce);
				},
				contentType: 'application/json',
				data: JSON.stringify({
					repo_id: id,
					message: strings.pushConfig || 'Puck: update puck.json'
				}),
				success: function(res) {
					var message = (res && res.new_commit_sha)
						? 'Pushed config in commit ' + res.new_commit_sha.substring(0, 8)
						: (strings.success || 'Config pushed.');
					self.notify(message, true);
				},
				error: function(xhr) {
					var msg = (xhr.responseJSON && (xhr.responseJSON.error || xhr.responseJSON.message))
						? (xhr.responseJSON.error || xhr.responseJSON.message)
						: (strings.error || 'Could not push the config file.');
					self.notify(msg, false);
				},
				complete: function() {
					$btn.prop('disabled', false).html('<span class="dashicons dashicons-admin-settings"></span> Push config');
				}
			});
		},

		/**
		 * Shows a short-lived notice, reusing an existing notice element when
		 * the screen provides one.
		 *
		 * @param {string}  message Server message (escaped here).
		 * @param {boolean} success Whether the request succeeded.
		 * @return {void}
		 */
		notify: function(message, success) {
			var html = '<div class="puck-badge ' + (success ? 'puck-badge-emerald' : 'puck-badge-amber') + '">'
				+ escapeHtml(message) + '</div>';
			var $notice = $('#puck-notice');
			if ($notice.length) {
				$notice.html(html).show();
				return;
			}

			var $temporary = $('<div class="notice is-dismissible puck-inline-notice"></div>').html(html);
			$('.puck-wrap').first().prepend($temporary);
			window.setTimeout(function() {
				$temporary.remove();
			}, 5000);
		}
	};

	$(document).ready(function() {
		PuckApp.init();
	});

})(jQuery);
