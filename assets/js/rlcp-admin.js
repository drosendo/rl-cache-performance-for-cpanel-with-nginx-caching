/**
 * RL Cache Performance admin screen behaviour.
 *
 * Progressive enhancement only: every control works without this file.
 */
(function () {
	'use strict';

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
		enhanceBusyForms(root);
		enhanceTabs(root);
	});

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

	function enhanceBusyForms(root) {
		var forms = root.querySelectorAll('[data-rlcp-busy]');

		for (var i = 0; i < forms.length; i++) {
			forms[i].addEventListener('submit', function (event) {
				var button = event.submitter && event.submitter.form === this
					? event.submitter
					: this.querySelector('button[type="submit"], input[type="submit"]');

				if (!button) {
					return;
				}

				var busyLabel = this.getAttribute('data-rlcp-busy') || i18n('working', 'Working…');
				var label = button.querySelector('[data-rlcp-label]');

				this.classList.add('is-busy');

				button.setAttribute('data-rlcp-original', label ? label.textContent : ('BUTTON' === button.tagName ? button.textContent : button.value));
				setButtonLabel(button, busyLabel);
				button.disabled = true;
			});
		}

		// Never keep a stale busy state when the page is restored from cache.
		window.addEventListener('pageshow', function () {
			var buttons = root.querySelectorAll('[data-rlcp-original]');

			for (var j = 0; j < buttons.length; j++) {
				var button = buttons[j];

				setButtonLabel(button, button.getAttribute('data-rlcp-original'));
				button.removeAttribute('data-rlcp-original');
				button.disabled = false;
			}

			var busyForms = root.querySelectorAll('.is-busy');

			for (var k = 0; k < busyForms.length; k++) {
				busyForms[k].classList.remove('is-busy');
			}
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

	function enhanceTabs(root) {
		var containers = root.querySelectorAll('[data-rlcp-tabs]');
		var controllers = [];

		for (var c = 0; c < containers.length; c++) {
			setup(containers[c]);
		}

		function setup(container) {
			var list = directChildren(container, '[data-rlcp-tablist]')[0];
			var panelsWrap = directChildren(container, '[data-rlcp-tab-panels]')[0];

			if (!list || !panelsWrap) {
				return;
			}

			var tabs = directChildren(list, '[data-rlcp-tab]');
			var panels = directChildren(panelsWrap, '[data-rlcp-tab-panel]');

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

				for (var p = 0; p < panels.length; p++) {
					panels[p].hidden = panels[p].getAttribute('data-rlcp-tab-panel') !== key;
				}
			}

			for (var i = 0; i < tabs.length; i++) {
				(function (tab, index) {
					tab.addEventListener('click', function () {
						var key = tab.getAttribute('data-rlcp-tab');

						activate(key, false);
						remember(key);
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
							remember(nextKey);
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
					}
				} catch (err2) {
					// ignore
				}
			}

			activate(initial, false);
			controllers.push({ panels: panels, activate: activate });
		}

		function reveal(target) {
			var node = target;

			while (node && node !== document.body) {
				if (node.nodeType === 1 && node.hasAttribute('data-rlcp-tab-panel')) {
					for (var i = 0; i < controllers.length; i++) {
						var panels = controllers[i].panels;

						for (var j = 0; j < panels.length; j++) {
							if (panels[j] === node) {
								controllers[i].activate(node.getAttribute('data-rlcp-tab-panel'), false);
								break;
							}
						}
					}
				}

				node = node.parentElement;
			}
		}

		function activateFromHash() {
			var hash = window.location.hash.slice(1);

			if (!hash) {
				return false;
			}

			var target = document.getElementById(hash);

			if (!target) {
				return false;
			}

			reveal(target);

			return true;
		}

		activateFromHash();
		window.addEventListener('hashchange', activateFromHash);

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

			var target = document.getElementById(hash);

			if (target && target.closest('[data-rlcp-tabs]')) {
				reveal(target);
			}
		});
	}

})();
