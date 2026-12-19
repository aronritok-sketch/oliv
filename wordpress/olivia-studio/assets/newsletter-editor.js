/**
 * The newsletter editor (Áron, 18 December: „a hírlevél szerkesztőjét is csináld meg rendesen!”): a toolbar that writes
 * the newsletter's simple format for her (subheading, bold, list, link, picture from the media library, quote, line,
 * first name, password button), a live preview that shows the letter as the guests will see it while she types, and a
 * reminder before leaving with changes that are not saved.
 */
( function () {
	'use strict';
	const form = document.querySelector( '[data-nl-form]' );
	const body = document.querySelector( '[data-nl-body]' );
	if ( ! form || ! body || ! window.OYS_NL ) {
		return;
	}
	const T = window.OYS_NL.i18n || {};
	const frame = document.querySelector( '[data-nl-preview]' );
	const side = document.querySelector( '[data-nl-side]' );
	const dirtyNote = document.querySelector( '[data-nl-dirty]' );
	const field = ( n ) => form.querySelector( '[name="' + n + '"]' );
	let dirty = false;

	/* ---------- writing ---------- */
	const changed = () => body.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	// the text around the cursor: everything before, the selection, everything after
	const parts = () => [ body.value.slice( 0, body.selectionStart ), body.value.slice( body.selectionStart, body.selectionEnd ), body.value.slice( body.selectionEnd ) ];
	const put = ( before, text, after, selFrom, selTo ) => {
		body.value = before + text + after;
		body.focus();
		body.setSelectionRange( before.length + ( selFrom ?? text.length ), before.length + ( selTo ?? text.length ) );
		changed();
	};
	// a block of its own: a blank line before and after it
	const block = ( text, selFrom, selTo ) => {
		const [ b, , a ] = parts();
		const pre = '' === b.trim() ? b.replace( /\s*$/, '' ) : b.replace( /\s*$/, '\n\n' );
		const post = '' === a.trim() ? '\n\n' : a.replace( /^\s*/, '\n\n' );
		put( pre, text, post, selFrom, selTo );
	};
	// every selected line (or the cursor's line) gets a prefix
	const prefix = ( mark, fallback ) => {
		const [ b, sel, a ] = parts();
		if ( sel ) {
			const lines = sel.split( '\n' ).map( ( l ) => ( l.trim() ? mark + l.replace( new RegExp( '^' + mark.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' ) ), '' ) : l ) );
			put( b, lines.join( '\n' ), a, 0, lines.join( '\n' ).length );
			return;
		}
		const start = b.lastIndexOf( '\n' ) + 1;
		const line = b.slice( start ) + a.split( '\n' )[ 0 ];
		if ( line.trim() ) {
			const rest = a.slice( a.split( '\n' )[ 0 ].length );
			put( body.value.slice( 0, start ), mark + line.replace( new RegExp( '^' + mark.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' ) ), '' ), rest );
			return;
		}
		block( mark + fallback, mark.length, mark.length + fallback.length );
	};
	const actions = {
		h2: () => prefix( '## ', T.heading || 'Subheading' ),
		list: () => prefix( '- ', T.item || 'first point' ),
		quote: () => prefix( '> ', T.quote || 'quote' ),
		bold: () => {
			const [ b, sel, a ] = parts();
			const text = sel || T.bold || 'bold';
			put( b, '**' + text + '**', a, 2, 2 + text.length );
		},
		link: () => {
			const [ b, sel, a ] = parts();
			const url = window.prompt( T.linkUrl || 'https://', 'https://' );
			if ( ! url || ! /^https?:\/\/\S+$/.test( url.trim() ) ) {
				body.focus();
				return;
			}
			const text = sel || T.linkText || 'link';
			put( b, '[' + text + '](' + url.trim() + ')', a, 1, 1 + text.length );
		},
		hr: () => block( '---' ),
		name: () => {
			const [ b, , a ] = parts();
			put( b, '{first_name}', a );
		},
		password: () => block( '{password_button}' ),
		image: () => {
			if ( ! window.wp || ! window.wp.media ) {
				return;
			}
			// remember where the cursor was: the media window takes the focus
			const at = [ body.selectionStart, body.selectionEnd ];
			const media = window.wp.media( { title: T.pick || '', button: { text: T.insert || '' }, library: { type: 'image' }, multiple: false } );
			media.on( 'select', () => {
				const img = media.state().get( 'selection' ).first().toJSON();
				const src = ( img.sizes && ( img.sizes.large || img.sizes.full ) ? ( img.sizes.large || img.sizes.full ).url : img.url ) || '';
				if ( ! /^https?:\/\//.test( src ) ) {
					return;
				}
				const alt = String( img.alt || img.title || '' ).replace( /[\[\]\n]/g, ' ' ).trim();
				body.focus();
				body.setSelectionRange( at[ 0 ], at[ 1 ] );
				block( '![' + alt + '](' + src + ')' );
			} );
			media.open();
		},
	};
	document.querySelectorAll( '[data-nl]' ).forEach( ( b ) => b.addEventListener( 'click', ( e ) => {
		e.preventDefault();
		const act = actions[ b.dataset.nl ];
		if ( act ) {
			act();
		}
	} ) );
	// Ctrl/⌘+B = bold, Ctrl/⌘+K = link, like in every editor
	body.addEventListener( 'keydown', ( e ) => {
		if ( ( e.ctrlKey || e.metaKey ) && ! e.altKey && ( 'b' === e.key || 'k' === e.key ) ) {
			e.preventDefault();
			actions[ 'b' === e.key ? 'bold' : 'link' ]();
		}
	} );

	/* ---------- the live preview ---------- */
	let timer = 0;
	let seq = 0;
	const refresh = async () => {
		const mine = ++seq;
		side && side.classList.add( 'is-loading' );
		try {
			const res = await fetch( window.OYS_NL.preview, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': window.OYS_NL.nonce },
				body: JSON.stringify( { subject: field( 'subject' ).value, preheader: field( 'preheader' ).value, body: body.value, button_label: field( 'button_label' ).value, button_url: field( 'button_url' ).value } ),
			} );
			const d = await res.json();
			if ( mine !== seq || ! res.ok || ! frame ) {
				return;
			}
			// keep the place she was looking at in the letter
			let y = 0;
			try {
				y = frame.contentWindow.scrollY || 0;
			} catch ( err ) {}
			frame.addEventListener( 'load', () => {
				try {
					frame.contentWindow.scrollTo( 0, y );
				} catch ( err ) {}
			}, { once: true } );
			frame.srcdoc = d.html;
			const s = document.querySelector( '[data-nl-subject]' );
			const p = document.querySelector( '[data-nl-pre]' );
			if ( s ) {
				s.textContent = d.subject;
			}
			if ( p ) {
				p.textContent = field( 'preheader' ).value;
			}
		} catch ( err ) {
		} finally {
			if ( mine === seq ) {
				side && side.classList.remove( 'is-loading' );
			}
		}
	};
	form.addEventListener( 'input', ( e ) => {
		if ( ! e.target.name || 'brief' === e.target.name ) {
			return;
		}
		dirty = true;
		if ( dirtyNote ) {
			dirtyNote.hidden = false;
		}
		clearTimeout( timer );
		timer = setTimeout( refresh, 450 );
	} );

	/* ---------- not saved yet ---------- */
	// „Save and schedule” without a day: say so here, before anything is sent off
	form.addEventListener( 'submit', ( e ) => {
		const b = e.submitter, day = form.querySelector( '[data-nl-date]' );
		if ( b && b.hasAttribute( 'data-nl-schedule' ) && day && ! day.value ) {
			e.preventDefault();
			e.stopImmediatePropagation();
			day.setCustomValidity( b.dataset.askDay || '' );
			day.reportValidity();
			day.focus();
		}
	} );
	// the note is only for that button: a day typed in, or any other button, clears it (no past-day check here – „Save
	// draft” must always work; the server says if the time is not in the future)
	const clearDay = () => { const day = form.querySelector( '[data-nl-date]' ); if ( day ) { day.setCustomValidity( '' ); } };
	form.addEventListener( 'input', clearDay );
	form.addEventListener( 'click', ( e ) => { if ( e.target.closest( 'button' ) && ! e.target.closest( '[data-nl-schedule]' ) ) { clearDay(); } }, true );
	form.addEventListener( 'submit', () => {
		dirty = false;
	} );
	window.addEventListener( 'beforeunload', ( e ) => {
		if ( dirty ) {
			e.preventDefault();
			e.returnValue = T.leave || '';
		}
	} );
}() );
