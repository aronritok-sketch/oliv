<?php
/**
 * Titles, meta descriptions, Open Graph and LocalBusiness structured data.
 * Steps aside when an SEO plugin (Yoast, Rank Math, SEOPress, AIOSEO) is active.
 */

defined( 'ABSPATH' ) || exit;

function oy_seo_plugin_active() {
	return defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'SEOPRESS_VERSION' ) || defined( 'AIOSEO_VERSION' );
}

function oy_meta_description() {
	if ( is_front_page() && oy_is_demo() ) {
		return __( 'Hathaflow is a booking system for yoga studios and teachers: timetable, online booking and payment, class passes, memberships, private sessions, online classes and gift cards. This is a demo studio.', 'olivia-yoga' );
	}
	if ( is_front_page() && oy_online_only() ) {
		return oy_desc_fit( __( 'Live online yoga classes with Olivia Kovacs: group flow yoga on Wednesdays, individual online yoga, prenatal fitness, stretching, relaxation and breathing from home. Beginners welcome.', 'olivia-yoga'  ) );
	}
	if ( is_front_page() ) {
		return __( 'Yoga, mobility and prenatal fitness in Fort Myers, FL: hatha flow and slow flow classes, private yoga at your home, lanai or on the beach, meditation and singing bowl massage with Olivia Kovacs.', 'olivia-yoga' );
	}
	if ( is_singular() ) {
		$id   = get_queried_object_id();
		$desc = oy_tr( $id, 'seo_desc' ) ?: ( oy_translating() ? get_the_excerpt( $id ) : ( get_post_meta( $id, 'oy_seo_desc', true ) ?: get_the_excerpt( $id ) ) );
		// the prices page, while its description is still the theme's: the same with today's prices (oy_seo_prices_desc)
		if ( oy_online_only() && is_page( oy_page_slug( 'schedule-pricing' ) ) && OY_SEO_PRICES_DESC === trim( (string) $desc ) ) {
			$desc = oy_seo_prices_desc() ?: $desc;
		}
		return oy_online_only() ? oy_desc_fit( wp_strip_all_tags( $desc ) ) : wp_strip_all_tags( $desc );
	}
	if ( oy_online_only() && is_home() && get_option( 'page_for_posts' ) ) { // „Írások”, the posts page
		$id = (int) get_option( 'page_for_posts' );
		return oy_desc_fit( wp_strip_all_tags( get_post_meta( $id, 'oy_seo_desc', true ) ?: get_the_excerpt( $id ) ) ?: get_bloginfo( 'description' ) );
	}
	if ( oy_online_only() && is_category() ) {
		$cat    = get_queried_object();
		$own    = trim( wp_strip_all_tags( (string) category_description( $cat ) ) );
		$titles = wp_list_pluck( get_posts( array( 'category' => $cat->term_id, 'numberposts' => 3, 'post_status' => 'publish' ) ), 'post_title' );
		return oy_desc_fit( $own ?: sprintf( '%s – Kovács Olívia írásai a jógáról: %s.', $cat->name, implode( ', ', $titles ) ) );
	}
	return get_bloginfo( 'description' );
}

/**
 * Áron, 17 December: „Az egyéni jógaóra árak találatnál a meta leírás katyvasz, a lényeg legyen benne a keresési szándékhoz és
 * a kulcsszóhoz igazítva” – someone searching „jógaóra árak”, „magán jógaóra árak” or „kismamatorna árak” wants the prices,
 * so the prices page says them, from the booking plugin's price list as it is today (a price she changes is in it at once).
 * Only while the page's description is the theme's own (OY_SEO_PRICES_DESC, content-hu-online.json seo_1217): one she
 * writes herself stays. '' when there are no prices to say, or they do not fit in 158 characters.
 */
const OY_SEO_PRICES_DESC = 'Online jógaóra árak és bejelentkezés: alkalmi jegy vagy 5 alkalmas bérlet a csoportos órára, magán jógaóra és egyéni kismamatorna. Fizetés online.';

function oy_seo_prices_desc() {
	if ( ! function_exists( 'oys_money' ) || ! function_exists( 'oy_llms_products' ) ) {
		return '';
	}
	$ft   = fn( $cents ) => str_replace( "\u{00A0}", ' ', oys_money( (int) $cents ) );
	$drop = 0;
	$pack = array();
	foreach ( oy_llms_products( '' ) as $p ) {
		$n = max( 1, (int) ( $p['credits'] ?? 1 ) );
		if ( 1 === $n ) {
			$drop = $drop ? min( $drop, (int) $p['price_cents'] ) : (int) $p['price_cents'];
		} elseif ( ! $pack || $n < $pack[0] ) {
			$pack = array( $n, (int) $p['price_cents'] );
		}
	}
	$one  = array();
	$each = 0;
	foreach ( array( 'egyeni-joga' => 'magán jógaóra', 'prenatal' => 'kismamatorna' ) as $svc => $name ) {
		foreach ( oy_llms_products( $svc ) as $p ) {
			if ( 'private_single' !== $p['kind'] ) {
				continue;
			}
			if ( (int) ( $p['people'] ?? 1 ) > 1 ) { // a pair: what it costs each of you, as the price list shows it
				$e    = (int) round( (int) $p['price_cents'] / 2 );
				$each = $each ? min( $each, $e ) : $e;
				continue;
			}
			$len = class_exists( 'OYS_Services' ) ? OYS_Services::product_minutes( $p ) : ( (int) ( $p['duration_min'] ?? 0 ) ?: 60 );
			if ( ! isset( $one[ $name ] ) || (int) $p['price_cents'] < $one[ $name ][0] ) {
				$one[ $name ] = array( (int) $p['price_cents'], $len );
			}
		}
	}
	if ( ! $drop && ! $pack ) {
		return '';
	}
	$group = $drop ? 'csoportos óra ' . $ft( $drop ) . ( $pack ? ', ' . $pack[0] . ' alkalmas bérlet ' . $ft( $pack[1] ) : '' ) : $pack[0] . ' alkalmas csoportos bérlet ' . $ft( $pack[1] );
	$text  = 'Online jógaóra árak: ' . $group . '.';
	if ( $one ) {
		$same  = 2 === count( $one ) && 1 === count( array_unique( array_map( 'serialize', $one ) ) );
		$parts = array();
		foreach ( $same ? array( implode( ' és ', array_keys( $one ) ) => current( $one ) ) : $one as $name => $p ) {
			$parts[] = $name . ' ' . $p[1] . ' percben ' . $ft( $p[0] );
		}
		$private = implode( ', ', $parts );
		$private = mb_strtoupper( mb_substr( $private, 0, 1 ) ) . mb_substr( $private, 1 );
		$with    = $text . ' ' . $private . ( $each ? ', párban fejenként ' . $ft( $each ) . '-tól' : '' ) . '.';
		$text    = mb_strlen( $with ) <= 158 ? $with : $text . ' ' . $private . '.';
	}
	return mb_strlen( $text ) <= 158 ? $text : '';
}

// A title returned here is printed as it is (WordPress escapes only its own): every one goes through esc_html (hlprv
// KB 2026-11-12: on a multi-teacher site an editor's class title must not become markup).
add_filter( 'pre_get_document_title', function ( $title ) {
	if ( oy_seo_plugin_active() || '' === (string) $title ) {
		return $title;
	}
	return esc_html( $title );
}, 99 );
add_filter( 'pre_get_document_title', function ( $title ) {
	if ( oy_seo_plugin_active() ) {
		return $title;
	}
	if ( is_front_page() && oy_is_demo() ) {
		return __( 'Hathaflow: yoga studio booking demo – timetable, passes, memberships and online classes', 'olivia-yoga' );
	}
	if ( is_front_page() ) {
		return oy_online_only()
			? __( 'Online Yoga, Live from Home: Flow Yoga, Prenatal & One-to-One Classes | Olivia Jóga', 'olivia-yoga' )
			: __( 'Yoga in Fort Myers, FL: Hatha Flow, Private Yoga & Prenatal Fitness | Olivia Kovacs', 'olivia-yoga' );
	}
	if ( is_singular() ) {
		$id     = get_queried_object_id();
		$custom = oy_tr( $id, 'seo_title' ) ?: ( oy_translating() ? '' : get_post_meta( $id, 'oy_seo_title', true ) );
		if ( $custom ) {
			return $custom;
		}
	}
	// the posts page („Írások”) is not singular: its own search title was never shown (the 28 December SEO round's open item)
	if ( oy_online_only() && is_home() && (int) get_option( 'page_for_posts' ) && ! is_paged() ) {
		$custom = (string) get_post_meta( (int) get_option( 'page_for_posts' ), 'oy_seo_title', true );
		if ( '' !== $custom ) {
			return $custom;
		}
	}
	return $title;
} );

add_action( 'wp_head', function () {
	if ( oy_seo_plugin_active() ) {
		return;
	}
	$desc = oy_meta_description();
	$url  = is_singular() ? get_permalink() : home_url( add_query_arg( array() ) );
	echo '<meta name="description" content="' . esc_attr( $desc ) . '">' . "\n";
	echo '<meta property="og:site_name" content="' . esc_attr( oy_site_name() ) . '"><meta property="og:locale" content="' . esc_attr( oy_languages()[ oy_lang() ]['locale'] ?? 'en_US' ) . '">';
	echo '<meta property="og:type" content="' . ( is_singular( 'post' ) ? 'article' : 'website' ) . '">';
	echo '<meta property="og:title" content="' . esc_attr( wp_get_document_title() ) . '"><meta property="og:description" content="' . esc_attr( $desc ) . '"><meta property="og:url" content="' . esc_url( $url ) . '">';
	if ( is_singular() && has_post_thumbnail() ) {
		echo '<meta property="og:image" content="' . esc_url( get_the_post_thumbnail_url( null, 'large' ) ) . '">';
	} elseif ( oy_online_only() ) {
		// the pages without a photo of their own (home, prices, contact …) share a 1200×630 picture of her, not nothing
		$og = get_template_directory_uri() . '/assets/img/og-online.jpg';
		echo '<meta property="og:image" content="' . esc_url( $og ) . '"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta name="twitter:image" content="' . esc_url( $og ) . '">';
	}
	// WordPress writes a canonical only on single pages; the posts page („Írások”) and the categories get theirs here (the
	// sitemap check of 16 November: 5 of its 44 addresses had none)
	if ( ! is_singular() && ! is_front_page() && ( is_home() || is_category() ) ) {
		$canon = is_home() ? get_permalink( (int) get_option( 'page_for_posts' ) ) : get_category_link( get_queried_object_id() );
		$paged = (int) get_query_var( 'paged' );
		if ( $canon ) {
			echo '<link rel="canonical" href="' . esc_url( $paged > 1 ? trailingslashit( $canon ) . 'page/' . $paged . '/' : $canon ) . '">' . "\n";
		}
	}
	echo '<meta name="twitter:card" content="summary_large_image">' . ( 'fort-myers' === oy_edition() ? '<meta name="geo.region" content="US-FL"><meta name="geo.placename" content="Fort Myers">' : '' ) . "\n";
	if ( oy_is_demo() ) { // A demo studio: no business or person data for search engines.
		echo '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'WebSite', 'url' => home_url( '/' ), 'name' => oy_site_name() ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ) . '</script>' . "\n";
		return;
	}

	$site     = home_url( '/' );
	$business = oy_online_only()
		? array(
			'@type'       => 'Organization',
			'@id'         => $site . '#business',
			'name'        => oy_site_name(),
			'url'         => $site,
			'email'       => OY_EMAIL,
			'sameAs'      => array( OY_INSTAGRAM, OY_FACEBOOK ),
			'description' => __( 'Live online yoga classes with Olivia Kovacs: group flow yoga, individual online yoga, prenatal fitness, stretching, relaxation and breathing.', 'olivia-yoga' ),
			'areaServed'  => array( '@type' => 'Country', 'name' => 'Hungary' ),
			'knowsLanguage' => 'hu',
			'founder'     => array( '@id' => $site . '#olivia' ),
			'makesOffer'  => array(
				'@type'       => 'Offer',
				'itemOffered' => array( '@type' => 'Service', 'name' => __( 'Live online yoga classes', 'olivia-yoga' ), 'serviceType' => 'Online yoga class', 'areaServed' => array( '@type' => 'Country', 'name' => 'Hungary' ), 'availableChannel' => array( '@type' => 'ServiceChannel', 'name' => __( 'Live online, in the browser', 'olivia-yoga' ), 'serviceUrl' => oy_page_link( 'schedule-pricing' ) ) ),
			),
		)
		: null;
	$graph    = array(
		array( '@type' => 'WebSite', '@id' => $site . '#website', 'url' => $site, 'name' => oy_site_name(), 'inLanguage' => oy_languages()[ oy_lang() ]['html'] ?? 'en-US' ),
		$business ?? array(
			'@type'       => array( 'LocalBusiness', 'HealthAndBeautyBusiness' ),
			'@id'         => $site . '#business',
			'name'        => 'Olivia Kovacs Yoga',
			'url'         => $site,
			'email'       => OY_EMAIL,
			'priceRange'  => '$$',
			'sameAs'      => array( OY_INSTAGRAM, OY_FACEBOOK ),
			'description' => 'Yoga, mobility, prenatal fitness, meditation and private singing bowl massage in Fort Myers, FL.',
			'address'     => array( '@type' => 'PostalAddress', 'addressLocality' => 'Fort Myers', 'addressRegion' => 'FL', 'addressCountry' => 'US' ),
			'areaServed'  => array_merge( array( array( '@type' => 'City', 'name' => 'Fort Myers, FL' ) ), array_map( fn( $a ) => array( '@type' => 'Place', 'name' => $a ), OY_AREAS ) ),
			'founder'     => array( '@id' => $site . '#olivia' ),
		),
		array(
			'@type'         => 'Person',
			'@id'           => $site . '#olivia',
			'name'          => oy_teacher_name(),
			'jobTitle'      => 'Yoga Teacher | Movement & Wellness Coach',
			'knowsAbout'    => oy_online_only() ? array( 'Yoga', 'Hatha Yoga', 'Prenatal Fitness', 'Meditation' ) : array( 'Yoga', 'Mobility', 'Prenatal Fitness', 'Meditation', 'Singing Bowl Massage' ),
			'sameAs'        => array( OY_INSTAGRAM, OY_FACEBOOK ),
			'hasCredential' => array( '@type' => 'EducationalOccupationalCredential', 'name' => 'Hatha yoga teacher certification (2023)', 'recognizedBy' => array( '@type' => 'Organization', 'name' => 'Yoga Alliance International' ) ),
		),
	);
	if ( oy_online_only() && function_exists( 'oy_llms_enabled' ) ) {
		$graph = oy_seo_online_graph( $graph, $site );
	}
	if ( is_page( oy_page_slug( 'faq' ) ) ) {
		$faqs    = get_posts( array( 'post_type' => 'oy_faq', 'numberposts' => 50, 'orderby' => 'menu_order', 'order' => 'ASC' ) );
		$graph[] = array( '@type' => 'FAQPage', 'mainEntity' => array_map( fn( $f ) => array( '@type' => 'Question', 'name' => get_the_title( $f ), 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => wp_strip_all_tags( oy_post_content( $f ) ) ) ), $faqs ) );
	}
	if ( oy_online_only() && is_front_page() ) { // the five questions the home page itself shows (Search Console, 3 December: no FAQ markup on the home page)
		$faqs = get_posts( array( 'post_type' => 'oy_faq', 'numberposts' => 50, 'orderby' => 'menu_order', 'order' => 'ASC', 'meta_key' => 'oy_home', 'meta_value' => '1' ) );
		if ( $faqs ) {
			$graph[] = array( '@type' => 'FAQPage', 'mainEntity' => array_map( fn( $f ) => array( '@type' => 'Question', 'name' => get_the_title( $f ), 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => wp_strip_all_tags( oy_post_content( $f ) ) ) ), $faqs ) );
		}
	}
	if ( oy_online_only() && is_singular( 'post' ) && (int) get_option( 'page_for_posts' ) ) {
		$graph[] = array(
			'@type'           => 'BreadcrumbList',
			'itemListElement' => array(
				array( '@type' => 'ListItem', 'position' => 1, 'name' => 'Főoldal', 'item' => $site ),
				array( '@type' => 'ListItem', 'position' => 2, 'name' => get_the_title( (int) get_option( 'page_for_posts' ) ), 'item' => get_permalink( (int) get_option( 'page_for_posts' ) ) ),
				array( '@type' => 'ListItem', 'position' => 3, 'name' => get_the_title(), 'item' => get_permalink() ),
			),
		);
	}
	if ( is_singular( 'post' ) ) {
		$graph[] = array( '@type' => 'BlogPosting', 'headline' => get_the_title(), 'datePublished' => get_the_date( 'c' ), 'author' => array( '@id' => $site . '#olivia' ), 'mainEntityOfPage' => get_permalink() );
	}
	echo '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@graph' => $graph ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ) . '</script>' . "\n";
}, 1 );

// No author archives and no users in the sitemap: they would show the admin's login name (and there is one author).
add_filter( 'wp_sitemaps_add_provider', fn( $provider, $name ) => 'users' === $name ? false : $provider, 10, 2 );
add_action( 'template_redirect', function () {
	if ( is_author() ) {
		wp_safe_redirect( home_url( '/' ), 301 );
		exit;
	}
}, 1 ); // before WordPress's own canonical redirect, which would first show the login name (?author=1 → /author/<login>/)

// The user list of the REST API is not public either (it listed the login names); logged-in editors keep it.
add_filter( 'rest_endpoints', function ( $endpoints ) {
	if ( ! is_user_logged_in() ) {
		unset( $endpoints['/wp/v2/users'], $endpoints['/wp/v2/users/(?P<id>[\d]+)'] );
	}
	return $endpoints;
} );

/**
 * The online site's icon as real files (search results, home screens, /favicon.ico): the Evergreen circle with the
 * Magenta Bloom dot. Without a site icon WordPress sent /favicon.ico to its own grey logo.
 */
add_filter( 'get_site_icon_url', function ( $url, $size ) {
	if ( get_option( 'site_icon' ) || ! oy_online_only() ) { // her own icon set in the Customizer wins; WordPress's logo (the fallback /favicon.ico gets) does not
		return $url;
	}
	// each size its own file (Áron, 25 November: „mindenhol legyen favicon a találatokban” – Google reads the 48 px
	// multiples best: 48, 96, 192)
	$file = $size <= 32 ? 'favicon-online-32.png' : ( $size <= 48 ? 'favicon-online-48.png' : ( $size <= 96 ? 'favicon-online-96.png' : ( 180 === (int) $size ? 'apple-touch-icon-online-clear.png' : ( $size <= 192 ? 'favicon-online-192.png' : 'favicon-online-512.png' ) ) ) );
	return get_template_directory_uri() . '/assets/img/' . $file;
}, 10, 2 );

/** The icon in the 48 px multiples search engines prefer, next to WordPress's own 32 / 192 px lines. */
add_filter( 'site_icon_meta_tags', function ( $tags ) {
	if ( get_option( 'site_icon' ) || ! oy_online_only() ) {
		return $tags;
	}
	foreach ( array( 96, 48 ) as $n ) {
		array_splice( $tags, 1, 0, sprintf( '<link rel="icon" type="image/png" href="%s" sizes="%2$dx%2$d" />', esc_url( get_site_icon_url( $n ) ), $n ) );
	}
	return $tags;
} );

/**
 * Pages that don't belong in search results: account, booking and checkout-return; on the online site also the booking
 * plugin's „Teachers” page (only Olívia teaches there). Áron, 15 November, before adding the sitemap to Search Console:
 * a page marked noindex must not be in the sitemap either (Search Console reports it as an error).
 */
function oy_noindex_page_ids() {
	$ids = array();
	foreach ( array( 'book', 'account' ) as $k ) {
		$ids[] = (int) get_option( 'oys_page_' . $k );
	}
	if ( oy_online_only() ) {
		$t     = get_page_by_path( 'teachers' );
		$ids[] = $t ? (int) $t->ID : 0;
		$k     = get_page_by_path( 'koszonjuk' ); // the thank-you page after a request
		$ids[] = $k ? (int) $k->ID : 0;
	}
	return array_values( array_filter( $ids ) );
}

add_filter( 'wp_robots', function ( $robots ) {
	if ( is_page() && in_array( (int) get_queried_object_id(), oy_noindex_page_ids(), true ) ) {
		$robots['noindex'] = true;
	}
	return $robots;
} );

add_filter( 'wp_sitemaps_posts_query_args', function ( $args, $post_type ) {
	if ( 'page' === $post_type && oy_noindex_page_ids() ) {
		$args['post__not_in'] = array_merge( (array) ( $args['post__not_in'] ?? array() ), oy_noindex_page_ids() );
	}
	return $args;
}, 10, 2 );

/**
 * Áron, 17 December: the names people search a class by („magán jógaóra”, „kismama jóga”, „csoportos online jóga” …) – in
 * the structured data, as other names of the service (by the class's name inside; its own title is left out).
 */
const OY_SEO_ALT_NAMES = array(
	'hatha-flow'         => array( 'Csoportos online jóga', 'Csoportos online jóga élőben', 'Csoportos flow jóga', 'Online flow jóga', 'Hatha flow jóga online' ),
	'egyeni-online-joga' => array( 'Magán jógaóra', 'Online magán jógaóra', 'Magán jóga', 'Egyéni jógaóra', 'Egyéni online jóga', 'Privát jógaóra' ),
	'kismamatorna'       => array( 'Kismamatorna', 'Online kismamatorna', 'Kismama jóga', 'Kismama torna', 'Egyéni kismamatorna', 'Terhestorna', 'Várandós torna' ),
	'stretching'         => array( 'Mobility edzés', 'Online mobility edzés', 'Stretching', 'Online stretching', 'Online mobilizáció', 'Egyéni stretching és mobilizáció', 'Nyújtás és mobilizáció' ),
	'relaxacio-legzes'   => array( 'Relaxációs óra', 'Online relaxáció', 'Légzőgyakorlatok', 'Relaxáció és légzőgyakorlatok', 'Privát relaxáció és légzés' ),
);

/**
 * The online site's structured data in Hungarian, with everything an assistant or a search engine needs to recommend her
 * (Áron, 15 November: „a fő kulcsszavakra Magyarországon … Oliviát ajánlják online”): Olívia with her real qualifications,
 * the classes as services with their HUF prices (all on the home page and the classes page, each on its own page with its
 * breadcrumb), and the next live group classes as online events. The prices and times come from the booking plugin.
 */
function oy_seo_online_graph( array $graph, $site ) {
	$about = get_page_by_path( oy_page_slug( 'about' ) );
	foreach ( $graph as &$node ) {
		if ( 'Person' === ( $node['@type'] ?? '' ) ) {
			$node['jobTitle']      = 'Jógaoktató, pre- és postnatális tréner';
			$node['description']   = 'Hatha jógaoktató (Yoga Alliance International, 2023), pre- és postnatális tréner (Fitmummy), tibeti hangtál- és hangmasszázs-terapeuta; 2015-től főállású edző, 2018-tól masszőr. Élő online jógaórákat és online kismamatornát tart magyarul.';
			$node['url']           = $about ? get_permalink( $about ) : $site;
			$node['knowsLanguage'] = 'hu';
			$node['knowsAbout']    = array( 'Online jóga', 'Hatha jóga', 'Flow jóga', 'Kismamatorna', 'Várandós torna', 'Gátizomtorna', 'Stretching', 'Mobilizáció', 'Légzőgyakorlatok', 'Relaxáció', 'Meditáció', 'Yoga', 'Prenatal fitness' );
			$node['hasCredential'] = array(
				array( '@type' => 'EducationalOccupationalCredential', 'name' => 'Hatha jógaoktató (2023)', 'credentialCategory' => 'certificate', 'recognizedBy' => array( '@type' => 'Organization', 'name' => 'Yoga Alliance International' ) ),
				array( '@type' => 'EducationalOccupationalCredential', 'name' => 'Pre- és postnatális tréner', 'credentialCategory' => 'certificate', 'recognizedBy' => array( '@type' => 'Organization', 'name' => 'Fitmummy' ) ),
				array( '@type' => 'EducationalOccupationalCredential', 'name' => 'Tibeti hangtál- és hangmasszázs-terapeuta', 'credentialCategory' => 'certificate' ),
			);
			$node['worksFor']      = array( '@id' => $site . '#business' );
			$node['sameAs']        = array_values( array_unique( array_merge( (array) ( $node['sameAs'] ?? array() ), array( OY_HU_SITE, OY_HU_SITE . 'rolam' ) ) ) ); // a két oldal egy ember (Áron, 11.18: „az AI-ok ajánlják Oliviát”)
		}
		if ( 'Organization' === ( $node['@type'] ?? '' ) ) {
			$node['description']       = 'Élő, magyar nyelvű online jógaórák Kovács Olíviával: csoportos online flow jóga szerdánként 18:30–20:00, egyéni online jóga, online kismamatorna, online stretching és mobilizáció, relaxáció és légzőgyakorlatok otthonról, a böngészőben.';
			$node['logo']              = get_template_directory_uri() . '/assets/img/logo-online.svg';
			$node['knowsAbout']        = array( 'Online jóga', 'Csoportos online jóga', 'Online kismamatorna', 'Kismama jóga', 'Flow jóga', 'Egyéni jógaóra', 'Magán jógaóra', 'Stretching', 'Légzőgyakorlatok', 'Relaxáció' );
			$node['availableLanguage'] = 'hu';
			$node['sameAs']            = array_values( array_unique( array_merge( (array) ( $node['sameAs'] ?? array() ), array( OY_HU_SITE ) ) ) );
			$catalog                   = array();
			foreach ( oy_classes() as $c ) {
				$catalog[] = array( '@type' => 'Offer', 'itemOffered' => array( '@id' => get_permalink( $c ) . '#service' ) );
			}
			$node['hasOfferCatalog'] = array( '@type' => 'OfferCatalog', 'name' => 'Online órák', 'itemListElement' => $catalog );
			unset( $node['makesOffer'] );
		}
	}
	unset( $node );
	$single = is_singular( 'oy_class' ) ? get_queried_object() : null;
	$all    = is_front_page() || is_page( oy_page_slug( 'yoga-classes' ) );
	foreach ( oy_classes() as $c ) {
		if ( ! $all && ( ! $single || $single->ID !== $c->ID ) ) {
			continue;
		}
		$service = oy_llms_service_of( $c->post_name );
		$range   = null === $service ? array() : oy_llms_price_range( $service );
		$node    = array(
			'@type'             => 'Service',
			'@id'               => get_permalink( $c ) . '#service',
			'name'              => get_the_title( $c ),
			'description'       => oy_llms_excerpt( $c ),
			'url'               => get_permalink( $c ),
			'serviceType'       => get_the_title( $c ),
			'provider'          => array( '@id' => $site . '#business' ),
			'areaServed'        => array( '@type' => 'Country', 'name' => 'Magyarország' ),
			'availableLanguage' => 'hu',
			'availableChannel'  => array( '@type' => 'ServiceChannel', 'name' => 'Élőben, online, a böngészőben', 'serviceUrl' => oy_page_link( 'schedule-pricing' ) ),
			'image'             => has_post_thumbnail( $c ) ? get_the_post_thumbnail_url( $c, 'large' ) : null,
			'alternateName'     => array_values( array_diff( OY_SEO_ALT_NAMES[ $c->post_name ] ?? array(), array( get_the_title( $c ) ) ) ) ?: null,
		);
		if ( $range ) {
			$node['offers'] = array( '@type' => 'AggregateOffer', 'priceCurrency' => 'HUF', 'lowPrice' => $range[0], 'highPrice' => $range[1], 'offerCount' => count( oy_llms_products( $service ) ), 'url' => get_permalink( $c ) );
		}
		$graph[] = $node;
		if ( $single ) {
			$graph[] = array(
				'@type'           => 'BreadcrumbList',
				'itemListElement' => array(
					array( '@type' => 'ListItem', 'position' => 1, 'name' => 'Főoldal', 'item' => $site ),
					array( '@type' => 'ListItem', 'position' => 2, 'name' => 'Online órák', 'item' => oy_page_link( 'yoga-classes' ) ),
					array( '@type' => 'ListItem', 'position' => 3, 'name' => get_the_title( $c ), 'item' => get_permalink( $c ) ),
				),
			);
		}
	}
	// the next live group classes: on the home page, the group class page and the prices page
	if ( is_front_page() || is_page( oy_page_slug( 'schedule-pricing' ) ) || ( $single && 'hatha-flow' === $single->post_name ) ) {
		$flow = get_page_by_path( 'hatha-flow', OBJECT, 'oy_class' );
		foreach ( oy_llms_sessions( 4 ) as $s ) {
			$graph[] = array(
				'@type'               => 'Event',
				'name'                => $s['title'] . ' – élő online jógaóra Kovács Olíviával',
				'description'         => $flow ? oy_llms_excerpt( $flow ) : null,
				'startDate'           => $s['start'],
				'endDate'             => $s['end'],
				'eventStatus'         => 'https://schema.org/EventScheduled',
				'eventAttendanceMode' => 'https://schema.org/OnlineEventAttendanceMode',
				'location'            => array( '@type' => 'VirtualLocation', 'url' => $s['url'] ),
				'inLanguage'          => 'hu',
				'image'               => $flow && has_post_thumbnail( $flow ) ? get_the_post_thumbnail_url( $flow, 'large' ) : null,
				'organizer'           => array( '@id' => $site . '#business' ),
				'performer'           => array( '@id' => $site . '#olivia' ),
				'offers'              => array( '@type' => 'Offer', 'price' => $s['price'], 'priceCurrency' => 'HUF', 'availability' => 'https://schema.org/InStock', 'url' => $s['url'] ),
			);
		}
	}
	return array_values( array_map( fn( $n ) => array_filter( $n, fn( $v ) => null !== $v && '' !== $v ), $graph ) );
}

/**
 * /favicon.ico (asked for by browsers and search engines without reading the page): the online site's icon itself
 * (16, 32 and 48 px in one .ico, answered with 200 – not a redirect to an image of another type).
 */
add_action( 'do_faviconico', function () {
	if ( oy_online_only() && ! get_option( 'site_icon' ) ) {
		$file = get_template_directory() . '/assets/img/favicon-online.ico';
		if ( is_file( $file ) && ! headers_sent() ) {
			status_header( 200 );
			header( 'Content-Type: image/x-icon' );
			header( 'Content-Length: ' . filesize( $file ) );
			header( 'Cache-Control: public, max-age=604800' );
			readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			exit;
		}
		wp_safe_redirect( get_template_directory_uri() . '/assets/img/favicon-online-512.png', 301 );
		exit;
	}
} );

/** Browsers come back over HTTPS only (a year; no subdomains, no preload list). */
add_action( 'send_headers', function () {
	if ( is_ssl() && ! headers_sent() ) {
		header( 'Strict-Transport-Security: max-age=31536000' );
	}
} );

/**
 * Titles and descriptions the size search results show (Google cuts a title at about 60 characters and a description at
 * about 160): on the online site a long post title goes without the site name; a description is cut at the last whole
 * sentence that fits; the posts page and the categories get a description of their own instead of the site's tagline.
 */
add_filter( 'document_title_parts', function ( $parts ) {
	if ( oy_online_only() && is_singular( 'post' ) && mb_strlen( (string) ( $parts['title'] ?? '' ) . ' | ' . oy_brand( 'short' ) ) > 65 ) {
		unset( $parts['site'], $parts['tagline'] );
	}
	// Áron, 7 December: „2 kötőjel se kell az oldalcímbe” – the site's name has a dash of its own („Olívia Jóga – Online”),
	// so a title came out „Meditáció – Olívia Jóga – Online”: one separator, the short name („Meditáció | Olívia Jóga”)
	if ( oy_online_only() && isset( $parts['site'] ) ) {
		$parts['site'] = oy_brand( 'short' );
	}
	return $parts;
} );
add_filter( 'document_title_separator', fn( $sep ) => oy_online_only() ? '|' : $sep );

function oy_desc_fit( $text, $max = 160 ) {
	$text = trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) );
	if ( mb_strlen( $text ) <= $max ) {
		return $text;
	}
	$out = '';
	foreach ( preg_split( '/(?<=[.!?])\s+/u', $text ) as $sentence ) {
		if ( mb_strlen( trim( $out . ' ' . $sentence ) ) > $max ) {
			break;
		}
		$out = trim( $out . ' ' . $sentence );
	}
	if ( mb_strlen( $out ) >= 70 ) {
		return $out;
	}
	$cut = mb_substr( $text, 0, $max - 1 );
	return rtrim( mb_substr( $cut, 0, (int) mb_strrpos( $cut, ' ' ) ), ' ,;:–-' ) . '…';
}

/**
 * Áron, 17 December (the search review of the online site): the finished page, last – after the page editor, the designs
 * and the typography (output buffers run inside out: this one is started before them) – gets three fixes:
 * 1. a link to a class at an address it had before (its name inside, the theme's address, one she gave it earlier – the
 *    texts were written then: /online-orak/hatha-flow/, /online-orak/egyeni-online-joga/) goes straight to the address it has
 *    now (/online-orak/hatha-flow-joga-online/, /online-orak/magan-jogaora/), not through a redirect;
 * 2. the home page's title: she wrote the commas into it („jóga,” „kismamatorna,”), so the hidden ones the template puts
 *    after the words for screen readers go (Google read „Online jóga, , kismamatorna, , mobilizáció”);
 * 3. „Árak” over the price list says whose prices they are: „Magán jóga árai” on a class page (its title, as shown),
 *    „Online jógaóra árak” on the prices page – what people search („magán jógaóra árak”, „jógaóra árak”). A heading she
 *    wrote herself in the page editor stays as she wrote it.
 * Not while she is editing the page (the editor shows the page as written).
 */
function oy_seo_html( $html ) {
	if ( '' === (string) $html || false === stripos( $html, '<main' ) ) {
		return $html;
	}
	$map = oy_class_link_map();
	if ( $map ) {
		$html = strtr( $html, $map );
	}
	$html = str_replace( ',</mark><span class="sr-only">, </span>', ',</mark>', $html );
	$label = '';
	if ( is_page( oy_page_slug( 'schedule-pricing' ) ) ) {
		$label = 'Online jógaóra árak';
	} elseif ( is_singular( 'oy_class' ) && preg_match( '#<h1[^>]*>(.*?)</h1>#s', substr( $html, (int) stripos( $html, '<main' ) ), $h ) ) {
		$name  = trim( html_entity_decode( wp_strip_all_tags( $h[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$label = '' !== $name ? $name . ' árai' : '';
	}
	if ( '' !== $label ) {
		$html = (string) preg_replace( '#(<h2(?:\s[^>]*)?>)\s*Árak\s*(</h2>)#u', '${1}' . str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), esc_html( $label ) ) . '${2}', $html, 1 );
	}
	return $html;
}

/**
 * Earlier addresses of the classes → the one each has now, as href="…" prefixes (absolute and from the site's root). An
 * address that is another class's address now is left alone.
 */
function oy_class_link_map( $fresh = false ) {
	static $map = null;
	if ( null !== $map && ! $fresh ) {
		return $map;
	}
	$map = array();
	if ( ! oy_online_only() ) {
		return $map;
	}
	$paths = oy_class_paths();
	$old   = get_option( 'oy_class_paths_old', array() );
	$old   = is_array( $old ) ? $old : array();
	$now   = array();
	$todo  = array();
	foreach ( get_posts( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'numberposts' => -1 ) ) as $c ) {
		if ( get_post_meta( $c->ID, 'oy_link', true ) ) {
			continue;
		}
		$url  = (string) get_permalink( $c );
		$want = (string) ( $paths[ $c->post_name ] ?? $c->post_name );
		$cut  = strrpos( untrailingslashit( $url ), '/' );
		if ( false === $cut || '' === $want ) {
			continue;
		}
		$base   = substr( $url, 0, $cut + 1 );
		$now[]  = $want;
		$todo[] = array( $base, $want, array_merge( array( $c->post_name ), isset( OY_ONLINE_CLASS_PATHS[ $c->post_name ] ) ? array( OY_ONLINE_CLASS_PATHS[ $c->post_name ] ) : array(), (array) ( $old[ $c->post_name ] ?? array() ) ) );
	}
	foreach ( $todo as list( $base, $want, $aliases ) ) {
		$root = (string) wp_parse_url( $base, PHP_URL_PATH );
		foreach ( array_unique( array_filter( array_map( 'strval', $aliases ) ) ) as $a ) {
			if ( $a === $want || in_array( $a, $now, true ) ) {
				continue;
			}
			$map[ 'href="' . $base . $a . '/' ] = 'href="' . $base . $want . '/';
			if ( '' !== $root ) {
				$map[ 'href="' . $root . $a . '/' ] = 'href="' . $root . $want . '/';
			}
		}
	}
	return $map;
}

add_action( 'template_redirect', function () {
	if ( ! oy_online_only() || is_admin() || is_feed() || is_robots() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	if ( function_exists( 'oye_editing' ) && oye_editing() ) {
		return;
	}
	ob_start( 'oy_seo_html' ); // before the typography's buffer (900): output buffers run inside out, so this one runs after it
}, 899 );
