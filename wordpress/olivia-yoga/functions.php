<?php
/**
 * Olivia Yoga theme.
 */

defined( 'ABSPATH' ) || exit;

define( 'OY_VERSION', '3.12.129' );

require_once get_template_directory() . '/inc/edition.php';

// The edition's contact details (Olivia's, or the Hathaflow demo's); a child theme or wp-config.php may set them first.
defined( 'OY_EMAIL' ) || define( 'OY_EMAIL', oy_brand( 'email' ) );
defined( 'OY_INSTAGRAM' ) || define( 'OY_INSTAGRAM', oy_brand( 'instagram' ) );
defined( 'OY_FACEBOOK' ) || define( 'OY_FACEBOOK', oy_brand( 'facebook' ) );
defined( 'OY_HU_SITE' ) || define( 'OY_HU_SITE', 'https://oliviajoga.hu/' ); // Olivia's in-person site; the same person in the schema (11.18)
require_once get_template_directory() . '/inc/i18n.php';
require_once get_template_directory() . '/inc/helpers.php';
require_once get_template_directory() . '/inc/content-types.php';
require_once get_template_directory() . '/inc/shortcodes.php';
require_once get_template_directory() . '/inc/seo.php';
require_once get_template_directory() . '/inc/login.php';
require_once get_template_directory() . '/inc/llms.php';
require_once get_template_directory() . '/inc/consent.php';

// Olívia, 16 November: „itt kicsiben nagyon szétesett a kép minősége” – WordPress's „sizes: auto” makes the browser take
// the picture as wide as its box, but a card crops a wide photo to 4:3 and needs a bigger one; our own sizes say so.
add_filter( 'wp_img_tag_add_auto_sizes', '__return_false' );
// Szerkesztés a weboldalon (Olivia, 11.13): only on her Hungarian sites, not the US one or the Hathaflow demo
add_filter( 'oye_enabled', fn( $on ) => $on && ( oy_online_only() || 'hu' === oy_default_lang() ) && ! oy_is_demo() );
require_once get_template_directory() . '/inc/page-editor.php';
require_once get_template_directory() . '/inc/typography.php';
// The booking plugin's „By paying you accept the terms” links to the ÁSZF when the site has one (online edition, 11.13)
add_filter( 'oys_terms_url', function ( $url ) {
	$p = get_page_by_path( 'aszf' );
	return $p && 'publish' === $p->post_status ? get_permalink( $p ) : $url;
} );
// Olivia's notes of 13 November on the online price list: no „Most popular” label, the gift card as its own
// highlighted line, the drop-in card with only that line, the group class's length in its title
add_filter( 'oys_featured_badge', fn( $html ) => oy_online_only() ? '' : $html );
// Olívia, 14 November: „Legyenek egységesek a bérletes boxok, tehát pl az ár fölött a szolgáltatás” – the group class's
// cards are named after the class, like the one-to-one ones; the number of sessions and the minutes are under the price
add_filter( 'oys_price_card_title', function ( $title, $p ) {
	if ( ! oy_online_only() || ! in_array( $p['kind'] ?? '', array( 'online_pack', 'pack', 'drop_in', 'online_drop', 'intro' ), true ) ) {
		return $title;
	}
	$class = get_page_by_path( 'hatha-flow', OBJECT, 'oy_class' );
	return $class ? get_the_title( $class ) : $title;
}, 10, 2 );
// Olívia, 14 November: „elég alul jelezni, hogy online, a címben ne legyen” – on a timetable card the „Online” tag says it
add_filter( 'oys_card_title', fn( $title, $s ) => oy_online_only() && function_exists( 'oys_is_online' ) && oys_is_online( $s ) ? trim( (string) preg_replace( '/\s*\bonline\b\s*/iu', ' ', (string) $title ) ) : $title, 10, 2 );
add_filter( 'oys_price_gift_line', fn( $on ) => $on || oy_online_only() );
add_filter( 'oys_dropin_features', fn( $f ) => oy_online_only() ? array() : $f );
add_filter( 'oys_pricing_groups', function ( $g ) {
	if ( oy_online_only() ) {
		// Olívia, 15 November: „a gyere alkalmi jeggyel mondatot kiszedhetjük”
		$g['classes'] = array( __( 'Group live online flow yoga classes', 'olivia-yoga' ), __( '90 minutes, every Wednesday from 18:30 to 20:00.', 'olivia-yoga' ) );
	}
	return $g;
} );
// „Jógáról”: the eight limbs of yoga stand together at the top of the first page, so the list below leaves them out
// Olívia, 14 November (online): „összes írásnál … a 8 ág legyen a végén és ne lapozós legyen, hanem a jelenlegi összes cikk
// jelenjen meg egy oldalon” – there every article is on one page, the eight limbs last (home.php puts them in order)
add_action( 'pre_get_posts', function ( $q ) {
	if ( ! is_admin() && $q->is_main_query() && $q->is_home() ) {
		if ( oy_online_only() ) {
			$q->set( 'posts_per_page', -1 );
			$q->set( 'nopaging', true );
			return;
		}
		$term = get_term_by( 'slug', OY_LIMBS_CATEGORY, 'category' );
		if ( $term ) {
			$q->set( 'category__not_in', array( (int) $term->term_id ) );
		}
	}
} );
if ( is_admin() ) {
	require_once get_template_directory() . '/inc/demo-import.php';
	require_once get_template_directory() . '/inc/translations-admin.php';
	require_once get_template_directory() . '/inc/image-position.php';
}

add_action( 'after_setup_theme', function () {
	load_theme_textdomain( 'olivia-yoga', get_template_directory() . '/languages' );
	add_theme_support( 'title-tag' );
	add_theme_support( 'post-thumbnails' );
	add_theme_support( 'html5', array( 'search-form', 'gallery', 'caption', 'style', 'script' ) );
	add_theme_support( 'responsive-embeds' );
	register_nav_menus( array( 'primary' => __( 'Main menu', 'olivia-yoga' ) ) );
	add_image_size( 'oy-card', 900, 560, true );
} );

/**
 * The fonts: Anton for the titles, and Olívia, 15 November: „az egész oldalon, mindenhol ahol quicksand betűtípus van,
 * Cabint szeretnék helyette!” – Cabin on the online site, Quicksand elsewhere.
 */
function oy_font_families() {
	return oy_online_only() ? array( 'Anton', 'Cabin' ) : array( 'Anton', 'Quicksand' );
}

/**
 * The fonts' @font-face rules from the theme's own folder (SEO round, 28 December 2026): the page no longer waits for
 * Google Fonts' two servers – two extra connections before the first text on a phone – and the visitors' addresses no
 * longer go to Google. The files and their unicode ranges: assets/fonts/fonts.json (wordpress/dev/build-fonts.py).
 */
function oy_font_faces( $families = null ) {
	static $all = null;
	if ( null === $all ) {
		$file = get_template_directory() . '/assets/fonts/fonts.json';
		$all  = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array();
		$all  = is_array( $all ) ? $all : array();
	}
	$base = get_template_directory_uri() . '/assets/fonts/';
	$css  = '';
	foreach ( (array) ( null === $families ? oy_font_families() : $families ) as $fam ) {
		foreach ( (array) ( $all[ $fam ] ?? array() ) as $f ) {
			$css .= '@font-face{font-family:\'' . preg_replace( '/[^A-Za-z ]/', '', (string) $fam ) . '\';font-style:' . preg_replace( '/[^a-z]/', '', (string) $f['style'] )
				. ';font-weight:' . preg_replace( '/[^0-9 ]/', '', (string) $f['weight'] ) . ';font-display:swap;src:url(' . esc_url( $base . $f['file'] ) . ") format('woff2');unicode-range:"
				. preg_replace( '/[^0-9A-Fa-fU+, -]/', '', (string) $f['range'] ) . '}';
		}
	}
	return $css;
}

// Early in the head, before the stylesheets: the two fonts of the first screen preloaded (their basic Latin files; ő and ű
// come from the latin-ext file when a text needs them), and the rules themselves inline – no extra request.
add_action( 'wp_head', function () {
	$base = get_template_directory_uri() . '/assets/fonts/';
	foreach ( oy_font_families() as $fam ) {
		echo '<link rel="preload" href="' . esc_url( $base . strtolower( $fam ) . '-normal-latin.woff2' ) . '" as="font" type="font/woff2" crossorigin>' . "\n";
	}
	echo '<style id="oy-fonts">' . oy_font_faces() . "</style>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from the theme's own fonts.json, every part filtered
}, 1 );

add_action( 'wp_enqueue_scripts', function () {
	wp_enqueue_style( 'oy-site', oy_look_css( 'site' ), array(), OY_VERSION );
	wp_enqueue_style( 'oy-wp', oy_look_css( 'wp' ), array( 'oy-site' ), OY_VERSION );
	if ( oy_online_only() ) { // the look of oliviajoga.hu (Olivia, 11.12)
		wp_enqueue_style( 'oy-online', oy_look_css( 'online' ), array( 'oy-wp' ), OY_VERSION );
	}
	wp_enqueue_script( 'oy-site', get_template_directory_uri() . '/assets/site.js', array(), OY_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );
} );

add_filter( 'excerpt_length', fn() => 28 );
add_filter( 'excerpt_more', fn() => '…' );

/** Main menu entries when none is assigned in Appearance → Menus. */
function oy_menu_items() {
	if ( oy_online_only() ) {
		return array(
			'schedule-pricing' => oy_schedule_label(),
			'about'            => __( 'About', 'olivia-yoga' ),
			'faq'              => __( 'FAQ', 'olivia-yoga' ),
			'journal'          => __( 'About yoga', 'olivia-yoga' ),
			'contact'          => __( 'Contact', 'olivia-yoga' ),
		);
	}
	return array(
		'private-yoga'     => __( 'Private yoga', 'olivia-yoga' ),
		'schedule-pricing' => __( 'Schedule & pricing', 'olivia-yoga' ),
		'corporate-yoga'   => __( 'Teams & athletes', 'olivia-yoga' ),
		'events'           => __( 'Events', 'olivia-yoga' ),
		'about'            => __( 'About', 'olivia-yoga' ),
		'journal'          => __( 'Journal', 'olivia-yoga' ),
		'contact'          => __( 'Contact', 'olivia-yoga' ),
	);
}

function oy_fallback_menu() {
	$sub = '<li><a href="' . esc_url( oy_page_link( 'yoga-classes' ) ) . '">' . esc_html__( 'All classes', 'olivia-yoga' ) . '</a></li>';
	foreach ( oy_classes() as $c ) {
		if ( ! get_post_meta( $c->ID, 'oy_link', true ) ) {
			$sub .= '<li><a href="' . esc_url( get_permalink( $c ) ) . '">' . esc_html( get_the_title( $c ) ) . '</a></li>';
		}
	}
	$out = '<ul class="menu"><li class="menu-item-has-children"><a href="' . esc_url( oy_page_link( 'yoga-classes' ) ) . '">' . esc_html__( 'Classes', 'olivia-yoga' ) . '</a><ul class="sub-menu">' . $sub . '</ul></li>';
	foreach ( oy_menu_items() as $slug => $label ) {
		$out .= '<li><a href="' . esc_url( oy_page_link( $slug ) ) . '">' . esc_html( $label ) . '</a></li>';
	}
	return $out . '</ul>';
}

function oy_menu( $drawer = false ) {
	$menu = has_nav_menu( 'primary' ) ? wp_nav_menu( array( 'theme_location' => 'primary', 'container' => false, 'echo' => false, 'depth' => 2 ) ) : oy_fallback_menu();
	// the phone menu starts with the home page (Olívia, 19 November: „Mobilon nem tudok a menüből a főoldalra menni”)
	if ( $drawer ) {
		$home = '<li class="menu-item menu-item--home' . ( is_front_page() ? ' current-menu-item' : '' ) . '"><a href="' . esc_url( home_url( '/' ) ) . '"' . ( is_front_page() ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'Home', 'olivia-yoga' ) . '</a></li>';
		$menu = (string) preg_replace( '#(<ul\b[^>]*>)#', '$1' . $home, (string) $menu, 1 );
	}
	return $menu;
}

// Sub-menu toggle button for keyboard and touch users.
add_filter( 'walker_nav_menu_start_el', function ( $html, $item, $depth, $args ) {
	if ( 0 === $depth && in_array( 'menu-item-has-children', (array) $item->classes, true ) && ( $args->theme_location ?? '' ) === 'primary' ) {
		$html .= '<button class="sub-toggle" type="button" aria-expanded="false" aria-label="' . esc_attr( sprintf( __( 'Show %s', 'olivia-yoga' ), $item->title ) ) . '">' . oy_icon( 'chev' ) . '</button>';
	}
	return $html;
}, 10, 4 );

// WordPress marks the journal page as the parent of every single item, class pages included; only posts belong to it.
add_filter( 'nav_menu_css_class', function ( $classes, $item ) {
	if ( is_singular() && ! is_singular( 'post' ) && (int) $item->object_id === (int) get_option( 'page_for_posts' ) ) {
		$classes = array_values( array_diff( (array) $classes, array( 'current_page_parent' ) ) );
	}
	return $classes;
}, 10, 2 );

add_filter( 'nav_menu_link_attributes', function ( $atts, $item ) {
	if ( $item->current ) {
		$atts['aria-current'] = 'page';
	}
	return $atts;
}, 10, 2 );

/** Is this one of the booking plugin's pages (book, account, gift cards)? */
function oy_is_studio_page() {
	if ( ! is_page() || ! function_exists( 'oys_page_url' ) ) {
		return false;
	}
	$id = get_queried_object_id();
	foreach ( array( 'book', 'account', 'gifts' ) as $k ) {
		if ( (int) get_option( 'oys_page_' . $k ) === $id ) {
			return $k;
		}
	}
	return false;
}

/** Olivia's training, as a list (About page side column). */
function oy_training_list() {
	$c     = oy_icon( 'check' );
	$items = array(
		__( 'Hatha yoga teacher, Yoga Alliance International certified (2023)', 'olivia-yoga' ),
		__( 'Samadhi Yoga Studio, Budapest, with Ádám Diószegi', 'olivia-yoga' ),
		__( 'Tibetan singing bowl and sound massage practitioner', 'olivia-yoga' ),
		__( 'Prenatal & postnatal fitness training', 'olivia-yoga' ),
		__( 'Personal trainer and massage therapist background', 'olivia-yoga' ),
		__( 'Self-myofascial release (SMR) course', 'olivia-yoga' ),
	);
	return '<ul class="aside-list">' . implode( '', array_map( fn( $t ) => '<li>' . $c . '<span>' . esc_html( $t ) . '</span></li>', $items ) ) . '</ul>';
}

/** Per-page side column. */
function oy_page_aside( $slug ) {
	$card = function ( $title, $text, $href, $label, $photo = '', $dark = true ) {
		return '<div class="aside-card' . ( $dark ? ' aside-card--forest' : '' ) . '">' . ( $photo ? '<div class="frame">' . oy_photo( $photo, '340px' ) . '</div>' : '' ) . '<h2>' . esc_html( $title ) . '</h2><p>' . esc_html( $text ) . '</p>' . oy_btn( $href, $label, $dark ? 'orchid' : 'primary' ) . '</div>';
	};
	switch ( $slug ) {
		case 'about':
			if ( oy_is_demo() ) {
				return $card( __( 'Come to a class', 'olivia-yoga' ), __( 'Beginners are always welcome. Book a drop-in or a class pass online.', 'olivia-yoga' ), oy_book_url(), __( 'Book a class', 'olivia-yoga' ), 'olivia-riverside-profile' );
			}
			if ( oy_online_only() ) {
				// Olívia, 14 November: „ez a rész teljesen jöjjön ki, legyen helyette más” – the trainings are in the text
				// already; beside it now: the next live class and her five services with their lengths
				$next = '';
				if ( class_exists( 'OYS_Schedule' ) && function_exists( 'oys_now' ) ) {
					$soon = OYS_Schedule::query( array( 'kind' => array( 'group' ), 'from' => oys_now(), 'to' => oys_utc_plus( 120 * DAY_IN_SECONDS ), 'status' => 'scheduled' ) );
					if ( $soon ) {
						$next = '<p class="aside-next">' . oy_icon( 'calendar' ) . '<span>' . esc_html__( 'Next live group class:', 'olivia-yoga' ) . ' <b>' . esc_html( wp_date( 'F j., l, H:i', oys_ts( $soon[0]->starts_at ) ) ) . '</b></span></p>';
					}
				}
				$items = '';
				foreach ( oy_classes() as $c ) {
					$len    = oy_class_meta( $c->ID, 'oy_duration' );
					// 19 December: „Ezt javítsd meg. Lehetnek itt pöttyök/körök is nyíl helyett” – a coloured dot on the title's
					// line instead of the arrow (on a phone the arrow sat above the title), the whole row one link
					$items .= '<li><a class="aside-class" href="' . esc_url( oy_class_url( $c->post_name ) ) . '"><span class="aside-class__dot" aria-hidden="true"></span><span class="aside-class__text"><span class="aside-class__name">' . esc_html( get_the_title( $c ) ) . '</span>' . ( $len ? ' <small>' . esc_html( $len ) . '</small>' : '' ) . '</span></a></li>';
				}
				return '<div class="aside-card aside-card--forest aside-card--practice"><h2>' . esc_html__( 'Practise with me, live', 'olivia-yoga' ) . '</h2>' . $next
					. ( $items ? '<ul class="aside-list aside-list--light">' . $items . '</ul>' : '' ) . oy_btn( oy_page_link( 'schedule-pricing' ), oy_schedule_label(), 'orchid' ) . '</div>';
			}
			return '<div class="aside-card"><div class="frame">' . oy_photo( 'olivia-riverside-profile', '340px' ) . '</div><h2>' . esc_html__( 'Training', 'olivia-yoga' ) . '</h2>' . oy_training_list() . oy_btn( oy_book_url(), __( 'Practice with me', 'olivia-yoga' ), 'orchid' ) . '</div>';
		case 'private-yoga':
			$price = class_exists( 'OYS_Products' ) ? OYS_Products::private_price_for( 60 ) : 9500;
			$price = function_exists( 'oys_money' ) ? oys_money( $price ) : '$' . number_format( $price / 100 );
			if ( oy_online_only() ) {
				return '<div class="aside-card aside-card--forest aside-card--compact"><p class="aside-card__kicker">' . esc_html__( 'Private online sessions', 'olivia-yoga' ) . '</p><h2>' . esc_html( sprintf( __( 'From %s', 'olivia-yoga' ), $price ) ) . '</h2>'
					. '<p>' . esc_html__( '60, 75 or 90 minutes, live on video, planned around your body and your goals. Prenatal fitness too.', 'olivia-yoga' ) . '</p>'
					. '<ul class="aside-list aside-list--light"><li>' . oy_icon( 'globe' ) . esc_html__( 'In Hungarian', 'olivia-yoga' ) . '</li><li>' . oy_icon( 'clock' ) . esc_html__( 'Reply within a day', 'olivia-yoga' ) . '</li></ul>'
					. oy_btn( oy_private_url(), __( 'Request a private session', 'olivia-yoga' ), 'orchid' ) . '</div>';
			}
			if ( oy_is_demo() ) {
				return '<div class="aside-card aside-card--forest aside-card--compact"><p class="aside-card__kicker">' . esc_html__( 'Private sessions', 'olivia-yoga' ) . '</p><h2>' . esc_html( sprintf( __( 'From %s', 'olivia-yoga' ), $price ) ) . '</h2>'
					. '<p>' . esc_html__( '60, 75 or 90 minutes in the studio or online, planned around your body and your goals.', 'olivia-yoga' ) . '</p>'
					. '<ul class="aside-list aside-list--light"><li>' . oy_icon( 'home' ) . esc_html__( 'In the studio or online', 'olivia-yoga' ) . '</li><li>' . oy_icon( 'clock' ) . esc_html__( 'Reply within a day', 'olivia-yoga' ) . '</li></ul>'
					. oy_btn( oy_private_url(), __( 'Request a private session', 'olivia-yoga' ), 'orchid' ) . '</div>';
			}
			return '<div class="aside-card aside-card--forest aside-card--compact"><p class="aside-card__kicker">' . esc_html__( 'Private sessions', 'olivia-yoga' ) . '</p><h2>' . esc_html( sprintf( __( 'From %s', 'olivia-yoga' ), $price ) ) . '</h2>'
				. '<p>' . esc_html__( '60, 75 or 90 minutes at your home, lanai, clubhouse, on the beach or online. Prenatal fitness and singing bowl massage too.', 'olivia-yoga' ) . '</p>'
				. '<ul class="aside-list aside-list--light"><li>' . oy_icon( 'globe' ) . esc_html__( 'In English or Hungarian', 'olivia-yoga' ) . '</li><li>' . oy_icon( 'clock' ) . esc_html__( 'Reply within a day', 'olivia-yoga' ) . '</li></ul>'
				. oy_btn( oy_private_url(), __( 'Request a private session', 'olivia-yoga' ), 'orchid' ) . '</div>'
				. '<div class="aside-card aside-card--compact"><h2 class="aside-card__small">' . esc_html__( 'Areas I travel to', 'olivia-yoga' ) . '</h2>' . oy_areas_list() . '</div>';
		case 'corporate-yoga':
			return $card( __( 'Plan a session for your team', 'olivia-yoga' ), __( 'Tell me your team size, location and goals. I will send a proposal with pricing.', 'olivia-yoga' ), oy_contact_url( 'corporate' ), __( 'Request a proposal', 'olivia-yoga' ), 'team-handpan-session' );
		case 'events':
			return $card( __( 'Hear about the next one', 'olivia-yoga' ), __( 'Sound yoga, live-music flows and outdoor sessions are announced here and on Instagram first.', 'olivia-yoga' ), OY_INSTAGRAM, __( 'Follow on Instagram', 'olivia-yoga' ), 'pavilion-silhouettes' );
		case 'faq':
			return $card( __( 'Still wondering?', 'olivia-yoga' ), __( 'Send your question. I am happy to help you choose the right class.', 'olivia-yoga' ), oy_contact_url(), __( 'Ask a question', 'olivia-yoga' ), 'olivia-sunset-smile' );
		case 'contact':
			// Olívia, 1 January 2027: „Ahol én vagyok a képen egyedül amúgy is, csak oda tegyél rólam egyedüli képet
			// helyettesítésnek is” – on the online site the sunlit portrait was also on the gift card page and in the
			// prenatal article; here her evening photo
			return '<div class="aside-card aside-card--forest"><div class="frame">' . oy_photo( oy_online_only() ? 'kovacs-olivia-online-jogaoktato-mosolyog-esti-fenyben' : 'olivia-sunlit-portrait', '340px' ) . '</div><h2>' . esc_html__( 'Say hello', 'olivia-yoga' ) . '</h2><ul class="aside-list">'
				. '<li>' . oy_icon( 'mail' ) . '<a href="mailto:' . esc_attr( OY_EMAIL ) . '">' . esc_html( OY_EMAIL ) . '</a></li>'
				. ( OY_INSTAGRAM ? '<li>' . oy_icon( 'instagram' ) . '<a href="' . esc_url( OY_INSTAGRAM ) . '" target="_blank" rel="noopener">oliivia_yoga</a></li>' : '' ) // Olívia, 17 November: „ide nem kell @"
				. ( OY_FACEBOOK ? '<li>' . oy_icon( 'facebook' ) . '<a href="' . esc_url( OY_FACEBOOK ) . '" target="_blank" rel="noopener">Facebook</a></li>' : '' )
				. ( function_exists( 'oys_fb_group_url' ) && oys_fb_group_url() ? '<li>' . oy_icon( 'group', 'icon' ) . '<a href="' . esc_url( oys_fb_group_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Our Facebook group', 'olivia-yoga' ) . '</a></li>' : '' )
				. ( oy_online_only()
					? '</ul>' // Olívia, 14 November: „az online, élőben pont nem kell”
					: '<li>' . oy_icon( 'pin' ) . '<span>' . esc_html( oy_brand( 'place' ) ) . '</span></li><li>' . oy_icon( 'globe' ) . '<span>' . esc_html( oy_is_demo() ? __( 'English', 'olivia-yoga' ) : __( 'English, Hungarian', 'olivia-yoga' ) ) . '</span></li></ul>' )
				. '<p>' . esc_html__( 'Ready to book? Group classes and passes can be booked and paid online.', 'olivia-yoga' ) . '</p>' . oy_btn( oy_book_url(), __( 'Book a class', 'olivia-yoga' ), 'orchid' ) . '</div>';
	}
	return '';
}

/**
 * The site's look (kérés a chatből, 2026-12-23: „Lehessen választani 1-2 féle arculatot a hathaflown belül az adminban is
 * nekik! … Jógastúdióknál és oktatóknál inkább a bézs és minimalista földszínek jönnek be.”). The studio picks it in
 * Studio → Settings → Look; '' is the site's own vivid palette, 'sand' (beige, espresso, terracotta) and 'earth' (olive,
 * clay, ochre). Every stylesheet has a recoloured copy per look in assets/looks/ (dev/build-looks.py), so the layout is
 * the same to the pixel. A platform can choose it per site (filter oy_look).
 */
function oy_look() {
	if ( function_exists( 'oys_look' ) ) {
		return oys_look();
	}
	if ( ! oy_is_hathaflow_hu() ) {
		return '';
	}
	$look = (string) apply_filters( 'oy_look', '' );
	return in_array( $look, array( 'sand', 'earth' ), true ) ? $look : '';
}

/**
 * Only the Hungarian HathaFlow can choose a look (kérés a chatből, 2026-12-23: „ne olivia oldalán módosíts színeket hanem
 * majd a kész hathaflow oldalon ami magyaroknak szól. Legyen a már meglévő teszt verzió és a magyar külön”): Olivia's
 * sites and the English HathaFlow test site keep their own colours.
 */
function oy_is_hathaflow_hu() {
	return 'hathaflow-hu' === oy_edition();
}
add_filter( 'oys_looks_on', fn( $on ) => $on || oy_is_hathaflow_hu() );
add_filter( 'oys_feedback_on', fn( $on ) => $on || oy_is_hathaflow_hu() ); // the testers' Help button

/** A stylesheet of the theme in the site's look: assets/<name>.css, or its recoloured copy in assets/looks/. */
function oy_look_css( $name ) {
	$look = oy_look();
	if ( '' !== $look ) {
		return get_template_directory_uri() . '/assets/looks/' . $name . '-' . $look . '.css';
	}
	// the minified copy when there is one (wordpress/dev/build-min.py; the tests keep it in step with the source), the
	// readable file with SCRIPT_DEBUG
	$min = ! ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) && is_readable( get_template_directory() . '/assets/' . $name . '.min.css' );
	return get_template_directory_uri() . '/assets/' . $name . ( $min ? '.min' : '' ) . '.css';
}

/** The browser bar's colour: the darkest colour of the look. */
function oy_theme_color() {
	$dark = array( 'sand' => '#3B3129', 'earth' => '#3A4430' );
	return $dark[ oy_look() ] ?? ( oy_online_only() ? '#002E2C' : '#2B5036' );
}

// The look sits on <html>, so the page's own background (and the overscroll area) takes it too.
add_filter( 'language_attributes', function ( $output ) {
	$look = is_admin() ? '' : oy_look();
	return '' === $look ? $output : $output . ' data-look="' . esc_attr( $look ) . '"';
} );

// Journal posts illustrated with Olivia's own graphics show the whole image, not a crop.
add_filter( 'body_class', function ( $classes ) {
	if ( is_singular( 'post' ) && get_post_meta( get_queried_object_id(), 'oy_art', true ) ) {
		$classes[] = 'has-art-photo';
	}
	return $classes;
} );
