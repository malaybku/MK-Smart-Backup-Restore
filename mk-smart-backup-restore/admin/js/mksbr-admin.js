/* MK Smart Backup & Restore - admin scripts */
(function ($) {
	'use strict';

	var data = window.mksbrData || {};
	var polling = null;
	var restoreRunning = false;

	function notify(message, type) {
		var $notice = $('<div class="notice notice-' + (type || 'info') + ' is-dismissible"><p></p></div>');
		$notice.find('p').text(message);
		$('.mksbr-wrap h1').first().after($notice);
		window.setTimeout(function () { $notice.fadeOut(300, function () { $(this).remove(); }); }, 8000);
	}

	function setProgress(percent, text, visible) {
		var $wrap = $('#mksbr-progress');
		if (typeof visible === 'boolean') {
			$wrap.toggleClass('is-visible', visible);
		}
		$('#mksbr-progress-fill').css('width', Math.max(0, Math.min(100, percent)) + '%');
		$('#mksbr-progress-text').text(text || '');
	}

	function setRunning(running, label) {
		var $button = $('#mksbr-backup-now');
		var $cancel = $('#mksbr-cancel-backup');
		var $state = $('#mksbr-backup-state');
		$button.prop('disabled', running);
		$cancel.toggleClass('hidden', !running);
		$cancel.prop('disabled', false);
		$state.toggleClass('is-running', running);
		$state.text(running ? (label || mksbrI18n()) : '');
	}

	function mksbrI18n() {
		return (data.i18n && data.i18n.running) || 'Backup in progress...';
	}

	function renderHistory(history) {
		var $body = $('#mksbr-history-body');
		if (!$body.length || !history) {
			return;
		}
		$body.empty();
		if (!history.length) {
			$body.append($('<tr>').append($('<td colspan="6" class="mksbr-muted">').text('No backups yet.')));
			return;
		}
		$.each(history, function (i, record) {
			var $row = $('<tr>');
			$row.append($('<td>').append($('<code>').text(record.base || record.id)));
			$row.append($('<td>').text(record.created));
			$row.append($('<td>').text(record.size));
			$row.append($('<td>').text(record.locations || '—'));

			var statusClass = record.status === 'success' ? 'is-ok' : (record.status === 'running' ? 'is-run' : 'is-fail');
			$row.append($('<td>').append($('<span class="mksbr-status">').addClass(statusClass).text(record.status)));

			var $actions = $('<td class="mksbr-row-actions">');
			$actions.append(
				$('<button type="button" class="button button-small mksbr-delete">')
					.attr('data-backup', record.id)
					.text('Delete')
			);
			$row.append($actions);
			$body.append($row);
		});
	}

	function pollStatus() {
		$.post(data.ajaxUrl, {
			action: 'mksbr_backup_status',
			nonce: data.nonce
		}).done(function (response) {
			if (!response || !response.success) {
				return;
			}
			var payload = response.data || {};
			var progress = payload.progress || {};

			if (progress.running || payload.locked) {
				setProgress(progress.percent || 0, progress.message || '', true);
				setRunning(true, progress.trigger === 'restore' ? mksbrI18n().replace('Backup', 'Restore') : mksbrI18n());
				schedulePoll();
			} else {
				setProgress(100, progress.message || '', false);
				setRunning(false);
				if (polling) {
					window.clearTimeout(polling);
					polling = null;
					renderHistory(payload.history);
					if (progress.step === 'done') {
						notify(progress.message || 'Backup completed successfully.', 'success');
					} else if (progress.step === 'failed') {
						notify(progress.message || 'Backup failed.', 'error');
					}
					window.setTimeout(function () { window.location.reload(); }, 1500);
				}
			}
		}).fail(function () {
			setRunning(false);
		});
	}

	function schedulePoll() {
		if (polling) {
			window.clearTimeout(polling);
		}
		polling = window.setTimeout(pollStatus, 2000);
	}

	$(function () {
		if (data.isRunning) {
			setRunning(true);
			setProgress(0, '', true);
			polling = window.setTimeout(pollStatus, 1500);
		}

		$('#mksbr-backup-now').on('click', function () {
			var $button = $(this);
			if ($button.prop('disabled')) {
				return;
			}
			setRunning(true);
			setProgress(2, 'Starting backup...', true);

			$.post(data.ajaxUrl, {
				action: 'mksbr_run_backup',
				nonce: data.nonce
			}).done(function (response) {
				if (response && response.success) {
					notify(response.data.message, 'success');
				} else {
					notify((response && response.data && response.data.message) || 'Backup failed.', 'error');
				}
			}).fail(function (xhr) {
				if (xhr.status === 0) {
					// Long backup: the connection dropped but the server may still be running. Keep polling.
					schedulePoll();
					return;
				}
				var message = 'Backup failed.';
				if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
					message = xhr.responseJSON.data.message;
				}
				notify(message, 'error');
			}).always(function () {
				setRunning(false);
				schedulePoll();
			});

			schedulePoll();
		});

		$('#mksbr-cancel-backup').on('click', function () {
			var $button = $(this);
			if (!window.confirm('Stop the running backup? Partial files are discarded and existing backups are kept.')) {
				return;
			}
			$button.prop('disabled', true).text('Cancelling...');
			$.post(data.ajaxUrl, {
				action: 'mksbr_cancel_backup',
				nonce: data.nonce
			}).fail(function () {
				$button.prop('disabled', false);
			});
		});

		$(document).on('click', '.mksbr-delete', function () {
			var $button = $(this);
			var backupId = $button.attr('data-backup');
			if (!window.confirm(data.i18n.confirmDelete)) {
				return;
			}
			$button.prop('disabled', true);
			$.post(data.ajaxUrl, {
				action: 'mksbr_delete_backup',
				nonce: data.nonce,
				backup_id: backupId
			}).done(function (response) {
				if (response && response.success) {
					$button.closest('tr').fadeOut(250, function () { $(this).remove(); });
					notify(response.data.message, 'success');
				} else {
					notify((response && response.data && response.data.message) || 'Could not delete the backup.', 'error');
					$button.prop('disabled', false);
				}
			}).fail(function () {
				notify('Could not delete the backup.', 'error');
				$button.prop('disabled', false);
			});
		});

		$(document).on('click', '.mksbr-restore', function () {
			if (restoreRunning) {
				return;
			}
			var $button = $(this);
			var backupId = $button.attr('data-backup');
			if (!window.confirm(data.i18n.confirmRestore)) {
				return;
			}
			restoreRunning = true;
			$button.prop('disabled', true).text('Restoring...');
			setProgress(2, 'Preparing restoration...', true);
			setRunning(true, 'Restoring in progress...');

			$.post(data.ajaxUrl, {
				action: 'mksbr_restore',
				nonce: data.nonce,
				backup_id: backupId,
				confirm: 1
			}).done(function (response) {
				if (response && response.success) {
					notify(response.data.message + ' The page will reload.', 'success');
					window.setTimeout(function () { window.location.reload(); }, 2500);
				} else {
					notify((response && response.data && response.data.message) || 'Restoration failed.', 'error');
					$button.prop('disabled', false).text('Restore');
					setRunning(false);
					setProgress(0, '', false);
					restoreRunning = false;
				}
			}).fail(function (xhr) {
				var message = 'Restoration failed.';
				if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
					message = xhr.responseJSON.data.message;
				}
				notify(message, 'error');
				$button.prop('disabled', false).text('Restore');
				setRunning(false);
				setProgress(0, '', false);
				restoreRunning = false;
			});

			schedulePoll();
		});

		$('#mksbr-gdrive-disconnect').on('click', function () {
			var $button = $(this);
			if (!window.confirm('Disconnect Google Drive? Stored backups in Drive are kept, but the plugin will stop syncing to it.')) {
				return;
			}
			$button.prop('disabled', true);
			$.post(data.ajaxUrl, {
				action: 'mksbr_gdrive_disconnect',
				nonce: data.nonce
			}).done(function (response) {
				notify((response && response.data && response.data.message) || 'Google Drive disconnected.', 'success');
				window.setTimeout(function () { window.location.reload(); }, 1200);
			}).fail(function () {
				notify('Could not disconnect Google Drive.', 'error');
				$button.prop('disabled', false);
			});
		});

		$('#mksbr-auto').on('change', function () {
			$('#mksbr-auto').closest('.mksbr-switch').find('.mksbr-switch-label').text(
				$(this).is(':checked') ? 'ON' : 'OFF'
			);
		});
	});
})(jQuery);
