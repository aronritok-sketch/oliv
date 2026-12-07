<?php
/**
 * Olívia jóga (oliviajoga.hu) – iu_theme child theme (HelloProVision delivery, hlprv deploy/README.md).
 *
 * Built by the oliv repo's oliviajoga-hu/build.py --wp: the same pages, titles, words and photos as the static
 * oliviajoga.hu. Every page is a WordPress page at the old address (/rólam, /árak …, no trailing slash); its content
 * is the page's HTML (an HTML block, editable); the header, footer, titles and descriptions come from data/site.json.
 * Edit the source (oliviajoga-hu/) and rebuild, not here.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/inc/setup.php';
require_once __DIR__ . '/inc/image-position.php';
require_once __DIR__ . '/inc/page-editor.php'; // Szerkesztés a weboldalon (Olivia, 11.13) – from wordpress/olivia-yoga, copied by build.py --wp
require_once __DIR__ . '/inc/ai.php'; // MI-ajánlás: saját llms.txt és tiszta oldalszöveg (Áron, 11.18)
require_once __DIR__ . '/inc/consent.php'; // sütisáv + GA4 hozzájárulással (Arovia, 11.17)
require_once __DIR__ . '/inc/mail.php'; // levélküldés a VPS postafiókján át (OYS_SMTP_*, hpv-mail wp-link)
require_once __DIR__ . '/inc/remote.php'; // a távirányító (Áron, 11.17): X-OYS-Auth + /?rest_route=/oj/v1/…
if ( is_file( __DIR__ . '/inc/hpv-kit.php' ) ) { // HelloProVision élesítési csomag – build.py --wp hozza (wordpress/hpv/hpv-kit.php)
	require_once __DIR__ . '/inc/hpv-kit.php';
}

/*
 * A régi oldal eltüntetése a böngészőkből (Áron, 2026-11-17: „ha megnyitom, már olyan eszközről, ahol a cookie-k betöltenek,
 * akkor még a régi oldalt nyitja meg”). A régi oliviajoga.hu (ELIN) 301-gyel – „végleges” átirányítással – küldött a
 * Google Site-ra, és a böngészők ezt megjegyzik: aki járt ott, annál a böngésző meg sem kérdezi az új szervert. Amint a
 * böngésző az új oldal bármelyik címét eléri (pl. https://oliviajoga.hu/?uj), egyszer kiürítjük nála ennek az oldalnak a
 * tárolt adatait (Clear-Site-Data: "cache" – a sütik és a belépés maradnak), így a régi átirányítást is elfelejti; a HSTS
 * (a szerver küldi) innentől a http-s régi bejegyzést is megkerüli. Böngészőnként egyszer: az oj_fresh technikai süti jelzi.
 */
add_action( 'send_headers', function () {
	if ( headers_sent() || ! is_ssl() || is_admin() || wp_doing_ajax() || isset( $_COOKIE['oj_fresh'] ) ) {
		return;
	}
	header( 'Clear-Site-Data: "cache"' );
	setcookie( 'oj_fresh', '1', array( 'expires' => time() + 2 * YEAR_IN_SECONDS, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax' ) );
} );

/**
 * The site's icon as real files (Áron, 25 November: „mindenhol legyen favicon a találatokban” – Google showed the
 * WordPress logo: the icon was only an inline picture, and /favicon.ico went to WordPress's own logo). The same green
 * circle with the pink dot; 48 / 96 / 192 px for search results, 180 px for phones' home screens.
 */
function oj_icon_links() {
	$u = get_stylesheet_directory_uri() . '/assets/icons/';
	return '<link rel="icon" href="' . esc_url( $u . 'favicon.svg' ) . '" type="image/svg+xml">' . "\n"
		. '<link rel="icon" href="' . esc_url( $u . 'favicon-48.png' ) . '" sizes="48x48" type="image/png">' . "\n"
		. '<link rel="icon" href="' . esc_url( $u . 'favicon-96.png' ) . '" sizes="96x96" type="image/png">' . "\n"
		. '<link rel="icon" href="' . esc_url( $u . 'favicon-192.png' ) . '" sizes="192x192" type="image/png">' . "\n"
		. '<link rel="apple-touch-icon" href="' . esc_url( $u . 'apple-touch-icon.png' ) . '">' . "\n";
}

/** /favicon.ico (browsers and search engines ask for it without reading the page): the icon itself, with 200. */
add_action( 'do_faviconico', function () {
	$file = get_stylesheet_directory() . '/assets/icons/favicon.ico';
	if ( get_option( 'site_icon' ) || ! is_file( $file ) || headers_sent() ) {
		return; // an icon chosen in the Customizer wins
	}
	status_header( 200 );
	header( 'Content-Type: image/x-icon' );
	header( 'Content-Length: ' . filesize( $file ) );
	header( 'Cache-Control: public, max-age=604800' );
	readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	exit;
} );

/** The theme's data: pages (title, description, schema, prefooter, content), header, footer, menu. */
function oj_data() {
	static $data = null;
	if ( null === $data ) {
		$data = json_decode( (string) file_get_contents( __DIR__ . '/data/site.json' ), true ) ?: array();
	}
	return $data;
}

/**
 * The photos: uploads/oliviajoga-img (the VPS copies oliviajoga-hu/assets/img there, projects.json media_dir), or
 * else straight from the oliv repo on GitHub.
 */
function oj_media_url() {
	$up  = wp_upload_dir( null, false );
	$dir = defined( 'OJ_MEDIA_DIR' ) ? OJ_MEDIA_DIR : $up['basedir'] . '/oliviajoga-img';
	if ( is_dir( $dir ) ) {
		return $up['baseurl'] . '/' . basename( $dir );
	}
	return 'https://raw.githubusercontent.com/aronritok-sketch/oliv/claude/nifty-ramanujan-3zifiu/oliviajoga-hu/assets/img';
}

/**
 * Olivia's online site (live online yoga, online prenatal class, her account, the online gift card): www.oliviajoga.online;
 * on the dev server its dev copy. OJ_ONLINE_URL (wp-config.php) overrides both.
 */
function oj_online_url() {
	if ( defined( 'OJ_ONLINE_URL' ) ) {
		return untrailingslashit( OJ_ONLINE_URL );
	}
	if ( 'dev.helloprovision.com' === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
		return 'https://dev.helloprovision.com/oliviayoga-booking';
	}
	return 'https://oliviajoga.online';
}

/**
 * The site from 26 November (Olivia, 11.12 doc): her classes ended on 25 November, the online yoga goes on – the theme
 * switches by itself on that day (Budapest time). Preview before: ?nov26=1 (a cookie keeps it; ?nov26=0 ends it).
 */
function oj_after() {
	static $after = null;
	if ( null !== $after ) {
		return $after;
	}
	$from = oj_data()['after']['from'] ?? '';
	if ( '' === $from ) {
		return $after = false;
	}
	$today = wp_date( 'Y-m-d', null, new DateTimeZone( 'Europe/Budapest' ) );
	if ( $today >= $from ) {
		return $after = true;
	}
	$ask = isset( $_GET['nov26'] ) ? sanitize_key( wp_unslash( $_GET['nov26'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification
	if ( null !== $ask ) {
		return $after = '1' === $ask;
	}
	return $after = isset( $_COOKIE['oj_nov26'] ) && '1' === $_COOKIE['oj_nov26'];
}

add_action( 'init', function () {
	if ( ! isset( $_GET['nov26'] ) || headers_sent() ) { // phpcs:ignore WordPress.Security.NonceVerification
		return;
	}
	$on = '1' === sanitize_key( wp_unslash( $_GET['nov26'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
	setcookie( 'oj_nov26', $on ? '1' : '', $on ? time() + 30 * DAY_IN_SECONDS : time() - 3600, COOKIEPATH ?: '/', COOKIE_DOMAIN, is_ssl(), true );
} );

/** Header, footer and the pages' built HTML for today: the version from 26 November once that day has come. */
function oj_chrome( $key ) {
	$d = oj_data();
	if ( oj_after() && isset( $d['after'][ $key ] ) ) {
		return $d['after'][ $key ];
	}
	return $d[ $key ] ?? '';
}

/** Placeholders in the built HTML → this site's addresses. */
function oj_fill( $html ) {
	static $map = null;
	if ( null === $map ) {
		$map = array(
			'%%HOME%%'   => untrailingslashit( home_url() ),
			'%%THEME%%'  => get_stylesheet_directory_uri(),
			'%%MEDIA%%'  => oj_media_url(),
			'%%ONLINE%%' => oj_online_url(),
		);
		// a page edited in WordPress before the addresses lost their accents still links to /r%C3%B3lam: straight to /rolam
		foreach ( (array) ( oj_data()['moved'] ?? array() ) as $old => $new ) {
			foreach ( array( '"', '#', '?' ) as $end ) {
				$map[ '%%HOME%%/' . str_replace( '%2F', '/', rawurlencode( (string) $old ) ) . $end ] = untrailingslashit( home_url() ) . ( '' === (string) $new ? '/' : '/' . $new ) . $end;
			}
		}
	}
	return strtr( oj_apply_positions( (string) $html ), $map ); // a képek helye az adminból (inc/image-position.php)
}

/** The old address of the current page ('' = home, '404'). */
function oj_path() {
	if ( is_front_page() ) {
		return '';
	}
	if ( is_page() ) {
		$p = get_queried_object();
		return rawurldecode( (string) get_page_uri( $p ) );
	}
	return '404';
}

/** The data of a page (old address); a page made in WordPress later gets the defaults. */
function oj_page( $path ) {
	$pages = oj_data()['pages'] ?? array();
	if ( isset( $pages[ $path ] ) ) {
		$p = $pages[ $path ];
		if ( oj_after() && isset( oj_data()['after']['pages'][ $path ] ) ) {
			$p['prefooter'] = oj_data()['after']['pages'][ $path ]['prefooter'];
			$p['desc']      = oj_data()['after']['pages'][ $path ]['desc'] ?? $p['desc'];
		}
		return $p;
	}
	$home = $pages[''] ?? array();
	return array(
		'title'     => wp_get_document_title(),
		'desc'      => is_singular() ? wp_strip_all_tags( get_the_excerpt() ) : '',
		'cls'       => 'is-page',
		'schema'    => '',
		'prefooter' => oj_after() ? ( oj_data()['after']['pages']['']['prefooter'] ?? '' ) : ( $home['prefooter'] ?? '' ),
	);
}

add_action( 'after_setup_theme', function () {
	add_theme_support( 'title-tag' );
	add_theme_support( 'html5', array( 'style', 'script' ) );
} );

add_action( 'wp_enqueue_scripts', function () {
	wp_dequeue_style( 'parent-style' ); // iu_theme's base styles reset type and spacing
	wp_dequeue_style( 'style' );        // style.css only holds the theme header
	$v = oj_data()['version'] ?? null;
	wp_enqueue_style( 'oj-fonts', 'https://fonts.googleapis.com/css2?family=Anton&family=Cabin:ital,wght@0,400..700;1,400..700&display=swap', array(), null );
	wp_enqueue_style( 'oj-site', get_stylesheet_directory_uri() . '/assets/site.css', array(), $v );
	wp_enqueue_style( 'oj-oliviajoga', get_stylesheet_directory_uri() . '/assets/oliviajoga.css', array( 'oj-site' ), $v );
	wp_enqueue_script( 'oj-site', get_stylesheet_directory_uri() . '/assets/site.js', array(), $v, array( 'strategy' => 'defer', 'in_footer' => true ) );
	wp_enqueue_script( 'oj-oliviajoga', get_stylesheet_directory_uri() . '/assets/oliviajoga.js', array( 'oj-site' ), $v, array( 'strategy' => 'defer', 'in_footer' => true ) );
}, 20 );

// No author archives and no users in the sitemap: they would show the admin's login name.
add_filter( 'wp_sitemaps_add_provider', fn( $provider, $name ) => 'users' === $name ? false : $provider, 10, 2 );

/**
 * One spelling for every address (Áron, 20 November: „a Search Console-ba … az aloldalakat nem sikerült a Google-nek
 * indexáltatni”). WordPress writes the accented slugs with small hex digits (/r%c3%b3lam), the pages' canonical and the
 * menu with capitals (/r%C3%B3lam – as the old site had them and as Google indexes them): Search Console took the
 * sitemap's spelling for addresses it did not know. The permalinks – the sitemap, the links, the privacy link – now use
 * the canonical's capitals.
 */
function oj_upper_escapes( $url ) {
	return preg_replace_callback( '/%[0-9a-f]{2}/i', fn( $m ) => strtoupper( $m[0] ), (string) $url );
}
foreach ( array( 'page_link', 'post_link', 'post_type_link', 'privacy_policy_url' ) as $oj_hook ) {
	add_filter( $oj_hook, 'oj_upper_escapes', 99 );
}
add_filter( 'wp_sitemaps_posts_entry', function ( $entry ) {
	$entry['loc'] = oj_upper_escapes( $entry['loc'] ?? '' );
	return $entry;
} );
add_action( 'template_redirect', function () {
	if ( is_author() ) {
		wp_safe_redirect( home_url( '/' ), 301 );
		exit;
	}
} );

// The page's own title and head (description, canonical, Open Graph, structured data) from the old site.
add_filter( 'pre_get_document_title', function ( $title ) {
	$path = oj_path();
	if ( '404' === $path ) {
		return oj_data()['404_title'] ?? $title;
	}
	$pages = oj_data()['pages'] ?? array();
	return isset( $pages[ $path ] ) ? $pages[ $path ]['title'] : $title;
}, 20 );
remove_action( 'wp_head', 'rel_canonical' );
add_action( 'wp_head', function () {
	$path = oj_path();
	if ( '404' === $path ) {
		return;
	}
	$p     = oj_page( $path );
	$canon = '' === $path ? home_url( '/' ) : untrailingslashit( home_url() ) . '/' . str_replace( '%2F', '/', rawurlencode( $path ) );
	// The two sites do not compete (3 December, Search Console): an article or the price list that Olívia keeps on the
	// online site in its fuller version points there; this site keeps her home page, About, the journal index, the events.
	if ( oj_after() && ! empty( oj_data()['canonical_to'][ $path ] ) ) {
		$canon = oj_fill( oj_data()['canonical_to'][ $path ] );
	}
	$title = wp_get_document_title();
	echo '<meta name="description" content="' . esc_attr( $p['desc'] ) . '">' . "\n";
	echo '<link rel="canonical" href="' . esc_url( $canon ) . '">' . "\n";
	echo '<meta name="theme-color" content="#002E2C">' . "\n";
	echo '<meta property="og:site_name" content="' . esc_attr( oj_data()['site_title'] ?? '' ) . '"><meta property="og:locale" content="hu_HU"><meta property="og:type" content="' . ( 'is-post' === $p['cls'] ? 'article' : 'website' ) . '">' . "\n";
	echo '<meta property="og:title" content="' . esc_attr( $title ) . '"><meta property="og:description" content="' . esc_attr( $p['desc'] ) . '"><meta property="og:url" content="' . esc_url( $canon ) . '">' . "\n";
	if ( ! empty( $p['image'] ) ) { // the page's first photo (sharing on Facebook, Messenger …)
		echo '<meta property="og:image" content="' . esc_url( oj_fill( $p['image'] ) ) . '"><meta name="twitter:card" content="summary_large_image">' . "\n";
	}
	if ( ! empty( $p['schema'] ) ) {
		echo '<script type="application/ld+json">' . oj_fill( $p['schema'] ) . '</script>' . "\n"; // phpcs:ignore -- built JSON
	}
}, 2 );

/** The header with the current page marked in the menu. */
function oj_header( $path ) {
	$html = preg_replace( '/ aria-current="page"/', '', oj_fill( oj_chrome( 'header' ) ) );
	$here = '' === $path ? home_url( '/' ) : untrailingslashit( home_url() ) . '/' . rawurlencode( $path );
	return str_replace( '<a href="' . esc_attr( $here ) . '">', '<a href="' . esc_attr( $here ) . '" aria-current="page">', $html );
}

/** The page's content: the HTML block as it is (no automatic paragraphs), addresses filled in. */
function oj_main() {
	if ( '404' === oj_path() ) {
		return oj_fill( oj_data()['404'] ?? '' );
	}
	$post = get_queried_object();
	$html = $post instanceof WP_Post ? $post->post_content : '';
	// from 26 November the new version of the page – unless someone has edited the page in WordPress since the setup
	$path  = oj_path();
	$after = oj_data()['after']['pages'][ $path ] ?? null;
	$md5   = (array) get_option( 'oj_setup_md5', array() );
	$key   = '' === $path ? 'fooldal' : $path;
	if ( oj_after() && $after && $post instanceof WP_Post && ( ! isset( $md5[ $key ] ) || md5( $post->post_content ) === $md5[ $key ] ) ) {
		$html = $after['content'];
	}
	$html = preg_replace( '/<!-- \/?wp:html -->\s*/', '', $html );
	return oj_fill( do_shortcode( $html ) );
}

// From 26 November „Bejelentkezés & jóga bérlet” is her account on the online site (Olivia): straight there. Permanent
// (301): Search Console reported the temporary one as a „Redirect error” for /kapcsolat (27 November).
add_action( 'template_redirect', function () {
	if ( ! oj_after() || is_404() ) {
		return;
	}
	$to = oj_data()['after']['redirect'][ oj_path() ] ?? '';
	if ( '' !== $to ) {
		wp_redirect( oj_fill( $to ), 301 ); // phpcs:ignore WordPress.Security.SafeRedirect -- her own online site
		exit;
	}
} );

// A page that only forwards to the online site is not in this site's sitemap: Google indexes it there.
add_filter( 'wp_sitemaps_posts_query_args', function ( $args, $post_type ) {
	if ( 'page' !== $post_type || ! oj_after() ) {
		return $args;
	}
	$ids = array();
	// … nor a page whose canonical address is on the online site (a sitemap entry that points elsewhere)
	foreach ( array_keys( array_merge( (array) ( oj_data()['after']['redirect'] ?? array() ), (array) ( oj_data()['canonical_to'] ?? array() ) ) ) as $path ) {
		$page = get_page_by_path( (string) $path );
		if ( $page ) {
			$ids[] = (int) $page->ID;
		}
	}
	if ( $ids ) {
		$args['post__not_in'] = array_merge( (array) ( $args['post__not_in'] ?? array() ), $ids );
	}
	return $args;
}, 10, 2 );

/**
 * The old accented addresses (Áron, 25 November: „minden aloldal url slug legyen ékezet nélkül, kötőjellel”): /rólam,
 * /r%C3%B3lam, /r%c3%b3lam, /rólam/ … → /rolam with a 301 (search engines move the page's history over); /főoldal → /.
 * Before WordPress's own guess for an unknown address (redirect_canonical, priority 10).
 */
function oj_moved_target( $uri ) {
	$req  = trim( rawurldecode( (string) wp_parse_url( (string) $uri, PHP_URL_PATH ) ), '/' );
	$base = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
	if ( '' !== $base && 0 === strpos( $req, $base . '/' ) ) {
		$req = substr( $req, strlen( $base ) + 1 );
	}
	$moved = (array) ( oj_data()['moved'] ?? array() );
	if ( '' === $req || ! array_key_exists( $req, $moved ) ) {
		return null;
	}
	$to  = '' === (string) $moved[ $req ] ? home_url( '/' ) : untrailingslashit( home_url() ) . '/' . $moved[ $req ];
	$qs  = (string) wp_parse_url( (string) $uri, PHP_URL_QUERY );
	return '' !== $qs ? $to . '?' . $qs : $to;
}
add_action( 'template_redirect', function () {
	$to = oj_moved_target( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	if ( null !== $to ) {
		wp_safe_redirect( $to, 301 );
		exit;
	}
}, 1 );

// The addresses have no trailing slash (/rolam): WordPress keeps them as they are.
add_filter( 'user_trailingslashit', function ( $url, $type ) {
	return 'page' === $type || 'single' === $type ? untrailingslashit( $url ) : $url;
}, 10, 2 );
