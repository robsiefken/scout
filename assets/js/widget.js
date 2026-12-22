(function () {
	'use strict';

	var cfg = window.LSC_WIDGET;
	if (!cfg) {
		return;
	}

	var roots = document.querySelectorAll('[data-lsc="floating"], .lsc-inline-root');
	if (!roots.length) {
		return;
	}

	// Load the widget stylesheet once.
	if (cfg.cssUrl && !document.getElementById('lsc-widget-css')) {
		var link = document.createElement('link');
		link.id = 'lsc-widget-css';
		link.rel = 'stylesheet';
		link.href = cfg.cssUrl;
		document.head.appendChild(link);
	}

	var ICONS = {
		chat: '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zm3 6a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm5 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm5 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3z"/></svg>',
		close: '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path fill="currentColor" d="M18.3 5.7a1 1 0 0 0-1.4 0L12 10.6 7.1 5.7a1 1 0 1 0-1.4 1.4l4.9 4.9-4.9 4.9a1 1 0 1 0 1.4 1.4l4.9-4.9 4.9 4.9a1 1 0 0 0 1.4-1.4L13.4 12l4.9-4.9a1 1 0 0 0 0-1.4z"/></svg>',
		send: '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M3.4 20.4 21 12 3.4 3.6l2.8 7.1L14 12l-7.8 1.3-2.8 7.1z"/></svg>',
		up: '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path fill="currentColor" d="M2 21h4V9H2v12zm20-11a2 2 0 0 0-2-2h-5.6l.9-4.3v-.3a1.5 1.5 0 0 0-.4-1L13.8 1 7.6 7.2A2 2 0 0 0 7 8.6V19a2 2 0 0 0 2 2h9a2 2 0 0 0 1.8-1.2l3-7A2 2 0 0 0 22 12v-2z"/></svg>',
		down: '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path fill="currentColor" d="M22 3h-4v12h4V3zM2 14a2 2 0 0 0 2 2h5.6l-.9 4.3v.3a1.5 1.5 0 0 0 .4 1L10.2 23l6.2-6.2A2 2 0 0 0 17 15.4V5a2 2 0 0 0-2-2H6a2 2 0 0 0-1.8 1.2l-3 7A2 2 0 0 0 2 12v2z"/></svg>',
		link: '<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false"><path fill="currentColor" d="M10.6 13.4a1 1 0 0 1 0-1.4l2.4-2.4a1 1 0 1 1 1.4 1.4l-2.4 2.4a1 1 0 0 1-1.4 0zm-3.2 4.6a4 4 0 0 1 0-5.7l2.1-2.1a1 1 0 0 1 1.4 1.4L8.8 13.7a2 2 0 0 0 2.8 2.8l2.1-2.1a1 1 0 0 1 1.4 1.4l-2.1 2.1a4 4 0 0 1-5.6 0zm9.2-8.5a2 2 0 0 0-2.8-2.8l-2.1 2.1a1 1 0 0 1-1.4-1.4l2.1-2.1a4 4 0 0 1 5.7 5.7l-2.1 2.1a1 1 0 0 1-1.4-1.4l2-2.2z"/></svg>'
	};

	function el(tag, cls, html) {
		var n = document.createElement(tag);
		if (cls) {
			n.className = cls;
		}
		if (html !== undefined) {
			n.innerHTML = html;
		}
		return n;
	}

	function safeUrl(url) {
		return /^https?:\/\//i.test(String(url || '')) ? String(url) : '';
	}

	function build(root) {
		if (root.getAttribute('data-lsc-ready')) {
			return;
		}
		root.setAttribute('data-lsc-ready', '1');

		var inline = root.getAttribute('data-lsc') === 'inline' || root.classList.contains('lsc-inline-root');
		var panel = el('section', 'lsc-panel' + (inline ? ' lsc-inline' : ''));
		panel.setAttribute('role', 'dialog');
		panel.setAttribute('aria-label', cfg.title || 'Chat');

		var head = el('header', 'lsc-head');
		var titleWrap = el('div', 'lsc-title-wrap');
		titleWrap.appendChild(el('span', 'lsc-dot', ''));
		var titleEl = el('div', 'lsc-title', '');
		titleEl.textContent = cfg.title || 'Chat';
		titleWrap.appendChild(titleEl);
		head.appendChild(titleWrap);
		if (!inline) {
			var closeBtn = el('button', 'lsc-icon-btn lsc-close', ICONS.close);
			closeBtn.type = 'button';
			closeBtn.setAttribute('aria-label', cfg.strings.close || 'Close chat');
			head.appendChild(closeBtn);
		}
		panel.appendChild(head);

		var body = el('div', 'lsc-body');
		body.setAttribute('aria-live', 'polite');
		panel.appendChild(body);

		var intro = el('div', 'lsc-msg lsc-bot lsc-intro');
		intro.textContent = cfg.intro || '';
		body.appendChild(intro);

		var form = el('form', 'lsc-form');
		form.setAttribute('autocomplete', 'off');
		var input = el('input', 'lsc-input');
		input.type = 'text';
		input.maxLength = 500;
		input.placeholder = cfg.strings.placeholder || 'Type your question…';
		input.setAttribute('aria-label', cfg.strings.placeholder || 'Type your question');
		var send = el('button', 'lsc-send', ICONS.send);
		send.type = 'submit';
		send.setAttribute('aria-label', cfg.strings.send || 'Send');
		send.title = cfg.strings.send || 'Send';
		form.appendChild(input);
		form.appendChild(send);
		panel.appendChild(form);

		var busy = false;

		function scrollDown() {
			body.scrollTop = body.scrollHeight;
		}

		function addMsg(who, text) {
			var m = el('div', 'lsc-msg lsc-' + who);
			m.textContent = text;
			body.appendChild(m);
			scrollDown();
			return m;
		}

		function addTyping() {
			var m = el('div', 'lsc-msg lsc-bot lsc-typing');
			m.innerHTML = '<span></span><span></span><span></span><em>' + (cfg.strings.thinking || 'Reading…') + '</em>';
			body.appendChild(m);
			scrollDown();
			return m;
		}

		function renderAnswer(data) {
			var m = el('div', 'lsc-msg lsc-bot lsc-answer');
			var text = String(data.answer || '').trim();
			var paras = text.split(/\n{2,}/);
			paras.forEach(function (p) {
				var node = document.createElement('p');
				node.textContent = p;
				m.appendChild(node);
			});

			var sources = Array.isArray(data.sources) ? data.sources : [];
			if (sources.length) {
				var box = el('div', 'lsc-sources');
				box.appendChild(el('div', 'lsc-sources-title', cfg.strings.sources || 'Sources'));
				var list = el('ul');
				sources.forEach(function (s) {
					var url = safeUrl(s.url);
					var li = el('li');
					var name = s.title || s.label || url;
					if (url) {
						var a = document.createElement('a');
						a.href = url;
						a.target = '_blank';
						a.rel = 'noopener noreferrer';
						a.innerHTML = ICONS.link + ' ';
						a.appendChild(document.createTextNode(name));
						li.appendChild(a);
					} else {
						li.textContent = name;
					}
					if (s.cached) {
						li.appendChild(el('span', 'lsc-tag', 'saved copy'));
					}
					list.appendChild(li);
				});
				box.appendChild(list);
				m.appendChild(box);
			}

			var meta = [];
			if (data.pages_read) {
				meta.push((cfg.strings.read || 'Read live from %d page(s) in %s s').replace('%d', data.pages_read).replace('%s', data.elapsed || '0'));
			}
			if (data.live === false) {
				meta.push(cfg.strings.saved || 'A saved copy was used.');
			}
			if (meta.length) {
				m.appendChild(el('div', 'lsc-meta', meta.join(' · ')));
			}

			// Was this helpful? Thumbs up / thumbs down.
			if (data.vote_token) {
				var fb = el('div', 'lsc-fb');
				var q = el('span', 'lsc-fb-q', cfg.strings.fbQuestion || 'Was this helpful?');
				fb.appendChild(q);
				var up = el('button', 'lsc-fb-btn lsc-fb-up', ICONS.up);
				up.type = 'button';
				up.title = cfg.strings.fbUp || 'Yes, this helped';
				up.setAttribute('aria-label', cfg.strings.fbUp || 'Yes, this helped');
				var down = el('button', 'lsc-fb-btn lsc-fb-down', ICONS.down);
				down.type = 'button';
				down.title = cfg.strings.fbDown || 'No, this did not help';
				down.setAttribute('aria-label', cfg.strings.fbDown || 'No, this did not help');
				fb.appendChild(up);
				fb.appendChild(down);
				m.appendChild(fb);

				var vote = function (helpful) {
					if (fb.getAttribute('data-done')) {
						return;
					}
					fb.setAttribute('data-done', '1');
					up.disabled = true;
					down.disabled = true;
					fb.classList.add('lsc-fb-sending');
					fetch(cfg.feedbackUrl, {
						method: 'POST',
						headers: { 'Content-Type': 'application/json' },
						body: JSON.stringify({ token: data.vote_token, helpful: helpful ? 1 : 0 })
					})
						.then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
						.then(function (res) {
							if (res.ok && res.body && res.body.ok) {
								fb.classList.remove('lsc-fb-sending');
								fb.classList.add('lsc-fb-done');
								q.textContent = cfg.strings.fbThanks || 'Thanks for your feedback.';
								(helpful ? up : down).classList.add('lsc-voted');
								return;
							}
							fb.removeAttribute('data-done');
							up.disabled = false;
							down.disabled = false;
							fb.classList.remove('lsc-fb-sending');
							q.textContent = (res.body && res.body.message) ? res.body.message : (cfg.strings.fbError || 'Could not save your feedback.');
						})
						.catch(function () {
							fb.removeAttribute('data-done');
							up.disabled = false;
							down.disabled = false;
							fb.classList.remove('lsc-fb-sending');
							q.textContent = cfg.strings.fbError || 'Could not save your feedback.';
						});
				};
				up.addEventListener('click', function () { vote(true); });
				down.addEventListener('click', function () { vote(false); });
			}

			return m;
		}

		form.addEventListener('submit', function (ev) {
			ev.preventDefault();
			if (busy) {
				return;
			}
			var q = input.value.trim();
			if (q.length < 2) {
				input.focus();
				return;
			}
			busy = true;
			send.disabled = true;
			input.value = '';
			addMsg('user', q);
			var typing = addTyping();

			fetch(cfg.restUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ question: q })
			})
				.then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
				.then(function (res) {
					typing.remove();
					if (res.ok && res.body && res.body.answer) {
						body.appendChild(renderAnswer(res.body));
						scrollDown();
					} else {
						var msg = (res.body && res.body.message) ? res.body.message : (cfg.strings.error || 'Something went wrong. Please try again.');
						addMsg('bot lsc-error', msg);
					}
				})
				.catch(function () {
					typing.remove();
					addMsg('bot lsc-error', cfg.strings.error || 'Something went wrong. Please try again.');
				})
				.then(function () {
					busy = false;
					send.disabled = false;
					input.focus();
				});
		});

		if (inline) {
			root.appendChild(panel);
			return;
		}

		// Floating button + panel.
		var wrap = el('div', 'lsc-float');
		var fab = el('button', 'lsc-fab', ICONS.chat);
		fab.type = 'button';
		fab.setAttribute('aria-label', cfg.strings.open || 'Open chat');
		fab.setAttribute('aria-expanded', 'false');
		wrap.appendChild(panel);
		wrap.appendChild(fab);
		root.appendChild(wrap);

		function setOpen(open) {
			wrap.classList.toggle('lsc-open', open);
			fab.innerHTML = open ? ICONS.close : ICONS.chat;
			fab.setAttribute('aria-expanded', open ? 'true' : 'false');
			fab.setAttribute('aria-label', open ? (cfg.strings.close || 'Close chat') : (cfg.strings.open || 'Open chat'));
			if (open) {
				setTimeout(function () { input.focus(); }, 80);
				scrollDown();
			}
		}

		fab.addEventListener('click', function () {
			setOpen(!wrap.classList.contains('lsc-open'));
		});
		closeBtn.addEventListener('click', function () {
			setOpen(false);
			fab.focus();
		});
		panel.addEventListener('keydown', function (ev) {
			if (ev.key === 'Escape') {
				setOpen(false);
				fab.focus();
			}
		});
	}

	for (var i = 0; i < roots.length; i++) {
		build(roots[i]);
	}
})();
