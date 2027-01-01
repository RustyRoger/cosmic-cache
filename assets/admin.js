/**
 * Cosmic Cache admin tools (vanilla JS, no build step).
 */
(function () {
	'use strict';

	var strings = (window.cosmicCache && window.cosmicCache.strings) || {};

	function t(key, fallback) {
		return strings[key] || fallback || '';
	}

	function format(template, value) {
		return String(template).replace(/%[ds]/, String(value));
	}

	var formDirty = false;
	var settingsForm = document.querySelector('.cosmic-cache-wrap form');
	if (settingsForm) {
		settingsForm.addEventListener('input', function () {
			formDirty = true;
		});
		settingsForm.addEventListener('change', function () {
			formDirty = true;
		});
	}

	/**
	 * Render a result state in the live region using DOM APIs only: server
	 * messages are never interpolated as HTML (UI-M1, UI-M10, F-15).
	 */
	function showResult(target, state, message) {
		var el = document.querySelector(target);
		if (!el) {
			return;
		}
		// Reuse WordPress admin notice classes so colors and contrast follow
		// the active admin color scheme and forced-colors mode (UI-M7).
		var noticeClass = {
			ok: ' notice notice-success inline',
			err: ' notice notice-error inline',
			loading: ' notice notice-info inline'
		};
		el.className = 'cosmic-tool-result' + (noticeClass[state] || '');
		el.setAttribute('aria-busy', state === 'loading' ? 'true' : 'false');
		while (el.firstChild) {
			el.removeChild(el.firstChild);
		}
		if (state === 'loading') {
			var spinner = document.createElement('span');
			spinner.className = 'spinner is-active';
			spinner.setAttribute('aria-hidden', 'true');
			el.appendChild(spinner);
		} else {
			var icon = document.createElement('span');
			icon.className = 'dashicons ' + (state === 'ok' ? 'dashicons-yes-alt' : 'dashicons-warning');
			icon.setAttribute('aria-hidden', 'true');
			el.appendChild(icon);
		}
		var text = document.createElement('span');
		text.textContent = String(message || '');
		el.appendChild(text);
	}

	function setBusy(button, busy) {
		if (!button) {
			return;
		}
		button.disabled = !!busy;
		if (busy) {
			button.setAttribute('aria-busy', 'true');
		} else {
			button.removeAttribute('aria-busy');
		}
	}

	function fail(message) {
		var error = new Error(message);
		error.cosmicMessage = true;
		return error;
	}

	function errorMessage(error) {
		if (error && error.cosmicMessage && error.message) {
			return error.message;
		}
		return t('networkError', 'Network error. Check your connection and try again.');
	}

	function jsonMessage(json) {
		if (json && json.data && typeof json.data.message === 'string' && json.data.message) {
			return json.data.message;
		}
		return '';
	}

	function renderReview(data) {
		var box = document.querySelector('.cosmic-critical-review');
		if (!box) {
			return;
		}
		// The server renders the complete review block (draft preview,
		// warnings, over-cap state, Apply/Discard and Revert) so the reloaded
		// page and the AJAX update always show the same markup.
		if (typeof data.review_html === 'string') {
			box.innerHTML = data.review_html;
		}
	}

	function post(action, extra) {
		var data = new URLSearchParams();
		data.set('action', 'cosmic_' + action);
		data.set('nonce', window.cosmicCache.nonce);
		Object.keys(extra || {}).forEach(function (k) {
			data.set(k, extra[k]);
		});
		return fetch(window.cosmicCache.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: data.toString()
		}).then(function (res) {
			return res.text().then(function (body) {
				var json = null;
				var parsed = true;
				if (body) {
					try {
						json = JSON.parse(body);
					} catch (e) {
						parsed = false;
					}
				}
				if (!res.ok) {
					if (parsed && jsonMessage(json)) {
						throw fail(jsonMessage(json));
					}
					throw fail(format(t('httpError', 'Request failed (HTTP %d).'), res.status));
				}
				if (!parsed || !json || typeof json !== 'object') {
					throw fail(t('invalidResponse', 'Unexpected server response. Reload the page and try again.'));
				}
				return json;
			});
		});
	}

	document.addEventListener('click', function (event) {
		var button = event.target && event.target.closest ? event.target.closest('[data-cosmic-action]') : null;
		if (!button) {
			return;
		}
		event.preventDefault();
		if (button.disabled) {
			return;
		}

		var action = button.getAttribute('data-cosmic-action');
		var extra;

		if (action === 'purge_all' && !window.confirm(t('confirmPurgeAll', 'Purge the entire cache? Visitors will hit a cold cache.'))) {
			return;
		}

		if (action === 'purge_urls') {
			var textarea = document.querySelector('[name="cosmic_purge_urls"]');
			extra = { urls: textarea ? textarea.value : '' };
		}

		// Critical CSS review flow: generate renders metrics inline, apply
		// needs explicit confirmation past the size cap, state-changing
		// actions reload so the settings form is never stale.
		if (action === 'critical_generate') {
			setBusy(button, true);
			showResult('.cosmic-tool-result', 'loading', t('generating', 'Generating — this may take several seconds…'));
			post(action).then(function (json) {
				if (json && json.success) {
					showResult('.cosmic-tool-result', 'ok', jsonMessage(json));
					renderReview(json.data || {});
				} else {
					showResult('.cosmic-tool-result', 'err', jsonMessage(json) || t('requestFailed', 'Request failed.'));
				}
			}).catch(function (error) {
				showResult('.cosmic-tool-result', 'err', errorMessage(error));
			}).then(function () {
				setBusy(button, false);
			});
			return;
		}

		if (action === 'critical_apply' || action === 'critical_discard' || action === 'critical_revert') {
			if (formDirty && !window.confirm(t('confirmDirty', 'You have unsaved changes in this form. Continue and reload? Unsaved changes will be lost.'))) {
				return;
			}
			if (action === 'critical_discard' && !window.confirm(t('confirmDiscard', 'Discard the generated critical CSS draft? This cannot be undone.'))) {
				return;
			}
			if (action === 'critical_revert' && !window.confirm(t('confirmRevert', 'Revert to the previous critical CSS snippet? The current snippet will be replaced.'))) {
				return;
			}
			if (action === 'critical_apply' && button.getAttribute('data-over-cap') === '1') {
				if (!window.confirm(t('confirmOverCap', 'Draft exceeds the inline size cap. Apply it anyway?'))) {
					return;
				}
				extra = { force: '1' };
			}
			setBusy(button, true);
			showResult('.cosmic-tool-result', 'loading', t('working', 'Working…'));
			post(action, extra)
				.then(function (json) {
					if (json && json.success) {
						showResult('.cosmic-tool-result', 'ok', jsonMessage(json));
						setTimeout(function () {
							window.location.reload();
						}, 900);
					} else {
						showResult('.cosmic-tool-result', 'err', jsonMessage(json) || t('requestFailed', 'Request failed.'));
						setBusy(button, false);
					}
				})
				.catch(function (error) {
					showResult('.cosmic-tool-result', 'err', errorMessage(error));
					setBusy(button, false);
				});
			return;
		}

		setBusy(button, true);
		showResult('.cosmic-tool-result', 'loading', t('working', 'Working…'));
		post(action, extra)
			.then(function (json) {
				if (json && json.success) {
					showResult('.cosmic-tool-result', 'ok', jsonMessage(json));
				} else {
					showResult('.cosmic-tool-result', 'err', jsonMessage(json) || t('requestFailed', 'Request failed.'));
				}
			})
			.catch(function (error) {
				showResult('.cosmic-tool-result', 'err', errorMessage(error));
			})
			.then(function () {
				setBusy(button, false);
			});
	});
})();
