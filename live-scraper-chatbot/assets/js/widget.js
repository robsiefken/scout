/**
 * Scout - chat widget.
 * Runs in a shadow root so the site theme cannot break its styles (and the other way round).
 */
(function () {
	'use strict';

	var cfg = window.LSC_WIDGET || {};
	if (!cfg.restUrl) {
		return;
	}
	var mounts = document.querySelectorAll('[data-lsc]');
	if (!mounts.length) {
		return;
	}

	var S = cfg.strings || {};
	var CHAT_ICON = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path fill="currentColor" d="M4 3h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H9.4L4.6 21a1 1 0 0 1-1.6-.8V17A2 2 0 0 1 2 15V5a2 2 0 0 1 2-2zm2 4v2h12V7H6zm0 4v2h8v-2H6z"/></svg>';
	var THUMB_UP = '<svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true" focusable="false"><path fill="currentColor" d="M2 10h4v11H2V10zm20 1a2 2 0 0 0-2-2h-5.6l.9-4.3.1-.7a1.5 1.5 0 0 0-.4-1L13.8 1 7.6 7.2A2 2 0 0 0 7 8.6V19a2 2 0 0 0 2 2h7.2a2 2 0 0 0 1.8-1.2l2.8-6.6c.1-.3.2-.6.2-1V11z"/></svg>';
	var THUMB_DOWN = '<svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true" focusable="false"><path fill="currentColor" d="M22 14h-4V3h4v11zM2 13a2 2 0 0 0 2 2h5.6l-.9 4.3-.1.7a1.5 1.5 0 0 0 .4 1L10.2 23l6.2-6.2c.4-.4.6-.9.6-1.4V5a2 2 0 0 0-2-2H7.8a2 2 0 0 0-1.8 1.2L3.2 10.8c-.1.3-.2.6-.2 1V13z"/></svg>';

	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) {
			node.className = cls;
		}
		if (text !== undefined && text !== null) {
			node.textContent = String(text);
		}
		return node;
	}

	function createWidget(mount) {
		var inline = mount.getAttribute('data-lsc') === 'inline';
		var host = document.createElement('div');
		var root;

		if (inline) {
			host.className = 'lsc-inline-host';
			mount.appendChild(host);
		} else {
			host.className = 'lsc-floating-host';
			document.body.appendChild(host);
		}

		var hasShadow = !!host.attachShadow;
		root = hasShadow ? host.attachShadow({ mode: 'open' }) : host;

		if (hasShadow && cfg.cssUrl) {
			var link = document.createElement('link');
			link.rel = 'stylesheet';
			link.href = cfg.cssUrl;
			root.appendChild(link);
		}

		var wrap = el('div', 'lsc ' + (inline ? 'lsc-inline' : 'lsc-floating'));

		// Launcher button (floating mode only; hidden by CSS in inline mode).
		var launcher = el('button', 'lsc-launcher');
		launcher.type = 'button';
		launcher.setAttribute('aria-label', S.open || 'Open chat');
		launcher.setAttribute('aria-expanded', 'false');
		launcher.innerHTML = CHAT_ICON;
		launcher.appendChild(el('span', 'lsc-launcher-text', cfg.title || 'Ask Scout for help'));

		// Panel.
		var panel = el('section', 'lsc-panel');
		panel.setAttribute('role', 'dialog');
		panel.setAttribute('aria-label', cfg.title || 'Chat');
		panel.hidden = !inline;

		var head = el('header', 'lsc-head');
		head.appendChild(el('div', 'lsc-head-title', cfg.title || 'Ask Scout for help'));
		var close = el('button', 'lsc-close', '\u00d7');
		close.type = 'button';
		close.setAttribute('aria-label', S.close || 'Close chat');
		head.appendChild(close);

		var msgs = el('div', 'lsc-msgs');
		msgs.setAttribute('role', 'log');
		msgs.setAttribute('aria-live', 'polite');
		msgs.setAttribute('aria-relevant', 'additions');

		var form = el('form', 'lsc-form');
		form.setAttribute('autocomplete', 'off');
		form.noValidate = true;
		var input = el('input', 'lsc-input');
		input.type = 'text';
		input.maxLength = 500;
		input.enterKeyHint = 'send';
		input.placeholder = S.placeholder || 'Type your question\u2026';
		input.setAttribute('aria-label', S.placeholder || 'Your question');
		var send = el('button', 'lsc-send', S.send || 'Send');
		send.type = 'submit';
		form.appendChild(input);
		form.appendChild(send);

		var foot = el('div', 'lsc-foot', 'The pages are read live for each question.');

		panel.appendChild(head);
		panel.appendChild(msgs);
		panel.appendChild(form);
		panel.appendChild(foot);
		wrap.appendChild(launcher);
		wrap.appendChild(panel);
		root.appendChild(wrap);

		function scrollDown() {
			msgs.scrollTop = msgs.scrollHeight;
		}

		function isSafeUrl(url) {
			return typeof url === 'string' && /^https?:\/\//i.test(url);
		}

		function buildFeedback(token) {
			var box = el('div', 'lsc-feedback');
			box.appendChild(el('span', 'lsc-feedback-q', S.fbQuestion || 'Was this helpful?'));

			var up = el('button', 'lsc-vote lsc-vote-up');
			up.type = 'button';
			up.setAttribute('aria-label', S.fbUp || 'Yes, this helped');
			up.setAttribute('aria-pressed', 'false');
			up.innerHTML = THUMB_UP;
			up.appendChild(el('span', null, S.fbYes || 'Yes'));

			var down = el('button', 'lsc-vote lsc-vote-down');
			down.type = 'button';
			down.setAttribute('aria-label', S.fbDown || 'No, this did not help');
			down.setAttribute('aria-pressed', 'false');
			down.innerHTML = THUMB_DOWN;
			down.appendChild(el('span', null, S.fbNo || 'No'));

			var note = el('span', 'lsc-feedback-note');
			note.setAttribute('role', 'status');

			var sending = false;

			function send(helpful) {
				if (sending || !cfg.feedbackUrl) {
					return;
				}
				sending = true;
				up.disabled = true;
				down.disabled = true;
				note.textContent = '';

				fetch(cfg.feedbackUrl, {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify({ token: token, helpful: helpful ? 1 : 0 })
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
						if (result.ok && result.json && result.json.ok) {
							up.classList.toggle('lsc-vote-active', helpful === 1);
							down.classList.toggle('lsc-vote-active', helpful === 0);
							up.setAttribute('aria-pressed', helpful === 1 ? 'true' : 'false');
							down.setAttribute('aria-pressed', helpful === 0 ? 'true' : 'false');
							note.textContent = S.fbThanks || 'Thanks for your feedback.';
						} else {
							note.textContent = (result.json && result.json.message) ? String(result.json.message) : (S.fbError || 'Could not save your feedback. Please try again.');
						}
					})
					.catch(function () {
						note.textContent = S.fbError || 'Could not save your feedback. Please try again.';
					})
					.then(function () {
						sending = false;
						up.disabled = false;
						down.disabled = false;
					});
			}

			up.addEventListener('click', function () {
				send(1);
			});
			down.addEventListener('click', function () {
				send(0);
			});

			box.appendChild(up);
			box.appendChild(down);
			box.appendChild(note);
			return box;
		}

		function addMessage(role, text, data) {
			var row = el('div', 'lsc-row lsc-row-' + role);
			var bubble = el('div', 'lsc-bubble');

			if (text) {
				bubble.appendChild(el('div', 'lsc-text', text));
			}

			if (role === 'bot' && data) {
				if (data.sources && data.sources.length) {
					var src = el('div', 'lsc-sources');
					src.appendChild(el('div', 'lsc-sources-label', S.sources || 'Sources'));
					var ul = el('ul', 'lsc-source-list');
					data.sources.forEach(function (source) {
						if (!source || !isSafeUrl(source.url)) {
							return;
						}
						var li = el('li');
						var a = el('a', 'lsc-source-link', source.title || source.url);
						a.href = source.url;
						a.target = '_blank';
						a.rel = 'noopener noreferrer';
						li.appendChild(a);
						ul.appendChild(li);
					});
					if (ul.children.length) {
						src.appendChild(ul);
						bubble.appendChild(src);
					}
				}
				if (data.meta) {
					bubble.appendChild(el('div', 'lsc-meta', data.meta));
				}
				if (data.token) {
					bubble.appendChild(buildFeedback(data.token));
				}
			}

			row.appendChild(bubble);
			msgs.appendChild(row);
			scrollDown();
			return row;
		}

		if (cfg.intro) {
			addMessage('bot', cfg.intro, null);
		}

		function setOpen(open) {
			if (inline) {
				return;
			}
			panel.hidden = !open;
			wrap.classList.toggle('lsc-open', open);
			launcher.setAttribute('aria-expanded', open ? 'true' : 'false');
			if (open) {
				window.setTimeout(function () {
					input.focus();
				}, 30);
				scrollDown();
			}
		}

		launcher.addEventListener('click', function () {
			setOpen(true);
		});
		close.addEventListener('click', function () {
			setOpen(false);
			launcher.focus();
		});
		wrap.addEventListener('keydown', function (event) {
			if (event.key === 'Escape' && !inline && !panel.hidden) {
				setOpen(false);
				launcher.focus();
			}
		});

		var busy = false;

		function setBusy(state) {
			busy = state;
			input.disabled = state;
			send.disabled = state;
		}

		form.addEventListener('submit', function (event) {
			event.preventDefault();
			if (busy) {
				return;
			}
			var question = input.value.trim();
			if (question.length < 2) {
				input.focus();
				return;
			}

			setBusy(true);
			input.value = '';
			addMessage('user', question, null);

			var thinking = addMessage('bot', S.thinking || 'Reading the pages live\u2026', null);
			thinking.classList.add('lsc-thinking');

			fetch(cfg.restUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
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
					thinking.remove();
					var json = result.json || {};
					if (result.ok && typeof json.answer === 'string') {
						var meta = '';
						if (json.pages_read) {
							meta = (S.read || 'Read live from %d page(s) in %s s')
								.replace('%d', String(json.pages_read))
								.replace('%s', json.elapsed !== undefined && json.elapsed !== null ? String(json.elapsed) : '?');
							if (json.live === false) {
								meta += ' \u00b7 ' + (S.saved || 'A saved copy was used for one or more pages.');
							}
						}
						addMessage('bot', json.answer, { sources: json.sources || [], meta: meta, token: json.vote_token || '' });
					} else {
						var message = json.message ? String(json.message) : (S.error || 'Something went wrong. Please try again.');
						addMessage('bot', message, null);
					}
				})
				.catch(function () {
					thinking.remove();
					addMessage('bot', S.error || 'Something went wrong. Please try again.', null);
				})
				.then(function () {
					setBusy(false);
					if (!inline || !panel.hidden) {
						input.focus();
					}
				});
		});
	}

	for (var i = 0; i < mounts.length; i++) {
		createWidget(mounts[i]);
	}
})();
