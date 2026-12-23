/* The Help button for the testers (OYS_Feedback, class-feedback.php): ask, report, suggest – from the page they are on,
   with a screenshot if they like, and their earlier notes with our answers below. */
(function () {
	'use strict';
	var C = window.OYS_FEEDBACK;
	if (!C || document.querySelector('.oys-fb')) { return; }
	var T = C.t, shot = '', busy = false;

	function el(tag, cls, html) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (html !== undefined) { e.innerHTML = html; } return e; }
	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	var ICON = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4.5 5.5h15a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1h-8l-4.5 3.5v-3.5h-2.5a1 1 0 0 1-1-1v-9a1 1 0 0 1 1-1z"/><path d="M9.6 9.4a2.4 2.4 0 1 1 3.2 2.3c-.5.2-.8.6-.8 1.1v.4"/><path d="M12 14.9h.01"/></svg>';

	var root = el('div', 'oys-fb');
	var btn = el('button', 'oys-fb__btn', ICON + '<span>' + esc(T.button) + '</span>');
	btn.type = 'button';
	btn.setAttribute('aria-expanded', 'false');
	btn.setAttribute('aria-controls', 'oys-fb-panel');
	var panel = el('section', 'oys-fb__panel');
	panel.id = 'oys-fb-panel';
	panel.hidden = true;
	panel.setAttribute('role', 'dialog');
	panel.setAttribute('aria-labelledby', 'oys-fb-title');
	var kinds = C.kinds.map(function (k, i) {
		return '<label class="oys-fb__kind"><input type="radio" name="oys-fb-kind" value="' + esc(k[0]) + '"' + (i ? '' : ' checked') + '><span>' + esc(k[1]) + '</span></label>';
	}).join('');
	panel.innerHTML = '<div class="oys-fb__head"><h2 id="oys-fb-title">' + esc(T.title) + '</h2><button type="button" class="oys-fb__x" aria-label="' + esc(T.close) + '">×</button></div>'
		+ '<p class="oys-fb__lead">' + esc(T.lead) + '</p>'
		+ '<form class="oys-fb__form" novalidate>'
		+ '<fieldset class="oys-fb__kinds"><legend>' + esc(T.kind) + '</legend>' + kinds + '</fieldset>'
		+ '<label class="oys-fb__label" for="oys-fb-text">' + esc(T.text) + '</label>'
		+ '<textarea id="oys-fb-text" class="oys-fb__text" rows="4" maxlength="5000"></textarea>'
		+ '<div class="oys-fb__shotrow"><label class="oys-fb__file"><input type="file" accept="image/png,image/jpeg,image/webp"><span>' + esc(T.shot) + '</span></label> <small>' + esc(T.paste) + '</small></div>'
		+ '<div class="oys-fb__preview" hidden><img alt=""><button type="button" class="oys-fb__unshot">' + esc(T.remove) + '</button></div>'
		+ '<label class="oys-fb__call"><input type="checkbox" class="oys-fb__callbox"> <span>' + esc(T.call) + '</span></label>'
		+ '<input type="tel" class="oys-fb__phone" placeholder="' + esc(T.phone) + '" aria-label="' + esc(T.phone) + '" autocomplete="tel" hidden>'
		+ '<p class="oys-fb__auto">' + esc(T.auto) + '</p>'
		+ '<p class="oys-fb__msg" role="status" aria-live="polite"></p>'
		+ '<button type="submit" class="oys-fb__send">' + esc(T.send) + '</button>'
		+ '</form>'
		+ '<h3 class="oys-fb__minehead">' + esc(T.mine) + '</h3><div class="oys-fb__mine"><p class="oys-fb__none">' + esc(T.none) + '</p></div>';
	root.appendChild(btn);
	root.appendChild(panel);
	document.body.appendChild(root);
	document.body.classList.add('has-oys-fb');

	var form = panel.querySelector('form'), text = panel.querySelector('.oys-fb__text'), msg = panel.querySelector('.oys-fb__msg');
	var file = panel.querySelector('input[type=file]'), prev = panel.querySelector('.oys-fb__preview'), send = panel.querySelector('.oys-fb__send');
	var callbox = panel.querySelector('.oys-fb__callbox'), phone = panel.querySelector('.oys-fb__phone');

	function open(on) {
		panel.hidden = !on;
		btn.setAttribute('aria-expanded', on ? 'true' : 'false');
		root.classList.toggle('is-open', on);
		if (on) { load(); setTimeout(function () { text.focus(); }, 30); } else { btn.focus(); }
	}
	btn.addEventListener('click', function () { open(panel.hidden); });
	panel.querySelector('.oys-fb__x').addEventListener('click', function () { open(false); });
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !panel.hidden) { open(false); } });
	callbox.addEventListener('change', function () { phone.hidden = !callbox.checked; if (callbox.checked) { phone.focus(); } });

	// a screenshot: a file or pasted, made smaller in the browser (at most 1600 px wide, JPEG)
	function take(f) {
		if (!f || !/^image\//.test(f.type)) { return; }
		var r = new FileReader();
		r.onload = function () {
			var img = new Image();
			img.onload = function () {
				var w = Math.min(1600, img.naturalWidth), h = Math.round(img.naturalHeight * w / img.naturalWidth);
				var c = document.createElement('canvas'); c.width = w; c.height = h;
				c.getContext('2d').drawImage(img, 0, 0, w, h);
				var data = c.toDataURL('image/jpeg', 0.85);
				if (data.length * 0.75 > C.max) { msg.textContent = T.big; return; }
				shot = data;
				prev.querySelector('img').src = data;
				prev.hidden = false;
				msg.textContent = '';
			};
			img.src = r.result;
		};
		r.readAsDataURL(f);
	}
	file.addEventListener('change', function () { take(file.files && file.files[0]); file.value = ''; });
	panel.addEventListener('paste', function (e) {
		var items = (e.clipboardData && e.clipboardData.items) || [];
		for (var i = 0; i < items.length; i++) {
			if (items[i].kind === 'file' && /^image\//.test(items[i].type)) { take(items[i].getAsFile()); e.preventDefault(); return; }
		}
	});
	prev.querySelector('.oys-fb__unshot').addEventListener('click', function () { shot = ''; prev.hidden = true; prev.querySelector('img').removeAttribute('src'); });

	function api(method, body) {
		return fetch(C.api, { method: method, credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined })
			.then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw j; } return j; }); });
	}
	function list(mine) {
		var box = panel.querySelector('.oys-fb__mine');
		if (!mine || !mine.length) { box.innerHTML = '<p class="oys-fb__none">' + esc(T.none) + '</p>'; return; }
		var kind = {}; C.kinds.forEach(function (k) { kind[k[0]] = k[1]; });
		box.innerHTML = mine.map(function (m) {
			return '<article class="oys-fb__item is-' + esc(m.status) + '">'
				+ '<p class="oys-fb__meta"><span class="oys-fb__tag">' + esc(kind[m.kind] || m.kind) + '</span> <span class="oys-fb__state is-' + esc(m.status) + '">' + esc(C.state[m.status] || m.status) + '</span> <time>' + esc(m.date) + '</time></p>'
				+ '<p class="oys-fb__said">' + esc(m.text) + '</p>'
				+ (m.call ? '<p class="oys-fb__callme">' + esc(T.callme) + '</p>' : '')
				+ (m.page ? '<p class="oys-fb__where">' + esc(T.page) + ': ' + (m.url ? '<a href="' + esc(m.url) + '">' + esc(m.page) + '</a>' : esc(m.page)) + '</p>' : '')
				+ (m.answer ? '<div class="oys-fb__answer"><b>' + esc(T.answer) + '</b><p>' + esc(m.answer) + '</p></div>' : '')
				+ '</article>';
		}).join('');
	}
	function load() { api('GET').then(function (j) { list(j.mine); }).catch(function () {}); }

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		if (busy) { return; }
		if (text.value.trim().length < 2) { msg.textContent = T.empty; text.focus(); return; }
		busy = true; send.disabled = true; send.textContent = T.sending; msg.textContent = '';
		var k = panel.querySelector('input[name=oys-fb-kind]:checked');
		api('POST', {
			kind: k ? k.value : 'help', text: text.value, shot: shot,
			call: callbox.checked, phone: callbox.checked ? phone.value : '',
			url: location.href, page: document.title, screen: window.innerWidth + '×' + window.innerHeight + ' @' + (window.devicePixelRatio || 1), agent: navigator.userAgent
		}).then(function (j) {
			text.value = ''; shot = ''; prev.hidden = true; callbox.checked = false; phone.hidden = true; phone.value = '';
			msg.textContent = T.thanks;
			list(j.mine);
		}).catch(function (j) {
			msg.textContent = (j && j.message) || T.error;
		}).then(function () { busy = false; send.disabled = false; send.textContent = T.send; });
	});
}());
