/**
 * RL Cache Performance admin screen behaviour.
 *
 * Progressive enhancement only: every control works without this file.
 */
(function () {
	'use strict';

	var tabControllers = [];
	var tabHashBound = false;

	function i18n(key, fallback) {
		var strings = window.rlcpAdminI18n || {};

		return strings[key] || fallback;
	}

	function ready(fn) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', fn);
		} else {
			fn();
		}
	}

	ready(function () {
		var root = document.querySelector('.rlcp-admin');

		if (!root) {
			return;
		}

		enhanceTriggers(root);
		enhanceSecret(root);
		enhanceConfirm(root);
		enhanceBusyForms(root);
		enhanceLiveActions(root);
		enhanceTabs(root, true);
	});

	/* -------------------------------------------------------------- confirm */

	function enhanceConfirm(root) {
		document.addEventListener('submit', function (event) {
			var form = event.target && event.target.closest ? event.target.closest('form[data-rlcp-confirm]') : null;

			if (!form || !form.closest('.rlcp-admin')) {
				return;
			}

			var message = form.getAttribute('data-rlcp-confirm');

			if (message && !window.confirm(message)) {
				event.preventDefault();
				event.stopImmediatePropagation();
			}
		});
	}

	/* ------------------------------------------------------------- triggers */

	function enhanceTriggers(root) {
		var inputs = root.querySelectorAll('input[name="rlcp_settings[rlcp_purge_events][]"]');
		var count = root.querySelector('[data-rlcp-trigger-count]');

		if (!inputs.length) {
			return;
		}

		function refreshCount() {
			if (!count) {
				return;
			}

			var checked = 0;

			for (var i = 0; i < inputs.length; i++) {
				if (inputs[i].checked) {
					checked++;
				}
			}

			count.textContent = i18n('selectedCount', '%1$d of %2$d selected').replace('%1$d', checked).replace('%2$d', inputs.length);
		}

		root.addEventListener('click', function (event) {
			var button = event.target.closest('[data-rlcp-select]');

			if (!button) {
				return;
			}

			event.preventDefault();

			var mode = button.getAttribute('data-rlcp-select');

			for (var i = 0; i < inputs.length; i++) {
				inputs[i].checked = mode === 'all';
			}

			refreshCount();
		});

		root.addEventListener('change', function (event) {
			if (event.target.matches('input[name="rlcp_settings[rlcp_purge_events][]"]')) {
				refreshCount();
			}
		});

		refreshCount();
	}

	/* --------------------------------------------------------------- secret */

	function enhanceSecret(root) {
		var toggle = root.querySelector('[data-rlcp-secret-toggle]');
		var input = root.querySelector('#rlcp_cpanel_password');

		if (!toggle || !input) {
			return;
		}

		toggle.addEventListener('click', function (event) {
			event.preventDefault();

			var show = input.getAttribute('type') === 'password';

			input.setAttribute('type', show ? 'text' : 'password');
			toggle.setAttribute('aria-pressed', show ? 'true' : 'false');
			toggle.setAttribute('aria-label', show ? i18n('hideSecret', 'Hide secret') : i18n('showSecret', 'Show secret'));
			toggle.textContent = show ? i18n('hide', 'Hide') : i18n('show', 'Show');
			input.focus();
		});
	}

	/* ----------------------------------------------------------- busy state */

	function setButtonLabel(button, text) {
		var label = button.querySelector('[data-rlcp-label]');

		if (label) {
			label.textContent = text;

			return;
		}

		if ('BUTTON' === button.tagName) {
			button.textContent = text;
		} else {
			button.value = text;
		}
	}

	function resetBusyForm(form) {
		if (!form) {
			return;
		}

		form.classList.remove('is-busy');
		form.removeAttribute('data-rlcp-live-busy');

		var buttons = form.querySelectorAll('[data-rlcp-original]');

		for (var i = 0; i < buttons.length; i++) {
			var button = buttons[i];

			setButtonLabel(button, button.getAttribute('data-rlcp-original'));
			button.removeAttribute('data-rlcp-original');
			button.disabled = false;
		}

		var submits = form.querySelectorAll('button[type="submit"], input[type="submit"]');

		for (var j = 0; j < submits.length; j++) {
			submits[j].disabled = false;
		}
	}

	function enhanceBusyForms(root) {
		document.addEventListener('submit', function (event) {
			var form = event.target && event.target.closest ? event.target.closest('form[data-rlcp-busy]') : null;

			if (!form || !form.closest('.rlcp-admin')) {
				return;
			}

			var button = event.submitter && event.submitter.form === form
				? event.submitter
				: form.querySelector('button[type="submit"], input[type="submit"]');

			if (!button) {
				return;
			}

			var busyLabel = form.getAttribute('data-rlcp-busy') || i18n('working', 'Working…');
			var label = button.querySelector('[data-rlcp-label]');

			form.classList.add('is-busy');

			button.setAttribute('data-rlcp-original', label ? label.textContent : ('BUTTON' === button.tagName ? button.textContent : button.value));
			setButtonLabel(button, busyLabel);
			button.disabled = true;
		});

		// Never keep a stale busy state when the page is restored from cache.
		window.addEventListener('pageshow', function () {
			var buttons = document.querySelectorAll('.rlcp-admin [data-rlcp-original]');

			for (var j = 0; j < buttons.length; j++) {
				var pageButton = buttons[j];

				setButtonLabel(pageButton, pageButton.getAttribute('data-rlcp-original'));
				pageButton.removeAttribute('data-rlcp-original');
				pageButton.disabled = false;
			}

			var busyForms = document.querySelectorAll('.rlcp-admin .is-busy');

			for (var k = 0; k < busyForms.length; k++) {
				busyForms[k].classList.remove('is-busy');
			}
		});
	}

	/* ---------------------------------------------------------- live actions */

	function liveStrings() {
		return (window.rlcpAdminI18n && window.rlcpAdminI18n.live) || {};
	}

	function liveConfig(action) {
		var live = liveStrings();
		var fallback = [i18n('working', 'Working…')];

		if ('rlcp_recommended_scan' === action) {
			return {
				title: live.scanTitle || 'Local scan',
				messages: live.scanMessages && live.scanMessages.length ? live.scanMessages : fallback
			};
		}

		if ('rlcp_recommended_apply' === action) {
			return {
				title: live.applyTitle || 'Applying profile',
				messages: live.applyMessages && live.applyMessages.length ? live.applyMessages : fallback
			};
		}

		if ('rlcp_recommended_restore' === action) {
			return {
				title: live.restoreTitle || 'Restoring snapshot',
				messages: live.restoreMessages && live.restoreMessages.length ? live.restoreMessages : fallback
			};
		}

		if ('rlcp_ai_send' === action) {
			return {
				title: live.aiTitle || 'AI assistant',
				messages: live.aiSendMessages && live.aiSendMessages.length ? live.aiSendMessages : fallback
			};
		}

		if ('rlcp_ai_optimise' === action) {
			return {
				title: live.aiOptimiseTitle || 'Let AI optimise',
				messages: live.aiOptimiseMessages && live.aiOptimiseMessages.length ? live.aiOptimiseMessages : fallback
			};
		}

		if ('rlcp_recommended_rescan_page' === action) {
			return {
				title: live.rescanTitle || 'Page re-test',
				messages: live.rescanMessages && live.rescanMessages.length ? live.rescanMessages : fallback
			};
		}

		if ('rlcp_ai_prepare' === action) {
			return {
				title: live.aiTitle || 'AI assistant',
				messages: [live.aiPrepareMessage || 'Preparing request preview…']
			};
		}

		if ('rlcp_recommended_save_exclusions' === action) {
			return {
				title: live.exclusionsTitle || 'Exclusions',
				messages: [live.savingExclusions || 'Saving exclusions…']
			};
		}

		if ('rlcp_recommended_save_metrics' === action) {
			return {
				title: live.pagespeedTitle || 'PageSpeed verification',
				messages: [live.savingMetrics || 'Saving metrics…']
			};
		}

		if ('rlcp_recommended_save_pagespeed_key' === action) {
			return {
				title: live.pagespeedKeyTitle || 'PageSpeed API key',
				messages: [live.savingPagespeedKey || 'Saving PageSpeed API key…']
			};
		}

		if ('rlcp_recommended_run_pagespeed' === action) {
			return {
				title: live.pagespeedRunTitle || 'Running PageSpeed test',
				messages: live.pagespeedRunMessages && live.pagespeedRunMessages.length ? live.pagespeedRunMessages : fallback
			};
		}

		return {
			title: live.aiTitle || 'Updating',
			messages: [live.updating || 'Updating…']
		};
	}

	function showLiveProgress(config) {
		var live = liveStrings();
		var title = config.title || i18n('working', 'Working…');
		var messages = config.messages || [i18n('working', 'Working…')];
		var messageIndex = 0;
		var value = 0;
		var done = false;

		var progress = document.createElement('div');
		progress.className = 'rlcp-live-progress';
		progress.setAttribute('role', 'status');
		progress.setAttribute('aria-live', 'polite');

		var head = document.createElement('div');
		head.className = 'rlcp-live-progress__head';

		var spinner = document.createElement('span');
		spinner.className = 'rlcp-live-progress__spinner';
		spinner.setAttribute('aria-hidden', 'true');

		var heading = document.createElement('strong');
		heading.className = 'rlcp-live-progress__title';
		heading.textContent = title;

		var percent = document.createElement('span');
		percent.className = 'rlcp-live-progress__percent';
		percent.textContent = '0%';

		head.appendChild(spinner);
		head.appendChild(heading);
		head.appendChild(percent);

		var message = document.createElement('p');
		message.className = 'rlcp-live-progress__message';
		message.textContent = messages[0];

		var track = document.createElement('div');
		track.className = 'rlcp-live-progress__track';
		track.setAttribute('role', 'progressbar');
		track.setAttribute('aria-valuemin', '0');
		track.setAttribute('aria-valuemax', '100');
		track.setAttribute('aria-valuenow', '0');
		track.setAttribute('aria-label', live.progressLabel || title);

		var bar = document.createElement('div');
		bar.className = 'rlcp-live-progress__bar';
		bar.style.width = '0%';
		track.appendChild(bar);

		progress.appendChild(head);
		progress.appendChild(message);
		progress.appendChild(track);
		document.body.appendChild(progress);

		function paint() {
			bar.style.width = value + '%';
			track.setAttribute('aria-valuenow', String(Math.round(value)));
			track.setAttribute('aria-valuetext', Math.round(value) + '%');
			percent.textContent = Math.round(value) + '%';
		}

		paint();

		var timer = window.setInterval(function () {
			if (done) {
				return;
			}

			if (value < 90) {
				var step = value < 45 ? 12 : (value < 75 ? 7 : 3);
				value = Math.min(90, value + step);
				paint();
			}

			if (messages.length > 1 && value > (messageIndex + 1) * 25 && messageIndex < messages.length - 1) {
				messageIndex++;
				message.textContent = messages[messageIndex];
			}
		}, 550);

		return {
			finish: function (ok, errorMessage) {
				if (done) {
					return;
				}

				done = true;
				window.clearInterval(timer);
				progress.classList.add('is-finished');

				if (ok) {
					value = 100;
					paint();
					message.textContent = live.done || 'Done';
					progress.classList.add('is-success');
				} else {
					value = 100;
					paint();
					heading.textContent = live.errorTitle || 'Action failed';
					message.textContent = errorMessage || live.networkError || 'The action could not be completed. Please try again.';
					progress.classList.add('is-error');
				}

				window.setTimeout(function () {
					if (progress.parentNode) {
						progress.parentNode.removeChild(progress);
					}
				}, ok ? 800 : 3500);
			}
		};
	}

	function replaceRecommendedHtml(html, action, success) {
		var temp = document.createElement('div');
		temp.innerHTML = html;

		var fresh = temp.querySelector('.rlcp-recommended');
		var current = document.querySelector('.rlcp-recommended');

		if (!fresh || !current) {
			window.location.reload();
			return;
		}

		var scrollX = window.scrollX;
		var scrollY = window.scrollY;

		current.replaceWith(fresh);
		window.scrollTo(scrollX, scrollY);
		enhanceTabs(fresh, false);
		clearStaleTabHash();

		if (success && 'rlcp_recommended_scan' === action) {
			focusScanResults(fresh);
		}
	}

	function focusScanResults(root) {
		var preview = root.querySelector('#rlcp-recommended-preview');

		if (!preview) {
			return;
		}

		revealTabTarget(preview);

		var heading = preview.querySelector('.rlcp-card__title');

		if (heading) {
			heading.setAttribute('tabindex', '-1');

			try {
				heading.focus({ preventScroll: true });
			} catch (err) {
				heading.focus();
			}
		}

		window.requestAnimationFrame(function () {
			preview.scrollIntoView({ behavior: 'smooth', block: 'start' });
		});
	}

	function enhanceLiveActions(root) {
		if (!window.fetch || !window.FormData || !window.Promise) {
			return;
		}

		document.addEventListener('submit', function (event) {
			var form = event.target && event.target.closest ? event.target.closest('.rlcp-recommended form') : null;

			if (!form || event.defaultPrevented) {
				return;
			}

			var actionInput = form.querySelector('input[name="action"]');
			var action = actionInput ? actionInput.value : '';
			var formAction = form.getAttribute('action') || '';

			if (!action || 0 !== action.indexOf('rlcp_') || formAction.indexOf('admin-post.php') === -1) {
				return;
			}

			event.preventDefault();

			if ('1' === form.getAttribute('data-rlcp-live-busy')) {
				return;
			}

			form.setAttribute('data-rlcp-live-busy', '1');

			var config = liveConfig(action);
			var progress = showLiveProgress(config);
			var button = event.submitter && event.submitter.form === form
				? event.submitter
				: form.querySelector('button[type="submit"], input[type="submit"]');

			if (button) {
				button.disabled = true;
			}

			var data = new FormData(form);

			fetch(formAction, {
				method: 'POST',
				body: data,
				credentials: 'same-origin',
				headers: {
					'X-RLCP-Live': '1',
					'Accept': 'application/json'
				}
			}).then(function (response) {
				return response.json().catch(function () {
					return null;
				}).then(function (json) {
					return { response: response, json: json };
				});
			}).then(function (result) {
				var json = result.json;

				if (!result.response.ok) {
					var errorMessage = json && json.data && json.data.message ? json.data.message : (liveStrings().networkError || 'The action could not be completed. Please try again.');
					throw new Error(errorMessage);
				}

				if (!json || !json.data || typeof json.data.html !== 'string') {
					throw new Error(liveStrings().networkError || 'Network error while processing the request. Please try again.');
				}

				progress.finish(json.data.success !== false, json.data.success === false ? (liveStrings().partialError || 'The action finished with errors. Check the notice above.') : '');
				replaceRecommendedHtml(json.data.html, action, json.data.success !== false);
			}).catch(function (error) {
				progress.finish(false, error && error.message ? error.message : '');
				resetBusyForm(form);
			});
		});
	}

	/* ------------------------------------------------------------------- tabs */

	function directChildren(parent, selector) {
		var out = [];
		var children = parent.children;

		for (var i = 0; i < children.length; i++) {
			if (children[i].matches(selector)) {
				out.push(children[i]);
			}
		}

		return out;
	}

	function collectPanels(container, panelsWrap) {
		var found = panelsWrap.querySelectorAll('[data-rlcp-tab-panel]');
		var out = [];

		for (var i = 0; i < found.length; i++) {
			var owner = found[i].closest ? found[i].closest('[data-rlcp-tabs]') : null;

			if (owner === container) {
				out.push(found[i]);
			}
		}

		return out;
	}

	function enhanceTabs(root, applyHash) {
		var containers = root.querySelectorAll('[data-rlcp-tabs]');

		tabControllers = tabControllers.filter(function (controller) {
			return controller.panels.length && controller.panels[0].isConnected;
		});

		for (var c = 0; c < containers.length; c++) {
			if (!containers[c].classList.contains('is-enhanced')) {
				setup(containers[c]);
			}
		}

		if (!tabHashBound) {
			window.addEventListener('hashchange', activateTabFromHash);
			tabHashBound = true;
		}

		if (applyHash) {
			activateTabFromHash();
		}

		root.addEventListener('click', function (event) {
			var link = event.target.closest('a[href*="#"]');

			if (!link) {
				return;
			}

			var href = link.getAttribute('href') || '';
			var hash = href.indexOf('#') !== -1 ? href.slice(href.indexOf('#') + 1) : '';

			if (!hash) {
				return;
			}

			var target = resolveHashTarget(hash);

			if (target && target.closest('[data-rlcp-tabs]')) {
				event.preventDefault();
				clearStaleTabHash();
				revealTabTarget(target);
				target.scrollIntoView({ behavior: 'smooth', block: 'start' });
			}
		});

		function setup(container) {
			var list = directChildren(container, '[data-rlcp-tablist]')[0];
			var panelsWrap = directChildren(container, '[data-rlcp-tab-panels]')[0];

			if (!list || !panelsWrap) {
				return;
			}

			var tabs = directChildren(list, '[data-rlcp-tab]');
			var panels = collectPanels(container, panelsWrap);

			if (!tabs.length || !panels.length) {
				return;
			}

			container.classList.add('is-enhanced');

			var memoryKey = container.getAttribute('data-rlcp-tab-memory') || '';

			function hasPanel(key) {
				for (var p = 0; p < panels.length; p++) {
					if (panels[p].getAttribute('data-rlcp-tab-panel') === key) {
						return true;
					}
				}

				return false;
			}

			function remember(key) {
				if (!memoryKey) {
					return;
				}

				try {
					window.localStorage.setItem(memoryKey, key);
				} catch (err) {
					// Storage may be disabled; tabs still work.
				}
			}

			function activate(key, focusTab) {
				var found = false;

				for (var t = 0; t < tabs.length; t++) {
					var on = tabs[t].getAttribute('data-rlcp-tab') === key;

					tabs[t].setAttribute('aria-selected', on ? 'true' : 'false');
					tabs[t].tabIndex = on ? 0 : -1;
					tabs[t].classList.toggle('is-active', on);

					if (on) {
						found = true;

						if (focusTab) {
							tabs[t].focus();
						}
					}
				}

				if (!found) {
					return;
				}

				remember(key);

				for (var p = 0; p < panels.length; p++) {
					panels[p].hidden = panels[p].getAttribute('data-rlcp-tab-panel') !== key;
				}
			}

			for (var i = 0; i < tabs.length; i++) {
				(function (tab, index) {
					tab.addEventListener('click', function () {
						var key = tab.getAttribute('data-rlcp-tab');

						activate(key, false);
						clearStaleTabHash();
					});

					tab.addEventListener('keydown', function (event) {
						var next = null;

						if ('ArrowRight' === event.key || 'ArrowDown' === event.key) {
							next = tabs[(index + 1) % tabs.length];
						} else if ('ArrowLeft' === event.key || 'ArrowUp' === event.key) {
							next = tabs[(index - 1 + tabs.length) % tabs.length];
						} else if ('Home' === event.key) {
							next = tabs[0];
						} else if ('End' === event.key) {
							next = tabs[tabs.length - 1];
						}

						if (next) {
							event.preventDefault();

							var nextKey = next.getAttribute('data-rlcp-tab');

							activate(nextKey, true);
							clearStaleTabHash();
						}
					});
				}(tabs[i], i));
			}

			var initial = tabs[0].getAttribute('data-rlcp-tab');

			if (memoryKey) {
				try {
					var stored = window.localStorage.getItem(memoryKey);

					if (stored && hasPanel(stored)) {
						initial = stored;
					} else if (('settings' === stored || 'api' === stored) && hasPanel('connection')) {
						initial = 'connection';
					}
				} catch (err2) {
					// ignore
				}
			}

			activate(initial, false);
			tabControllers.push({ panels: panels, activate: activate });
		}
	}

	var TAB_HASH_ALIASES = {
		'rlcp-tab-settings': 'rlcp-tab-connection',
		'rlcp-tab-api': 'rlcp-tab-connection',
		'rlcp-tab-settings-api': 'rlcp-tab-connection',
		'rlcp-settings-page_cache': 'rlcp-tab-page_cache',
		'rlcp-settings-preload': 'rlcp-tab-preload',
		'rlcp-settings-lcp_lazy': 'rlcp-tab-lcp_lazy'
	};

	function resolveHashTarget(hash) {
		var id = TAB_HASH_ALIASES[hash] || hash;

		return document.getElementById(id);
	}

	function clearStaleTabHash() {
		if (!window.history || !window.history.replaceState) {
			return;
		}

		var hash = window.location.hash.slice(1);

		if (!hash) {
			return;
		}

		var target = resolveHashTarget(hash);

		if (target && target.closest('[data-rlcp-tabs]')) {
			window.history.replaceState(null, '', window.location.pathname + window.location.search);
		}
	}

	function revealTabTarget(target) {
		var node = target;

		while (node && node !== document.body) {
			if (node.nodeType === 1 && node.hasAttribute('data-rlcp-tab-panel')) {
				for (var i = 0; i < tabControllers.length; i++) {
					var panels = tabControllers[i].panels;

					for (var j = 0; j < panels.length; j++) {
						if (panels[j] === node) {
							tabControllers[i].activate(node.getAttribute('data-rlcp-tab-panel'), false);
							break;
						}
					}
				}
			}

			node = node.parentElement;
		}
	}

	function activateTabFromHash() {
		var hash = window.location.hash.slice(1);

		if (!hash) {
			return false;
		}

		var target = resolveHashTarget(hash);

		if (!target) {
			return false;
		}

		if (TAB_HASH_ALIASES[hash] && window.history && window.history.replaceState) {
			window.history.replaceState(null, '', window.location.pathname + window.location.search + '#' + TAB_HASH_ALIASES[hash]);
		}

		revealTabTarget(target);

		return true;
	}

})();
