(function () {
	'use strict';

	var tbody = document.getElementById('lsc-url-rows');
	var addBtn = document.getElementById('lsc-add-url');

	function nextIndex() {
		var rows = tbody.querySelectorAll('.lsc-url-row');
		var max = -1;
		for (var i = 0; i < rows.length; i++) {
			var inputs = rows[i].querySelectorAll('input[name]');
			for (var j = 0; j < inputs.length; j++) {
				var m = inputs[j].name.match(/\[(\d+)\]/);
				if (m) {
					var n = parseInt(m[1], 10);
					if (n > max) {
						max = n;
					}
				}
			}
		}
		return max + 1;
	}

	function wireRow(row) {
		var remove = row.querySelector('.lsc-url-remove');
		if (remove) {
			remove.addEventListener('click', function () {
				var rows = tbody.querySelectorAll('.lsc-url-row');
				if (rows.length <= 1) {
					// Keep one empty row so the page is not left blank.
					row.querySelectorAll('input[type="text"]').forEach(function (inp) {
						inp.value = '';
					});
					var cb = row.querySelector('.lsc-url-enabled');
					if (cb) {
						cb.checked = true;
					}
					return;
				}
				row.parentNode.removeChild(row);
			});
		}
	}

	if (tbody) {
		tbody.querySelectorAll('.lsc-url-row').forEach(wireRow);
	}

	if (addBtn && tbody) {
		addBtn.addEventListener('click', function () {
			var i = nextIndex();
			var tr = document.createElement('tr');
			tr.className = 'lsc-url-row';
			tr.innerHTML =
				'<td class="lsc-col-on">' +
					'<label class="lsc-switch" title="Read this page">' +
						'<input type="hidden" name="lsc_settings[urls][' + i + '][enabled]" value="0">' +
						'<input type="checkbox" class="lsc-url-enabled" name="lsc_settings[urls][' + i + '][enabled]" value="1" checked>' +
						'<span class="lsc-slider"></span>' +
						'<span class="screen-reader-text">On</span>' +
					'</label>' +
				'</td>' +
				'<td class="lsc-col-label"><input type="text" name="lsc_settings[urls][' + i + '][label]" placeholder="e.g. Tuition fees" class="regular-text lsc-url-label"></td>' +
				'<td><input type="text" name="lsc_settings[urls][' + i + '][url]" placeholder="https://example.com/page" class="large-text lsc-url-input"></td>' +
				'<td class="lsc-col-del"><button type="button" class="button-link lsc-url-remove" title="Remove this page">Remove</button></td>';
			tbody.appendChild(tr);
			wireRow(tr);
			var input = tr.querySelector('.lsc-url-input');
			if (input) {
				input.focus();
			}
		});
	}

	// Test box: ask a question without leaving the settings page.
	var go = document.getElementById('lsc-test-go');
	var q = document.getElementById('lsc-test-q');
	var out = document.getElementById('lsc-test-out');
	if (go && q && out && window.LSC_ADMIN) {
		var cfg = window.LSC_ADMIN;
		var ask = function () {
			var text = q.value.trim();
			if (text.length < 2) {
				q.focus();
				return;
			}
			go.disabled = true;
			out.className = 'lsc-test-out is-loading';
			out.textContent = cfg.strings.loading;
			fetch(cfg.restUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ question: text })
			})
				.then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
				.then(function (res) {
					out.className = 'lsc-test-out';
					if (!res.ok || !res.body || !res.body.answer) {
						out.className = 'lsc-test-out is-error';
						out.textContent = (res.body && res.body.message) ? res.body.message : cfg.strings.error;
						return;
					}
					out.innerHTML = '';
					res.body.answer.split(/\n{2,}/).forEach(function (p) {
						var node = document.createElement('p');
						node.textContent = p;
						out.appendChild(node);
					});
					var meta = document.createElement('p');
					meta.className = 'lsc-test-meta';
					meta.textContent = res.body.pages_read + ' page(s) · ' + res.body.elapsed + ' s' + (res.body.live === false ? ' · saved copy used' : '');
					out.appendChild(meta);
					if (Array.isArray(res.body.sources) && res.body.sources.length) {
						var src = document.createElement('p');
						src.className = 'lsc-test-meta';
						src.textContent = cfg.strings.sources + ': ' + res.body.sources.map(function (s) { return s.title || s.label || s.url; }).join(', ');
						out.appendChild(src);
					}
				})
				.catch(function () {
					out.className = 'lsc-test-out is-error';
					out.textContent = cfg.strings.error;
				})
				.then(function () {
					go.disabled = false;
				});
		};
		go.addEventListener('click', ask);
		q.addEventListener('keydown', function (ev) {
			if (ev.key === 'Enter') {
				ev.preventDefault();
				ask();
			}
		});
	}
})();
