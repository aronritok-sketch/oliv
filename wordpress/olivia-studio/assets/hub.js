/**
 * The Hub (Studio → Hub): Today, Conversations (messages, class chats, requests), More, My settings.
 * Plain JavaScript, no build step. Talks to OYS_Hub's REST routes (OYS_HUB.root) with the WordPress REST nonce.
 * Phone: one panel at a time, tabs at the bottom; desktop: list, conversation and the customer's card side by side.
 */
( function () {
	'use strict';
	const B = window.OYS_HUB;
	const root = document.getElementById( 'oys-hub' );
	if ( ! B || ! root ) {
		return;
	}
	const T = B.i18n;

	/* ---------- helpers ---------- */
	const esc = ( s ) => String( s == null ? '' : s ).replace( /[&<>"']/g, ( c ) => ( { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ] ) );
	const fmt = ( s, ...a ) => { let i = 0; return String( s ).replace( /%(\d\$)?[sd]/g, ( m, n ) => a[ n ? parseInt( n, 10 ) - 1 : i++ ] ); };
	const linkify = ( s ) => esc( s ).replace( /(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener">$1</a>' ).replace( /\n/g, '<br>' );
	const $ = ( sel, el ) => ( el || root ).querySelector( sel );
	const $$ = ( sel, el ) => Array.from( ( el || root ).querySelectorAll( sel ) );
	const icon = ( name ) => '<svg class="hub-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + ( ICONS[ name ] || '' ) + '</svg>';
	const ICONS = {
		home: '<path d="M4 11 12 4l8 7v8.5a1 1 0 0 1-1 1h-4.5V15h-5v5.5H5a1 1 0 0 1-1-1z"/>',
		chat: '<path d="M4.5 6.5a2 2 0 0 1 2-2h11a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H11l-4.5 3.5V16.5h0a2 2 0 0 1-2-2z"/>',
		calendar: '<rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 9.5h17M8 3v4M16 3v4"/>',
		grid: '<rect x="4" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.5"/>',
		gear: '<circle cx="12" cy="12" r="3"/><path d="M19 12a7 7 0 0 0-.1-1.2l2-1.5-2-3.4-2.3.9a7 7 0 0 0-2-1.2L14.2 3h-4.4l-.4 2.6a7 7 0 0 0-2 1.2l-2.3-.9-2 3.4 2 1.5A7 7 0 0 0 5 12c0 .4 0 .8.1 1.2l-2 1.5 2 3.4 2.3-.9a7 7 0 0 0 2 1.2l.4 2.6h4.4l.4-2.6a7 7 0 0 0 2-1.2l2.3.9 2-3.4-2-1.5c.1-.4.1-.8.1-1.2z"/>',
		back: '<path d="M15 5l-7 7 7 7"/>',
		send: '<path d="M4 12 20 4l-5 16-3-7z"/><path d="m12 13 8-9"/>',
		camera: '<path d="M4 8.5h3.2l1.6-2.3h6.4l1.6 2.3H20v10.5H4z"/><circle cx="12" cy="13.4" r="3.3"/>',
		bolt: '<path d="M13 3 5 13.5h6L10 21l8-10.5h-6z"/>',
		info: '<circle cx="12" cy="12" r="8.5"/><path d="M12 11v5.5M12 7.8v.2"/>',
		check: '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
		plus: '<path d="M12 5v14M5 12h14"/>',
		search: '<circle cx="11" cy="11" r="6.5"/><path d="m16 16 4 4"/>',
		x: '<path d="M6 6l12 12M18 6 6 18"/>',
		play: '<path d="M8.5 5.5v13l10-6.5z"/>',
		down: '<path d="M12 4v11M7 10.5l5 5 5-5M5 20h14"/>',
		video: '<rect x="3.5" y="6.5" width="12" height="11" rx="2"/><path d="m15.5 10.5 5-3v9l-5-3z"/>',
		list: '<path d="M9 6.5h11M9 12h11M9 17.5h11M4.5 6.5h.01M4.5 12h.01M4.5 17.5h.01"/>',
		star: '<path d="m12 4 2.4 5 5.4.6-4 3.7 1.1 5.4L12 16l-4.9 2.7 1.1-5.4-4-3.7 5.4-.6z"/>',
		users: '<circle cx="9" cy="8" r="3.2"/><path d="M3.5 19c.6-3.2 2.8-5 5.5-5s4.9 1.8 5.5 5"/><circle cx="17" cy="9" r="2.5"/><path d="M15.5 14.2c2.4.2 4.2 1.9 4.8 4.8"/>',
		user: '<circle cx="12" cy="8" r="3.5"/><path d="M5 20c.8-3.8 3.6-6 7-6s6.2 2.2 7 6"/>',
		card: '<rect x="3" y="5.5" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h4"/>',
		tag: '<path d="M3.5 12.5V4.5h8l9 9-8 8z"/><circle cx="8" cy="9" r="1.4"/>',
		gift: '<rect x="3.5" y="9" width="17" height="11.5" rx="1"/><path d="M3.5 12.5h17M12 9v11.5"/><path d="M12 9c-1.5-3.5-5.5-4-5.5-1.5S9.5 9 12 9zm0 0c1.5-3.5 5.5-4 5.5-1.5S14.5 9 12 9z"/>',
		percent: '<path d="M6 18 18 6"/><circle cx="7.5" cy="7.5" r="2"/><circle cx="16.5" cy="16.5" r="2"/>',
		mail: '<rect x="3.5" y="5.5" width="17" height="13" rx="1.5"/><path d="m4 7 8 6 8-6"/>',
		chart: '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
		teacher: '<circle cx="12" cy="7" r="3"/><path d="M6 20v-3.5A3.5 3.5 0 0 1 9.5 13h5a3.5 3.5 0 0 1 3.5 3.5V20"/>',
		globe: '<circle cx="12" cy="12" r="8.5"/><path d="M3.5 12h17M12 3.5c2.5 2.5 3.5 5.4 3.5 8.5s-1 6-3.5 8.5c-2.5-2.5-3.5-5.4-3.5-8.5s1-6 3.5-8.5z"/>',
		bell: '<path d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 2h-15z"/><path d="M10 20.5a2 2 0 0 0 4 0"/>',
		phone: '<path d="M6.5 3.5h3l1.5 4-2 1.5a10 10 0 0 0 6 6l1.5-2 4 1.5v3a2 2 0 0 1-2 2A16 16 0 0 1 4.5 5.5a2 2 0 0 1 2-2z"/>',
		note: '<path d="M5 4.5h14v10l-5 5H5z"/><path d="M14 19.5v-5h5"/>',
		heart: '<path d="M12 20s-7.5-4.6-7.5-10A4.3 4.3 0 0 1 12 7.4 4.3 4.3 0 0 1 19.5 10c0 5.4-7.5 10-7.5 10z"/>',
		logout: '<path d="M14 4.5h4.5a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H14M10 16l-4-4 4-4M6 12h10"/>',
		lock: '<rect x="5" y="10.5" width="14" height="10" rx="2"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/>',
		clock: '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
		book: '<path d="M4.5 5.5c2.5-1 5-1 7.5.5v13c-2.5-1.5-5-1.5-7.5-.5zM19.5 5.5c-2.5-1-5-1-7.5.5v13c2.5-1.5 5-1.5 7.5-.5z"/>',
		mobile: '<rect x="7" y="3" width="10" height="18" rx="2"/><path d="M11 17.5h2"/>',
		link: '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7L11.5 6.8"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1.5-1.5"/>',
	};
	const api = async ( path, opts = {} ) => {
		const o = { method: opts.method || 'GET', credentials: 'same-origin', headers: { 'X-WP-Nonce': B.nonce } };
		if ( opts.form ) {
			o.body = opts.form;
		} else if ( opts.json ) {
			o.headers[ 'Content-Type' ] = 'application/json';
			o.body = JSON.stringify( opts.json );
		}
		const r = await fetch( B.root + path, o );
		const data = await r.json().catch( () => ( {} ) );
		if ( ! r.ok ) {
			throw new Error( data && data.message ? data.message : T.error );
		}
		return data;
	};
	const toast = ( msg, bad ) => {
		let t = $( '.hub-toast' );
		if ( ! t ) {
			t = document.createElement( 'div' );
			t.className = 'hub-toast';
			t.setAttribute( 'role', 'status' );
			root.appendChild( t );
		}
		t.textContent = msg;
		t.classList.toggle( 'is-bad', !! bad );
		t.classList.add( 'is-on' );
		clearTimeout( toast.t );
		toast.t = setTimeout( () => t.classList.remove( 'is-on' ), 3200 );
	};

	/* ---------- state ---------- */
	const S = {
		view: 'today',
		filter: 'all',
		q: '',
		items: [],
		counts: ( B.boot.today && B.boot.today.counts ) || { total: 0 },
		today: B.boot.today,
		me: B.boot.me,
		open: '', // „t12” / „c34”
		conv: null,
		lastId: 0,
		info: false,
		note: false,
		image: null,
		act: { cat: '', items: [], more: false, cats: {}, unread: B.activity || 0 },
	};
	const isPhone = () => window.matchMedia( '(max-width: 899px)' ).matches;
	const nudge = ( el ) => {
		if ( el && isPhone() ) {
			el.style.overflowY = 'hidden';
			void el.offsetHeight; // eslint-disable-line no-void
			el.style.overflowY = '';
		}
	};

	/* A sheet (Áron, 18 December: „nem tudok felgörgetni és ki x-elni, ha legörgettem”): a wheel over the dimmed part
	   scrolls the list, a list at its end never hands the wheel on to the page behind, and the header – the title and
	   the X, sticky in hub.css – gets a shadow once the list scrolls under it. */
	const sheetUp = ( el ) => {
		el.addEventListener( 'wheel', ( e ) => {
			const box = $( '.hub-sheet__box', el );
			const dy = e.deltaY * ( 1 === e.deltaMode ? 32 : 1 );
			if ( ! box || ! dy ) {
				return;
			}
			if ( ! box.contains( e.target ) ) {
				e.preventDefault();
				box.scrollTop += 2 === e.deltaMode ? Math.sign( dy ) * box.clientHeight : dy;
				return;
			}
			const top = box.scrollTop <= 0;
			const end = box.scrollTop + box.clientHeight >= box.scrollHeight - 1;
			if ( ( dy < 0 && top ) || ( dy > 0 && end ) ) {
				e.preventDefault();
			}
		}, { passive: false } );
		el.addEventListener( 'touchmove', ( e ) => {
			if ( e.target === el ) {
				e.preventDefault();
			}
		}, { passive: false } );
		el.addEventListener( 'scroll', ( e ) => {
			if ( e.target.classList && e.target.classList.contains( 'hub-sheet__box' ) ) {
				e.target.classList.toggle( 'is-scrolled', e.target.scrollTop > 2 );
			}
		}, true );
	};

	/* ---------- shell ---------- */
	function shell() {
		const tabs = [
			[ 'today', 'home', T.today ],
			[ 'inbox', 'chat', T.inbox ],
		].concat( B.manage ? [ [ 'alerts', 'bell', T.alerts ] ] : [] ).concat( [
			[ 'calendar', 'calendar', T.calendar ],
			[ 'recordings', 'play', T.recordings ],
			[ 'more', 'grid', T.more ],
		] );
		root.innerHTML =
			'<nav class="hub-nav" aria-label="Hub">' +
			'<div class="hub-nav__brand"><span class="hub-nav__logo">' + icon( 'heart' ) + '</span><b>' + esc( T.hub ) + '</b></div>' +
			tabs.map( ( t ) => '<button type="button" class="hub-nav__tab hub-nav__tab--' + t[ 0 ] + '" data-view="' + t[ 0 ] + '">' + icon( t[ 1 ] ) + '<span>' + esc( t[ 2 ] ) + '</span>' + ( 'inbox' === t[ 0 ] ? '<i class="hub-badge" data-badge hidden></i>' : '' ) + ( 'alerts' === t[ 0 ] ? '<i class="hub-badge" data-badge-act hidden></i>' : '' ) + '</button>' ).join( '' ) +
			'<button type="button" class="hub-nav__tab hub-nav__tab--settings" data-view="settings">' + icon( 'gear' ) + '<span>' + esc( T.settings ) + '</span></button>' +
			'</nav>' +
			'<main class="hub-main">' +
			'<section class="hub-view hub-today" data-panel="today"></section>' +
			'<section class="hub-view hub-inbox" data-panel="inbox">' +
			'<div class="hub-list"><header class="hub-list__head"><h2>' + esc( T.inbox ) + '</h2><button type="button" class="hub-btn hub-btn--round" data-new title="' + esc( T.newMsg ) + '" aria-label="' + esc( T.newMsg ) + '">' + icon( 'plus' ) + '</button></header>' +
			'<label class="hub-search">' + icon( 'search' ) + '<input type="search" placeholder="' + esc( T.search ) + '" data-q></label>' +
			'<div class="hub-chips" role="tablist">' + [ [ 'all', T.all ], [ 'unread', T.unread ], [ 'messages', T.messages ], [ 'chats', T.chats ] ].concat( B.manage ? [ [ 'requests', T.requests ] ] : [] ).concat( [ [ 'done', T.done ] ] ).map( ( c ) => '<button type="button" role="tab" class="hub-chip" data-filter="' + c[ 0 ] + '">' + esc( c[ 1 ] ) + '<i data-chip-n></i></button>' ).join( '' ) + '</div>' +
			'<ul class="hub-items" data-items></ul></div>' +
			'<div class="hub-conv" data-conv><div class="hub-conv__empty">' + icon( 'chat' ) + '<p>' + esc( T.pick ) + '</p></div></div>' +
			'<aside class="hub-ctx" data-ctx></aside>' +
			'</section>' +
			'<section class="hub-view hub-alerts" data-panel="alerts"></section>' +
			'<section class="hub-view hub-week" data-panel="calendar"></section>' +
			'<section class="hub-view hub-reports" data-panel="reports"></section>' +
			'<section class="hub-view hub-recs" data-panel="recordings"></section>' +
			'<section class="hub-view hub-more" data-panel="more"></section>' +
			'<section class="hub-view hub-settings" data-panel="settings"></section>' +
			'</main>';
		$$( '[data-view]' ).forEach( ( b ) => b.addEventListener( 'click', () => go( b.dataset.view ) ) );
		$$( '[data-filter]' ).forEach( ( b ) => b.addEventListener( 'click', () => {
			S.filter = b.dataset.filter;
			loadInbox();
		} ) );
		let qt;
		$( '[data-q]' ).addEventListener( 'input', ( e ) => {
			clearTimeout( qt );
			qt = setTimeout( () => {
				S.q = e.target.value.trim();
				loadInbox();
			}, 250 );
		} );
		$( '[data-new]' ).addEventListener( 'click', newConversation );
	}

	function go( view, push = true ) {
		S.view = view;
		root.dataset.view = view;
		$$( '[data-view]' ).forEach( ( b ) => b.classList.toggle( 'is-on', b.dataset.view === view ) );
		$$( '[data-panel]' ).forEach( ( p ) => ( p.hidden = p.dataset.panel !== view ) );
		if ( 'today' === view ) {
			renderToday();
			refreshToday();
		} else if ( 'inbox' === view ) {
			loadInbox();
		} else if ( 'alerts' === view ) {
			loadAlerts( false );
		} else if ( 'calendar' === view ) {
			loadWeek( S.week || '' );
		} else if ( 'reports' === view ) {
			loadReports( S.month || '' );
		} else if ( 'recordings' === view ) {
			loadRecs();
		} else if ( 'more' === view ) {
			renderMore();
		} else if ( 'settings' === view ) {
			renderSettings();
		}
		if ( push ) {
			history.replaceState( null, '', '#' + ( 'inbox' === view && S.open ? S.open : view ) );
		}
		window.scrollTo( 0, 0 );
	}

	function setBadges( c ) {
		S.counts = c || S.counts;
		const n = S.counts.total || 0;
		const b = $( '[data-badge]' );
		if ( b ) {
			b.hidden = ! n;
			b.textContent = n > 99 ? '99+' : n;
		}
		$$( '[data-filter]' ).forEach( ( el ) => {
			const k = { unread: S.counts.total, messages: S.counts.messages, chats: S.counts.chats, requests: S.counts.requests }[ el.dataset.filter ];
			const i = $( '[data-chip-n]', el );
			i.textContent = k ? k : '';
			el.classList.toggle( 'is-on', el.dataset.filter === S.filter );
			el.setAttribute( 'aria-selected', el.dataset.filter === S.filter ? 'true' : 'false' );
		} );
		document.title = ( n ? '(' + n + ') ' : '' ) + document.title.replace( /^\(\d+\+?\)\s*/, '' );
	}

	/* ---------- Notifications: everything on the website (OYS_Activity) ---------- */
	function setActBadge( n ) {
		S.act.unread = n || 0;
		const b = $( '[data-badge-act]' );
		if ( b ) {
			b.hidden = ! S.act.unread;
			b.textContent = S.act.unread > 99 ? '99+' : S.act.unread;
		}
	}
	async function loadAlerts( more ) {
		const p = $( '[data-panel="alerts"]' );
		if ( ! p ) {
			return;
		}
		if ( ! more && ! S.act.items.length ) {
			p.innerHTML = '<h1 class="hub-title">' + esc( T.alerts ) + '</h1><p class="hub-muted">' + esc( T.loading ) + '</p>';
		}
		const list = S.act.items;
		const before = more && list.length ? list[ list.length - 1 ].id : 0;
		try {
			const d = await api( 'activity?cat=' + encodeURIComponent( S.act.cat ) + ( before ? '&before=' + before : '' ) );
			S.act.items = more ? list.concat( d.items ) : d.items;
			S.act.more = d.more;
			S.act.cats = d.cats || {};
			setActBadge( d.unread );
			renderAlerts();
			const top = S.act.items.length ? S.act.items[ 0 ].id : 0;
			// seen once the whole list was on the screen (a filtered list leaves the rest new)
			if ( ! more && ! S.act.cat && d.unread && top && 'alerts' === S.view ) {
				const r = await api( 'activity/seen', { method: 'POST', json: { upto: top } } );
				setActBadge( r.unread );
			}
		} catch ( e ) {
			toast( e.message, true );
		}
	}
	function renderAlerts() {
		const p = $( '[data-panel="alerts"]' );
		const cats = B.actCats || {};
		let h = '<h1 class="hub-title">' + esc( T.alerts ) + '</h1><p class="hub-muted hub-act-help">' + esc( T.alertsHelp ) + '</p>' +
			'<div class="hub-chips" role="tablist">' + [ [ '', T.all ] ].concat( Object.keys( cats ).map( ( k ) => [ k, cats[ k ] ] ) ).map( ( c ) => '<button type="button" role="tab" class="hub-chip' + ( S.act.cat === c[ 0 ] ? ' is-on' : '' ) + '" aria-selected="' + ( S.act.cat === c[ 0 ] ? 'true' : 'false' ) + '" data-actcat="' + c[ 0 ] + '">' + esc( c[ 1 ] ) + '<i>' + ( c[ 0 ] && S.act.cats[ c[ 0 ] ] ? S.act.cats[ c[ 0 ] ] : '' ) + '</i></button>' ).join( '' ) + '</div>';
		if ( ! S.act.items.length ) {
			h += '<div class="hub-card hub-act-empty">' + icon( 'bell' ) + '<p>' + esc( T.alertsNone ) + '</p></div>';
		} else {
			let day = '';
			S.act.items.forEach( ( it, i ) => {
				if ( it.day !== day ) {
					h += ( day ? '</ul>' : '' ) + '<h2 class="hub-act-day">' + esc( it.dayLabel ) + '</h2><ul class="hub-act-list">';
					day = it.day;
				}
				const go = it.open || it.url;
				const inner = '<span class="hub-act-ic">' + icon( it.icon ) + '</span>' +
					'<span class="hub-act-txt"><b>' + esc( it.title ) + '</b>' + ( it.detail ? '<small>' + esc( it.detail ) + '</small>' : '' ) + '</span>' +
					'<span class="hub-act-meta"><time>' + esc( it.time ) + '</time>' + ( it.new ? '<em>' + esc( T.alertsNew ) + '</em>' : '' ) + ( it.test ? '<em class="is-test">' + esc( T.alertsTest ) + '</em>' : '' ) + '</span>';
				h += '<li class="hub-act-item hub-act--' + esc( it.cat ) + ( it.new ? ' is-new' : '' ) + '">' + ( go ? '<button type="button" data-act="' + i + '" title="' + esc( T.alertsOpen ) + '">' + inner + '</button>' : '<div>' + inner + '</div>' ) + '</li>';
			} );
			h += '</ul>' + ( S.act.more ? '<p class="hub-more"><button type="button" class="hub-btn" data-actmore>' + esc( T.alertsMore ) + '</button></p>' : '' );
		}
		p.innerHTML = h;
		$$( '[data-actcat]', p ).forEach( ( b ) => b.addEventListener( 'click', () => {
			S.act.cat = b.dataset.actcat;
			S.act.items = [];
			loadAlerts( false );
		} ) );
		$$( '[data-act]', p ).forEach( ( b ) => b.addEventListener( 'click', () => {
			const it = S.act.items[ parseInt( b.dataset.act, 10 ) ];
			if ( ! it ) {
				return;
			}
			if ( /^[tc]\d+$/.test( it.open ) ) {
				go( 'inbox' );
				openItem( it.open );
			} else if ( /^s\d+$/.test( it.open ) ) {
				go( 'calendar' );
				openSheet( parseInt( it.open.slice( 1 ), 10 ) );
			} else if ( it.url ) {
				window.location.href = it.url;
			}
		} ) );
		const m = $( '[data-actmore]', p );
		if ( m ) {
			m.addEventListener( 'click', () => loadAlerts( true ) );
		}
	}

	/* ---------- Today ---------- */
	function renderToday() {
		const d = S.today || { classes: [], counts: {} };
		const c = d.counts || {};
		const wait = [
			[ 'messages', c.messages, T.newMessages, 'chat' ],
			[ 'chats', c.chats, T.chatUnread, 'users' ],
		].concat( B.manage ? [ [ 'requests', c.requests, T.newRequests, 'star' ] ] : [] );
		const any = wait.some( ( w ) => w[ 1 ] );
		let h = '<header class="hub-hello"><p class="hub-hello__date">' + esc( B.today ) + '</p><h1>' + esc( fmt( T.hi, B.name ) ) + '</h1></header>';
		h += '<section class="hub-block"><h2 class="hub-h">' + esc( T.needsYou ) + '</h2>';
		h += any ? '<div class="hub-wait">' + wait.map( ( w ) => '<button type="button" class="hub-wait__item' + ( w[ 1 ] ? ' is-hot' : '' ) + '" data-goto="' + w[ 0 ] + '">' + icon( w[ 3 ] ) + '<b>' + ( w[ 1 ] || 0 ) + '</b><span>' + esc( w[ 2 ] ) + '</span></button>' ).join( '' ) + '</div>' : '<p class="hub-clear">' + esc( T.allClear ) + '</p>';
		h += '</section>';
		if ( B.notes ) {
			// Áron, 26 November: „legyen egy emlékeztető … ami utána küldi értesítést Oliviának”
			const ns = d.notes || [];
			h += '<section class="hub-block"><h2 class="hub-h">' + esc( T.notesTitle ) + '</h2>' + ( ns.length
				? '<ul class="hub-notes">' + ns.map( ( n ) => '<li class="hub-note' + ( n.due ? ' is-due' : '' ) + '"><a href="' + esc( B.notes + '#note-' + n.id ) + '">' + icon( 'clock' ) + '<span><b>' + esc( n.title ) + '</b><small>' + ( n.due ? esc( T.notesDue ) + ' · ' : '' ) + esc( n.when ) + '</small></span></a></li>' ).join( '' ) + '</ul>'
				: '<p class="hub-muted">' + esc( T.notesNone ) + '</p>' )
				+ '<p class="hub-more"><a href="' + esc( B.notes ) + '">' + esc( T.notesAll ) + ' →</a></p></section>';
		}
		if ( d.tomark && d.tomark.length ) {
			// Áron: „óra után nagyon egyszerűen … ki jött, ki nem jött el”
			h += '<section class="hub-block"><h2 class="hub-h">' + esc( T.afterClass ) + '</h2><div class="hub-tomark">' + d.tomark.map( ( c ) => '<button type="button" class="hub-tomark__item" data-sheet="' + c.id + '">' + icon( 'check' ) + '<span><b>' + esc( c.title ) + '</b><small>' + esc( c.day + ' ' + c.time ) + ' · ' + esc( fmt( T.toMark, c.open ) ) + '</small></span>' + icon( 'back' ) + '</button>' ).join( '' ) + '</div></section>';
		}
		if ( d.recs && d.recs.length ) {
			// Áron, 18 December: „a stúdió hubba tedd bele a felvételeket is, hogy könnyen el lehessen érni”
			h += '<section class="hub-block"><h2 class="hub-h">' + esc( T.recNew ) + '</h2><ul class="hub-recs__list">' + d.recs.map( recRow ).join( '' ) + '</ul>' +
				'<p class="hub-more"><button type="button" class="hub-link-btn" data-goview="recordings">' + esc( T.recAll ) + ' →</button></p></section>';
		}
		h += '<section class="hub-block"><h2 class="hub-h">' + esc( T.nextClasses ) + '</h2>';
		if ( ! d.classes.length ) {
			h += '<p class="hub-muted">' + esc( T.noClasses ) + '</p>';
		}
		h += '<div class="hub-classes">' + d.classes.map( classCard ).join( '' ) + '</div></section>';
		if ( d.passes && d.passes.length ) {
			// Áron: „egy összesítő, hogy mennyi érvényes bérlet van még, meg annyi zárolt”
			h += '<section class="hub-block"><h2 class="hub-h">' + esc( T.passesTitle ) + '</h2><div class="hub-sums">' +
				d.passes.map( ( r ) => '<div class="hub-sum' + ( r.tone ? ' hub-sum--' + esc( r.tone ) : '' ) + '">' + icon( r.icon ) + '<span class="hub-sum__label">' + esc( r.label ) + '</span><b class="hub-sum__val">' + esc( r.value ) + '</b>' + ( r.note ? '<small>' + esc( r.note ) + '</small>' : '' ) + '</div>' ).join( '' ) +
				'</div>' + ( B.customers ? '<p class="hub-more"><a href="' + esc( B.customers ) + '">' + esc( T.allCustomers ) + ' →</a></p>' : '' ) + '</section>';
		}
		if ( d.kpis ) {
			h += '<section class="hub-block"><h2 class="hub-h">' + esc( T.numbers ) + '</h2><div class="hub-kpis">' + d.kpis.map( ( k ) => '<div class="hub-kpi"><span>' + esc( k[ 0 ] ) + '</span><b>' + esc( k[ 1 ] ) + '</b></div>' ).join( '' ) + '</div>';
			if ( d.payments && d.payments.length ) {
				h += '<p class="hub-more"><button type="button" class="hub-link-btn" data-goview="reports">' + esc( T.reports ) + ' →</button></p>';
				h += '<h3 class="hub-h3">' + esc( T.payments ) + '</h3><ul class="hub-pay">' + d.payments.map( ( p ) => '<li><span><b>' + esc( p.who ) + '</b><small>' + esc( p.what ) + '</small></span><span class="hub-pay__amt">' + esc( p.amount ) + '<small>' + esc( p.when ) + '</small></span></li>' ).join( '' ) + '</ul>';
			}
			h += '</section>';
		}
		const p = $( '[data-panel="today"]' );
		p.innerHTML = h;
		$$( '[data-goto]', p ).forEach( ( b ) => b.addEventListener( 'click', () => {
			S.filter = b.dataset.goto;
			go( 'inbox' );
		} ) );
		$$( '[data-chat]', p ).forEach( ( b ) => b.addEventListener( 'click', () => openItem( 'c' + b.dataset.chat ) ) );
		$$( '[data-person]', p ).forEach( ( b ) => b.addEventListener( 'click', () => startWith( parseInt( b.dataset.person, 10 ) ) ) );
		$$( '[data-sheet]', p ).forEach( ( b ) => b.addEventListener( 'click', () => openSheet( parseInt( b.dataset.sheet, 10 ) ) ) );
		$$( '[data-goview]', p ).forEach( ( b ) => b.addEventListener( 'click', () => go( b.dataset.goview ) ) );
		$$( '[data-rec]', p ).forEach( ( b ) => b.addEventListener( 'click', () => playRec( d.recs[ parseInt( b.dataset.rec, 10 ) ] ) ) );
	}

	/* ---------- The week (Áron: „heti nézetes naptár is legyen”) ---------- */
	async function loadWeek( start ) {
		const p = $( '[data-panel="calendar"]' );
		if ( ! S.weekData ) {
			p.innerHTML = '<p class="hub__loading">' + esc( T.loading ) + '</p>';
		}
		try {
			S.weekData = await api( 'week' + ( start ? '?start=' + encodeURIComponent( start ) : '' ) );
			S.week = S.weekData.start;
			renderWeek();
		} catch ( e ) {
			toast( e.message, true );
		}
	}
	function renderWeek() {
		const w = S.weekData;
		const p = $( '[data-panel="calendar"]' );
		const cal = B.links.find( ( l ) => 'calendar' === l[ 0 ] );
		let h = '<header class="hub-weekbar"><button type="button" class="hub-btn hub-btn--icon" data-wk="' + w.prev + '" aria-label="' + esc( T.prevWeek ) + '">' + icon( 'back' ) + '</button>' +
			'<div class="hub-weekbar__t"><h1 class="hub-title">' + esc( T.calendar ) + '</h1><p>' + esc( w.label ) + '</p></div>' +
			'<button type="button" class="hub-btn hub-btn--icon hub-btn--next" data-wk="' + w.next + '" aria-label="' + esc( T.nextWeek ) + '">' + icon( 'back' ) + '</button></header>' +
			'<p class="hub-weektools">' + ( w.this ? '' : '<button type="button" class="hub-btn hub-btn--sm" data-wk="">' + esc( T.thisWeek ) + '</button>' ) +
			( cal ? '<a class="hub-btn hub-btn--sm hub-btn--ghost" href="' + esc( cal[ 2 ] ) + '">' + icon( 'plus' ) + esc( T.editCalendar ) + '</a>' : '' ) + '</p><div class="hub-days">';
		w.days.forEach( ( d ) => {
			h += '<section class="hub-day' + ( d.today ? ' is-today' : '' ) + ( d.classes.length ? '' : ' is-empty' ) + '"><h2 class="hub-day__h"><b>' + esc( d.name ) + '</b><span>' + esc( d.day ) + '</span></h2>';
			h += d.classes.length ? d.classes.map( ( c ) => {
				const state = c.now ? '<i class="hub-tag hub-tag--hot">LIVE</i>' : ''; // no „who came?” any more (Áron, 15 December)
				return '<button type="button" class="hub-wclass' + ( c.over ? ' is-over' : '' ) + '" data-sheet="' + c.id + '"><span class="hub-wclass__time">' + esc( c.time ) + '</span><span class="hub-wclass__body"><b>' + esc( c.title ) + '</b><small>' + esc( fmt( T.booked, c.booked, c.capacity ) ) + '</small></span>' + state + '</button>';
			} ).join( '' ) : '<p class="hub-day__none">' + esc( T.noClassDay ) + '</p>';
			h += '</section>';
		} );
		p.innerHTML = h + '</div>';
		$$( '[data-wk]', p ).forEach( ( b ) => b.addEventListener( 'click', () => loadWeek( b.dataset.wk ) ) );
		$$( '[data-sheet]', p ).forEach( ( b ) => b.addEventListener( 'click', () => openSheet( parseInt( b.dataset.sheet, 10 ) ) ) );
	}

	/* ---------- A class's list: who is booked, and the teacher edits it (Áron, 15 December: no „came / did not come” –
	   the pass rules count the class; someone writes on Messenger that they can't come → she cancels them here) ---------- */
	async function openSheet( id ) {
		let el = document.querySelector( '.hub-sheet--class' );
		if ( ! el ) {
			el = document.createElement( 'div' );
			el.className = 'hub-sheet hub-sheet--class';
			el.setAttribute( 'role', 'dialog' );
			el.setAttribute( 'aria-modal', 'true' );
			root.appendChild( el );
			sheetUp( el );
		}
		el.innerHTML = '<div class="hub-sheet__box"><p class="hub__loading">' + esc( T.loading ) + '</p></div>';
		try {
			renderSheet( await api( 'class/' + id ) );
		} catch ( e ) {
			el.remove();
			toast( e.message, true );
		}
	}
	/* What people need for the class (Olívia, 31 December: „jelölhessem be milyen eszköz kell majd”): the class page's
	   things first, then the usual ones; the reminder email before the class lists what is ticked. */
	function kitHtml( k ) {
		if ( ! k ) {
			return '';
		}
		const on = ( c ) => ( k.chosen ? k.chosen.indexOf( c.name ) > -1 : c.page );
		return '<section class="hub-kit" data-kit><h3 class="hub-h hub-h--sub">' + icon( 'list' ) + esc( T.kitTitle ) + '</h3>' +
			'<p class="hub-muted hub-small">' + esc( k.chosen ? T.kitChosen : T.kitNotYet ) + '</p>' +
			'<ul class="hub-kit__list">' + k.catalog.map( ( c ) => '<li><label class="hub-check"><input type="checkbox" value="' + esc( c.name ) + '"' + ( on( c ) ? ' checked' : '' ) + '> <span>' + esc( c.name ) + ( c.note ? ' <small>– ' + esc( c.note ) + '</small>' : '' ) + '</span></label></li>' ).join( '' ) + '</ul>' +
			'<label class="hub-kit__extra"><span class="hub-small">' + esc( T.kitExtra ) + '</span><input type="text" maxlength="300" data-kit-extra value="' + esc( k.extra || '' ) + '" placeholder="' + esc( T.kitExtraPh ) + '"></label>' +
			'<p class="hub-row"><button type="button" class="hub-btn hub-btn--primary" data-kit-save>' + icon( 'check' ) + esc( T.kitSave ) + '</button></p></section>';
	}
	function closeSheet() {
		const el = document.querySelector( '.hub-sheet--class' );
		if ( el ) {
			el.remove();
		}
		if ( 'calendar' === S.view ) {
			loadWeek( S.week );
		} else if ( 'today' === S.view ) {
			refreshToday();
		}
	}
	function renderSheet( d ) {
		const el = document.querySelector( '.hub-sheet--class' );
		if ( ! el ) {
			return;
		}
		const t = d.tally || {};
		const row = ( p ) => {
			const sub = [ p.first ? '' : p.visit, p.due ? '' : p.paid, p.pass, p.due ? fmt( T.dueHere, p.due ) : '' ].filter( Boolean ).join( ' · ' );
			const badge = p.first ? ' <i class="hub-tag hub-tag--hot">' + esc( T.firstClass ) + '</i>' : ( p.away ? ' <i class="hub-tag hub-tag--warn">' + esc( T.wasAway ) + '</i>' : '' );
			const room = null === p.joined ? '' : ( p.joined ? '<i class="hub-tag hub-tag--ok">' + esc( T.wasInRoom ) + '</i>' : ( d.over ? '<i class="hub-tag">' + esc( T.notInRoom ) + '</i>' : '' ) );
			return '<li class="hub-att">' +
				'<div class="hub-att__who">' + ( p.user ? '<button type="button" class="hub-att__name" data-person="' + p.user + '">' + esc( p.name ) + '</button>' : '<b class="hub-att__name">' + esc( p.name ) + '</b>' ) +
				( p.health ? ' <i class="hub-flag" title="' + esc( p.health ) + '">' + esc( T.health ) + '</i>' : '' ) + badge + room +
				'<small>' + esc( sub ) + '</small>' + ( p.health ? '<small class="hub-att__health">' + esc( p.health ) + '</small>' : '' ) + '</div>' +
				'<div class="hub-att__do" role="group">' +
				( p.due ? '<button type="button" class="hub-att__btn hub-att__btn--pay" data-collect="' + p.booking + '">' + icon( 'card' ) + '<span>' + esc( T.paidCash ) + '</span></button>' : '' ) +
				( d.canCancel ? '<button type="button" class="hub-att__btn hub-att__btn--cancel" data-cancel="' + p.booking + '" aria-expanded="false">' + icon( 'x' ) + '<span>' + esc( T.cancelBk ) + '</span></button>' : '' ) +
				'</div>' +
				( d.canCancel ? '<div class="hub-att__ask" data-ask="' + p.booking + '" hidden>' +
					'<p class="hub-att__q">' + esc( fmt( T.cancelAsk, p.name ) ) + '</p>' +
					'<p class="hub-small">' + esc( fmt( p.late ? T.cancelLate : T.cancelOnTime, d.hours ) ) + '</p>' +
					( p.late ? '<label class="hub-check"><input type="checkbox" data-forgive> <span>' + esc( T.cancelForgive ) + '</span></label>' : '' ) +
					'<p class="hub-muted hub-small">' + esc( T.cancelMail ) + '</p>' +
					'<p class="hub-row"><button type="button" class="hub-btn hub-btn--danger" data-cancel-go="' + p.booking + '">' + esc( T.cancelGo ) + '</button> <button type="button" class="hub-btn hub-btn--ghost" data-cancel-keep="' + p.booking + '">' + esc( T.cancelKeep ) + '</button></p>' +
				'</div>' : '' ) +
				'</li>';
		};
		// a refill (a cancel, a cash payment, someone added) keeps the list where she was, the header stays on top
		const was = $( '.hub-sheet__box', el );
		const keep = was ? was.scrollTop : 0;
		requestAnimationFrame( () => nudge( $( '.hub-sheet__box', el ) ) );
		el.innerHTML = '<div class="hub-sheet__box hub-sheet__box--wide">' +
			'<header class="hub-sheet__head"><div><h2>' + esc( d.title ) + '</h2><p class="hub-muted">' + esc( d.when ) + '</p></div><button type="button" class="hub-btn hub-btn--icon" data-close aria-label="' + esc( T.close ) + '">' + icon( 'x' ) + '</button></header>' +
			'<div class="hub-tally"><span><b>' + ( ( t.confirmed || 0 ) + ( t.attended || 0 ) + ( t.no_show || 0 ) ) + '</b>' + esc( T.bookedN ) + '</span>' + ( d.waitlist ? '<span><b>' + d.waitlist + '</b>' + esc( T.waitingN ) + '</span>' : '' ) + '</div>' +
			kitHtml( d.kit ) +
			( d.people.length ? '<ul class="hub-atts">' + d.people.map( row ).join( '' ) + '</ul>' : '<p class="hub-muted">' + esc( T.nobody ) + '</p>' ) +
			( d.people.length && d.canCancel ? '<p class="hub-muted hub-small">' + esc( T.cancelHelp ) + '</p>' : '' ) +
			( d.canAdd ? '<details class="hub-addp"><summary class="hub-btn hub-btn--ghost">' + icon( 'plus' ) + esc( T.addPerson ) + '</summary><p class="hub-muted hub-small">' + esc( T.addHelp ) + '</p><label class="hub-search">' + icon( 'search' ) + '<input type="search" placeholder="' + esc( T.findCustomer ) + '" data-addfind aria-label="' + esc( T.addPerson ) + '"></label><ul class="hub-found" data-addfound></ul></details>' : '' ) +
			'<p class="hub-row hub-sheet__links">' + ( d.recs ? '<button type="button" class="hub-btn hub-btn--primary" data-recplay="' + d.id + '">' + icon( 'play' ) + esc( T.recPlayClass ) + '</button>' : '' ) + ( d.live ? '<a class="hub-btn" href="' + esc( d.live ) + '" target="_blank" rel="noopener">' + icon( 'video' ) + esc( T.room ) + '</a><button type="button" class="hub-btn" data-chat="' + d.id + '">' + icon( 'chat' ) + esc( T.chat ) + '</button>' : '' ) +
			'<a class="hub-btn hub-btn--ghost" href="' + esc( d.roster ) + '">' + icon( 'list' ) + esc( T.fullRoster ) + '</a></p></div>';
		if ( keep ) {
			$( '.hub-sheet__box', el ).scrollTop = keep;
		}
		const send = async ( path, json ) => {
			try {
				renderSheet( await api( 'class/' + d.id + '/' + path, { method: 'POST', json } ) );
			} catch ( e ) {
				toast( e.message, true );
			}
		};
		const kitSave = $( '[data-kit-save]', el );
		if ( kitSave ) {
			kitSave.addEventListener( 'click', async () => {
				kitSave.disabled = true;
				const items = $$( '[data-kit] input[type="checkbox"]:checked', el ).map( ( c ) => c.value );
				await send( 'kit', { items, extra: ( $( '[data-kit-extra]', el ) || {} ).value || '' } );
				toast( T.kitSaved );
			} );
		}
		// taking someone off the list: ask first, say what the rules do, then cancel (the guest gets the usual email)
		$$( '[data-cancel]', el ).forEach( ( b ) => b.addEventListener( 'click', () => {
			const ask = $( '[data-ask="' + b.dataset.cancel + '"]', el );
			$$( '[data-ask]', el ).forEach( ( a ) => {
				if ( a !== ask ) {
					a.hidden = true;
				}
			} );
			$$( '[data-cancel]', el ).forEach( ( x ) => x.setAttribute( 'aria-expanded', x === b && ask.hidden ? 'true' : 'false' ) );
			ask.hidden = ! ask.hidden;
		} ) );
		$$( '[data-cancel-keep]', el ).forEach( ( b ) => b.addEventListener( 'click', () => {
			$( '[data-ask="' + b.dataset.cancelKeep + '"]', el ).hidden = true;
			const c = $( '[data-cancel="' + b.dataset.cancelKeep + '"]', el );
			if ( c ) {
				c.setAttribute( 'aria-expanded', 'false' );
			}
		} ) );
		$$( '[data-cancel-go]', el ).forEach( ( b ) => b.addEventListener( 'click', async () => {
			const f = $( '[data-forgive]', $( '[data-ask="' + b.dataset.cancelGo + '"]', el ) );
			b.disabled = true;
			try {
				const r = await api( 'class/' + d.id + '/cancel', { method: 'POST', json: { booking: parseInt( b.dataset.cancelGo, 10 ), forgive: f && f.checked ? 1 : 0 } } );
				renderSheet( r );
				toast( r.done || T.cancelled );
			} catch ( e ) {
				b.disabled = false;
				toast( e.message, true );
			}
		} ) );
		$$( '[data-collect]', el ).forEach( ( b ) => b.addEventListener( 'click', () => send( 'collect', { booking: parseInt( b.dataset.collect, 10 ), with: 'cash' } ) ) );
		const addIn = $( '[data-addfind]', el );
		if ( addIn ) {
			const list = $( '[data-addfound]', el );
			const have = d.people.map( ( p ) => p.user );
			let at;
			const find = async () => {
				try {
					const r = ( await api( 'customers?q=' + encodeURIComponent( addIn.value.trim() ) ) ).filter( ( u ) => ! have.includes( u.id ) );
					list.innerHTML = r.map( ( u ) => '<li><button type="button" data-addu="' + u.id + '"><span class="hub-av">' + esc( initials( u.name ) ) + '</span><span><b>' + esc( u.name ) + '</b><small>' + esc( u.email ) + '</small></span></button></li>' ).join( '' ) || '<li class="hub-muted">—</li>';
					$$( '[data-addu]', list ).forEach( ( b ) => b.addEventListener( 'click', async () => {
						b.disabled = true;
						await send( 'add', { user: parseInt( b.dataset.addu, 10 ) } );
						toast( T.added );
					} ) );
				} catch ( e ) {
					toast( e.message, true );
				}
			};
			addIn.addEventListener( 'input', () => {
				clearTimeout( at );
				at = setTimeout( find, 250 );
			} );
			$( '.hub-addp', el ).addEventListener( 'toggle', ( e ) => {
				if ( e.target.open && ! list.innerHTML ) {
					find();
					addIn.focus();
				}
			} );
		}
		$$( '[data-person]', el ).forEach( ( b ) => b.addEventListener( 'click', () => {
			el.remove();
			startWith( parseInt( b.dataset.person, 10 ) );
		} ) );
		$$( '[data-chat]', el ).forEach( ( b ) => b.addEventListener( 'click', () => {
			el.remove();
			openItem( 'c' + b.dataset.chat );
		} ) );
		$$( '[data-recplay]', el ).forEach( ( b ) => b.addEventListener( 'click', async () => {
			b.disabled = true;
			try {
				const r = await api( 'recordings?class=' + b.dataset.recplay );
				if ( r.items && r.items.length ) {
					el.remove();
					playRec( r.items[ 0 ] );
				} else {
					b.disabled = false;
					toast( T.recNone, true );
				}
			} catch ( e ) {
				b.disabled = false;
				toast( e.message, true );
			}
		} ) );
		$( '[data-close]', el ).addEventListener( 'click', closeSheet );
		el.addEventListener( 'click', ( e ) => {
			if ( e.target === el ) {
				closeSheet();
			}
		} );
	}

	/* ---------- Recordings (Áron, 18 December: „a stúdió hubba tedd bele a felvételeket is, hogy könnyen el lehessen
	   érni”): the recorded live classes, newest first; a tap plays it right here, with save, Drive and the class page ---------- */
	const recState = ( r ) => ( r.open ? fmt( T.recOpen, r.until ) : T.recClosed ) + ' · ' + fmt( T.recGone, r.gone );
	function recRow( r, i ) {
		return '<li class="hub-rec"><button type="button" class="hub-rec__btn" data-rec="' + i + '">' +
			'<span class="hub-rec__icon">' + icon( 'play' ) + '</span>' +
			'<span class="hub-rec__main"><b>' + esc( r.title ) + '</b><small>' + esc( r.when ) + ' · ' + esc( fmt( T.recMin, r.minutes ) ) + ( r.booked ? ' · ' + esc( fmt( T.recBooked, r.booked ) ) : '' ) + '</small>' +
			'<small class="hub-rec__state' + ( r.open ? ' is-open' : '' ) + '">' + esc( recState( r ) ) + '</small></span></button></li>';
	}
	async function loadRecs() {
		const p = $( '[data-panel="recordings"]' );
		p.innerHTML = '<h1 class="hub-title">' + esc( T.recordings ) + '</h1><p class="hub__loading">' + esc( T.loading ) + '</p>';
		try {
			const r = await api( 'recordings' );
			S.recs = r.items || [];
			p.innerHTML = '<h1 class="hub-title">' + esc( T.recordings ) + '</h1>' +
				'<p class="hub-muted hub-recs__help">' + esc( fmt( T.recHelp, r.watchDays || 0, r.keepDays || 0 ) ) + '</p>' +
				// Áron, 19 December: „hol találom a driveon a felvételeket?” – which Google account, and its folder
				( r.canDrive ? '<p class="hub-muted hub-recs__drive" data-drive>' + icon( 'globe' ) + '<span>' + esc( r.driveAccount ? fmt( T.recDriveWho, r.driveAccount ) : T.recDriveOn ) + '</span>' +
					( r.driveFolder ? '<a class="hub-btn hub-btn--ghost hub-btn--sm" href="' + esc( r.driveFolder ) + '" target="_blank" rel="noopener">' + esc( T.recDriveFolder ) + '</a>' : '' ) + '</p>' :
					( S.recs.length ? '<p class="hub-muted hub-recs__drive is-off" data-drive>' + icon( 'globe' ) + '<span>' + esc( fmt( T.recDriveNone, r.keepDays || 0 ) ) + '</span></p>' : '' ) ) +
				( S.recs.length ? '<ul class="hub-recs__list">' + S.recs.map( recRow ).join( '' ) + '</ul>' : '<p class="hub-empty">' + esc( T.recNone ) + '</p>' );
			$$( '[data-rec]', p ).forEach( ( b ) => b.addEventListener( 'click', () => playRec( S.recs[ parseInt( b.dataset.rec, 10 ) ] ) ) );
		} catch ( e ) {
			p.innerHTML = '<h1 class="hub-title">' + esc( T.recordings ) + '</h1><p class="hub-muted">' + esc( e.message ) + '</p>';
		}
	}
	function playRec( r ) {
		if ( ! r ) {
			return;
		}
		const d = document.createElement( 'div' );
		d.className = 'hub-sheet hub-sheet--play';
		d.setAttribute( 'role', 'dialog' );
		d.setAttribute( 'aria-modal', 'true' );
		d.setAttribute( 'aria-label', r.title );
		d.innerHTML = '<div class="hub-sheet__box hub-sheet__box--wide">' +
			'<header class="hub-sheet__head"><div><h2>' + esc( r.title ) + '</h2><p class="hub-muted">' + esc( r.when ) + ' · ' + esc( fmt( T.recMin, r.minutes ) ) + '</p></div><button type="button" class="hub-btn hub-btn--icon" data-close aria-label="' + esc( T.close ) + '">' + icon( 'x' ) + '</button></header>' +
			'<div class="hub-player" data-player></div>' +
			( r.parts.length > 1 ? '<div class="hub-chips hub-rec__parts" role="tablist">' + r.parts.map( ( x, i ) => '<button type="button" role="tab" class="hub-chip" data-part="' + i + '">' + esc( fmt( T.recPart, i + 1 ) ) + ' · ' + esc( fmt( T.recMin, x.minutes ) ) + '</button>' ).join( '' ) + '</div>' : '' ) +
			'<p class="hub-row hub-rec__acts" data-acts></p>' +
			'<p class="hub-muted hub-small">' + esc( recState( r ) ) + '</p>' +
			'<p class="hub-row"><a class="hub-btn hub-btn--ghost" href="' + esc( r.page ) + '" target="_blank" rel="noopener">' + icon( 'list' ) + esc( T.recPage ) + '</a></p></div>';
		root.appendChild( d ); // inside the Hub, like the class's sheet: its sizes and colours
		sheetUp( d );
		const close = () => d.remove();
		$( '[data-close]', d ).addEventListener( 'click', close );
		d.addEventListener( 'click', ( e ) => {
			if ( e.target === d ) {
				close();
			}
		} );
		let at = 0;
		const acts = () => {
			const x = r.parts[ at ];
			let h = '<a class="hub-btn" href="' + esc( x.download ) + '">' + icon( 'down' ) + esc( T.recSave ) + ( x.size ? ' <small>(' + esc( x.size ) + ')</small>' : '' ) + '</a>';
			if ( 'done' === x.drive && x.driveLink ) {
				h += '<a class="hub-btn hub-btn--ghost" href="' + esc( x.driveLink ) + '" target="_blank" rel="noopener">' + icon( 'globe' ) + esc( T.recDriveOpen ) + '</a>';
			} else if ( 'queued' === x.drive || 'uploading' === x.drive ) {
				h += '<span class="hub-muted hub-small">' + esc( T.recDriveGoing ) + '</span>';
			} else if ( r.canDrive ) {
				h += '<button type="button" class="hub-btn hub-btn--ghost" data-drive>' + icon( 'globe' ) + esc( 'error' === x.drive ? T.recDriveAgain : T.recDrive ) + '</button>';
			}
			const box = $( '[data-acts]', d );
			box.innerHTML = h;
			const b = $( '[data-drive]', box );
			if ( b ) {
				b.addEventListener( 'click', async () => {
					b.disabled = true;
					try {
						const res = await api( 'recordings/' + r.id + '/' + x.id + '/drive', { method: 'POST' } );
						const fresh = ( res.items || [] )[ 0 ];
						if ( fresh ) {
							r.parts = fresh.parts;
						}
						acts();
					} catch ( e ) {
						b.disabled = false;
						toast( e.message, true );
					}
				} );
			}
		};
		const show = ( i ) => {
			at = i;
			const x = r.parts[ i ];
			const box = $( '[data-player]', d );
			box.innerHTML = '';
			const v = document.createElement( 'video' );
			v.controls = true;
			v.playsInline = true;
			v.preload = 'metadata';
			v.setAttribute( 'x-webkit-airplay', 'allow' );
			v.src = x.play;
			box.appendChild( v );
			// this device can't play this recording's format: say so, and what to do (as on the class page)
			const bad = () => {
				if ( ! $( '.hub-player__err', box ) ) {
					box.insertAdjacentHTML( 'beforeend', '<p class="hub-player__err">' + esc( T.recBad ) + '</p>' );
				}
			};
			v.addEventListener( 'error', bad );
			if ( /vp09|av01/.test( x.codecs ) && v.canPlayType && ! v.canPlayType( 'video/mp4; codecs="' + ( /av01/.test( x.codecs ) ? 'av01.0.05M.08' : 'vp09.00.10.08' ) + '"' ) ) {
				bad();
			}
			$$( '[data-part]', d ).forEach( ( c ) => {
				c.classList.toggle( 'is-on', parseInt( c.dataset.part, 10 ) === i );
				c.setAttribute( 'aria-selected', parseInt( c.dataset.part, 10 ) === i ? 'true' : 'false' );
			} );
			acts();
		};
		$$( '[data-part]', d ).forEach( ( c ) => c.addEventListener( 'click', () => show( parseInt( c.dataset.part, 10 ) ) ) );
		show( 0 );
	}

	/* ---------- Reports (Motibro: havi jelenlét/bevétel, toplisták, lemorzsolódók, születésnapok, Excel) ---------- */
	async function loadReports( month ) {
		const p = $( '[data-panel="reports"]' );
		p.innerHTML = '<p class="hub__loading">' + esc( T.loading ) + '</p>';
		try {
			const r = await api( 'reports' + ( month ? '?month=' + encodeURIComponent( month ) : '' ) );
			S.month = r.month;
			const people = ( list, cta ) => list.length ? '<ul class="hub-plist">' + list.map( ( x ) => '<li><span><b>' + esc( x.name ) + '</b><small>' + esc( x.note ) + '</small></span>' + ( x.user ? '<button type="button" class="hub-btn hub-btn--sm" data-person="' + x.user + '">' + icon( 'chat' ) + esc( cta ) + '</button>' : '' ) + '</li>' ).join( '' ) + '</ul>' : '<p class="hub-muted">' + esc( T.noneYet ) + '</p>';
			p.innerHTML = '<header class="hub-weekbar"><button type="button" class="hub-btn hub-btn--icon" data-mo="' + r.prev + '" aria-label="' + esc( T.prevMonth ) + '">' + icon( 'back' ) + '</button>' +
				'<div class="hub-weekbar__t"><h1 class="hub-title">' + esc( T.reports ) + '</h1><p>' + esc( r.label ) + '</p></div>' +
				( r.isNow ? '<span></span>' : '<button type="button" class="hub-btn hub-btn--icon hub-btn--next" data-mo="' + r.next + '" aria-label="' + esc( T.nextMonth ) + '">' + icon( 'back' ) + '</button>' ) + '</header>' +
				'<div class="hub-kpis hub-kpis--report">' + r.kpis.map( ( k ) => '<div class="hub-kpi"><span>' + esc( k[ 0 ] ) + '</span><b>' + esc( k[ 1 ] ) + '</b></div>' ).join( '' ) + '</div>' +
				( r.classes.length ? '<section class="hub-block"><h2 class="hub-h">' + esc( T.byClass ) + '</h2><ul class="hub-plist">' + r.classes.map( ( c ) => '<li><span><b>' + esc( c.name ) + '</b><small>' + esc( fmt( T.byClassLine, c.classes, c.booked, c.here, c.avg ) ) + '</small></span></li>' ).join( '' ) + '</ul></section>' : '' ) +
				( r.birthdays.length ? '<section class="hub-block"><h2 class="hub-h">' + esc( T.birthdays ) + '</h2>' + people( r.birthdays, T.greet ) + '</section>' : '' ) +
				'<section class="hub-block"><h2 class="hub-h">' + esc( T.regulars ) + '</h2>' + people( r.regulars, T.writeTo ) + '</section>' +
				'<section class="hub-block"><h2 class="hub-h">' + esc( T.drifting ) + '</h2><p class="hub-muted">' + esc( T.driftingHelp ) + '</p>' + people( r.drifting, T.writeTo ) + '</section>' +
				'<p><a class="hub-btn hub-btn--block" href="' + esc( r.export ) + '">' + icon( 'list' ) + esc( T.exportCsv ) + '</a></p>';
			$$( '[data-mo]', p ).forEach( ( b ) => b.addEventListener( 'click', () => loadReports( b.dataset.mo ) ) );
			$$( '[data-person]', p ).forEach( ( b ) => b.addEventListener( 'click', () => startWith( parseInt( b.dataset.person, 10 ) ) ) );
		} catch ( e ) {
			p.innerHTML = '<p class="hub-muted">' + esc( e.message ) + '</p>';
		}
	}

	function classCard( s ) {
		const pct = s.capacity ? Math.min( 100, Math.round( ( s.booked / s.capacity ) * 100 ) ) : 0;
		return '<article class="hub-class' + ( s.now ? ' is-now' : '' ) + '">' +
			'<header><span class="hub-class__when"><b>' + esc( s.day ) + '</b> ' + esc( s.time ) + '</span>' + ( s.now ? '<span class="hub-live-dot">LIVE</span>' : '' ) + '</header>' +
			'<h3>' + esc( s.title ) + '</h3>' +
			'<div class="hub-bar" role="img" aria-label="' + esc( fmt( T.booked, s.booked, s.capacity ) ) + '"><i style="width:' + pct + '%"></i></div>' +
			'<p class="hub-class__n">' + esc( fmt( T.booked, s.booked, s.capacity ) ) + ( s.waitlist ? ' · ' + esc( fmt( T.waitlist, s.waitlist ) ) : '' ) + '</p>' +
			( s.people.length ? '<ul class="hub-people">' + s.people.map( ( p ) => '<li>' + ( p.user ? '<button type="button" data-person="' + p.user + '">' : '<span>' ) + esc( p.name ) + ( p.health ? ' <i class="hub-flag" title="' + esc( p.health ) + '">' + esc( T.health ) + '</i>' : '' ) + ( p.here ? ' ✓' : '' ) + ( p.user ? '</button>' : '</span>' ) + '</li>' ).join( '' ) + '</ul>' : '<p class="hub-muted">' + esc( T.nobody ) + '</p>' ) +
			'<div class="hub-class__act">' +
			( s.live ? '<a class="hub-btn' + ( s.now ? ' hub-btn--hot' : ' hub-btn--primary' ) + '" href="' + esc( s.live ) + '" target="_blank" rel="noopener">' + icon( 'video' ) + esc( s.now ? T.roomNow : T.room ) + '</a>' : '' ) +
			'<button type="button" class="hub-btn" data-sheet="' + s.id + '">' + icon( 'list' ) + esc( T.roster ) + '</button>' +
			( s.live ? '<button type="button" class="hub-btn" data-chat="' + s.id + '">' + icon( 'chat' ) + esc( T.chat ) + '</button>' : '' ) +
			'</div></article>';
	}

	async function refreshToday() {
		try {
			S.today = await api( 'today' );
			setBadges( S.today.counts );
			if ( 'today' === S.view ) {
				renderToday();
			}
		} catch ( e ) {}
	}

	/* ---------- Inbox ---------- */
	async function loadInbox() {
		setBadges();
		try {
			const d = await api( 'inbox?filter=' + encodeURIComponent( S.filter ) + '&q=' + encodeURIComponent( S.q ) );
			S.items = d.items;
			setBadges( d.counts );
			renderItems();
		} catch ( e ) {
			toast( e.message, true );
		}
	}

	function renderItems() {
		const ul = $( '[data-items]' );
		if ( ! S.items.length ) {
			ul.innerHTML = '<li class="hub-items__empty">' + esc( T.empty ) + '</li>';
			return;
		}
		ul.innerHTML = S.items.map( ( i ) => '<li><button type="button" class="hub-item' + ( i.unread ? ' is-unread' : '' ) + ( i.key === S.open ? ' is-open' : '' ) + ' hub-item--' + i.type + '" data-key="' + esc( i.key ) + '"' + ( i.url ? ' data-url="' + esc( i.url ) + '"' : '' ) + '>' +
			'<span class="hub-av hub-av--' + i.type + '">' + esc( i.initial ) + '</span>' +
			'<span class="hub-item__main"><span class="hub-item__top"><b>' + esc( i.title ) + '</b><time>' + esc( i.time ) + '</time></span>' +
			'<span class="hub-item__sub">' + ( i.tag ? '<em>' + esc( i.tag ) + '</em>' : '' ) + esc( i.sub ) + '</span></span>' +
			( i.unread ? '<i class="hub-dot" aria-label="' + esc( T.unread ) + '">' + ( 'chat' === i.type && i.unread > 1 ? i.unread : '' ) + '</i>' : '' ) +
			'</button></li>' ).join( '' );
		$$( '[data-key]', ul ).forEach( ( b ) => b.addEventListener( 'click', () => {
			if ( b.dataset.url && b.dataset.key.startsWith( 'r' ) ) {
				window.location.href = b.dataset.url;
				return;
			}
			openItem( b.dataset.key );
		} ) );
	}

	function openItem( key ) {
		S.open = key;
		S.conv = null;
		S.lastId = 0;
		S.info = false;
		S.note = false;
		S.image = null;
		if ( 'inbox' !== S.view ) {
			go( 'inbox', false );
		}
		history.replaceState( null, '', '#' + key );
		root.classList.add( 'is-conv' );
		$$( '.hub-item' ).forEach( ( b ) => b.classList.toggle( 'is-open', b.dataset.key === key ) );
		$( '[data-conv]' ).innerHTML = '<div class="hub-conv__loading"><span></span><span></span><span></span></div>';
		$( '[data-ctx]' ).innerHTML = '';
		loadConv( true );
	}

	function closeConv() {
		S.open = '';
		S.conv = null;
		root.classList.remove( 'is-conv', 'is-info' );
		history.replaceState( null, '', '#inbox' );
		loadInbox();
	}

	async function loadConv( first ) {
		const key = S.open;
		if ( ! key ) {
			return;
		}
		const kind = key[ 0 ];
		const id = key.slice( 1 );
		try {
			const d = await api( ( 't' === kind ? 'thread/' : 'chat/' ) + id + ( first ? '' : '?after=' + S.lastId ) );
			if ( key !== S.open ) {
				return;
			}
			if ( first ) {
				S.conv = d;
				S.conv.kind = kind;
				renderConv();
				refreshCountsSoon();
			} else if ( d.messages.length ) {
				S.conv.messages = S.conv.messages.concat( d.messages );
				appendMessages( d.messages );
			}
			if ( d.messages.length ) {
				S.lastId = d.messages[ d.messages.length - 1 ].id;
			}
		} catch ( e ) {
			if ( first ) {
				$( '[data-conv]' ).innerHTML = '<div class="hub-conv__empty"><p>' + esc( e.message ) + '</p></div>';
			}
		}
	}

	function msgHtml( m ) {
		const kind = m.kind || '';
		const cls = 'hub-msg' + ( m.studio ? ' hub-msg--me' : '' ) + ( kind ? ' hub-msg--' + kind : '' );
		let top = '';
		// Áron, 9 December: „forrásmegjelölést, hogy lássuk, honnan írtak” – each customer message says where it came from
		if ( 'request' === kind ) {
			top = '<span class="hub-msg__tag">' + icon( 'star' ) + esc( m.source || T.request ) + '</span>';
		} else if ( 'contact' === kind ) {
			top = '<span class="hub-msg__tag">' + icon( 'globe' ) + esc( m.source || T.website ) + '</span>';
		} else if ( ! m.studio && m.source ) {
			top = '<span class="hub-msg__tag hub-msg__tag--quiet">' + icon( 'user' ) + esc( m.source ) + '</span>';
		} else if ( 'note' === kind ) {
			top = '<span class="hub-msg__tag">' + icon( 'note' ) + esc( T.noteHint ) + '</span>';
		}
		const who = m.studio ? ( m.who || T.you ) : ( m.who || '' );
		return '<li class="' + cls + '" data-mid="' + m.id + '"><div class="hub-msg__bubble">' + top +
			( m.body ? '<div class="hub-msg__text">' + linkify( m.body ) + '</div>' : '' ) +
			( m.image ? '<a class="hub-msg__img" href="' + esc( m.image ) + '" data-lightbox><img src="' + esc( m.image ) + '" alt="' + esc( T.photo ) + '" loading="lazy"></a>' : '' ) +
			( m.request ? '<a class="hub-btn hub-btn--primary hub-btn--sm" href="' + esc( m.request ) + '">' + esc( T.makeOffer ) + '</a>' : '' ) +
			'</div><span class="hub-msg__meta">' + ( who ? esc( who ) + ' · ' : '' ) + esc( m.time ) +
			( 'c' === S.open[ 0 ] ? ' · <button type="button" class="hub-link" data-del="' + m.id + '">' + esc( T.deleteMsg ) + '</button>' : '' ) + '</span></li>';
	}

	function renderConv() {
		const c = S.conv;
		const isChat = 'c' === c.kind;
		const sub = isChat ? c.when : ( c.customer && c.customer.email ) || c.email || '';
		const conv = $( '[data-conv]' );
		conv.innerHTML =
			'<header class="hub-conv__head">' +
			'<button type="button" class="hub-btn hub-btn--icon hub-conv__back" data-back aria-label="' + esc( T.back ) + '">' + icon( 'back' ) + '</button>' +
			'<span class="hub-av hub-av--' + ( isChat ? 'chat' : 'thread' ) + '">' + ( isChat ? '💬' : esc( initials( c.title ) ) ) + '</span>' +
			'<span class="hub-conv__title"><b>' + esc( c.title ) + '</b><small>' + esc( isChat ? T.classChat + ' · ' + sub : sub ) + '</small></span>' +
			( ! isChat ? '<button type="button" class="hub-btn hub-btn--sm' + ( 'done' === c.status ? '' : ' hub-btn--ghost' ) + '" data-done>' + icon( 'check' ) + '<span>' + esc( 'done' === c.status ? T.reopen : T.markDone ) + '</span></button>' : '' ) +
			'<button type="button" class="hub-btn hub-btn--icon" data-info aria-label="' + esc( T.info ) + '">' + icon( 'info' ) + '</button>' +
			'</header>' +
			'<ol class="hub-msgs" data-msgs>' + c.messages.map( msgHtml ).join( '' ) + '</ol>' +
			( ! isChat && c.seen && c.messages.length && c.messages[ c.messages.length - 1 ].studio ? '<p class="hub-seen">' + esc( T.seen ) + '</p>' : '' ) +
			composer( isChat );
		bindConv( conv );
		renderCtx();
		nudge( $( '[data-msgs]' ) );
		nudge( $( '[data-ctx]' ) );
		scrollDown( true );
	}

	function initials( s ) {
		const p = String( s || '' ).trim().split( /\s+/ );
		return ( ( p[ 0 ] || '' ).charAt( 0 ) + ( p[ 1 ] || '' ).charAt( 0 ) ).toUpperCase() || '?';
	}

	function composer( isChat ) {
		const replies = ( S.me && S.me.replies ) || [];
		return '<form class="hub-compose' + ( S.note ? ' is-note' : '' ) + '" data-compose>' +
			( isChat && S.conv.session && ! S.conv.session.chatOpen ? '<p class="hub-compose__hint">' + esc( T.chatClosed ) + '</p>' : '' ) +
			'<div class="hub-compose__preview" data-preview hidden></div>' +
			'<div class="hub-compose__row">' +
			'<label class="hub-btn hub-btn--icon" title="' + esc( T.addPhoto ) + '">' + icon( 'camera' ) + '<span class="screen-reader-text">' + esc( T.addPhoto ) + '</span><input type="file" accept="image/*" data-file hidden></label>' +
			( replies.length ? '<button type="button" class="hub-btn hub-btn--icon" data-quick title="' + esc( T.quick ) + '" aria-label="' + esc( T.quick ) + '">' + icon( 'bolt' ) + '</button>' : '' ) +
			'<textarea rows="1" data-body placeholder="' + esc( S.note ? T.writeNote : T.write ) + '" aria-label="' + esc( T.write ) + '"></textarea>' +
			'<button class="hub-btn hub-btn--send" aria-label="' + esc( T.send ) + '">' + icon( 'send' ) + '</button>' +
			'</div>' +
			( ! isChat ? '<label class="hub-compose__note"><input type="checkbox" data-note' + ( S.note ? ' checked' : '' ) + '> ' + esc( T.noteHint ) + '</label>' : '' ) +
			'<ul class="hub-quick" data-quicklist hidden>' + replies.map( ( r, i ) => '<li><button type="button" data-reply="' + i + '">' + esc( r ) + '</button></li>' ).join( '' ) + '</ul>' +
			'</form>';
	}

	function bindConv( conv ) {
		$( '[data-back]', conv ).addEventListener( 'click', closeConv );
		$( '[data-info]', conv ).addEventListener( 'click', () => {
			S.info = ! S.info;
			root.classList.toggle( 'is-info', S.info );
		} );
		const done = $( '[data-done]', conv );
		if ( done ) {
			done.addEventListener( 'click', async () => {
				const next = 'done' === S.conv.status ? 'open' : 'done';
				try {
					await api( 'thread/' + S.conv.id + '/status', { method: 'POST', json: { status: next } } );
					S.conv.status = next;
					if ( 'done' === next ) {
						closeConv();
					} else {
						renderConv();
					}
				} catch ( e ) {
					toast( e.message, true );
				}
			} );
		}
		bindMessages( conv );
		const form = $( '[data-compose]', conv );
		const body = $( '[data-body]', form );
		const grow = () => {
			body.style.height = 'auto';
			body.style.height = Math.min( 180, body.scrollHeight ) + 'px';
		};
		body.addEventListener( 'input', grow );
		body.addEventListener( 'keydown', ( e ) => {
			if ( 'Enter' === e.key && ( e.metaKey || e.ctrlKey || ( ! isPhone() && ! e.shiftKey ) ) ) {
				e.preventDefault();
				form.requestSubmit();
			}
		} );
		const file = $( '[data-file]', form );
		file.addEventListener( 'change', () => {
			S.image = file.files[ 0 ] || null;
			const pv = $( '[data-preview]', form );
			if ( ! S.image ) {
				pv.hidden = true;
				return;
			}
			pv.hidden = false;
			pv.innerHTML = '<img alt="" src="' + URL.createObjectURL( S.image ) + '"><button type="button" class="hub-btn hub-btn--icon" data-unphoto aria-label="' + esc( T.removePhoto ) + '">' + icon( 'x' ) + '</button>';
			$( '[data-unphoto]', pv ).addEventListener( 'click', () => {
				S.image = null;
				file.value = '';
				pv.hidden = true;
			} );
		} );
		const quick = $( '[data-quick]', form );
		const list = $( '[data-quicklist]', form );
		if ( quick ) {
			quick.addEventListener( 'click', () => ( list.hidden = ! list.hidden ) );
			$$( '[data-reply]', list ).forEach( ( b ) => b.addEventListener( 'click', () => {
				body.value = ( body.value ? body.value + '\n' : '' ) + S.me.replies[ parseInt( b.dataset.reply, 10 ) ];
				list.hidden = true;
				grow();
				body.focus();
			} ) );
		}
		const note = $( '[data-note]', form );
		if ( note ) {
			note.addEventListener( 'change', () => {
				S.note = note.checked;
				form.classList.toggle( 'is-note', S.note );
				body.placeholder = S.note ? T.writeNote : T.write;
			} );
		}
		form.addEventListener( 'submit', async ( e ) => {
			e.preventDefault();
			const text = body.value.trim();
			if ( ! text && ! S.image ) {
				body.focus();
				return;
			}
			const fd = new FormData();
			fd.append( 'body', text );
			if ( S.image ) {
				fd.append( 'image', S.image );
			}
			if ( S.note ) {
				fd.append( 'note', '1' );
			}
			const btn = $( '.hub-btn--send', form );
			btn.disabled = true;
			form.classList.add( 'is-sending' );
			try {
				await api( ( 't' === S.conv.kind ? 'thread/' : 'chat/' ) + S.conv.id, { method: 'POST', form: fd } );
				body.value = '';
				grow();
				S.image = null;
				file.value = '';
				$( '[data-preview]', form ).hidden = true;
				await loadConv( false );
				scrollDown( true );
				const seen = $( '.hub-seen' );
				if ( seen ) {
					seen.remove();
				}
			} catch ( err ) {
				toast( err.message, true );
			}
			btn.disabled = false;
			form.classList.remove( 'is-sending' );
			if ( ! isPhone() ) {
				body.focus();
			}
		} );
	}

	function bindMessages( el ) {
		$$( '[data-lightbox]', el ).forEach( ( a ) => {
			if ( a.dataset.bound ) {
				return;
			}
			a.dataset.bound = 1;
			a.addEventListener( 'click', ( e ) => {
				e.preventDefault();
				lightbox( a.getAttribute( 'href' ) );
			} );
		} );
		$$( '[data-del]', el ).forEach( ( b ) => {
			if ( b.dataset.bound ) {
				return;
			}
			b.dataset.bound = 1;
			b.addEventListener( 'click', async () => {
				if ( ! window.confirm( T.confirmDelete ) ) {
					return;
				}
				try {
					await api( 'chat/' + S.conv.id + '/' + b.dataset.del, { method: 'DELETE' } );
					const li = b.closest( 'li' );
					if ( li ) {
						li.remove();
					}
				} catch ( e ) {
					toast( e.message, true );
				}
			} );
		} );
	}

	function appendMessages( msgs ) {
		const ol = $( '[data-msgs]' );
		if ( ! ol ) {
			return;
		}
		const near = ol.scrollHeight - ol.scrollTop - ol.clientHeight < 160;
		ol.insertAdjacentHTML( 'beforeend', msgs.map( msgHtml ).join( '' ) );
		bindMessages( ol );
		if ( near ) {
			scrollDown();
		}
	}

	function scrollDown( now ) {
		const ol = $( '[data-msgs]' );
		if ( ol ) {
			requestAnimationFrame( () => ol.scrollTo( { top: ol.scrollHeight, behavior: now ? 'auto' : 'smooth' } ) );
		}
	}

	function lightbox( src ) {
		const d = document.createElement( 'div' );
		d.className = 'hub-lightbox';
		d.innerHTML = '<img src="' + esc( src ) + '" alt=""><button type="button" class="hub-btn hub-btn--icon" aria-label="' + esc( T.back ) + '">' + icon( 'x' ) + '</button>';
		d.addEventListener( 'click', () => d.remove() );
		document.body.appendChild( d );
	}

	function renderCtx() {
		const c = S.conv;
		const box = $( '[data-ctx]' );
		let h = '<button type="button" class="hub-btn hub-btn--icon hub-ctx__close" data-ctx-close aria-label="' + esc( T.back ) + '">' + icon( 'x' ) + '</button>';
		if ( 'c' === c.kind ) {
			const s = c.session || {};
			h += '<h3 class="hub-ctx__name">' + esc( c.title ) + '</h3><p class="hub-muted">' + esc( c.when ) + '</p>';
			h += '<div class="hub-ctx__act">' + ( s.live ? '<a class="hub-btn hub-btn--primary" href="' + esc( s.live ) + '" target="_blank" rel="noopener">' + icon( 'video' ) + esc( T.room ) + '</a>' : '' ) + '<a class="hub-btn" href="' + esc( s.roster ) + '">' + icon( 'list' ) + esc( T.roster ) + '</a></div>';
			h += '<h4>' + esc( T.people ) + ' (' + ( s.people || [] ).length + ')</h4><ul class="hub-ctx__list">' + ( s.people || [] ).map( ( p ) => '<li>' + ( p.user ? '<button type="button" class="hub-link" data-person="' + p.user + '">' + esc( p.name ) + '</button>' : esc( p.name ) ) + '</li>' ).join( '' ) + '</ul>';
		} else {
			const u = c.customer || {};
			h += '<div class="hub-ctx__who"><span class="hub-av hub-av--lg">' + esc( initials( u.name || c.title ) ) + '</span><h3 class="hub-ctx__name">' + esc( u.name || c.title ) + '</h3>' +
				( u.since ? '<p class="hub-muted">' + esc( fmt( T.since, u.since ) ) + ( u.visits ? ' · ' + esc( fmt( T.visits, u.visits ) ) : '' ) + '</p>' : '' ) + '</div>';
			h += '<div class="hub-ctx__act">' + ( u.phone ? '<a class="hub-btn" href="tel:' + esc( u.phone.replace( /[^\d+]/g, '' ) ) + '">' + icon( 'phone' ) + esc( T.call ) + '</a>' : '' ) + ( u.email ? '<a class="hub-btn" href="mailto:' + esc( u.email ) + '">' + icon( 'mail' ) + esc( T.email ) + '</a>' : '' ) + '</div>';
			if ( u.guest ) {
				h += '<p class="hub-note">' + esc( T.noAccount ) + '</p>';
			}
			if ( u.health ) {
				h += '<div class="hub-health"><b>' + esc( T.health ) + '</b><p>' + esc( u.health ) + '</p></div>';
			}
			if ( ! u.guest ) {
				h += '<h4>' + esc( T.passes ) + '</h4>' + ( u.passes && u.passes.length ? '<ul class="hub-ctx__list">' + u.passes.map( ( p ) => '<li><b>' + esc( p.name ) + '</b><small>' + esc( fmt( T.left, p.left, p.total ) ) + ( p.expires ? ' · ' + esc( fmt( T.until, p.expires ) ) : '' ) + '</small></li>' ).join( '' ) + '</ul>' : '<p class="hub-muted">' + esc( T.noPasses ) + '</p>' );
				if ( u.held && u.held.length ) {
					h += '<h4>' + esc( T.heldTitle ) + '</h4><ul class="hub-ctx__list">' + u.held.map( ( p ) => '<li><b>' + esc( p.name ) + '</b><small>' + esc( fmt( T.heldLine, p.left, p.value ) ) + '</small></li>' ).join( '' ) + '</ul>' + ( u.url ? '<p class="hub-muted hub-small"><a href="' + esc( u.url ) + '#held">' + esc( T.heldHow ) + '</a></p>' : '' );
				}
				h += '<h4>' + esc( T.upcoming ) + '</h4>' + ( u.next && u.next.length ? '<ul class="hub-ctx__list">' + u.next.map( ( n ) => '<li><b>' + esc( n.title ) + '</b><small>' + esc( n.when ) + '</small></li>' ).join( '' ) + '</ul>' : '<p class="hub-muted">' + esc( T.noUpcoming ) + '</p>' );
				if ( u.requests && u.requests.length ) {
					h += '<h4>' + esc( T.privates ) + '</h4><ul class="hub-ctx__list">' + u.requests.map( ( r ) => '<li><a href="' + esc( r.url ) + '"><b>' + esc( r.label ) + '</b><small>' + esc( r.status ) + '</small></a></li>' ).join( '' ) + '</ul>';
				}
				if ( u.url ) {
					h += '<p><a class="hub-btn hub-btn--ghost hub-btn--block" href="' + esc( u.url ) + '">' + icon( 'user' ) + esc( T.openCustomer ) + '</a></p>';
				}
			}
		}
		box.innerHTML = h;
		$( '[data-ctx-close]', box ).addEventListener( 'click', () => {
			S.info = false;
			root.classList.remove( 'is-info' );
		} );
		$$( '[data-person]', box ).forEach( ( b ) => b.addEventListener( 'click', () => startWith( parseInt( b.dataset.person, 10 ) ) ) );
	}

	/* ---------- new conversation ---------- */
	async function startWith( userId ) {
		try {
			const d = await api( 'threads', { method: 'POST', json: { user: userId } } );
			openItem( d.key );
		} catch ( e ) {
			toast( e.message, true );
		}
	}

	function newConversation() {
		const d = document.createElement( 'div' );
		d.className = 'hub-sheet';
		d.innerHTML = '<div class="hub-sheet__box" role="dialog" aria-modal="true" aria-label="' + esc( T.newMsg ) + '"><header><h3>' + esc( T.newMsg ) + '</h3><button type="button" class="hub-btn hub-btn--icon" data-x aria-label="' + esc( T.back ) + '">' + icon( 'x' ) + '</button></header>' +
			'<label class="hub-search">' + icon( 'search' ) + '<input type="search" placeholder="' + esc( T.findCustomer ) + '" data-find aria-label="' + esc( T.to ) + '"></label><ul class="hub-found" data-found></ul></div>';
		document.body.appendChild( d );
		sheetUp( d );
		const close = () => d.remove();
		d.addEventListener( 'click', ( e ) => {
			if ( e.target === d ) {
				close();
			}
		} );
		$( '[data-x]', d ).addEventListener( 'click', close );
		const input = $( '[data-find]', d );
		const list = $( '[data-found]', d );
		const find = async () => {
			try {
				const r = await api( 'customers?q=' + encodeURIComponent( input.value.trim() ) );
				list.innerHTML = r.map( ( u ) => '<li><button type="button" data-u="' + u.id + '"><span class="hub-av">' + esc( initials( u.name ) ) + '</span><span><b>' + esc( u.name ) + '</b><small>' + esc( u.email ) + '</small></span></button></li>' ).join( '' ) || '<li class="hub-muted">—</li>';
				$$( '[data-u]', list ).forEach( ( b ) => b.addEventListener( 'click', () => {
					close();
					startWith( parseInt( b.dataset.u, 10 ) );
				} ) );
			} catch ( e ) {
				toast( e.message, true );
			}
		};
		let t;
		input.addEventListener( 'input', () => {
			clearTimeout( t );
			t = setTimeout( find, 250 );
		} );
		find();
		input.focus();
	}

	/* ---------- More ---------- */
	function renderMore() {
		$( '[data-panel="more"]' ).innerHTML = '<h1 class="hub-title">' + esc( T.more ) + '</h1><div class="hub-tiles">' +
			'<button type="button" class="hub-tile hub-tile--phone" data-goview="settings">' + icon( 'gear' ) + '<b>' + esc( T.settings ) + '</b></button>' +
			'<button type="button" class="hub-tile" data-goview="recordings">' + icon( 'play' ) + '<b>' + esc( T.recordings ) + '</b><small>' + esc( T.recSub ) + '</small></button>' +
			( B.manage ? '<button type="button" class="hub-tile" data-goview="reports">' + icon( 'chart' ) + '<b>' + esc( T.reports ) + '</b><small>' + esc( T.reportsSub ) + '</small></button>' : '' ) +
			B.links.map( ( l ) => '<a class="hub-tile" href="' + esc( l[ 2 ] ) + '"' + ( 'globe' === l[ 0 ] ? ' target="_blank" rel="noopener"' : '' ) + '>' + icon( l[ 0 ] ) + '<b>' + esc( l[ 1 ] ) + '</b>' + ( l[ 3 ] ? '<small>' + esc( l[ 3 ] ) + '</small>' : '' ) + '</a>' ).join( '' ) +
			'<a class="hub-tile hub-tile--quiet" href="' + esc( B.logout ) + '">' + icon( 'logout' ) + '<b>' + esc( T.logout ) + '</b></a></div>';
		$$( '[data-goview]', $( '[data-panel="more"]' ) ).forEach( ( b ) => b.addEventListener( 'click', () => go( b.dataset.goview ) ) );
	}

	/* ---------- My settings ---------- */
	function renderSettings() {
		const m = S.me || {};
		$( '[data-panel="settings"]' ).innerHTML = '<h1 class="hub-title">' + esc( T.settings ) + '</h1>' +
			'<section class="hub-card hub-app" data-app></section>' +
			'<form class="hub-form" data-prefs>' +
			'<section class="hub-card"><h2 class="hub-h">' + icon( 'mail' ) + esc( T.emailMe ) + '</h2>' +
			'<label class="hub-switch"><input type="checkbox" name="email_messages"' + ( m.email_messages ? ' checked' : '' ) + '><span></span>' + esc( T.emailMessages ) + '</label>' +
			'<label class="hub-switch"><input type="checkbox" name="email_chat"' + ( m.email_chat ? ' checked' : '' ) + '><span></span>' + esc( T.emailChat ) + '</label>' +
			'<p class="hub-muted">' + esc( T.emailNote ) + ( B.manage && B.emails ? ' <a href="' + esc( B.emails ) + '">' + esc( T.studioEmails ) + '</a>' : '' ) + '</p></section>' +
			'<section class="hub-card"><h2 class="hub-h">' + icon( 'bell' ) + esc( T.pushMe ) + '</h2>' +
			[ [ 'push_bookings', T.pushBookings ], [ 'push_daily', T.pushDaily ] ].concat( B.manage ? [ [ 'push_activity', T.pushActivity ] ] : [] ).map( ( k ) => '<label class="hub-switch"><input type="checkbox" name="' + k[ 0 ] + '"' + ( m[ k[ 0 ] ] ? ' checked' : '' ) + '><span></span>' + esc( k[ 1 ] ) + '</label>' ).join( '' ) +
			'<p class="hub-muted">' + esc( T.pushNote ) + '</p></section>' +
			'<section class="hub-card"><h2 class="hub-h">' + icon( 'user' ) + esc( T.chatName ) + '</h2><input type="text" name="chat_name" value="' + esc( m.chat_name || '' ) + '" placeholder="' + esc( m.name || B.name ) + '"></section>' +
			'<section class="hub-card"><h2 class="hub-h">' + icon( 'bolt' ) + esc( T.replies ) + '</h2><p class="hub-muted">' + esc( T.repliesHelp ) + '</p><textarea name="replies" rows="6">' + esc( ( m.replies || [] ).join( '\n' ) ) + '</textarea></section>' +
			'<p><button class="hub-btn hub-btn--primary hub-btn--block">' + esc( T.save ) + '</button></p></form>';
		const form = $( '[data-prefs]' );
		form.addEventListener( 'submit', async ( e ) => {
			e.preventDefault();
			const f = new FormData( form );
			try {
				S.me = Object.assign( S.me || {}, await api( 'me', { method: 'POST', json: Object.assign( B.manage ? { push_activity: f.get( 'push_activity' ) ? 1 : 0 } : {}, {
					email_messages: f.get( 'email_messages' ) ? 1 : 0,
					email_chat: f.get( 'email_chat' ) ? 1 : 0,
					push_bookings: f.get( 'push_bookings' ) ? 1 : 0,
					push_sheet: f.get( 'push_sheet' ) ? 1 : 0,
					push_daily: f.get( 'push_daily' ) ? 1 : 0,
					chat_name: f.get( 'chat_name' ),
					replies: String( f.get( 'replies' ) || '' ).split( '\n' ).map( ( s ) => s.trim() ).filter( Boolean ),
				} ) } ) );
				toast( T.saved );
			} catch ( err ) {
				toast( err.message, true );
			}
		} );
		renderApp();
	}

	/* ---------- the app on the phone: install, notifications on this device (OYS_Studio_App) ---------- */
	const A = B.app || {};
	let installPrompt = null;
	window.addEventListener( 'beforeinstallprompt', ( e ) => {
		e.preventDefault();
		installPrompt = e;
		if ( 'settings' === S.view ) {
			renderApp();
		}
	} );
	const standalone = () => window.matchMedia( '(display-mode: standalone)' ).matches || true === window.navigator.standalone;
	const isIos = () => /iphone|ipad|ipod/i.test( navigator.userAgent ) || ( 'MacIntel' === navigator.platform && navigator.maxTouchPoints > 1 );
	const pushable = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
	const keyBytes = ( b64 ) => {
		const raw = atob( ( b64 + '='.repeat( ( 4 - ( b64.length % 4 ) ) % 4 ) ).replace( /-/g, '+' ).replace( /_/g, '/' ) );
		return Uint8Array.from( raw, ( c ) => c.charCodeAt( 0 ) );
	};
	async function worker() {
		if ( ! ( 'serviceWorker' in navigator ) || ! A.sw ) {
			return null;
		}
		try {
			const reg = await navigator.serviceWorker.register( A.sw, { scope: A.scope } );
			// ready can wait forever when the worker never activates: give it a few seconds
			return await Promise.race( [ navigator.serviceWorker.ready, new Promise( ( ok ) => setTimeout( () => ok( reg.active ? reg : null ), 4000 ) ) ] );
		} catch ( e ) {
			return null;
		}
	}
	async function currentSub() {
		const reg = pushable() ? await worker() : null;
		return reg ? reg.pushManager.getSubscription() : null;
	}
	async function pushOn() {
		// first, while the tap still counts: an iPhone only asks for permission straight from the tap
		const perm = await Notification.requestPermission();
		if ( 'granted' !== perm ) {
			throw new Error( T.pushDenied );
		}
		const st = await api( 'push' );
		if ( ! st.key ) {
			throw new Error( T.pushNo );
		}
		const reg = await worker();
		if ( ! reg ) {
			throw new Error( T.pushNo );
		}
		let sub = await reg.pushManager.getSubscription();
		if ( ! sub ) {
			sub = await reg.pushManager.subscribe( { userVisibleOnly: true, applicationServerKey: keyBytes( st.key ) } );
		}
		return api( 'push', { method: 'POST', json: subJson( sub ) } );
	}
	// the device's keys go with it: the notification then travels inside the push and shows at once (Olívia, 31 December)
	function subJson( sub ) {
		const j = sub.toJSON ? sub.toJSON() : {};
		return { endpoint: sub.endpoint, ua: navigator.userAgent, keys: j.keys || {} };
	}
	// Olívia, 31 December: when the last notifications left the server, and whether the phone's push service took them
	async function pushLog() {
		const box = $( '[data-pushlog]' );
		if ( ! box ) {
			return;
		}
		const st = await api( 'push' ).catch( () => null );
		const log = st && st.log ? st.log : [];
		box.innerHTML = log.length ? '<p class="hub-muted hub-small">' + esc( T.pushLogTitle ) + '</p><ul class="hub-pushlog">' + log.map( ( l ) => '<li><span>' + esc( l.time ) + '</span> ' + ( l.ok ? '<i class="hub-tag hub-tag--ok">✓</i>' : '<i class="hub-tag hub-tag--warn">' + esc( fmt( T.pushLogFail, l.code ) ) + '</i>' ) + ' ' + esc( l.title ) + '</li>' ).join( '' ) + '</ul>' : '';
	}
	async function pushOff() {
		const sub = await currentSub();
		if ( sub ) {
			await api( 'push', { method: 'DELETE', json: { endpoint: sub.endpoint } } ).catch( () => null );
			await sub.unsubscribe().catch( () => null );
		}
	}
	async function renderApp() {
		const box = $( '[data-app]' );
		if ( ! box ) {
			return;
		}
		const sub = await currentSub().catch( () => null );
		const on = !! sub && 'Notification' in window && 'granted' === Notification.permission;
		S.push = on;
		let install = '';
		if ( standalone() ) {
			install = '<p class="hub-ok">' + icon( 'check' ) + esc( T.appInstalled ) + '</p>';
		} else if ( installPrompt ) {
			install = '<button type="button" class="hub-btn hub-btn--primary" data-install>' + icon( 'mobile' ) + esc( T.appInstall ) + '</button>';
		} else {
			install = '<ol class="hub-steps">' + ( isIos() ? T.appStepsIos : T.appStepsAndroid ).map( ( l ) => '<li>' + esc( l ) + '</li>' ).join( '' ) + '</ol>';
		}
		let push = '';
		if ( ! pushable() ) {
			push = '<p class="hub-muted">' + esc( isIos() && ! standalone() ? T.pushIosFirst : T.pushNo ) + '</p>';
		} else if ( on ) {
			push = '<p class="hub-ok">' + icon( 'check' ) + esc( T.pushIsOn ) + '</p><p class="hub-row"><button type="button" class="hub-btn" data-push-test>' + icon( 'bell' ) + esc( T.pushTest ) + '</button>' +
				'<button type="button" class="hub-btn hub-btn--ghost" data-push-off>' + esc( T.pushOff ) + '</button></p><div data-pushlog></div>';
		} else {
			push = '<p class="hub-muted">' + esc( T.pushHelp ) + '</p><button type="button" class="hub-btn hub-btn--primary" data-push-on>' + icon( 'bell' ) + esc( T.pushOn ) + '</button>';
		}
		box.innerHTML = '<h2 class="hub-h">' + icon( 'mobile' ) + esc( T.appTitle ) + '</h2>' +
			'<p class="hub-muted">' + esc( T.appHelp ) + '</p>' +
			'<p class="hub-applink"><a href="' + esc( A.link ) + '">' + icon( 'link' ) + esc( ( A.link || '' ).replace( /^https?:\/\//, '' ) ) + '</a>' +
			'<button type="button" class="hub-btn hub-btn--ghost hub-btn--sm" data-copy>' + esc( T.copy ) + '</button></p>' +
			install +
			'<h3 class="hub-h hub-h--sub">' + icon( 'bell' ) + esc( T.pushTitle ) + '</h3>' + push +
			( A.guide ? '<p><a class="hub-btn hub-btn--ghost" href="' + esc( A.guide ) + '">' + icon( 'book' ) + esc( T.guide ) + '</a></p>' : '' );
		const on1 = ( sel, fn ) => {
			const b = $( sel, box );
			if ( b ) {
				b.addEventListener( 'click', async () => {
					b.disabled = true;
					try {
						await fn();
					} catch ( err ) {
						toast( err.message || T.error, true );
					}
					renderApp();
				} );
			}
		};
		on1( '[data-install]', async () => {
			installPrompt.prompt();
			await installPrompt.userChoice.catch( () => null );
			installPrompt = null;
		} );
		on1( '[data-push-on]', async () => {
			await pushOn();
			toast( T.pushIsOn );
		} );
		on1( '[data-push-off]', async () => {
			await pushOff();
			toast( T.saved );
		} );
		on1( '[data-push-test]', async () => {
			const r = await api( 'push/test', { method: 'POST' } );
			toast( r.devices ? T.pushSent : T.pushNo, ! r.devices );
			setTimeout( pushLog, 1500 );
		} );
		pushLog();
		on1( '[data-copy]', async () => {
			await navigator.clipboard.writeText( A.link );
			toast( T.copied );
		} );
	}
	// a device that already said yes keeps its subscription fresh on the server (it can change or get lost)
	( async () => {
		if ( pushable() && 'granted' === Notification.permission ) {
			const sub = await currentSub().catch( () => null );
			if ( sub ) {
				S.push = true; // the phone notifies: no second notification from the open page
				api( 'push', { method: 'POST', json: subJson( sub ) } ).catch( () => null ); // with its keys (31 December)
			}
		}
	} )();

	/* ---------- polling and notifications ---------- */
	let lastTotal = S.counts.total || 0;
	let lastKeys = new Set();
	/* a new version is live: the app on the phone stays open for days, so it reloads itself – when nobody is typing
	   and no sheet is open, or the next time it comes to the front */
	let reloading = false;
	let waiting = false;
	function reloadWhenIdle() {
		const busy = () => document.querySelector( '.hub-sheet' ) || ( document.activeElement && /^(INPUT|TEXTAREA|SELECT)$/.test( document.activeElement.tagName ) && document.activeElement.value );
		if ( reloading ) {
			return;
		}
		if ( document.hidden || ! busy() ) {
			reloading = true;
			window.location.reload();
			return;
		}
		if ( waiting ) {
			return;
		}
		waiting = true;
		document.addEventListener( 'visibilitychange', () => {
			if ( ! document.hidden && ! busy() && ! reloading ) {
				reloading = true;
				window.location.reload();
			}
		} );
	}

	async function poll() {
		try {
			const d = await api( 'poll' );
			root.classList.remove( 'is-offline' );
			if ( d.v && B.v && d.v !== B.v ) {
				reloadWhenIdle();
			}
			const fresh = ( d.latest || [] ).filter( ( i ) => ! lastKeys.has( i.key + ':' + i.ts ) );
			if ( ! S.push && d.counts.total > lastTotal && fresh.length && 'Notification' in window && 'granted' === Notification.permission && ( document.hidden || fresh[ 0 ].key !== S.open ) ) {
				const n = new Notification( fresh[ 0 ].title || T.notifyTitle, { body: fresh[ 0 ].sub || '', tag: 'oys-hub-' + fresh[ 0 ].key } );
				n.onclick = () => {
					window.focus();
					openItem( fresh[ 0 ].key );
					n.close();
				};
			}
			lastKeys = new Set( ( d.latest || [] ).map( ( i ) => i.key + ':' + i.ts ) );
			lastTotal = d.counts.total;
			if ( undefined !== d.activity ) {
				const more = ( d.activity || 0 ) > S.act.unread;
				setActBadge( d.activity );
				if ( more && 'alerts' === S.view && ! document.hidden ) {
					loadAlerts( false );
				}
			}
			const changed = JSON.stringify( d.counts ) !== JSON.stringify( S.counts );
			setBadges( d.counts );
			if ( changed && 'inbox' === S.view ) {
				loadInbox();
			} else if ( changed && 'today' === S.view ) {
				refreshToday();
			}
		} catch ( e ) {
			root.classList.add( 'is-offline' );
		}
	}
	function refreshCountsSoon() {
		setTimeout( poll, 600 );
	}

	/* ---------- iPhone: the Hub stays inside what is visible (the keyboard, the browser's bars) ---------- */
	const vv = window.visualViewport;
	let refitNow = () => {};
	if ( vv ) {
		// Áron, 30 December („Itt szétcsúszik a chat”): after the keyboard closed, iOS did not always tell, the conversation
		// kept the keyboard's height and the list showed under it. Now the layer follows what is visible only while one types
		// (the keyboard is open); otherwise it is the whole screen (100dvh), and it is measured again on every change of focus.
		const typing = () => {
			const a = document.activeElement;
			return !! a && root.contains( a ) && ( 'TEXTAREA' === a.tagName || a.isContentEditable || ( 'INPUT' === a.tagName && ! /^(checkbox|radio|button|submit|reset|file|range|color|image)$/i.test( a.type || '' ) ) );
		};
		// Olívia, 31 December (the same picture again): the keyboard counts as open only when it really takes room – what is
		// visible is clearly shorter than the full screen (measured while nobody types) – not just because a field still has
		// the focus after the keyboard went away
		let full = Math.max( window.innerHeight || 0, vv.height || 0 );
		const fit = () => {
			if ( ! typing() ) {
				full = Math.max( window.innerHeight || 0, vv.height || 0 );
			}
			if ( ! isPhone() || ! typing() || vv.height > Math.max( full, window.innerHeight || 0 ) - 120 ) {
				root.style.removeProperty( '--hub-vv-h' );
				root.style.removeProperty( '--hub-vv-top' );
				return;
			}
			root.style.setProperty( '--hub-vv-h', Math.round( vv.height ) + 'px' );
			root.style.setProperty( '--hub-vv-top', Math.max( 0, Math.round( vv.offsetTop ) ) + 'px' );
		};
		const refit = () => [ 0, 120, 350, 800 ].forEach( ( ms ) => setTimeout( fit, ms ) );
		refitNow = refit; // a layer opened or closed, a conversation drawn anew: the field that had the keyboard may be gone
		vv.addEventListener( 'resize', fit );
		vv.addEventListener( 'scroll', fit );
		document.addEventListener( 'focusin', refit );
		document.addEventListener( 'focusout', refit );
		window.addEventListener( 'resize', refit );
		window.addEventListener( 'pageshow', refit );
		document.addEventListener( 'visibilitychange', refit );
		window.addEventListener( 'orientationchange', refit );
		// a tap on the messages while typing closes the keyboard (the field lets go of the focus), as in every chat app
		root.addEventListener( 'touchstart', ( e ) => {
			const a = document.activeElement;
			if ( isPhone() && typing() && e.target.closest && e.target.closest( '[data-msgs]' ) && ! e.target.closest( 'a, button, input, textarea' ) && a && a.blur ) {
				a.blur();
			}
		}, { passive: true } );
		fit();
	}

	/* ---------- iPhone: a layer's scroll box scrolls at once, the page behind it stays still ----------
	   On a phone the page itself scrolls (hub.css); only full-screen layers (a conversation, the customer card, a sheet)
	   scroll inside. iOS can lose the touch scrolling of such a box when it is shown or refilled: a nudge (overflow off
	   and on, with a layout in between) gives it back. Never while a list is just updating (that would stop a flick). */
	const settle = () => {
		const layer = isPhone() && ( root.classList.contains( 'is-conv' ) || root.classList.contains( 'is-info' ) || !! document.querySelector( '.hub-sheet' ) );
		document.documentElement.classList.toggle( 'oys-hub-locked', layer );
		// a field under the layer (the list's search) must not keep the focus: the layer would take the keyboard's height
		const f = document.activeElement;
		if ( layer && f && f.blur && /^(INPUT|TEXTAREA|SELECT)$/.test( f.tagName ) && ! f.closest( '.hub-conv, .hub-ctx, .hub-sheet' ) ) {
			f.blur();
		}
		refitNow();
		if ( layer ) {
			[ '[data-msgs]', '[data-ctx]', '.hub-sheet__box' ].forEach( ( s ) => document.querySelectorAll( s ).forEach( nudge ) );
		}
	};
	if ( 'MutationObserver' in window ) {
		const later = () => requestAnimationFrame( settle );
		new MutationObserver( later ).observe( root, { attributes: true, attributeFilter: [ 'class' ], childList: true } );
		new MutationObserver( later ).observe( document.body, { childList: true } );
	}

	/* ---------- start ---------- */
	shell();
	setBadges( S.counts );
	setActBadge( S.act.unread );
	const hash = window.location.hash.replace( '#', '' );
	if ( /^[tc]\d+$/.test( hash ) ) {
		go( 'inbox', false );
		openItem( hash );
	} else if ( /^s\d+$/.test( hash ) ) {
		go( 'calendar', false );
		openSheet( parseInt( hash.slice( 1 ), 10 ) );
	} else if ( 'alerts' === hash || ( ! hash && 'alerts' === B.start ) ) {
		go( B.manage ? 'alerts' : 'today', false );
	} else if ( [ 'today', 'inbox', 'calendar', 'recordings', 'reports', 'more', 'settings' ].includes( hash ) ) {
		go( hash, false );
	} else {
		go( 'today', false );
	}
	poll();
	setInterval( poll, 20000 );
	// Áron, 30 December: pieces of a recording this browser still keeps (the class page was closed before they went up)
	if ( window.OYSRecSafe ) {
		setTimeout( () => window.OYSRecSafe.flush( B.nonce ), 3000 );
	}
	setInterval( () => {
		if ( S.open && ! document.hidden ) {
			loadConv( false );
		}
	}, 6000 );
	document.addEventListener( 'visibilitychange', () => {
		if ( ! document.hidden ) {
			poll();
		}
	} );
	window.addEventListener( 'keydown', ( e ) => {
		if ( 'Escape' === e.key ) {
			const lb = document.querySelector( '.hub-lightbox, .hub-sheet' );
			if ( lb && lb.classList.contains( 'hub-sheet--class' ) ) {
				closeSheet();
			} else if ( lb ) {
				lb.remove();
			} else if ( S.info ) {
				S.info = false;
				root.classList.remove( 'is-info' );
			}
		}
	} );
} )();
