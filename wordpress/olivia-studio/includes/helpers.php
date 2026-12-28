<?php
/**
 * Small shared helpers: time, money, URLs, notices.
 * All datetimes are stored in UTC ('Y-m-d H:i:s') and shown in the site time zone.
 */

defined( 'ABSPATH' ) || exit;

/**
 * A short signature for links (join, order, unsubscribe), bound to this site: on a WordPress network the salts are the
 * same on every site and the ids start at 1 on each, so without the site a link from one teacher's site would open the
 * same id on another (hlprv KB 2026-11-12, HathaFlow).
 */
function oys_sig( $data, $len = 20 ) {
	return substr( hash_hmac( 'sha256', $data . '|site-' . get_current_blog_id(), wp_salt( 'auth' ) ), 0, $len );
}

function oys_now() {
	return gmdate( 'Y-m-d H:i:s' );
}

function oys_utc_plus( $seconds ) {
	return gmdate( 'Y-m-d H:i:s', time() + (int) $seconds );
}

function oys_ts( $utc ) {
	return $utc ? strtotime( $utc . ' UTC' ) : 0;
}

/** Format a UTC datetime in the site time zone. */
function oys_date( $utc, $format = null ) {
	if ( ! $utc ) {
		return '';
	}
	$format = $format ? oys_date_format( $format ) : get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
	return wp_date( $format, oys_ts( $utc ) );
}

/**
 * The code's date formats are American (Nov 7, 6:00 pm). In Hungarian the order and the clock differ
 * (nov. 7. 18:00), so the formats are rewritten while the locale is Hungarian.
 */
/** Hungarian dates and suffixes: the language the page or email is written in (in the admin: the user's language). */
function oys_is_hu() {
	return 0 === strpos( function_exists( 'determine_locale' ) ? determine_locale() : get_locale(), 'hu' );
}

function oys_date_format( $format ) {
	if ( ! oys_is_hu() ) {
		return $format;
	}
	$map = array(
		'M j, Y g:i a'   => 'Y. M. j. G:i',
		'D M j, g:i a'   => 'M. j., D G:i',
		'l, F j · g:i a' => 'F j., l · G:i',
		'M j, g:i a'     => 'M. j. G:i',
		'M j, Y'         => 'Y. M. j.',
		'l, F j'         => 'F j., l',
		'l, F j \a\t g:i a' => 'F j., l, G:i', // the booking's confirmation: „december 16., szerda, 18:30” (not „… at 18:30”)
		'l, g:i a'       => 'l G:i',
		'F j'            => 'F j.',
		'M j'            => 'M. j.', // WordPress's Hungarian short months have no full stop (nov) – the date needs it (nov. 7.)
	);
	return $map[ $format ] ?? str_replace( array( 'g:i a', 'g a' ), array( 'G:i', 'G' ), $format );
}

/**
 * Hungarian: a suffix after a date that ends in a full stop drops the stop („2026. november 20.” + „-ig” →
 * „2026. november 20-ig”, „dec. 16.-án” → „dec. 16-án”). Other languages: unchanged.
 */
function oys_hu_suffix( $text ) {
	if ( ! oys_is_hu() ) {
		return $text;
	}
	return preg_replace( '/(\d)\.-(ig|tól|től|án|én|ra|re|i)(?![\p{L}])/u', '$1-$2', (string) $text );
}

function oys_time( $utc ) {
	return oys_date( $utc, 'g:i a' );
}

/**
 * Áron, 16 December (in Fort Myers): „legyen valami időzóna feltüntetés … adaptálódjon, ahol én vagyok … De azt mutassa,
 * hogy hánytól van” – a class time stays in the studio's time (Budapest); beside it an empty mark that oys.js fills with
 * the visitor's own time („magyar idő · nálad: 12:30–14:00”) only when their device keeps another clock.
 */
function oys_local_hint( $starts_utc, $ends_utc = '' ) {
	return '<span class="oys-local" data-oys-local="' . (int) oys_ts( $starts_utc ) . '"' . ( $ends_utc ? ' data-oys-local-end="' . (int) oys_ts( $ends_utc ) . '"' : '' ) . ' hidden></span>';
}

/** Local date + time (site time zone) to UTC string. */
function oys_local_to_utc( $local ) {
	$dt = date_create( $local, wp_timezone() );
	if ( ! $dt ) {
		return '';
	}
	return $dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
}

function oys_utc_to_local_input( $utc ) {
	return $utc ? wp_date( 'Y-m-d\TH:i', oys_ts( $utc ) ) : '';
}

function oys_money( $cents, $currency = null ) {
	$currency = strtoupper( $currency ?: OYS_Settings::get( 'currency' ) );
	$amount   = $cents / 100;
	if ( 'HUF' === $currency ) {
		// Forints: whole amounts, the sign after the number, thousands with a space (2 500 Ft).
		return number_format( round( $amount ), 0, ',', "\u{00A0}" ) . "\u{00A0}Ft";
	}
	$symbols = array( 'USD' => '$', 'EUR' => '€', 'GBP' => '£' );
	$sym     = $symbols[ $currency ] ?? $currency . ' ';
	$str     = fmod( $amount, 1.0 ) === 0.0 ? number_format_i18n( $amount ) : number_format_i18n( $amount, 2 );
	return $sym . $str;
}

function oys_cents_from_input( $value ) {
	$value = str_replace( array( '$', ',', ' ', "\u{00A0}", 'Ft', 'ft' ), '', (string) $value );
	return max( 0, (int) round( (float) $value * 100 ) );
}

function oys_page_url( $key, $args = array() ) {
	$id  = (int) get_option( 'oys_page_' . $key );
	$url = $id ? get_permalink( $id ) : home_url( '/' );
	return $args ? add_query_arg( $args, $url ) : $url;
}

function oys_book_url( $session_id ) {
	return oys_page_url( 'book', array( 'session' => (int) $session_id ) );
}

function oys_account_url( $tab = '' ) {
	return oys_page_url( 'account', $tab ? array( 'tab' => $tab ) : array() );
}

/** Class display names come from the theme's class posts; fall back to a tidy slug. */
function oys_class_title( $slug ) {
	$titles = apply_filters( 'oys_class_titles', array() );
	if ( isset( $titles[ $slug ] ) ) {
		return $titles[ $slug ];
	}
	return ucwords( str_replace( '-', ' ', (string) $slug ) );
}

function oys_class_options() {
	$titles = apply_filters( 'oys_class_titles', array() );
	return $titles ?: array( 'hatha-flow' => 'Hatha Flow', 'slow-flow' => 'Slow Flow' );
}

/** Online-only class (joined through the online link), not in the studio. */
function oys_is_online( $session ) {
	return $session && 'online' === ( $session->format ?? 'studio' );
}

/** In the studio and streamed live at the same time: people choose how they join. */
function oys_is_hybrid( $session ) {
	return $session && 'hybrid' === ( $session->format ?? 'studio' );
}

/** Can people join this session online (online-only or hybrid)? */
function oys_has_online( $session ) {
	return oys_is_online( $session ) || oys_is_hybrid( $session );
}

/** How someone takes part: 'online' or 'studio'. Online-only classes are always online. */
function oys_mode_for( $session, $mode = 'studio' ) {
	if ( oys_is_online( $session ) ) {
		return 'online';
	}
	return oys_is_hybrid( $session ) && 'online' === $mode ? 'online' : 'studio';
}

/**
 * A text stored as data (a product name, a feature line, a default location…) in the visitor's
 * language, when languages/olivia-studio-{locale}.mo has it. Texts Olivia types in herself stay as typed.
 */
function oys_t( $text ) {
	$text = (string) $text;
	return '' === $text || 'en' === oys_lang() ? $text : translate( $text, 'olivia-studio' ); // phpcs:ignore WordPress.WP.I18n
}

function oys_product_name( $product ) {
	return oys_t( is_array( $product ) ? ( $product['name'] ?? '' ) : (string) ( $product->name ?? '' ) );
}

function oys_product_text( $text ) {
	return oys_t( $text );
}

/** A language code the site knows (en, hu, es); anything else is English. */
function oys_valid_lang( $lang ) {
	$lang = sanitize_key( (string) $lang );
	return isset( OYS_I18n::LANGS[ $lang ] ) ? $lang : 'en';
}

/** Short label for the language a class is taught in (EN, HU, ES). */
function oys_lang_short( $lang ) {
	return OYS_I18n::LANGS[ oys_valid_lang( $lang ) ]['short'];
}

function oys_session_title( $session ) {
	if ( ! $session ) {
		return '';
	}
	return $session->title ? oys_t( $session->title ) : oys_class_title( $session->class_slug );
}

/** "Pay what you like" class: the price is only a suggestion, with a minimum for card payments. */
function oys_is_donation( $session ) {
	return $session && 'donation' === ( $session->pricing ?? 'fixed' );
}

/** Suggested donation amounts in cents (Studio → Settings), never below the minimum. */
function oys_donation_amounts() {
	$min = (int) OYS_Settings::get( 'donation_min_cents' );
	$out = array();
	foreach ( explode( ',', (string) OYS_Settings::get( 'donation_suggestions' ) ) as $v ) {
		$c = oys_cents_from_input( trim( $v ) );
		if ( $c >= $min && $c > 0 ) {
			$out[] = $c;
		}
	}
	$out = array_values( array_unique( $out ) );
	sort( $out );
	return $out ?: array( max( $min, 500 ) );
}

/** Price as shown on the timetable: "$25", "By donation" or "Free". */
function oys_price_label( $session, $mode = 'studio' ) {
	if ( oys_is_donation( $session ) ) {
		return __( 'By donation', 'olivia-studio' );
	}
	$price = OYS_Schedule::price_for( $session, $mode );
	return $price ? oys_money( $price ) : __( 'Free', 'olivia-studio' );
}

/** The studio's Facebook group (Studio → Settings), or ''. */
function oys_fb_group_url() {
	return esc_url_raw( (string) OYS_Settings::get( 'fb_group_url' ) );
}

/** "Join our Facebook group" link for forms, booking pages and the account. */
function oys_fb_group_link( $text = '' ) {
	$url = oys_fb_group_url();
	if ( ! $url ) {
		return '';
	}
	$text = $text ?: __( 'Join our Facebook group: class news, photos and a friendly community', 'olivia-studio' );
	return '<p class="oys-fb"><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . oys_icon( 'facebook' ) . '<span>' . esc_html( $text ) . '</span>' . oys_icon( 'arrow' ) . '</a></p>';
}

/** One-shot notices shown on the next page view (per user or per browser). */
function oys_flash( $message, $type = 'ok' ) {
	$key = oys_flash_key();
	$all = get_transient( $key ) ?: array();
	$all[] = array( 'm' => $message, 't' => $type );
	set_transient( $key, $all, 300 );
}

function oys_flash_key() {
	if ( is_user_logged_in() ) {
		return 'oys_flash_u' . get_current_user_id();
	}
	if ( empty( $_COOKIE['oys_fk'] ) ) {
		$k = wp_generate_password( 20, false );
		if ( ! headers_sent() ) {
			setcookie( 'oys_fk', $k, 0, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true );
		}
		$_COOKIE['oys_fk'] = $k;
	}
	return 'oys_flash_g' . preg_replace( '/[^A-Za-z0-9]/', '', $_COOKIE['oys_fk'] );
}

function oys_render_flash() {
	$key = oys_flash_key();
	$all = get_transient( $key );
	if ( ! $all ) {
		return '';
	}
	delete_transient( $key );
	$out = '';
	foreach ( $all as $n ) {
		$out .= '<p class="oys-notice oys-notice--' . esc_attr( $n['t'] ) . '" role="status">' . wp_kses_post( $n['m'] ) . '</p>';
	}
	return $out;
}

function oys_redirect( $url ) {
	wp_safe_redirect( $url );
	exit;
}

function oys_icon( $name ) {
	$icons = array(
		'clock'    => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
		'video'    => '<circle cx="12" cy="12" r="8.5"/><path d="M10.2 8.6v6.8l5.3-3.4z"/>',
		'pin'      => '<path d="M12 21s-6.5-5.6-6.5-11a6.5 6.5 0 0 1 13 0C18.5 15.4 12 21 12 21z"/><circle cx="12" cy="10" r="2.3"/>',
		'users'    => '<circle cx="9" cy="8" r="3.2"/><path d="M3.5 19c.6-3.2 2.8-5 5.5-5s4.9 1.8 5.5 5"/><circle cx="17" cy="9" r="2.5"/><path d="M15.5 14.2c2.4.2 4.2 1.9 4.8 4.8"/>',
		'calendar' => '<rect x="3.5" y="5" width="17" height="15.5" rx="1.5"/><path d="M3.5 9.5h17M8 3v4M16 3v4"/>',
		'check'    => '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
		'arrow'    => '<path d="M4.5 12h15M13.5 6l6 6-6 6"/>',
		'screen'   => '<rect x="3" y="4.5" width="18" height="12" rx="1.5"/><path d="M9 20h6M12 16.5V20"/>',
		'ticket'   => '<path d="M3.5 8.5a2 2 0 0 0 0 4v3.5h17v-3.5a2 2 0 0 1 0-4V5h-17z"/><path d="M14 5v11"/>',
		'gift'     => '<rect x="3.5" y="9" width="17" height="11.5" rx="1"/><path d="M3.5 12.5h17M12 9v11.5"/><path d="M12 9c-1.5-3.5-5.5-4-5.5-1.5S9.5 9 12 9zm0 0c1.5-3.5 5.5-4 5.5-1.5S14.5 9 12 9z"/>',
		'user'     => '<circle cx="12" cy="8" r="3.5"/><path d="M5 20c.8-3.8 3.6-6 7-6s6.2 2.2 7 6"/>',
		'facebook' => '<path d="M14.5 8.5h2.5V5h-2.5C12 5 10.5 6.6 10.5 9v2H8v3.5h2.5V21H14v-6.5h2.6l.4-3.5h-3V9.3c0-.5.2-.8.5-.8z"/>',
		'heart'    => '<path d="M12 20s-7.5-4.6-7.5-10A4.3 4.3 0 0 1 12 7.4 4.3 4.3 0 0 1 19.5 10c0 5.4-7.5 10-7.5 10z"/>',
		'mail'     => '<rect x="3.5" y="5.5" width="17" height="13" rx="1.5"/><path d="m4 7 8 6 8-6"/>',
		'camera'   => '<path d="M4 8.5h3.2l1.6-2.3h6.4l1.6 2.3H20v10.5H4z"/><circle cx="12" cy="13.4" r="3.3"/>',
		'chat'     => '<path d="M4.5 6.5h15v9.5H10l-4 3.5V16H4.5z"/>',
		'close'    => '<path d="M7 7l10 10M17 7 7 17"/>',
		'card'     => '<rect x="3.5" y="6" width="17" height="12.5" rx="2"/><path d="M3.5 10.2h17M7 15h3.5"/>',
		'history'  => '<path d="M4.6 12a7.4 7.4 0 1 0 2.2-5.2"/><path d="M4.3 4.6v3.3h3.3M12 8.2V12l2.6 1.6"/>',
	);
	return '<svg class="oys-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ( $icons[ $name ] ?? '' ) . '</svg>';
}

/** Log to the PHP error log when WP_DEBUG is on. */
/**
 * The studio's look (kérés a chatből, 2026-12-23: „Lehessen választani 1-2 féle arculatot a hathaflown belül az adminban
 * is nekik!”): '' = the site's own vivid palette, 'sand' (Homok: beige, espresso, terracotta) or 'earth' (Föld: olive,
 * clay, ochre). Chosen in Studio → Settings → Look; a platform can set it per site (filter oy_look, the theme uses it too).
 * Each stylesheet has a recoloured copy per look in assets/looks/ (dev/build-looks.py).
 */
function oys_look() {
	if ( ! oys_looks_on() ) {
		return '';
	}
	$look = (string) apply_filters( 'oy_look', (string) OYS_Settings::get( 'look' ) );
	return isset( OYS_Settings::LOOKS[ $look ] ) && '' !== $look ? $look : '';
}

/**
 * Can this site choose a look? Only the HathaFlow sites (kérés a chatből, 2026-12-23: „uristen de ne olivia oldalán
 * módosíts színeket hanem majd a kész hathaflow oldalon ami magyaroknak szól”): the theme turns it on for its HathaFlow
 * editions (filter oys_looks_on), a site can with OYS_LOOKS in wp-config.php. Off, the setting is not shown and the
 * site keeps its own colours whatever is saved.
 */
function oys_looks_on() {
	return (bool) apply_filters( 'oys_looks_on', defined( 'OYS_LOOKS' ) && OYS_LOOKS );
}

/** A stylesheet of the plugin in the studio's look: assets/<name>.css, or its recoloured copy in assets/looks/. */
function oys_look_css( $name ) {
	$look = oys_look();
	if ( '' !== $look ) {
		return OYS_URL . 'assets/looks/' . $name . '-' . $look . '.css';
	}
	// the minified copy when there is one (wordpress/dev/build-min.py; the tests keep it in step with the source), the
	// readable file with SCRIPT_DEBUG
	$min = ! ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) && is_readable( OYS_DIR . 'assets/' . $name . '.min.css' );
	return OYS_URL . 'assets/' . $name . ( $min ? '.min' : '' ) . '.css';
}

/** A colour in the studio's look ('#DB2E5C' → '#9E5A3C' in Sand), from assets/looks/colours.json; others as they are. */
function oys_look_hex( $hex, $look = null ) {
	static $map = null;
	$look = null === $look ? oys_look() : (string) $look;
	if ( '' === $look ) {
		return $hex;
	}
	if ( null === $map ) {
		$map = json_decode( (string) @file_get_contents( OYS_DIR . 'assets/looks/colours.json' ), true ); // phpcs:ignore
		$map = is_array( $map ) ? $map : array();
	}
	$h = strtoupper( ltrim( (string) $hex, '#' ) );
	$h = 3 === strlen( $h ) ? $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2] : $h;
	return isset( $map[ $look ][ $h ] ) ? '#' . $map[ $look ][ $h ] : $hex;
}

/** Every colour in a piece of HTML or CSS (#hex, rgb()/rgba()) in the studio's look: the emails, the login page. */
function oys_look_recolor( $text, $look = null ) {
	$look = null === $look ? oys_look() : (string) $look;
	if ( '' === $look ) {
		return (string) $text;
	}
	$text = preg_replace_callback( '/#([0-9a-fA-F]{6}|[0-9a-fA-F]{3})(?![0-9a-zA-Z])/', fn( $m ) => oys_look_hex( '#' . $m[1], $look ), (string) $text );
	return preg_replace_callback( '/rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*(?=[,)])/', function ( $m ) use ( $look ) {
		$new = oys_look_hex( sprintf( '#%02X%02X%02X', $m[1], $m[2], $m[3] ), $look );
		return '#' === $new[0] && 7 === strlen( $new ) && strtoupper( $new ) !== sprintf( '#%02X%02X%02X', $m[1], $m[2], $m[3] )
			? substr( $m[0], 0, strpos( $m[0], '(' ) + 1 ) . hexdec( substr( $new, 1, 2 ) ) . ', ' . hexdec( substr( $new, 3, 2 ) ) . ', ' . hexdec( substr( $new, 5, 2 ) )
			: $m[0];
	}, $text );
}

function oys_log( $message, $context = array() ) {
	if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		error_log( '[olivia-studio] ' . $message . ( $context ? ' ' . wp_json_encode( $context ) : '' ) );
	}
}
