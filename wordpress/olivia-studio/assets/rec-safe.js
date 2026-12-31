/*
 * Áron, 30 December („erre legyen mindig valami backup, hogy visszanézhető legyen teljes mértékben egy óra”): every
 * piece of a recording is kept in the teacher's browser (IndexedDB) until the server says it has it. A piece that could
 * not be sent – the connection dropped, the page was closed, the class is over – goes up the next time the teacher opens
 * a class or the studio; the server joins it to its recording (or, if that is already finished, adds it as a part).
 * Used by live.js (the class page) and hub.js (the studio). Plain JavaScript, no build step.
 */
(function () {
	'use strict';
	if (window.OYSRecSafe) {
		return;
	}
	var dbp = null;

	function open() {
		if (!dbp) {
			dbp = new Promise(function (ok) {
				try {
					var r = window.indexedDB.open('oys-rec', 1);
					r.onupgradeneeded = function () { r.result.createObjectStore('pieces', { keyPath: 'k' }); };
					r.onsuccess = function () { ok(r.result); };
					r.onerror = r.onblocked = function () { ok(null); };
				} catch (e) {
					ok(null); // a private window, storage off: the pieces are only in the page's memory, as before
				}
			});
		}
		return dbp;
	}

	function run(mode, fn) {
		return open().then(function (db) {
			if (!db) {
				return null;
			}
			return new Promise(function (ok) {
				var req = null;
				try {
					var t = db.transaction('pieces', mode);
					req = fn(t.objectStore('pieces'));
					t.oncomplete = function () { ok(req ? req.result : null); };
					t.onerror = t.onabort = function () { ok(null); };
				} catch (e) {
					ok(null);
				}
			});
		});
	}

	function bytes(blob) {
		return blob.arrayBuffer ? blob.arrayBuffer() : new Response(blob).arrayBuffer();
	}

	var api = {
		busy: false,
		key: function (base, id, seq) { return base + '|' + id + '|' + ('0000000' + seq).slice(-8); },
		// { k, api, id, seq, blob, last, seconds }
		put: function (item) {
			return bytes(item.blob).then(function (data) {
				if (item.done) {
					return null; // sent already
				}
				return run('readwrite', function (s) {
					return s.put({ k: item.k, api: item.api, id: item.id, seq: item.seq, data: data, last: !!item.last, seconds: item.seconds || 0, at: Date.now() });
				});
			}).then(function () {
				if (item.done) {
					return api.del(item.k); // sent while it was being kept
				}
				return null;
			}).catch(function () { return null; });
		},
		del: function (k) { return run('readwrite', function (s) { return s.delete(k); }); },
		all: function () { return run('readonly', function (s) { return s.getAll(); }).then(function (x) { return x || []; }); },
		// one piece to the server; resolves when the server has it (also when it had it already)
		send: function (it, nonce, gap) {
			var h = { 'Content-Type': 'application/octet-stream' };
			if (nonce) {
				h['X-WP-Nonce'] = nonce;
			}
			return fetch(it.api + '/rec/' + it.id + '/chunk?seq=' + it.seq + (gap ? '&gap=1' : ''), { method: 'POST', headers: h, credentials: 'same-origin', body: it.blob || new Blob([it.data]) }).then(function (r) {
				return r.json().catch(function () { return {}; }).then(function (j) {
					var seq = j && j.data && typeof j.data.seq === 'number' ? j.data.seq : -1;
					if (r.ok || seq > it.seq) {
						return j;
					}
					// a piece before this one was lost (it could not be kept): the rest goes on after it, the server steps
					// over the spot – only for kept pieces (the page's own queue never skips one)
					if (r.status === 409 && seq >= 0 && seq < it.seq && !gap && !it.blob) {
						return api.send(it, nonce, true);
					}
					var e = new Error('upload');
					e.status = r.status;
					e.gone = r.status === 410 || r.status === 404; // the recording is not on the server any more
					throw e;
				});
			});
		},
		stop: function (it, nonce) {
			var h = { 'Content-Type': 'application/json' };
			if (nonce) {
				h['X-WP-Nonce'] = nonce;
			}
			return fetch(it.api + '/rec/' + it.id + '/stop', { method: 'POST', headers: h, credentials: 'same-origin', body: JSON.stringify({ seconds: it.seconds || 0 }) }).then(function () {}, function () {});
		},
		// everything kept, each recording's pieces in order; it stops at the first piece the network does not take (the
		// next try sends it). skip(piece): the ones the page is sending itself. Resolves with how many went up.
		flush: function (nonce, skip) {
			if (api.busy) {
				return Promise.resolve(0);
			}
			api.busy = true;
			var sent = 0;
			return api.all().then(function (items) {
				items.sort(function (a, b) { return a.k < b.k ? -1 : (a.k > b.k ? 1 : 0); });
				var i = 0;
				function next() {
					if (i >= items.length) {
						return sent;
					}
					var it = items[i++];
					if (skip && skip(it)) {
						return next();
					}
					if (Date.now() - (it.at || 0) > 21 * 86400000) {
						return api.del(it.k).then(next); // three weeks old: the server has deleted that class's recording
					}
					return api.send(it, nonce, false).then(function () {
						sent++;
						return api.del(it.k).then(function () { return it.last ? api.stop(it, nonce) : null; }).then(next);
					}, function (e) {
						return e && e.gone ? api.del(it.k).then(next) : sent;
					});
				}
				return next();
			}).then(function (n) {
				api.busy = false;
				return n;
			}, function () {
				api.busy = false;
				return sent;
			});
		}
	};
	window.OYSRecSafe = api;
})();
