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
					data: JSON.stringify({ id: id, provider: 'github' }),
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
		},

		openRepoModal: function() {
			$('#puck-repo-form')[0].reset();
			$('#puck_edit_id').val('');
			$('#puck-test-result').hide().empty();
			$('#puck_file_group').show(); // Default to plugin file group visible
			$('#puck-modal-title').text('Connect Git Repository');
			$('#puck-repo-modal').fadeIn(150);
		},

		testConnectionModal: function() {
			var resultBox = $('#puck-test-result');
			resultBox.show().html('<div class="puck-loading-spinner"><span class="dashicons dashicons-update spin"></span> Validating credentials...</div>');

			var payload = {
				id: $('#puck_edit_id').val(),
				provider: $('#puck_provider_select').val(),
				owner: $('#puck_repo_owner').val(),
				repo_name: $('#puck_repo_name').val(),
				token: $('#puck_repo_token').val()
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
						resultBox.html('<div class="puck-badge puck-badge-emerald" style="width:100%;padding:10px;justify-content:center;">&#10003; ' + res.message + '</div>');
					} else {
						resultBox.html('<div class="puck-badge puck-badge-amber" style="width:100%;padding:10px;justify-content:center;">&times; ' + res.message + '</div>');
					}
				},
				error: function(xhr) {
					var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Connection test failed';
					resultBox.html('<div class="puck-badge puck-badge-amber" style="width:100%;padding:10px;justify-content:center;">&times; ' + msg + '</div>');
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
				auto_deploy: $('#puck_auto_deploy').is(':checked')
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
							html += '<li class="puck-diff-item puck-diff-mod"><span class="puck-diff-badge">MODIFIED</span> ' + f + '</li>';
						});
					}

					// Added
					if (delta.added && delta.added.length) {
						delta.added.forEach(function(f) {
							html += '<li class="puck-diff-item puck-diff-add"><span class="puck-diff-badge">ADDED</span> ' + f + '</li>';
						});
					}

					// Deleted
					if (delta.deleted && delta.deleted.length) {
						delta.deleted.forEach(function(f) {
							html += '<li class="puck-diff-item puck-diff-del"><span class="puck-diff-badge">DELETED</span> ' + f + '</li>';
						});
					}

					html += '</ul></div>';
					container.html(html);
				},
				error: function(xhr) {
					var msg = (xhr.responseJSON && xhr.responseJSON.error) ? xhr.responseJSON.error : 'Failed to scan files';
					container.html('<div class="puck-diff-box"><p style="margin:0;color:#f43f5e;">&times; ' + msg + '</p></div>');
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
		}
	};

	$(document).ready(function() {
		PuckApp.init();
	});

})(jQuery);
