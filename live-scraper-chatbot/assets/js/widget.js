/**
 * Scout chat widget: floating button, chat panel, shortcode mount, feedback.
 */
(function () {
	'use strict';

	var cfg = window.LSC_WIDGET || {};
	var strings = cfg.strings || {};

	function el(tag, className, text) {
		var node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (typeof text === 'string') {
			node.textContent = text;
		}
		return node;
	}

	function format(template, a, b) {
		return String(template || '').replace('%d', a).replace('%s', b);
	}

	function isSafeUrl(url) {
		return typeof url === 'string' && /^https?:\/\//i.test(url);
	}

	function Chat(container) {
		this.container = container;
		this.isInline = container.getAttribute('data-lsc') === 'inline' || !container.id || container.id !== 'lsc-widget-root';
		this.busy = false;
		this.open = false;
		this.build();
	}

	Chat.prototype.build = function () {
		var self = this;
		var root = el('div', 'lsc-root');
		this.root = root;

		if (!this.isInline) {
			// Floating launcher.
			var launcher = el('button', 'lsc-launcher');
			launcher.type = 'button';
			launcher.setAttribute('aria-label', strings.open || 'Open chat');
			launcher.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>';
			launcher.appendChild(document.createTextNode(cfg.title || 'Ask Scout for help'));
			launcher.addEventListener('click', function () {
				self.show();
			});
			this.launcher = launcher;
			root.appendChild(launcher);
		}

		var panel = el('section', 'lsc-panel');
		panel.setAttribute('role', 'dialog');
		panel.setAttribute('aria-label', cfg.title || 'Chat');
		panel.hidden = !this.isInline;
		this.panel = panel;

		// Header.
		var head = el('div', 'lsc-head');
		head.appendChild(el('div', 'lsc-title', cfg.title || 'Chat'));
		if (!this.isInline) {
			var close = el('button', 'lsc-close', '\u00d7');
			close.type = 'button';
			close.setAttribute('aria-label', strings.close || 'Close chat');
			close.addEventListener('click', function () {
				self.hide();
			});
			head.appendChild(close);
		}
		panel.appendChild(head);

		// Message list.
		var log = el('div', 'lsc-log');
		log.setAttribute('aria-live', 'polite');
		this.log = log;
		panel.appendChild(log);

		if (cfg.intro) {
			this.addNode(el('div', 'lsc-intro', cfg.intro));
		}

		// Composer.
		var form = el('form', 'lsc-form');
		var input = el('textarea', 'lsc-input');
		input.rows = 1;
		input.setAttribute('placeholder', 'Type your question\u2026');
		input.setAttribute('aria-label', 'Type your question\u2026');
		var send = el('button', 'lsc-send', 'Send');
		send.type = 'submit';
		this.input = input;
		this.send = send;
		form.appendChild(input);
		form.appendChild(send);
		panel.appendChild(form);

		form.addEventListener('submit', function (event) {
			event.preventDefault();
			self.ask();
		});
		input.addEventListener('keydown', function (event) {
			if (event.key === 'Enter' && !event.shiftKey) {
				event.preventDefault();
				self.ask();
			}
		});

		root.appendChild(panel);
		this.container.appendChild(root);
	};

	Chat.prototype.show = function () {
		this.open = true;
		if (this.launcher) {
			this.launcher.hidden = true;
		}
		this.panel.hidden = false;
		this.input.focus();
		this.scroll();
	};

	Chat.prototype.hide = function () {
		this.open = false;
		this.panel.hidden = true;
		if (this.launcher) {
			this.launcher.hidden = false;
			this.launcher.focus();
		}
	};

	Chat.prototype.scroll = function () {
		this.log.scrollTop = this.log.scrollHeight;
	};

	Chat.prototype.addNode = function (node) {
		this.log.appendChild(node);
		this.scroll();
		return node;
	};

	Chat.prototype.addMessage = function (who, text, extraClass) {
		var row = el('div', 'lsc-msg lsc-msg-' + who + (extraClass ? ' ' + extraClass : ''));
		var bubble = el('div', 'lsc-bubble', text);
		row.appendChild(bubble);
		this.addNode(row);
		return row;
	};

	Chat.prototype.addThinking = function () {
		var row = el('div', 'lsc-msg lsc-msg-bot lsc-thinking');
		var bubble = el('div', 'lsc-bubble');
		var dots = el('span', 'lsc-dots');
		dots.setAttribute('aria-label', strings.thinking || 'Working\u2026');
		dots.innerHTML = '<span></span><span></span><span></span>';
		bubble.appendChild(dots);
		row.appendChild(bubble);
		this.addNode(row);
		return row;
	};

	Chat.prototype.ask = function () {
		var question = this.input.value.trim();
		if (question.length < 2 || this.busy) {
			this.input.focus();
			return;
		}

		var self = this;
		this.busy = true;
		this.input.value = '';
		this.send.disabled = true;
		this.addMessage('user', question);
		var thinking = this.addThinking();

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
				if (thinking.parentNode) {
					thinking.parentNode.removeChild(thinking);
				}
				var json = result.json || {};
				if (result.ok && typeof json.answer === 'string') {
					self.addAnswer(json);
				} else {
					self.addMessage('bot', json.message ? String(json.message) : (strings.error || 'Something went wrong. Please try again.'), 'lsc-msg-error');
				}
			})
			.catch(function () {
				if (thinking.parentNode) {
					thinking.parentNode.removeChild(thinking);
				}
				self.addMessage('bot', strings.error || 'Something went wrong. Please try again.', 'lsc-msg-error');
			})
			.then(function () {
				self.busy = false;
				self.send.disabled = false;
				self.input.focus();
			});
	};

	Chat.prototype.addAnswer = function (json) {
		var row = this.addMessage('bot', json.answer);
		var bubble = row.firstChild;

		// Sources.
		var sources = Array.isArray(json.sources) ? json.sources.filter(function (s) {
			return s && isSafeUrl(s.url);
		}) : [];
		if (sources.length) {
			var box = el('div', 'lsc-sources');
			box.appendChild(el('span', 'lsc-sources-label', (strings.sources || 'Sources') + ':'));
			sources.forEach(function (source) {
				var a = el('a', 'lsc-source', source.title || source.url);
				a.href = source.url;
				a.target = '_blank';
				a.rel = 'noopener noreferrer';
				box.appendChild(a);
			});
			bubble.appendChild(box);
		}

		// Live read summary.
		if (typeof json.pages_read === 'number') {
			var meta = el('div', 'lsc-meta');
			var text = format(strings.read || 'Read live from %d page(s) in %s s', json.pages_read, json.elapsed || '0');
			if (json.live === false) {
				text += ' \u00b7 ' + (strings.saved || 'A saved copy was used.');
			}
			meta.textContent = text;
			bubble.appendChild(meta);
		}

		// Feedback buttons.
		if (json.vote_token) {
			bubble.appendChild(this.makeFeedback(String(json.vote_token)));
		}
	};

	Chat.prototype.makeFeedback = function (token) {
		var self = this;
		var box = el('div', 'lsc-fb');
		box.appendChild(el('span', 'lsc-fb-q', strings.fbQuestion || 'Was this helpful?'));

		function vote(helpful) {
			var buttons = box.querySelectorAll('.lsc-fb-btn');
			for (var i = 0; i < buttons.length; i++) {
				buttons[i].disabled = true;
			}
			var done = function () {
				box.innerHTML = '';
				box.appendChild(el('span', 'lsc-fb-thanks', strings.fbThanks || 'Thanks for your feedback.'));
			};
			fetch(cfg.feedbackUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ token: token, helpful: helpful ? 1 : 0 })
			})
				.then(function (response) {
					if (response.ok) {
						done();
						return;
					}
					throw new Error('bad response');
				})
				.catch(function () {
					for (var j = 0; j < buttons.length; j++) {
						buttons[j].disabled = false;
					}
					box.appendChild(el('span', 'lsc-fb-thanks', strings.fbError || 'Could not save your feedback. Please try again.'));
				});
		}

		var yes = el('button', 'lsc-fb-btn lsc-fb-yes', strings.fbYes || 'Yes');
		yes.type = 'button';
		yes.addEventListener('click', function () {
			vote(true);
		});
		var no = el('button', 'lsc-fb-btn lsc-fb-no', strings.fbNo || 'No');
		no.type = 'button';
		no.addEventListener('click', function () {
			vote(false);
		});
		box.appendChild(yes);
		box.appendChild(no);
		return box;
	};

	function boot() {
		// Floating widget.
		var floating = document.getElementById('lsc-widget-root');
		if (floating) {
			new Chat(floating);
		}
		// Inline chat boxes from the shortcode.
		var inline = document.querySelectorAll('.lsc-inline-root[data-lsc="inline"]');
		for (var i = 0; i < inline.length; i++) {
			new Chat(inline[i]);
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
