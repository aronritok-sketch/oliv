/**
 * The live page of an online class (OYS_Live, HathaFlow Live): the video over LiveKit, the class chat that stays after
 * class, and for the teacher the recording of herself only and the transcript of the opening words.
 */
(function () {
	'use strict';
	var root = document.querySelector('[data-oys-live]');
	if (!root) {
		return;
	}
	var cfg = JSON.parse(root.getAttribute('data-oys-live') || '{}');
	var t = cfg.i18n || {};
	var q = function (sel) { return root.querySelector(sel); };

	function api(path, opts) {
		opts = opts || {};
		var params = new URLSearchParams(opts.query || {});
		if (cfg.b) {
			params.set('b', cfg.b);
			params.set('k', cfg.k);
		}
		var url = cfg.api + path;
		var qs = params.toString();
		if (qs) {
			url += (url.indexOf('?') < 0 ? '?' : '&') + qs;
		}
		var headers = opts.form ? {} : { 'Content-Type': 'application/json' };
		if (cfg.nonce) {
			headers['X-WP-Nonce'] = cfg.nonce;
		}
		return fetch(url, {
			method: opts.method || 'GET',
			headers: headers,
			credentials: 'same-origin',
			body: opts.form ? opts.form : (opts.body ? JSON.stringify(opts.body) : undefined)
		}).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (j) {
				if (!r.ok) {
					var err = new Error((j && j.message) || t.error);
					err.code = (j && j.code) || '';
					throw err;
				}
				return j;
			});
		});
	}

	/* ---------- Chat ---------- */

	var list = q('[data-live-messages]');
	var form = q('[data-live-form]');
	var last = 0;
	var timer = null;
	var chatReady = false; // the first load is the history: only what comes after it counts as new

	function nearBottom() {
		return list.scrollHeight - list.scrollTop - list.clientHeight < 80;
	}

	function emptyNote() {
		var e = list.querySelector('.oys-live__empty');
		var has = list.querySelector('[data-id]');
		if (!has && !e) {
			e = document.createElement('li');
			e.className = 'oys-live__empty';
			e.textContent = t.empty;
			list.appendChild(e);
		} else if (has && e) {
			e.remove();
		}
	}

	function add(m) {
		if (list.querySelector('[data-id="' + m.id + '"]')) {
			return;
		}
		var li = document.createElement('li');
		li.className = 'oys-live__msg' + (m.teacher ? ' is-teacher' : '') + (m.mine ? ' is-mine' : '');
		li.setAttribute('data-id', m.id);
		var head = document.createElement('p');
		head.className = 'oys-live__msg-head';
		var who = document.createElement('strong');
		who.textContent = m.name;
		head.appendChild(who);
		if (m.teacher) {
			var badge = document.createElement('span');
			badge.className = 'oys-live__badge';
			badge.textContent = t.teacher;
			head.appendChild(badge);
		}
		var time = document.createElement('time');
		time.textContent = m.time;
		head.appendChild(time);
		if (m.can_del) {
			var del = document.createElement('button');
			del.type = 'button';
			del.className = 'oys-live__del';
			del.textContent = t.remove;
			del.addEventListener('click', function () {
				del.disabled = true;
				api('/chat/' + m.id, { method: 'DELETE' }).then(function () { li.remove(); emptyNote(); }, function () { del.disabled = false; });
			});
			head.appendChild(del);
		}
		li.appendChild(head);
		if (m.body) {
			var body = document.createElement('p');
			body.className = 'oys-live__msg-body';
			body.textContent = m.body;
			li.appendChild(body);
		}
		if (m.image) { // a photo in the chat (Áron, 16 November)
			var a = document.createElement('a');
			a.className = 'oys-live__img';
			a.href = m.image;
			a.target = '_blank';
			a.rel = 'noopener';
			var img = document.createElement('img');
			img.src = m.image;
			img.alt = t.photo || '';
			img.loading = 'lazy';
			a.appendChild(img);
			li.appendChild(a);
		}
		list.appendChild(li);
		last = Math.max(last, m.id);
		if (chatReady && !m.mine && typeof window.oysLiveChatNew === 'function') {
			window.oysLiveChatNew(m); // in the room with the chat closed: a count on the Chat button and a short preview
		}
	}

	function poll() {
		clearTimeout(timer);
		var stick = nearBottom();
		// the teacher reading the chat on this page (visible): it counts as read in the Studio too (Olívia, 31 December: the
		// morning summary still said a chat she had answered was waiting)
		api('/chat', { query: cfg.owner && !document.hidden ? { after: last, seen: 1 } : { after: last } }).then(function (j) {
			(j.messages || []).forEach(add);
			(j.gone || []).forEach(function (id) {
				var el = list.querySelector('[data-id="' + id + '"]');
				if (el) {
					el.remove();
				}
			});
			emptyNote();
			if (stick && (j.messages || []).length) {
				list.scrollTop = list.scrollHeight;
			}
			if (j.phase) {
				cfg.phase = j.phase;
			}
			if (j.hands && typeof window.oysLiveHands === 'function') {
				window.oysLiveHands(j.hands);
			}
			if (typeof j.hand === 'boolean' && typeof window.oysLiveMyHand === 'function') {
				window.oysLiveMyHand(j.hand); // the teacher may have lowered it
			}
			if (typeof j.gen === 'number' && typeof window.oysLiveGen === 'function') {
				window.oysLiveGen(j.gen); // the class moved to a new room: everyone follows
			}
			if ('sos' in j && typeof window.oysLiveSos === 'function') {
				window.oysLiveSos(j.sos || ''); // the teacher sent everyone to the emergency link
			}
		}).catch(function () {}).then(function () {
			chatReady = true;
			next();
		});
	}

	function next() {
		var ms = document.hidden ? 30000 : (cfg.phase === 'open' ? 4000 : 15000);
		timer = setTimeout(poll, ms);
	}

	document.addEventListener('visibilitychange', function () {
		if (!document.hidden) {
			poll();
		}
	});

	if (form) {
		var area = form.querySelector('textarea');
		var grow = function () { // one line to start with, up to five as the text grows (a scroll bar only then)
			area.style.height = 'auto';
			area.style.height = Math.min(area.scrollHeight + 2, 132) + 'px';
			area.style.overflowY = area.scrollHeight + 2 > 132 ? 'auto' : 'hidden';
		};
		area.addEventListener('input', grow);
		var photo = form.querySelector('[data-live-photo]');
		var preview = form.querySelector('[data-live-preview]');
		var clearPhoto = function () {
			if (photo) {
				photo.value = '';
			}
			if (preview) {
				preview.hidden = true;
				preview.innerHTML = '';
			}
		};
		if (photo && preview) {
			photo.addEventListener('change', function () {
				var f = photo.files && photo.files[0];
				if (!f) {
					clearPhoto();
					return;
				}
				preview.innerHTML = '';
				var img = document.createElement('img');
				img.alt = '';
				img.src = URL.createObjectURL(f);
				var x = document.createElement('button');
				x.type = 'button';
				x.className = 'oys-live__preview-x';
				x.setAttribute('aria-label', t.remove || '×');
				x.textContent = '×';
				x.addEventListener('click', clearPhoto);
				preview.appendChild(img);
				preview.appendChild(x);
				preview.hidden = false;
			});
		}
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var text = area.value.trim();
			var file = photo && photo.files && photo.files[0];
			if (!text && !file) {
				area.focus();
				return;
			}
			var btn = form.querySelector('button[type="submit"]');
			btn.disabled = true;
			var req;
			if (file) {
				var fd = new FormData();
				fd.append('body', text);
				fd.append('image', file);
				req = api('/chat', { method: 'POST', form: fd });
			} else {
				req = api('/chat', { method: 'POST', body: { body: text } });
			}
			req.then(function () {
				area.value = '';
				grow();
				clearPhoto();
				list.scrollTop = list.scrollHeight;
				poll();
			}, function (err) {
				window.alert(err.message || t.error);
			}).then(function () { btn.disabled = false; area.focus(); });
		});
		area.addEventListener('keydown', function (e) {
			if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
				e.preventDefault();
				form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true }));
			}
		});
	}
	poll();

	/* ---------- After class: summary (teacher), recording ---------- */

	var sumForm = q('[data-live-summary]');
	if (sumForm) {
		sumForm.addEventListener('submit', function (e) {
			e.preventDefault();
			var note = sumForm.querySelector('[data-live-summary-note]');
			api('/summary', { method: 'POST', body: {
				summary: sumForm.querySelector('textarea').value,
				status: sumForm.querySelector('[name="published"]').checked ? 'published' : 'hidden'
			} }).then(function () { note.textContent = t.saved; }, function (err) { note.textContent = err.message || t.error; });
		});
	}

	// The recording is served by the site itself (only for the people who booked): play it in place.
	/* Áron, 14 December: „telefonon nagy kijelzőre ki tudjam tenni, meg azt meg tudjam osztani tévére” – the recording goes
	   to the TV with the device's own picker (AirPlay on Apple, Cast on Chrome / Android); the live class, which no
	   browser can send as a video file, with the phone's screen mirroring: a short guide for this device. */
	function platform() {
		var ua = navigator.userAgent || '';
		if (/iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1)) {
			return 'ios';
		}
		return /Android/.test(ua) ? 'android' : 'pc';
	}
	function castHelp() {
		var old = root.querySelector('.oys-cast');
		if (old) {
			old.remove();
		}
		var box = document.createElement('div');
		box.className = 'oys-cast';
		box.setAttribute('role', 'dialog');
		box.setAttribute('aria-label', t.castTitle || '');
		var steps = { ios: t.castIos, android: t.castAndroid, pc: t.castPc };
		var mine = platform();
		var h = document.createElement('p');
		h.className = 'oys-cast__title';
		h.textContent = t.castTitle || '';
		box.appendChild(h);
		var main = document.createElement('p');
		main.className = 'oys-cast__main';
		main.textContent = steps[mine] || '';
		box.appendChild(main);
		var more = document.createElement('details');
		var sum = document.createElement('summary');
		sum.textContent = t.castOther || '';
		more.appendChild(sum);
		['ios', 'android', 'pc'].forEach(function (k) {
			if (k !== mine && steps[k]) {
				var p = document.createElement('p');
				p.textContent = steps[k];
				more.appendChild(p);
			}
		});
		box.appendChild(more);
		var note = document.createElement('p');
		note.className = 'oys-cast__note';
		note.textContent = t.castNote || '';
		box.appendChild(note);
		var close = document.createElement('button');
		close.type = 'button';
		close.className = 'btn btn--primary btn--sm';
		close.textContent = t.close || 'OK';
		close.addEventListener('click', function () { box.remove(); });
		box.appendChild(close);
		(root.classList.contains('is-live') ? root : (q('[data-live-player]') || root)).appendChild(box);
		close.focus();
	}
	function castVideo(v) {
		if (v && v.remote && v.remote.prompt) {
			v.remote.prompt().catch(castHelp);
		} else if (v && v.webkitShowPlaybackTargetPicker) {
			try {
				v.webkitShowPlaybackTargetPicker();
			} catch (e) {
				castHelp();
			}
		} else {
			castHelp();
		}
	}

	root.querySelectorAll('[data-live-replay]').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var box = q('[data-live-player]');
			box.innerHTML = '';
			var v = document.createElement('video');
			v.controls = true;
			v.playsInline = true;
			v.preload = 'metadata';
			v.className = 'oys-live__player';
			v.setAttribute('x-webkit-airplay', 'allow'); // the AirPlay button in Safari's own controls
			v.src = btn.getAttribute('data-live-replay'); // a plain address: the TV (AirPlay, Chromecast) fetches it itself
			box.appendChild(v);
			// this device can't play this recording's format: say so, and what to do (Áron, 16 December)
			var bad = function () {
				if (box.querySelector('.oys-live__replay-err')) {
					return;
				}
				var p = document.createElement('p');
				p.className = 'oys-notice oys-live__replay-err';
				p.textContent = t.replayErr || '';
				box.appendChild(p);
			};
			v.addEventListener('error', bad);
			var codecs = btn.getAttribute('data-codecs') || '';
			if (/vp09|av01/.test(codecs) && v.canPlayType && !v.canPlayType('video/mp4; codecs="' + (/av01/.test(codecs) ? 'av01.0.05M.08' : 'vp09.00.10.08') + '"')) {
				bad();
			}
			var tv = document.createElement('button');
			tv.type = 'button';
			tv.className = 'btn btn--ghost btn--sm oys-live__tv';
			tv.textContent = t.tv || 'TV';
			tv.addEventListener('click', function () { castVideo(v); });
			box.appendChild(tv);
			v.play().catch(function () {});
		});
	});

	/* ---------- Video (LiveKit) ---------- */

	var joinBtn = q('[data-live-join]');
	if (!joinBtn) {
		return;
	}
	var lobby = q('[data-live-lobby]');
	var stage = q('[data-live-video]');
	var mainEl = q('[data-live-main]');
	var tilesEl = q('[data-live-tiles]');
	var barEl = q('[data-live-bar]');
	var noteEl = q('[data-live-note]');
	var status = q('[data-live-status]');
	var ownerBar = q('[data-live-owner]');
	var recBtn = null; // the Record button in the bar (made on going live)
	var recState = q('[data-live-rec-state]');
	var introEl = q('[data-live-intro]');
	var LK = null;
	root.classList.toggle('is-owner', !!cfg.owner);

	/* ---------- The room's look ----------
	   Áron, 15 December: „a live-ba a front-end nagyon gyatra … túl sok információ … minden gomb egyforma … a
	   legmodernebb ilyen szoftvereket nézd meg … nagyon profi, nagyon szép, könnyen használható”. Like Google Meet and
	   LiveKit Meet: a slim top bar (live, the class, the time left, how many are in, full screen), the picture as big as
	   it gets, one row of round buttons with short names (the state in the colour: red = off), Leave apart in red, the
	   chat in a panel that opens with its button (a count and a short preview when something comes), everything else
	   under „More”. The teacher's recording and music have their own buttons, the music its own panel. */
	var ICON = {
		mic: '<path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><path d="M12 19v3"/>',
		micOff: '<path d="m2 2 20 20"/><path d="M18.9 13.2A7 7 0 0 0 19 12v-2"/><path d="M5 10v2a7 7 0 0 0 12 5"/><path d="M15 9.3V5a3 3 0 0 0-5.7-1.3"/><path d="M9 9v3a3 3 0 0 0 5.1 2.1"/><path d="M12 19v3"/>',
		cam: '<path d="m16 13 5.2 3.5a.5.5 0 0 0 .8-.4V7.9a.5.5 0 0 0-.8-.4L16 10.5"/><rect x="2" y="6" width="14" height="12" rx="2"/>',
		camOff: '<path d="m2 2 20 20"/><path d="M10.7 6H14a2 2 0 0 1 2 2v2.5l5.2-3a.5.5 0 0 1 .8.4v8.3"/><path d="M16 16a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h2"/>',
		hand: '<path d="M18 11V6a2 2 0 0 0-4 0"/><path d="M14 10V4a2 2 0 0 0-4 0v2"/><path d="M10 10.5V6a2 2 0 0 0-4 0v8"/><path d="M18 8a2 2 0 1 1 4 0v6a8 8 0 0 1-8 8h-2c-2.8 0-4.5-.9-6-2.3l-3.6-3.6a2 2 0 0 1 2.8-2.8L7 15"/>',
		chat: '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>',
		more: '<circle cx="5" cy="12" r="1.6" fill="currentColor" stroke="none"/><circle cx="12" cy="12" r="1.6" fill="currentColor" stroke="none"/><circle cx="19" cy="12" r="1.6" fill="currentColor" stroke="none"/>',
		leave: '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
		full: '<path d="M8 3H5a2 2 0 0 0-2 2v3"/><path d="M21 8V5a2 2 0 0 0-2-2h-3"/><path d="M3 16v3a2 2 0 0 0 2 2h3"/><path d="M16 21h3a2 2 0 0 0 2-2v-3"/>',
		fullExit: '<path d="M8 3v3a2 2 0 0 1-2 2H3"/><path d="M21 8h-3a2 2 0 0 1-2-2V3"/><path d="M3 16h3a2 2 0 0 1 2 2v3"/><path d="M16 21v-3a2 2 0 0 1 2-2h3"/>',
		tv: '<path d="M2 8V6a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-6"/><path d="M2 12a9 9 0 0 1 8 8"/><path d="M2 16a5 5 0 0 1 4 4"/><path d="M2 20h.01"/>',
		music: '<path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/>',
		people: '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9"/><path d="M16 3.1a4 4 0 0 1 0 7.8"/>',
		devices: '<path d="M4 21v-7"/><path d="M4 10V3"/><path d="M12 21v-9"/><path d="M12 8V3"/><path d="M20 21v-5"/><path d="M20 12V3"/><path d="M1 14h6"/><path d="M9 8h6"/><path d="M17 16h6"/>',
		close: '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
		rec: '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="4" fill="currentColor" stroke="none"/>',
		stop: '<rect x="6" y="6" width="12" height="12" rx="2" fill="currentColor" stroke="none"/>',
		play: '<path d="M7 4.5v15a1 1 0 0 0 1.5.86l12-7.5a1 1 0 0 0 0-1.72l-12-7.5A1 1 0 0 0 7 4.5Z" fill="currentColor" stroke="none"/>',
		pause: '<rect x="6" y="4" width="4" height="16" rx="1.2" fill="currentColor" stroke="none"/><rect x="14" y="4" width="4" height="16" rx="1.2" fill="currentColor" stroke="none"/>',
		prev: '<path d="M18 5.5v13a1 1 0 0 1-1.55.83L7 13a1.2 1.2 0 0 1 0-2l9.45-6.33A1 1 0 0 1 18 5.5Z" fill="currentColor" stroke="none"/><path d="M5 5v14"/>',
		next: '<path d="M6 5.5v13a1 1 0 0 0 1.55.83L17 13a1.2 1.2 0 0 0 0-2L7.55 4.67A1 1 0 0 0 6 5.5Z" fill="currentColor" stroke="none"/><path d="M19 5v14"/>',
		muteAll: '<path d="M11 5 6 9H2v6h4l5 4V5Z"/><path d="m22 9-6 6"/><path d="m16 9 6 6"/>',
		end: '<path d="M12 2v10"/><path d="M18.4 6.6a9 9 0 1 1-12.8 0"/>',
		refresh: '<path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/>',
		sos: '<path d="M12 9v4"/><path d="M12 17h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/>'
	};
	function svg(name) {
		return '<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' + (ICON[name] || '') + '</svg>';
	}
	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) {
			e.className = cls;
		}
		if (text) {
			e.textContent = text;
		}
		return e;
	}

	// panels over the room (More, Camera and microphone, Music): one open at a time, Esc or a tap elsewhere closes it
	var pops = [];
	function popover(cls, title) {
		var p = el('div', 'oys-live__pop ' + cls);
		p.hidden = true;
		p.setAttribute('role', 'dialog');
		p.setAttribute('aria-label', title || '');
		var h = el('div', 'oys-live__pop-head');
		h.appendChild(el('p', 'oys-live__pop-title', title));
		var x = el('button', 'oys-live__x');
		x.type = 'button';
		x.setAttribute('aria-label', t.close || '×');
		x.innerHTML = svg('close');
		x.addEventListener('click', closePops);
		h.appendChild(x);
		p.appendChild(h);
		stage.appendChild(p);
		pops.push(p);
		return p;
	}
	function closePops() {
		pops.forEach(function (p) { p.hidden = true; });
		root.querySelectorAll('.oys-live__btn.is-open').forEach(function (b) {
			b.classList.remove('is-open');
			b.setAttribute('aria-expanded', 'false');
		});
	}
	function togglePop(p, btn) {
		var open = p.hidden;
		closePops();
		if (open) {
			p.hidden = false;
			if (btn) {
				btn.classList.add('is-open');
				btn.setAttribute('aria-expanded', 'true');
			}
			var first = p.querySelector('.oys-live__mi:not([hidden]), select, input, .btn');
			if (first && first.focus && !window.matchMedia('(pointer: coarse)').matches) {
				first.focus();
			}
		}
	}
	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') {
			closePops();
		}
	});
	document.addEventListener('click', function (e) {
		// (a button drawn anew by its own click – the music list – is no longer on the page: not a click outside)
		if (!root.classList.contains('is-live') || !e.target.closest || !e.target.isConnected || e.target.closest('.oys-live__pop, .oys-live__btn.is-open')) {
			return;
		}
		closePops();
	});

	// the row of buttons: the main ones in the middle, Leave (and the teacher's End) apart on the right
	var dockMain = null;
	var dockSide = null;
	function dock() {
		barEl.innerHTML = '';
		dockMain = el('div', 'oys-live__dock');
		dockSide = el('div', 'oys-live__dock oys-live__dock--side');
		barEl.appendChild(dockMain);
		barEl.appendChild(dockSide);
	}
	function setBtn(b, label, ico, aria) {
		b.querySelector('.oys-live__lbl').textContent = label;
		if (ico) {
			b.querySelector('.oys-live__ico').innerHTML = svg(ico);
		}
		b.setAttribute('aria-label', aria || label);
		b.title = aria || label;
	}

	// the menu under „More”
	var menu = null;
	function menuItem(label, ico, onClick, cls) {
		var b = el('button', 'oys-live__mi ' + (cls || ''));
		b.type = 'button';
		b.innerHTML = svg(ico) + '<span></span>';
		b.querySelector('span').textContent = label;
		b.addEventListener('click', function () {
			closePops();
			onClick();
		});
		menu.appendChild(b);
		return b;
	}

	// over the picture, top middle: the short notes (a raised hand, reconnecting), the teacher's next step, the saved recording
	var topEl = el('div', 'oys-live__top');
	stage.appendChild(topEl);
	topEl.appendChild(noteEl);
	if (cfg.owner && lobby && policyBlocks()) { // say it before she tries: the browser will not even ask
		var warn = document.createElement('p');
		warn.className = 'oys-live__warn';
		warn.textContent = t.blocked;
		lobby.insertBefore(warn, lobby.firstChild);
	}
	var lkP = null;
	var room = null;
	var join = null;
	var timers = [];
	var hands = {};
	var myHand = false;
	var handAt = 0; // a tap on the hand button wins over a poll that was already on its way

	function loadLK() {
		if (window.LivekitClient) {
			return Promise.resolve(window.LivekitClient);
		}
		if (!lkP) {
			lkP = new Promise(function (ok, no) {
				var s = document.createElement('script');
				s.src = cfg.lk;
				s.async = true;
				s.onload = function () { window.LivekitClient ? ok(window.LivekitClient) : no(new Error(t.error)); };
				s.onerror = function () { lkP = null; no(new Error(t.error)); };
				document.head.appendChild(s);
			});
		}
		return lkP;
	}

	// Before the room opens: a countdown (days, hours, minutes, seconds), then the button (Áron, 16 November: the waiting room).
	var opensAt = cfg.opens - (cfg.owner ? 3600000 : 0);
	var countEl = q('[data-live-count]');
	var lastLabel = '';
	function pad(n) {
		return ('0' + n).slice(-2);
	}
	function tick() {
		var left = opensAt - Date.now();
		if (left <= 0) {
			joinBtn.disabled = false;
			if (lobby) {
				lobby.classList.add('is-open');
			}
			if (countEl) {
				countEl.hidden = true;
			}
			if (cfg.phase === 'before') {
				cfg.phase = 'open';
				status.textContent = t.openNow;
			}
			return;
		}
		var sec = Math.floor(left / 1000);
		var d = Math.floor(sec / 86400), h = Math.floor(sec % 86400 / 3600), m = Math.floor(sec % 3600 / 60), s = sec % 60;
		if (countEl) {
			var set = function (u, v) { var el = countEl.querySelector('[data-u="' + u + '"]'); if (el) { el.textContent = v; } };
			set('d', d);
			set('h', pad(h));
			set('m', pad(m));
			set('s', pad(s));
			countEl.classList.toggle('no-days', d === 0);
		}
		// for screen readers and as the line above the clock: once a minute, in words
		var u = t.units || ['%d days', '%d hours', '%d minutes'];
		var words = d ? u[0].replace('%d', d) + ' ' + u[1].replace('%d', h) : (h ? u[1].replace('%d', h) + ' ' + u[2].replace('%d', m) : u[2].replace('%d', Math.max(1, Math.ceil(sec / 60))));
		var label = (t.opensIn || '%s').replace('%s', words);
		if (label !== lastLabel) {
			status.textContent = label;
			lastLabel = label;
		}
		setTimeout(tick, 1000);
	}
	if (cfg.phase === 'before') {
		tick();
	}

	function at(ms, fn) {
		timers.push(setTimeout(fn, Math.max(0, ms - Date.now())));
	}

	function note(text, ms) {
		noteEl.textContent = text || '';
		noteEl.hidden = !text;
		if (text && ms) {
			timers.push(setTimeout(function () { if (noteEl.textContent === text) { noteEl.hidden = true; } }, ms));
		}
	}

	function isTeacher(p) {
		return !!p && (String(p.identity || '').indexOf('teacher-') === 0);
	}

	function button(label, cls, onClick, ico, side) {
		var b = el('button', 'oys-live__btn ' + (cls || ''));
		b.type = 'button';
		b.innerHTML = '<span class="oys-live__ico"></span><span class="oys-live__lbl"></span>';
		setBtn(b, label, ico || 'more');
		b.addEventListener('click', onClick);
		(side ? dockSide : dockMain).appendChild(b);
		return b;
	}

	/* Tiles: the teacher big for the students (and her own picture for her); the students in a grid – for the teacher, and in a
	   class where cameras may be on, for each other too. */

	function tileFor(p, local) {
		var id = 'oys-tile-' + p.identity.replace(/[^a-z0-9_-]/gi, '');
		var el = document.getElementById(id);
		if (!el) {
			el = document.createElement('figure');
			el.id = id;
			el.className = 'oys-live__tile';
			var cap = document.createElement('figcaption');
			cap.textContent = local ? t.you : (p.name || p.identity);
			el.appendChild(cap);
			var hand = document.createElement(cfg.owner ? 'button' : 'span');
			hand.className = 'oys-live__hand';
			hand.textContent = '✋';
			hand.hidden = !hands[p.identity];
			if (cfg.owner) { // the teacher lowers a hand with a tap
				hand.type = 'button';
				hand.title = t.handLower || '';
				hand.setAttribute('aria-label', (t.handLower || '') + ' – ' + (p.name || p.identity));
				hand.addEventListener('click', function () {
					setHand(p.identity, false);
					api('/hand', { method: 'POST', body: { up: false, identity: p.identity } }).catch(function () {});
				});
			}
			el.appendChild(hand);
		}
		return el;
	}

	function placeFor(p, local) {
		if (isTeacher(p)) {
			return mainEl; // the teacher is always the big picture (for herself: her own preview)
		}
		return tilesEl;
	}

	function attachVideo(track, p, local) {
		var el = tileFor(p, local);
		var place = placeFor(p, local);
		if (el.parentNode !== place) {
			place.appendChild(el);
		}
		var old = el.querySelector('video');
		if (old) {
			old.remove();
		}
		var v = track.attach();
		v.muted = true;
		v.playsInline = true;
		if (local) {
			v.classList.add('is-mirror');
		}
		el.insertBefore(v, el.firstChild);
		el.classList.add('has-video');
	}

	/* Áron, 16 December: „ha … kikapcsolom, utána nem kapcsol vissza” – turning the camera off only mutes it in LiveKit (the
	   same track; it is not published again), so turning it on brings no LocalTrackPublished: one's own picture, taken
	   away when it went off, is put back here when the camera is on again (and LiveKit has started it anew). */
	function selfVideo() {
		if (!room || !LK) {
			return;
		}
		var lp = room.localParticipant;
		var pub = lp.getTrackPublication ? lp.getTrackPublication(LK.Track.Source.Camera) : null;
		if (!lp.isCameraEnabled || !pub || !pub.track || pub.isMuted) {
			return;
		}
		var el = document.getElementById('oys-tile-' + lp.identity.replace(/[^a-z0-9_-]/gi, ''));
		if (!el || !el.querySelector('video')) {
			attachVideo(pub.track, lp, true);
		}
	}

	function detachVideo(p) {
		var el = document.getElementById('oys-tile-' + p.identity.replace(/[^a-z0-9_-]/gi, ''));
		if (el) {
			var v = el.querySelector('video');
			if (v) {
				v.remove();
			}
			el.classList.remove('has-video');
		}
	}

	/* Áron, 14 December: „hogyha a résztvevők közül valaki beszélni akar … az kerüljön a sor elejére, meg hogyha bekapcsolják
	   a kamerát, akkor is” – a raised hand first, then who spoke in the last seconds, then cameras on, then the rest; one's
	   own picture last. Only the order changes (CSS order), the videos keep playing. */
	var spoke = {};
	function orderTiles() {
		if (!room || !tilesEl) {
			return;
		}
		var now = Date.now();
		Array.prototype.forEach.call(tilesEl.children, function (el) {
			var id = el.id.replace(/^oys-tile-/, '');
			var p = null;
			room.remoteParticipants.forEach(function (x) {
				if (x.identity.replace(/[^a-z0-9_-]/gi, '') === id) {
					p = x;
				}
			});
			var score = 0;
			if (!p) {
				score = -1; // one's own picture
			} else {
				score += hands[p.identity] ? 8 : 0;
				score += p.isSpeaking || now - (spoke[p.identity] || 0) < 8000 ? 4 : 0;
				score += p.isCameraEnabled ? 2 : 0;
			}
			el.style.order = String(-score);
			el.classList.toggle('is-speaking', !!(p && p.isSpeaking));
		});
	}

	function ensureTile(p, local) {
		var el = tileFor(p, local);
		var place = placeFor(p, local);
		if (el.parentNode !== place) {
			place.appendChild(el);
		}
	}

	function removeTile(p) {
		var el = document.getElementById('oys-tile-' + p.identity.replace(/[^a-z0-9_-]/gi, ''));
		if (el) {
			el.remove();
		}
	}

	function refresh() {
		if (!room) {
			return;
		}
		var teacherHere = cfg.owner || Array.from(room.remoteParticipants.values()).some(isTeacher);
		mainEl.classList.toggle('is-waiting', !teacherHere);
		mainEl.setAttribute('data-waiting', teacherHere ? '' : t.waiting);
		if (head) {
			var people = head.querySelector('.oys-live__people');
			if (!people) {
				people = el('span', 'oys-live__people');
				head.insertBefore(people, fsBtn);
			}
			var n = room.remoteParticipants.size + 1;
			people.innerHTML = svg('people') + '<b></b>';
			people.querySelector('b').textContent = String(n);
			people.title = (t.people || '%d').replace('%d', n);
			people.setAttribute('aria-label', people.title);
		}
	}

	// the teacher's chat poll brings the raised hands: { identity: name }
	window.oysLiveHands = function (list) {
		Object.keys(hands).forEach(function (id) {
			if (hands[id] && !(id in list)) {
				setHand(id, false);
			}
		});
		Object.keys(list).forEach(function (id) {
			if (!hands[id]) {
				setHand(id, true, list[id]);
			}
		});
	};

	function setHand(identity, up, name) {
		hands[identity] = up;
		var el = document.getElementById('oys-tile-' + identity.replace(/[^a-z0-9_-]/gi, ''));
		if (el) {
			el.querySelector('.oys-live__hand').hidden = !up;
		}
		orderTiles();
		if (cfg.owner && up) {
			note((t.handUp || '%s').replace('%s', name || identity), 8000);
		}
	}

	/* Recording: the teacher's own camera and microphone, in her browser, uploaded in pieces while she teaches. */

	var rec = { on: false, recorder: null, id: '', seq: 0, queue: [], busy: false, started: 0, wanted: false };

	function recMime() {
		// Áron, 16 December („nem tölt be iPhone-ról”): H.264 + AAC first, by its full names too (every iPhone plays it); a
		// plain „video/mp4” lets Chrome pick VP9 + Opus, which an iPhone may not play
		var list = ['video/mp4;codecs=avc1.64001F,mp4a.40.2', 'video/mp4;codecs=avc1.4D401F,mp4a.40.2', 'video/mp4;codecs=avc1.42E01F,mp4a.40.2', 'video/mp4;codecs=avc1,mp4a.40.2', 'video/mp4;codecs=avc1.42E01F,opus', 'video/mp4;codecs=avc1,opus', 'video/mp4', 'video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm'];
		for (var i = 0; i < list.length; i++) {
			if (window.MediaRecorder && MediaRecorder.isTypeSupported(list[i])) {
				return list[i];
			}
		}
		return '';
	}

	function setRec(on, text) {
		if (text && text !== t.recUp) {
			note(text, 12000); // why it did not start
			text = '';
		}
		if (recState) {
			recState.textContent = text || (on ? 'REC' : '');
			recState.title = on ? t.recOn : text;
			recState.hidden = !on && !text;
			recState.className = on ? 'oys-live__rec is-on' : 'oys-live__rec';
		}
		if (recBtn) {
			setBtn(recBtn, t.recShort, on ? 'stop' : 'rec', on ? t.recStop : t.recStart);
			recBtn.classList.toggle('is-recording', on);
			recBtn.classList.toggle('is-go', !on && !rec.started); // the first thing to press once everyone is in
		}
	}

	// Áron, 30 December („erre legyen mindig valami backup”): every piece is kept in the browser until the server has it
	// (rec-safe.js), and sent in slices of at most 2 MB – a server's upload limit can be small, and the server just
	// appends them. A piece the server keeps refusing is tried again, slower and slower, never dropped.
	var safe = window.OYSRecSafe || { key: function (a, b, c) { return a + '|' + b + '|' + c; }, put: function () {}, del: function () {}, send: null, flush: function () { return Promise.resolve(0); } };

	function pushPieces(q, id, blob) {
		var max = 2097152;
		for (var off = 0; off < blob.size; off += max) {
			var item = { id: id, seq: q.seq++, blob: blob.slice(off, Math.min(blob.size, off + max)), api: cfg.api };
			item.k = safe.key(cfg.api, id, item.seq);
			q.queue.push(item);
			safe.put(item);
		}
	}

	// the recording's last piece: the server closes the recording after it (false: none waiting – close it now)
	function markLast(q, id, seconds) {
		for (var i = q.queue.length - 1; i >= 0; i--) {
			if (q.queue[i].id === id) {
				q.queue[i].last = true;
				q.queue[i].seconds = seconds;
				safe.put(q.queue[i]);
				return true;
			}
		}
		return false;
	}

	function sendPiece(item) {
		if (safe.send) {
			return safe.send(item, cfg.nonce, false);
		}
		var headers = { 'Content-Type': 'application/octet-stream' };
		if (cfg.nonce) {
			headers['X-WP-Nonce'] = cfg.nonce;
		}
		return fetch(cfg.api + '/rec/' + item.id + '/chunk?seq=' + item.seq, { method: 'POST', headers: headers, credentials: 'same-origin', body: item.blob }).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (j) {
				if (!r.ok && !(j && j.data && typeof j.data.seq === 'number' && j.data.seq > item.seq)) {
					throw new Error('upload');
				}
			});
		});
	}

	function upload(q) {
		q = q || rec;
		if (q.busy || !q.queue.length) {
			return;
		}
		q.busy = true;
		var item = q.queue[0];
		function done() {
			q.queue.shift();
			q.busy = false;
			q.fails = 0;
			item.done = true;
			safe.del(item.k);
			if (item.last) {
				api('/rec/' + item.id + '/stop', { method: 'POST', body: { seconds: item.seconds } }).then(function (j) {
					if (q === rec) {
						recChoices(item.id, j);
					}
				}, function () {});
				if (q === rec && !rec.on) {
					setRec(false);
				}
			}
			upload(q);
		}
		sendPiece(item).then(done, function (e) {
			if (e && e.gone) {
				done(); // the recording is not on the server any more (a test room started afresh)
				return;
			}
			q.busy = false;
			q.fails = (q.fails || 0) + 1;
			timers.push(setTimeout(function () { upload(q); }, Math.min(30000, 4000 * q.fails))); // the same piece again
		});
	}

	// pieces kept from before (the page was closed or the connection dropped before they went up): now
	function flushKept() {
		if (!cfg.owner || !cfg.nonce) {
			return;
		}
		safe.flush(cfg.nonce, function (it) {
			return (rec.id && it.id === rec.id) || (bak.id && it.id === bak.id) || rec.queue.concat(bak.queue).some(function (x) { return x.k === it.k; });
		});
	}

	/* Why the camera or microphone did not start: the site's server forbids them (Permissions-Policy), the browser
	   was told no, there is none, or another program holds the camera. */
	/* Áron, 14 December: „a leállítása után tudja kiválasztani, hogy lementi a gépére, vagy automatikusan drive-ra mentődik,
	   vagy ahogy be van állítva alapból” – after a recording is saved, the teacher's bar offers her computer and the Drive
	   (or says it is on its way to the Drive, when that is the setting). */
	function recChoices(id, j) {
		if (!cfg.owner || !j || !j.finished) {
			return;
		}
		var box = topEl.querySelector('.oys-live__saved');
		if (!box) {
			box = el('div', 'oys-live__saved');
			topEl.appendChild(box);
		}
		box.innerHTML = '';
		var auto = j.after === 'drive' && j.canDrive;
		var p = document.createElement('span');
		p.textContent = auto ? t.recDriveAuto : t.recSaved;
		box.appendChild(p);
		var a = document.createElement('a');
		a.className = 'btn btn--ghost btn--sm';
		a.href = j.download;
		a.setAttribute('download', '');
		a.textContent = t.saveMine;
		box.appendChild(a);
		if (j.canDrive && !auto && j.drive !== 'done' && j.drive !== 'queued') {
			var d = document.createElement('button');
			d.type = 'button';
			d.className = 'btn btn--ghost btn--sm';
			d.textContent = t.saveDrive;
			d.addEventListener('click', function () {
				d.disabled = true;
				api('/rec/' + id + '/drive', { method: 'POST' }).then(function () {
					d.textContent = t.driveQueued;
				}, function (err) {
					d.disabled = false;
					note(err.message, 8000);
				});
			});
			box.appendChild(d);
		}
		var ok = document.createElement('button');
		ok.type = 'button';
		ok.className = 'btn btn--ghost btn--sm';
		ok.textContent = auto ? 'OK' : t.keepHere;
		ok.addEventListener('click', function () { box.remove(); });
		box.appendChild(ok);
	}
	// after the class: „Save to the Drive” next to each recording
	root.addEventListener('click', function (e) {
		var b = e.target.closest ? e.target.closest('[data-live-drive]') : null;
		if (!b) {
			return;
		}
		b.disabled = true;
		api('/rec/' + b.getAttribute('data-live-drive') + '/drive', { method: 'POST' }).then(function () {
			b.textContent = t.driveQueued;
		}, function (err) {
			b.disabled = false;
			b.textContent = err.message;
		});
	});

	function policyBlocks() {
		var pp = document.permissionsPolicy || document.featurePolicy;
		try {
			return !!(pp && pp.allowsFeature && (!pp.allowsFeature('camera') || !pp.allowsFeature('microphone')));
		} catch (e) {
			return false;
		}
	}

	function deviceError(err) {
		if (policyBlocks()) {
			return t.blocked;
		}
		var kind = LK && LK.MediaDeviceFailure && LK.MediaDeviceFailure.getFailure ? LK.MediaDeviceFailure.getFailure(err) : '';
		var name = (err && err.name) || '';
		if (kind === 'PermissionDenied' || name === 'NotAllowedError' || name === 'SecurityError') {
			return t.denied;
		}
		if (kind === 'NotFound' || name === 'NotFoundError' || name === 'OverconstrainedError') {
			return t.notFound;
		}
		if (kind === 'DeviceInUse' || name === 'NotReadableError' || name === 'AbortError') {
			return t.inUse;
		}
		return t.noDevice;
	}

	/* Áron, 14 December: „A zenét … fejleszd bele” – music for the class. The teacher picks music files on her computer;
	   they play through the browser's own mixer, not through the microphone (its speech filters would cut the music), and
	   go to the participants as a separate clean stereo track with its own volume, and into the recording. She hears it in
	   the room at a volume of her own. */
	var music = { files: [], i: 0, el: null, ctx: null, bus: null, send: null, monitor: null, dest: null, pub: null, publishing: false };
	var musicBox = q('[data-live-music]');
	var musicBtn = null;
	var musicPop = null;
	if (cfg.owner && musicBox) {
		musicPop = popover('oys-live__musicpop', t.music);
		musicPop.appendChild(musicBox);
	}
	function musicCtx() {
		if (!music.ctx) {
			var AC = window.AudioContext || window.webkitAudioContext;
			if (!AC) {
				return null;
			}
			try {
				music.ctx = new AC();
				music.bus = music.ctx.createGain();
				music.send = music.ctx.createGain();
				music.monitor = music.ctx.createGain();
				music.dest = music.ctx.createMediaStreamDestination();
				music.bus.connect(music.send);
				music.bus.connect(music.monitor);
				music.send.connect(music.dest);
				music.monitor.connect(music.ctx.destination);
				music.send.gain.value = 0.7;
				music.monitor.gain.value = 0.6;
				// the recording's sound goes through this mixer when music played before it started: if the mixer stops (the
				// headphones or the speaker changed), it is woken; if it stays asleep, a new part records the microphone itself
				music.ctx.onstatechange = function () {
					if (!rec.on || !rec.mix || music.ctx.state === 'running') {
						return;
					}
					music.ctx.resume().catch(function () {});
					setTimeout(function () {
						if (rec.on && rec.mix && music.ctx.state !== 'running') {
							recNewPart();
						}
					}, 3000);
				};
			} catch (e) {
				music.ctx = null;
				return null;
			}
		}
		if (music.ctx.state === 'suspended') {
			music.ctx.resume().catch(function () {});
		}
		return music.ctx;
	}
	function musicPublish() {
		if (!room || music.pub || music.publishing || !music.dest) {
			return;
		}
		var track = music.dest.stream.getAudioTracks()[0];
		if (!track) {
			return;
		}
		music.publishing = true;
		var preset = LK.AudioPresets && LK.AudioPresets.musicHighQualityStereo ? LK.AudioPresets.musicHighQualityStereo : { maxBitrate: 128000 };
		room.localParticipant.publishTrack(track, { name: 'music', source: LK.Track.Source.ScreenShareAudio, audioPreset: preset, dtx: false, forceStereo: true }).then(function (pub) {
			music.pub = pub;
			music.publishing = false;
		}, function () {
			music.publishing = false;
			note(t.musicFail, 8000);
		});
	}
	function musicStop() {
		if (music.el) {
			music.el.pause();
		}
		music.pub = null;
		music.publishing = false;
		musicSync();
	}
	function musicLoad(i) {
		if (!music.files.length) {
			return;
		}
		music.i = (i + music.files.length) % music.files.length;
		if (music.el.src) {
			URL.revokeObjectURL(music.el.src);
		}
		music.el.src = URL.createObjectURL(music.files[music.i]);
	}
	function musicWire() {
		if (!musicCtx()) {
			return false;
		}
		if (!music.src) {
			try {
				music.src = music.ctx.createMediaElementSource(music.el);
				music.src.connect(music.bus);
			} catch (e) {
				return false;
			}
		}
		return true;
	}
	function musicPlay() {
		if (!musicWire()) {
			note(t.musicNoSup, 8000);
			return;
		}
		musicPublish();
		music.el.play().then(musicSync, function () { note(t.musicFail, 8000); musicSync(); });
	}
	function musicSync() {
		if (!musicBox) {
			return;
		}
		var has = music.files.length > 0;
		var playing = music.el && !music.el.paused;
		var play = musicBox.querySelector('[data-live-music-play]');
		musicBox.querySelector('[data-live-music-ctl]').hidden = !has;
		musicBox.querySelector('[data-live-music-seekrow]').hidden = !has;
		play.innerHTML = svg(playing ? 'pause' : 'play');
		play.setAttribute('aria-label', playing ? t.musicPause : t.musicPlay);
		play.title = playing ? t.musicPause : t.musicPlay;
		play.classList.toggle('is-on', playing);
		musicBox.querySelector('[data-live-music-next]').disabled = music.files.length < 2;
		musicTime();
		musicBox.querySelectorAll('[data-live-music-vols]').forEach(function (el) { el.hidden = !has; });
		var now = musicBox.querySelector('[data-live-music-now]');
		now.textContent = has ? (music.i + 1) + '/' + music.files.length + ' · ' + music.files[music.i].name.replace(/\.[a-z0-9]+$/i, '') : '';
		musicListDraw(playing);
		if (musicBtn) {
			musicBtn.classList.toggle('is-on', !!playing);
		}
	}
	function musicListDraw(playing) {
		var list = musicBox.querySelector('[data-live-music-list]');
		var pick = musicBox.querySelector('.oys-live__music-pick');
		if (pick && pick.firstChild && pick.firstChild.nodeType === 3) {
			pick.firstChild.nodeValue = '♫ ' + (music.files.length ? t.musicAdd : t.musicPick);
		}
		if (!list) {
			return;
		}
		list.hidden = music.files.length < 1;
		list.innerHTML = '';
		music.files.forEach(function (f, i) {
			var li = document.createElement('li');
			li.className = i === music.i ? (playing ? 'is-now is-playing' : 'is-now') : '';
			var name = f.name.replace(/\.[a-z0-9]+$/i, '');
			var b = function (act, label, text, cls) {
				var x = document.createElement('button');
				x.type = 'button';
				x.className = cls || 'oys-live__mi';
				x.setAttribute('data-act', act);
				x.setAttribute('data-i', String(i));
				x.setAttribute('aria-label', label);
				x.title = label;
				x.textContent = text;
				return x;
			};
			li.appendChild(b('play', t.musicThis + ': ' + name, (i + 1) + '. ' + name, 'oys-live__mtrack'));
			var up = b('up', t.musicUp, '↑');
			up.disabled = i === 0;
			var down = b('down', t.musicDown, '↓');
			down.disabled = i === music.files.length - 1;
			li.appendChild(up);
			li.appendChild(down);
			li.appendChild(b('del', t.musicDel + ': ' + name, '✕'));
			list.appendChild(li);
		});
	}
	// the timeline: where the song is, how long it is; dragging it jumps there (the participants hear it from there too)
	function mmss(s) {
		s = Math.max(0, Math.floor(+s || 0));
		return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
	}
	function musicTime() {
		if (!musicBox || !music.el) {
			return;
		}
		var seek = musicBox.querySelector('[data-live-music-seek]');
		var d = isFinite(music.el.duration) ? music.el.duration : 0;
		if (!music.dragging) {
			seek.max = d ? d.toFixed(1) : '0';
			seek.value = String(music.el.currentTime || 0);
		}
		var at = music.dragging ? +seek.value : music.el.currentTime;
		musicBox.querySelector('[data-live-music-at]').textContent = mmss(at);
		musicBox.querySelector('[data-live-music-len]').textContent = mmss(d);
		seek.style.setProperty('--p', d ? Math.min(100, 100 * at / d).toFixed(2) + '%' : '0%');
		seek.setAttribute('aria-valuetext', mmss(at) + ' / ' + mmss(d));
	}
	if (cfg.owner && musicBox) {
		music.el = new Audio();
		music.el.preload = 'auto';
		['timeupdate', 'loadedmetadata', 'durationchange', 'seeked', 'emptied'].forEach(function (ev) {
			music.el.addEventListener(ev, musicTime);
		});
		var seekIn = musicBox.querySelector('[data-live-music-seek]');
		seekIn.addEventListener('input', function () {
			music.dragging = true;
			if (isFinite(music.el.duration)) {
				music.el.currentTime = +seekIn.value;
			}
			musicTime();
		});
		seekIn.addEventListener('change', function () {
			music.dragging = false;
			if (isFinite(music.el.duration)) {
				music.el.currentTime = +seekIn.value;
			}
			musicTime();
		});
		['prev', 'stop', 'next'].forEach(function (k) {
			musicBox.querySelector('[data-live-music-' + k + ']').innerHTML = svg(k);
		});
		musicBox.querySelector('[data-live-music-prev]').addEventListener('click', function () {
			// past the first seconds: this song from the start; else the previous one
			if (music.el.currentTime > 3 || music.files.length < 2) {
				music.el.currentTime = 0;
			} else {
				var was = !music.el.paused;
				musicLoad(music.i - 1);
				if (was) {
					musicPlay();
				}
			}
			musicSync();
		});
		musicBox.querySelector('[data-live-music-stop]').addEventListener('click', function () {
			music.el.pause();
			try {
				music.el.currentTime = 0;
			} catch (e) { /* nothing loaded */ }
			musicSync();
		});
		// Áron, 16 December (the first class: the relaxation music started again when it ended): the next song if there is
		// one; after the last (or the only) song the music stops, at the start of the list, ready for ▶
		music.el.addEventListener('ended', function () {
			if (music.i < music.files.length - 1) {
				musicLoad(music.i + 1);
				musicPlay();
				return;
			}
			musicLoad(0);
			musicSync();
		});
		music.el.addEventListener('pause', musicSync);
		music.el.addEventListener('play', musicSync);
		musicBox.querySelector('[data-live-music-files]').addEventListener('change', function (e) {
			var files = Array.prototype.filter.call(e.target.files || [], function (f) { return /^audio\//.test(f.type) || /\.(mp3|m4a|aac|wav|ogg|oga|flac|opus|webm)$/i.test(f.name); });
			if (!files.length) {
				return;
			}
			// Áron, 30 December („lehessen többet berakni”): the songs chosen now go after the ones already on the list (the
			// same file twice only once); what plays goes on playing
			var had = music.files.length;
			files.forEach(function (f) {
				if (!music.files.some(function (x) { return x.name === f.name && x.size === f.size; })) {
					music.files.push(f);
				}
			});
			e.target.value = ''; // the same song can be added again after it was removed
			musicWire();
			if (!had && music.files.length) {
				musicLoad(0);
			}
			musicSync();
		});
		// the list: a song to play now, up / down, off the list
		musicBox.querySelector('[data-live-music-list]').addEventListener('click', function (e) {
			var b = e.target.closest('button');
			if (!b) {
				return;
			}
			var i = +b.getAttribute('data-i');
			var cur = music.files[music.i];
			var playing = !music.el.paused;
			var act = b.getAttribute('data-act');
			if (act === 'play') {
				musicLoad(i);
				musicPlay();
			} else if (act === 'up' || act === 'down') {
				var j = act === 'up' ? i - 1 : i + 1;
				if (j < 0 || j >= music.files.length) {
					return;
				}
				var x = music.files[i];
				music.files[i] = music.files[j];
				music.files[j] = x;
				music.i = music.files.indexOf(cur); // the song that plays stays the same
			} else if (act === 'del') {
				music.files.splice(i, 1);
				if (!music.files.length) {
					music.el.pause();
					music.el.removeAttribute('src');
					try { music.el.load(); } catch (er) { /* empty */ }
					music.i = 0;
				} else if (i === music.i) {
					musicLoad(Math.min(i, music.files.length - 1)); // the one that played is gone: the next one, ready
					if (playing) {
						musicPlay();
					}
				} else if (i < music.i) {
					music.i--;
				}
			}
			musicSync();
		});
		musicBox.querySelector('[data-live-music-play]').addEventListener('click', function () {
			if (music.el.paused) {
				musicPlay();
			} else {
				music.el.pause();
			}
		});
		musicBox.querySelector('[data-live-music-next]').addEventListener('click', function () {
			var wasPlaying = !music.el.paused;
			musicLoad(music.i + 1);
			if (wasPlaying) {
				musicPlay();
			}
			musicSync();
		});
		[['[data-live-music-vol]', 'send'], ['[data-live-music-room]', 'monitor']].forEach(function (v) {
			musicBox.querySelector(v[0]).addEventListener('input', function (e) {
				if (musicCtx() && music[v[1]]) {
					music[v[1]].gain.setTargetAtTime(Math.max(0, Math.min(1, e.target.value / 100)), music.ctx.currentTime, 0.05);
				}
			});
		});
		musicSync();
	}

	/* Áron, 14 December: „hogyan tud lezárni egy órát, amikor vége van … legyen egy egyértelmű gomb előadóként, hogy mit
	   kell csináljon” – a short line over the picture says what to do now (until the recording starts; „the class is on”
	   for a few seconds; the last five minutes), and „Óra befejezése” ends the class: the music stops, the recording is
	   closed and fully uploaded, then the room closes for everyone and the page shows the class afterwards. */
	var endBtn = null;
	var stepEl = null;
	var stepText = '';
	function teacherSteps(start) {
		if (!cfg.owner || !join) {
			return;
		}
		if (start === true) {
			timers.push(setInterval(teacherSteps, 20000)); // leave() clears it; going live again starts it again
		}
		if (!stepEl) {
			stepEl = el('p', 'oys-live__step');
			topEl.insertBefore(stepEl, topEl.firstChild);
		}
		var now = Date.now();
		var late = join.end && now >= join.end - 5 * 60000;
		var need = join.record && !rec.on && !rec.started;
		var text = need ? t.stepRec : (late ? t.stepLate : t.stepOn);
		if (text !== stepText) {
			stepText = text;
			stepEl.textContent = text;
			stepEl.hidden = false;
			if (!need && !late) {
				timers.push(setTimeout(function () {
					if (stepText === text) {
						stepEl.hidden = true;
					}
				}, 10000));
			}
		}
		if (endBtn) {
			endBtn.classList.toggle('is-due', !!late);
		}
	}
	function endClass() {
		if (!room || !window.confirm(t.endAsk)) {
			return;
		}
		if (endBtn) {
			endBtn.disabled = true;
			setBtn(endBtn, t.ending, 'end');
		}
		if (music.el) {
			musicStop();
		}
		stopRec();
		var waited = 0;
		var wait = setInterval(function () {
			waited += 500;
			if ((!rec.on && !rec.busy && !rec.queue.length) || waited > 90000) {
				clearInterval(wait);
				api('/end', { method: 'POST' }).then(function () {
					leave();
					showLobby(t.ended);
					joinBtn.disabled = true;
					setTimeout(function () { window.location.reload(); }, 1500);
				}, function (err) {
					note(err.message, 8000);
					if (endBtn) {
						endBtn.disabled = false;
						setBtn(endBtn, t.endClass, 'end');
					}
				});
			}
		}, 500);
	}

	function startRec() {
		if (rec.on || !room) {
			return;
		}
		if (!window.MediaRecorder) {
			setRec(false, t.recNoSup);
			return;
		}
		var lp = room.localParticipant;
		var cam = lp.getTrackPublication(LK.Track.Source.Camera);
		var mic = lp.getTrackPublication(LK.Track.Source.Microphone);
		var tracks = [];
		// Áron, 16 December („nem szakadhat meg ez a 90 perc”): the recording is made from copies of the camera and the
		// microphone, so when the connection to the video service drops and comes back, the recording goes on unbroken
		rec.clones = {};
		if (cam && cam.track && cam.track.mediaStreamTrack) {
			rec.clones.camera = cam.track.mediaStreamTrack.clone();
			rec.clones.camera.enabled = !cam.isMuted;
			tracks.push(rec.clones.camera);
		}
		if (mic && mic.track && mic.track.mediaStreamTrack) {
			rec.clones.microphone = mic.track.mediaStreamTrack.clone();
			rec.clones.microphone.enabled = !mic.isMuted;
		}
		// Áron, 30 December (the recording stood still after 16 minutes, „kifagyott”): the camera and the microphone the copies
		// come from, so a new capture (the connection came back, the camera was turned off and on) can be told apart, and a copy
		// that stops (Safari silences the old capture when a new one starts) starts a new part with the camera of now
		rec.src = { camera: cam && cam.track ? cam.track.mediaStreamTrack : null, microphone: mic && mic.track ? mic.track.mediaStreamTrack : null };
		Object.keys(rec.clones).forEach(function (k) {
			rec.clones[k].addEventListener('ended', function () { recLost(k); });
			rec.clones[k].addEventListener('mute', function () { recLost(k); });
		});
		var micTrack = rec.clones.microphone || null;
		var mixed = null;
		if (micTrack && music.ctx && music.ctx.state === 'running') {
			// the music goes on the recording too, at the participants' volume
			try {
				rec.mix = music.ctx.createMediaStreamDestination();
				rec.micSrc = music.ctx.createMediaStreamSource(new MediaStream([micTrack]));
				rec.micSrc.connect(rec.mix);
				music.send.connect(rec.mix);
				mixed = rec.mix.stream.getAudioTracks()[0] || null;
			} catch (e) {
				mixed = null;
			}
		}
		if (mixed || micTrack) {
			tracks.push(mixed || micTrack);
		}
		if (!tracks.length) {
			setRec(false, policyBlocks() ? t.blocked : t.recNoAv);
			return;
		}
		var mime = recMime();
		var recorder;
		try {
			recorder = new MediaRecorder(new MediaStream(tracks), mime ? { mimeType: mime, videoBitsPerSecond: 1200000, audioBitsPerSecond: 96000 } : {});
		} catch (e) {
			setRec(false, t.recNoSup);
			return;
		}
		rec.on = true;
		rec.wanted = true;
		rec.started = Date.now();
		setRec(true);
		api('/rec', { method: 'POST', body: { mime: recorder.mimeType || mime || 'video/webm' } }).then(function (j) {
			rec.id = j.id;
			rec.seq = 0;
			var id = j.id;
			recorder.ondataavailable = function (e) {
				if (e.data && e.data.size) {
					rec.lastData = Date.now();
					pushPieces(rec, id, e.data);
					upload(rec);
				}
			};
			recorder.onstop = function () {
				rec.on = false;
				rec.recorder = null;
				clearInterval(rec.watch);
				Object.keys(rec.clones || {}).forEach(function (k) {
					try { rec.clones[k].stop(); } catch (e) { /* already stopped */ }
				});
				rec.clones = {};
				if (rec.mix) {
					try { rec.micSrc.disconnect(); music.send.disconnect(rec.mix); } catch (e) {}
					rec.mix = null;
					rec.micSrc = null;
				}
				var seconds = Math.round((Date.now() - rec.started) / 1000);
				// the last piece arrives before onstop; mark it so the recording is closed after it
				if (markLast(rec, id, seconds)) {
					setRec(false, t.recUp);
				} else {
					api('/rec/' + id + '/stop', { method: 'POST', body: { seconds: seconds } }).catch(function () {});
					setRec(false);
				}
				if (rec.restart) {
					rec.restart = false;
					rec.wanted = true;
					setTimeout(startRec, 500);
				}
			};
			recorder.start(10000);
			rec.recorder = recorder;
			rec.lastData = Date.now();
			bak.halt = false;
			bakStart(); // the second recorder beside it (once; it keeps going across the recording's parts)
			clearInterval(rec.watch);
			rec.watch = setInterval(function () { // in case a browser does not tell (no mute / ended event)
				Object.keys(rec.clones || {}).forEach(function (k) {
					if (rec.clones[k].readyState === 'ended' || rec.clones[k].muted) {
						recLost(k);
					}
				});
				// Áron, 30 December (a recording of 100 minutes played 16): the recorder hands over a piece every 10 seconds; when
				// none comes for 35 seconds it stands still (a source went silent and it waits for it) – a new part starts with the
				// camera and the microphone of now, so the rest of the class is recorded
				// (once per standstill: when a new part brings nothing either – e.g. the tablet is in the background – it waits 3
				// minutes before the next try, instead of opening empty parts)
				if (rec.on && !rec.restart && Date.now() - (rec.lastData || rec.started) > 35000 && (!rec.partAt || (rec.lastData || 0) > rec.partAt || Date.now() - rec.partAt > 180000)) {
					rec.partAt = Date.now();
					recNewPart();
				}
			}, 10000);
		}, function (err) {
			rec.on = false;
			setRec(false, err.message);
		});
	}

	// the copy the recorder holds stopped: when the camera / microphone of now is a live, different capture, the recording
	// goes on in a new part with it (the parts follow each other on the replay page); a copy that comes back by itself, or
	// a camera that is simply off (the phone in the background, the teacher turned it off), changes nothing
	function recLost(k) {
		if (!rec.on || rec.restart || rec.lostWait) {
			return;
		}
		rec.lostWait = true;
		setTimeout(function () {
			rec.lostWait = false;
			var c = rec.clones && rec.clones[k];
			if (!rec.on || rec.restart || !c || (c.readyState !== 'ended' && !c.muted) || !room || !LK) {
				return;
			}
			var pub = room.localParticipant.getTrackPublication(k === 'camera' ? LK.Track.Source.Camera : LK.Track.Source.Microphone);
			var now = pub && pub.track ? pub.track.mediaStreamTrack : null;
			if (!now || now.readyState === 'ended' || now.muted || now === (rec.src || {})[k]) {
				return; // nothing better to record from now: the camera's publish starts a new part when it comes back
			}
			recNewPart();
		}, 2500);
	}

	function recNewPart() {
		if (rec.recorder && rec.recorder.state !== 'inactive') {
			rec.restart = true; // onstop starts the next part
			rec.recorder.stop();
		}
	}

	function stopRec() {
		rec.wanted = false;
		bakStop();
		if (rec.recorder && rec.recorder.state !== 'inactive') {
			rec.recorder.stop();
		}
	}

	/* Áron, 30 December („akár duplán is mentsünk ilyenkor”): a second recorder beside the recording, from its own copies
	   of the camera and the microphone, smaller (640×360, 15 frames a second, the microphone without the music) – in
	   segments of five minutes, each from the camera and microphone of that moment, so it never stays on a capture that
	   went silent. After class the server joins the segments into one file and shows it if it came out more complete
	   than the recording (OYS_Live_Fast::finish); otherwise it is deleted. */
	var bak = { on: false, halt: true, recorder: null, id: '', seq: 0, queue: [], busy: false, clones: {}, src: {}, every: window.__oysBakEvery || 300000 };

	function bakStart() {
		if (bak.on || bak.halt || !window.MediaRecorder) {
			return;
		}
		if (!room || !LK) {
			bakLater(); // between two rooms (the connection came back): in a minute
			return;
		}
		var lp = room.localParticipant;
		var cam = lp.getTrackPublication(LK.Track.Source.Camera);
		var mic = lp.getTrackPublication(LK.Track.Source.Microphone);
		var tracks = [];
		bak.clones = {};
		bak.src = { camera: cam && cam.track ? cam.track.mediaStreamTrack : null, microphone: mic && mic.track ? mic.track.mediaStreamTrack : null };
		if (bak.src.camera && bak.src.camera.readyState === 'live') {
			bak.clones.camera = bak.src.camera.clone();
			bak.clones.camera.enabled = !cam.isMuted;
			try {
				var pr = bak.clones.camera.applyConstraints({ width: { ideal: 640 }, height: { ideal: 360 }, frameRate: { ideal: 15, max: 15 } });
				if (pr && pr.catch) {
					pr.catch(function () {});
				}
			} catch (e) { /* the full picture then */ }
			tracks.push(bak.clones.camera);
		}
		if (bak.src.microphone && bak.src.microphone.readyState === 'live') {
			bak.clones.microphone = bak.src.microphone.clone();
			bak.clones.microphone.enabled = !mic.isMuted;
			tracks.push(bak.clones.microphone);
		}
		if (!tracks.length) {
			bakLater();
			return;
		}
		var mime = recMime();
		var r;
		try {
			r = new MediaRecorder(new MediaStream(tracks), mime ? { mimeType: mime, videoBitsPerSecond: 450000, audioBitsPerSecond: 64000 } : {});
		} catch (e) {
			bakDrop();
			bakLater();
			return;
		}
		bak.on = true;
		bak.started = Date.now();
		api('/rec', { method: 'POST', body: { mime: r.mimeType || mime || 'video/webm', role: 'backup' } }).then(function (j) {
			var id = j.id;
			if (bak.halt) { // stopped meanwhile
				bak.on = false;
				bakDrop();
				api('/rec/' + id + '/stop', { method: 'POST', body: { seconds: 0 } }).catch(function () {});
				return;
			}
			bak.id = id;
			bak.seq = 0;
			r.ondataavailable = function (e) {
				if (e.data && e.data.size) {
					bak.lastData = Date.now();
					pushPieces(bak, id, e.data);
					upload(bak);
				}
			};
			r.onstop = function () {
				clearTimeout(bak.timer);
				clearInterval(bak.watch);
				bakDrop();
				bak.on = false;
				bak.recorder = null;
				var got = bak.seq > 0;
				var seconds = Math.round((Date.now() - bak.started) / 1000);
				if (!markLast(bak, id, seconds)) {
					api('/rec/' + id + '/stop', { method: 'POST', body: { seconds: seconds } }).catch(function () {});
				}
				if (!bak.halt) {
					if (got) {
						setTimeout(bakStart, 30); // the next segment
					} else {
						bakLater(); // nothing came (the tablet in the background): a minute's rest, not a stream of empty ones
					}
				}
			};
			r.start(10000);
			bak.recorder = r;
			bak.lastData = Date.now();
			bak.timer = setTimeout(bakNext, bak.every);
			bak.watch = setInterval(function () {
				if (!rec.on && !rec.wanted) {
					bakStop(); // the recording was stopped
					return;
				}
				// no piece for 35 seconds, or a copy that stopped while a new capture is live: the next segment now
				var next = Date.now() - bak.lastData > 35000;
				Object.keys(bak.clones).forEach(function (k) {
					var c = bak.clones[k];
					var pub = room ? room.localParticipant.getTrackPublication(k === 'camera' ? LK.Track.Source.Camera : LK.Track.Source.Microphone) : null;
					var now = pub && pub.track ? pub.track.mediaStreamTrack : null;
					if ((c.readyState === 'ended' || c.muted) && now && now !== bak.src[k] && now.readyState === 'live' && !now.muted) {
						next = true;
					}
				});
				if (next) {
					bakNext();
				}
			}, 10000);
		}, function () {
			bak.on = false;
			bakDrop();
			bakLater();
		});
	}

	function bakNext() {
		if (bak.recorder && bak.recorder.state !== 'inactive') {
			try { bak.recorder.stop(); } catch (e) { /* stopped */ }
		}
	}

	function bakStop() {
		bak.halt = true;
		clearTimeout(bak.retry);
		bakNext();
	}

	function bakDrop() {
		Object.keys(bak.clones || {}).forEach(function (k) {
			try { bak.clones[k].stop(); } catch (e) { /* stopped */ }
		});
		bak.clones = {};
	}

	function bakLater() {
		clearTimeout(bak.retry);
		if (!bak.halt) {
			bak.retry = setTimeout(bakStart, 60000);
		}
	}

	if (cfg.owner) {
		setTimeout(flushKept, 4000);
		setInterval(flushKept, 120000);
	}

	window.addEventListener('beforeunload', function (e) {
		if (rec.on || rec.queue.length || bak.queue.length) {
			e.preventDefault();
			e.returnValue = '';
		}
	});

	/* Opening words: speech recognition in the teacher's browser, for the first minutes of the class. */

	function startIntro(intro) {
		var SR = window.SpeechRecognition || window.webkitSpeechRecognition;
		if (!SR || !intro) {
			return;
		}
		var until = intro.start + intro.minutes * 60000;
		var buffer = '';
		var sr = null;
		var flush = function () {
			if (buffer.trim()) {
				var text = buffer;
				buffer = '';
				api('/transcript', { method: 'POST', body: { text: text } }).catch(function () { buffer = text + ' ' + buffer; });
			}
		};
		var run = function () {
			if (Date.now() >= until || !room) {
				return;
			}
			sr = new SR();
			sr.lang = intro.lang;
			sr.continuous = true;
			sr.interimResults = false;
			sr.onresult = function (e) {
				for (var i = e.resultIndex; i < e.results.length; i++) {
					if (e.results[i].isFinal) {
						buffer += ' ' + e.results[i][0].transcript;
					}
				}
			};
			sr.onend = function () {
				if (Date.now() < until && room) {
					setTimeout(run, 300); // it stops after silence: go on
				}
			};
			try {
				sr.start();
				introEl && (introEl.textContent = t.listening);
			} catch (e) { /* already running */ }
		};
		at(intro.start, run);
		var iv = setInterval(flush, 20000);
		timers.push(iv);
		at(until, function () {
			clearInterval(iv);
			try { sr && sr.stop(); } catch (e) { /* stopped */ }
			flush();
			introEl && (introEl.textContent = '');
		});
	}

	/* Joining and leaving */

	/* While in the class the room fills the browser window (small laptops: everything on one screen, no scrolling),
	   and the full screen button hides the browser too. */
	var head = q('.oys-live__head');
	var fsBtn = null;
	var fullItem = null; // „Full screen” under More too
	function fsOn() {
		return !!(document.fullscreenElement || document.webkitFullscreenElement);
	}
	function fsLabel() {
		if (fsBtn) {
			if (!fsOn() && root.classList.contains('is-full') && !phoneFull()) {
				root.classList.remove('is-full'); // left the browser's full screen with Esc on a computer
			}
			var on = fsOn() || root.classList.contains('is-full');
			fsBtn.innerHTML = svg(on ? 'fullExit' : 'full') + '<span class="screen-reader-text"></span>';
			fsBtn.querySelector('span').textContent = on ? t.fullExit : t.full;
			fsBtn.title = on ? t.fullExit : t.full;
			if (fullItem) {
				fullItem.querySelector('span').textContent = on ? t.fullExit : t.full;
			}
		}
	}
	/* Áron, 14 December: „telefonon nagyon rossz, hogy nincs teljes képernyő … olyan kicsibe látom a dolgokat” – the iPhone
	   has no full screen for a page, so on a phone the button shows only the picture (no header, no chat, no teacher's
	   tools), on top of the browser's own full screen where there is one. */
	var phoneFull = function () {
		return window.matchMedia('(max-width: 899px)').matches || !(root.requestFullscreen || root.webkitRequestFullscreen);
	};
	if (head) {
		fsBtn = document.createElement('button');
		fsBtn.type = 'button';
		fsBtn.className = 'oys-live__fs';
		fsBtn.hidden = true;
		fsBtn.addEventListener('click', function () {
			var on = fsOn() || root.classList.contains('is-full');
			if (on) {
				root.classList.remove('is-full');
				if (fsOn()) {
					(document.exitFullscreen || document.webkitExitFullscreen).call(document);
				}
			} else {
				if (phoneFull()) {
					root.classList.add('is-full');
				}
				var go = root.requestFullscreen || root.webkitRequestFullscreen;
				if (go) {
					var r = go.call(root);
					if (r && r.catch) {
						r.catch(function () {});
					}
				}
			}
			fsLabel();
		});
		document.addEventListener('fullscreenchange', fsLabel);
		document.addEventListener('webkitfullscreenchange', fsLabel);
		fsLabel();
		head.appendChild(fsBtn);
		// the teacher's recording state and opening words: small chips in the top bar, after the title
		var h2 = head.querySelector('h2');
		[introEl, recState].forEach(function (x) {
			if (x && h2) {
				h2.insertAdjacentElement('afterend', x);
			}
		});
	}

	// the time in the top bar: when it starts, then the minutes left (yellow in the last five)
	var clockEl = null;
	function clock() {
		if (!join || !head) {
			return;
		}
		if (!clockEl) {
			clockEl = el('span', 'oys-live__clock');
			head.insertBefore(clockEl, head.querySelector('.oys-live__people') || fsBtn);
		}
		var now = Date.now();
		if (join.start && now < join.start) {
			var at = new Date(join.start).toLocaleTimeString(document.documentElement.lang || undefined, { hour: '2-digit', minute: '2-digit' });
			clockEl.textContent = (t.startsAt || '%s').replace('%s', at);
		} else if (join.end && now < join.end) {
			clockEl.textContent = (t.minLeft || '%d').replace('%d', Math.max(1, Math.ceil((join.end - now) / 60000)));
		} else {
			clockEl.textContent = t.overTime || '';
		}
		clockEl.classList.toggle('is-late', !!(join.end && now >= join.end - 5 * 60000));
	}

	// the chat beside the picture (a sheet from below on a phone), opened and closed with its button; the choice is kept
	var chatBtn = null;
	var unread = 0;
	var toastEl = null;
	var toastTimer = 0;
	function chatIsOpen() {
		return root.classList.contains('chat-open');
	}
	function chatBadge() {
		if (!chatBtn) {
			return;
		}
		var ico = chatBtn.querySelector('.oys-live__ico');
		var b = ico.querySelector('.oys-live__count');
		if (!b) {
			b = el('span', 'oys-live__count');
			ico.appendChild(b);
		}
		b.textContent = unread > 9 ? '9+' : String(unread);
		b.hidden = !unread;
	}
	function hideToast() {
		if (toastEl) {
			toastEl.hidden = true;
		}
	}
	function setChat(on, keep) {
		root.classList.toggle('chat-open', on);
		if (on) {
			unread = 0;
			hideToast();
			list.scrollTop = list.scrollHeight;
		}
		if (chatBtn) {
			chatBtn.classList.toggle('is-on', on);
			chatBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
			setBtn(chatBtn, t.chat, 'chat', on ? t.chatHide : t.chatShow);
			chatBadge();
		}
		if (keep) {
			try { localStorage.setItem('oys-live-chat', on ? '1' : '0'); } catch (e) {}
		}
	}
	function chatAtStart() {
		var saved = null;
		try { saved = localStorage.getItem('oys-live-chat'); } catch (e) {}
		if (saved === '1' || saved === '0') {
			return saved === '1';
		}
		return !!cfg.owner && window.matchMedia('(min-width: 900px)').matches; // the teacher on her laptop sees the questions
	}
	window.oysLiveChatNew = function (m) {
		if (!root.classList.contains('is-live') || chatIsOpen()) {
			return;
		}
		unread++;
		chatBadge();
		if (!toastEl) {
			toastEl = el('button', 'oys-live__toast');
			toastEl.type = 'button';
			toastEl.addEventListener('click', function () { setChat(true, true); });
			stage.appendChild(toastEl);
		}
		toastEl.innerHTML = '';
		toastEl.appendChild(el('b', '', m.name || t.newMsg));
		toastEl.appendChild(el('span', '', m.body || t.photo || ''));
		toastEl.setAttribute('aria-label', (t.newMsg || '') + ': ' + (m.name || ''));
		toastEl.hidden = false;
		clearTimeout(toastTimer);
		toastTimer = setTimeout(hideToast, 6000);
	};
	var chatX = q('[data-live-chat-close]');
	if (chatX) {
		chatX.addEventListener('click', function () { setChat(false, true); });
	}
	function stageMode(on) {
		root.classList.toggle('is-live', on);
		document.documentElement.classList.toggle('oys-live-open', on);
		if (fsBtn) {
			fsBtn.hidden = !on;
		}
		if (!on) {
			root.classList.remove('is-full');
			fsLabel();
		}
		if (!on && fsOn()) {
			(document.exitFullscreen || document.webkitExitFullscreen).call(document);
		}
		keepAwake(on);
	}

	/* A phone lying next to the mat would lock its screen after a minute without a touch: while in the class the
	   screen stays on (Screen Wake Lock; the browser drops it when the tab is hidden, so it is asked again on return). */
	var wake = null;
	function keepAwake(on) {
		if (!navigator.wakeLock) {
			return;
		}
		if (!on) {
			if (wake && wake.release) {
				wake.release().catch(function () {});
			}
			wake = null;
			return;
		}
		if (wake || document.visibilityState !== 'visible') {
			return;
		}
		wake = 'asking';
		navigator.wakeLock.request('screen').then(function (w) {
			if (!root.classList.contains('is-live')) {
				w.release().catch(function () {});
				wake = null;
				return;
			}
			wake = w;
			w.addEventListener('release', function () {
				if (wake === w) {
					wake = null;
				}
			});
		}).catch(function () {
			wake = null;
		});
	}
	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'visible' && root.classList.contains('is-live')) {
			keepAwake(true);
		}
	});

	function showLobby(msg) {
		stageMode(false);
		stage.hidden = true;
		lobby.hidden = false;
		if (ownerBar) {
			ownerBar.hidden = true;
		}
		joinBtn.disabled = false;
		joinBtn.textContent = t.join;
		if (msg) {
			status.textContent = msg;
		}
	}

	function leave() {
		timers.forEach(function (x) { clearTimeout(x); clearInterval(x); });
		timers = [];
		clearInterval(clockTimer);
		back.on = false;
		clearTimeout(back.timer);
		showBack('');
		stopRec();
		if (music.el) {
			musicStop();
		}
		if (room) {
			var r = room;
			room = null;
			r.disconnect();
		}
		mainEl.innerHTML = '';
		tilesEl.innerHTML = '';
		barEl.innerHTML = '';
		stage.querySelectorAll('audio[data-for]').forEach(function (x) { x.remove(); });
		closePops();
		hideToast();
		stepText = '';
		if (stepEl) {
			stepEl.hidden = true;
		}
		if (recState) {
			recState.hidden = true;
		}
	}

	function controls() {
		dock();
		barEl.classList.remove('is-busy');
		closePops();
		var lp = room.localParticipant;
		var canSend = cfg.owner || join.twoWay;
		if (canSend) {
			var mic = button(t.microphone, 'is-mic', function () {
				lp.setMicrophoneEnabled(!lp.isMicrophoneEnabled).then(sync, function (e) { note(deviceError(e), 12000); });
			}, 'mic');
			var cam = button(t.camera, 'is-cam', function () {
				lp.setCameraEnabled(!lp.isCameraEnabled).then(sync, function (e) { note(deviceError(e), 12000); });
			}, 'cam');
			var sync = function () {
				var m = lp.isMicrophoneEnabled;
				var c = lp.isCameraEnabled;
				setBtn(mic, t.microphone, m ? 'mic' : 'micOff', m ? t.micOn : t.micOff);
				mic.classList.toggle('is-off', !m);
				setBtn(cam, t.camera, c ? 'cam' : 'camOff', c ? t.camOn : t.camOff);
				cam.classList.toggle('is-off', !c);
				if (!c) {
					detachVideo(lp);
				} else {
					selfVideo();
				}
			};
			sync();
			room.on(LK.RoomEvent.LocalTrackPublished, sync).on(LK.RoomEvent.LocalTrackUnpublished, sync).on(LK.RoomEvent.TrackMuted, sync).on(LK.RoomEvent.TrackUnmuted, sync);
		}
		if (cfg.owner) {
			if (join.record) {
				recBtn = button(t.recShort, 'is-record', function () {
					rec.on ? stopRec() : startRec();
					setTimeout(teacherSteps, 300);
				}, 'rec');
				recBtn.setAttribute('data-live-rec', '');
			}
			if (musicPop) {
				musicBtn = button(t.music, 'is-music', function () { togglePop(musicPop, musicBtn); }, 'music');
				musicBtn.setAttribute('aria-expanded', 'false');
				musicSync();
			}
		} else {
			var showHand = function () {
				setBtn(hand, t.handShort, 'hand', myHand ? t.handDown : t.hand);
				hand.classList.toggle('is-on', myHand);
				hand.setAttribute('aria-pressed', myHand ? 'true' : 'false');
			};
			var hand = button(t.handShort, 'is-hand', function () {
				myHand = !myHand;
				handAt = Date.now();
				showHand();
				// through our server, like the chat: the teacher sees it within seconds, even if she comes in later
				api('/hand', { method: 'POST', body: { up: myHand } }).catch(function () {});
			}, 'hand');
			showHand();
			window.oysLiveMyHand = function (up) {
				if (up !== myHand && Date.now() - handAt > 10000) {
					myHand = up;
					showHand();
				}
			};
		}
		chatBtn = button(t.chat, 'is-chat', function () { setChat(!chatIsOpen(), true); }, 'chat');
		chatBtn.setAttribute('aria-controls', 'oys-live-chat');
		var moreBtn = button(t.more, 'is-more', function () { togglePop(menu, moreBtn); }, 'more');
		moreBtn.setAttribute('aria-haspopup', 'true');
		moreBtn.setAttribute('aria-expanded', 'false');

		// under More: what is needed once or rarely
		if (!menu) {
			menu = popover('oys-live__menu', t.more);
		}
		menu.querySelectorAll('.oys-live__mi').forEach(function (x) { x.remove(); });
		if (fsBtn) {
			fullItem = menuItem(t.full, 'full', function () { fsBtn.click(); }, 'is-full-item');
			fsLabel();
		}
		if (!cfg.owner) {
			menuItem(t.tv, 'tv', castHelp, 'is-tv');
		}
		if (canSend) {
			devItem = menuItem(t.devicesTitle, 'devices', function () { togglePop(devSheet); }, 'is-devs');
			devItem.hidden = true; // until there is something to choose from
		}
		if (cfg.owner) {
			menuItem(t.newRoom, 'refresh', newRoom, 'is-newroom');
			sosItem = cfg.sosSet ? menuItem(cfg.sos ? t.sosOff : t.sosOn, 'sos', sosToggle, 'is-sos') : null;
			menuItem(t.muteAll, 'muteAll', function () {
				api('/mute-all', { method: 'POST' }).then(function () { note(t.mutedAll, 4000); }, function (err) { note(err.message, 6000); });
			}, 'is-muteall');
			menuItem(t.leave, 'leave', function () {
				leave();
				showLobby(t.left);
			}, 'is-leave');
			endBtn = button(t.endClass, 'is-end', endClass, 'end', true);
		} else {
			button(t.leave, 'is-leave', function () {
				leave();
				showLobby(t.left);
			}, 'leave', true);
		}
		if (canSend) {
			devicePickers();
		}
		setChat(chatAtStart(), false);
	}

	/* Áron, 14 December: the camera and the microphone chosen in the room itself (the iPhone through Camo, the wireless
	   microphone), not in the browser's settings. Who sends picture and sound gets two lists in the bar (only when there is
	   more than one to choose from); the choice is remembered on this device, and a running recording goes on in a new part. */
	var DEV_KEY = 'oys-live-dev-';
	function savedDevice(kind) {
		try {
			return localStorage.getItem(DEV_KEY + kind) || '';
		} catch (e) {
			return '';
		}
	}
	function switchDevice(kind, id) {
		try {
			localStorage.setItem(DEV_KEY + kind, id);
		} catch (e) {}
		if (!room || !room.switchActiveDevice) {
			return Promise.resolve();
		}
		var again = cfg.owner && rec.on;
		return room.switchActiveDevice(kind, id).then(function () {
			if (again && rec.on) {
				rec.restart = true; // the recorder holds the old camera / microphone: a new part with the new one
				stopRec();
			}
		}, function (e) {
			note(deviceError(e), 12000);
		});
	}
	function applySavedDevices() {
		var chain = Promise.resolve();
		['videoinput', 'audioinput'].forEach(function (kind) {
			var id = savedDevice(kind);
			if (id && room && room.getActiveDevice && room.getActiveDevice(kind) !== id) {
				chain = chain.then(function () {
					return room ? room.switchActiveDevice(kind, id).catch(function () {}) : null;
				});
			}
		});
		return chain;
	}
	var devItem = null;
	var devSheet = null;
	function devicePickers() {
		if (!LK.Room || !LK.Room.getLocalDevices || !room.switchActiveDevice) {
			return;
		}
		// under More → Camera and microphone: one list each, shown when there is more than one to choose from
		if (!devSheet) {
			devSheet = popover('oys-live__devs', t.devicesTitle);
		}
		devSheet.querySelectorAll('.oys-live__field').forEach(function (x) { x.remove(); });
		var fields = [];
		[['videoinput', t.camera], ['audioinput', t.microphone]].forEach(function (d) {
			var wrap = el('label', 'oys-live__field');
			wrap.hidden = true;
			wrap.appendChild(el('span', '', d[1]));
			var sel = el('select', 'oys-live__dev');
			wrap.appendChild(sel);
			devSheet.appendChild(wrap);
			fields.push(wrap);
			var fill = function () {
				LK.Room.getLocalDevices(d[0], false).then(function (list) {
					list = list.filter(function (x) { return x.deviceId && x.deviceId !== 'default' && x.deviceId !== 'communications'; });
					var active = room && room.getActiveDevice ? room.getActiveDevice(d[0]) : '';
					sel.innerHTML = '';
					list.forEach(function (x, i) {
						var o = document.createElement('option');
						o.value = x.deviceId;
						o.textContent = x.label || d[1] + ' ' + (i + 1);
						o.selected = x.deviceId === active;
						sel.appendChild(o);
					});
					wrap.hidden = list.length < 2;
				}, function () {
					wrap.hidden = true;
				}).then(function () {
					if (devItem) {
						devItem.hidden = fields.every(function (f) { return f.hidden; });
					}
				});
			};
			fill();
			sel.addEventListener('change', function () {
				switchDevice(d[0], sel.value).then(fill);
			});
			room.on(LK.RoomEvent.MediaDevicesChanged, fill).on(LK.RoomEvent.ActiveDeviceChanged, fill).on(LK.RoomEvent.LocalTrackPublished, fill);
		});
	}

	function onTrack(track, pub, p) {
		if (track.kind === 'video') {
			attachVideo(track, p, false);
		} else if (track.kind === 'audio') {
			var a = track.attach();
			a.setAttribute('data-for', p.identity);
			stage.appendChild(a);
		}
		refresh();
		orderTiles();
	}

	/* Olívia, 14 November: „élőben láthassuk egymást, ha valaki bekapcsolja a kameráját” – in a class where the students may
	   turn their camera on (small classes, private sessions) everyone sees everyone; in a big class the students take only
	   the teacher's picture and sound. */
	function seesEveryone() {
		return !!(cfg.owner || (join && join.twoWay));
	}

	function subscribeTeacher(p) {
		if (!cfg.owner && (isTeacher(p) || seesEveryone())) {
			p.trackPublications.forEach(function (pub) {
				pub.setSubscribed(true);
			});
		}
	}

	/* ---------- Into the room, and back into it ----------
	   Áron, 16 December, the day before the first class: „ha bármi lenne a LiveKit szerverrel, vagy akármivel, akkor
	   azonnal dobjon át minket egy új szobába … nem szakadhat meg ez a 90 perc”.
	   - Whoever drops out (their network, the video service) is taken back in by the browser, again and again, until it
	     works; meanwhile the picture area says so. The teacher's recording (made from copies of her camera and
	     microphone) and the music go on; the music is sent to the new room.
	   - The teacher's browser moves the class to a new room after two failed tries in the same one (the server takes
	     the backup project if this one's service does not answer); she can also press More → „New room”.
	   - Everyone's chat poll brings the current room: when it changes, the browser goes over by itself.
	   - The worst case: More → „Everyone to the emergency link” – a big button to another service on every screen. */
	var curGen = 0;
	var back = { on: false, tries: 0, timer: 0 };
	var clockTimer = 0;
	var backEl = null;

	function wire(r) {
		var mine = function (fn) {
			return function () {
				if (r === room) {
					fn.apply(null, arguments);
				}
			};
		};
		r
			.on(LK.RoomEvent.TrackSubscribed, mine(onTrack))
			.on(LK.RoomEvent.TrackUnsubscribed, function (track, pub, p) {
				track.detach().forEach(function (x) { x.remove(); });
				if (r === room && track.kind === 'video') {
					detachVideo(p);
				}
			})
			.on(LK.RoomEvent.TrackPublished, mine(function (pub, p) {
				subscribeTeacher(p);
			}))
			.on(LK.RoomEvent.ParticipantConnected, mine(function (p) {
				if (seesEveryone() || isTeacher(p)) {
					ensureTile(p, false);
				}
				subscribeTeacher(p);
				refresh();
			}))
			.on(LK.RoomEvent.ParticipantDisconnected, mine(function (p) {
				removeTile(p);
				refresh();
			}))
			.on(LK.RoomEvent.LocalTrackPublished, mine(function (pub) {
				if (pub.track && pub.track.kind === 'video') {
					attachVideo(pub.track, room.localParticipant, true);
				}
				recMute(pub, false);
				if (cfg.owner && join.record && rec.wanted && !rec.on) {
					startRec(); // the camera came back on: the recording goes on in a new part
				} else if (rec.on && rec.clones && LK) {
					// back in the room with a new capture: if the copy the recorder holds stood still, a new part with this one
					var k = pub.source === LK.Track.Source.Camera ? 'camera' : (pub.source === LK.Track.Source.Microphone ? 'microphone' : '');
					if (k && rec.clones[k] && (rec.clones[k].readyState === 'ended' || rec.clones[k].muted)) {
						recLost(k);
					}
				}
			}))
			.on(LK.RoomEvent.LocalTrackUnpublished, mine(function (pub) { recMute(pub, true); }))
			.on(LK.RoomEvent.ActiveSpeakersChanged, mine(function (speakers) {
				(speakers || []).forEach(function (x) { spoke[x.identity] = Date.now(); });
				orderTiles();
			}))
			.on(LK.RoomEvent.TrackMuted, mine(function (pub, p) {
				if (p && room && p === room.localParticipant) {
					recMute(pub, true);
				}
				orderTiles();
			}))
			.on(LK.RoomEvent.TrackUnmuted, mine(function (pub, p) {
				if (p && room && p === room.localParticipant) {
					recMute(pub, false);
					if (pub && pub.kind === 'video') {
						selfVideo(); // the camera is on again: one's own picture back
					}
				}
				orderTiles();
			}))
			.on(LK.RoomEvent.Reconnecting, mine(function () { note(t.reconnect); }))
			.on(LK.RoomEvent.Reconnected, mine(function () { note(''); }))
			.on(LK.RoomEvent.Disconnected, function (reason) {
				if (r !== room) {
					return; // closed by us (leaving, moving)
				}
				var R = LK.DisconnectReason || {};
				if (reason === R.CLIENT_INITIATED || reason === R.DUPLICATE_IDENTITY || reason === R.PARTICIPANT_REMOVED) {
					leave();
					showLobby(t.left); // left, opened on another device, or taken out: no way back by itself
					return;
				}
				comeBack(t.backLost); // the network, the service, the room closed or moved: back in (or the end, if it ended)
			});
	}

	// the teacher turned her microphone or camera off: the recording goes quiet / dark too (it is made from copies)
	function recMute(pub, off) {
		if (!pub || !rec.clones || !LK) {
			return;
		}
		var k = pub.source === LK.Track.Source.Microphone ? 'microphone' : (pub.source === LK.Track.Source.Camera ? 'camera' : '');
		if (k && rec.clones[k]) {
			rec.clones[k].enabled = !off;
		}
		if (k && bak.clones && bak.clones[k]) {
			bak.clones[k].enabled = !off;
		}
	}

	// out of the room for a moment (moving, or the connection dropped): the recording and the music go on
	function softLeave() {
		if (room) {
			var r = room;
			room = null;
			try { r.disconnect(); } catch (e) { /* gone */ }
		}
		mainEl.innerHTML = '';
		tilesEl.innerHTML = '';
		stage.querySelectorAll('audio[data-for]').forEach(function (x) { x.remove(); });
		music.pub = null;
		music.publishing = false;
		closePops();
	}

	function enter(resume) {
		return api('/join', { method: 'POST' }).then(function (j) {
			return enterWith(j, resume);
		});
	}

	function enterWith(j, resume) {
		join = j;
		curGen = j.gen || 0;
		return loadLK().then(function (L) {
			LK = L;
			if (resume) {
				softLeave();
			} else {
				leave();
			}
			room = new LK.Room({
				adaptiveStream: true,
				dynacast: true,
				videoCaptureDefaults: { resolution: LK.VideoPresets.h720.resolution },
				publishDefaults: { simulcast: true }
			});
			wire(room);
			var r = room;
			return room.connect(join.url, join.token, { autoSubscribe: seesEveryone() }).then(function () {
				if (r !== room) {
					return null;
				}
				return entered(resume);
			});
		});
	}

	function entered(resume) {
		lobby.hidden = true;
		stage.hidden = false;
		if (!resume) {
			stageMode(true);
		}
		room.startAudio().catch(function () {});
		room.remoteParticipants.forEach(function (p) {
			if (seesEveryone() || isTeacher(p)) {
				ensureTile(p, false);
			}
			subscribeTeacher(p);
		});
		if (cfg.owner) {
			ensureTile(room.localParticipant, true);
		}
		controls();
		refresh();
		clock();
		clearInterval(clockTimer);
		clockTimer = setInterval(clock, 15000);
		var publish = cfg.owner ? room.localParticipant.enableCameraAndMicrophone() : Promise.resolve();
		return publish.catch(function (e) { note(deviceError(e)); }).then(function () {
			return cfg.owner ? applySavedDevices() : null;
		}).then(function () {
			if (!cfg.owner) {
				return;
			}
			ownerBar.hidden = false;
			if (!resume) {
				teacherSteps(true);
				if (join.record) {
					// Áron, 14 December: „a felvétel indítása … manuálisan Olivia indítsa el, mikor már mindenki beért” –
					// no automatic start; the Record button glows until she presses it
					setRec(false);
				}
				startIntro(join.intro);
			} else {
				if (join.record) {
					setRec(rec.on);
				}
				teacherSteps();
				if (music.el && !music.el.paused) {
					musicPublish(); // the music plays on: to the new room
				}
			}
		});
	}

	// over the picture while the browser takes us back in
	function showBack(text) {
		if (!backEl) {
			if (!text) {
				return;
			}
			backEl = el('div', 'oys-live__back');
			backEl.setAttribute('role', 'status');
			backEl.appendChild(el('span', 'oys-live__spin'));
			backEl.appendChild(el('p', 'oys-live__back-title'));
			backEl.appendChild(el('p', 'oys-live__back-text', t.backText));
			stage.appendChild(backEl);
		}
		backEl.querySelector('.oys-live__back-title').textContent = text || '';
		backEl.hidden = !text;
		barEl.classList.toggle('is-busy', !!text);
	}

	function comeBack(text) {
		if (back.on) {
			return;
		}
		back.on = true;
		back.tries = 0;
		softLeave();
		showBack(text || t.backLost);
		tryBack();
	}

	function tryBack() {
		clearTimeout(back.timer);
		if (!back.on) {
			return;
		}
		back.tries++;
		// the teacher: two failed tries in the same room → the class moves to a new one (the server picks the project)
		var go = cfg.owner && back.tries % 3 === 0
			? api('/failover', { method: 'POST', body: { gen: curGen, reason: 'connect' } }).then(function (j) { return enterWith(j, true); })
			: enter(true);
		go.then(function () {
			back.on = false;
			showBack('');
			note(t.backIn, 4000);
		}, function (err) {
			if (!back.on) {
				return; // she left meanwhile
			}
			if (err && err.code === 'oys_live_over') {
				back.on = false;
				showBack('');
				leave();
				showLobby(t.ended);
				joinBtn.disabled = true;
				setTimeout(function () { window.location.reload(); }, 3000); // the page after the class: chat, recording
				return;
			}
			back.timer = setTimeout(tryBack, Math.min(10000, 1000 * Math.pow(2, back.tries - 1)));
		});
	}

	// the chat poll: the class is in another room now → over we go
	window.oysLiveGen = function (g) {
		if (room && !back.on && g !== curGen) {
			comeBack(t.moving);
		}
	};

	// the teacher: More → „New room”
	function newRoom() {
		if (!room || back.on || !window.confirm(t.newRoomAsk)) {
			return;
		}
		back.on = true;
		back.tries = 0;
		showBack(t.moving);
		api('/failover', { method: 'POST', body: { gen: curGen, reason: 'manual' } }).then(function (j) {
			return enterWith(j, true);
		}).then(function () {
			back.on = false;
			showBack('');
			note(t.backIn, 4000);
		}, function () {
			softLeave();
			tryBack();
		});
	}

	// the emergency link (another service): a big button on every participant's screen; the teacher switches it on and off
	var sosEl = null;
	var sosItem = null;
	window.oysLiveSos = function (url) {
		cfg.sos = url || '';
		if (!sosEl) {
			if (!url) {
				return;
			}
			sosEl = el('div', 'oys-live__sos');
			sosEl.setAttribute('role', 'alert');
			root.appendChild(sosEl);
		}
		sosEl.hidden = !url || !!cfg.owner;
		sosEl.innerHTML = '';
		if (url && !cfg.owner) {
			sosEl.appendChild(el('p', 'oys-live__sos-title', t.sosTitle));
			sosEl.appendChild(el('p', 'oys-live__sos-text', t.sosText));
			var a = el('a', 'btn btn--primary oys-live__sos-go', t.sosGo);
			a.href = url;
			a.target = '_blank';
			a.rel = 'noopener';
			sosEl.appendChild(a);
		}
		if (sosItem) {
			sosItem.querySelector('span').textContent = url ? t.sosOff : t.sosOn;
		}
	};
	function sosToggle() {
		var on = !cfg.sos;
		if (on && !window.confirm(t.sosAsk)) {
			return;
		}
		if (on && cfg.sosUrl) {
			window.open(cfg.sosUrl, '_blank', 'noopener'); // she starts the meeting there herself
		}
		api('/sos', { method: 'POST', body: { on: on } }).then(function (j) {
			window.oysLiveSos(j.sos || '');
			note(on ? t.sosSent : t.sosBack, 6000);
		}, function (err) {
			note(err.message, 8000);
		});
	}

	if (cfg.sos) {
		window.oysLiveSos(cfg.sos); // already sent there before this page opened
	}

	joinBtn.addEventListener('click', function () {
		if (cfg.owner && musicBox) {
			musicCtx(); // started by this click, so the music and its recording mix may sound later
		}
		joinBtn.disabled = true;
		joinBtn.textContent = t.joining;
		enter(false).catch(function (err) {
			leave();
			showLobby(err.message || t.error);
		});
	});
})();
