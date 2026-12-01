/* [whatsapp_alert_optin] shortcode: saves the logged-in user's number and consent over AJAX. */
(function () {
	'use strict';
	var cfg = window.WPA_OPTIN;
	if (!cfg) { return; }
	document.querySelectorAll('.wpa-optin').forEach(function (form) {
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var out = form.querySelector('.wpa-optin-msg');
			var data = new FormData(form);
			data.append('action', 'wpa_save_optin');
			data.append('nonce', cfg.nonce);
			fetch(cfg.ajax, { method: 'POST', body: data, credentials: 'same-origin' })
				.then(function (r) { return r.json(); })
				.then(function (j) { out.textContent = j && j.data && j.data.message ? j.data.message : ''; })
				.catch(function () { out.textContent = 'Error, please try again.'; });
		});
	});
})();
