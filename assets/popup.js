/* WP WhatsApp Property Alerts - "tell me when it appears" popup.
 * The half-map results page changes its filters by AJAX without changing the page address, so the
 * popup follows the theme's own search requests and always saves the filters visible right now. */
(function () {
	'use strict';
	var cfg = window.WPA_POPUP;
	var box = document.getElementById('wpa-popup');
	var pill = document.getElementById('wpa-pill');
	if (!cfg || !box || !pill) { return; }

	var form = box.querySelector('.wpa-form');
	var msg = box.querySelector('.wpa-msg');
	var saved = box.querySelector('.wpa-saved');

	var latest = window.location.search;   // current filters, as a query string
	var hash = cfg.hash;                     // identifies the current search for "seen"/"done" memory
	var real = false;                        // does the current search have a real filter?
	var timerOpen = null;
	var timerRefresh = null;

	function get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
	function set(k) { try { localStorage.setItem(k, String(Date.now())); } catch (e) {} }
	function seenKey() { return 'wpa_seen_' + hash; }
	function doneKey() { return 'wpa_done_' + hash; }

	// Fields start empty: no prefill from the account, and browser autofill is switched off.
	// Browsers often ignore autocomplete="off", so the fields stay read-only until the visitor clicks into them.
	form.querySelectorAll('input[type=text], input[type=email], input[type=tel]').forEach(function (el) {
		if (el.classList.contains('wpa-hp')) { return; }
		el.setAttribute('readonly', 'readonly');
		['focus', 'mousedown', 'click', 'touchstart', 'keydown'].forEach(function (evt) {
			el.addEventListener(evt, function () { el.removeAttribute('readonly'); });
		});
	});

	function open() {
		box.hidden = false;
		box.classList.add('wpa-open');
		pill.hidden = true;
	}
	function close() {
		box.hidden = true;
		box.classList.remove('wpa-open');
		pill.hidden = !real || !!get(doneKey());   // the visitor can always bring it back
		set(seenKey());
	}

	/** Show or hide everything according to the current search. */
	function render() {
		clearTimeout(timerOpen);
		if (!real || get(doneKey())) {
			pill.hidden = true;
			box.hidden = true;
			return;
		}
		form.querySelectorAll('input, button').forEach(function (el) { el.disabled = false; });
		msg.textContent = '';
		if (box.hidden) { pill.hidden = false; }
		if (!get(seenKey()) && box.hidden) {
			timerOpen = setTimeout(function () {
				if (box.hidden && real && !get(seenKey())) { open(); set(seenKey()); }
			}, Math.max(0, cfg.delay) * 1000);
		}
	}

	/** Ask the server what the current filters mean (also tells us if there is a real search at all). */
	function refresh() {
		var data = new FormData();
		data.append('action', 'wpa_summary');
		data.append('query', latest);
		fetch(cfg.ajax, { method: 'POST', body: data, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				if (!j || !j.success) { return; }
				real = !!j.data.real;
				hash = j.data.hash;
				if (saved) { saved.textContent = j.data.summary ? cfg.yourSearch + ' ' + j.data.summary : ''; saved.hidden = !j.data.summary; }
				render();
			})
			.catch(function () {});
	}

	function queue() {
		clearTimeout(timerRefresh);
		timerRefresh = setTimeout(refresh, 500);
	}

	// Theme search requests: Homey half-map, Houzez half-map.
	var THEME_SEARCH = /(^|&)action=(homey_half_map|homey_exp_half_map|houzez_half_map_listings)(&|$)/;
	if (window.jQuery) {
		window.jQuery(document).ajaxSend(function (e, xhr, settings) {
			var d = settings && settings.data;
			if (typeof d === 'string' && THEME_SEARCH.test(d)) {
				latest = d;
				queue();
			}
		});
	}
	// Houzez rewrites the address bar with history.pushState as filters change (no popstate event for that).
	['pushState', 'replaceState'].forEach(function (method) {
		var original = window.history[method];
		if (typeof original !== 'function') { return; }
		window.history[method] = function () {
			var result = original.apply(this, arguments);
			setTimeout(function () { latest = window.location.search; queue(); }, 0);
			return result;
		};
	});
	window.addEventListener('popstate', function () { latest = window.location.search; queue(); });

	pill.addEventListener('click', open);
	box.querySelector('.wpa-close').addEventListener('click', close);

	// Desktop exit intent: pointer leaves through the top of the window.
	document.addEventListener('mouseout', function (e) {
		if (!e.relatedTarget && e.clientY <= 0 && real && box.hidden && !get(seenKey()) && !get(doneKey())) { open(); set(seenKey()); }
	});

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		msg.className = 'wpa-msg';
		msg.textContent = '';
		var btn = form.querySelector('.wpa-submit');
		btn.disabled = true;

		var data = new FormData(form);
		data.append('action', 'wpa_subscribe');
		data.append('nonce', cfg.nonce);
		data.append('query', latest);   // the filters visible right now, not the ones from page load

		fetch(cfg.ajax, { method: 'POST', body: data, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				var text = j && j.data && j.data.message ? j.data.message : cfg.error;
				if (j && j.success) {
					msg.className = 'wpa-msg wpa-ok';
					msg.textContent = text;
					form.querySelectorAll('input, button').forEach(function (el) { el.disabled = true; });
					set(doneKey());
					pill.hidden = true;
					setTimeout(function () { box.hidden = true; }, 4000);
				} else {
					msg.className = 'wpa-msg wpa-err';
					msg.textContent = text;
					btn.disabled = false;
				}
			})
			.catch(function () {
				msg.className = 'wpa-msg wpa-err';
				msg.textContent = cfg.error;
				btn.disabled = false;
			});
	});

	refresh();
})();
