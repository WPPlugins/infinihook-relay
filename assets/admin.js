/* InfiniHook Relay admin */
(function () {
	'use strict';
	var cfg = window.InfiniHookRelayAdmin || {};
	var i18n = cfg.i18n || {};

	function post(action, data) {
		var body = new FormData();
		body.append('action', action);
		body.append('nonce', cfg.nonce);
		Object.keys(data || {}).forEach(function (key) {
			var value = data[key];
			if (Array.isArray(value)) {
				value.forEach(function (v) { body.append(key + '[]', v); });
			} else {
				body.append(key, value);
			}
		});
		return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); });
	}

	function errorMessage(res) {
		return (res && res.data && res.data.message) || i18n.error || 'Error';
	}

	// form.name / form.id can shadow built-in form properties; always read
	// controls through form.elements.
	function field(form, name) {
		return form.elements.namedItem(name);
	}

	document.querySelectorAll('.sr-form').forEach(function (form) {
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var msg = form.querySelector('.sr-form-msg');
			var data = {
				id: field(form, 'id').value,
				name: field(form, 'name').value,
				url: field(form, 'url').value,
				secret: field(form, 'secret').value,
				mapping: field(form, 'mapping').value,
				redact_pii: field(form, 'redact_pii').checked ? 1 : '',
				enabled: field(form, 'enabled').checked ? 1 : '',
				events: Array.prototype.map.call(
					form.querySelectorAll('input[name="events[]"]:checked'),
					function (c) { return c.value; }
				)
			};
			msg.style.color = '';
			post('infinihook_relay_save_endpoint', data).then(function (res) {
				if (res.success) {
					msg.textContent = i18n.saved;
					setTimeout(function () { window.location.reload(); }, 600);
				} else {
					msg.textContent = errorMessage(res);
					msg.style.color = '#dc2626';
				}
			}).catch(function () {
				msg.textContent = i18n.error || 'Error';
				msg.style.color = '#dc2626';
			});
		});
	});

	document.querySelectorAll('.sr-delete').forEach(function (btn) {
		btn.addEventListener('click', function () {
			if (!window.confirm(i18n.confirm)) { return; }
			btn.disabled = true;
			post('infinihook_relay_delete_endpoint', { id: btn.dataset.id }).then(function (res) {
				if (res.success) {
					window.location.reload();
				} else {
					btn.disabled = false;
					window.alert(errorMessage(res));
				}
			}).catch(function () {
				btn.disabled = false;
				window.alert(i18n.error || 'Error');
			});
		});
	});

	document.querySelectorAll('.sr-edit').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var el = document.getElementById('sr-edit-' + btn.dataset.id);
			if (el) { el.hidden = !el.hidden; }
		});
	});

	document.querySelectorAll('.sr-test').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var original = btn.textContent;
			btn.disabled = true;
			btn.textContent = i18n.testing;
			post('infinihook_relay_test_endpoint', { id: btn.dataset.id }).then(function (res) {
				btn.disabled = false;
				btn.textContent = original;
				if (res.success) {
					window.alert('Test ping: ' + res.data.status + (res.data.code ? ' (HTTP ' + res.data.code + ')' : '') + (res.data.error ? ' — ' + res.data.error : ''));
					window.location.reload();
				} else {
					window.alert(errorMessage(res));
				}
			}).catch(function () {
				btn.disabled = false;
				btn.textContent = original;
				window.alert(i18n.error || 'Error');
			});
		});
	});

	document.querySelectorAll('.sr-replay').forEach(function (btn) {
		btn.addEventListener('click', function () {
			btn.disabled = true;
			post('infinihook_relay_replay', { id: btn.dataset.id }).then(function (res) {
				if (res.success) {
					window.location.reload();
				} else {
					btn.disabled = false;
					window.alert(errorMessage(res));
				}
			}).catch(function () {
				btn.disabled = false;
				window.alert(i18n.error || 'Error');
			});
		});
	});
})();
