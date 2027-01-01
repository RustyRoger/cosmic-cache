/**
 * Cosmic Cache admin tools (vanilla JS, no build step).
 */
(function () {
	'use strict';

	var strings = (window.cosmicCache && window.cosmicCache.strings) || {};

	function t(key, fallback) {
		return strings[key] || fallback || '';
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

	function showResult(target, ok, message) {
		var el = document.querySelector(target);
		if (!el) {
			return;
		}
		el.className = 'cosmic-tool-result ' + (ok ? 'ok' : 'err');
		el.innerHTML = '<span class="spinner is-active"></span>' + message;
		setTimeout(function () {
			el.innerHTML = message;
		}, 400);
	}

	function esc(s) {
		return String(s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c];
		});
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
			return res.json();
		});
	}

	document.addEventListener('click', function (event) {
		var button = event.target.closest('[data-cosmic-action]');
		if (!button) {
			return;
		}
		event.preventDefault();

		var action = button.getAttribute('data-cosmic-action');
		var data = new URLSearchParams();
		data.set('action', 'cosmic_' + action);
		data.set('nonce', window.cosmicCache.nonce);

		if (action === 'purge_urls') {
			var textarea = document.querySelector('[name="cosmic_purge_urls"]');
			data.set('urls', textarea ? textarea.value : '');
		}

		// Critical CSS review flow: generate renders metrics inline, apply
		// needs explicit confirmation past the size cap, state-changing
		// actions reload so the settings form is never stale.
		if (action === 'critical_generate') {
			button.disabled = true;
			showResult('.cosmic-tool-result', true, t('generating', 'Generating — this may take several seconds…'));
			post(action).then(function (json) {
				button.disabled = false;
				if (json && json.success) {
					showResult('.cosmic-tool-result', true, json.data.message);
					renderReview(json.data);
				} else {
					showResult('.cosmic-tool-result', false, (json && json.data && json.data.message) || t('requestFailed', 'Request failed.'));
				}
			}).catch(function () {
				button.disabled = false;
				showResult('.cosmic-tool-result', false, t('networkError', 'Network error.'));
			});
			return;
		}

		if (action === 'critical_apply' || action === 'critical_discard' || action === 'critical_revert') {
			var extra;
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
			post(action, extra)
				.then(function (json) {
					if (json && json.success) {
						showResult('.cosmic-tool-result', true, json.data.message);
						setTimeout(function () {
							window.location.reload();
						}, 900);
					} else {
						showResult('.cosmic-tool-result', false, (json && json.data && json.data.message) || t('requestFailed', 'Request failed.'));
					}
				})
				.catch(function () {
					showResult('.cosmic-tool-result', false, t('networkError', 'Network error.'));
				});
			return;
		}

		fetch(window.cosmicCache.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: data.toString()
		})
			.then(function (res) {
				return res.json();
			})
			.then(function (json) {
				if (json && json.success) {
					showResult('.cosmic-tool-result', true, json.data.message);
				} else {
					showResult('.cosmic-tool-result', false, (json && json.data && json.data.message) || t('requestFailed', 'Request failed.'));
				}
			})
			.catch(function () {
				showResult('.cosmic-tool-result', false, t('networkError', 'Network error.'));
			});
	});
})();
