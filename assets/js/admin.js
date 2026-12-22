/**
 * Scout - settings page: URL list rows, scraping service info, test box.
 */
(function () {
	'use strict';

	var cfg = window.LSC_ADMIN || {};
	var presets = cfg.presets || {};
	var nextIndex = 0;

	function ready(fn) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', fn);
		} else {
			fn();
		}
	}

	ready(function () {
		var rows = document.getElementById('lsc-url-rows');
		var template = document.getElementById('lsc-url-template');
		var addBtn = document.getElementById('lsc-add-url');
		var emptyNote = document.getElementById('lsc-empty-note');
		var table = document.getElementById('lsc-url-table');

		if (rows && template) {
			// Start the counter after the highest row index that is already on the page.
			var existing = rows.querySelectorAll('input[name]');
			for (var i = 0; i < existing.length; i++) {
				var m = /\[urls\]\[(\d+)\]/.exec(existing[i].name);
				if (m) {
					nextIndex = Math.max(nextIndex, parseInt(m[1], 10) + 1);
				}
			}

			function refreshEmpty() {
				if (emptyNote) {
					emptyNote.style.display = rows.children.length ? 'none' : '';
				}
			}

			if (addBtn) {
				addBtn.addEventListener('click', function () {
					var fragment = template.content.cloneNode(true);
					var html = fragment.firstElementChild.outerHTML.replace(/__i__/g, String(nextIndex));
					nextIndex++;
					var holder = document.createElement('tbody');
					holder.innerHTML = html;
					var row = holder.firstElementChild;
					rows.appendChild(row);
					refreshEmpty();
					var urlInput = row.querySelector('input[type="url"]');
					if (urlInput) {
						urlInput.focus();
					}
				});
			}

			if (table) {
				table.addEventListener('click', function (event) {
					var target = event.target;
					if (target && target.classList && target.classList.contains('lsc-remove-url')) {
						var row = target.closest('tr');
						if (row) {
							row.parentNode.removeChild(row);
							refreshEmpty();
						}
					}
				});
			}

			refreshEmpty();
		}

		// Scraping service: update the help text and the endpoint/tool summary.
		var presetSelect = document.getElementById('lsc-mcp-preset');
		var help = document.getElementById('lsc-preset-help');
		var endpointPreview = document.getElementById('lsc-endpoint-preview');
		var toolPreview = document.getElementById('lsc-tool-preview');

		function refreshPreset() {
			var p = presets[presetSelect.value] || {};
			if (help) {
				help.textContent = p.help || '';
			}
			if (endpointPreview) {
				endpointPreview.textContent = p.endpoint || '(not set)';
			}
			if (toolPreview) {
				toolPreview.textContent = p.tool || '(not set)';
			}
		}

		if (presetSelect) {
			presetSelect.addEventListener('change', refreshPreset);
		}

		// Test box.
		var testBtn = document.getElementById('lsc-test-btn');
		var testInput = document.getElementById('lsc-test-question');
		var testStatus = document.getElementById('lsc-test-status');
		var testResult = document.getElementById('lsc-test-result');

		if (testBtn && testInput && testResult && cfg.restUrl) {
			var runTest = function () {
				var question = testInput.value.trim();
				if (question.length < 2) {
					testInput.focus();
					return;
				}
				testBtn.disabled = true;
				testResult.hidden = true;
				testResult.innerHTML = '';
				if (testStatus) {
					testStatus.textContent = 'Reading the pages live\u2026';
				}

				fetch(cfg.restUrl, {
					method: 'POST',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce || '' },
					body: JSON.stringify({ question: question })
				})
					.then(function (response) {
						return response.json().then(
							function (json) {
								return { ok: response.ok, json: json || {} };
							},
							function () {
								return { ok: false, json: {} };
							}
						);
					})
					.then(function (result) {
						var json = result.json || {};
						testResult.hidden = false;

						if (json.notices && json.notices.length) {
							json.notices.forEach(function (note) {
								var notice = document.createElement('div');
								notice.className = 'lsc-test-notice';
								notice.textContent = String(note);
								testResult.appendChild(notice);
							});
						}

						if (result.ok && typeof json.answer === 'string') {
							if (testStatus) {
								testStatus.textContent = 'Pages read: ' + json.pages_read +
									' \u00b7 time: ' + json.elapsed + ' s' +
									(json.live === false ? ' \u00b7 a saved copy was used for at least one page' : '');
							}
							var answer = document.createElement('div');
							answer.className = 'lsc-test-answer';
							answer.textContent = json.answer;
							testResult.appendChild(answer);

							if (json.sources && json.sources.length) {
								var label = document.createElement('div');
								label.className = 'lsc-test-label';
								label.textContent = 'Sources';
								testResult.appendChild(label);
								var ul = document.createElement('ul');
								json.sources.forEach(function (source) {
									if (!source || !/^https?:\/\//i.test(source.url || '')) {
										return;
									}
									var li = document.createElement('li');
									var a = document.createElement('a');
									a.href = source.url;
									a.target = '_blank';
									a.rel = 'noopener noreferrer';
									a.textContent = source.title || source.url;
									li.appendChild(a);
									ul.appendChild(li);
								});
								testResult.appendChild(ul);
							}
						} else {
							if (testStatus) {
								testStatus.textContent = '';
							}
							var err = document.createElement('div');
							err.className = 'lsc-test-error';
							err.textContent = json.message ? String(json.message) : 'The test failed. Please try again.';
							testResult.appendChild(err);
						}
					})
					.catch(function () {
						if (testStatus) {
							testStatus.textContent = '';
						}
						testResult.hidden = false;
						var err = document.createElement('div');
						err.className = 'lsc-test-error';
						err.textContent = 'The test failed. Check your internet connection and try again.';
						testResult.appendChild(err);
					})
					.then(function () {
						testBtn.disabled = false;
					});
			};

			testBtn.addEventListener('click', runTest);
			testInput.addEventListener('keydown', function (event) {
				if (event.key === 'Enter') {
					event.preventDefault();
					runTest();
				}
			});
		}
	});
})();
