<?php
/**
 * Integration tests for the booking logic, run against a real WordPress + database.
 *   WP_DIR=/path/to/wordpress php wordpress/dev/tests/run.php
 * Each test runs inside a database transaction that is rolled back, so the site is left as it was.
 * Stripe calls are answered in-process (pre_http_request), so no network or mock server is needed.
 */

$wp_dir = getenv( 'WP_DIR' ) ?: '';
if ( ! $wp_dir || ! file_exists( $wp_dir . '/wp-load.php' ) ) {
	fwrite( STDERR, "Set WP_DIR to a WordPress install with the plugin active.\n" );
	exit( 2 );
}
$_SERVER['REMOTE_ADDR'] = '10.9.8.7';
$_SERVER['HTTP_HOST']   = '127.0.0.1:8080';
// A sablonokat (header.php → wp_head → wp_resource_hints) CLI-ből is rendereljük: a mag a SERVER_NAME-et olvassa,
// enélkül „Undefined array key SERVER_NAME” kerül a debug.log-ba, és a CI emiatt bukik.
$_SERVER['SERVER_NAME'] = '127.0.0.1';
require $wp_dir . '/wp-load.php';

if ( ! class_exists( 'OYS_Bookings' ) ) {
	fwrite( STDERR, "Olivia Studio plugin is not active.\n" );
	exit( 2 );
}

/* ---------- Tiny test harness ---------- */

$GLOBALS['oys_t'] = array( 'pass' => 0, 'fail' => 0, 'current' => '' );

function ok( $cond, $msg ) {
	if ( $cond ) {
		$GLOBALS['oys_t']['pass']++;
	} else {
		$GLOBALS['oys_t']['fail']++;
		echo "  FAIL [{$GLOBALS['oys_t']['current']}] $msg\n";
	}
}

function eq( $expected, $actual, $msg ) {
	ok( $expected == $actual, $msg . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')' );
}

function test( $name, callable $fn ) {
	global $wpdb;
	$GLOBALS['oys_t']['current'] = $name;
	$wpdb->query( 'START TRANSACTION' );
	try {
		$fn();
		echo "ok   $name\n";
	} catch ( Throwable $e ) {
		$GLOBALS['oys_t']['fail']++;
		echo "  FAIL [$name] exception: " . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() . "\n";
	}
	$wpdb->query( 'ROLLBACK' );
	wp_cache_flush();
}

/* ---------- Fixtures ---------- */

// No real emails.
add_filter( 'pre_wp_mail', '__return_true' );

// In-process Stripe: remembers what was asked, answers like the API.
$GLOBALS['stripe_calls'] = array();
$GLOBALS['stripe_subs']  = array();
// In-process Zoom: token, meetings, registrants. $GLOBALS['zoom_fail'] = true makes meeting creation fail.
$GLOBALS['zoom_calls']    = array();
$GLOBALS['zoom_meetings'] = array();
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$is_zoom = str_starts_with( $url, OYS_Zoom::api_base() ) || str_contains( $url, 'oauth/token' );
	if ( ! $is_zoom ) {
		return $pre;
	}
	$path = str_contains( $url, 'oauth/token' ) ? '/oauth' : substr( parse_url( $url, PHP_URL_PATH ), strlen( parse_url( OYS_Zoom::api_base(), PHP_URL_PATH ) ) );
	$body = json_decode( $args['body'] ?? 'null', true ) ?: array();
	$GLOBALS['zoom_calls'][] = array( $args['method'] ?? 'POST', $path, $body );
	$code = 200;
	$json = array();
	if ( '/oauth' === $path ) {
		$json = array( 'access_token' => 'tok', 'expires_in' => 3600 );
	} elseif ( preg_match( '#^/users/[^/]+/meetings$#', $path ) ) {
		if ( ! empty( $GLOBALS['zoom_fail'] ) ) {
			$code = 500;
			$json = array( 'message' => 'Zoom is down' );
		} else {
			$id   = 90000 + count( $GLOBALS['zoom_meetings'] ) + 1;
			$json = array( 'id' => $id, 'join_url' => "https://zoom.test/j/$id?pwd=x", 'password' => 'yoga12' );
			$GLOBALS['zoom_meetings'][ $id ] = $body;
			$code = 201;
		}
	} elseif ( preg_match( '#^/meetings/(\d+)/registrants$#', $path, $m ) ) {
		$json = array( 'registrant_id' => 'reg_' . md5( $body['email'] ), 'join_url' => "https://zoom.test/j/{$m[1]}?tk=" . md5( $body['email'] ) );
		$code = 201;
	} elseif ( preg_match( '#^/meetings/(\d+)$#', $path, $m ) ) {
		if ( 'GET' === $args['method'] ) {
			$json = array( 'id' => $m[1], 'start_url' => "https://zoom.test/s/{$m[1]}?zak=fresh" );
		} else {
			$code = 204;
		}
	} else {
		$code = 204;
	}
	return array( 'headers' => array(), 'body' => $json ? wp_json_encode( $json ) : '', 'response' => array( 'code' => $code, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
}, 9, 3 );
function zoom_calls( $method, $pattern ) {
	return count( array_filter( $GLOBALS['zoom_calls'], fn( $c ) => $c[0] === $method && preg_match( $pattern, $c[1] ) ) );
}

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( false !== $pre || ! str_starts_with( $url, OYS_Stripe::api_base() ) ) {
		return $pre;
	}
	$path = parse_url( $url, PHP_URL_PATH );
	parse_str( is_string( $args['body'] ?? null ) ? $args['body'] : '', $body );
	// [ method, path, body, connected account (Stripe-Account header) ]
	$GLOBALS['stripe_calls'][] = array( $args['method'], $path, $body, $args['headers']['Stripe-Account'] ?? '' );
	$json = array( 'id' => 'x_' . count( $GLOBALS['stripe_calls'] ) );
	if ( '/v1/accounts' === $path ) {
		$json = array( 'id' => 'acct_new' . count( $GLOBALS['stripe_calls'] ), 'charges_enabled' => false, 'details_submitted' => false );
	} elseif ( preg_match( '#^/v1/accounts/(.+)$#', $path, $m ) ) {
		$json = array( 'id' => $m[1], 'charges_enabled' => ! empty( $GLOBALS['acct_ready'] ), 'details_submitted' => ! empty( $GLOBALS['acct_ready'] ) );
	} elseif ( '/v1/account_links' === $path ) {
		$json = array( 'url' => 'https://connect.stripe.test/setup/' . $body['account'] );
	} elseif ( '/v1/customers' === $path ) {
		$json = array( 'id' => 'cus_test' );
	} elseif ( '/v1/checkout/sessions' === $path ) {
		$json = array( 'id' => 'cs_' . md5( wp_json_encode( $body ) . count( $GLOBALS['stripe_calls'] ) ), 'url' => 'https://checkout.stripe.test/pay' );
	} elseif ( '/v1/refunds' === $path ) {
		$json = array( 'id' => 're_1', 'amount' => (int) ( $body['amount'] ?? 2500 ) );
	} elseif ( preg_match( '#^/v1/subscriptions/(.+)$#', $path, $m ) ) {
		$sub = $GLOBALS['stripe_subs'][ $m[1] ] ?? array( 'id' => $m[1], 'status' => 'active', 'current_period_start' => time(), 'current_period_end' => time() + 30 * DAY_IN_SECONDS, 'cancel_at_period_end' => false );
		if ( isset( $body['cancel_at_period_end'] ) ) {
			$sub['cancel_at_period_end'] = 'true' === $body['cancel_at_period_end'];
		}
		if ( 'DELETE' === $args['method'] ) {
			$sub['status']   = 'canceled';
			$sub['ended_at'] = time();
		}
		$GLOBALS['stripe_subs'][ $m[1] ] = $sub;
		$json = $sub;
	}
	return array( 'headers' => array(), 'body' => wp_json_encode( $json ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
}, 10, 3 );

// Settings are changed for the tests and restored at the end (they live outside the transactions).
$original_settings = get_option( OYS_Settings::OPTION );
$original_templates = get_option( 'oys_email_templates' );
register_shutdown_function( function () use ( $original_settings, $original_templates ) {
	update_option( OYS_Settings::OPTION, $original_settings );
	false === $original_templates ? delete_option( 'oys_email_templates' ) : update_option( 'oys_email_templates', $original_templates );
} );
OYS_Settings::update( array( 'stripe_test_secret' => 'sk_test_unit', 'stripe_test_webhook' => 'whsec_unit', 'stripe_mode' => 'test', 'max_guests' => 4, 'cancel_hours' => 12 ) );

function make_user( $name = 'Test' ) {
	static $n = 0;
	$n++;
	$email = strtolower( $name ) . '.' . $n . '.' . wp_generate_password( 6, false ) . '@example.test';
	$id    = wp_insert_user( array( 'user_login' => $email, 'user_email' => $email, 'user_pass' => 'x-12345678', 'first_name' => $name, 'role' => 'oys_customer' ) );
	OYS_Customers::record_waiver( $id );
	return $id;
}

function make_session( $args = array() ) {
	$start = time() + (int) round( ( $args['in_hours'] ?? 72 ) * HOUR_IN_SECONDS );
	return OYS_Schedule::get( OYS_Schedule::save( array(
		'kind'            => $args['kind'] ?? 'group',
		'class_slug'      => 'hatha-flow',
		'starts_at'       => gmdate( 'Y-m-d H:i:s', $start ),
		'ends_at'         => gmdate( 'Y-m-d H:i:s', $start + 3600 ),
		'capacity'        => $args['capacity'] ?? 10,
		'format'          => $args['format'] ?? 'studio',
		'online_capacity'    => $args['online_capacity'] ?? 0,
		'online_price_cents' => $args['online_price'] ?? 0,
		'online_url'         => $args['online_url'] ?? '',
		'price_cents'     => $args['price'] ?? 2500,
		'credits_allowed' => $args['credits_allowed'] ?? 1,
		'pricing'         => $args['pricing'] ?? 'fixed',
		'pay_later'       => $args['pay_later'] ?? 1,
		'location'        => $args['location'] ?? '',
		'min_people'      => $args['min_people'] ?? null,
		'decide_hours'    => $args['decide_hours'] ?? null,
		'teacher_id'      => $args['teacher'] ?? 0,
		'status'          => 'scheduled',
	) ) );
}

function seats( $session ) {
	return (int) OYS_Schedule::get( $session->id )->booked;
}

function guests( ...$names ) {
	return array_map( fn( $n ) => array( 'name' => $n, 'email' => '' ), $names );
}

function make_membership( $user_id, $limit = 0, $args = array() ) {
	global $wpdb;
	$wpdb->insert( OYS_Install::table( 'memberships' ), array_merge( array(
		'user_id'                => $user_id,
		'product_id'             => $limit ? 'four-a-month' : 'unlimited-monthly',
		'name'                   => 'Test plan',
		'classes_per_period'     => $limit,
		'status'                 => 'active',
		'current_period_start'   => oys_utc_plus( -DAY_IN_SECONDS ),
		'current_period_end'     => oys_utc_plus( 29 * DAY_IN_SECONDS ),
		'stripe_subscription_id' => 'sub_' . wp_generate_password( 10, false ),
		'stripe_customer_id'     => 'cus_test',
		'created_at'             => oys_now(),
	), $args ) );
	return OYS_Memberships::get( $wpdb->insert_id );
}

/* ---------- Tests ---------- */

test( 'seats: party is taken atomically, all or nothing', function () {
	$s = make_session( array( 'capacity' => 3 ) );
	ok( OYS_Schedule::take_seats( $s->id, 2 ), 'two seats taken' );
	ok( ! OYS_Schedule::take_seats( $s->id, 2 ), 'two more refused when only one is left' );
	eq( 2, seats( $s ), 'refused request took nothing' );
	ok( OYS_Schedule::take_seats( $s->id, 1 ), 'last seat taken' );
	OYS_Schedule::release_seats( $s->id, 5 );
	eq( 0, seats( $s ), 'release never goes below zero' );
} );

test( 'credits: party booked from the pass, rollback when short', function () {
	$u = make_user();
	$s = make_session();
	OYS_Passes::grant( $u, array( 'credits' => 3 ) );
	$id = OYS_Bookings::book_party( $u, $s, array( 'method' => 'credit', 'guests' => guests( 'Bea', 'Cora' ), 'notify' => false ) );
	ok( is_int( $id ) && $id > 0, 'booked' );
	eq( 0, OYS_Passes::balance( $u ), 'three credits used' );
	eq( 3, seats( $s ), 'three seats' );
	eq( 2, count( OYS_Bookings::guests_of( $id ) ), 'two guest rows' );

	$u2 = make_user();
	OYS_Passes::grant( $u2, array( 'credits' => 1 ) );
	$res = OYS_Bookings::book_party( $u2, $s, array( 'method' => 'credit', 'guests' => guests( 'Dan' ), 'notify' => false ) );
	ok( is_wp_error( $res ) && 'oys_no_credit' === $res->get_error_code(), 'refused without enough credits' );
	eq( 1, OYS_Passes::balance( $u2 ), 'no credit taken' );
	eq( 3, seats( $s ), 'no seat taken' );
} );

test( 'cancel: on time returns credits for the whole party, late does not', function () {
	$u = make_user();
	$s = make_session();
	OYS_Passes::grant( $u, array( 'credits' => 5 ) );
	$id = OYS_Bookings::book_party( $u, $s, array( 'method' => 'credit', 'guests' => guests( 'Bea' ), 'notify' => false ) );
	eq( 'returned', OYS_Bookings::cancel( $id, array( 'notify' => false ) ), 'outcome returned' );
	eq( 5, OYS_Passes::balance( $u ), 'both credits back' );
	eq( 0, seats( $s ), 'seats released' );

	$late = make_session( array( 'in_hours' => 3 ) );
	$id2  = OYS_Bookings::book_party( $u, $late, array( 'method' => 'credit', 'notify' => false ) );
	eq( 'late', OYS_Bookings::cancel( $id2, array( 'notify' => false ) ), 'late cancel' );
	eq( 4, OYS_Passes::balance( $u ), 'late cancel keeps the credit used' );
	eq( 'late_cancelled', OYS_Bookings::get( $id2 )->status, 'status late_cancelled' );
} );

test( 'guests: remove one guest, add one later', function () {
	$u = make_user();
	$s = make_session();
	OYS_Passes::grant( $u, array( 'credits' => 4 ) );
	$host = OYS_Bookings::book_party( $u, $s, array( 'method' => 'credit', 'guests' => guests( 'Bea', 'Cora' ), 'notify' => false ) );
	$g    = OYS_Bookings::guests_of( $host );
	OYS_Bookings::cancel( $g[0]->id, array( 'notify' => false ) );
	eq( 'confirmed', OYS_Bookings::get( $host )->status, 'host still booked after removing a guest' );
	eq( 2, OYS_Passes::balance( $u ), 'removed guest credit returned' );
	$res = OYS_Bookings::book_party( $u, $s, array( 'method' => 'credit', 'guests' => guests( 'Dora' ), 'host_booking' => $host, 'notify' => false ) );
	eq( $host, $res, 'adding guests returns the host booking' );
	eq( 2, count( OYS_Bookings::guests_of( $host, array( 'confirmed' ) ) ), 'two active guests' );
	ok( null === OYS_Bookings::active_for( make_user(), $s->id ), 'guest rows never count as another customer\'s booking' );
} );

test( 'card: hold party, confirm once, release on expiry', function () {
	$u        = make_user();
	$s        = make_session();
	$order_id = OYS_Orders::create( array( 'user_id' => $u, 'type' => 'dropin', 'session_id' => $s->id, 'amount_cents' => 7500 ) );
	$first    = OYS_Bookings::hold( $u, $s, $order_id, guests( 'Bea', 'Cora' ) );
	ok( is_int( $first ), 'held' );
	eq( 3, seats( $s ), 'three seats held' );
	OYS_Orders::update( $order_id, array( 'booking_id' => $first ) );
	ok( OYS_Orders::mark_paid( $order_id ), 'first mark_paid fulfils' );
	ok( ! OYS_Orders::mark_paid( $order_id ), 'second mark_paid is a no-op' );
	eq( 3, count( OYS_Bookings::for_order( $order_id, array( 'confirmed' ) ) ), 'all three confirmed' );
	eq( 3, seats( $s ), 'no double counting' );

	$o2 = OYS_Orders::create( array( 'user_id' => make_user(), 'type' => 'dropin', 'session_id' => $s->id, 'amount_cents' => 2500 ) );
	OYS_Bookings::hold( get_userdata( OYS_Orders::get( $o2 )->user_id )->ID, $s, $o2 );
	eq( 4, seats( $s ), 'second hold' );
	OYS_Orders::mark_unpaid( $o2, 'expired' );
	eq( 3, seats( $s ), 'expired checkout releases its seat' );
} );

test( 'refund: full refund cancels the party, partial does not', function () {
	$u        = make_user();
	$s        = make_session();
	$order_id = OYS_Orders::create( array( 'user_id' => $u, 'type' => 'dropin', 'session_id' => $s->id, 'amount_cents' => 5000 ) );
	OYS_Bookings::hold( $u, $s, $order_id, guests( 'Bea' ) );
	OYS_Orders::mark_paid( $order_id, array( 'payment_intent' => 'pi_1' ) );
	OYS_Orders::mark_refunded( $order_id, 2500 );
	eq( 'partially_refunded', OYS_Orders::get( $order_id )->status, 'partial refund status' );
	eq( 2, count( OYS_Bookings::for_order( $order_id, array( 'confirmed' ) ) ), 'partial refund keeps bookings' );
	OYS_Orders::mark_refunded( $order_id, 5000 );
	eq( 'refunded', OYS_Orders::get( $order_id )->status, 'full refund status' );
	eq( 0, count( OYS_Bookings::for_order( $order_id, array( 'confirmed' ) ) ), 'full refund cancels bookings' );
	eq( 0, seats( $s ), 'seats released' );
} );

test( 'webhook signature: valid, tampered, stale', function () {
	$payload = '{"id":"evt_1"}';
	$t       = time();
	$sig     = hash_hmac( 'sha256', "$t.$payload", 'whsec_unit' );
	ok( OYS_Stripe::verify_signature( $payload, "t=$t,v1=$sig", 'whsec_unit' ), 'valid signature accepted' );
	ok( ! OYS_Stripe::verify_signature( $payload . ' ', "t=$t,v1=$sig", 'whsec_unit' ), 'tampered payload rejected' );
	ok( ! OYS_Stripe::verify_signature( $payload, "t=$t,v1=$sig", 'whsec_other' ), 'wrong secret rejected' );
	$old = $t - 3600;
	ok( ! OYS_Stripe::verify_signature( $payload, "t=$old,v1=" . hash_hmac( 'sha256', "$old.$payload", 'whsec_unit' ), 'whsec_unit' ), 'stale timestamp rejected' );
} );

test( 'webhook: duplicate events are processed once', function () {
	$req = function ( $event ) {
		$payload = wp_json_encode( $event );
		$t       = time();
		$r       = new WP_REST_Request( 'POST', '/oys/v1/stripe-webhook' );
		$r->set_body( $payload );
		$r->set_header( 'stripe-signature', "t=$t,v1=" . hash_hmac( 'sha256', "$t.$payload", 'whsec_unit' ) );
		return OYS_Stripe::webhook( $r );
	};
	$event = array( 'id' => 'evt_dupe_' . wp_generate_password( 6, false ), 'type' => 'ping.test', 'data' => array( 'object' => array() ) );
	eq( 200, $req( $event )->get_status(), 'first delivery accepted' );
	$second = $req( $event );
	ok( ! empty( $second->get_data()['duplicate'] ), 'second delivery recognised as duplicate' );
} );

test( 'membership: covers classes, per-period limit, guests not covered', function () {
	$u = make_user();
	$m = make_membership( $u, 2 );
	$a = make_session();
	$b = make_session( array( 'in_hours' => 96 ) );
	$c = make_session( array( 'in_hours' => 120 ) );
	ok( is_int( OYS_Bookings::book_with_membership( $u, $a, false ) ), 'first class booked' );
	ok( is_int( OYS_Bookings::book_with_membership( $u, $b, false ) ), 'second class booked' );
	$third = OYS_Bookings::book_with_membership( $u, $c, false );
	ok( is_wp_error( $third ) && 'oys_membership' === $third->get_error_code(), 'third refused on a 2-class plan' );
	eq( 2, OYS_Memberships::used_in_period( $m ), 'usage counted' );
	OYS_Bookings::cancel( OYS_Bookings::active_for( $u, $a->id )->id, array( 'notify' => false ) );
	eq( 1, OYS_Memberships::used_in_period( $m ), 'on-time cancel frees the class' );

	$next = make_session( array( 'in_hours' => 40 * 24 ) );
	ok( is_wp_error( OYS_Memberships::covers( $m, $next ) ), 'limited plan: class in the next period not covered yet' );
	$private = make_session( array( 'kind' => 'private' ) );
	ok( is_wp_error( OYS_Memberships::covers( $m, $private ) ), 'private sessions not covered' );

	$unl = make_membership( make_user(), 0 );
	ok( true === OYS_Memberships::covers( $unl, $next ), 'unlimited renewing plan covers later classes' );
} );

test( 'membership: scheduled cancel limits bookings to the paid period; ending cancels future bookings', function () {
	$u = make_user();
	$m = make_membership( $u, 0 );
	OYS_Memberships::set_cancel_at_period_end( $m, true );
	$m = OYS_Memberships::get( $m->id );
	eq( 1, (int) $m->cancel_at_period_end, 'cancel scheduled' );
	ok( is_wp_error( OYS_Memberships::covers( $m, make_session( array( 'in_hours' => 40 * 24 ) ) ) ), 'class after the end date not covered' );
	$soon = make_session();
	$bid  = OYS_Bookings::book_with_membership( $u, $soon, false );
	ok( is_int( $bid ), 'class inside the period still bookable' );
	OYS_Memberships::sync( array( 'id' => $m->stripe_subscription_id, 'status' => 'canceled', 'ended_at' => time() - 60, 'cancel_at_period_end' => false ), false );
	eq( 'cancelled', OYS_Memberships::get( $m->id )->status, 'membership ended' );
	eq( 'cancelled', OYS_Bookings::get( $bid )->status, 'future membership booking cancelled' );
} );

test( 'membership: renewal invoice recorded once as a payment', function () {
	$u   = make_user();
	$m   = make_membership( $u, 0 );
	$inv = array( 'id' => 'in_' . wp_generate_password( 8, false ), 'subscription' => $m->stripe_subscription_id, 'billing_reason' => 'subscription_cycle', 'amount_paid' => 11900, 'currency' => 'usd', 'hosted_invoice_url' => 'https://invoice.test' );
	OYS_Memberships::record_invoice( $inv );
	OYS_Memberships::record_invoice( $inv );
	global $wpdb;
	eq( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . OYS_Install::table( 'orders' ) . ' WHERE stripe_invoice_id = %s', $inv['id'] ) ), 'one renewal order' );
	OYS_Memberships::payment_failed( array( 'subscription' => $m->stripe_subscription_id ) );
	eq( 'past_due', OYS_Memberships::get( $m->id )->status, 'failed payment → past due' );
	ok( in_array( 'past_due', OYS_Memberships::BOOKABLE, true ), 'past due members can still book while Stripe retries' );
} );

test( 'waitlist, automatic move-in switched on: a member is moved in when a seat opens', function () {
	OYS_Settings::update( array( 'waitlist_auto' => 1 ) );
	try {
		waitlist_member_moved_in();
	} finally {
		OYS_Settings::update( array( 'waitlist_auto' => 0 ) );
	}
} );

function waitlist_member_moved_in() {
	$s     = make_session( array( 'capacity' => 1 ) );
	$first = make_user();
	OYS_Passes::grant( $first, array( 'credits' => 1 ) );
	$bid    = OYS_Bookings::book_with_credit( $first, $s, false );
	$member = make_user();
	make_membership( $member, 0 );
	OYS_Bookings::join_waitlist( $member, $s->id );
	OYS_Bookings::cancel( $bid, array( 'notify' => false ) );
	$in = OYS_Bookings::active_for( $member, $s->id );
	ok( $in && 'membership' === $in->paid_with, 'member booked from the waitlist with the membership' );
	eq( 0, OYS_Bookings::waitlist_position( $member, $s->id ), 'removed from the waitlist' );
}

test( 'gift card: redeem once', function () {
	global $wpdb;
	$code = OYS_Gifts::generate_code();
	$wpdb->insert( OYS_Install::table( 'gift_cards' ), array( 'code' => $code, 'product_id' => 'pack-5', 'status' => 'active', 'created_at' => oys_now() ) );
	$u = make_user();
	ok( is_int( OYS_Gifts::redeem( strtolower( $code ), $u ) ), 'redeemed (case-insensitive)' );
	eq( 5, OYS_Passes::balance( $u ), '5 classes added' );
	ok( is_wp_error( OYS_Gifts::redeem( $code, make_user() ) ), 'second redemption refused' );
	ok( 1 === preg_match( '/^OY-[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/', $code ), 'code format has no ambiguous characters' );
} );

test( 'rate limiting: login locks after repeated failures', function () {
	$_SERVER['REMOTE_ADDR'] = '10.1.2.' . wp_rand( 1, 250 );
	ok( ! OYS_Security::login_locked( 'someone@example.test' ), 'not locked at first' );
	for ( $i = 0; $i < OYS_Security::MAX_LOGIN_FAILS; $i++ ) {
		OYS_Security::record_failure( 'someone@example.test' );
	}
	ok( OYS_Security::login_locked( 'someone@example.test' ), 'locked after the limit' );
	ok( is_wp_error( OYS_Security::block_if_locked( null, 'someone@example.test' ) ), 'authentication blocked' );
	// The lock message says "or reset your password": a new password unlocks the account at once (11.17).
	$u = get_userdata( make_user( 'Lock' ) );
	for ( $i = 0; $i < OYS_Security::MAX_LOGIN_FAILS; $i++ ) {
		OYS_Security::record_failure( $u->user_email );
	}
	ok( OYS_Security::login_locked( $u->user_email ), 'this account is locked too' );
	do_action( 'after_password_reset', $u, 'new-pass-123' );
	ok( ! OYS_Security::login_locked( $u->user_email ) && ! OYS_Security::login_locked( $u->user_login ), 'a password reset unlocks it at once' );
} );

test( 'stripe checkout: party receipt has a guest line with quantity', function () {
	$GLOBALS['stripe_calls'] = array();
	$u        = make_user();
	$s        = make_session();
	$order_id = OYS_Orders::create( array( 'user_id' => $u, 'type' => 'dropin', 'session_id' => $s->id, 'amount_cents' => 7500 ) );
	$url      = OYS_Stripe::start_checkout( $order_id, 'Hatha Flow', 'Mon', array( array( 'Hatha Flow', 'Mon', 2500, 1 ), array( 'Guest ticket: Hatha Flow', 'Bea, Cora', 2500, 2 ) ) );
	ok( is_string( $url ), 'checkout started' );
	$call  = array_values( array_filter( $GLOBALS['stripe_calls'], fn( $c ) => '/v1/checkout/sessions' === $c[1] ) )[0];
	$items = $call[2]['line_items'];
	eq( 2, count( $items ), 'two line items' );
	eq( 2, (int) $items[1]['quantity'], 'guest line quantity 2' );
	eq( 'Guest ticket: Hatha Flow', $items[1]['price_data']['product_data']['name'], 'guest line name' );
	eq( 'payment', $call[2]['mode'], 'payment mode' );
} );

test( 'online: a studio class converts into online classes, online credits go first', function () {
	OYS_Settings::update( array( 'online_per_credit' => 4 ) );
	$u      = make_user();
	$studio = make_session();
	$on1    = make_session( array( 'format' => 'online', 'price' => 600 ) );
	$on2    = make_session( array( 'format' => 'online', 'price' => 600, 'in_hours' => 96 ) );
	$src    = OYS_Passes::grant( $u, array( 'credits' => 2, 'name' => '5-class pass', 'validity_days' => 60 ) );
	eq( 'online', OYS_Bookings::credit_kind( $on1 ), 'online class uses online credits' );
	eq( 8, OYS_Passes::available_for( $u, $on1 ), '2 studio classes = 8 online classes' );
	eq( 2, OYS_Passes::available_for( $u, $studio ), 'studio class sees studio credits only' );
	$b = OYS_Bookings::book_with_credit( $u, $on1, false );
	ok( ! is_wp_error( $b ), 'online class booked with the studio pass' );
	eq( 1, OYS_Passes::balance( $u, 'class' ), 'one studio class used' );
	eq( 3, OYS_Passes::balance( $u, 'online' ), 'three online classes left over' );
	$conv = OYS_Passes::get( OYS_Bookings::get( $b )->pass_id );
	eq( 'convert', $conv->source, 'converted pass marked' );
	eq( OYS_Passes::get( $src )->expires_at, $conv->expires_at, 'same expiry as the studio pass' );
	OYS_Bookings::book_with_credit( $u, $on2, false );
	eq( 1, OYS_Passes::balance( $u, 'class' ), 'second online class uses the online credits' );
	eq( 2, OYS_Passes::balance( $u, 'online' ), 'online credits down to 2' );
	OYS_Bookings::cancel( OYS_Bookings::active_for( $u, $on2->id )->id, array( 'notify' => false ) );
	eq( 3, OYS_Passes::balance( $u, 'online' ), 'on-time cancel returns the online credit' );
	eq( 1, OYS_Passes::available_for( $u, $studio ), 'online credits never pay for a studio class' );
} );

test( 'online: party on an online class converts as many studio classes as needed', function () {
	OYS_Settings::update( array( 'online_per_credit' => 2 ) );
	$u  = make_user();
	$on = make_session( array( 'format' => 'online', 'price' => 600 ) );
	OYS_Passes::grant( $u, array( 'credits' => 2 ) );
	$r = OYS_Bookings::book_party( $u, $on, array( 'method' => 'credit', 'guests' => guests( 'Bea', 'Cora' ), 'notify' => false ) );
	ok( ! is_wp_error( $r ), '3 people booked' );
	eq( 0, OYS_Passes::balance( $u, 'class' ), 'two studio classes converted' );
	eq( 1, OYS_Passes::balance( $u, 'online' ), 'one online class left' );
	OYS_Settings::update( array( 'online_per_credit' => 4 ) );
} );

test( 'online: memberships include online classes without using the monthly limit', function () {
	$u  = make_user();
	$m  = make_membership( $u, 1 );
	$st = make_session();
	$on = make_session( array( 'format' => 'online', 'price' => 600, 'in_hours' => 30 ) );
	ok( ! is_wp_error( OYS_Bookings::book_with_membership( $u, $st, false ) ), 'studio class uses the one class' );
	eq( true, OYS_Memberships::covers( OYS_Memberships::current_for( $u ), $on ), 'online class still covered' );
	ok( ! is_wp_error( OYS_Bookings::book_with_membership( $u, $on, false ) ), 'online class booked' );
	eq( 1, OYS_Memberships::used_in_period( OYS_Memberships::current_for( $u ) ), 'online class not counted' );
	ok( is_wp_error( OYS_Memberships::covers( OYS_Memberships::current_for( $u ), make_session( array( 'in_hours' => 50 ) ) ) ), 'another studio class is over the limit' );
} );

test( 'online: private session prices', function () {
	ok( OYS_Products::private_price_for( 60, true ) > 0, 'online price exists' );
	ok( OYS_Products::private_price_for( 60, true ) < OYS_Products::private_price_for( 60 ), 'online private is cheaper' );
	eq( 'online', OYS_Products::credit_kind( array( 'kind' => 'online_pack' ) ), 'online pass gives online credits' );
} );

function cal_req( $params, $id = 0 ) {
	$r = new WP_REST_Request( 'POST', '/oys/v1/admin/sessions' . ( $id ? '/' . $id : '' ) );
	$r->set_header( 'content-type', 'application/json' );
	$r->set_body( wp_json_encode( $params ) );
	if ( $id ) {
		$r->set_url_params( array( 'id' => $id ) );
	}
	return $r;
}

test( 'calendar: weekly class, move one date, change the series, stop it', function () {
	global $wpdb;
	$tz    = wp_timezone();
	$first = ( new DateTimeImmutable( 'today', $tz ) )->modify( '+8 days' );
	$res   = OYS_Calendar::rest_save( cal_req( array( 'kind' => 'group', 'class_slug' => 'hatha-flow', 'date' => $first->format( 'Y-m-d' ), 'start' => '10:00', 'duration' => 60, 'capacity' => 10, 'format' => 'online', 'price' => 600, 'repeat' => 'weekly' ) ) );
	ok( ! is_wp_error( $res ), 'weekly class created' );
	$s1  = $res->get_data()['session'];
	$tpl = OYS_Schedule::template( OYS_Schedule::get( $s1['id'] )->template_id );
	eq( $first->format( 'Y-m-d' ), $tpl->valid_from, 'repeats from the chosen date' );
	eq( 'online', $tpl->format, 'weekly template is online' );
	$dates = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . OYS_Install::table( 'sessions' ) . ' WHERE template_id = %d ORDER BY starts_at', $tpl->id ) );
	ok( count( $dates ) >= 2, 'several weeks created' );
	eq( $first->format( 'Y-m-d' ), $s1['date'], 'first date is the chosen one, nothing earlier' );
	eq( '10:00', $s1['start'], 'local start time kept' );

	// Move only the first date to the next day at 11:00; generating again must not re-create it.
	$moved = OYS_Calendar::rest_save( cal_req( array_merge( $s1, array( 'date' => $first->modify( '+1 day' )->format( 'Y-m-d' ), 'start' => '11:00', 'scope' => 'one' ) ), $s1['id'] ), $s1['id'] );
	ok( ! is_wp_error( $moved ), 'moved one date' );
	OYS_Schedule::generate();
	$on_old_day = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . OYS_Install::table( 'sessions' ) . ' WHERE template_id = %d AND starts_at = %s', $tpl->id, oys_local_to_utc( $first->format( 'Y-m-d' ) . 'T10:00' ) ) );
	eq( 0, $on_old_day, 'the moved date is not created again' );

	// Someone books the second date; the series moves to 9:30 and they are emailed.
	$u  = make_user();
	$s2 = OYS_Schedule::get( $dates[1]->id );
	OYS_Bookings::book_manual( $u, $s2, 'comp', false );
	$sent = array();
	add_action( 'oys_email_sent', function ( $to, $subject ) use ( &$sent ) { $sent[] = $subject; }, 10, 2 );
	$d2  = OYS_Calendar::out( $s2 );
	$res = OYS_Calendar::rest_save( cal_req( array_merge( $d2, array( 'start' => '09:30', 'scope' => 'series', 'notify' => true ) ), $s2->id ), $s2->id );
	ok( ! is_wp_error( $res ), 'series changed' );
	eq( '09:30', OYS_Schedule::template( $tpl->id )->start_time, 'weekly time changed' );
	$later = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . OYS_Install::table( 'sessions' ) . ' WHERE template_id = %d AND starts_at >= %s ORDER BY starts_at', $tpl->id, $dates[1]->starts_at ) );
	ok( count( $later ) >= 1 && ! array_filter( $later, fn( $x ) => '09:30' !== wp_date( 'H:i', oys_ts( $x->starts_at ) ) ), 'every following date is at 9:30' );
	eq( '11:00', OYS_Calendar::out( OYS_Schedule::get( $s1['id'] ) )['start'], 'the earlier moved date is untouched' );
	ok( (bool) array_filter( $sent, fn( $x ) => str_starts_with( $x, 'Changed:' ) ), 'the person booked was emailed' );
	$before = count( $later );
	OYS_Schedule::generate();
	eq( $before, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . OYS_Install::table( 'sessions' ) . ' WHERE template_id = %d AND starts_at >= %s', $tpl->id, $dates[1]->starts_at ) ), 'no duplicates after generating again' );

	// Stop the weekly class from the third date.
	$c = new WP_REST_Request( 'POST', '/oys/v1/admin/sessions/' . $later[1]->id . '/cancel' );
	$c->set_url_params( array( 'id' => $later[1]->id ) );
	$c->set_body_params( array( 'scope' => 'series' ) );
	OYS_Calendar::rest_cancel( $c );
	eq( 0, (int) OYS_Schedule::template( $tpl->id )->active, 'weekly class stopped' );
	eq( 'scheduled', OYS_Schedule::get( $later[0]->id )->status, 'earlier date kept' );
	eq( 'cancelled', OYS_Schedule::get( $later[1]->id )->status, 'this date cancelled' );
} );

test( 'calendar: validation and capacity below bookings', function () {
	$bad = OYS_Calendar::rest_save( cal_req( array( 'kind' => 'group', 'class_slug' => '', 'date' => wp_date( 'Y-m-d', time() + DAY_IN_SECONDS ), 'start' => '10:00' ) ) );
	ok( is_wp_error( $bad ), 'a class needs a class type' );
	$past = OYS_Calendar::rest_save( cal_req( array( 'kind' => 'event', 'title' => 'Old', 'date' => wp_date( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ), 'start' => '10:00' ) ) );
	ok( is_wp_error( $past ), 'no new sessions in the past' );
	// at 10:00 in three days (a class late in the evening would run past midnight), with a teacher of its own: one teacher
	// cannot lead two classes at once, and other tests' sessions „in 72 hours” land near 10:00 when the suite runs in the morning
	$s = make_session( array( 'capacity' => 3, 'teacher' => (int) make_teacher( array( 'name' => 'Capacity Teacher' ) )->id, 'in_hours' => ( ( new DateTimeImmutable( 'today 10:00', wp_timezone() ) )->modify( '+3 days' )->getTimestamp() - time() ) / HOUR_IN_SECONDS ) );
	OYS_Bookings::book_party( make_user(), $s, array( 'method' => 'free', 'guests' => guests( 'A' ), 'notify' => false ) );
	$d = OYS_Calendar::out( OYS_Schedule::get( $s->id ) );
	OYS_Calendar::rest_save( cal_req( array_merge( $d, array( 'capacity' => 1 ) ), $s->id ), $s->id );
	eq( 2, (int) OYS_Schedule::get( $s->id )->capacity, 'capacity never below the people booked' );
} );

test( 'hybrid: studio and online seats are counted separately', function () {
	$s = make_session( array( 'format' => 'hybrid', 'capacity' => 1, 'online_capacity' => 2, 'online_price' => 600 ) );
	ok( ! is_wp_error( OYS_Bookings::book_manual( make_user(), $s, 'comp', false ) ), 'studio seat booked' );
	$b    = make_user();
	$full = OYS_Bookings::book_manual( $b, $s, 'comp', false );
	ok( is_wp_error( $full ) && str_contains( $full->get_error_message(), 'live online' ), 'full studio points to the online option' );
	$on = OYS_Bookings::book_manual( $b, $s, 'comp', false, false, 'online' );
	ok( ! is_wp_error( $on ), 'online seat booked while the studio is full' );
	$row = OYS_Schedule::get( $s->id );
	eq( 1, (int) $row->booked, 'studio count' );
	eq( 1, (int) $row->online_booked, 'online count' );
	eq( 'online', OYS_Bookings::get( $on )->mode, 'booking remembers it is online' );
	$party = OYS_Bookings::book_party( make_user(), $s, array( 'method' => 'comp', 'mode' => 'online', 'guests' => guests( 'Bea' ), 'notify' => false ) );
	ok( is_wp_error( $party ), 'two more online people do not fit in the last online seat' );
	eq( 1, (int) OYS_Schedule::get( $s->id )->online_booked, 'nothing half-booked' );
	OYS_Bookings::cancel( $on, array( 'notify' => false ) );
	eq( 0, (int) OYS_Schedule::get( $s->id )->online_booked, 'cancel frees the online seat' );
	eq( 1, (int) OYS_Schedule::get( $s->id )->booked, 'studio untouched' );
	OYS_Schedule::recount( $s->id );
	eq( 1, (int) OYS_Schedule::get( $s->id )->booked, 'recount keeps the studio count' );
	eq( 600, OYS_Schedule::price_for( $s, 'online' ), 'online ticket price' );
	eq( 2500, OYS_Schedule::price_for( $s, 'studio' ), 'studio drop-in price' );
	$open = make_session( array( 'format' => 'hybrid', 'capacity' => 1 ) );
	eq( PHP_INT_MAX, OYS_Schedule::spots_left( $open, 'online' ), 'online seats unlimited when 0' );
} );

test( 'hybrid: online takes online credits and does not use a membership limit', function () {
	OYS_Settings::update( array( 'online_per_credit' => 4 ) );
	$u = make_user();
	$s = make_session( array( 'format' => 'hybrid', 'online_price' => 600 ) );
	OYS_Passes::grant( $u, array( 'credits' => 1 ) );
	eq( 1, OYS_Passes::available_for( $u, $s, 'studio' ), 'studio: one class' );
	eq( 4, OYS_Passes::available_for( $u, $s, 'online' ), 'online: four online classes' );
	ok( ! is_wp_error( OYS_Bookings::book_with_credit( $u, $s, false, 'online' ) ), 'booked online with the pass' );
	eq( 0, OYS_Passes::balance( $u, 'class' ), 'studio class converted' );
	eq( 3, OYS_Passes::balance( $u, 'online' ), 'three online classes left' );
	$m  = make_user();
	make_membership( $m, 1 );
	$h1 = make_session( array( 'format' => 'hybrid', 'in_hours' => 40 ) );
	$h2 = make_session( array( 'format' => 'hybrid', 'in_hours' => 50 ) );
	ok( ! is_wp_error( OYS_Bookings::book_with_membership( $m, $h1, false, 'online' ) ), 'member joins online' );
	eq( 0, OYS_Memberships::used_in_period( OYS_Memberships::current_for( $m ) ), 'online does not count' );
	ok( ! is_wp_error( OYS_Bookings::book_with_membership( $m, $h2, false, 'studio' ) ), 'member still has the studio class' );
} );

test( 'hybrid: card hold and late payment use the online seats', function () {
	$u = make_user();
	$s = make_session( array( 'format' => 'hybrid', 'capacity' => 1, 'online_capacity' => 1, 'online_price' => 600 ) );
	$o = OYS_Orders::create( array( 'user_id' => $u, 'type' => 'dropin', 'session_id' => $s->id, 'amount_cents' => 600 ) );
	$h = OYS_Bookings::hold( $u, $s, $o, array(), true, 0, 'online' );
	ok( ! is_wp_error( $h ), 'online seat held' );
	eq( 1, (int) OYS_Schedule::get( $s->id )->online_booked, 'held online seat counted' );
	eq( 0, (int) OYS_Schedule::get( $s->id )->booked, 'studio seat still free' );
	OYS_Bookings::release_hold( $h );
	eq( 0, (int) OYS_Schedule::get( $s->id )->online_booked, 'released' );
	OYS_Bookings::confirm_order( $o );
	eq( 1, (int) OYS_Schedule::get( $s->id )->online_booked, 'late payment takes the online seat back' );
	eq( 'confirmed', OYS_Bookings::get( $h )->status, 'confirmed' );
} );

test( 'zoom: meeting created once, only for online people, kept in step with the class', function () {
	OYS_Settings::update( array( 'zoom_account_id' => 'acc', 'zoom_client_id' => 'id', 'zoom_client_secret' => 'secret', 'zoom_auto' => 1, 'zoom_personal' => 0 ) );
	delete_transient( OYS_Zoom::TOKEN );
	$GLOBALS['zoom_calls'] = array();
	$s  = make_session( array( 'format' => 'hybrid', 'online_price' => 600 ) );
	$st = OYS_Bookings::get( OYS_Bookings::book_manual( make_user(), $s, 'comp', false ) );
	eq( '', OYS_Bookings::join_link( $st, $s ), 'studio people get no link' );
	eq( 0, zoom_calls( 'POST', '#/meetings$#' ), 'no meeting for studio bookings' );
	$on   = OYS_Bookings::get( OYS_Bookings::book_manual( make_user(), $s, 'comp', false, false, 'online' ) );
	$link = OYS_Bookings::join_link( $on, OYS_Schedule::get( $s->id ) );
	ok( str_starts_with( $link, 'https://zoom.test/j/' ), 'online person gets the Zoom link' );
	OYS_Bookings::join_link( $on, OYS_Schedule::get( $s->id ) );
	eq( 1, zoom_calls( 'POST', '#/meetings$#' ), 'meeting created once' );
	$meeting = end( $GLOBALS['zoom_meetings'] );
	eq( gmdate( 'Y-m-d\TH:i:s\Z', oys_ts( $s->starts_at ) ), $meeting['start_time'], 'meeting starts with the class' );
	eq( 60, $meeting['duration'], 'meeting length' );
	eq( 'yoga12', OYS_Schedule::get( $s->id )->zoom_password, 'passcode stored' );
	$new = gmdate( 'Y-m-d H:i:s', oys_ts( $s->starts_at ) + HOUR_IN_SECONDS );
	OYS_Schedule::save( array( 'starts_at' => $new, 'ends_at' => gmdate( 'Y-m-d H:i:s', oys_ts( $new ) + 3600 ) ), $s->id );
	eq( 1, zoom_calls( 'PATCH', '#/meetings/\d+$#' ), 'moving the class updates the meeting' );
	OYS_Schedule::save( array( 'note' => 'Bring a strap' ), $s->id );
	eq( 1, zoom_calls( 'PATCH', '#/meetings/\d+$#' ), 'a note change does not touch Zoom' );
	ok( str_contains( OYS_Zoom::start_url( $s->id ), 'zak=fresh' ), 'host start link fetched fresh' );
	OYS_Schedule::cancel_session( $s->id );
	eq( 1, zoom_calls( 'DELETE', '#/meetings/\d+$#' ), 'cancelling the class deletes the meeting' );
	eq( '', OYS_Schedule::get( $s->id )->zoom_meeting_id, 'meeting fields cleared' );
	$manual = make_session( array( 'format' => 'online', 'online_url' => 'https://meet.example/abc' ) );
	$mb     = OYS_Bookings::get( OYS_Bookings::book_manual( make_user(), $manual, 'comp', false ) );
	eq( 'https://meet.example/abc', OYS_Bookings::join_link( $mb, $manual ), 'a link typed in by hand wins' );
	eq( 1, zoom_calls( 'POST', '#/meetings$#' ), 'no Zoom meeting for it' );
} );

test( 'zoom: personal links per person, cancelled with the booking', function () {
	OYS_Settings::update( array( 'zoom_account_id' => 'acc', 'zoom_client_id' => 'id', 'zoom_client_secret' => 'secret', 'zoom_auto' => 1, 'zoom_personal' => 1 ) );
	$GLOBALS['zoom_calls'] = array();
	$s   = make_session( array( 'format' => 'online', 'price' => 600 ) );
	$u   = make_user( 'Ana' );
	$hid = OYS_Bookings::book_party( $u, $s, array( 'method' => 'comp', 'guests' => array( array( 'name' => 'Bea', 'email' => 'bea@example.test' ) ), 'notify' => false ) );
	$h   = OYS_Bookings::get( $hid );
	$g   = OYS_Bookings::guests_of( $hid )[0];
	$l1  = OYS_Bookings::join_link( $h, $s );
	$l2  = OYS_Bookings::join_link( $g, $s );
	ok( str_contains( $l1, 'tk=' ) && str_contains( $l2, 'tk=' ) && $l1 !== $l2, 'each person has their own link' );
	eq( 2, zoom_calls( 'POST', '#/registrants$#' ), 'both registered' );
	OYS_Bookings::join_link( OYS_Bookings::get( $hid ), $s );
	eq( 2, zoom_calls( 'POST', '#/registrants$#' ), 'link stored, not registered twice' );
	OYS_Bookings::cancel( $g->id, array( 'notify' => false ) );
	eq( 1, zoom_calls( 'PUT', '#/registrants/status$#' ), 'cancelled guest removed from Zoom' );
	eq( '', OYS_Bookings::get( $g->id )->join_url, 'guest link cleared' );
	OYS_Settings::update( array( 'zoom_personal' => 0 ) );
} );

test( 'zoom: a failed meeting does not block booking and is retried later', function () {
	OYS_Settings::update( array( 'zoom_account_id' => 'acc', 'zoom_client_id' => 'id', 'zoom_client_secret' => 'secret', 'zoom_auto' => 1 ) );
	$GLOBALS['zoom_calls'] = array();
	$GLOBALS['zoom_fail']  = true;
	$s  = make_session( array( 'format' => 'online', 'price' => 600, 'in_hours' => 10 ) );
	$id = OYS_Bookings::book_manual( make_user(), $s, 'comp', false );
	ok( ! is_wp_error( $id ), 'booking works while Zoom is down' );
	eq( '', OYS_Bookings::join_link( OYS_Bookings::get( $id ), $s ), 'no link yet' );
	OYS_Bookings::join_link( OYS_Bookings::get( $id ), $s );
	eq( 1, zoom_calls( 'POST', '#/meetings$#' ), 'not retried on every page view' );
	$GLOBALS['zoom_fail'] = false;
	delete_transient( 'oys_zoom_fail_' . $s->id );
	OYS_Zoom::prepare_upcoming();
	ok( '' !== OYS_Schedule::get( $s->id )->zoom_meeting_id, 'the hourly job creates it' );
} );

test( 'zoom: only one meeting when two requests ask at once', function () {
	global $wpdb;
	OYS_Settings::update( array( 'zoom_account_id' => 'acc', 'zoom_client_id' => 'id', 'zoom_client_secret' => 'secret', 'zoom_auto' => 1 ) );
	$GLOBALS['zoom_calls'] = array();
	$s = make_session( array( 'format' => 'online', 'price' => 600 ) );
	// Another request is creating it right now.
	$wpdb->update( OYS_Install::table( 'sessions' ), array( 'zoom_meeting_id' => 'creating:' . time() ), array( 'id' => $s->id ) );
	ok( false === OYS_Zoom::has_meeting( OYS_Schedule::get( $s->id ) ), 'the marker is not a meeting' );
	// A marker left behind by a crash is taken over after a minute.
	$wpdb->update( OYS_Install::table( 'sessions' ), array( 'zoom_meeting_id' => 'creating:' . ( time() - 120 ) ), array( 'id' => $s->id ) );
	$res = OYS_Zoom::ensure_meeting( $s->id );
	ok( ! is_wp_error( $res ) && OYS_Zoom::has_meeting( $res ), 'stale marker taken over, meeting created' );
	OYS_Zoom::ensure_meeting( $s->id );
	eq( 1, zoom_calls( 'POST', '#/meetings$#' ), 'created once' );
} );

function sent_mails( callable $fn ) {
	$log = array();
	$cb  = function ( $to, $subject, $html ) use ( &$log ) { $log[] = array( 'to' => $to, 'subject' => $subject, 'html' => $html ); };
	add_action( 'oys_email_sent', $cb, 10, 3 );
	$fn();
	remove_action( 'oys_email_sent', $cb, 10 );
	return $log;
}

test( 'emails: edited texts with placeholders, and switched-off emails are not sent', function () {
	$u = make_user( 'Nora' );
	$s = make_session();
	OYS_Email_Templates::save( 'booking_confirmed', array( 'subject' => 'See you at {class}, {first_name}!', 'message' => "Hello {first_name}.\n\nSecond paragraph.", 'closing' => '', 'button' => '' ) );
	$log = sent_mails( fn() => OYS_Bookings::book_manual( $u, $s, 'comp', true ) );
	eq( 'See you at Hatha Flow, Nora!', $log[0]['subject'] ?? '', 'subject with placeholders' );
	ok( str_contains( $log[0]['html'], '<p>Hello Nora.</p><p>Second paragraph.</p>' ), 'message paragraphs' );
	ok( ! str_contains( $log[0]['html'], 'Manage booking' ), 'no button when its label is empty' );
	ok( str_contains( $log[0]['html'], 'Hatha Flow' ) && str_contains( $log[0]['html'], 'When' ), 'automatic class details kept' );
	OYS_Email_Templates::save( 'booking_confirmed', array( 'enabled' => 0 ) );
	$log = sent_mails( fn() => OYS_Bookings::book_manual( make_user(), make_session( array( 'in_hours' => 90 ) ), 'comp', true ) );
	eq( 0, count( array_filter( $log, fn( $m ) => ! str_starts_with( (string) $m['subject'], '[Studio]' ) ) ), 'switched off: not sent (the studio\'s own „New booking” aside)' );
	OYS_Email_Templates::reset( 'booking_confirmed' );
	eq( 'Booked: {class}, {date_short}', OYS_Email_Templates::get( 'booking_confirmed' )['subject'], 'reset brings back the original text' );
	ok( ! OYS_Email_Templates::get( 'booking_confirmed' )['enabled'], 'reset keeps it switched off' );
	OYS_Email_Templates::save( 'studio_cancellation', array( 'enabled' => 0 ) );
	ok( false === OYS_Emails::admin_notice( 'x', 'y', 'studio_cancellation' ), 'studio notice switched off' );
	[ $subject, $html ] = OYS_Emails::preview( 'reminder' );
	ok( str_starts_with( $subject, 'Reminder: ' . OYS_Emails::sample_vars()['class'] ) && str_contains( $html, 'See you soon' ), 'preview with sample details' );
	$next = OYS_Schedule::query( array( 'kind' => 'group', 'from' => oys_now(), 'status' => 'scheduled', 'limit' => 1 ) );
	ok( str_contains( $subject, $next ? oys_session_title( $next[0] ) : 'Hatha Flow' ), 'the preview uses the site\'s own next class, not a made-up one' );
	delete_option( OYS_Email_Templates::OPTION );
} );

test( 'reminders: two class reminders, online join link, pass about to expire', function () {
	global $wpdb;
	delete_option( OYS_Email_Templates::OPTION );
	OYS_Settings::update( array( 'reminder_hours' => 24, 'reminder2_hours' => 2, 'join_reminder_minutes' => 30, 'pass_expiry_days' => 7 ) );
	$b = OYS_Install::table( 'bookings' );
	$u = make_user( 'Rita' );
	$s = make_session( array( 'in_hours' => 20 ) );
	$id = OYS_Bookings::book_manual( $u, $s, 'comp', false, true, 'online' );
	$wpdb->update( $b, array( 'created_at' => oys_utc_plus( -3 * DAY_IN_SECONDS ) ), array( 'id' => $id ) );
	// Only count Rita's emails: the dev database may hold other classes with reminders due.
	$rita = fn( $log ) => array_filter( $log, fn( $m ) => get_userdata( $u )->user_email === $m['to'] );
	$log  = sent_mails( fn() => OYS_Cron::send_reminders() );
	eq( 1, count( array_filter( $rita( $log ), fn( $m ) => str_starts_with( $m['subject'], 'Reminder: Hatha Flow' ) ) ), 'first reminder sent' );
	eq( 0, count( $rita( sent_mails( fn() => OYS_Cron::send_reminders() ) ) ), 'not sent twice' );
	$wpdb->update( OYS_Install::table( 'sessions' ), array( 'starts_at' => oys_utc_plus( HOUR_IN_SECONDS ), 'ends_at' => oys_utc_plus( 2 * HOUR_IN_SECONDS ) ), array( 'id' => $s->id ) );
	eq( 1, count( $rita( sent_mails( fn() => OYS_Cron::send_reminders() ) ) ), 'second reminder on the day' );
	// Online: join link shortly before, to the customer and a guest with an email.
	OYS_Settings::update( array( 'zoom_auto' => 0 ) );
	OYS_Settings::update( array( 'join_reminder_minutes' => 180 ) );
	$on  = make_session( array( 'format' => 'online', 'price' => 600, 'online_url' => 'https://meet.example/live', 'in_hours' => 2 ) );
	OYS_Bookings::book_party( make_user(), $on, array( 'method' => 'comp', 'guests' => array( array( 'name' => 'Gia', 'email' => 'gia@example.test' ), array( 'name' => 'NoMail', 'email' => '' ) ), 'notify' => false ) );
	$log = sent_mails( fn() => OYS_Cron::send_join_reminders() );
	eq( 2, count( $log ), 'join link to the customer and the guest with an email' );
	ok( str_contains( $log[0]['html'], 'https://meet.example/live' ), 'email has the link' );
	eq( 0, count( sent_mails( fn() => OYS_Cron::send_join_reminders() ) ), 'join link sent once' );
	// Pass expiring.
	$p = OYS_Passes::grant( $u, array( 'credits' => 3, 'validity_days' => 5, 'name' => '5-class pass' ) );
	$wpdb->update( OYS_Install::table( 'passes' ), array( 'created_at' => oys_utc_plus( -60 * DAY_IN_SECONDS ) ), array( 'id' => $p ) );
	$log = sent_mails( fn() => OYS_Cron::send_pass_expiry() );
	eq( 1, count( array_filter( $log, fn( $m ) => str_contains( $m['subject'], '5-class pass expires' ) && str_contains( $m['html'], '3 classes' ) ) ), 'pass expiry reminder' );
	eq( 0, count( sent_mails( fn() => OYS_Cron::send_pass_expiry() ) ), 'once per pass' );
	OYS_Settings::update( array( 'reminder_hours' => 0 ) );
	$s2 = make_session( array( 'in_hours' => 10 ) );
	$id2 = OYS_Bookings::book_manual( make_user(), $s2, 'comp', false );
	$wpdb->update( $b, array( 'created_at' => oys_utc_plus( -3 * DAY_IN_SECONDS ) ), array( 'id' => $id2 ) );
	eq( 0, count( array_filter( sent_mails( fn() => OYS_Cron::send_reminders() ), fn( $m ) => str_contains( $m['subject'], (string) $s2->id ) ) ), 'reminder switched off' );
} );

function api( $method, $path, $body = null, $token = '' ) {
	$req = new WP_REST_Request( $method, '/oys/v1' . $path );
	if ( $token ) {
		$req->set_header( 'Authorization', 'Bearer ' . $token );
	}
	if ( null !== $body ) {
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( wp_json_encode( $body ) );
	}
	if ( str_contains( $path, '?' ) ) {
		parse_str( substr( $path, strpos( $path, '?' ) + 1 ), $q );
		$req->set_query_params( $q );
		$req->set_route( '/oys/v1' . substr( $path, 0, strpos( $path, '?' ) ) );
	}
	wp_set_current_user( 0 );
	$res = rest_do_request( $req );
	return array( $res->get_status(), $res->get_data() );
}

test( 'app api: login, token, me, logout', function () {
	$u    = make_user( 'Ivy' );
	$user = get_userdata( $u );
	[ $code ] = api( 'POST', '/app/login', array( 'email' => $user->user_email, 'password' => 'wrong' ) );
	eq( 401, $code, 'wrong password refused' );
	[ $code, $data ] = api( 'POST', '/app/login', array( 'email' => $user->user_email, 'password' => 'x-12345678', 'device' => 'iPhone' ) );
	eq( 200, $code, 'logged in' );
	ok( preg_match( '/^' . $u . '\.[A-Za-z0-9]{40}$/', $data['token'] ), 'token shape' );
	eq( 'Ivy', $data['me']['user']['first_name'], 'profile in the login answer' );
	$tok = $data['token'];
	[ $code, $me ] = api( 'GET', '/app/me', null, $tok );
	eq( 200, $code, 'me with the token' );
	ok( ! str_contains( wp_json_encode( get_user_meta( $u, OYS_App_API::META, true ) ), explode( '.', $tok )[1] ), 'only a hash of the token is stored' );
	[ $code ] = api( 'GET', '/app/me', null, $u . '.' . str_repeat( 'a', 40 ) );
	eq( 401, $code, 'forged token refused' );
	[ $code ] = api( 'GET', '/app/me' );
	eq( 401, $code, 'no token refused' );
	api( 'POST', '/app/logout', array(), $tok );
	[ $code ] = api( 'GET', '/app/me', null, $tok );
	eq( 401, $code, 'logged out token no longer works' );
} );

test( 'app api: schedule, book with a pass, card checkout, cancel, waiver', function () {
	$u   = make_user( 'Joy' );
	$tok = OYS_App_API::issue_token( $u, 'test' );
	$s   = make_session( array( 'in_hours' => 30 ) );
	OYS_Passes::grant( $u, array( 'credits' => 3 ) );
	[ , $sched ] = api( 'GET', '/app/schedule?days=5', null, $tok );
	ok( in_array( (int) $s->id, array_column( $sched['sessions'], 'id' ), true ), 'class in the schedule' );
	[ , $detail ] = api( 'GET', '/app/sessions/' . $s->id, null, $tok );
	eq( array( 'credit', 'card', 'door' ), array_column( $detail['options'], 'method' ), 'pass, card and pay at the studio offered' );
	[ $code, $res ] = api( 'POST', '/app/sessions/' . $s->id . '/book', array( 'method' => 'credit', 'guests' => array( array( 'name' => 'Kim', 'email' => '' ) ) ), $tok );
	eq( 200, $code, 'booked' );
	eq( 'booked', $res['status'], 'status booked' );
	eq( array( 'Kim' ), $res['session']['my_booking']['guests'], 'guest on the booking' );
	eq( 1, OYS_Passes::balance( $u, 'class' ), 'two classes used' );
	[ $code ] = api( 'POST', '/app/sessions/' . $s->id . '/book', array( 'method' => 'credit' ), $tok );
	eq( 409, $code, 'cannot book twice' );
	[ , $list ] = api( 'GET', '/app/bookings', null, $tok );
	eq( (int) $s->id, (int) $list['bookings'][0]['id'], 'in my bookings' );
	$bid = $list['bookings'][0]['booking']['id'];
	[ $code ] = api( 'POST', '/app/bookings/' . $bid . '/cancel', array(), OYS_App_API::issue_token( make_user(), 'x' ) );
	eq( 404, $code, "someone else's booking can't be cancelled" );
	[ $code, $c ] = api( 'POST', '/app/bookings/' . $bid . '/cancel', array(), $tok );
	eq( 'returned', $c['outcome'], 'cancelled, classes back' );
	eq( 3, OYS_Passes::balance( $u, 'class' ), 'pass restored' );
	// Card: a Stripe Checkout URL, the seat is held, the return page knows it's the app.
	$GLOBALS['stripe_calls'] = array();
	$s2 = make_session( array( 'in_hours' => 40 ) );
	[ $code, $co ] = api( 'POST', '/app/sessions/' . $s2->id . '/book', array( 'method' => 'card' ), $tok );
	eq( 'checkout', $co['status'] ?? '', 'card returns a checkout' );
	ok( str_starts_with( $co['url'], 'https://' ), 'checkout url' );
	eq( 1, seats( $s2 ), 'seat held while paying' );
	$call = array_values( array_filter( $GLOBALS['stripe_calls'], fn( $c ) => '/v1/checkout/sessions' === $c[1] ) )[0];
	ok( str_contains( $call[2]['success_url'], 'app=1' ), 'return page knows it came from the app' );
	// Waiver: a new version must be accepted in the app.
	OYS_Settings::update( array( 'waiver_version' => 'v-test' ) );
	[ $code, $w ] = api( 'POST', '/app/sessions/' . $s->id . '/book', array( 'method' => 'credit' ), $tok );
	eq( 409, $code, 'waiver needed' );
	eq( 'oys_waiver', $w['code'], 'waiver error code' );
	[ $code ] = api( 'POST', '/app/sessions/' . $s->id . '/book', array( 'method' => 'credit', 'accept_waiver' => true ), $tok );
	eq( 200, $code, 'booked after accepting' );
	OYS_Settings::update( array( 'waiver_version' => '2026-09' ) );
} );

test( 'app api: hybrid online booking and the join link', function () {
	OYS_Settings::update( array( 'zoom_auto' => 0 ) );
	$u   = make_user( 'Liv' );
	$tok = OYS_App_API::issue_token( $u, 'test' );
	$far = make_session( array( 'format' => 'hybrid', 'online_price' => 600, 'online_url' => 'https://meet.example/h', 'in_hours' => 30 ) );
	[ , $d ] = api( 'GET', '/app/sessions/' . $far->id . '?mode=online', null, $tok );
	eq( 'online', $d['mode'], 'online mode' );
	eq( 600, $d['price_cents'], 'online ticket price' );
	[ $code ] = api( 'POST', '/app/sessions/' . $far->id . '/book', array( 'method' => 'free', 'mode' => 'online' ), $tok );
	eq( 400, $code, 'paid class cannot be booked as free' );
	OYS_Passes::grant( $u, array( 'credits' => 1 ) );
	[ , $r ] = api( 'POST', '/app/sessions/' . $far->id . '/book', array( 'method' => 'credit', 'mode' => 'online' ), $tok );
	eq( 'online', $r['session']['my_booking']['mode'], 'booked online' );
	eq( '', $r['session']['my_booking']['join_url'], 'link not shown a day ahead' );
	$soon = make_session( array( 'format' => 'online', 'price' => 0, 'online_url' => 'https://meet.example/soon', 'in_hours' => 0.9 ) );
	global $wpdb;
	$wpdb->update( OYS_Install::table( 'sessions' ), array( 'starts_at' => oys_utc_plus( 50 * MINUTE_IN_SECONDS ), 'ends_at' => oys_utc_plus( 110 * MINUTE_IN_SECONDS ) ), array( 'id' => $soon->id ) );
	OYS_Bookings::book_manual( $u, $soon->id, 'comp', false, true );
	[ , $list ] = api( 'GET', '/app/bookings', null, $tok );
	$item = array_values( array_filter( $list['bookings'], fn( $b ) => (int) $b['id'] === (int) $soon->id ) )[0];
	eq( 'https://meet.example/soon', $item['booking']['join_url'], 'join link within the hour' );
} );

test( 'app api: login lock applies to the app too', function () {
	$u = get_userdata( make_user() );
	for ( $i = 0; $i < OYS_Security::MAX_LOGIN_FAILS; $i++ ) {
		api( 'POST', '/app/login', array( 'email' => $u->user_email, 'password' => 'nope' ) );
	}
	[ $code, $d ] = api( 'POST', '/app/login', array( 'email' => $u->user_email, 'password' => 'x-12345678' ) );
	eq( 429, $code, 'locked after repeated failures' );
	eq( 'oys_locked', $d['code'], 'locked code' );
} );

/* ---------- Round 1: pay at the studio, donations, messages, private first session ---------- */

test( 'pay at the studio: book, guests, due amount, marked paid', function () {
	OYS_Settings::update( array( 'pay_later' => 'all', 'pay_later_max_no_shows' => 2 ) );
	$u  = make_user( 'Dora' );
	$s  = make_session( array( 'price' => 2500 ) );
	$id = OYS_Bookings::book_party( $u, $s, array( 'method' => 'door', 'guests' => guests( 'Gus' ), 'notify' => false ) );
	ok( is_int( $id ), 'booked to pay at the studio' );
	$b = OYS_Bookings::get( $id );
	eq( 'door', $b->paid_with, 'paid with: at the studio' );
	eq( 2500, (int) $b->due_cents, 'owes the drop-in price' );
	eq( 2, seats( $s ), 'two seats taken (with the guest)' );
	eq( 5000, OYS_Bookings::due_at_studio( $s->id ), 'to collect: two people' );
	ok( OYS_Bookings::collect( $id, 'cash' ), 'marked paid' );
	$b = OYS_Bookings::get( $id );
	eq( 'cash', $b->collected_with, 'collected in cash' );
	eq( 'attended', $b->status, 'paying at the studio means they came' );
	eq( 2500, OYS_Bookings::due_at_studio( $s->id ), 'the guest still to pay' );
	// Cancelling on time gives nothing back: nothing was paid.
	$s2  = make_session( array( 'price' => 2500 ) );
	$id2 = OYS_Bookings::book_party( $u, $s2, array( 'method' => 'door', 'notify' => false ) );
	eq( 'none', OYS_Bookings::cancel( $id2, array( 'notify' => false ) ), 'cancel: nothing to return' );
	eq( 0, OYS_Passes::balance( $u, 'class' ), 'no credit created' );
	eq( 0, seats( $s2 ), 'seat released' );
} );

test( 'pay at the studio: rules (off, online, private, first class, missed classes)', function () {
	$u  = make_user( 'Mia' );
	$s  = make_session( array( 'price' => 2500 ) );
	OYS_Settings::update( array( 'pay_later' => 'off' ) );
	ok( is_wp_error( OYS_Bookings::pay_later_allowed( $u, $s ) ), 'off in settings' );
	OYS_Settings::update( array( 'pay_later' => 'all', 'pay_later_max_no_shows' => 2 ) );
	ok( true === OYS_Bookings::pay_later_allowed( $u, $s ), 'on for everyone' );
	ok( is_wp_error( OYS_Bookings::pay_later_allowed( $u, make_session( array( 'pay_later' => 0 ) ) ) ), 'off for this class' );
	ok( is_wp_error( OYS_Bookings::pay_later_allowed( $u, make_session( array( 'format' => 'online', 'price' => 600 ) ) ) ), 'not for online classes' );
	$hy = make_session( array( 'format' => 'hybrid', 'online_price' => 600 ) );
	ok( true === OYS_Bookings::pay_later_allowed( $u, $hy, 'studio' ) && is_wp_error( OYS_Bookings::pay_later_allowed( $u, $hy, 'online' ) ), 'hybrid: in the studio only' );
	ok( is_wp_error( OYS_Bookings::pay_later_allowed( $u, make_session( array( 'kind' => 'private', 'capacity' => 1 ) ) ) ), 'not for private sessions' );
	ok( is_wp_error( OYS_Bookings::pay_later_allowed( $u, make_session( array( 'price' => 0 ) ) ) ), 'free class: nothing to pay' );
	ok( is_wp_error( OYS_Bookings::book_party( $u, make_session( array( 'pay_later' => 0 ) ), array( 'method' => 'door', 'notify' => false ) ) ), 'booking refused when not allowed' );
	// Two missed unpaid classes: pay in advance from then on.
	foreach ( array( 1, 2 ) as $i ) {
		$id = OYS_Bookings::book_party( $u, make_session( array( 'price' => 2500 ) ), array( 'method' => 'door', 'notify' => false ) );
		OYS_Bookings::set_attendance( $id, 'no_show' );
	}
	eq( 2, OYS_Bookings::pay_later_no_shows( $u ), 'two missed' );
	$e = OYS_Bookings::pay_later_allowed( $u, $s );
	ok( is_wp_error( $e ) && 'oys_pay_later_blocked' === $e->get_error_code(), 'blocked after two missed classes' );
	update_user_meta( $u, 'oys_pay_later_reset', gmdate( 'Y-m-d H:i:s', time() + 1 ) );
	ok( true === OYS_Bookings::pay_later_allowed( $u, $s ), 'allowed again after the studio resets it' );
	// First class only.
	OYS_Settings::update( array( 'pay_later' => 'first' ) );
	$new = make_user( 'Nora' );
	ok( true === OYS_Bookings::pay_later_allowed( $new, $s ), 'first class: allowed' );
	OYS_Bookings::book_manual( $new, make_session(), 'comp', false );
	ok( is_wp_error( OYS_Bookings::pay_later_allowed( $new, $s ) ), 'after the first class: pay in advance' );
	OYS_Settings::update( array( 'pay_later' => 'all' ) );
} );

test( 'donations: amount per person, minimum, pay at the studio, app booking', function () {
	OYS_Settings::update( array( 'pay_later' => 'all', 'donation_min_cents' => 500, 'donation_suggestions' => '5,10,15,20' ) );
	$u   = make_user( 'Dana' );
	$tok = OYS_App_API::issue_token( $u );
	$s   = make_session( array( 'pricing' => 'donation', 'price' => 1000, 'credits_allowed' => 0 ) );
	eq( 'By donation', oys_price_label( $s ), 'timetable label' );
	eq( array( 500, 1000, 1500, 2000 ), oys_donation_amounts(), 'suggested amounts' );
	[ , $d ] = api( 'GET', '/app/sessions/' . $s->id, null, $tok );
	eq( 500, $d['donation']['min_cents'], 'app: minimum' );
	eq( 1000, $d['donation']['suggested_cents'], 'app: suggestion' );
	eq( array( 'card', 'door' ), array_column( $d['options'], 'method' ), 'app: give by card or at the studio' );
	[ $code, $e ] = api( 'POST', '/app/sessions/' . $s->id . '/book', array( 'method' => 'card', 'mode' => 'studio', 'amount_cents' => 300, 'accept_waiver' => true ), $tok );
	eq( 400, $code, 'below the minimum refused' );
	[ $code, $r ] = api( 'POST', '/app/sessions/' . $s->id . '/book', array( 'method' => 'card', 'mode' => 'studio', 'amount_cents' => 1500, 'guests' => array( array( 'name' => 'Pal' ) ), 'accept_waiver' => true ), $tok );
	eq( 'checkout', $r['status'], 'card: goes to Stripe' );
	eq( 3000, (int) OYS_Orders::get( $r['order_id'] )->amount_cents, 'order: chosen amount × 2 people' );
	OYS_Orders::mark_unpaid( $r['order_id'], 'expired' );
	[ , $r ] = api( 'POST', '/app/sessions/' . $s->id . '/book', array( 'method' => 'door', 'mode' => 'studio', 'amount_cents' => 1200 ), $tok );
	eq( 'booked', $r['status'], 'give at the studio: booked' );
	eq( 1200, $r['session']['my_booking']['due_cents'], 'app shows what to give at the studio' );
	eq( 1200, OYS_Bookings::due_at_studio( $s->id ), 'roster: to collect' );
} );

test( 'messages: everyone booked, guests with an email, waitlist, log', function () {
	$s = make_session( array( 'capacity' => 2 ) );
	$a = make_user( 'Ann' );
	OYS_Bookings::book_party( $a, $s, array( 'method' => 'comp', 'guests' => array( array( 'name' => 'Gia', 'email' => 'gia@example.test' ) ), 'notify' => false ) );
	$w = make_user( 'Wes' );
	OYS_Bookings::join_waitlist( $w, $s->id );
	ok( is_wp_error( OYS_Messages::send_to_session( $s->id, 'Hi', '' ) ), 'empty message refused' );
	$log = sent_mails( function () use ( $s, &$n ) { $n = OYS_Messages::send_to_session( $s->id, 'About {class}', "Hi {first_name},\n\nbring a blanket." ); } );
	eq( 2, $n, 'the customer and the guest with an email' );
	eq( 'About Hatha Flow', $log[0]['subject'], 'placeholders in the subject' );
	ok( str_contains( $log[0]['html'], 'Hi Ann' ) && str_contains( $log[1]['html'], 'Hi Gia' ), 'each person by name' );
	eq( 3, OYS_Messages::send_to_session( $s->id, 'Change', 'Room 2 today.', array( 'waitlist' => true ) ), 'with the waitlist' );
	eq( 2, OYS_Messages::send_to_session( $s->id, 'Just bookers', 'x', array( 'guests' => false, 'waitlist' => true ) ) - 0, 'without guests' );
	eq( 3, count( OYS_Messages::for_session( $s->id ) ), 'messages are kept for the roster' );
	eq( 0, count( OYS_Messages::recipients( make_session()->id ) ), 'nobody booked, nobody to write to' );
} );

test( 'private: first session gets extra time, note in the offer', function () {
	global $wpdb;
	$u = make_user( 'Pia' );
	$wpdb->insert( OYS_Install::table( 'private_requests' ), array( 'user_id' => $u, 'duration_min' => 60, 'location_type' => 'home', 'preferred' => 'mornings', 'status' => 'new', 'created_at' => oys_now() ) );
	$r = (int) $wpdb->insert_id;
	ok( OYS_Privates::is_first( $u, $r ), 'first private session' );
	$log = sent_mails( function () use ( $r, &$sid ) { $sid = OYS_Privates::offer( $r, wp_date( 'Y-m-d', time() + 3 * DAY_IN_SECONDS ) . 'T10:00', 60, 9500, 'Home', '', '', 15 ); } );
	$s = OYS_Schedule::get( $sid );
	eq( 75, ( oys_ts( $s->ends_at ) - oys_ts( $s->starts_at ) ) / 60, '60 minutes + 15 blocked' );
	eq( 9500, (int) $s->price_cents, 'price unchanged' );
	ok( str_contains( $s->note, '15 extra minutes' ), 'note on the session' );
	ok( str_contains( $log[0]['html'], 'extra minutes to talk through your goals' ), 'the offer email explains it' );
	OYS_Privates::mark_paid( $r, 0 );
	ok( ! OYS_Privates::is_first( $u ), 'not first any more' );
} );

test( 'one-to-one services: their own credits, alone or with a friend; a single as a gift is one credit', function () {
	global $wpdb;
	$products = get_option( OYS_Products::OPTION );
	$services = get_option( OYS_Services::OPTION );
	try {
		update_option( OYS_Services::OPTION, array(
			'prenatal'   => array( 'label' => 'Prenatal', 'class' => 'kismamatorna', 'duration' => 60, 'duo' => 1, 'sort' => 1 ),
			'relax'      => array( 'label' => 'Relaxation', 'class' => 'relaxacio', 'duration' => 30, 'duo' => 0, 'sort' => 2 ),
		) );
		update_option( OYS_Products::OPTION, array_merge( (array) $products, array(
			'pn-1'  => array( 'name' => 'Prenatal 1', 'kind' => 'private_single', 'service' => 'prenatal', 'people' => 1, 'credits' => 1, 'validity_days' => 0, 'price_cents' => 5000, 'giftable' => 1, 'active' => 1, 'duration_min' => 60 ),
			'pn-2'  => array( 'name' => 'Prenatal 1, two', 'kind' => 'private_single', 'service' => 'prenatal', 'people' => 2, 'credits' => 1, 'validity_days' => 0, 'price_cents' => 8000, 'giftable' => 1, 'active' => 1, 'duration_min' => 60 ),
			'pn-5'  => array( 'name' => 'Prenatal 5', 'kind' => 'private_pack', 'service' => 'prenatal', 'credits' => 5, 'validity_days' => 0, 'price_cents' => 22000, 'active' => 1, 'duration_min' => 60 ),
			'pn-d5' => array( 'name' => 'Prenatal 5, two', 'kind' => 'prenatal_duo_pack', 'credits' => 5, 'validity_days' => 0, 'price_cents' => 36000, 'active' => 1, 'duration_min' => 60 ),
			'rx-1'  => array( 'name' => 'Relax 1', 'kind' => 'private_single', 'service' => 'relax', 'credits' => 1, 'validity_days' => 0, 'price_cents' => 2000, 'active' => 1, 'duration_min' => 30 ),
		) ) );
		eq( array( 'prenatal', 'relax' ), array_keys( OYS_Services::offered() ), 'the services on offer' );
		eq( 5000, OYS_Services::price( 'prenatal' ), 'price alone' );
		eq( 8000, OYS_Services::price( 'prenatal', 2 ), 'price with a friend' );
		$legacy = OYS_Products::get( 'pn-d5' );
		ok( 'private_pack' === $legacy['kind'] && 'prenatal' === $legacy['service'] && 2 === $legacy['people'], '1.5.0 prenatal_duo_pack is read as a prenatal pack for two' );
		ok( isset( OYS_Products::purchasable()['pn-5'] ) && ! isset( OYS_Products::purchasable()['pn-1'] ), 'packs are bought, singles are booked by request' );
		$prices = OYS_Frontend::sc_pricing( array() );
		ok( str_contains( $prices, 'per session, 30 minutes' ) && str_contains( $prices, 'topic=relax' ), 'a 30-minute session of a service has its own card on the price list' );
		$u = make_user( 'Mia' );
		foreach ( array( array( 'prenatal', 1, 60, 'kismamatorna', 'prenatal' ), array( 'relax', 1, 30, 'relaxacio', 'relax' ), array( 'prenatal', 2, 60, 'kismamatorna-duo', 'prenatal_duo' ) ) as $n => [ $topic, $people, $dur, $slug, $kind ] ) {
			$wpdb->insert( OYS_Install::table( 'private_requests' ), array( 'user_id' => $u, 'topic' => $topic, 'duration_min' => $dur, 'people' => $people, 'location_type' => 'online', 'preferred' => 'mornings', 'status' => 'new', 'created_at' => oys_now() ) );
			$s = OYS_Schedule::get( OYS_Privates::offer( (int) $wpdb->insert_id, wp_date( 'Y-m-d', time() + ( 3 + $n ) * DAY_IN_SECONDS ) . 'T10:00', $dur, 5000, '', 'https://meet.example/x' ) );
			eq( $slug, $s->class_slug, "$topic for $people: its class" );
			eq( $kind, OYS_Bookings::credit_kind( $s ), "$topic for $people: paid with $kind credits" );
			eq( 1, (int) $s->credits_allowed, "$topic: a credit covers the service's own length" );
		}
		OYS_Passes::grant( $u, array( 'product_id' => 'p5', 'name' => 'P5', 'kind' => 'private', 'credits' => 5, 'validity_days' => 0 ) );
		eq( 0, OYS_Passes::available_for( $u, $s ), 'private yoga credits do not pay for a prenatal session' );
		OYS_Passes::grant_product( $u, OYS_Products::get( 'pn-d5' ) );
		eq( 5, OYS_Passes::available_for( $u, $s ), 'the friend pack pays for the session for two' );
		$g = OYS_Passes::get( OYS_Passes::grant_product( $u, OYS_Products::get( 'pn-2' ), 0, 'gift' ) );
		ok( 'prenatal_duo' === $g->kind && 1 === (int) $g->credits_total, 'a single for two, as a gift: one session for the two' );
		ok( isset( OYS_Passes::kinds()['relax'] ) && isset( OYS_Passes::kinds()['prenatal_duo'] ), 'the services have their own credit kinds' );
	} finally {
		update_option( OYS_Products::OPTION, $products );
		false === $services ? delete_option( OYS_Services::OPTION ) : update_option( OYS_Services::OPTION, $services );
	}
} );

test( 'one-to-one in two lengths (60 / 90 minutes): own credits, own cards, the price list switches (Olivia, 13 Nov)', function () {
	global $wpdb;
	$products = get_option( OYS_Products::OPTION );
	$services = get_option( OYS_Services::OPTION );
	try {
		update_option( OYS_Services::OPTION, array(
			'yoga1' => array( 'label' => 'One-to-one yoga', 'class' => 'egyeni', 'duration' => 60, 'durations' => '60,90', 'duo' => 0, 'sort' => 1 ),
			'pn'    => array( 'label' => 'Prenatal', 'class' => 'kismama', 'duration' => 60, 'duo' => 1, 'sort' => 2 ),
		) );
		$p = fn( $kind, $svc, $min, $price, $people = 1 ) => array( 'name' => "$svc $kind $min $people", 'kind' => $kind, 'service' => $svc, 'people' => $people, 'credits' => 'private_pack' === $kind ? 5 : 1, 'validity_days' => 'private_pack' === $kind ? 42 : 365, 'price_cents' => $price, 'features' => "One-to-one\nPlanned for you", 'giftable' => 1, 'active' => 1, 'duration_min' => $min );
		update_option( OYS_Products::OPTION, array(
			'y60-1' => $p( 'private_single', 'yoga1', 60, 500000 ), 'y60-5' => $p( 'private_pack', 'yoga1', 60, 2200000 ),
			'y90-1' => $p( 'private_single', 'yoga1', 90, 700000 ), 'y90-5' => $p( 'private_pack', 'yoga1', 90, 3000000 ),
			'pn-1'  => $p( 'private_single', 'pn', 60, 500000 ), 'pn-2' => $p( 'private_single', 'pn', 60, 800000, 2 ),
			'pn-5'  => $p( 'private_pack', 'pn', 60, 2200000 ), 'pn-d5' => $p( 'private_pack', 'pn', 60, 3600000, 2 ),
		) );
		eq( array( 60, 90 ), OYS_Services::lengths( 'yoga1' ), 'the service is sold in 60 and 90 minutes' );
		eq( 700000, OYS_Services::price( 'yoga1', 1, 90 ), '90 minutes: its own price' );
		eq( 500000, OYS_Services::price( 'yoga1' ), 'the first length is the default' );
		eq( 'yoga1', OYS_Products::credit_kind( OYS_Products::get( 'y60-5' ) ), 'the 60-minute pass: the service credits' );
		eq( 'yoga1_90', OYS_Products::credit_kind( OYS_Products::get( 'y90-5' ) ), 'the 90-minute pass: credits of its own' );
		ok( isset( OYS_Passes::kinds()['yoga1_90'] ), 'the 90-minute credits are a kind of their own' );
		$u = make_user( 'Lena' );
		$wpdb->insert( OYS_Install::table( 'private_requests' ), array( 'user_id' => $u, 'topic' => 'yoga1', 'duration_min' => 90, 'people' => 1, 'location_type' => 'online', 'preferred' => 'evenings', 'status' => 'new', 'created_at' => oys_now() ) );
		$s = OYS_Schedule::get( OYS_Privates::offer( (int) $wpdb->insert_id, wp_date( 'Y-m-d', time() + 4 * DAY_IN_SECONDS ) . 'T10:00', 90, 700000, '', 'https://meet.example/y' ) );
		eq( 1, (int) $s->credits_allowed, 'a 90-minute session can be paid with a pass' );
		eq( 'yoga1_90', OYS_Bookings::credit_kind( $s ), 'with the 90-minute credits' );
		OYS_Passes::grant_product( $u, OYS_Products::get( 'y60-5' ) );
		eq( 0, OYS_Passes::available_for( $u, $s ), 'a 60-minute pass does not pay for 90 minutes' );
		$p90 = OYS_Passes::get( OYS_Passes::grant_product( $u, OYS_Products::get( 'y90-5' ) ) );
		eq( 5, OYS_Passes::available_for( $u, $s ), 'the 90-minute pass does' );
		// the studio cancels the private session: the 90-minute pass runs a week longer (as the group passes)
		OYS_Bookings::book_party( $u, $s, array( 'method' => 'credit', 'notify' => false ) );
		OYS_Schedule::cancel_session( $s->id, 'test' );
		eq( oys_ts( $p90->expires_at ) + 7 * DAY_IN_SECONDS, oys_ts( OYS_Passes::get( $p90->id )->expires_at ), 'studio cancels a private session: the pass is valid 7 days longer' );

		add_filter( 'oys_price_gift_line', '__return_true' );
		$html = OYS_Frontend::sc_pricing( array() );
		remove_filter( 'oys_price_gift_line', '__return_true' );
		ok( str_contains( $html, 'data-oys-variants' ) && str_contains( $html, 'data-len="60"' ) && str_contains( $html, 'data-len="90"' ), 'a length switch for the service in two lengths' );
		ok( 1 === substr_count( $html, 'Cheaper as a pair' ), '„Cheaper as a pair” only where there is a price for two' );
		ok( str_contains( $html, 'each</small>' ) && str_contains( $html, 'class="price__each"' ), 'the pair switch and cards say what it costs each (Olivia, 14 Nov)' );
		ok( str_contains( $html, '5 sessions × 90 minutes' ), 'the pass: 5 sessions × 90 minutes' );
		ok( str_contains( $html, 'per session, 60 minutes, for the two of you' ), 'the single for two' );
		ok( str_contains( $html, 'length=90' ), 'the 90-minute single asks for a 90-minute time' );
		ok( str_contains( $html, 'class="price__gift"' ), 'the gift card as its own line' );
		eq( 4, preg_match_all( '/data-len="60" data-people="1" data-on/', $html ), 'first shown: the 60-minute single and pass, alone' );
		ok( str_contains( OYS_Frontend::sc_private_box(), 'One-to-one yoga' ) && str_contains( OYS_Frontend::sc_private_box(), 'tab=private' ), 'the one-to-one box lists the services and asks for a time' );
		$form = OYS_I18n::with( 'en', function () {
			$_GET['topic'] = 'yoga1';
			$_GET['length'] = '90';
			$m = new ReflectionMethod( 'OYS_Frontend', 'private_form' );
			$m->setAccessible( true );
			$out = $m->invoke( null );
			unset( $_GET['topic'], $_GET['length'] );
			return $out;
		} );
		ok( str_contains( $form, 'data-lengths="60,90"' ) && str_contains( $form, 'id="oys-pr-length"' ) && str_contains( $form, '<option value="90" selected' ), 'the request form asks for the length, 90 minutes chosen' );
		ok( str_contains( $form, '<fieldset class="oys-topics" id="oys-pr-topic"><legend>What would you like?</legend>' ) && str_contains( $form, '<label class="oys-topic"><input type="radio" name="topic" value="yoga1" checked=\'checked\' data-lengths="60,90" data-duo="0"><span>One-to-one yoga</span></label>' ) && str_contains( $form, 'value="pn" data-lengths="60" data-duo="1">' ) && ! str_contains( $form, '<select name="topic"' ), 'the class to ask for: cards to tap, the chosen one marked (Olívia, 19 Nov: „itt ez lehetne picit szebb?”)' );
		ok( str_contains( $form, '<li data-topic="yoga1"><b>One-to-one yoga</b>' ) && str_contains( $form, '<li data-topic="pn"><b>Prenatal</b>' ), '… each class\'s prices marked, so only the chosen one\'s show under the cards' );
	} finally {
		update_option( OYS_Products::OPTION, $products );
		false === $services ? delete_option( OYS_Services::OPTION ) : update_option( OYS_Services::OPTION, $services );
	}
} );

test( 'Olívia 19 Nov: the calendar shows only the day she taps, opens like on the booking page (prices, the group class page), the missed-class sentence on the cancellation notes, Home in the phone menu', function () {
	$s = make_session( array( 'format' => 'online', 'online_capacity' => 10, 'in_hours' => 24 * 2 ) );
	$cal = OYS_Frontend::sc_calendar( array() );
	ok( str_contains( $cal, '<p class="oys-cal__pick">' ) && (bool) preg_match( '#class="oys-cal__day[^"]*has-class[^"]*"[^>]*data-day="[^"]+"[^>]* tabindex="0"#', $cal ), 'calendar: a hint until a day is chosen, the days with a class can be chosen with the keyboard too' );
	$css = (string) file_get_contents( OYS_DIR . 'assets/oys.css' );
	$js  = (string) file_get_contents( OYS_DIR . 'assets/oys.js' );
	ok( str_contains( $css, '.oys-cal.is-paged .oys-cal__list .oys-cal__item:not(.is-hl) { display: none; }' ) && str_contains( $js, "m.classList.add('has-pick');" ) && str_contains( $js, "e.key !== 'Enter'" ), '… under it only the chosen day\'s classes („csak amit kiválasztok a naptárban”), not every class again' );
	ok( str_contains( OYS_Frontend::more_calendar( array( 'class' => 'zzz-none' ) ), 'No group classes this month.' ) || ! str_contains( OYS_Frontend::more_calendar( array( 'class' => 'zzz-none' ) ), 'oys-cal__item' ), '„More classes in the calendar” on a class page: that class\'s calendar' );
	OYS_Schedule::cancel_session( $s->id, 'test' );
	update_option( 'oy_edition', 'hu-online' );
	$keep_cp = OYS_Settings::get( 'cancel_policy' );
	OYS_Settings::update( array( 'cancel_policy' => 'A csoportos órát 12 órával előtte lemondhatod. A később lemondott óra elhasználódik. Az egyéni órát 24 órával előtte lehet áttenni.' ) );
	$sched = do_shortcode( '[oy_schedule]' );
	$note  = oy_cancel_note( '', 'group' );
	$all   = oy_cancel_note();
	$priv  = oy_cancel_note( '', 'private' );
	OYS_Settings::update( array( 'cancel_policy' => $keep_cp ) );
	$menu  = oy_menu( true );
	$top   = oy_menu( false );
	update_option( 'oy_edition', 'fort-myers' );
	ok( str_contains( $sched, '<details class="oys-more-cal" id="naptar">' ) && ! str_contains( $sched, 'oj-cal-wrap' ) && ! str_contains( $sched, 'class="oj-policy' ) && str_contains( $sched, 'oj-replay' ), 'prices page: the calendar opens like on the booking page (the home page\'s button opens it), no cancellation note under the replay line' );
	ok( str_contains( $note, 'watch it again for a week and join the conversation afterwards' ) && str_contains( $all, 'afterwards.<br>' ) && ! str_contains( $priv, 'watch it again' ), 'cancellation notes: a paid but missed group class can still be watched and talked about (not on the one-to-one note)' );
	ok( (bool) preg_match( '#^<ul[^>]*><li class="menu-item menu-item--home[^"]*"><a href="' . preg_quote( home_url( '/' ), '#' ) . '"[^>]*>Home</a></li>#', $menu ) && ! str_contains( $top, 'menu-item--home' ), 'the phone menu starts with the home page („Mobilon nem tudok a menüből a főoldalra menni”); the wide menu stays as it was' );
	require_once get_template_directory() . '/inc/demo-import.php';
	$faq = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => 'Mi a lemondási szabály?', 'post_content' => '<p>A csoportos órát 12 órával előtte lemondhatod. Az egyéni órát 24 órával előtte lehet áttenni.</p>' ) );
	update_option( 'oy_edition', 'hu-online' );
	$nrev = get_option( 'oy_noshow_rev' );
	delete_option( 'oy_noshow_rev' );
	$nl  = oy_migrate_noshow_1119();
	$nl2 = oy_migrate_noshow_1119();
	update_option( 'oy_edition', 'fort-myers' );
	$fc = get_post( $faq )->post_content;
	wp_delete_post( $faq, true );
	false === $nrev ? delete_option( 'oy_noshow_rev' ) : update_option( 'oy_noshow_rev', $nrev );
	ok( $nl && ! $nl2 && str_contains( $fc, 'előtte lemondhatod. If you paid for the group class but cannot be there, you can still watch it again for a week and join the conversation afterwards. Az egyéni órát' ), 'the FAQ answer gets the sentence before the one-to-one rule, once' );
	// Áron, 7 December: „tedd bele a gyikbe, hogy férfiak is jöhetnek?” – once, after „Mennyire nehezek…”, the ones after it one down
	$fa  = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => 'Mennyire nehezek a csoportos jóga órák?', 'post_content' => '<p>x</p>', 'menu_order' => 3 ) );
	$fb  = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => 'Mit kell előkészítenem az órára?', 'post_content' => '<p>y</p>', 'menu_order' => 4 ) );
	update_option( 'oy_edition', 'hu-online' );
	$mrev = get_option( 'oy_faq_men_rev' );
	delete_option( 'oy_faq_men_rev' );
	$m1 = oy_migrate_faq_men_1207();
	delete_option( 'oy_faq_men_rev' );
	$m2 = oy_migrate_faq_men_1207();
	update_option( 'oy_edition', 'fort-myers' );
	$men = get_posts( array( 'post_type' => 'oy_faq', 'post_status' => 'any', 'numberposts' => -1, 'title' => OY_1207_MEN_Q ) );
	$mt  = $men ? wp_strip_all_tags( $men[0]->post_content ) : '';
	ok( 1 === count( $m1 ) && ! $m2 && 1 === count( $men ) && 4 === (int) $men[0]->menu_order && 5 === (int) get_post_field( 'menu_order', $fb ) && 3 === (int) get_post_field( 'menu_order', $fa ), 'FAQ „Férfiak is jöhetnek az óráidra?”: added once, right after „Mennyire nehezek…”, the next one moves down (Áron, 7 December)' );
	ok( str_starts_with( $mt, 'Igen, sőt! A kismamatornán kívül bármelyik órámra' ) && str_contains( $mt, 'Személyesen is sok férfi járt hozzám jógázni.' ) && str_contains( $mt, 'Patandzsali' ) && str_contains( $mt, 'Szvátmárama' ) && str_contains( $mt, 'az első jógi, az Ádijógi maga Síva volt' ), '… the answer: any class but the prenatal one, men came to her in person, why it is good for men, the origin of yoga at the end' );
	foreach ( array_merge( array( $fa, $fb ), wp_list_pluck( $men, 'ID' ) ) as $x ) {
		wp_delete_post( $x, true );
	}
	false === $mrev ? delete_option( 'oy_faq_men_rev' ) : update_option( 'oy_faq_men_rev', $mrev );
	// Áron, 7 December: „itt legyen anchor text az online jóga. linkeld az aloldalt … meg a következő kérdésnél is”
	$la  = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => 'Elég ügyes vagyok a jógához?', 'post_content' => '<p>Dinamikus.</p><p>Ha még mindig bizalmatlan vagy, hogy ez neked való-e, próbáld ki velem az egyéni jógát. </p>' ) );
	$lb  = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => 'Mennyire nehezek a csoportos jóga órák?', 'post_content' => '<p>Semmi nem kötelező.</p><p>Ha még mindig bizalmatlan vagy, próbáld ki velem az egyéni jógát. </p>' ) );
	update_option( 'oy_edition', 'hu-online' );
	$lrev = get_option( 'oy_faq_links_rev' );
	delete_option( 'oy_faq_links_rev' );
	$l1 = oy_migrate_faq_links_1207();
	delete_option( 'oy_faq_links_rev' );
	$l2 = oy_migrate_faq_links_1207();
	$lu = oy_class_url( 'egyeni-online-joga' );
	update_option( 'oy_edition', 'fort-myers' );
	$ca = get_post_field( 'post_content', $la );
	$cb = get_post_field( 'post_content', $lb );
	wp_delete_post( $la, true );
	wp_delete_post( $lb, true );
	false === $lrev ? delete_option( 'oy_faq_links_rev' ) : update_option( 'oy_faq_links_rev', $lrev );
	ok( 2 === count( $l1 ) && ! $l2 && str_contains( $ca, 'próbáld ki velem az egyéni <a href="' . esc_url( $lu ) . '">online jógát</a>.' ) && str_contains( $cb, 'próbáld ki velem az egyéni <a href="' . esc_url( $lu ) . '">online jógát</a>.' ), 'FAQ: „… próbáld ki velem az egyéni online jógát” linked to the one-to-one page in both answers, once (Áron, 7 December)' );
	update_option( 'oy_edition', 'hu-online' );
	$ft  = oy_faq_tags( '<p>Ha biztosra szeretnél menni, próbáld ki velem az egyéni jógát. </p>' ) . oy_faq_tags( '<p>Ha még mindig bizalmatlan vagy, próbáld ki velem az egyéni online jógát.</p>' );
	$ft2 = oy_faq_tags( "<p>Ha biztosra szeretnél menni, próbáld ki velem az\u{00A0}egyéni jógát.\u{00A0}</p>" ) // as the live page has it: a no-break space after „az”
		. oy_faq_tags( '<p>Ha m&eacute;g mindig bizalmatlan vagy, pr&oacute;b&aacute;ld ki velem az&nbsp;egy&eacute;ni j&oacute;g&aacute;t.&nbsp; 3 &lt; 5 &amp; x</p>' ); // as her admin editor saves it
	$fu  = esc_url( oy_class_url( 'egyeni-online-joga' ) );
	$mt  = oy_main_transform( '<main><div class="main-col entry"><div class="faq"><details><summary><span>Q</span></summary><div class="answer"><p>Dinamikus.</p><p>Ha biztosra szeretnél menni, próbáld ki velem az egyéni jógát. </p></div></details></div></div></main>' ); // her sentence from the page editor, on the finished page
	update_option( 'oy_edition', 'fort-myers' );
	ok( 2 === substr_count( $ft, 'próbáld ki velem az egyéni <a href="' . $fu . '">online jógát</a>' ) && 2 === substr_count( $ft2, "az\u{00A0}egyéni <a href=\"" . $fu . '">online jógát</a>' ) && str_contains( $ft2, '3 &lt; 5 &amp; x' ) && str_contains( $mt, 'próbáld ki velem az egyéni <a href="' . $fu . '">online jógát</a>' ), '… and as the answers are drawn: whatever she saves, „próbáld ki velem az egyéni (online) jógát” links „online jógát” to the page' );
	// Áron, 7 December: „legyenek jók a meta leírások minden keresésre mindkét oldalon!” + „2 kötőjel se kell az oldalcímbe”
	$sp1 = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Meditáció', 'post_name' => 'meditacio', 'post_content' => '<p>x</p>' ) );
	$sp2 = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Mit ad a jóga?', 'post_name' => 'mit-ad-a-joga', 'post_content' => '<p>x</p>' ) );
	update_post_meta( $sp1, 'oy_seo_desc', 'Tudtad, hogy az, amit jógázásnak nevezünk, a meditációs állapot elérése miatt alakult ki? Pár tanács, hogyan kezdj meditálni.' ); // what the live site showed
	update_post_meta( $sp2, 'oy_seo_desc', 'Az én saját leírásom.' ); // hers: stays
	update_option( 'oy_edition', 'hu-online' );
	$srev = get_option( 'oy_seo_1207_rev' );
	delete_option( 'oy_seo_1207_rev' );
	$sl   = oy_migrate_seo_1207();
	$sd1  = get_post_meta( $sp1, 'oy_seo_desc', true );
	$st1  = get_post_meta( $sp1, 'oy_seo_title', true );
	$sd2  = get_post_meta( $sp2, 'oy_seo_desc', true );
	$tp   = apply_filters( 'document_title_parts', array( 'title' => 'Hatha jóga', 'site' => 'Olívia Jóga – Online' ) );
	$tsep = apply_filters( 'document_title_separator', '–' );
	update_option( 'oy_edition', 'fort-myers' );
	wp_delete_post( $sp1, true );
	wp_delete_post( $sp2, true );
	false === $srev ? delete_option( 'oy_seo_1207_rev' ) : update_option( 'oy_seo_1207_rev', $srev );
	ok( (bool) $sl && 'Meditáció kezdőknek: hogyan kezdj hozzá?' === $st1 && str_starts_with( $sd1, 'Tudtad, hogy a jógagyakorlás a meditációs állapot' ) && 'Az én saját leírásom.' === $sd2, 'search titles and descriptions (7 December): set where the page still had the old one or none, hers stay' );
	ok( 'Olívia Jóga' === $tp['site'] && '|' === $tsep, '… one separator in a title: „Hatha jóga | Olívia Jóga”, not „Hatha jóga – Olívia Jóga – Online” (Áron: „2 kötőjel se kell az oldalcímbe”)' );
	$s07 = $oj0 = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true )['seo_1207'];
	$bad = array();
	foreach ( array( 'pages', 'classes', 'posts' ) as $g ) {
		foreach ( $s07[ $g ] as $k => $v ) {
			$n = substr_count( $v['title'], ' | ' ) + substr_count( $v['title'], ' – ' ) + substr_count( $v['title'], ' - ' );
			if ( $n > 1 || mb_strlen( $v['title'] ) > 62 || mb_strlen( $v['desc'] ) > 158 || mb_strlen( $v['desc'] ) < 115 || preg_match( '/\d[\d ]* Ft/u', $v['desc'] ) ) {
				$bad[] = $k;
			}
		}
	}
	ok( ! $bad && 39 === count( $s07['pages'] ) + count( $s07['classes'] ) + count( $s07['posts'] ), '… every one: at most one separator, a title up to 62 characters, a description of 115–158, no prices' . ( $bad ? ' – ' . implode( ', ', $bad ) : '' ) );
	// Áron, 8 December: the lower back sentence of the one-to-one page in his words, and „az ászanákat” in the next card
	$asana = '<li><strong>Többet szeretnél megtudni a jógáról?</strong><span>Ha kezdő vagy, egyéni órán nyugodtan, közönség nélkül tanulhatod meg az alapokat: a pózokat, a légzést és azt, hogyan figyelj a testedre.</span></li>';
	$bk    = wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Egyéni online jóga', 'post_name' => 'egyeni-online-joga', 'post_content' => '<li><strong>Fáj a derekad?</strong><span>' . OY_1208_BACK_OLD . '</span></li>' . "\n" . $asana . "\n<p>Segítek a pózokban.</p>" ) );
	update_option( 'oy_edition', 'hu-online' );
	$brev  = get_option( 'oy_back_1208_rev' );
	$boye  = get_option( 'oye_edits', false );
	update_option( 'oye_edits', array( 't' => array( 'k1208' => 'Egyéni órán&nbsp;tanulhatod meg az alapokat: a pózokat, a légzést, saját szavaimmal.', 'k1208b' => 'Más szöveg.' ), 'i' => array() ) );
	delete_option( 'oy_back_1208_rev' );
	$bl    = oy_migrate_back_1208();
	$bl2   = oy_migrate_back_1208();
	$bo    = oye_edits()['t'];
	update_option( 'oy_edition', 'fort-myers' );
	$bc    = get_post_field( 'post_content', $bk );
	wp_delete_post( $bk, true );
	false === $boye ? delete_option( 'oye_edits' ) : update_option( 'oye_edits', $boye );
	false === $brev ? delete_option( 'oy_back_1208_rev' ) : update_option( 'oy_back_1208_rev', $brev );
	ok( 2 === count( $bl ) && array() === $bl2 && str_contains( $bc, 'A derék sokszor a merev csípő és a kevésbé aktív törzsizmok miatt veszi át a terhelés egy részét. Megkeressük, hol van szükség több mobilitásra és erőre, és lépésről lépésre dolgozunk az egyensúly visszaállításán a saját tempódban, a tested határait tiszteletben tartva.' ) && ! str_contains( $bc, 'gyenge hasizmokat' ), 'the one-to-one page: „Fáj a derekad?” in Áron\'s words (8 December), once' );
	ok( str_contains( $bc, 'tanulhatod meg az alapokat: az ászanákat, a légzést és azt' ) && ! str_contains( $bc, 'a pózokat' ) && str_contains( $bc, 'Segítek a pózokban.' ), '… „Többet szeretnél megtudni a jógáról?”: „az ászanákat” (Áron: „itt a pózokat írd át ászanákra”), only in that card' );
	ok( 'Egyéni órán tanulhatod meg az alapokat: az ászanákat, a légzést, saját szavaimmal.' === $bo['k1208'] && 'Más szöveg.' === $bo['k1208b'], '… and in the page editor\'s saved text, if she saved the card there' );
	// Áron, 8 December: „ezt a 2-t írd még ide” – three more points under „Amit hazaviszel” on the group class page
	$hf     = get_page_by_path( 'hatha-flow', OBJECT, 'oy_class' );
	$hfmade = ! $hf;
	$hfid   = $hf ? $hf->ID : wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Csoportos flow jóga', 'post_name' => 'hatha-flow', 'post_content' => '' ) );
	$hfwas  = $hf ? $hf->post_content : '';
	$hfrev  = get_option( 'oy_takehome_1208_rev' );
	wp_update_post( array( 'ID' => $hfid, 'post_content' => "<p>Eleje.</p>\n<h2>Amit hazaviszel</h2>\n<ul>\n<li>Erő a has és a hát mély izmaiban, ami a jó tartást támogatja</li>\n<li>Egy légzés, amit akkor is használhatsz, amikor hangos a nap</li>\n</ul>\n<h2>Szerdánként 18:30-tól 20:00-ig</h2>\n<ul>\n<li>Más lista</li>\n</ul>" ) );
	update_option( 'oy_edition', 'hu-online' );
	delete_option( 'oy_takehome_1208_rev' );
	$tl  = oy_migrate_takehome_1208();
	delete_option( 'oy_takehome_1208_rev' );
	$tl2 = oy_migrate_takehome_1208();
	update_option( 'oy_edition', 'fort-myers' );
	$tc  = get_post_field( 'post_content', $hfid );
	if ( $hfmade ) {
		wp_delete_post( $hfid, true );
	} else {
		wp_update_post( array( 'ID' => $hfid, 'post_content' => $hfwas ) );
	}
	false === $hfrev ? delete_option( 'oy_takehome_1208_rev' ) : update_option( 'oy_takehome_1208_rev', $hfrev );
	$tl_want = "<li>Egy légzés, amit akkor is használhatsz, amikor hangos a nap</li>\n<li>" . implode( "</li>\n<li>", OY_1208_TAKEHOME ) . "</li>\n</ul>\n<h2>Szerdánként";
	ok( 1 === count( $tl ) && array() === $tl2 && str_contains( $tc, $tl_want ) && 1 === substr_count( $tc, 'Megérted, hogyan kapcsolódik össze' ) && str_contains( $tc, "<li>Más lista</li>\n</ul>" ) && 3 === count( OY_1208_TAKEHOME ), 'the group class page: three more points at the end of „Amit hazaviszel” (Áron, 8 December), once, the next list untouched' );
	ok( str_contains( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), implode( '</li>\\n<li>', OY_1208_TAKEHOME ) ), '… and in the online edition\'s content for a new install' );
	// Áron, 8 December: „ez a rész asztalin legyen rögzített a csoportos aloldalon”
	$sjs  = (string) file_get_contents( get_template_directory() . '/assets/site.js' );
	$scss = (string) file_get_contents( get_template_directory() . '/assets/site.css' );
	$stpl = (string) file_get_contents( get_template_directory() . '/single-oy_class.php' );
	ok( str_contains( $sjs, "var foldSteps = ['is-compact', 'is-tight', 'is-folded', 'is-folded-more'];" ) && str_contains( $sjs, "el.querySelectorAll('.oj-policy--aside, .oj-replay--aside')" ) && str_contains( $sjs, "el.style.top = Math.round(window.innerHeight - el.offsetHeight - 16) + 'px';" ) && str_contains( $stpl, 'data-more="<?php esc_attr_e( \'Read more\', \'olivia-yoga\' ); ?>" data-less="<?php esc_attr_e( \'Show less\', \'olivia-yoga\' ); ?>"' ), 'the class page side box: on a short desktop window the notes fold to two lines with a button, so the box stays in place; an opened note keeps the bottom in view' );
	ok( str_contains( $scss, '.aside-sticky .oj-more { display: none; }' ) && str_contains( $scss, '-webkit-line-clamp: 2;' ) && 'Kevesebb' === OYS_I18n::with( 'hu', fn() => __( 'Show less', 'olivia-yoga' ) ) && 'Bővebben' === OYS_I18n::with( 'hu', fn() => __( 'Read more', 'olivia-yoga' ) ), '… the button only when folded; „Bővebben” / „Kevesebb”' );
	$ocj = (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' );
	ok( str_contains( $ocj, OY_1208_BACK_NEW ) && str_contains( $ocj, OY_1208_ASANA_NEW ) && ! str_contains( $ocj, OY_1208_BACK_OLD ) && ! str_contains( $ocj, OY_1208_ASANA_OLD ), '… both in the online edition\'s content for a new install' );
	$oj  = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	$ojq = array_column( $oj['faqs'], 'q' );
	ok( array_search( OY_1207_MEN_Q, $ojq, true ) === array_search( 'Mennyire nehezek a csoportos jóga órák?', $ojq, true ) + 1, '… and in the online edition\'s content for a new install' );
	$po = (string) file_get_contents( get_template_directory() . '/languages/hu_HU.po' );
	ok( str_contains( $po, 'msgstr "Ha befizetted a csoportos órát, de nem tudsz ott lenni, ugyanúgy visszanézheted egy hétig, és utólag a közös beszélgetésbe is bekapcsolódhatsz."' ), 'in Hungarian: „Ha befizetted a csoportos órát, de nem tudsz ott lenni, ugyanúgy visszanézheted egy hétig …”' );
} );

test( 'Olívia 19 Nov (chat, later): the class cards of the request form, the missed-class sentence by the booking plugin\'s cancellation rule too, the classes page (no „Kezdőket is…” in the group box, the one-to-one start among the steps, the recording lines)', function () {
	$css = (string) file_get_contents( OYS_DIR . 'assets/oys.css' );
	$js  = (string) file_get_contents( OYS_DIR . 'assets/oys.js' );
	ok( str_contains( $css, '.oys-topic input:checked + span { background: var(--oys-ink); color: #fff; }' ) && str_contains( $css, '.oys-topic input:focus-visible + span' ) && str_contains( $css, '.oys-pr-services > li[hidden] { display: none; }' ), 'request form: the chosen card dark with a tick, a focus ring, the other prices hidden' );
	ok( str_contains( $js, "form.querySelector('input[name=\"topic\"]:checked')" ) && str_contains( $js, "li.hidden = has && li.getAttribute('data-topic') !== o.value;" ), '… the length, the people and the prices follow the tapped card' );
	// the plugin's own places (booking form, account, private request, emails) say it as well, before the one-to-one rule
	$keep = OYS_Settings::get( 'cancel_policy' );
	try {
		OYS_Settings::update( array( 'cancel_policy' => 'A csoportos órát 12 órával előtte lemondhatod. A később lemondott óra elhasználódik. Az egyéni órát 24 órával előtte lehet áttenni.' ) );
		update_option( 'oy_edition', 'hu-online' );
		$hu = OYS_Settings::cancel_policy();
		update_option( 'oy_edition', 'fort-myers' );
		$en = OYS_Settings::cancel_policy();
		OYS_Settings::update( array( 'cancel_policy' => 'A csoportos órát 12 órával előtte lemondhatod, és a felvételt egy hétig visszanézheted. Az egyéni órát 24 órával előtte lehet áttenni.' ) );
		update_option( 'oy_edition', 'hu-online' );
		$said = OYS_Settings::cancel_policy();
		OYS_Settings::update( array( 'cancel_policy' => '' ) );
		$none = OYS_Settings::cancel_policy();
	} finally {
		OYS_Settings::update( array( 'cancel_policy' => $keep ) );
		update_option( 'oy_edition', 'fort-myers' );
	}
	eq( 'A csoportos órát 12 órával előtte lemondhatod. A később lemondott óra elhasználódik. If you paid for the group class but cannot be there, you can still watch it again for a week and join the conversation afterwards. Az egyéni órát 24 órával előtte lehet áttenni.', $hu, 'the booking plugin\'s cancellation rule: the missed-class sentence after the group part (Olívia: „Mindenhova, az egész oldalon”)' );
	ok( ! str_contains( $en, 'watch it again' ) && ! str_contains( $said, 'If you paid' ) && '' === $none, '… not on the other sites, not twice, nothing when there is no rule' );
	$src = (string) file_get_contents( OYS_DIR . 'includes/class-frontend.php' ) . (string) file_get_contents( OYS_DIR . 'includes/class-emails.php' );
	ok( 0 === substr_count( $src, "esc_html( OYS_Settings::get( 'cancel_policy' ) )" ) && 4 === substr_count( $src, 'esc_html( OYS_Settings::cancel_policy( ' ) && str_contains( $src, "esc_html( OYS_Settings::cancel_policy( 'private' ) )" ) && str_contains( $src, "esc_html( OYS_Settings::cancel_policy( 'group' ) )" ), '… on the booking form, the account, the request form and in the emails – each with its own part (Áron, 7 December)' );
	// the content file
	require_once get_template_directory() . '/inc/demo-import.php';
	$data = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	$cl   = $data['pages']['classes']['content'];
	ok( str_contains( $cl, 'egyensúly és relaxáció, együtt a többiekkel.</span>' ) && ! str_contains( $cl, 'Kezdőket' ) && ! str_contains( $data['pages']['classes']['_replace'][2][1], 'Kezdőket' ), 'classes page, „Melyik órát válasszam?”: no „Kezdőket is szeretettel várok.” in the group class box' );
	$flow = oy_flows( $cl );
	preg_match_all( '#<li><span class="oj-flow__n" aria-hidden="true">(\d)</span><p>((?:(?!</p>).)*)#u', $flow, $st );
	ok( 6 === count( $st[0] ) && str_starts_with( $st[2][3], 'Pár perccel a kezdés előtt' ) && OY_1119_ASSESS === $st[2][4] && str_starts_with( $st[2][5], 'Ha bekapcsolod a kamerádat' ), '„Hogyan zajlik egy élő online óra?”: 5. the one-to-one class starts with a short assessment and a talk, after arriving' );
	ok( str_contains( $cl, '<p>A csoportos óráról felvétel készül, amit egy hétig visszanézhetsz, de azon csak én látszom és hallatszom. Az óra chatje az óra után is megmarad: ott tovább beszélgethetünk' ), '… under it: „felvétel készül, amit egy hétig visszanézhetsz, de azon…”, then „Az óra chatje az óra után is megmarad…”' );
	// the live site: the page's text changes, her own version of a paragraph (if she has one) follows it, once
	update_option( 'oy_edition', 'hu-online' );
	$steps = 'Lefoglalod az órát. Pár perccel a kezdés előtt lépj be, hogy köszönhessünk egymásnak, és ha kell, beállítsuk a kamerát. Ha bekapcsolod a kamerádat, látlak, és jobban tudlak korrigálni és segíteni.';
	$rec   = 'A csoportos óráról felvétel készül, de azon csak én látszom és hallatszom. Egy hétig visszanézheted, az óra chatje pedig az óra után is megmarad: ott tovább beszélgethetünk.';
	$hers  = 'Lefoglalod az órát.<br>Pár perccel előtte lépj be, és ha&nbsp;kell, beállítsuk a&nbsp;kamerát.<br>Ha bekapcsolod a kamerádat, látlak.';
	$hrec  = 'A csoportos óráról felvétel készül, de&nbsp;azon csak én látszom és hallatszom.<br>Egy&nbsp;hétig visszanézheted, az óra chatje pedig az&nbsp;óra után is megmarad: ott tovább beszélgethetünk.';
	$box   = '<div class="oj-guide"><a class="oj-guide__box"><span class="oj-guide__text">Szerdánként, élőben: relaxáció, együtt a többiekkel. Kezdőket is szeretettel várok.</span></a></div>';
	$post  = get_page_by_path( oy_page_slug( OY_PAGE_SLUGS['classes'] ) );
	$id    = $post ? $post->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Online órák', 'post_name' => oy_page_slug( OY_PAGE_SLUGS['classes'] ) ) );
	$was   = $post ? $post->post_content : null;
	$e0    = get_option( 'oye_edits' );
	$m0    = get_option( 'oye_edits_meta' );
	$r0    = get_option( 'oy_classes_1119_rev' );
	try {
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => "$box\n<h2>Hogyan zajlik egy élő online óra?</h2>\n<p>$steps</p>\n<p>$rec</p>" ) ) );
		update_option( 'oye_edits', array( 't' => array( oye_text_key( $steps ) => $hers, oye_text_key( $rec ) => $hrec ), 'i' => array() ) );
		update_option( 'oye_edits_meta', array( oye_text_key( $steps ) => array( 'def' => $steps, 'user' => 'Olívia' ), oye_text_key( $rec ) => array( 'def' => $rec, 'user' => 'Olívia' ) ) );
		delete_option( 'oy_classes_1119_rev' );
		$log = oy_migrate_classes_1119();
		$c   = get_post_field( 'post_content', $id );
		$ed  = oye_edits()['t'];
		$k   = oye_text_key( str_replace( 'kamerát. Ha', 'kamerát. ' . OY_1119_ASSESS . ' Ha', $steps ) );
		ok( $log && str_contains( $c, 'együtt a többiekkel.</span>' ) && ! str_contains( $c, 'Kezdőket' ) && str_contains( $c, 'beállítsuk a kamerát. ' . OY_1119_ASSESS . ' Ha bekapcsolod' ) && str_contains( $c, '<p>A csoportos óráról felvétel készül, amit egy hétig visszanézhetsz, de azon csak én látszom és hallatszom. Az óra chatje az óra után is megmarad: ott tovább beszélgethetünk.</p>' ), 'live update: the classes page\'s own text changes' );
		$kr  = oye_text_key( 'A csoportos óráról felvétel készül, amit egy hétig visszanézhetsz, de azon csak én látszom és hallatszom. Az óra chatje az óra után is megmarad: ott tovább beszélgethetünk.' );
		ok( 2 === count( $ed ) && ( $ed[ $k ] ?? '' ) === 'Lefoglalod az órát.<br>Pár perccel előtte lépj be, és ha kell, beállítsuk a kamerát.<br>' . OY_1119_ASSESS . '<br>Ha bekapcsolod a kamerádat, látlak.', '… her own version of the steps keeps her words and gets the new step on a line of its own' );
		eq( 'A csoportos óráról felvétel készül, amit egy hétig visszanézhetsz, de azon csak én látszom és hallatszom.<br>Az óra chatje az óra után is megmarad: ott tovább beszélgethetünk.', $ed[ $kr ] ?? '', '… and her two recording lines (saved with the page\'s non-breaking spaces) read the new way, still two lines' );
		$n = count( $ed );
		ok( array() === oy_migrate_classes_1119() && get_post_field( 'post_content', $id ) === $c && count( oye_edits()['t'] ) === $n, 'once only' );
	} finally {
		null === $was ? wp_delete_post( $id, true ) : wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $was ) ) );
		false === $e0 ? delete_option( 'oye_edits' ) : update_option( 'oye_edits', $e0 );
		false === $m0 ? delete_option( 'oye_edits_meta' ) : update_option( 'oye_edits_meta', $m0 );
		false === $r0 ? delete_option( 'oy_classes_1119_rev' ) : update_option( 'oy_classes_1119_rev', $r0 );
		update_option( 'oy_edition', 'fort-myers' );
	}
	// where she had already written the week in herself, the change put it in twice: her own words come back
	update_option( 'oy_edition', 'hu-online' );
	$e0 = get_option( 'oye_edits' );
	$r0 = get_option( 'oy_classes_1119b_rev' );
	try {
		update_option( 'oye_edits', array( 't' => array( 'tx1' => 'A csoportos óráról felvétel készül, amit egy hétig visszanézhetsz, de&nbsp;azon csak én látszom és hallatszom. Ezt egy hétig visszanézheted.<br>Az órák chatje az óra után is megmarad.', 'tx2' => 'Más szöveg.' ), 'i' => array() ) );
		delete_option( 'oy_classes_1119b_rev' );
		$log = oy_migrate_classes_1119b();
		$t   = oye_edits()['t'];
		ok( $log && 'A csoportos óráról felvétel készül, de azon csak én látszom és hallatszom. Ezt egy hétig visszanézheted.<br>Az órák chatje az óra után is megmarad.' === $t['tx1'] && 'Más szöveg.' === $t['tx2'], 'her own recording lines as she wrote them, the week once' );
		ok( array() === oy_migrate_classes_1119b(), '… once only' );
	} finally {
		false === $e0 ? delete_option( 'oye_edits' ) : update_option( 'oye_edits', $e0 );
		false === $r0 ? delete_option( 'oy_classes_1119b_rev' ) : update_option( 'oy_classes_1119b_rev', $r0 );
	}
	update_option( 'oy_edition', 'fort-myers' );
	ok( array() === oy_migrate_classes_1119() || 'fort-myers' !== oy_edition(), 'only on the online edition' );
} );

test( 'Olívia 19 Nov: renamed class types – an address she types becomes the public one, the name inside stays; the copies an update made go; the one-to-one services take the new names; the replay and chat chips; „Foglald le az időpontot”', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	update_option( 'oy_edition', 'hu-online' );
	$p0 = get_option( 'oy_class_paths' );
	$h0 = get_option( 'oy_class_paths_old' );
	$sv0 = get_option( 'oys_services' );
	$made = array();
	try {
		delete_option( 'oy_class_paths' );
		delete_option( 'oy_class_paths_old' );
		// the editor: she types an address of her own
		$a = wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Zz óra', 'post_name' => 'zz-key-a', 'menu_order' => 40 ) );
		$made[] = $a;
		wp_update_post( array( 'ID' => $a, 'post_title' => 'Zz óra új néven', 'post_name' => 'zz-kereso-barat' ) );
		ok( 'zz-key-a' === get_post_field( 'post_name', $a ) && 'Zz óra új néven' === get_the_title( $a ) && 'zz-kereso-barat' === ( get_option( 'oy_class_paths' )['zz-key-a'] ?? '' ), 'her new address is kept as the public one, the class keeps its name inside (the bookings know it by that), her title stays' );
		ok( str_contains( get_permalink( $a ), '/zz-kereso-barat/' ), '… the links go to her address' );
		eq( 'zz-key-a', oy_class_key_for_path( 'zz-kereso-barat' ), '… which opens the class' );
		wp_update_post( array( 'ID' => $a, 'post_name' => 'zz-meg-egy' ) );
		eq( 'zz-key-a', oy_class_key_for_path( 'zz-kereso-barat' ), '… and a second change keeps the first address working (it leads to the new one)' );
		ok( str_contains( get_permalink( $a ), '/zz-meg-egy/' ) && 'zz-key-a' === get_post_field( 'post_name', $a ), '… the newest address is the public one' );
		eq( $a, oy_import_target( 'zz-key-a', 'oy_class' ), 'an update finds the class by its name' );
		// the live site: two of her classes had their addresses as names, and the update had put the old classes in again
		$own1 = wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Csoportos zz jóga', 'post_name' => 'zz-own-one', 'menu_order' => 41, 'post_content' => '<p>Az ő szövege.</p>' ) );
		$own2 = wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Egyéni zz', 'post_name' => 'zz-own-two', 'menu_order' => 42 ) );
		$c1   = wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Csoportos online zz jóga', 'post_name' => 'zz-key-b', 'menu_order' => 41 ) );
		$c2   = wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Online zz', 'post_name' => 'zz-key-c', 'menu_order' => 42 ) );
		$made = array_merge( $made, array( $own1, $own2, $c1, $c2 ) );
		$log  = oy_class_copies_fix( array( 'zz-key-a', 'zz-key-b', 'zz-key-c' ) );
		ok( 2 === count( $log ) && null === get_post( $c1 ) && null === get_post( $c2 ), 'the two copies go' );
		ok( 'zz-key-b' === get_post_field( 'post_name', $own1 ) && 'zz-key-c' === get_post_field( 'post_name', $own2 ) && 'Csoportos zz jóga' === get_the_title( $own1 ) && '<p>Az ő szövege.</p>' === get_post_field( 'post_content', $own1 ), '… her classes keep her titles and texts and get their names back' );
		ok( str_contains( get_permalink( $own1 ), '/zz-own-one/' ) && str_contains( get_permalink( $own2 ), '/zz-own-two/' ), '… shown at the addresses she gave them' );
		ok( array() === oy_class_copies_fix( array( 'zz-key-a', 'zz-key-b', 'zz-key-c' ) ), '… nothing more to do the second time' );
		// the one-to-one services: her new names where they still had the old ones
		update_option( 'oys_services', array(
			'zz-s1' => array( 'label' => 'Csoportos online zz jóga', 'class' => 'zz-key-b', 'duration' => 60 ),
			'zz-s2' => array( 'label' => 'Saját név', 'class' => 'zz-key-c', 'duration' => 60 ),
		) );
		$names = oy_class_service_names( array( 'zz-key-b' => array( 'title_prev' => 'Csoportos online zz jóga' ), 'zz-key-c' => array( 'title_prev' => 'Online zz' ) ) );
		$sv    = get_option( 'oys_services' );
		ok( $names && 'Csoportos zz jóga' === $sv['zz-s1']['label'] && 'Saját név' === $sv['zz-s2']['label'], 'a one-to-one service takes its class\'s new name; a name she gave it herself stays' );
		// „Melyik órát válasszam?”: the boxes say the new names
		$cp   = get_page_by_path( oy_page_slug( OY_PAGE_SLUGS['classes'] ) );
		$cpid = $cp ? $cp->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Online órák', 'post_name' => oy_page_slug( OY_PAGE_SLUGS['classes'] ) ) );
		$cpw  = $cp ? $cp->post_content : null;
		wp_update_post( wp_slash( array( 'ID' => $cpid, 'post_content' => '<a class="oj-guide__box"><span class="oj-guide__name">Csoportos online zz jóga</span></a><a class="oj-guide__box"><span class="oj-guide__name">Más név</span></a>' ) ) );
		$gl = oy_class_guide_names( array( 'zz-key-b' => array( 'title_prev' => 'Csoportos online zz jóga' ), 'zz-key-c' => array( 'title_prev' => 'Online zz' ) ) );
		$gc = get_post_field( 'post_content', $cpid );
		null === $cpw ? wp_delete_post( $cpid, true ) : wp_update_post( wp_slash( array( 'ID' => $cpid, 'post_content' => $cpw ) ) );
		ok( $gl && str_contains( $gc, '<span class="oj-guide__name">Csoportos zz jóga</span>' ) && str_contains( $gc, '<span class="oj-guide__name">Más név</span>' ), '„Melyik órát válasszam?”: the box says the class\'s new name; other names stay' );
	} finally {
		foreach ( $made as $id ) {
			wp_delete_post( $id, true );
		}
		false === $p0 ? delete_option( 'oy_class_paths' ) : update_option( 'oy_class_paths', $p0 );
		false === $h0 ? delete_option( 'oy_class_paths_old' ) : update_option( 'oy_class_paths_old', $h0 );
		false === $sv0 ? delete_option( 'oys_services' ) : update_option( 'oys_services', $sv0 );
		update_option( 'oy_edition', 'fort-myers' );
	}
	$data = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	// (her later names, Áron 17 December: „Magán jóga”, „Egyéni kismamatorna”)
	eq( array( 'Csoportos flow jóga', 'Magán jóga', 'Egyéni kismamatorna', 'Egyéni stretching és mobilizáció', 'Privát relaxáció és légzés' ), array_values( array_column( $data['classes'], 'title' ) ), 'the content file: her new class names, without „online” (the menu says „Online órák”)' );
	eq( array( 'Magán jóga', 'Egyéni kismamatorna', 'Egyéni stretching és mobilizáció', 'Privát relaxáció és légzés' ), array_values( array_column( $data['setup']['services'], 'label' ) ), '… and the one-to-one services the same' );
	// the prices page: the replay and chat chips, not the sentence about what happens in a class
	update_option( 'oy_edition', 'hu-online' );
	$html = oy_pricing_design( '<h2>Csoportos flow jóga</h2><p>Szerdánként 18:30-tól 20:00-ig. A csoportos gyakorlás alatt részed lesz légzőgyakorlatban és relaxációban.</p>' );
	update_option( 'oy_edition', 'fort-myers' );
	ok( str_contains( $html, '<span>can be watched again for a week</span>' ) && str_contains( $html, '<span>we can talk later in the class chat too</span>' ) && ! str_contains( $html, 'részed lesz' ), 'prices page: „1 hétig visszanézhető” and „később is kapcsolódhatunk a közös chatben” as chips; the sentence about the class is not needed there' );
	$po = (string) file_get_contents( get_template_directory() . '/languages/hu_HU.po' );
	$oc = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $oc, '.entry .oys-guests .field input, .entry .oys-guests .field select, .entry .oys-waiver .field input { background: #fff; border-color: var(--field-line); }' ) && str_contains( $oc, '.entry form .oys-policy { margin-bottom: 1.3rem; }' ) && str_contains( $oc, '.entry .oys-terms { margin-top: .9rem; }' ), 'booking form: the guests\' fields are white with a line („nem látszanak a rublikák”), room between the rule, the button and the terms line („egybelóg”)' );
	ok( str_contains( $po, "msgid \"Book from the timetable with a drop-in or a class pass.\"\nmsgstr \"Foglald le az időpontot alkalmi jeggyel vagy bérlettel.\"" ) && str_contains( $po, 'msgstr "1 hétig visszanézhető"' ) && str_contains( $po, 'msgstr "később is kapcsolódhatunk a közös chatben"' ), 'in Hungarian: „Foglald le az időpontot alkalmi jeggyel vagy bérlettel.”, „1 hétig visszanézhető”, „később is kapcsolódhatunk a közös chatben”' );
} );

test( 'Áron 19 Nov: a one-to-one session asked for from the calendar (any coming day, a time), the partner of a pair session invited by email like a group guest, replay in the terms, the GoDaddy server in the privacy notice', function () {
	global $wpdb;
	$products = get_option( OYS_Products::OPTION );
	$services = get_option( OYS_Services::OPTION );
	$sent     = array();
	$spy      = function ( $r, $atts ) use ( &$sent ) {
		$sent[] = array( is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'], (string) $atts['subject'] );
		return true;
	};
	try {
		update_option( OYS_Services::OPTION, array( 'pairz' => array( 'label' => 'Pair yoga', 'class' => 'egyeni', 'duration' => 60, 'duo' => 1, 'sort' => 1 ) ) );
		update_option( OYS_Products::OPTION, array(
			'pz-1' => array( 'name' => 'Pair 1', 'kind' => 'private_single', 'service' => 'pairz', 'people' => 1, 'credits' => 1, 'validity_days' => 30, 'price_cents' => 500000, 'minutes' => 60, 'active' => 1 ),
			'pz-2' => array( 'name' => 'Pair 2', 'kind' => 'private_single', 'service' => 'pairz', 'people' => 2, 'credits' => 1, 'validity_days' => 30, 'price_cents' => 800000, 'minutes' => 60, 'active' => 1 ),
		) );
		ok( (bool) OYS_Services::offered(), 'a one-to-one service is offered' );
		// the calendar: any coming day can be chosen, and under it the offer with a time
		$g   = make_session( array( 'in_hours' => 24 * 3 ) );
		$cal = OYS_Frontend::sc_calendar( array() );
		$tomorrow = wp_date( 'Y-m-d', time() + DAY_IN_SECONDS );
		ok( (bool) preg_match( '#class="oys-cal__day[^"]*is-free[^"]*"[^>]*data-day="\d{4}-\d{2}-\d{2}" data-label="[^"]+" data-short="[^"]+" data-busy="[^"]*" tabindex="0"#', $cal ) && str_contains( $cal, 'data-oys-cal-ask' ) && str_contains( $cal, 'data-ask-time' ), 'calendar: a day without a class can be chosen too; under the calendar a quiet offer with a time (Olívia: „kiválasztani napot, időpontot és úgy privát órát kérni”)' );
		// the time: no drop-down, the half hours from 14:00 to 21:00 to tap, by afternoon and evening (Áron: „a bal oldali »A«”)
		preg_match_all( '#<button type="button" class="oys-time" data-ask-time="(\d\d:\d\d)" aria-pressed="false">#', $cal, $tm );
		ok( ! str_contains( $cal, '<select data-ask-time' ) && array( '14:00', '14:30', '15:00', '15:30', '16:00', '16:30', '17:00', '17:30', '18:00', '18:30', '19:00', '19:30', '20:00', '20:30', '21:00' ) === $tm[1], 'the time: half hours from 14:00 to 21:00 as buttons, no drop-down (Áron: „ne legördülős … 14:00-től 21:00-ig”)' );
		$hu_cal = OYS_I18n::with( 'hu', fn() => OYS_Frontend::sc_calendar( array() ) );
		ok( str_contains( $hu_cal, '<span class="oys-times__part">Délután</span>' ) && str_contains( $hu_cal, '<span class="oys-times__part">Este</span>' ) && ! str_contains( $hu_cal, 'Délelőtt' ) && str_contains( $hu_cal, 'Melyik időpontok lennének jók?' ) && str_contains( $hu_cal, 'data-ask-time="" aria-pressed="false">Bármikor jó 14 és 21 óra között</button>' ) && str_contains( $hu_cal, 'data-label="Időpontot kérek: %s"' ), '… by afternoon and evening, „Bármikor jó 14 és 21 óra között” among them, the button says the day and the time' );
		ok( str_contains( $hu_cal, 'Koppints egy napra a naptárban, és foglald le a helyed!' ) && ! str_contains( $hu_cal, 'itt látod az órát' ), 'the hint without „itt látod az órát” (Áron: „vegyük ki”)' );
		ok( str_contains( $hu_cal, '<p class="oys-cal__none" hidden>Ezen a napon nincs csoportos óra.</p>' ), 'a day without a class: „Ezen a napon nincs csoportos óra.” (Áron)' );
		ok( str_contains( $cal, 'oys-cal__none' ) && str_contains( $cal, 'Tap a day in the calendar and book your spot!' ), '… a chosen day without a class says it has none' );
		add_filter( 'oys_calendar_private', '__return_false' );
		$cal2 = OYS_Frontend::sc_calendar( array() );
		remove_filter( 'oys_calendar_private', '__return_false' );
		ok( ! str_contains( $cal2, 'data-oys-cal-ask' ) && ! str_contains( $cal2, 'is-free' ), '… a site can turn it off' );
		OYS_Schedule::cancel_session( $g->id, 'test' );
		$js  = (string) file_get_contents( OYS_DIR . 'assets/oys.js' );
		$css = (string) file_get_contents( OYS_DIR . 'assets/oys.css' );
		ok( str_contains( $js, "u.searchParams.set('pslots', picked.length ? picked.map(keyOf).join(',') : day);" ) && str_contains( $js, "b.setAttribute('aria-pressed', on ? 'true' : 'false');" ) && str_contains( $js, "go.textContent = label.replace('%s', picked[0].short + (picked[0].time ? ', ' + picked[0].time : ''));" ) && str_contains( $css, '.oys-time[aria-pressed="true"] { background: var(--oys-ink);' ) && str_contains( $css, '.oys-cal__ask[hidden], .oys-cal__none[hidden], .oys-partner[hidden] { display: none; }' ), '… the link takes the day and the time to the request form' );
		$_GET['pday'] = $tomorrow;
		$_GET['ptime'] = '18:00';
		$pref = OYS_Frontend::preferred_from_calendar();
		$_GET['pday'] = '2020-01-01';
		$past = OYS_Frontend::preferred_from_calendar();
		unset( $_GET['pday'], $_GET['ptime'] );
		ok( str_ends_with( $pref, ', 18:00' ) && str_contains( $pref, wp_date( 'j', time() + DAY_IN_SECONDS ) ) && '' === $past, 'the request form starts with the chosen day and time; a day in the past is not taken' );
		// the form: two people → the partner's name and email
		$m    = new ReflectionMethod( 'OYS_Frontend', 'private_form' );
		$m->setAccessible( true );
		$form = OYS_I18n::with( 'en', fn() => $m->invoke( null ) );
		ok( str_contains( $form, 'data-oys-partner' ) && str_contains( $form, 'name="partner_name"' ) && str_contains( $form, 'name="partner_email"' ) && str_contains( $js, 'partner.hidden = n !== 2;' ) && str_contains( $js, 'i.required = n === 2;' ), 'request form: for two, the partner\'s name and email (required then)' );
		// the request for two, offered and booked: the partner joins as the booking's guest and gets the guest's invite
		$u = make_user( 'Pairhost' );
		$wpdb->insert( OYS_Install::table( 'private_requests' ), array( 'user_id' => $u, 'topic' => 'pairz', 'duration_min' => 60, 'people' => 2, 'partner_name' => 'Pár Petra', 'partner_email' => 'petra.partner@example.test', 'location_type' => 'online', 'preferred' => 'evenings', 'status' => 'new', 'created_at' => oys_now() ) );
		$rid = (int) $wpdb->insert_id;
		$sum = OYS_Privates::summary( OYS_Privates::get( $rid ) );
		ok( 'Pár Petra <petra.partner@example.test>' === ( $sum['Partner'] ?? '' ), 'the request shows the partner (emails, Hub, account)' );
		add_filter( 'pre_wp_mail', $spy, 10, 2 );
		$sid = OYS_Privates::offer( $rid, wp_date( 'Y-m-d', time() + 4 * DAY_IN_SECONDS ) . 'T10:00', 60, 800000, '', 'https://meet.example/p' );
		$s   = OYS_Schedule::get( $sid );
		$sent = array();
		$host = OYS_Bookings::book_party( $u, $s, array( 'method' => 'admin', 'force' => true, 'mode' => 'online' ) );
		$gs   = OYS_Bookings::guests_of( $host );
		ok( ! is_wp_error( $host ) && 1 === count( $gs ) && 'Pár Petra' === $gs[0]->guest_name && 'petra.partner@example.test' === $gs[0]->guest_email && 'pair' === $gs[0]->paid_with, 'booked: the partner is on the roster as the booking\'s guest, paid as a pair' );
		ok( in_array( 'petra.partner@example.test', array_column( $sent, 0 ), true ), '… and gets their own email with the details and the link to join (the group guest\'s invite)' );
		do_action( 'oys_booking_confirmed', $host );
		eq( 1, count( OYS_Bookings::guests_of( $host ) ), '… only once' );
		eq( 'booked', OYS_Privates::get( $rid )->status, 'the request is booked' );
		ok( isset( OYS_Bookings::paid_with_labels()['pair'] ), 'the roster names how the partner paid' );
	} finally {
		remove_filter( 'pre_wp_mail', $spy, 10 );
		update_option( OYS_Products::OPTION, $products );
		false === $services ? delete_option( OYS_Services::OPTION ) : update_option( OYS_Services::OPTION, $services );
	}
	// every timetable list of the online site: the next 3 (Olívia, 19 November: „itt mindig 3 következő óra látszon … minden oldalon ahol van”)
	$six = array();
	for ( $i = 1; $i <= 5; $i++ ) {
		$six[] = make_session( array( 'in_hours' => 24 * ( 30 + 7 * $i ) ) );
	}
	$sed0 = OYS_Settings::get( 'schedule_empty_days' );
	OYS_Settings::update( array( 'schedule_empty_days' => 'no' ) );
	$count = fn( $h ) => substr_count( $h, 'class="session ' );
	$def   = $count( OYS_Frontend::sc_schedule( array() ) );
	update_option( 'oy_edition', 'hu-online' );
	$on    = $count( OYS_Frontend::sc_schedule( array() ) );
	$cls   = $count( OYS_Frontend::sc_schedule( array( 'days' => 21, 'class' => 'hatha-flow', 'empty_days' => 'no' ) ) );
	update_option( 'oy_edition', 'fort-myers' );
	foreach ( $six as $x ) {
		OYS_Schedule::cancel_session( $x->id, 'test' );
	}
	OYS_Settings::update( array( 'schedule_empty_days' => $sed0 ) );
	ok( 3 === $on && 3 === $cls && $def > 3, 'online site: the timetable lists show the next 3 (prices page, booking page, class pages), the rest in the calendar; other sites keep 6' );
	// the terms: replay; the privacy notice: the GoDaddy server, the partner
	$data = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	$aszf = array_values( array_filter( $data['legal'], fn( $l ) => 'aszf' === $l['slug'] ) )[0]['content'];
	$imp  = array_values( array_filter( $data['legal'], fn( $l ) => 'impresszum' === $l['slug'] ) )[0]['content'];
	ok( str_contains( $aszf, 'Hatályos 2026. november 19-től.' ) && str_contains( $aszf, '<h2>8. Felvételek, visszanézés, szerzői jog</h2>' ) && str_contains( $aszf, 'visszanézheti a fiókjában, aki az órára foglalt, akkor is, ha nem tudott ott lenni' ) && str_contains( $aszf, 'Ha befizetted a csoportos órát, de nem tudsz ott lenni, a felvételét ugyanúgy visszanézheted egy hétig' ) && str_contains( $aszf, 'Egyéni óráról nem készül felvétel.' ), 'ÁSZF: replay for a week, also for a booked but missed group class, no recording of one-to-one sessions (Áron: „kerüljön be … a visszanézhetőség”)' );
	ok( str_contains( $aszf, 'Ha párban kérsz egyéni órát, a társad nevét és e-mail-címét is megadod.' ) && str_contains( $imp, 'GoDaddy virtuális szervere (VPS), európai uniós adatközpontban' ), '… the pair\'s partner; the imprint: the GoDaddy server' );
	$pv = $data['privacy']['content'];
	ok( str_contains( $pv, 'Az adatkezelő az Arovia Group LLC' ) && str_contains( $pv, '<h2>Hol vannak az adataid?</h2>' ) && str_contains( $pv, 'a tárhely (GoDaddy virtuális szerver)' ) && str_contains( $pv, '<strong>Vendégek és társ:</strong>' ), 'privacy notice: Arovia Group LLC the controller, the GoDaddy server (EU), the hosting among who sees data, the partner' );
	// the live page: only the theme's sentences change
	require_once get_template_directory() . '/inc/demo-import.php';
	update_option( 'oy_edition', 'hu-online' );
	$pp0 = get_option( 'wp_page_for_privacy_policy' );
	$r0  = get_option( 'oy_privacy_1119_rev' );
	$old = '<p>Saját bekezdés.</p>' . implode( "\n", array_column( oy_privacy_1119_pairs(), 0 ) );
	$pid = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Adatvédelem (teszt)', 'post_content' => $old ) );
	update_post_meta( $pid, 'oy_privacy', 1 );
	update_option( 'wp_page_for_privacy_policy', $pid );
	delete_option( 'oy_privacy_1119_rev' );
	$log  = oy_migrate_privacy_1119();
	$new  = get_post_field( 'post_content', $pid );
	$log2 = oy_migrate_privacy_1119();
	wp_delete_post( $pid, true );
	update_option( 'wp_page_for_privacy_policy', $pp0 );
	false === $r0 ? delete_option( 'oy_privacy_1119_rev' ) : update_option( 'oy_privacy_1119_rev', $r0 );
	update_option( 'oy_edition', 'fort-myers' );
	ok( $log && ! $log2 && str_contains( $new, '<p>Saját bekezdés.</p>' ) && str_contains( $new, 'GoDaddy virtuális szerverén (VPS) fut' ) && str_contains( $new, 'Vendégek és társ' ) && ! str_contains( $new, 'üzemeltetője és tárhelye (HelloProVision)' ), 'live privacy page: the three parts change once, her own text stays' );
} );

test( 'Áron 19 Nov: a profile photo, the required details (name, phone number, town), Hungarian order and words on the profile', function () {
	$u = make_user( 'Profil' );
	// what is still missing, in the order the form asks it
	$miss = OYS_I18n::with( 'hu', fn() => OYS_Customers::missing( $u ) );
	eq( array( 'last_name', 'oys_phone', 'oys_area' ), array_keys( $miss ), 'a customer with only a first name: the last name, the phone number and the town are missing' );
	eq( 'Település', $miss['oys_area'], '… in Hungarian „Település” (not „Környék”)' );
	eq( 'Kovács Olívia', OYS_I18n::with( 'hu', fn() => OYS_Customers::full_name( 'Olívia', 'Kovács' ) ), 'the name as it is said: family name first in Hungarian' );
	eq( 'Olivia Kovacs', OYS_I18n::with( 'en', fn() => OYS_Customers::full_name( 'Olivia', 'Kovacs' ) ), '… given name first in English' );
	// sign-up: name, phone number and town required
	$errs = OYS_I18n::with( 'en', fn() => OYS_Customers::register_errors( 'Anna', '', 'anna.reg@example.test', '', '', 'x-12345678' ) );
	ok( in_array( 'Enter your first and last name.', $errs, true ) && in_array( 'Enter your phone number.', $errs, true ) && in_array( 'Enter your town or city.', $errs, true ), 'sign-up: the last name, the phone number and the town are required' );
	eq( array(), OYS_Customers::register_errors( 'Anna', 'Kiss', 'anna.reg@example.test', '+36 30 123 4567', 'Budapest', 'x-12345678' ), '… with them all it goes through' );
	$reg = OYS_I18n::with( 'hu', fn() => OYS_Frontend::auth_forms( home_url( '/' ) ) );
	$pl  = strpos( $reg, 'id="oys-reg-last"' );
	$pf  = strpos( $reg, 'id="oys-reg-first"' );
	ok( $pl && $pf && $pl < $pf && str_contains( $reg, '<span>Vezetéknév</span>' ) && str_contains( $reg, '<span>Keresztnév</span>' ), 'the sign-up form in Hungarian: Vezetéknév first, then Keresztnév' );
	ok( (bool) preg_match( '#name="phone" id="oys-reg-phone" required#', $reg ) && (bool) preg_match( '#name="area" id="oys-reg-area" required#', $reg ) && str_contains( $reg, '<span>Telefonszám</span>' ) && str_contains( $reg, '<span>Település</span>' ), '… the phone number and the town, both required' );
	// the account: until the details are there, every tab says so
	wp_set_current_user( $u );
	try {
		$acc = OYS_I18n::with( 'hu', fn() => OYS_Frontend::sc_account() );
		ok( str_contains( $acc, 'oys-notice--todo' ) && str_contains( $acc, '<p class="oys-missing__title">Kérlek, töltsd ki az adataidat</p><ul class="oys-missing__fields"><li>Vezetéknév</li><li>Telefonszám</li><li>Település</li></ul>' ) && str_contains( $acc, 'Kitöltöm' ), 'account: a note of what is missing, with a link to the profile' );
		ok( (bool) preg_match( '~<a class="btn btn--orchid oys-missing__go" href="[^"]+">Kitöltöm<svg~u', $acc ) && str_contains( $acc, '<span class="oys-missing__ico"><svg' ), '… more eye-catching: an icon, the missing fields as tags, „Kitöltöm” a real button (Áron, 7 December: „legyen látványosabb. a gomb is”)' );
		ok( (bool) preg_match( '~<div class="oys-empty oys-empty--go"><p>[^<]+</p><a class="btn btn--orchid oys-empty__go" href="[^"]+"><svg[^>]*>.*?</svg>Órarend<svg~su', $acc ), '… no classes yet: „Órarend” is a real button with the calendar (Áron, 7 December: „órarend gomb is legyen látványosabb”)' );
		$pcss = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/assets/oys.css' );
		$fsrc = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/class-frontend.php' );
		ok( 'Csoportos' === OYS_I18n::with( 'hu', fn() => _x( 'Group', 'pass to buy', 'olivia-studio' ) ) && 'Egyéni' === OYS_I18n::with( 'hu', fn() => _x( 'One-to-one', 'pass to buy', 'olivia-studio' ) ) && str_contains( $fsrc, "'<section class=\"oys-buy-group\"><h4 class=\"oys-buy-group__title\">' . esc_html__( 'Group classes', 'olivia-studio' )" ) && str_contains( $fsrc, "'<section class=\"oys-buy-group oys-buy-group--private\"><h4 class=\"oys-buy-group__title\">' . esc_html__( 'Private sessions', 'olivia-studio' )" ), '… each pass to buy says whether it is for the group classes or one-to-one (Áron, 7 December) – since 30 December by the title of its group, „Csoportos órák” / „Egyéni órák” (Olívia: „csoportosíts csoportos és egyéni órára”)' );
		$scss = (string) file_get_contents( get_template_directory() . '/assets/site.css' );
		ok( str_contains( $scss, 'border: 1.5px solid var(--field-line); border-radius: 12px;' ) && str_contains( $scss, '--field-line: color-mix(in srgb, var(--ink) 40%, transparent);' ) && ! str_contains( $scss, "background: var(--paper);\n\tborder: 1.5px solid transparent;" ) && str_contains( (string) file_get_contents( get_template_directory() . '/inc/login.php' ), 'border:1.5px solid rgba(7,38,36,.4);' ), 'every form field has a border before it is clicked – contact, requests, booking, account, sign-in (Áron, 7 December: „Ezt ellenőrizd mindenhol”)' );
		ok( str_contains( $fsrc, "self::private_form( true );" ) && str_contains( $fsrc, '( $in_account ? \'\' : \'<ul class="oys-small oys-pr-services">\' . $info . \'</ul>\' )' ), '… the one-to-one tab of the account: no second price list under the cards (Áron, 7 December: „nem kellenek újra az árak”)' );
		ok( str_contains( $fsrc, '<li class="oys-buy__item"><div class="oys-buy__text"><h4 class="oys-buy__name"><span class="oys-buy__ico">\' . oys_icon( \'ticket\' )' ) && str_contains( $fsrc, '<p class="oys-buy__desc">' ) && str_contains( $pcss = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/assets/oys.css' ), '.oys-buy li.oys-buy__item { display: grid;' ), '… the passes to buy: the pass\'s name a title with the ticket, its words on their own line, the price a button (Áron, 7 December)' );
		$pol0 = OYS_Settings::get( 'cancel_policy' );
		OYS_Settings::update( array( 'cancel_policy' => 'Csoportos órát 12 órával előtte mondhatsz le. Később már nem jár vissza. Egyéni órát 24 órával előtte lehet áthelyezni vagy lemondani.' ) );
		$pg = OYS_Settings::cancel_policy( 'group' );
		$pp = OYS_Settings::cancel_policy( 'private' );
		ok( str_starts_with( $pg, 'Csoportos órát 12 órával előtte mondhatsz le. Később már nem jár vissza.' ) && ! str_contains( $pg, 'Egyéni' ) && 'Egyéni órát 24 órával előtte lehet áthelyezni vagy lemondani.' === $pp, '… the cancellation rule split: the one-to-one tab only the one-to-one sentences, the bookings only the group ones (Áron, 7 December)' );
		ok( str_contains( OYS_Settings::cancel_policy(), 'Egyéni órát' ) && str_contains( OYS_Settings::cancel_policy(), 'Csoportos órát' ), '… where no kind is asked for, the whole rule as before' );
		OYS_Settings::update( array( 'cancel_policy' => $pol0 ) );
		ok( str_contains( $pcss, '.oys-missing { display: grid;' ) && str_contains( $pcss, '@media (prefers-reduced-motion: reduce) { .oys-missing__ico::after { animation: none; } }' ) && str_contains( $pcss, '.oys-missing__go { grid-column: 1 / -1; width: 100%; min-height: 48px; }' ), '… on a phone the button the whole width; the icon\'s ring stands still for reduced motion' );
		ok( str_contains( $acc, 'class="oys-avatar"' ) && str_contains( $acc, 'oys-avatar__initial' ), '… beside the greeting the photo (or the initial), a link to change it' );
		// the menu: every tab in view with its icon (Áron: „a menü férjen bele minden kijelzőn egyben és legyen felhasználóbarát”)
		ok( (bool) preg_match( '#<nav class="oys-account__nav" data-tabs="\d"#', $acc ) && str_contains( $acc, '<span class="oys-account__ico"><svg class="oys-icon"' ) && str_contains( $acc, '<span class="oys-account__lbl">Foglalások</span>' ) && str_contains( $acc, '<span class="oys-account__lbl">Adatlap</span>' ), 'account menu: every tab with an icon and its name' );
		$ocss = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
		$pcss = (string) file_get_contents( OYS_DIR . 'assets/oys.css' );
		ok( ! str_contains( $ocss, 'oys-account__nav { display: flex; flex-wrap: nowrap' ) && str_contains( $ocss, '.entry .oys-account__nav { display: flex; flex-wrap: wrap; justify-content: center;' ) && str_contains( $pcss, '.oys-account__nav a { flex: 0 0 calc((100% - 3 * .35rem) / 4); }' ) && ! str_contains( (string) file_get_contents( get_template_directory() . '/assets/site.js' ), 'tabNow' ), '… no sideways scrolling: tiles four to a row on a phone, one row on a wider screen' );
		$_GET['tab'] = 'profile';
		$prof = OYS_I18n::with( 'hu', fn() => OYS_Frontend::sc_account() );
		unset( $_GET['tab'] );
		ok( str_contains( $prof, 'enctype="multipart/form-data"' ) && str_contains( $prof, 'name="oys_avatar"' ) && str_contains( $prof, 'accept="image/jpeg,image/png,image/webp"' ) && str_contains( $prof, 'Profilkép feltöltése' ), 'profile: a photo can be uploaded' );
		ok( (bool) preg_match( '#name="oys_phone" id="oys-p-phone"[^>]*required#', $prof ) && (bool) preg_match( '#name="oys_area" id="oys-p-area"[^>]*required#', $prof ) && strpos( $prof, 'id="oys-p-last"' ) < strpos( $prof, 'id="oys-p-first"' ), '… the phone number and the town required, the family name first' );
		ok( str_contains( $prof, 'Település' ) && ! str_contains( $prof, 'Környék' ) && str_contains( $prof, 'Kit értesítsünk vészhelyzetben? (nem kötelező)' ) && str_contains( $prof, 'Az ő telefonszáma' ), '… in natural Hungarian (Település, not „Környék”; the emergency contact optional)' );
		// saving: an empty required field does not wipe what was there, and says what is missing
		update_user_meta( $u, 'oys_phone', '+36 30 111 2222' );
		$left = OYS_I18n::with( 'hu', fn() => OYS_Customers::save_profile( $u, array( 'first_name' => 'Olívia', 'last_name' => 'Kovács', 'oys_phone' => '', 'oys_area' => '' ) ) );
		eq( '+36 30 111 2222', get_user_meta( $u, 'oys_phone', true ), 'saving with the phone number left empty keeps the earlier one' );
		eq( array( 'oys_area' ), array_keys( $left ), '… and the town is still asked for' );
		eq( 'Kovács Olívia', get_userdata( $u )->display_name, '… the name shown as it is said' );
		eq( array(), OYS_Customers::save_profile( $u, array( 'first_name' => 'Olívia', 'last_name' => 'Kovács', 'oys_phone' => '+36 30 111 2222', 'oys_area' => 'Budapest' ) ), 'everything there: nothing missing' );
		ok( ! str_contains( OYS_Frontend::sc_account(), 'oys-notice--todo' ), '… and the note is gone' );
		// the photo
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$png = wp_tempnam( 'oys-avatar.png' );
		$im  = imagecreatetruecolor( 40, 40 );
		imagefill( $im, 0, 0, imagecolorallocate( $im, 255, 172, 129 ) );
		imagepng( $im, $png );
		$file = array( 'name' => 'en.png', 'type' => 'image/png', 'tmp_name' => $png, 'error' => 0, 'size' => filesize( $png ) );
		ok( is_wp_error( OYS_Customers::set_avatar( $u, $file ) ), 'only a file the browser really uploaded is taken' );
		add_filter( 'oys_avatar_trust_file', '__return_true' );
		$txt = wp_tempnam( 'oys-avatar.txt' );
		file_put_contents( $txt, 'not an image' );
		ok( is_wp_error( OYS_Customers::set_avatar( $u, array( 'name' => 'x.png', 'type' => 'image/png', 'tmp_name' => $txt, 'error' => 0, 'size' => 12 ) ) ), 'a file that is not a photo is refused' );
		ok( is_wp_error( OYS_Customers::set_avatar( $u, array_merge( $file, array( 'size' => OYS_Customers::AVATAR_MAX + 1 ) ) ) ), '… and one over 5 MB' );
		$aid = OYS_Customers::set_avatar( $u, $file );
		ok( is_int( $aid ) && $aid === OYS_Customers::avatar_id( $u ) && (int) get_post_field( 'post_author', $aid ) === $u, 'a JPG, PNG or WebP photo is saved as the customer\'s' );
		ok( wp_get_attachment_image_url( $aid, 'thumbnail' ) === get_avatar_url( $u ) && get_avatar_url( get_userdata( $u )->user_email ) === get_avatar_url( $u ), '… and shows wherever an avatar is shown (the Hub, the rosters, the admin)' );
		ok( str_contains( OYS_Frontend::avatar_html( $u ), 'oys-avatar__img' ), '… beside the greeting too' );
		$q = OYS_Customers::hide_avatars( array( 'post_type' => 'attachment' ) );
		ok( (int) get_post_meta( $aid, '_oys_avatar', true ) === $u && in_array( array( 'key' => '_oys_avatar', 'compare' => 'NOT EXISTS' ), $q['meta_query'], true ), 'the customers\' photos stay out of the media library' );
		$im2 = wp_tempnam( 'oys-avatar2.png' );
		imagepng( $im, $im2 );
		$aid2 = OYS_Customers::set_avatar( $u, array_merge( $file, array( 'tmp_name' => $im2, 'size' => filesize( $im2 ) ) ) );
		ok( $aid2 !== $aid && ! get_post( $aid ), 'a new photo replaces the earlier one (that one is deleted)' );
		OYS_Customers::save_profile( $u, array( 'first_name' => 'Olívia', 'last_name' => 'Kovács', 'oys_phone' => '+36 30 111 2222', 'oys_area' => 'Budapest', 'oys_avatar_remove' => '1' ) );
		ok( 0 === OYS_Customers::avatar_id( $u ) && ! get_post( $aid2 ), '„Kép törlése”: the photo goes for good' );
		$im3 = wp_tempnam( 'oys-avatar3.png' );
		imagepng( $im, $im3 );
		$aid3 = OYS_Customers::set_avatar( $u, array_merge( $file, array( 'tmp_name' => $im3, 'size' => filesize( $im3 ) ) ) );
		remove_filter( 'oys_avatar_trust_file', '__return_true' );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_set_current_user( 0 );
		wp_delete_user( $u );
		ok( $aid3 && ! get_post( $aid3 ), 'a deleted customer\'s photo goes with them' );
	} finally {
		remove_filter( 'oys_avatar_trust_file', '__return_true' );
		wp_set_current_user( 0 );
		unset( $_GET['tab'] );
	}
	// the birthday: optional, with a note why it is worth giving (Áron: „érdemes kitölteni, mert születésnapodkor egy kis ajándékkal fogok kedveskedni”)
	$bf = new ReflectionMethod( 'OYS_Frontend', 'birthday_field' );
	$bf->setAccessible( true );
	update_option( 'oy_edition', 'hu-online' );
	$bday = OYS_I18n::with( 'hu', fn() => $bf->invoke( null, 1 ) );
	update_option( 'oy_edition', 'fort-myers' );
	$bday_us = OYS_I18n::with( 'en', fn() => $bf->invoke( null, 1 ) );
	ok( str_contains( $bday, 'Nem kötelező, de érdemes kitölteni, mert születésnapodkor egy kis ajándékkal fogok kedveskedni.' ) && ! str_contains( $bday_us, 'worth filling in' ), 'profile: the birthday note on the online site (other sites keep theirs)' );
	// the site's menu on every screen (Áron: „az oldal főmenüjére gondoltam … férjen bele minden kijelzőn egyben”)
	$oc = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $oc, "@media (min-width: 760px) and (max-width: 1279px) {\n\t.site-header .nav { display: block; }\n\t.site-header .nav-toggle, .drawer { display: none; }" ), 'tablets and small laptops: the whole menu in the header, no menu hidden behind a button' );
	ok( str_contains( $oc, '.drawer { --dr-sub: clamp(44px, 6dvh, 50px); --dr-tile: clamp(46px, 7dvh, 56px); display: flex;' ) && str_contains( $oc, '.drawer > nav > ul > li { order: 3; flex: 1 1 28%; min-width: 0; }' ) && str_contains( $oc, "@media (max-width: 759px) and (max-height: 620px) {\n\t.drawer { z-index: 65;" ), 'phones: the menu on one screen, the smallest too – the pages three to a row, the rows by the screen\'s height, tap targets of 44 px' );
	$js  = (string) file_get_contents( OYS_DIR . 'assets/oys.js' );
	ok( str_contains( $js, 'data-oys-avatar' ), 'the chosen photo is shown before saving' );
	// the privacy notice names the town and the photo
	require_once get_template_directory() . '/inc/demo-import.php';
	$data = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	ok( str_contains( $data['privacy']['content'], 'telefonszámod, a településed,' ) && str_contains( $data['privacy']['content'], 'ha feltöltesz, a profilképed' ), 'privacy notice: the town and the profile photo among the account data' );
	ok( 6 === count( oy_privacy_1119_pairs() ) && str_contains( oy_privacy_1119_pairs()[3][1], 'a profilképed' ) && str_contains( oy_privacy_1119_pairs()[4][1], 'feliratkozó űrlapján' ), '… on the live page too (once), and the newsletter signup' );
	// a later revision does not add a section again, and the copies an earlier one added go (live, 26 November: three times)
	update_option( 'oy_edition', 'hu-online' );
	$pp0  = get_option( 'wp_page_for_privacy_policy' );
	$srv  = '<h2>Hol vannak az adataid?</h2>' . "\n" . '<p>Az oldal és az adatbázisa a GoDaddy virtuális szerverén (VPS) fut, európai uniós adatközpontban; a szervert a HelloProVision üzemelteti.</p>' . "\n";
	$keep = '<p>A fiókod adatait addig, amíg a fiókod megvan, vagy amíg nem kéred a törlésüket. A hírlevél-feliratkozásod adatait addig, amíg le nem iratkozol; a meg nem erősített feliratkozást és a leiratkozott címet 30 nap után töröljük. A fizetések…</p>';
	$pid  = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Adatvédelem (teszt 2)', 'post_content' => '<p>Eleje.</p>' . "\n" . $srv . $srv . $srv . '<h2>Adataid az Egyesült Államokban</h2>' . "\n" . '<p>Az Arovia Group LLC amerikai cég, …</p>' . "\n" . $keep ) );
	update_post_meta( $pid, 'oy_privacy', 1 );
	update_option( 'wp_page_for_privacy_policy', $pid );
	delete_option( 'oy_privacy_1119_rev' );
	oy_migrate_privacy_1119();
	$new = get_post_field( 'post_content', $pid );
	wp_delete_post( $pid, true );
	update_option( 'wp_page_for_privacy_policy', $pp0 );
	update_option( 'oy_edition', 'fort-myers' );
	ok( 1 === substr_count( $new, 'Hol vannak az adataid?' ) && 1 === substr_count( $new, 'Hírlevél-feliratkozásod' ) + substr_count( $new, 'hírlevél-feliratkozásod' ) && str_contains( $new, '<p>Eleje.</p>' ), 'the server section once again, the retention sentence not added twice' );
} );

test( 'Áron 19 Nov (evening): the chosen times survive signing up and logging in; several times in one go; a taken time can\'t be chosen', function () {
	global $wpdb;
	$products = get_option( OYS_Products::OPTION );
	$services = get_option( OYS_Services::OPTION );
	$tz       = wp_timezone();
	$day      = fn( $n ) => ( new DateTimeImmutable( 'today', $tz ) )->modify( sprintf( '%+d days', $n ) )->format( 'Y-m-d' );
	$d1       = $day( 23 );
	$d2       = $day( 24 );
	$held     = array();
	$made     = array();
	try {
		// the sample week has classes on most days: set the ones around these two days aside for the test, so it does not
		// depend on the date it runs (31 December has an evening class)
		$around = array( 'from' => gmdate( 'Y-m-d H:i:s', strtotime( $d1 . ' 00:00 -1 day' ) ), 'to' => gmdate( 'Y-m-d H:i:s', strtotime( $d2 . ' 00:00 +2 days' ) ), 'status' => 'scheduled' );
		foreach ( OYS_Schedule::query( $around ) as $s ) {
			$held[] = (int) $s->id;
			$wpdb->update( OYS_Install::table( 'sessions' ), array( 'status' => 'test-held' ), array( 'id' => $s->id ) );
		}
		update_option( OYS_Services::OPTION, array( 'pairz' => array( 'label' => 'Pair yoga', 'class' => 'egyeni', 'duration' => 60, 'durations' => array( 60, 90 ), 'duo' => 1, 'sort' => 1 ) ) );
		update_option( OYS_Products::OPTION, array( 'pz-1' => array( 'name' => 'Pair 1', 'kind' => 'private_single', 'service' => 'pairz', 'people' => 1, 'credits' => 1, 'validity_days' => 30, 'price_cents' => 500000, 'minutes' => 60, 'active' => 1 ) ) );
		// the chosen times
		$dp = $day( -1 );
		$sl = OYS_Privates::slots_from( "{$d2}T18:00,{$d1}T18:30,{$d1},{$dp}T18:00,bad,{$d1}T18:30" );
		eq( array( array( 'day' => $d1, 'time' => '18:30' ), array( 'day' => $d2, 'time' => '18:00' ) ), $sl, 'the chosen times: in order, each once, a day with times is not also „any time”, no past days or nonsense' );
		eq( array( array( 'day' => $d1, 'time' => '17:00' ) ), OYS_Privates::slots_from( '', $d1, '17:00' ), '… the older pday + ptime still work' );
		eq( OYS_Privates::MAX_SLOTS, count( OYS_Privates::slots_from( implode( ',', array_map( fn( $i ) => $day( 3 + $i ) . 'T15:00', range( 1, 14 ) ) ) ) ), '… at most 10 in one go' );
		ok( str_ends_with( OYS_I18n::with( 'hu', fn() => OYS_Privates::slot_label( array( 'day' => $d1, 'time' => '' ) ) ), 'bármikor 14:00 és 21:00 között' ), 'a day alone: „… bármikor 14:00 és 21:00 között”' );
		// a class 18:00–19:30 takes the half hours a 60-minute session would overlap
		$g      = make_session( array( 'in_hours' => 24 * 23 ) );
		$made[] = $g->id;
		$start  = ( new DateTimeImmutable( $d1 . ' 18:00', $tz ) )->getTimestamp();
		$wpdb->update( OYS_Install::table( 'sessions' ), array( 'starts_at' => gmdate( 'Y-m-d H:i:s', $start ), 'ends_at' => gmdate( 'Y-m-d H:i:s', $start + 90 * MINUTE_IN_SECONDS ) ), array( 'id' => $g->id ) );
		$tk = OYS_Privates::taken_times( $d1, $d2 );
		ok( ! array_diff( array( '17:30', '18:00', '18:30', '19:00' ), $tk[ $d1 ] ?? array() ) && ! in_array( '17:00', $tk[ $d1 ] ?? array(), true ) && ! in_array( '19:30', $tk[ $d1 ] ?? array(), true ), 'taken on a class day (18:00–19:30): 17:30–19:00; 17:00 and 19:30 stay free (Áron: „ha be van foglalva egy idősáv, ott az ne legyen foglalható”)' );
		ok( ! in_array( '15:00', $tk[ $d2 ] ?? array(), true ), '… the next day 15:00 is free' );
		$cal = OYS_Frontend::sc_calendar( array() );
		ok( (bool) preg_match( '#data-day="' . $d1 . '"[^>]*data-busy="[^"]*17:30 18:00 18:30 19:00#', $cal ), 'the calendar knows each day\'s taken half hours (crossed out, not choosable)' );
		$js  = (string) file_get_contents( OYS_DIR . 'assets/oys.js' );
		$css = (string) file_get_contents( OYS_DIR . 'assets/oys.css' );
		ok( str_contains( $js, "var taken = t !== '' && busy.indexOf(t) > -1;" ) && str_contains( $js, 'Math.abs(mins(p.time) - mins(t)) < 60' ) && str_contains( $css, '.oys-time.is-taken { text-decoration: line-through;' ), '… and a time overlapping one already chosen can\'t be chosen either' );
		ok( str_contains( $cal, 'data-max="' . OYS_Privates::MAX_SLOTS . '"' ) && str_contains( $cal, 'data-ask-picked' ) && str_contains( $js, "picked.push({ day: day, time: t, short: ask.getAttribute('data-short') || day });" ), 'several times in one go, on any days, listed under the times (Áron: „lehessen egyszerre több időpontot befoglalni”)' );
		// what is wrong with chosen times
		$both = array( array( 'day' => $d2, 'time' => '15:00' ), array( 'day' => $d2, 'time' => '16:00' ) );
		eq( '', OYS_Privates::slots_problem( $both, 60 ), 'free times, an hour apart: fine for 60 minutes' );
		ok( '' !== OYS_Privates::slots_problem( $both, 90 ), '… for 90 minutes they overlap' );
		ok( str_contains( OYS_Privates::slots_problem( array( array( 'day' => $d1, 'time' => '18:30' ) ), 60 ), '18:30' ), 'a time taken in the meantime is refused, by name' );
		// sent: one request each, one batch, one email to the customer
		$u   = make_user( 'Slots' );
		$row = array( 'user_id' => $u, 'topic' => 'pairz', 'duration_min' => 60, 'people' => 1, 'location_type' => 'online', 'address' => '', 'preferred' => 'Hétvégén is jó.', 'notes' => '', 'status' => 'new', 'created_at' => oys_now() );
		$ask = array( array( 'day' => $d2, 'time' => '15:00' ), array( 'day' => $d2, 'time' => '18:00' ), array( 'day' => $day( 25 ), 'time' => '' ) );
		$req = null;
		$log = sent_mails( function () use ( $row, $ask, &$req ) { $req = OYS_Privates::create( $row, $ask ); } );
		$all = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . OYS_Install::table( 'private_requests' ) . ' WHERE user_id = %d ORDER BY id', $u ) );
		ok( 3 === count( $all ) && count( array_unique( array_map( fn( $r ) => (int) $r->batch_id, $all ) ) ) === 1 && (int) $all[0]->batch_id === (int) $all[0]->id, 'three times: three requests (each offered and paid on its own), one batch' );
		ok( $all[0]->slot_at && $all[1]->slot_at && null === $all[2]->slot_at && str_starts_with( (string) $all[0]->preferred, OYS_Privates::slot_label( $ask[0] ) ) && str_contains( (string) $all[0]->preferred, 'Hétvégén is jó.' ), '… each with its time (a day alone has none), her own words kept' );
		$to_customer = array_filter( $log, fn( $m ) => get_userdata( $u )->user_email === $m['to'] );
		ok( 1 === count( $to_customer ) && str_contains( (string) reset( $to_customer )['html'], OYS_Privates::slot_label( $ask[1] ) ), 'one email to the customer listing every time' );
		$tk2 = OYS_Privates::taken_times( $d2, $d2 );
		ok( in_array( '15:00', $tk2[ $d2 ] ?? array(), true ) && in_array( '14:30', $tk2[ $d2 ] ?? array(), true ), 'a time asked for is held for others until it is answered' );
		// Olívia: the offer starts at the asked time
		eq( oys_utc_to_local_input( $all[0]->slot_at ), wp_date( 'Y-m-d\TH:i', OYS_Privates::slot_ts( $ask[0] ) ), 'the offer form can start from the asked time' );
		$adm = (string) file_get_contents( OYS_DIR . 'includes/admin/class-admin.php' );
		ok( str_contains( $adm, "( ! empty( \$r->slot_at ) ? oys_utc_to_local_input( \$r->slot_at ) : '' )" ), '… and does (the date and time are filled in)' );
		// signing up or logging in: back to the same address, the chosen times kept (Áron: „eltűnik a foglalni kívánt időpont”, „ha van fiókja és belép, akkor is mentse”)
		$host = wp_parse_url( home_url(), PHP_URL_HOST ) . ( wp_parse_url( home_url(), PHP_URL_PORT ) ? ':' . wp_parse_url( home_url(), PHP_URL_PORT ) : '' );
		$srv  = $_SERVER;
		$get  = $_GET;
		$_SERVER['HTTP_HOST']   = $host;
		$_SERVER['REQUEST_URI'] = ( wp_parse_url( home_url(), PHP_URL_PATH ) ?: '' ) . '/fiokom/?tab=private&pslots=' . $d2 . 'T15%3A00%2C' . $d2 . 'T18%3A00&oys_view=register&oys_email=a%40b.c';
		$here = OYS_Frontend::here();
		ok( str_contains( $here, 'tab=private' ) && str_contains( $here, 'pslots=' ) && ! str_contains( $here, 'oys_view' ) && ! str_contains( $here, 'oys_email' ), 'back after signing up or logging in: this very address with the chosen times (the sign-up form\'s leftovers dropped)' );
		wp_set_current_user( 0 );
		$_GET = array( 'tab' => 'private', 'pslots' => "{$d2}T16:00,{$d2}T19:00" );
		$page = OYS_I18n::with( 'hu', fn() => OYS_Frontend::sc_account() );
		preg_match_all( '#name="redirect_to" value="([^"]*)"#', $page, $rt );
		ok( 2 === count( $rt[1] ) && 2 === count( array_filter( $rt[1], fn( $v ) => str_contains( html_entity_decode( $v ), 'pslots=' ) ) ), '… both forms (sign-up and log-in) come back to it' );
		ok( str_contains( $page, 'oys-asked' ) && str_contains( $page, 'ezekre az időpontokra' ) && str_contains( $page, OYS_I18n::with( 'hu', fn() => esc_html( OYS_Privates::slot_label( array( 'day' => $d2, 'time' => '19:00' ) ) ) ) ), '… and says which times are waiting' );
		wp_set_current_user( $u );
		$m    = new ReflectionMethod( 'OYS_Frontend', 'private_form' );
		$m->setAccessible( true );
		$form = OYS_I18n::with( 'hu', fn() => $m->invoke( null ) );
		ok( str_contains( $form, 'name="slots[]" value="' . $d2 . 'T16:00"' ) && str_contains( $form, 'name="slots[]" value="' . $d2 . 'T19:00"' ) && str_contains( $form, 'data-oys-slot-x' ) && str_contains( $form, 'A választott időpontjaid' ), 'logged in: the request form has the chosen times, each can be taken off' );
		ok( ! preg_match( '#id="oys-pr-preferred" rows="3" required#', $form ) && str_contains( $form, 'Más napok és időpontok, amik még jók neked (nem kötelező)' ), '… other days and times are optional then' );
		$_SERVER = $srv;
		$_GET    = $get;
		// the home-screen icon without a background (Áron, a photo of Chrome's new tab: „csináld meg hogy itt háttér nélküli legyen a logó”)
		update_option( 'oy_edition', 'hu-online' );
		$touch = get_site_icon_url( 180 );
		update_option( 'oy_edition', 'fort-myers' );
		$png = imagecreatefrompng( get_template_directory() . '/assets/img/apple-touch-icon-online-clear.png' );
		ok( str_ends_with( $touch, '/assets/img/apple-touch-icon-online-clear.png' ) && 127 === ( imagecolorat( $png, 0, 0 ) >> 24 ) && 0 === ( imagecolorat( $png, 90, 90 ) >> 24 ), 'the home-screen icon: only the circle with the dot, the corners transparent (no light square behind it)' );
	} finally {
		wp_set_current_user( 0 );
		foreach ( $made as $id ) {
			OYS_Schedule::cancel_session( $id, 'test' );
		}
		foreach ( $held as $id ) {
			$wpdb->update( OYS_Install::table( 'sessions' ), array( 'status' => 'scheduled' ), array( 'id' => $id ) );
		}
		if ( isset( $u ) ) {
			$wpdb->delete( OYS_Install::table( 'private_requests' ), array( 'user_id' => $u ) );
		}
		update_option( OYS_Products::OPTION, $products );
		false === $services ? delete_option( OYS_Services::OPTION ) : update_option( OYS_Services::OPTION, $services );
	}
} );

test( 'Áron 19 Nov: the emails in the site\'s colours („Az emailek színe igazodjon a jelenlegi oldal színeihez”)', function () {
	$us = OYS_Emails::wrap_public( 'Hello', '<p style="background:#DEE7D6;color:#53635A">x</p>', array( 'Go', home_url( '/' ) ) );
	update_option( 'oy_edition', 'hu-online' );
	$on  = OYS_Emails::wrap_public( 'Hello', '<p style="background:#DEE7D6;color:#53635A">x</p><p style="border:1px solid #d8d8d0">y</p>', array( 'Go', home_url( '/' ) ) );
	$log = sent_mails( fn() => OYS_Emails::send_raw( 'palette@example.test', 'Palette', '<p style="background:#FF72B6;border:2px solid #12231A">GIFT</p>' ) );
	update_option( 'oy_edition', 'fort-myers' );
	ok( str_contains( $us, 'background:#2B5036' ) && str_contains( $us, 'background:#C6A3EE' ), 'other sites keep their own colours' );
	ok( str_contains( $on, '<td style="background:#002E2C;padding:18px 24px;color:#F0EDEE' ) && str_contains( $on, 'height:8px;background:#FFDF22' ) && str_contains( $on, 'style="display:inline-block;background:#002E2C;color:#F0EDEE' ) && str_contains( $on, 'background:#F0EDEE;font-family' ), 'online site: the header and the button Evergreen, the stripe Bright Gold, the background Platinum' );
	ok( str_contains( $on, 'background:#FFE2CC;color:#4D5F5D' ) && str_contains( $on, 'border:1px solid #E4DEE0' ) && ! preg_match( '/#(2B5036|C6A3EE|FF72B6|ECE1FA|DEE7D6|12231A|53635A|F3F2EC|d8d8d0)\b/i', $on ), '… the boxes, the text and the rules in the site\'s palette, none of the first one left' );
	ok( str_contains( (string) ( $log[0]['html'] ?? '' ), 'background:#FFDF22;border:2px solid #072624' ), '… also in an email written elsewhere (sent ready-made): the gift code Bright Gold' );
} );

test( 'Áron 19 Nov: on a phone one button at the start of every class page and one at the end; the prices page without the day/time and length chips', function () {
	$tpl = (string) file_get_contents( get_template_directory() . '/single-oy_class.php' );
	$oc  = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $tpl, "oy_class_facts( \$id, 'chips page-head__chips' ) . \$head_cta" ) && str_contains( $tpl, '<p class="page-head__cta">' ) && str_contains( $tpl, 'echo $cta;' ), 'the class page: the side card\'s button also in the page head (the same target)' );
	ok( str_contains( $oc, ".page-head__cta { display: none; }\n@media (max-width: 999px) {\n\t.page-head__cta { display: block;" ) && str_contains( $oc, '.aside-card--class > .btn { display: none; }' ), '… shown below the two-column width (first screen), the side card then without a second button; the text\'s button stays at the end (Áron: „az egyik cta … legyen az elején! a másik maradjon a végén”)' );
	require_once get_template_directory() . '/inc/helpers.php';
	update_option( 'oy_edition', 'hu-online' );
	$html = OYS_I18n::with( 'hu', fn() => oy_pricing_design( '<h2>Online flow jóga szerdánként</h2><p>Szerdánként 18:30-tól 20:00-ig, élőben. Kezdőket is szeretettel várok.</p>' ) );
	update_option( 'oy_edition', 'fort-myers' );
	ok( str_contains( $html, '<ul class="oj-info__facts">' ) && ! str_contains( $html, 'Szerdánként 18:30–20:00</span>' ) && ! preg_match( '#<span>\d+ perc</span>#', $html ) && str_contains( $html, 'élőben, a böngésződben' ), 'prices page: no „Szerdánként 18:30–20:00” and „90 perc” chips (Áron: „ott van az infó más módon”), the others stay' );
} );

test( 'Áron 23 Nov: no „Jóga • Kismamatorna • Mobilizáció • Relaxáció és légzés” line on the online site („ez szedjük ki”)', function () {
	update_option( 'oy_edition', 'hu-online' );
	$on = oy_specialities_line( 'specialities specialities--small' );
	update_option( 'oy_edition', 'fort-myers' );
	$us = oy_specialities_line( 'specialities' );
	ok( '' === $on && str_contains( $us, '<p class="specialities">' ), 'online site: the line is gone (the articles\' author box, the name card); other sites keep theirs' );
} );

test( 'Áron 25 Nov: „mindenhol legyen favicon a találatokban” – the online site\'s icon in the 48 px multiples, a real /favicon.ico', function () {
	update_option( 'oy_edition', 'hu-online' );
	$sizes = array();
	foreach ( array( 32, 48, 96, 180, 192, 270 ) as $n ) {
		$sizes[ $n ] = basename( get_site_icon_url( $n ) );
	}
	$tags = apply_filters( 'site_icon_meta_tags', array( '<link rel="icon" href="a" sizes="32x32" />', '<link rel="icon" href="b" sizes="192x192" />' ) );
	update_option( 'oy_edition', 'fort-myers' );
	$dir = get_template_directory() . '/assets/img/';
	$ok  = true;
	foreach ( array( 48, 96, 192 ) as $n ) {
		$info = getimagesize( $dir . 'favicon-online-' . $n . '.png' );
		$ok   = $ok && $info && $n === $info[0] && $n === $info[1];
	}
	ok( 'favicon-online-48.png' === $sizes[48] && 'favicon-online-96.png' === $sizes[96] && 'favicon-online-192.png' === $sizes[192] && 'apple-touch-icon-online-clear.png' === $sizes[180] && 'favicon-online-512.png' === $sizes[270] && $ok, 'each size its own square file (48, 96, 192 px exactly)' );
	ok( 4 === count( $tags ) && str_contains( implode( '', $tags ), 'sizes="48x48"' ) && str_contains( implode( '', $tags ), 'sizes="96x96"' ), 'the page lists the 48 and 96 px icons too' );
	ok( "\0\0\1\0" === substr( (string) file_get_contents( $dir . 'favicon-online.ico' ), 0, 4 ) && str_contains( (string) file_get_contents( get_template_directory() . '/inc/seo.php' ), "header( 'Content-Type: image/x-icon' )" ), '/favicon.ico is a real .ico (16, 32, 48 px), sent with 200' );
} );

test( 'Olívia 19 Nov / Áron 26 Nov: the one-to-one times in the calendar from 14:00 to 22:00 on the online site („Olívia kérése legyen”)', function () {
	update_option( 'oy_edition', 'hu-online' );
	$times = OYS_Privates::ask_times();
	$any   = OYS_I18n::with( 'hu', fn() => OYS_Privates::slot_label( array( 'day' => wp_date( 'Y-m-d', time() + 3 * DAY_IN_SECONDS ), 'time' => '' ) ) );
	update_option( 'oy_edition', 'fort-myers' );
	ok( '14:00' === $times[0] && '22:00' === end( $times ) && 17 === count( $times ), 'half hours from 14:00 to 22:00: ' . $times[0] . ' … ' . end( $times ) );
	ok( str_ends_with( $any, 'bármikor 14:00 és 22:00 között' ), '„any time” says 14:00–22:00: ' . $any );
} );

test( 'Áron 25 Nov: „footerben viszont maradjon szövegként” – the online footer has the line again, as plain text', function () {
	update_option( 'oy_edition', 'hu-online' );
	$foot = oy_specialities_text();
	$card = oy_name_card( 'hero__card' );
	update_option( 'oy_edition', 'fort-myers' );
	$tpl = file_get_contents( get_template_directory() . '/footer.php' );
	ok( str_starts_with( $foot, '<p class="footer__spec">' ) && 3 === substr_count( $foot, ' • ' ) && ! str_contains( $foot, '<i' ), 'online footer: one plain line, four items with • between them (no markup) – ' . wp_strip_all_tags( $foot ) );
	ok( str_contains( $tpl, 'oy_online_only() ? oy_specialities_text() : oy_specialities_line(' ), 'the footer template prints it on the online site, the other sites keep their own line' );
	ok( str_contains( $tpl, "<?php if ( ! oy_online_only() ) : // Áron, 26 November" ) && preg_match( '#if \( ! oy_online_only\(\) \) : [^\n]*<p><\?php echo esc_html\( oy_title_line\(\) \); \?></p><\?php endif; \?>#', $tpl ), 'Áron 26 Nov: „csak ezt szedd ki” – the online footer without the title line (Jógaoktató | Pre- és postnatális tréner | …), other sites keep it' );
	ok( ! str_contains( $card, 'namecard__spec' ), 'not back anywhere else on the online site: the name card has none' );
} );

test( 'test mode: every process with one tap, the emails to the teacher\'s own mailbox (+teszt), test classes hidden, everything deleted after (Áron, 19 Nov)', function () {
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	wp_set_current_user( (int) $admin );
	update_option( OYS_Testbench::OPT, array( 'on' => 1, 'email' => 'olivia.studio@example.com' ) );
	OYS_Email_Templates::save( 'we_miss_you', array( 'enabled' => 1 ) );
	OYS_Email_Templates::save( 'weekly_digest', array( 'enabled' => 1 ) );
	$next_week = make_session( array( 'in_hours' => 24 * 9 ) ); // the weekly email lists next week's classes
	eq( 'olivia.studio+teszt1@example.com', OYS_Testbench::address( 1 ), 'test guests are the teacher\'s own mailbox with +teszt1, +teszt2 …' );
	$keys = array_keys( OYS_Testbench::scenarios() );
	ok( count( $keys ) >= 18 && in_array( 'live', $keys, true ) && in_array( 'import', $keys, true ) && in_array( 'gift', $keys, true ), 'a button for every process: sign-up, password, purchase, booking, reminders, live room, waitlist, cancelling, one-to-one, gift card, review, retention, birthday, newsletter, push, import …' );
	$res = array();
	$all = array();
	foreach ( $keys as $k ) {
		$mails     = sent_mails( function () use ( $k, &$res ) { $res[ $k ] = OYS_Testbench::run( $k ); } );
		$all[ $k ] = $mails;
	}
	$to = function ( $k, $n ) use ( &$res ) { // the emails the run logged (every wp_mail, the WordPress password email too)
		return array_values( array_filter( (array) ( $res[ $k ]['mails'] ?? array() ), fn( $m ) => str_contains( $m[0], '+teszt' . $n . '@' ) ) );
	};
	foreach ( array( 'account', 'password', 'buy', 'book', 'remind', 'waitlist', 'cancel', 'class_off', 'private', 'gift', 'review', 'retention', 'birthday', 'expiring', 'import' ) as $k ) {
		ok( $res[ $k ] && $res[ $k ]['ok'], 'test mode „' . $k . '” runs: ' . wp_json_encode( $res[ $k ]['steps'] ?? null, JSON_UNESCAPED_UNICODE ) );
	}
	ok( count( $to( 'account', 1 ) ) >= 1 && count( $to( 'password', 1 ) ) >= 1 && count( $to( 'buy', 1 ) ) >= 1 && count( $to( 'book', 1 ) ) >= 1 && count( $to( 'remind', 1 ) ) >= 1, 'the welcome, password, receipt, booking and reminder emails really go out, to the test guest' );
	ok( count( $to( 'cancel', 1 ) ) >= 1 && count( $to( 'cancel', 2 ) ) >= 1 && count( $to( 'class_off', 1 ) ) >= 1, 'cancelling: the cancellation to guest 1, „a spot opened up” to guest 2 on the waitlist; the teacher calling off the class: the email to the booked guest' );
	ok( count( $to( 'gift', 2 ) ) >= 1 && count( $to( 'gift', 1 ) ) >= 1 && count( $to( 'private', 1 ) ) >= 1 && count( $to( 'review', 1 ) ) >= 1 && count( $to( 'retention', 1 ) ) >= 2 && count( $to( 'birthday', 1 ) ) >= 1, 'gift card (to the recipient and the buyer), one-to-one offer, review request, „we miss you” + the week, birthday coupon' );
	ok( ! empty( $res['buy']['mails'] ) && str_contains( wp_json_encode( $res['buy']['steps'], JSON_UNESCAPED_UNICODE ), 'no card was charged' ), 'the result lists the emails it sent; the payment is simulated, said so' );
	$st   = OYS_Testbench::state();
	$live = OYS_Schedule::get( $st['sessions']['live'] );
	ok( $live && str_starts_with( $live->title, 'TESZT – ' ) && oys_ts( $live->starts_at ) < time() + 15 * MINUTE_IN_SECONDS, 'the live test class starts in a few minutes (its room is open at once)' );
	eq( (int) $live->id, (int) OYS_Testbench::session( 'live' )->id, 'the live test class is used again while it runs' );
	update_option( 'oys_live_ended_' . (int) $live->id, time(), false ); // the teacher pressed „End the class”
	$again = OYS_Testbench::session( 'live' );
	ok( $again && (int) $again->id !== (int) $live->id && str_starts_with( $again->title, 'TESZT – ' ), 'after „End the class” the next live test is a new class, so the whole way can be tried again' );
	ok( in_array( (int) $live->id, array_map( 'intval', OYS_Testbench::state()['sessions'] ), true ), 'the ended test class stays hidden from the timetable and goes with „Delete the test data”' );
	delete_option( 'oys_live_ended_' . (int) $live->id );
	$st   = OYS_Testbench::state();
	$live = OYS_Schedule::get( $st['sessions']['live'] );
	wp_set_current_user( 0 );
	$pub = wp_list_pluck( OYS_Schedule::upcoming_public( 30 ), 'id' );
	wp_set_current_user( (int) $admin );
	$own = wp_list_pluck( OYS_Schedule::upcoming_public( 30 ), 'id' );
	ok( ! in_array( (int) $live->id, array_map( 'intval', $pub ), true ) && in_array( (int) $live->id, array_map( 'intval', $own ), true ), 'test classes: not on the public timetable, the studio sees them' );
	$guests = get_users( array( 'meta_key' => 'oys_test', 'meta_value' => 1, 'fields' => 'ID' ) );
	ok( count( $guests ) >= 3, 'test guests (and the imported test customers) are marked' );
	$n = OYS_Testbench::cleanup();
	global $wpdb;
	$left = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . OYS_Install::table( 'sessions' ) . " WHERE title LIKE 'TESZT – %'" ) + count( get_users( array( 'meta_key' => 'oys_test', 'meta_value' => 1, 'fields' => 'ID' ) ) ) + (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . OYS_Install::table( 'orders' ) . " WHERE description LIKE 'TESZT – %'" );
	ok( $n >= 3 && 0 === $left, '„Delete the test data”: test guests, classes, orders gone' );
	ob_start();
	OYS_Testbench::page();
	$html = ob_get_clean();
	ok( str_contains( $html, 'name="do" value="switch"' ) && str_contains( $html, 'name="do" value="all"' ) && str_contains( $html, 'name="do" value="live"' ), 'the page: the switch, „run everything”, a button per process' );
	update_option( OYS_Testbench::OPT, array( 'on' => 0 ) );
	ok( null === OYS_Testbench::run( 'account' ), 'switched off, nothing runs' );
	OYS_Schedule::cancel_session( $next_week->id, 'test' );
	$hu = (string) file_get_contents( OYS_DIR . 'languages/olivia-studio-hu_HU.po' );
	ok( str_contains( $hu, "msgid \"Test mode\"\nmsgstr \"Tesztüzem\"" ), 'in Hungarian: Tesztüzem' );
	wp_set_current_user( 0 );
} );

test( 'booking page: the group class line, „More classes in the calendar” opening the calendar, the one-to-one box under it (Olívia, 18 Nov)', function () {
	$s = make_session( array( 'format' => 'online', 'online_capacity' => 10, 'in_hours' => 24 * 3 ) );
	OYS_Settings::update( array( 'schedule_empty_days' => 'no' ) );
	try {
		$html = OYS_Frontend::sc_book();
	} finally {
		OYS_Settings::update( array( 'schedule_empty_days' => 'yes' ) );
		OYS_Schedule::cancel_session( $s->id, 'test' );
	}
	$cal = strpos( $html, '<details class="oys-more-cal" id="naptar">' );
	ok( str_contains( $html, 'Joining a group class? Choose one from the timetable below.' ) && ! str_contains( $html, 'Beginners are welcome' ), 'the line above the timetable is about group classes, without the beginners sentence' );
	ok( false !== $cal && $cal > strpos( $html, '<li class="session ' ) && str_contains( substr( $html, $cal ), 'data-oys-cal' ) && str_contains( $html, 'More classes in the calendar' ), 'under the classes a button that opens the calendar in place' );
	ok( false === strpos( $html, 'oys-private-box' ) || strpos( $html, 'oys-private-box' ) > $cal, 'the one-to-one box stays under it' );
	$hu = (string) file_get_contents( OYS_DIR . 'languages/olivia-studio-hu_HU.po' );
	ok( str_contains( $hu, "msgid \"Joining a group class? Choose one from the timetable below.\"\nmsgstr \"Ha csoportosan jógáznál, válassz órát az alábbi órarendből.\"" ) && str_contains( $hu, "msgid \"More classes in the calendar\"\nmsgstr \"További órák a naptárban\"" ), 'in Hungarian her words: „Ha csoportosan jógáznál, válassz órát az alábbi órarendből.”' );
} );

test( 'timetable with only the days that have a class: the next ones, however far, and the one-to-one box (Olivia, 13 Nov)', function () {
	$far = make_session( array( 'format' => 'online', 'online_capacity' => 10, 'in_hours' => 24 * 30 ) );
	$all = do_shortcode( '[oys_schedule days="7"]' );
	ok( str_contains( $all, 'is-empty' ) && ! str_contains( $all, wp_date( oys_date_format( 'M j' ), oys_ts( $far->starts_at ) ) ), 'by default: every day of the week, empty ones too, nothing further' );
	OYS_Settings::update( array( 'schedule_empty_days' => 'no' ) );
	try {
		$html = do_shortcode( '[oys_schedule days="7" next="500"]' ); // the test site has many classes before it
		ok( ! str_contains( $html, 'is-empty' ), 'no empty days' );
		eq( 6, substr_count( do_shortcode( '[oys_schedule days="7"]' ), '<li class="session ' ), 'by default the next six classes' );
		ok( str_contains( $html, wp_date( oys_date_format( 'M j' ), oys_ts( $far->starts_at ) ) ), 'the class in 30 days is listed' );
	} finally {
		OYS_Settings::update( array( 'schedule_empty_days' => 'yes' ) );
		OYS_Schedule::cancel_session( $far->id, 'test' );
	}
} );

test( 'studio cancels a class: time-limited passes are valid a week longer', function () {
	$u    = make_user( 'Ella' );
	$pass = OYS_Passes::get( OYS_Passes::grant( $u, array( 'product_id' => 'online-5', 'name' => '5 online', 'kind' => 'online', 'credits' => 5, 'validity_days' => 56, 'order_id' => 0, 'source' => 'purchase' ) ) );
	$open = OYS_Passes::get( OYS_Passes::grant( $u, array( 'product_id' => 'x', 'name' => 'no expiry', 'kind' => 'online', 'credits' => 5, 'validity_days' => 0, 'order_id' => 0, 'source' => 'purchase' ) ) );
	$priv = OYS_Passes::get( OYS_Passes::grant( $u, array( 'product_id' => 'y', 'name' => 'private', 'kind' => 'private', 'credits' => 5, 'validity_days' => 56, 'order_id' => 0, 'source' => 'purchase' ) ) );
	$s    = make_session( array( 'format' => 'online', 'online_capacity' => 10, 'in_hours' => 30 ) );
	OYS_Schedule::cancel_session( $s->id, 'test' );
	eq( oys_ts( $pass->expires_at ) + 7 * DAY_IN_SECONDS, oys_ts( OYS_Passes::get( $pass->id )->expires_at ), 'the online pass: 7 days longer' );
	ok( null === OYS_Passes::get( $open->id )->expires_at, 'a pass without expiry stays so' );
	eq( $priv->expires_at, OYS_Passes::get( $priv->id )->expires_at, 'private credits are not touched by a group class' );
	OYS_Settings::update( array( 'cancel_extend_days' => 0 ) );
	$s2 = make_session( array( 'format' => 'online', 'online_capacity' => 10, 'in_hours' => 50 ) );
	OYS_Schedule::cancel_session( $s2->id, 'test' );
	eq( oys_ts( $pass->expires_at ) + 7 * DAY_IN_SECONDS, oys_ts( OYS_Passes::get( $pass->id )->expires_at ), 'setting 0: no extension' );
	OYS_Settings::update( array( 'cancel_extend_days' => 7 ) );
} );

test( 'upgrade: no dollar-priced default passes on a site in forints', function () {
	$products = get_option( OYS_Products::OPTION );
	$currency = OYS_Settings::get( 'currency' );
	try {
		update_option( OYS_Products::OPTION, array( 'online-5' => array( 'name' => '5', 'kind' => 'online_pack', 'credits' => 5, 'validity_days' => 56, 'price_cents' => 1300000, 'active' => 1 ) ) );
		OYS_Settings::update( array( 'currency' => 'huf' ) );
		OYS_Products::add_missing_kinds();
		eq( array( 'online-5' ), array_keys( get_option( OYS_Products::OPTION ) ), 'nothing added' );
	} finally {
		OYS_Settings::update( array( 'currency' => $currency ) );
		update_option( OYS_Products::OPTION, $products );
	}
} );

test( 'calendar and weekly classes keep donation and pay-at-the-studio settings', function () {
	wp_set_current_user( 1 );
	// nine days ahead: clear of the sessions other tests create in the next few days (on a Sunday night one landed at 04:52
	// two days ahead and overlapped)
	$date = wp_date( 'Y-m-d', time() + 9 * DAY_IN_SECONDS );
	$req  = new WP_REST_Request( 'POST', '/oys/v1/admin/sessions' );
	// 05:00: clear of the sample timetable (Thursday and Saturday 07:30), whatever day the tests run on.
	$req->set_body_params( array( 'kind' => 'group', 'class_slug' => 'hatha-flow', 'date' => $date, 'start' => '05:00', 'duration' => 60, 'capacity' => 10, 'price' => 1000, 'pricing' => 'donation', 'pay_later' => 0, 'repeat' => 'weekly' ) );
	$res  = rest_do_request( $req )->get_data();
	eq( 'donation', $res['session']['pricing'], 'donation saved' );
	eq( false, $res['session']['pay_later'], 'pay at the studio off' );
	$tpl = OYS_Schedule::template( OYS_Schedule::get( $res['session']['id'] )->template_id );
	eq( 'donation', $tpl->pricing, 'weekly class is by donation' );
	global $wpdb;
	eq( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . OYS_Install::table( 'sessions' ) . " WHERE template_id = %d AND ( pricing <> 'donation' OR pay_later <> 0 )", $tpl->id ) ), 'every generated date too' );
	wp_set_current_user( 0 );
} );

test( 'app api: newsletter and the Facebook group link', function () {
	OYS_Settings::update( array( 'fb_group_url' => 'https://www.facebook.com/groups/485915674202871' ) );
	$u   = make_user( 'Nel' );
	$tok = OYS_App_API::issue_token( $u );
	[ , $me ] = api( 'POST', '/app/newsletter', array( 'subscribe' => true ), $tok );
	ok( $me['user']['newsletter'], 'subscribed' );
	eq( 'https://www.facebook.com/groups/485915674202871', $me['links']['community'], 'group link for the app' );
	[ , $me ] = api( 'POST', '/app/newsletter', array( 'subscribe' => false ), $tok );
	ok( ! $me['user']['newsletter'], 'unsubscribed' );
	ok( str_contains( OYS_Emails::preview( 'welcome' )[1], 'Facebook group' ), 'emails link the group' );
} );

/* ---------- Round 2: locations and the minimum number of people ---------- */

test( 'locations: rules by place, online, class override, events and privates', function () {
	OYS_Settings::update( array( 'min_people_default' => 2, 'decide_hours_default' => 3 ) );
	OYS_Locations::save_all( array(
		array( 'name' => 'Riverside Studio', 'address' => '1 River Rd', 'min_people' => 4, 'decide_hours' => 12 ),
		array( 'id' => 'online', 'name' => 'Online', 'min_people' => 3, 'decide_hours' => 2 ),
		array( 'name' => '' ),
	) );
	eq( array( 'riverside-studio', 'online' ), array_keys( OYS_Locations::all() ), 'places saved, empty rows dropped' );
	eq( array( 4, 12 ), OYS_Locations::rule( make_session( array( 'location' => 'riverside studio' ) ) ), 'place rule (name matched without case)' );
	eq( array( 3, 2 ), OYS_Locations::rule( make_session( array( 'format' => 'online', 'price' => 600 ) ) ), 'online rule' );
	eq( array( 2, 3 ), OYS_Locations::rule( make_session( array( 'location' => 'Beach' ) ) ), 'unknown place: defaults' );
	eq( array( 6, 1 ), OYS_Locations::rule( make_session( array( 'location' => 'Riverside Studio', 'min_people' => 6, 'decide_hours' => 1 ) ) ), 'the class sets its own' );
	eq( 0, OYS_Locations::rule( make_session( array( 'location' => 'Riverside Studio', 'min_people' => 0 ) ) )[0], 'minimum 0: always goes ahead' );
	eq( 0, OYS_Locations::rule( make_session( array( 'kind' => 'event' ) ) )[0], 'events only with their own minimum' );
	eq( 5, OYS_Locations::rule( make_session( array( 'kind' => 'event', 'min_people' => 5 ) ) )[0], 'event with a minimum' );
	eq( 0, OYS_Locations::rule( make_session( array( 'kind' => 'private', 'capacity' => 1, 'min_people' => 2 ) ) )[0], 'never for private sessions' );
	delete_option( OYS_Locations::OPTION );
} );

test( 'minimum: too few people → cancelled with other dates; enough → the class is on', function () {
	global $wpdb;
	OYS_Settings::update( array( 'min_people_default' => 2, 'decide_hours_default' => 3, 'min_nudge_hours' => 0 ) );
	$u     = make_user( 'Lou' );
	$pid   = OYS_Passes::grant( $u, array( 'credits' => 2 ) );
	$short = make_session( array( 'in_hours' => 2, 'location' => 'Beach' ) );
	$alt   = make_session( array( 'in_hours' => 50, 'location' => 'Beach' ) );
	OYS_Bookings::book_with_credit( $u, $short, false );
	$fine  = make_session( array( 'in_hours' => 2.5, 'location' => 'Beach' ) );
	OYS_Bookings::book_party( make_user(), $fine, array( 'method' => 'comp', 'guests' => guests( 'Kim' ), 'notify' => false ) );
	$later = make_session( array( 'in_hours' => 30, 'location' => 'Beach' ) );
	OYS_Bookings::book_manual( make_user(), $later, 'comp', false );
	$log = sent_mails( fn() => OYS_Locations::run() );
	eq( 'cancelled', OYS_Schedule::get( $short->id )->status, 'one person of two: cancelled' );
	eq( 2, (int) OYS_Schedule::get( $short->id )->min_state, 'marked as cancelled for too few people' );
	eq( 2, OYS_Passes::balance( $u, 'class' ), 'the class is back on the pass' );
	$mine = array_values( array_filter( $log, fn( $m ) => get_userdata( $u )->user_email === $m['to'] ) );
	eq( 1, count( $mine ), 'the customer gets one email' );
	ok( str_contains( $mine[0]['html'], 'not enough people signed up' ), 'it says why' );
	ok( str_contains( $mine[0]['html'], oys_book_url( $fine->id ) ), 'with the next date of the class at the same place' );
	ok( str_contains( $mine[0]['html'], 'Join another class instead' ), 'under "join another class"' );
	ok( str_contains( $mine[0]['html'], 'bring a friend' ), 'and a bring-a-friend tip' );
	ok( (bool) array_filter( $log, fn( $m ) => str_starts_with( $m['subject'], '[Studio] Cancelled automatically:' ) ), 'the studio is told' );
	eq( 'scheduled', OYS_Schedule::get( $fine->id )->status, 'two people (with a guest): goes ahead' );
	eq( 1, (int) OYS_Schedule::get( $fine->id )->min_state, 'marked as confirmed' );
	ok( (bool) array_filter( $log, fn( $m ) => str_starts_with( $m['subject'], '[Studio] Class is on:' ) ), 'the studio hears it is on' );
	eq( 0, (int) OYS_Schedule::get( $later->id )->min_state, 'not decided before its time' );
	eq( 0, count( array_filter( sent_mails( fn() => OYS_Locations::run() ), fn( $m ) => str_contains( $m['subject'], 'Hatha' ) && in_array( $m['to'], array( get_userdata( $u )->user_email ), true ) ) ), 'decided once' );
	// Moving a confirmed class decides it again.
	OYS_Schedule::save( array( 'starts_at' => oys_utc_plus( 26 * HOUR_IN_SECONDS ), 'ends_at' => oys_utc_plus( 27 * HOUR_IN_SECONDS ) ), $fine->id );
	eq( 0, (int) OYS_Schedule::get( $fine->id )->min_state, 'moved: decided again later' );
	// Empty class: cancelled quietly.
	$empty = make_session( array( 'in_hours' => 1.5, 'location' => 'Beach' ) );
	OYS_Locations::run();
	eq( 'cancelled', OYS_Schedule::get( $empty->id )->status, 'nobody booked: cancelled' );
} );

test( 'Áron, 15 December: automatic cancelling off – every class goes ahead, the minimum stays in the texts', function () {
	OYS_Settings::update( array( 'min_people_default' => 3, 'decide_hours_default' => 3, 'min_nudge_hours' => 12, 'min_auto_cancel' => 0 ) );
	try {
		$u     = make_user( 'Noa' );
		$short = make_session( array( 'in_hours' => 2, 'location' => 'Beach' ) );
		OYS_Bookings::book_manual( $u, $short, 'comp', false );
		$soon  = make_session( array( 'in_hours' => 10, 'location' => 'Beach' ) );
		OYS_Bookings::book_manual( $u, $soon, 'comp', false );
		$empty = make_session( array( 'in_hours' => 1.5, 'location' => 'Beach' ) );
		$log   = sent_mails( fn() => OYS_Locations::run() );
		eq( array( 'scheduled', 1 ), array( OYS_Schedule::get( $short->id )->status, (int) OYS_Schedule::get( $short->id )->min_state ), 'one person of three: the class goes ahead' );
		eq( 'scheduled', OYS_Schedule::get( $empty->id )->status, 'nobody booked yet: still on' );
		eq( 0, count( array_filter( $log, fn( $m ) => get_userdata( $u )->user_email === $m['to'] ) ), 'no cancellation, no „bring a friend” email to the guest (its text says the class may be cancelled)' );
		$studio = array_values( array_filter( $log, fn( $m ) => str_starts_with( $m['subject'], '[Studio] Class is on:' ) && str_contains( $m['subject'], 'Beach' ) ) );
		ok( $studio && str_contains( $studio[0]['html'], 'automatic cancelling is switched off' ), 'the studio hears how many are booked, and why it still goes ahead' );
		ok( ! array_filter( $log, fn( $m ) => str_contains( $m['subject'], 'Cancelled automatically' ) ), 'nothing cancelled' );
		ok( str_contains( OYS_Locations::notice( OYS_Schedule::get( $soon->id ) ), 'goes ahead with 3 or more people' ), 'the booking page still says the minimum (the texts stay)' );
		eq( 'Csak 1 fő foglalt (a minimum 3), de az automatikus lemondás ki van kapcsolva, ezért az óra megy.', OYS_I18n::with( 'hu', fn() => sprintf( _n( 'Only %1$d person is booked (minimum %2$d), but automatic cancelling is switched off, so the class goes ahead.', 'Only %1$d people are booked (minimum %2$d), but automatic cancelling is switched off, so the class goes ahead.', 1, 'olivia-studio' ), 1, 3 ) ), 'in Hungarian' );
		// the online site: switched off once with the update; a new online site starts without it
		require_once get_template_directory() . '/inc/demo-import.php';
		OYS_Settings::update( array( 'min_auto_cancel' => 1 ) );
		update_option( 'oy_edition', 'hu-online' );
		delete_option( 'oy_min_1215_rev' );
		$m = oy_migrate_min_1215();
		eq( 0, (int) OYS_Settings::get( 'min_auto_cancel' ), 'oliviajoga.online: off with the update' );
		ok( $m && ! oy_migrate_min_1215(), '… once (switched back on in the studio, it stays on)' );
		// the update runs while the older plugin is still loaded: the setting is not saved yet → it counts as on, goes off
		$opt = get_option( OYS_Settings::OPTION );
		unset( $opt['min_auto_cancel'] );
		update_option( OYS_Settings::OPTION, $opt );
		update_option( 'oy_min_1215_rev', '2026-12-15' ); // the first run, which took the missing setting for „off”
		$m2  = oy_migrate_min_1215();
		$opt = get_option( OYS_Settings::OPTION );
		ok( $m2 && isset( $opt['min_auto_cancel'] ) && 0 === (int) $opt['min_auto_cancel'], '… also when the setting was not saved yet (the older plugin still loaded during the update)' );
		update_option( 'oy_edition', 'fort-myers' );
		$data = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
		eq( 0, $data['setup']['studio']['min_auto_cancel'] ?? null, 'a new online site starts without it' );
		ok( str_contains( (string) file_get_contents( OYS_DIR . 'includes/admin/class-admin.php' ), "name=\"min_auto_cancel\"" ), 'Studio → Locations: the switch' );
	} finally {
		OYS_Settings::update( array( 'min_people_default' => 2, 'min_nudge_hours' => 12, 'min_auto_cancel' => 1 ) );
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'minimum: bring-a-friend email before the decision, once', function () {
	OYS_Settings::update( array( 'min_people_default' => 3, 'decide_hours_default' => 3, 'min_nudge_hours' => 12 ) );
	$u = make_user( 'Fay' );
	$s = make_session( array( 'in_hours' => 10, 'location' => 'Beach' ) );
	OYS_Bookings::book_manual( $u, $s, 'comp', false, true, 'online' );
	$log  = sent_mails( fn() => OYS_Locations::run() );
	$mine = array_values( array_filter( $log, fn( $m ) => get_userdata( $u )->user_email === $m['to'] ) );
	eq( 1, count( $mine ), 'bring-a-friend email' );
	eq( 'Hatha Flow needs 2 more people', $mine[0]['subject'], 'says how many are missing' );
	ok( str_contains( $mine[0]['html'], oys_book_url( $s->id ) ), 'with the link to share' );
	eq( 'scheduled', OYS_Schedule::get( $s->id )->status, 'not decided yet' );
	eq( 0, count( array_filter( sent_mails( fn() => OYS_Locations::run() ), fn( $m ) => get_userdata( $u )->user_email === $m['to'] ) ), 'sent once' );
	ok( str_contains( OYS_Locations::notice( OYS_Schedule::get( $s->id ) ), 'goes ahead with 3 or more people' ), 'booking page explains the minimum' );
	ok( preg_match( '/cancelled \d+ hours? before it starts/', OYS_Locations::notice( OYS_Schedule::get( $s->id ) ) ), 'how many hours before the class, not a day and an hour (Áron: „ne szer 15-ig, hanem előtte 3 órával”)' );
	OYS_Settings::update( array( 'min_people_default' => 2, 'min_nudge_hours' => 12 ) );
} );

test( 'minimum: set in the calendar, kept by weekly classes', function () {
	wp_set_current_user( 1 );
	$req = new WP_REST_Request( 'POST', '/oys/v1/admin/sessions' );
	$req->set_body_params( array( 'kind' => 'group', 'class_slug' => 'hatha-flow', 'date' => wp_date( 'Y-m-d', time() + 9 * DAY_IN_SECONDS ), 'start' => '06:30', 'duration' => 60, 'capacity' => 10, 'price' => 2500, 'min_people' => 4, 'decide_hours' => 12, 'repeat' => 'weekly' ) );
	$res = rest_do_request( $req )->get_data();
	eq( 4, $res['session']['min_people'], 'minimum saved' );
	eq( 12, $res['session']['minimum']['hours'], 'decision 12 hours before' );
	$tpl = OYS_Schedule::template( OYS_Schedule::get( $res['session']['id'] )->template_id );
	eq( array( 4, 12 ), array( (int) $tpl->min_people, (int) $tpl->decide_hours ), 'weekly class keeps it' );
	$req = new WP_REST_Request( 'POST', '/oys/v1/admin/sessions/' . $res['session']['id'] );
	$req->set_body_params( array_merge( $res['session'], array( 'min_people' => '', 'decide_hours' => '' ) ) );
	$res = rest_do_request( $req )->get_data();
	eq( null, $res['session']['min_people'], 'cleared: back to the location default' );
	wp_set_current_user( 0 );
} );

/* ---------- Round 3: coupons, birthday, loyalty draw, newsletter, AI drafts ---------- */

test( 'coupons: validate, discount lines, count a use when paid, 100% needs no Stripe', function () {
	$u  = make_user( 'Cora' );
	$u2 = make_user( 'Other' );
	$id = OYS_Coupons::create( array( 'code' => 'spring-20', 'kind' => 'percent', 'value' => 20, 'max_uses' => 1 ) );
	eq( 'SPRING-20', OYS_Coupons::get( $id )->code, 'codes are upper case' );
	ok( is_wp_error( OYS_Coupons::create( array( 'code' => 'SPRING-20' ) ) ), 'codes are unique' );
	ok( is_wp_error( OYS_Coupons::validate( 'nope', $u, 'passes' ) ), 'unknown code refused' );
	[ $order, $lines ] = OYS_Coupons::for_checkout( ' spring-20 ', $u, 'passes', array( 'amount_cents' => 11000, 'description' => '5-class pass', 'type' => 'pack' ), array( array( '5-class pass', '', 11000, 1 ) ) );
	eq( 8800, $order['amount_cents'], '20% off $110' );
	eq( 8800, $lines[0][2], 'receipt line discounted' );
	ok( str_contains( $lines[0][1], 'SPRING-20' ), 'receipt shows the code' );
	eq( 2200, $order['meta']['discount_cents'], 'discount stored on the order' );
	// Fixed amount across a party (host + 2 guests at $25): $10 comes off.
	$amt = OYS_Coupons::get( OYS_Coupons::create( array( 'kind' => 'amount', 'value' => 1000, 'applies' => 'classes' ) ) );
	[ $l2, $off ] = OYS_Coupons::apply_lines( $amt, array( array( 'Class', '', 2500, 1 ), array( 'Guests', '', 2500, 2 ) ) );
	eq( 1000, $off, '$10 off in total' );
	ok( is_wp_error( OYS_Coupons::validate( $amt->code, $u, 'passes' ) ), 'a classes code is refused for passes' );
	// Personal code.
	$mine = OYS_Coupons::create( array( 'kind' => 'percent', 'value' => 15, 'user_id' => $u ) );
	ok( is_wp_error( OYS_Coupons::validate( OYS_Coupons::get( $mine )->code, $u2, 'classes' ) ), 'someone else\'s code refused' );
	// Used once when the order is paid.
	$oid = OYS_Orders::create( array_merge( $order, array( 'user_id' => $u, 'product_id' => 'pack-5' ) ) );
	OYS_Orders::mark_paid( $oid );
	eq( 1, (int) OYS_Coupons::get( $id )->used, 'use counted' );
	ok( is_wp_error( OYS_Coupons::validate( 'SPRING-20', $u, 'passes' ) ), 'used up' );
	// 100% off: fulfilled without Stripe.
	$free = OYS_Coupons::get( OYS_Coupons::create( array( 'kind' => 'percent', 'value' => 100, 'applies' => 'passes' ) ) );
	[ $o3, $l3 ] = OYS_Coupons::for_checkout( $free->code, $u, 'passes', array( 'user_id' => $u, 'type' => 'pack', 'product_id' => 'pack-5', 'description' => '5-class pass', 'amount_cents' => 11000 ), array( array( '5-class pass', '', 11000, 1 ) ) );
	$calls = count( $GLOBALS['stripe_calls'] );
	$url   = OYS_Stripe::start_checkout( OYS_Orders::create( $o3 ), '5-class pass', '', $l3 );
	ok( str_contains( $url, 'oys_return=success' ), 'straight to the thank-you page' );
	eq( $calls, count( $GLOBALS['stripe_calls'] ), 'Stripe not called' );
	eq( 5 + 5, OYS_Passes::balance( $u, 'class' ), 'both passes in the account' );
} );

test( 'birthday: code on the day, once a year, filled in at checkout', function () {
	OYS_Settings::update( array( 'birthday_on' => 1, 'birthday_percent' => 25, 'birthday_days' => 30 ) );
	$u = make_user( 'Bibi' );
	OYS_Rewards::set_birthday( $u, (int) wp_date( 'n' ), (int) wp_date( 'j' ) );
	$o = make_user( 'NotToday' );
	OYS_Rewards::set_birthday( $o, (int) wp_date( 'n', time() + 5 * DAY_IN_SECONDS ), (int) wp_date( 'j', time() + 5 * DAY_IN_SECONDS ) );
	OYS_Rewards::set_birthday( make_user(), 2, 31 );
	$log  = sent_mails( fn() => OYS_Rewards::send_birthdays() );
	$mine = array_values( array_filter( $log, fn( $m ) => get_userdata( $u )->user_email === $m['to'] ) );
	eq( 1, count( $mine ), 'birthday email' );
	eq( 'Happy birthday, Bibi!', $mine[0]['subject'], 'subject' );
	$c = OYS_Coupons::for_user( $u );
	eq( 1, count( $c ), 'a personal code' );
	eq( 25, (int) $c[0]->value, '25% off' );
	ok( str_contains( $mine[0]['html'], $c[0]->code ), 'the code is in the email' );
	eq( 0, count( OYS_Coupons::for_user( $o ) ), 'not before the day' );
	eq( '', OYS_Rewards::birthday( make_user() ), 'optional' );
	eq( 0, count( array_filter( sent_mails( fn() => OYS_Rewards::send_birthdays() ), fn( $m ) => get_userdata( $u )->user_email === $m['to'] ) ), 'once a year' );
} );

test( 'loyalty draw: a ticket per class, weighted draw once, prize and anonymous newsletter', function () {
	global $wpdb;
	OYS_Settings::update( array( 'raffle_period' => 'half', 'raffle_prize' => 'pack-5', 'raffle_announce' => 1 ) );
	// Periods follow the calendar.
	$jan = ( new DateTimeImmutable( '2026-02-10 12:00', wp_timezone() ) )->getTimestamp();
	$p   = OYS_Rewards::period( $jan );
	eq( '2026-H1', $p[0], 'first half-year key' );
	eq( '2026-07-01', wp_date( 'Y-m-d', oys_ts( $p[2] ) ), 'ends on July 1' );
	eq( '2026-Q1', OYS_Rewards::period( $jan, 3 )[0], 'quarters' );
	// Last period: Ann came to 3 classes, Ben to 1 (plus a missed one that doesn't count).
	[ $key, $start, $end ] = OYS_Rewards::period( oys_ts( OYS_Rewards::period()[1] ) - DAY_IN_SECONDS );
	$wpdb->delete( OYS_Install::table( 'raffles' ), array( 'period_key' => $key ) );
	update_option( OYS_Rewards::SINCE, $start ); // the draw was on in that period
	// The test site's own bookings in that period are set aside (rolled back after the test), so only Ann and Ben are in the hat.
	$wpdb->query( $wpdb->prepare( 'UPDATE ' . OYS_Install::table( 'bookings' ) . ' b JOIN ' . OYS_Install::table( 'sessions' ) . " s ON s.id = b.session_id SET b.status = 'cancelled' WHERE s.ends_at >= %s AND s.ends_at < %s", $start, $end ) );
	$ann = make_user( 'Ann' );
	$ben = make_user( 'Ben' );
	update_user_meta( $ann, 'oys_marketing', '1' );
	$past = function ( $user, $status ) use ( $start ) {
		global $wpdb;
		$s  = make_session();
		$t  = oys_ts( $start ) + 7 * DAY_IN_SECONDS + wp_rand( 0, 1000 ) * 60;
		$wpdb->update( OYS_Install::table( 'sessions' ), array( 'starts_at' => gmdate( 'Y-m-d H:i:s', $t ), 'ends_at' => gmdate( 'Y-m-d H:i:s', $t + 3600 ) ), array( 'id' => $s->id ) );
		$id = OYS_Bookings::book_manual( $user, $s->id, 'comp', false, true );
		OYS_Bookings::set_attendance( $id, $status );
	};
	$past( $ann, 'attended' );
	$past( $ann, 'attended' );
	$past( $ann, 'attended' );
	$past( $ben, 'attended' );
	$past( $ben, 'no_show' );
	// A deleted account's classes don't count: the prize and the email would go nowhere.
	$gone = make_user( 'Gone' );
	$past( $gone, 'attended' );
	$past( $gone, 'attended' );
	$wpdb->delete( $wpdb->users, array( 'ID' => $gone ) );
	clean_user_cache( $gone );
	$rows = array_column( array_map( fn( $r ) => (array) $r, OYS_Rewards::standings( $start, $end ) ), 'tickets', 'user_id' );
	eq( 3, (int) $rows[ $ann ], 'Ann: 3 tickets' );
	eq( 1, (int) $rows[ $ben ], 'Ben: 1 ticket (no-show not counted)' );
	ok( ! isset( $rows[ $gone ] ) && 2 === count( $rows ), 'a deleted account\'s classes are not in the hat' );
	$before = OYS_Passes::balance( $ann, 'class' ) + OYS_Passes::balance( $ben, 'class' );
	$log    = sent_mails( function () use ( &$draw ) { $draw = OYS_Rewards::run_draw(); } );
	ok( $draw && in_array( (int) $draw->winner_id, array_map( 'intval', array_keys( $rows ) ), true ), 'a winner among those with tickets' );
	eq( array_sum( $rows ), (int) $draw->tickets_total, 'all tickets in the hat' );
	eq( $before + 5, OYS_Passes::balance( $ann, 'class' ) + OYS_Passes::balance( $ben, 'class' ), 'the winner got a 5-class pass' );
	ok( (bool) array_filter( $log, fn( $m ) => str_starts_with( $m['subject'], 'You won:' ) ), 'winner emailed' );
	$n = OYS_Newsletter::get( $draw->newsletter_id );
	ok( $n && 'sending' === $n->status, 'announcement newsletter queued' );
	ok( ! str_contains( $n->body, 'Ann' ) && ! str_contains( $n->body, 'Ben' ), 'without names' );
	ok( null === OYS_Rewards::run_draw(), 'drawn once' );
	// Many draws: each ticket is one chance (Ann should win about 3 in 4).
	$wins = 0;
	$pool = array( (object) array( 'user_id' => 1, 'tickets' => 3 ), (object) array( 'user_id' => 2, 'tickets' => 1 ) );
	for ( $i = 0; $i < 2000; $i++ ) {
		$wins += 1 === (int) OYS_Rewards::pick( $pool )->user_id ? 1 : 0;
	}
	ok( $wins > 1380 && $wins < 1620, "weighted by tickets (3 of 4 tickets won $wins of 2000)" );
	eq( 0, OYS_Rewards::tickets( $ann ), 'new period: tickets start again' );
} );

test( 'loyalty draw: it counts from the period it was switched on in – the period that just ended is not drawn („Most nem fut le sorsolás, mostantól fut június végéig”)', function () {
	global $wpdb;
	OYS_Settings::update( array( 'raffle_period' => 'half', 'raffle_prize' => 'pack-5', 'raffle_announce' => 1 ) );
	delete_option( OYS_Rewards::SINCE );
	[ $key, $start ] = OYS_Rewards::period( oys_ts( OYS_Rewards::period()[1] ) - DAY_IN_SECONDS );
	$wpdb->delete( OYS_Install::table( 'raffles' ), array( 'period_key' => $key ) );
	$u = make_user( 'Early' );
	$s = make_session();
	$t = oys_ts( $start ) + 9 * DAY_IN_SECONDS;
	$wpdb->update( OYS_Install::table( 'sessions' ), array( 'starts_at' => gmdate( 'Y-m-d H:i:s', $t ), 'ends_at' => gmdate( 'Y-m-d H:i:s', $t + 3600 ) ), array( 'id' => $s->id ) );
	OYS_Bookings::set_attendance( OYS_Bookings::book_manual( $u, $s->id, 'comp', false, true ), 'attended' );
	$before = OYS_Passes::balance( $u, 'class' );
	$log    = sent_mails( function () use ( &$d ) { $d = OYS_Rewards::run_draw(); } );
	ok( null === $d && ! array_filter( $log, fn( $m ) => str_starts_with( $m['subject'], 'You won:' ) ), 'the update arrives after the period ended: no draw, nobody wins, no email' );
	eq( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . OYS_Install::table( 'raffles' ) . ' WHERE period_key = %s', $key ) ), '… nothing written for that period (no announcement newsletter either)' );
	eq( $before, OYS_Passes::balance( $u, 'class' ), '… no prize' );
	eq( OYS_Rewards::period()[1], get_option( OYS_Rewards::SINCE ), 'it counts from the start of this period' );
	ok( null === OYS_Rewards::run_draw(), '… and stays so on the next cron run' );
	// 1 January 2027 on the live site: it counts from midnight, the first draw after the end of June
	$jan1 = ( new DateTimeImmutable( '2027-01-01 00:30', wp_timezone() ) )->getTimestamp();
	[ , $s1, $e1 ] = OYS_Rewards::period( $jan1 );
	eq( '2027-01-01 00:00', wp_date( 'Y-m-d H:i', oys_ts( $s1 ) ), 'on 1 January it counts from midnight' );
	eq( '2027-07-01', wp_date( 'Y-m-d', oys_ts( $e1 ) ), '… and the first draw is on 1 July' );
	// the settings: off forgets the start, on again counts from this period; a change of length keeps it
	update_option( OYS_Rewards::SINCE, '2020-01-01 00:00:00' );
	OYS_Rewards::settings_saved( true );
	eq( '2020-01-01 00:00:00', get_option( OYS_Rewards::SINCE ), 'saved while on: the start stays' );
	OYS_Settings::update( array( 'raffle_period' => 'off' ) );
	OYS_Rewards::settings_saved( true );
	ok( false === get_option( OYS_Rewards::SINCE ) && '' === OYS_Rewards::since(), 'switched off: the start is forgotten' );
	OYS_Settings::update( array( 'raffle_period' => 'half' ) );
	OYS_Rewards::settings_saved( false );
	eq( OYS_Rewards::period()[1], get_option( OYS_Rewards::SINCE ), 'switched on again: it counts from the start of this period' );
	$adm = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/admin/class-admin.php' );
	ok( str_contains( $adm, 'OYS_Rewards::settings_saved( $was_on );' ) && str_contains( $adm, "'The draw counts classes from %1\$s: the first draw is on %2\$s.'" ), 'the admin: saving the settings and the „draw now” button know it' );
	$po = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/languages/olivia-studio-hu_HU.po' );
	ok( str_contains( $po, 'msgid "The draw counts classes from %1$s: the first draw is on %2$s."' . "\n" . 'msgstr "A sorsolás %1$s óta számolja az órákat: az első sorsolás %2$s."' ), '… in Hungarian' );
} );

test( '19 Dec: the decorative circles in the palette\'s full colours, not pastel („mindenhol használd az alap élénk színeket”)', function () {
	$css  = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	$at   = strpos( $css, '„ahol ilyen díszítő körök vannak az oldalon' );
	ok( false !== $at, 'the block is in the online stylesheet' );
	$tail = substr( $css, (int) $at );
	ok( ! str_contains( $tail, 'color-mix(' ), '… after it, nothing is mixed with white again' );
	foreach ( array(
		'.oj-modules:not(.oj-modules--why) li::before { background: var(--dot); }' => 'the corner circles of the tiles (Légzőtorna …)',
		'.entry .oj-opening::before, .entry .oj-poses::before { background: var(--edge); }' => 'the circle of the class page\'s opening card (Online magánórák)',
		'.oj-area::before { background: var(--tone); }' => 'the „Rólam” area cards',
		'.entry .oj-flow__n { background: var(--c); }' => 'the numbered steps (1–6)',
		'.steps li:nth-child(4n + 3)::before { background: var(--forest); color: #fff; }' => 'the home steps: the green one is Evergreen with a white number',
		'.oj-guide__box .way__art .wa-1, .oj-guide__box .way__art .wa-2, .oj-guide__box .way__art .wa-3 { opacity: 1; }' => 'the little pictures of the class boxes at full strength',
		'.entry .oj-path ol li:nth-child(4n):not(:last-child)::before { background: var(--paper); }' => 'on the Evergreen band a Platinum dot; „Ma” keeps its ring',
	) as $rule => $what ) {
		ok( str_contains( $tail, $rule ), $what );
	}
	ok( str_contains( $tail, '.oj-ways p:nth-child(4)::before { background-color: var(--forest); background-image: url("' ) && str_contains( $tail, "stroke='%23FFFFFF'" ), 'the fourth „Rólam” icon on Evergreen, drawn in white' );
	ok( str_contains( $tail, '.oj-callback::before { right: -40px; top: -40px; width: 96px; height: 96px; background: var(--pink); }' ), 'the call-back circle smaller, off the Magenta button' );
	ok( str_contains( $tail, '.entry .credential:not(.credential--aside)::before { top: auto; bottom: -40px;' ), 'the training card\'s circle in the empty lower corner, off the logo' );
	foreach ( array( '--tangerine' => '#FFAC81', '--pink' => '#E63462', '--sun' => '#FFDF22', '--forest' => '#002E2C' ) as $var => $hex ) {
		ok( (bool) preg_match( '/' . preg_quote( $var, '/' ) . ':\s*' . preg_quote( $hex, '/' ) . '/i', $css ), $var . ' is the palette\'s ' . $hex );
	}
} );

test( '19 Dec: the pastel pink → the card\'s Tangerine, the light yellows → the cream of „Vár a matracod”', function () {
	$css  = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	$at   = strpos( $css, '„Ahol pedig a pasztell rózsaszín van mindenhol cseréld ezekre a színre”' );
	ok( false !== $at, 'the block is in the online stylesheet' );
	$tail = substr( $css, (int) $at );
	ok( str_contains( $tail, ':root { --pink-soft: var(--tangerine); }' ), 'the pastel pink is Tangerine Dream everywhere it is used' );
	foreach ( array(
		'.entry .oj-lines--pink { background: var(--tangerine); }'                   => 'the „Szerdánként” box',
		'.entry ol.oj-flow > li:nth-child(4n + 2) > p { background: var(--tangerine); }' => 'the pink steps of the 1–6 flow',
		'.oj-price--pair { --bg: var(--tangerine); }'                                => 'the „Párban” prices',
		'.entry .oj-opening--pink::before { background: var(--pink); }'               => 'a Tangerine circle on the new Tangerine turns Magenta',
		'body .oys-gift-group--pink { --g-bg: var(--tangerine); --g-line: var(--tangerine); }' => 'the gift page\'s pink group (the plugin)',
		'body .oys-pair:not(:has(input:checked)) { background: var(--tangerine); }'   => 'the „Párban” switch while it is off',
		'.entry .oj-lines--lilac, .entry .oj-lines--sun { background: var(--sun-soft); }' => 'the yellow boxes: the cream',
		'.oj-intro-wave > .oj-blob:not(.oj-brush) .oj-blob__back { fill: var(--sun-soft); }' => 'the wave behind the home photo: the cream',
	) as $rule => $what ) {
		ok( str_contains( $tail, $rule ), $what );
	}
	ok( ! str_contains( $tail, 'color-mix(' ) && ! preg_match( '/#FCE4EA|#FFEF91|#FFF7D1/i', $tail ), '… no new pastel mixes in it' );
	ok( (bool) preg_match( '/--sun-soft:\s*#FFF4C2/i', $css ) && (bool) preg_match( '/--tangerine:\s*#FFAC81/i', $css ), 'the two colours: the cream #FFF4C2 and Tangerine Dream #FFAC81' );
} );

test( 'Áron 18 Dec: the newsletter designed – logo (no „Newsletter · month” since 19 Dec), pictures, quotes and lines from the editor, the live preview', function () {
	// the format: a picture line, a quote, a line, a list with bullets in the accent colour
	$html = OYS_Newsletter::render( "Szia!\n\n![Olívia a folyóparton](https://example.test/river.jpg)\n\n> Ha csak 5 perced van,\n> az is gyakorlás.\n\n---\n\n- egy\n- kettő\nés egy sor utána" );
	ok( preg_match( '/<img src="https:\/\/example\.test\/river\.jpg" alt="Olívia a folyóparton"[^>]*width:100%/', $html ), 'a picture across the card, with its description' );
	ok( str_contains( $html, 'border-left:3px solid #D0457F' ) && str_contains( $html, 'Ha csak 5 perced van,<br>az is gyakorlás.' ), 'a quote: a highlighted box, its lines kept' );
	ok( str_contains( $html, 'border-top:1px solid' ), 'a line' );
	ok( 2 === substr_count( $html, '<li ' ) && str_contains( $html, '<p style="margin:0 0 16px">és egy sor utána</p>' ), 'a list, and the line after it a paragraph of its own' );
	$bad = OYS_Newsletter::render( '![x](javascript:alert(1))' . "\n\n" . '![y](/relative.jpg)' );
	ok( ! str_contains( $bad, '<img' ) && ! str_contains( $bad, 'href="javascript' ), 'only a web address is a picture; anything else stays plain text' );
	// the frame: the logo (a site's own), the month, the accent button, why it came, the unsubscribe link
	add_filter( 'oys_email_logo', $logo = fn() => array( 'https://example.test/logo.png', 150 ) );
	$n = (object) array( 'subject' => 'Decemberi órák', 'preheader' => 'Szerdánként', 'body' => "Szia {first_name}!\n\n{password_button}", 'button_label' => 'Foglalok', 'button_url' => 'https://example.test/book' );
	$u = make_user( 'Kata' );
	[ $subject, $mail ] = OYS_Newsletter::email_for( $n, $u );
	remove_filter( 'oys_email_logo', $logo );
	ok( str_contains( $mail, 'data-newsletter="1"' ) && str_contains( $mail, '<img src="https://example.test/logo.png" width="150"' ), 'the logo at the top' );
	ok( ! str_contains( $mail, 'Newsletter · ' ) && ! str_contains( $mail, 'Hírlevél · ' ) && ! str_contains( $mail, 'width:26px;height:2px' ), '19 Dec, „ez nem kell, ezeket szedjük ki”: no „Newsletter · month” line, no dash over the title' );
	ok( preg_match( '/oys-nl-card[^>]*>\s*<h1 /', $mail ), '… the card starts with the title' );
	ok( str_contains( $mail, '>Decemberi órák</h1>' ) && str_contains( $mail, 'Szia Kata!' ) && str_contains( $mail, 'Set my password</a>' ), 'the title, the name, the password button' );
	ok( preg_match( '/<a href="https:\/\/example\.test\/book"[^>]*>Foglalok<\/a>/', $mail ) && str_contains( $mail, 'oys_unsub=' . $u . '.' ), 'the button and the reader\'s own unsubscribe link' );
	ok( str_contains( $mail, 'You are getting this email as a guest or a newsletter subscriber.' ) || str_contains( $mail, 'Ezt a levelet' ), 'why it came' );
	ok( ! preg_match( '/<img[^>]+(avatar|portrait)/i', $mail ), 'no photo of its own (Áron: „fotó nem kell bele”)' );
	// the editor's live preview: the studio only, the letter as typed (not saved)
	$req = new WP_REST_Request( 'POST', '/oys/v1/newsletters/preview' );
	$req->set_body_params( array( 'subject' => 'Próba', 'body' => "## Cím\n\n![k](https://example.test/k.jpg)" ) );
	ok( in_array( rest_do_request( $req )->get_status(), array( 401, 403 ), true ), 'the preview: not for a visitor' );
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	$before = count( OYS_Newsletter::query( 500 ) );
	$res    = rest_do_request( $req );
	wp_set_current_user( 0 );
	ok( 200 === $res->get_status() && 'Próba' === $res->get_data()['subject'] && str_contains( $res->get_data()['html'], '<img src="https://example.test/k.jpg"' ) && str_contains( $res->get_data()['html'], 'oys_unsub=preview' ), 'the preview: the letter as typed, with a harmless unsubscribe link' );
	eq( $before, count( OYS_Newsletter::query( 500 ) ), '… and nothing is saved' );
	// the editor page: the toolbar, the picture button, the live preview, the script
	$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/admin/class-admin.php' );
	ok( str_contains( $admin, "\$tool( 'image', __( 'Picture'" ) && str_contains( $admin, 'data-nl-preview' ) && str_contains( $admin, "wp_enqueue_media()" ), 'the editor: toolbar with a picture button, live preview, the media library' );
	ok( str_contains( $admin, '<svg class="oys-nl__ico"' ) && ! str_contains( $admin, "dashicons-' . \$icon" ), '19 Dec, „ezeken még igazíts”: drawn icons on the toolbar, not the icon font (they sat low on some systems)' );
	$css = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/assets/admin.css' );
	ok( str_contains( $css, '.wp-core-ui .oys-nl__tools .button { display: inline-flex; align-items: center;' ) && str_contains( $css, 'height: 32px; min-height: 32px; margin: 0;' ) && str_contains( $css, 'line-height: 1;' ), '… every size of the buttons set, so WordPress\'s own (taller) button rules can not push the icon and the label apart' );
	$js = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/assets/newsletter-editor.js' );
	ok( str_contains( $js, "block( '![' + alt + '](' + src + ')' )" ) && str_contains( $js, 'newsletters/preview' ) === false && str_contains( $js, 'OYS_NL.preview' ) && str_contains( $js, 'beforeunload' ), 'the script: pictures from the library, the preview, the reminder before leaving' );
} );

test( 'newsletter: format, queue in batches, unsubscribe, subscribers only', function () {
	$html = OYS_Newsletter::render( "Hi {first_name},\n\n## New class\nSunday sunrise **on the beach**.\n\n- One\n- Two\n\n[Book now](https://example.test/book) or https://example.test" );
	ok( str_contains( $html, '<h2' ) && str_contains( $html, '<b>on the beach</b>' ) && str_contains( $html, '<li' ) && str_contains( $html, 'href="https://example.test/book"' ), 'headings, bold, lists and links' );
	ok( ! str_contains( OYS_Newsletter::render( '<script>x</script>' ), '<script>' ), 'escaped' );
	$a = make_user( 'Sub' );
	$b = make_user( 'NoSub' );
	$c = make_user( 'Sub2' );
	update_user_meta( $a, 'oys_marketing', '1' );
	update_user_meta( $c, 'oys_marketing', '1' );
	$id = OYS_Newsletter::save( array( 'subject' => 'News for {first_name}', 'body' => "Hi {first_name},\n\nclasses!", 'button_label' => 'Book', 'button_url' => 'https://example.test/book' ) );
	$subs = count( OYS_Newsletter::subscribers() );
	eq( $subs, OYS_Newsletter::send( $id ), 'queued for every subscriber' );
	ok( is_wp_error( OYS_Newsletter::send( $id ) ), 'sent once' );
	update_user_meta( $c, 'oys_marketing', '' ); // Unsubscribed after it was queued.
	$log = sent_mails( fn() => OYS_Newsletter::process_queue( 1000 ) );
	$to  = array_column( $log, 'to' );
	ok( in_array( get_userdata( $a )->user_email, $to, true ), 'subscriber emailed' );
	ok( ! in_array( get_userdata( $b )->user_email, $to, true ) && ! in_array( get_userdata( $c )->user_email, $to, true ), 'nobody else' );
	$mine = array_values( array_filter( $log, fn( $m ) => get_userdata( $a )->user_email === $m['to'] ) )[0];
	eq( 'News for Sub', $mine['subject'], 'personal subject' );
	ok( str_contains( $mine['html'], 'oys_unsub=' . $a . '.' ), 'unsubscribe link' );
	eq( 'sent', OYS_Newsletter::get( $id )->status, 'done' );
	eq( 0, count( sent_mails( fn() => OYS_Newsletter::process_queue( 1000 ) ) ), 'nothing sent twice' );
	// The unsubscribe link works without logging in; a forged one doesn't.
	preg_match( '/oys_unsub=([0-9]+\.[a-f0-9]+)/', $mine['html'], $m );
	$_GET['oys_unsub'] = $a . '.bad';
	add_filter( 'wp_die_handler', fn() => function ( $msg, $t, $args ) { throw new RuntimeException( 'die:' . ( $args['response'] ?? 0 ) ); } );
	try { OYS_Newsletter::maybe_unsubscribe(); } catch ( RuntimeException $e ) { eq( 'die:400', $e->getMessage(), 'forged link refused' ); }
	$_GET['oys_unsub'] = $m[1];
	try { OYS_Newsletter::maybe_unsubscribe(); } catch ( RuntimeException $e ) { eq( 'die:200', $e->getMessage(), 'unsubscribe page' ); }
	eq( '', get_user_meta( $a, 'oys_marketing', true ), 'unsubscribed' );
	unset( $_GET['oys_unsub'] );
	remove_all_filters( 'wp_die_handler' );
} );

test( 'AI newsletter draft: request shape, structured answer, errors', function () {
	OYS_Settings::update( array( 'ai_api_key' => 'sk-ant-test', 'ai_model' => 'claude-opus-5' ) );
	make_session( array( 'kind' => 'event', 'min_people' => 0 ) );
	$sent = null;
	$reply = array( 'stop_reason' => 'end_turn', 'content' => array( array( 'type' => 'text', 'text' => wp_json_encode( array( 'subject' => 'Sunrise on the sand', 'preheader' => 'A new Sunday class', 'body' => "Hi {first_name},\n\nSee you Sunday!\n\nOlivia", 'button_label' => 'Book a class' ) ) ) ) );
	$code  = 200;
	$fake  = function ( $pre, $args, $url ) use ( &$sent, &$reply, &$code ) {
		if ( ! str_starts_with( $url, OYS_AI::api_url() ) ) {
			return $pre;
		}
		$sent = array( 'headers' => $args['headers'], 'body' => json_decode( $args['body'], true ) );
		return array( 'headers' => array(), 'body' => wp_json_encode( $reply ), 'response' => array( 'code' => $code, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	};
	add_filter( 'pre_http_request', $fake, 5, 3 );
	$d = OYS_AI::draft_newsletter( 'New sunrise class on Sundays' );
	eq( 'Sunrise on the sand', $d['subject'], 'subject from the structured answer' );
	ok( str_contains( $d['body'], '{first_name}' ), 'keeps the name placeholder' );
	eq( 'claude-opus-5', $sent['body']['model'], 'model' );
	eq( 'sk-ant-test', $sent['headers']['x-api-key'], 'API key header' );
	eq( '2023-06-01', $sent['headers']['anthropic-version'], 'API version header' );
	eq( 'server-side-fallback-2026-07-01', $sent['headers']['anthropic-beta'], 'fallback beta header' );
	eq( 'default', $sent['body']['fallbacks'], 'server-side fallbacks' );
	eq( 'json_schema', $sent['body']['output_config']['format']['type'], 'structured output' );
	ok( str_contains( $sent['body']['messages'][0]['content'], 'Schedule for the next three weeks' ), 'timetable as context' );
	ok( ! isset( $sent['body']['thinking'] ) && ! isset( $sent['body']['temperature'] ), 'no removed parameters' );
	$reply = array( 'stop_reason' => 'refusal', 'content' => array() );
	ok( is_wp_error( OYS_AI::draft_newsletter( 'x' ) ), 'refusal handled' );
	$code  = 401;
	$reply = array( 'type' => 'error', 'error' => array( 'type' => 'authentication_error', 'message' => 'invalid x-api-key' ) );
	$e = OYS_AI::draft_newsletter( 'x' );
	ok( is_wp_error( $e ) && str_contains( $e->get_error_message(), 'API key' ), 'bad key explained' );
	remove_filter( 'pre_http_request', $fake, 5 );
	OYS_Settings::update( array( 'ai_api_key' => '' ) );
	ok( is_wp_error( OYS_AI::draft_newsletter( 'x' ) ), 'no key: asks for one' );
} );

function last_stripe( $path ) {
	foreach ( array_reverse( $GLOBALS['stripe_calls'] ) as $c ) {
		if ( $c[1] === $path || ( str_starts_with( $path, '#' ) && preg_match( $path . '$#', $c[1] ) ) ) {
			return $c;
		}
	}
	return null;
}

function make_teacher( $args = array() ) {
	global $wpdb;
	$id = OYS_Teachers::save( array_merge( array( 'name' => 'Anna Teach', 'email' => 'anna.' . wp_generate_password( 5, false ) . '@example.test', 'share_percent' => 60, 'headline' => 'Yin and breath' ), $args ) );
	if ( ! empty( $args['stripe'] ) ) {
		$wpdb->update( OYS_Teachers::table(), array( 'stripe_account' => $args['stripe'], 'stripe_ready' => 1, 'stripe_live' => 0 ), array( 'id' => $id ) );
		OYS_Teachers::flush();
	}
	return OYS_Teachers::get( $id );
}

test( 'teachers: profile, login, own classes, weekly classes, emails', function () {
	global $wpdb;
	$t = make_teacher( array( 'share_percent' => 55 ) );
	eq( 'anna-teach', $t->slug, 'slug from the name' );
	eq( 'anna-teach-2', make_teacher()->slug, 'slugs stay unique' );
	ok( is_wp_error( OYS_Teachers::save( array( 'name' => '' ) ) ), 'name required' );
	eq( 55, (int) $t->share_percent, 'own share' );
	eq( 'Anna Teach', OYS_Teachers::name_for( make_session( array( 'teacher' => $t->id ) ) ), 'class shows its teacher' );
	eq( '', OYS_Teachers::name_for( make_session() ), 'the studio\'s own class has no teacher' );
	eq( OYS_Settings::get( 'owner_name' ), OYS_Teachers::display_name( make_session() ), 'owner name for own classes' );
	eq( 0, OYS_Teachers::valid_id( 999999 ), 'unknown teacher id becomes 0' );

	$sent = array();
	$cb   = function ( $to, $subject ) use ( &$sent ) { $sent[] = array( $to, $subject ); };
	add_action( 'oys_email_sent', $cb, 10, 2 );
	$uid = OYS_Teachers::give_access( $t->id );
	ok( is_int( $uid ), 'login created' );
	$user = get_userdata( $uid );
	ok( in_array( 'oys_teacher', $user->roles, true ), 'teacher role' );
	ok( user_can( $user, 'oys_teach' ) && ! user_can( $user, 'oys_manage' ), 'can teach, cannot manage' );
	ok( ! OYS_Customers::is_customer_only( $user ), 'teachers may use the dashboard' );
	ok( (bool) array_filter( $sent, fn( $m ) => $m[0] === $t->email && str_contains( $m[1], 'teacher login' ) ), 'password email sent' );
	wp_set_current_user( $uid );
	eq( (int) $t->id, (int) OYS_Teachers::current()->id, 'current teacher from the login' );
	wp_set_current_user( 0 );
	$other = make_teacher( array( 'email' => $t->email ) );
	ok( is_wp_error( OYS_Teachers::give_access( $other->id ) ), 'one login per teacher' );
	OYS_Teachers::remove_access( $t->id );
	ok( ! user_can( get_userdata( $uid ), 'oys_teach' ), 'login removed' );

	$mine  = make_session( array( 'teacher' => $t->id ) );
	$other = make_session( array( 'teacher' => make_teacher()->id ) );
	ok( OYS_Teachers::owns( $t, $mine ) && ! OYS_Teachers::owns( $t, $other ) && ! OYS_Teachers::owns( $t, make_session() ), 'owns only their classes' );
	$ids = wp_list_pluck( OYS_Schedule::query( array( 'teacher' => $t->id, 'from' => oys_now() ) ), 'id' );
	ok( in_array( $mine->id, $ids ) && ! in_array( $other->id, $ids ), 'query by teacher' );

	// Weekly class: the teacher goes with every date and stays when a form doesn't send it.
	$tpl = OYS_Schedule::save_template( array( 'class_slug' => 'hatha-flow', 'weekday' => (int) wp_date( 'N', time() + 2 * DAY_IN_SECONDS ), 'start_time' => '07:15', 'active' => 1, 'teacher_id' => $t->id ) );
	OYS_Schedule::generate( 2 );
	$dates = $wpdb->get_col( $wpdb->prepare( 'SELECT teacher_id FROM ' . OYS_Install::table( 'sessions' ) . ' WHERE template_id = %d', $tpl ) );
	ok( $dates && array_unique( $dates ) === array( (string) $t->id ), 'generated dates have the teacher' );
	OYS_Schedule::save_template( array( 'class_slug' => 'hatha-flow', 'weekday' => 3, 'start_time' => '07:15', 'active' => 1 ), $tpl );
	eq( (int) $t->id, (int) OYS_Schedule::template( $tpl )->teacher_id, 'kept when not sent' );
	$res = OYS_Calendar::rest_save( cal_req( array( 'kind' => 'group', 'class_slug' => 'hatha-flow', 'date' => wp_date( 'Y-m-d', time() + 5 * DAY_IN_SECONDS ), 'start' => '09:00', 'duration' => 60, 'capacity' => 8, 'price' => 2000, 'teacher_id' => $t->id ) ) );
	eq( (int) $t->id, $res->get_data()['session']['teacher_id'], 'calendar saves the teacher' );
	eq( 'Anna Teach', $res->get_data()['session']['teacher'], 'calendar shows the name' );

	// Emails: the teacher line, {teacher}, notices to the teacher, replies to the teacher.
	eq( 'Anna Teach', OYS_Email_Templates::vars_for( 0, $mine )['teacher'], '{teacher} placeholder' );
	$sent = array();
	$u    = make_user( 'Mia' );
	OYS_Bookings::book_manual( $u, $mine->id, 'comp', true, true );
	ok( (bool) array_filter( $sent, fn( $m ) => $m[0] === $t->email && str_contains( $m[1], 'New booking' ) ), 'teacher told about a new booking' );
	OYS_Teachers::save( array( 'notify' => 0 ), $t->id );
	$sent = array();
	OYS_Bookings::book_manual( make_user(), $mine->id, 'comp', true, true );
	ok( ! array_filter( $sent, fn( $m ) => $m[0] === $t->email ), 'no notices when switched off' );
	remove_action( 'oys_email_sent', $cb, 10 );
	$headers = array();
	$cap     = function ( $atts ) use ( &$headers ) { $headers[] = $atts['headers']; return $atts; };
	add_filter( 'wp_mail', $cap );
	eq( 2, OYS_Messages::send_to_session( $mine->id, 'Hi', 'Bring a blanket', array( 'reply_to' => $t->email ) ), 'teacher message sent to everyone' );
	remove_filter( 'wp_mail', $cap );
	ok( in_array( 'Reply-To: ' . $t->email, $headers[0], true ), 'replies go to the teacher' );

	$data = OYS_App_API::session_data( $mine, $u );
	eq( 'Anna Teach', $data['teacher']['name'], 'app gets the teacher' );
	ok( null === OYS_App_API::session_data( make_session(), $u )['teacher'], 'no teacher for the studio\'s classes' );
	ok( str_contains( OYS_Teachers::shortcode(), 'Anna Teach' ), 'teachers page lists them' );
} );

test( 'connect: card payments for a teacher\'s class go to their Stripe, studio fee, refunds', function () {
	global $wpdb;
	$t = make_teacher( array( 'stripe' => 'acct_anna', 'share_percent' => 60 ) );
	$s = make_session( array( 'teacher' => $t->id, 'price' => 2500 ) );
	$u = make_user();
	$o = OYS_Orders::create( array( 'user_id' => $u, 'type' => 'dropin', 'session_id' => $s->id, 'amount_cents' => 2500 ) );
	$b = OYS_Bookings::hold( $u, $s, $o );
	OYS_Orders::update( $o, array( 'booking_id' => $b ) );
	ok( is_string( OYS_Stripe::start_checkout( $o, 'Class', '' ) ), 'checkout started' );
	$c = last_stripe( '/v1/checkout/sessions' );
	eq( 'acct_anna', $c[3], 'created on the teacher\'s account' );
	eq( 1000, (int) $c[2]['payment_intent_data']['application_fee_amount'], 'studio fee = 40%' );
	ok( empty( $c[2]['customer'] ) && ! empty( $c[2]['customer_email'] ), 'no studio customer id on their account' );
	$order = OYS_Orders::get( $o );
	eq( 'acct_anna', $order->meta['stripe_account'], 'order remembers the account' );
	eq( 1000, $order->meta['app_fee_cents'], 'order remembers the fee' );

	OYS_Stripe::sync_session( $order->stripe_session_id );
	eq( 'acct_anna', last_stripe( '#^/v1/checkout/sessions/[^/]+' )[3], 'reading the session uses the account' );
	OYS_Stripe::expire_session( $order );
	eq( 'acct_anna', last_stripe( '#^/v1/checkout/sessions/.+/expire' )[3], 'closing the session uses the account' );

	// Passes, studio classes and teachers without Stripe are paid to the studio.
	$pack = OYS_Orders::create( array( 'user_id' => $u, 'type' => 'pack', 'product_id' => 'pack-5', 'session_id' => $s->id, 'amount_cents' => 11000 ) );
	OYS_Stripe::start_checkout( $pack, 'Pass', '' );
	eq( '', last_stripe( '/v1/checkout/sessions' )[3], 'a pass is the studio\'s' );
	$own = OYS_Orders::create( array( 'user_id' => $u, 'type' => 'dropin', 'session_id' => make_session()->id, 'amount_cents' => 2500 ) );
	OYS_Stripe::start_checkout( $own, 'Class', '' );
	eq( '', last_stripe( '/v1/checkout/sessions' )[3], 'the studio\'s own class' );
	$nost = make_teacher();
	ok( null === OYS_Connect::split_for_order( OYS_Orders::get( OYS_Orders::create( array( 'user_id' => $u, 'type' => 'dropin', 'session_id' => make_session( array( 'teacher' => $nost->id ) )->id, 'amount_cents' => 2500 ) ) ) ), 'teacher without Stripe: studio' );
	OYS_Settings::update( array( 'stripe_mode' => 'live', 'stripe_live_secret' => 'sk_live_unit' ) );
	ok( ! OYS_Connect::ready( OYS_Teachers::get( $t->id ) ), 'a test account is not used in live mode' );
	OYS_Settings::update( array( 'stripe_mode' => 'test' ) );

	// Paid, then cancelled in time: refunded on their account (a studio credit would leave the money with them).
	OYS_Orders::mark_paid( $o, array( 'payment_intent' => 'pi_anna' ) );
	$credits = OYS_Passes::balance( $u );
	eq( 'refunded', OYS_Bookings::cancel( $b ), 'cancel refunds the card' );
	$r = last_stripe( '/v1/refunds' );
	eq( 'acct_anna', $r[3], 'refund on the teacher\'s account' );
	eq( 'true', $r[2]['refund_application_fee'], 'studio fee returned' );
	eq( 2500, (int) $r[2]['amount'], 'whole seat refunded' );
	eq( $credits, OYS_Passes::balance( $u ), 'no class credit given' );
	eq( 'refunded', OYS_Orders::get( $o )->status, 'order refunded' );

	// Party: each cancelled guest gets their seat back, the last one the rest.
	$o2 = OYS_Orders::create( array( 'user_id' => $u, 'type' => 'dropin', 'session_id' => $s->id, 'amount_cents' => 5000 ) );
	$b2 = OYS_Bookings::hold( $u, $s, $o2, guests( 'Bea' ) );
	OYS_Stripe::start_checkout( $o2, 'Class', '' );
	OYS_Orders::mark_paid( $o2, array( 'payment_intent' => 'pi_anna2' ) );
	$guest = OYS_Bookings::guests_of( $b2, array( 'confirmed' ) )[0];
	OYS_Bookings::cancel( $guest->id );
	eq( 2500, (int) last_stripe( '/v1/refunds' )[2]['amount'], 'guest seat refunded' );
	eq( 'partially_refunded', OYS_Orders::get( $o2 )->status, 'host still booked' );
	eq( 'confirmed', OYS_Bookings::get( $b2 )->status, 'host booking kept' );

	// Connect webhook: signed with the Connect secret, updates the teacher.
	OYS_Settings::update( array( 'stripe_test_connect_webhook' => 'whsec_connect_unit' ) );
	$wpdb->update( OYS_Teachers::table(), array( 'stripe_ready' => 0 ), array( 'id' => $t->id ) );
	OYS_Teachers::flush();
	$payload = wp_json_encode( array( 'id' => 'evt_acct_' . wp_generate_password( 6, false ), 'type' => 'account.updated', 'account' => 'acct_anna', 'data' => array( 'object' => array( 'id' => 'acct_anna', 'charges_enabled' => true, 'details_submitted' => true ) ) ) );
	$ts      = time();
	$req     = new WP_REST_Request( 'POST', '/oys/v1/stripe-webhook' );
	$req->set_body( $payload );
	$req->set_header( 'stripe-signature', "t=$ts,v1=" . hash_hmac( 'sha256', "$ts.$payload", 'whsec_connect_unit' ) );
	eq( 200, OYS_Stripe::webhook( $req )->get_status(), 'Connect event accepted' );
	ok( OYS_Connect::ready( OYS_Teachers::get( $t->id ) ), 'account ready from the event' );
	$req->set_header( 'stripe-signature', "t=$ts,v1=" . hash_hmac( 'sha256', "$ts.$payload", 'whsec_wrong' ) );
	eq( 400, OYS_Stripe::webhook( $req )->get_status(), 'bad signature refused' );

	// Onboarding: the account is created once, then a link each time.
	$new = make_teacher();
	$url = OYS_Connect::onboarding_url( $new->id, admin_url( 'admin.php?page=oys-teach-profile' ) );
	ok( str_starts_with( $url, 'https://connect.stripe.test/setup/acct_new' ), 'onboarding link' );
	$acct = OYS_Teachers::get( $new->id )->stripe_account;
	$create = last_stripe( '/v1/accounts' );
	eq( 'full', $create[2]['controller']['stripe_dashboard']['type'], 'teacher gets their own dashboard' );
	eq( 'account', $create[2]['controller']['fees']['payer'], 'teacher pays their Stripe fees' );
	$n = count( array_filter( $GLOBALS['stripe_calls'], fn( $c ) => '/v1/accounts' === $c[1] ) );
	OYS_Connect::onboarding_url( $new->id, admin_url() );
	eq( $n, count( array_filter( $GLOBALS['stripe_calls'], fn( $c ) => '/v1/accounts' === $c[1] ) ), 'account not created twice' );
	eq( $acct, OYS_Teachers::get( $new->id )->stripe_account, 'same account' );
	$GLOBALS['acct_ready'] = false;
	ok( false === OYS_Connect::refresh( $new->id ), 'not finished yet' );
	$GLOBALS['acct_ready'] = true;
	ok( true === OYS_Connect::refresh( $new->id ), 'finished' );
	OYS_Connect::disconnect( $new->id );
	ok( ! OYS_Connect::ready( OYS_Teachers::get( $new->id ) ), 'disconnected' );
} );

test( 'statement: what each visit is worth and who owes whom', function () {
	global $wpdb;
	$t = make_teacher( array( 'share_percent' => 50, 'cash_by' => 'teacher' ) );
	OYS_Settings::update( array( 'settle_membership_cents' => 1500 ) );
	$s     = make_session( array( 'teacher' => $t->id, 'in_hours' => -48, 'price' => 2500 ) );
	$month = wp_date( 'Y-m', oys_ts( $s->starts_at ) );
	$u     = make_user();
	$bk    = function ( $row ) use ( $s, $u, $wpdb ) {
		$wpdb->insert( OYS_Install::table( 'bookings' ), array_merge( array( 'session_id' => $s->id, 'user_id' => $u, 'status' => 'attended', 'created_at' => oys_now() ), $row ) );
		return $wpdb->insert_id;
	};
	$order = function ( $amount, $meta = array(), $type = 'dropin' ) use ( $u, $s ) {
		$id = OYS_Orders::create( array( 'user_id' => $u, 'type' => $type, 'session_id' => $s->id, 'amount_cents' => $amount, 'meta' => $meta ) );
		OYS_Orders::update( $id, array( 'status' => 'paid' ) );
		return $id;
	};
	$bk( array( 'paid_with' => 'card', 'order_id' => $order( 2000, array( 'stripe_account' => 'acct_x', 'app_fee_cents' => 1000 ) ) ) ); // to the teacher's Stripe
	$bk( array( 'paid_with' => 'card', 'order_id' => $order( 2500 ) ) );                                                            // to the studio
	$pack = $order( 10000, array(), 'pack' );
	$bk( array( 'paid_with' => 'credit', 'pass_id' => OYS_Passes::grant( $u, array( 'product_id' => 'pack-5', 'credits' => 5, 'order_id' => $pack ) ) ) ); // 100 / 5
	$bk( array( 'paid_with' => 'credit', 'pass_id' => OYS_Passes::grant( $u, array( 'credits' => 1, 'source' => 'admin' ) ) ) );                 // free: class price
	$bk( array( 'paid_with' => 'membership', 'status' => 'no_show' ) );
	$bk( array( 'paid_with' => 'door', 'due_cents' => 1800, 'collected_with' => 'cash' ) );
	$bk( array( 'paid_with' => 'door', 'due_cents' => 1500 ) );
	$bk( array( 'paid_with' => 'comp' ) );
	$bk( array( 'paid_with' => 'card', 'status' => 'cancelled', 'order_id' => $order( 2500 ) ) );
	make_session( array( 'teacher' => $t->id, 'in_hours' => 48 ) ); // not taught yet
	$st = OYS_Connect::statement( $t->id, $month );
	eq( 1, $st['classes'], 'one finished class' );
	eq( 8, count( $st['rows'] ), 'every paid or free visit, not cancellations' );
	$how = wp_list_pluck( $st['rows'], 'how' );
	eq( array( 'card_direct', 'card', 'credit', 'credit', 'membership', 'cash', 'due', 'free' ), $how, 'kinds of payment' );
	eq( array( 2000, 2500, 2000, 2500, 1500, 1800, 0, 0 ), wp_list_pluck( $st['rows'], 'value' ), 'values' );
	$tot = $st['totals'];
	eq( 2000, $tot['direct'], 'paid straight to the teacher' );
	eq( 1000, $tot['direct_fee'], 'studio fee already taken' );
	eq( 1250 + 1000 + 1250 + 750, $tot['studio_owes'], 'studio owes the teacher their part' );
	eq( 900, $tot['teacher_owes'], 'teacher owes the studio its part of the cash' );
	eq( 4250 - 900, $tot['balance'], 'balance' );
	eq( 1500, $tot['uncollected'], 'still to collect' );
	OYS_Teachers::save( array( 'cash_by' => 'studio' ), $t->id );
	$st2 = OYS_Connect::statement( $t->id, $month );
	eq( 4250 + 900, $st2['totals']['studio_owes'], 'studio collects: owes the teacher their part of the cash' );
	eq( 0, $st2['totals']['teacher_owes'], 'teacher owes nothing' );
	$csv = OYS_Connect::csv( $st );
	ok( str_contains( $csv, 'Balance' ) && str_contains( $csv, '33.50' ), 'CSV with the balance' );
	eq( 0, OYS_Connect::statement( make_teacher()->id, $month )['classes'], 'other teachers see nothing' );
	eq( 1000, OYS_Connect::credit_value( (object) array( 'order_id' => 0, 'source' => 'admin' ), (object) array( 'price_cents' => 1000, 'format' => 'studio' ) ), 'free credit: class price' );
} );

test( 'languages: addresses, translated texts and the switch back', function () {
	$home = untrailingslashit( get_option( 'home' ) );
	eq( $home . '/hu/about/', OYS_I18n::prefix( $home . '/about/', 'hu' ), 'Hungarian address' );
	eq( $home . '/about/', OYS_I18n::prefix( $home . '/es/about/', 'en' ), 'English has no prefix' );
	eq( 'es', OYS_I18n::lang_from_url( $home . '/es/book/?x=1' ), 'language read from an address' );
	eq( 'Óra foglalása', OYS_I18n::with( 'hu', fn() => __( 'Book a class', 'olivia-studio' ) ), 'plugin text in Hungarian' );
	eq( 'Reservar clase', OYS_I18n::with( 'es', fn() => __( 'Book a class', 'olivia-yoga' ) ), 'theme text in Spanish' );
	ok( str_contains( OYS_I18n::with( 'hu', fn() => home_url( '/about/' ) ), '/hu/about/' ), 'links inside Hungarian pages stay Hungarian' );
	ok( ! str_contains( OYS_I18n::with( 'hu', fn() => rest_url( 'oys/v1/' ) ), '/hu/' ), 'the API address has no language' );
	$parsed = OYS_I18n::with(
		'hu',
		function () {
			OYS_I18n::parsing_starts( true );
			$during = home_url( '/' );
			OYS_I18n::parsing_ends();
			return array( $during, home_url( '/' ) );
		}
	);
	ok( ! str_contains( $parsed[0], '/hu/' ), 'while WordPress parses the request the home address has no language (else /hu/ pages are 404 in a subdirectory install)' );
	ok( str_contains( $parsed[1], '/hu/' ), 'after parsing, links get the language again' );
	ok( str_contains( OYS_I18n::with( 'hu', fn() => OYS_I18n::parsing_starts( false ) ?: home_url( '/' ) ), '/hu/' ), 'a request WordPress does not parse leaves links alone' );
	eq( 'Book a class', __( 'Book a class', 'olivia-studio' ), 'back to English afterwards' );
	eq( 'en', oys_valid_lang( 'xx' ), 'unknown class language falls back to English' );
	$s = make_session();
	OYS_Schedule::save( array( 'lang' => 'hu' ), $s->id );
	eq( 'hu', OYS_Schedule::get( $s->id )->lang, 'a class remembers the language it is taught in' );
} );

test( 'languages: emails in the customer\'s language, texts edited per language', function () {
	$u = make_user( 'Kata' );
	update_user_meta( $u, 'oys_lang', 'hu' );
	$mails = sent_mails( fn() => OYS_Emails::welcome( $u ) );
	ok( $mails && str_contains( $mails[0]['subject'], 'Köszönöm a regisztrációt' ), 'welcome email in Hungarian' );
	ok( $mails && str_contains( $mails[0]['html'], 'Szia Kata' ), 'Hungarian greeting' );
	update_user_meta( $u, 'oys_lang', 'es' );
	$mails = sent_mails( fn() => OYS_Emails::welcome( $u ) );
	ok( $mails && str_contains( $mails[0]['subject'], 'Bienvenida' ), 'welcome email in Spanish' );
	eq( 'Foglalva: {class}, {date_short}', OYS_Email_Templates::get( 'booking_confirmed', 'hu' )['subject'], 'translated default subject' );
	OYS_Email_Templates::save( 'booking_confirmed', array( 'subject' => 'Saját tárgy {class}' ), 'hu' );
	eq( 'Saját tárgy {class}', OYS_Email_Templates::get( 'booking_confirmed', 'hu' )['subject'], 'Hungarian text edited' );
	eq( 'Booked: {class}, {date_short}', OYS_Email_Templates::get( 'booking_confirmed', 'en' )['subject'], 'English untouched' );
	ok( OYS_Email_Templates::get( 'booking_confirmed', 'hu' )['customized'] && ! OYS_Email_Templates::get( 'booking_confirmed', 'en' )['customized'], 'edited flag per language' );
	OYS_Email_Templates::save( 'booking_confirmed', array( 'enabled' => 0 ), 'hu' );
	ok( ! OYS_Email_Templates::get( 'booking_confirmed', 'en' )['enabled'], 'on/off is shared by all languages' );
	OYS_Email_Templates::reset( 'booking_confirmed', 'hu' );
	eq( 'Foglalva: {class}, {date_short}', OYS_Email_Templates::get( 'booking_confirmed', 'hu' )['subject'], 'reset to the translated original' );
	$new = make_user( 'Ana' );
	delete_user_meta( $new, 'oys_lang' );
	eq( 'en', OYS_I18n::lang_for( $new ), 'no language yet: the page language (English here)' );
} );

test( 'schedule: two classes cannot overlap', function () {
	$day   = ( new DateTimeImmutable( 'today', wp_timezone() ) )->modify( '+13 days' );
	$start = oys_local_to_utc( $day->format( 'Y-m-d' ) . ' 10:00' );
	$s     = OYS_Schedule::get( OYS_Schedule::save( array( 'kind' => 'group', 'class_slug' => 'hatha-flow', 'starts_at' => $start, 'ends_at' => gmdate( 'Y-m-d H:i:s', oys_ts( $start ) + 3600 ), 'capacity' => 10, 'price_cents' => 2500, 'status' => 'scheduled' ) ) );
	$t     = oys_ts( $s->starts_at );
	ok( OYS_Schedule::overlap( gmdate( 'Y-m-d H:i:s', $t + 1800 ), gmdate( 'Y-m-d H:i:s', $t + 5400 ) ), 'half an hour later clashes' );
	ok( ! OYS_Schedule::overlap( gmdate( 'Y-m-d H:i:s', $t + 3600 ), gmdate( 'Y-m-d H:i:s', $t + 7200 ) ), 'right after it is fine' );
	ok( ! OYS_Schedule::overlap( $s->starts_at, $s->ends_at, 0, $s->id ), 'a class does not clash with itself' );
	$res = OYS_Calendar::rest_save( cal_req( array( 'kind' => 'group', 'class_slug' => 'slow-flow', 'date' => $day->format( 'Y-m-d' ), 'start' => '10:30', 'duration' => 60, 'capacity' => 10, 'format' => 'studio', 'price' => 2500 ) ) );
	ok( is_wp_error( $res ) && 409 === ( $res->get_error_data()['status'] ?? 0 ), 'the calendar refuses an overlapping class' );
	$tpl = OYS_Schedule::save_template( array( 'class_slug' => 'hatha-flow', 'weekday' => 7, 'start_time' => '05:00', 'duration_min' => 60, 'active' => 1 ) );
	ok( OYS_Schedule::template_overlap( 7, '05:30', 60 ), 'weekly classes clash too' );
	ok( ! OYS_Schedule::template_overlap( 7, '06:00', 60 ), 'back to back is fine' );
	ok( ! OYS_Schedule::template_overlap( 7, '05:00', 60, 0, $tpl ), 'a weekly class does not clash with itself' );
} );

test( 'content: three languages, no em dashes, past events and journal', function () {
	$data = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content.json' ), true );
	ok( ! str_contains( wp_json_encode( $data, JSON_UNESCAPED_UNICODE ), '—' ), 'no em dash anywhere in the copy' );
	foreach ( array( 'pages', 'classes', 'posts' ) as $kind ) {
		foreach ( $data[ $kind ] as $slug => $item ) {
			ok( ! empty( $item['hu']['title'] ) && ! empty( $item['es']['title'] ), "$kind/$slug has Hungarian and Spanish titles" );
		}
	}
	eq( 27, count( $data['moments'] ), 'past events' );
	$about = get_page_by_path( 'about' );
	if ( $about ) {
		eq( 'Rólam', OYS_I18n::with( 'hu', fn() => get_the_title( $about ) ), 'page title in Hungarian' );
		ok( str_contains( OYS_I18n::with( 'es', fn() => oy_post_content( $about ) ), 'clases grupales semanales' ), 'Spanish copy' );
	}
	$moments = oy_moments( 3 );
	ok( count( $moments ) === 3 && has_post_thumbnail( $moments[0] ), 'past events come with photos' );
	ok( str_contains( oy_localize_links( '<a href="' . home_url( '/contact/' ) . '">x</a>' ), '/contact/' ), 'links unchanged in English' );
	$hu = OYS_I18n::with( 'hu', fn() => oy_localize_links( '<a href="' . untrailingslashit( get_option( 'home' ) ) . '/contact/?topic=prenatal">x</a><img src="' . get_template_directory_uri() . '/assets/img/x.jpg">' ) );
	ok( str_contains( $hu, '/hu/contact/?topic=prenatal' ), 'links in Hungarian copy point to Hungarian pages' );
} );

test( 'one-language site: Hungarian only, no address prefix, forints', function () {
	$home = untrailingslashit( get_option( 'home' ) );
	eq( 'en', OYS_I18n::default_lang(), 'English is the main language by default' );
	eq( array( 'en', 'hu', 'es' ), array_keys( OYS_I18n::languages() ), 'three languages by default' );
	OYS_Settings::update( array( 'languages' => 'hu', 'default_lang' => 'hu', 'currency' => 'huf' ) );
	try {
		eq( array( 'hu' ), array_keys( OYS_I18n::languages() ), 'only Hungarian' );
		eq( 'hu', OYS_I18n::default_lang(), 'Hungarian is the main language' );
		eq( array(), OYS_I18n::others(), 'no language has a prefix' );
		eq( $home . '/about/', OYS_I18n::prefix( $home . '/about/', 'hu' ), 'Hungarian addresses have no prefix' );
		eq( $home . '/', OYS_I18n::prefix( $home . '/', 'hu' ), 'the home address is untouched' );
		eq( 'hu', OYS_I18n::lang_from_url( $home . '/rolam/' ), 'every address is Hungarian' );
		eq( "2\u{00A0}500\u{00A0}Ft", oys_money( 250000 ), 'forints: the sign after the number, a space between thousands' );
		eq( 250000, oys_cents_from_input( "2\u{00A0}500 Ft" ), 'forint input parsed' );
		eq( 'M. j., D G:i', OYS_I18n::with( 'hu', fn() => oys_date_format( 'D M j, g:i a' ) ), 'Hungarian date order and 24-hour clock' );
		eq( 'D M j, g:i a', oys_date_format( 'D M j, g:i a' ), 'English formats untouched' );
		OYS_Settings::update( array( 'online_only' => 1, 'online_price_cents' => 250000 ) );
		$pricing = do_shortcode( '[oys_pricing]' );
		ok( str_contains( $pricing, 'Live online class' ) && ! str_contains( $pricing, 'Teams &amp; companies' ), 'online only: the price list starts with the live online class, no teams card' );
		ok( str_contains( $pricing, "2\u{00A0}500\u{00A0}Ft" ), 'online drop-in price in forints' );
		// Olivia, 11.13: no language anywhere on a one-language site – the timetable has no „HU” chip
		$one = make_session( array( 'format' => 'online', 'online_capacity' => 10 ) );
		$tt  = do_shortcode( '[oys_schedule days="7"]' );
		ok( str_contains( $tt, 'session--online' ) && ! str_contains( $tt, 'session__lang' ), 'one language: no language chip on the timetable' );
		OYS_Settings::update( array( 'languages' => 'hu,en' ) );
		ok( str_contains( do_shortcode( '[oys_schedule days="7"]' ), 'session__lang' ), 'two languages: the chip is back' );
		$GLOBALS['wpdb']->delete( OYS_Install::table( 'sessions' ), array( 'id' => $one->id ) );
	} finally {
		OYS_Settings::update( array( 'languages' => 'en,hu,es', 'default_lang' => 'en', 'currency' => 'usd', 'online_only' => 0, 'online_price_cents' => 600 ) );
	}
	eq( 'en', OYS_I18n::default_lang(), 'back to English' );
} );

test( 'online edition: Hungarian addresses and its own copy', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	eq( 'fort-myers', oy_edition(), 'the Fort Myers site is the default edition' );
	eq( 'about', oy_page_slug( 'about' ), 'Fort Myers addresses unchanged' );
	update_option( 'oy_edition', 'hu-online' );
	try {
		eq( 'rolam', oy_page_slug( 'about' ), 'online edition: Hungarian address' );
		eq( 'schedule-pricing', oy_page_key( 'bejelentkezes-es-arak' ), 'and back to the theme\'s own slug' );
		eq( 'Olívia Jóga – Online', oy_site_name(), 'site name: Olívia with a long í (Olivia, 11.13)' );
		ok( '' === oy_areas_list(), 'no Fort Myers areas' );
		ok( str_starts_with( oy_alt( 'Olivia Kovacs in dancer pose in a living room' ), 'Kovács Olívia' ), 'photo alt texts: Hungarian name order' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
	$data = json_decode( (string) file_get_contents( oy_content_file( 'hu-online' ) ), true );
	$text = wp_json_encode( $data, JSON_UNESCAPED_UNICODE );
	ok( is_array( $data ) && ! str_contains( $text, '—' ), 'online copy: valid, no em dash' );
	// the seller is Arovia Group LLC in Fort Myers, Florida (Áron, 11.13): its address belongs in the legal pages and the privacy notice
	// (the descriptions of Olívia's own photos say what is in them: a sand dune in Hungary is sand)
	// (and Olívia's own Christmas article of 24 December, „Karácsony pálmafák között”: she tells where she spends it)
	$own  = $data;
	unset( $own['posts']['karacsony-palmafak-kozott'] );
	// (and the gift card page's photo key: the file name says what is in it – her sunset dancer on the beach, which she
	// chose for it on 2 January 2027: „lecserélheted az egyik most küldött naplementés fotóra”)
	unset( $own['studio_pages']['gifts']['photo'] );
	$copy = wp_json_encode( array_diff_key( $own, array_flip( array( 'legal', 'privacy', 'uploads' ) ) ), JSON_UNESCAPED_UNICODE );
	ok( ! preg_match( '/Fort Myers|Florid|lanai|tenger|strand|homok|pickleball|tenisz|golf|klubház/iu', $copy ), 'online copy: written for Hungary (no Fort Myers, sea, beach, tennis, golf …)' );
	ok( str_contains( wp_json_encode( $data['legal'], JSON_UNESCAPED_UNICODE ), 'Arovia Group LLC' ) && str_contains( $data['privacy']['content'], 'Arovia Group LLC' ), 'the seller and controller is Arovia' );
	// Áron, 2026-11-14: „Nincs áfa. Mehet minden bele.” – the prices are final, the Arovia's EIN in the ÁSZF and Impresszum
	$legal = array_column( $data['legal'], 'content', 'slug' );
	ok( str_contains( $legal['aszf'], 'semmilyen adót vagy díjat nem számítunk fel' ) && ! preg_match( '/áfa/iu', $legal['aszf'] ), 'ÁSZF: the prices are final, no VAT line' );
	ok( str_contains( $legal['aszf'], 'EIN): 36-5185016' ) && str_contains( $legal['impresszum'], 'EIN): 36-5185016' ), 'the Arovia\'s EIN in the ÁSZF and the Impresszum' );
	ok( ! str_contains( $text, 'Kovacs' ), 'online copy: her name in Hungarian (Kovács Olívia)' );
	ok( ! preg_match( '/Olivi[aá]/u', $text ), 'online copy: Olívia with a long í everywhere (Olivia, 11.13)' );
	// Olivia, 11.13 (20:17): the prenatal modules wherever the prenatal class is mentioned, and why each one matters
	$mods = array( 'légzőtorna', 'gátizomtorna', 'keringésjavítás', 'kardiótréning', 'izomerősítés', 'gerinctréning', 'mobilizáció', 'jóga', 'relaxáció' );
	$faq  = implode( ' ', array_column( array_filter( $data['faqs'], fn( $f ) => str_starts_with( $f['q'], 'Várandós' ) ), 'a' ) );
	foreach ( array( 'excerpt' => $data['classes']['kismamatorna']['excerpt'], 'classes page' => $data['pages']['classes']['content'], 'FAQ' => $faq ) as $where => $html ) {
		ok( count( array_filter( $mods, fn( $m ) => str_contains( mb_strtolower( $html ), $m ) ) ) === count( $mods ), "prenatal modules listed: $where" );
	}
	$pre = $data['classes']['kismamatorna']['content'];
	$why = preg_match( '~<ul class="oj-modules oj-modules--why">(.*?)</ul>~s', $pre, $mm ) ? $mm[1] : '';
	ok( 9 === substr_count( $why, '<li><strong>' ) && 9 === substr_count( $why, '<span>' ) && ! str_contains( $pre, 'kettőt húzunk' ), 'prenatal page: nine modules, each with why, combined (not two per class)' );
	ok( str_contains( $pre, 'sportmúlt' ) && str_contains( $pre, 'felmérés' ), 'prenatal page: the sports background and the first session as an assessment' );
	ok( str_contains( $data['pages']['home']['content'], 'jógikus életvitellel' ), 'home intro: the yogic-life sentence as on oliviajoga.hu' );
	ok( empty( array_diff( array_keys( $data['pages'] ), array_keys( OY_PAGE_SLUGS ) ) ), 'online pages are theme pages' );
	foreach ( $data['sessions'] as $s ) {
		ok( isset( $data['classes'][ $s['class'] ] ) && 'online' === $s['format'], 'timetable: ' . $s['class'] . ' is an online class of this edition' );
	}
	preg_match_all( '/\{\{(page|class):([a-z0-9\-]+)\}\}/', $text, $m, PREG_SET_ORDER );
	foreach ( $m as $token ) {
		ok( isset( $data[ 'page' === $token[1] ? 'pages' : 'classes' ][ $token[2] ] ), 'link target exists in this edition: ' . $token[0] );
	}
	$kinds = array( 'online_pack', 'membership', 'private_single', 'private_pack', 'prenatal_single', 'prenatal_pack', 'prenatal_duo_pack' ); // prenatal_*: 1.5.0, read as private_* of the prenatal service
	foreach ( $data['setup']['products'] as $id => $p ) {
		ok( in_array( $p['kind'], $kinds, true ) && 0 === $p['price_cents'] % 100, "product $id: online kind, whole forints" );
	}
	eq( 'hu', $data['setup']['studio']['default_lang'], 'the edition switches the site to Hungarian' );
	// Olivia's doc of 12 November: one-to-one services, no slow flow, no Zoom, „Jógáról”
	foreach ( $data['setup']['services'] as $key => $svc ) {
		ok( isset( $data['classes'][ $svc['class'] ] ), "service $key has its class page" );
		ok( str_contains( $data['classes'][ $svc['class'] ]['content'], '{{private:' . $key . '}}' ), "service $key: the class page asks for a time for it" );
	}
	foreach ( $data['setup']['products'] as $id => $p ) {
		ok( empty( $p['service'] ) || isset( $data['setup']['services'][ $p['service'] ] ), "product $id: its service exists" );
	}
	ok( ! preg_match( '/slow flow|slow-flow|zoom/iu', wp_json_encode( array_diff_key( $data, array( '_note' => 1 ) ), JSON_UNESCAPED_UNICODE ) ), 'online copy: no slow flow, no Zoom' );
	eq( 'Írások', $data['menu']['journal'], 'the journal is „Írások” (29 December; was „Jógáról”)' );
	// first day live (2026-11-12): Hungarian post addresses, the old ones redirect; a privacy notice
	foreach ( array_keys( $data['posts'] ) as $slug ) {
		ok( ! preg_match( '/^(eight-limbs|hatha-class-elements|the-|what-|which-|yoga-|you-|music-|stop-|world-|do-you|meditation$)/', $slug ), "post address in Hungarian: $slug" );
	}
	eq( array_values( OY_ONLINE_POST_SLUGS ), array_slice( array_keys( $data['posts'] ), 0, count( OY_ONLINE_POST_SLUGS ) ), 'every old post address has its new one, in order (the articles written since have only Hungarian ones)' );
	ok( ! empty( $data['privacy']['content'] ) && str_contains( $data['privacy']['content'], '{email}' ) && 'adatvedelem' === $data['privacy']['slug'], 'a privacy notice, with the contact address' );
	ok( ! preg_match( '/\b(Kft|Bt|adószám|cégjegyzék)\b/u', $data['privacy']['content'] ), 'the notice invents no company data' );
	eq( '2026-12-16', $data['sessions'][0]['valid_from'], 'the Wednesday class starts on 16 December' );
	eq( array( '2026-12-23' ), $data['sessions'][0]['skip'], 'no class on 23 December' );
	preg_match_all( '/\{\{private:([a-z0-9\-]+)\}\}/', $text, $m );
	foreach ( array_unique( $m[1] ) as $topic ) {
		ok( isset( $data['setup']['services'][ $topic ] ), "request link for an existing service: $topic" );
	}
	ok( str_contains( oy_resolve_tokens( '{{private:egyeni-joga}}' ), 'topic=egyeni-joga' ), 'service keys with a hyphen resolve' );
} );

test( 'online edition, first day live: English post addresses become Hungarian, WordPress samples go, a privacy page', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	update_option( 'oy_edition', 'hu-online' );
	$made = array();
	try {
		$old = get_page_by_path( 'meditation', OBJECT, 'post' ); // the imported journal of the test site: the old addresses
		$old = $old ? $old->ID : ( $made[] = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Meditáció', 'post_name' => 'meditation' ) ) );
		$made[] = $sample = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Ez egy minta oldal', 'post_name' => 'ez-egy-minta-oldal' ) );
		$made[] = $draft = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Adatvédelmi irányelvek', 'post_name' => 'adatvedelmi-iranyelvek' ) );
		update_option( 'wp_page_for_privacy_policy', $draft );
		$log = oy_online_post_slugs();
		eq( 'meditacio', get_post( $old )->post_name, 'the old post keeps its id, gets the Hungarian address' );
		ok( $log && false === get_page_by_path( 'meditation', OBJECT, 'post' ) instanceof WP_Post, 'and not twice' );
		oy_remove_wp_samples();
		ok( null === get_post( $sample ), 'the Hungarian sample page is gone' );
		$data = json_decode( (string) file_get_contents( oy_content_file( 'hu-online' ) ), true );
		oy_import_privacy( $data );
		$pp = get_post( $draft );
		ok( 'publish' === $pp->post_status && 'adatvedelem' === $pp->post_name && (int) get_option( 'wp_page_for_privacy_policy' ) === $draft, "WordPress's draft policy page becomes ours, published" );
		ok( str_contains( $pp->post_content, 'mailto:' . OY_EMAIL ) && ! str_contains( $pp->post_content, '{' ), 'with the real contact address, no placeholders' );
		ok( str_contains( get_privacy_policy_url(), '/adatvedelem/' ), 'the footer link works' );
		wp_update_post( array( 'ID' => $draft, 'post_content' => 'Olivia edited it' ) );
		oy_import_privacy( $data );
		eq( 'Olivia edited it', get_post( $draft )->post_content, 'an edited notice is kept on the next setup' );
	} finally {
		foreach ( OY_ONLINE_POST_SLUGS as $en => $hu ) { // the test site's own (Fort Myers) posts get their addresses back
			$p = get_page_by_path( $hu, OBJECT, 'post' );
			if ( $p ) {
				wp_update_post( array( 'ID' => $p->ID, 'post_name' => $en ) );
			}
		}
		foreach ( $made as $id ) {
			wp_delete_post( $id, true );
		}
		delete_option( 'wp_page_for_privacy_policy' );
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'online edition, live update: the legal pages again, and „Olívia” in the booking texts (14 Nov)', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	$waiver = OYS_Settings::get( 'waiver_text' );
	update_option( 'oy_edition', 'hu-online' );
	try {
		OYS_Settings::update( array( 'waiver_text' => 'Óra előtt szólok Oliviának. Írj: olivia.kovacs6@gmail.com' ) );
		delete_option( 'oy_legal_rev' );
		oy_migrate_legal();
		eq( 'Óra előtt szólok Olíviának. Írj: olivia.kovacs6@gmail.com', OYS_Settings::get( 'waiver_text' ), 'her name with a long í, the address untouched' );
		$aszf = get_page_by_path( 'aszf' );
		ok( $aszf && str_contains( $aszf->post_content, 'EIN): 36-5185016' ) && str_contains( $aszf->post_content, 'semmilyen adót' ), 'the ÁSZF with the EIN and the final prices' );
		eq( array(), oy_migrate_legal(), 'once per revision' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
		OYS_Settings::update( array( 'waiver_text' => $waiver ) );
	}
} );

test( 'online edition, live update: the prices of 14 November, only the „Árak” list of a class page changes', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	update_option( 'oy_edition', 'hu-online' );
	try {
		$id = wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Stretching', 'post_name' => 'stretching', 'post_content' => "<p>Olívia saját szövege.</p>\n<h2>Árak</h2>\n<ul>\n<li><strong>60 perc:</strong> régi ár, 6 000 Ft</li>\n<li>A bérlet 6 hétig érvényes.</li>\n</ul>\n<p>Utána is az övé.</p>" ) );
		delete_option( 'oy_prices_rev' );
		oy_migrate_prices();
		// since 3.11.35 a class page's prices are cards from the booking products („legyenek szebben kategorizálva az árak”)
		$c = oy_price_section( get_post( $id )->post_content, 'stretching' );
		ok( str_contains( $c, '<h2>Árak</h2>' . "\n" . '[oy_prices service="stretching"]' ) && ! str_contains( $c, 'régi ár' ) && str_contains( $c, '<p class="oj-price-note">A bérlet 6 hétig érvényes.</p>' ), 'the prices on the class page: the cards from the booking products, her note under them' );
		$cards = oy_price_cards( 'stretching' );
		ok( 1 === substr_count( $cards, 'class="oj-price oj-price--solo"' ) && 1 === substr_count( $cards, 'class="oj-price oj-price--pair"' ) && 2 === substr_count( $cards, '<dt>' . esc_html__( '1 session', 'olivia-yoga' ) . '</dt>' ), '… alone and as a pair, one session and the pass in each' );
		ok( 4 === substr_count( oy_price_cards( 'egyeni-joga' ), 'class="oj-price oj-price--' ) && '' === oy_price_cards( 'nincs-ilyen' ), '… one-to-one yoga: 60 and 90 minutes, alone and as a pair; nothing for a service without products' );
		ok( str_contains( $c, 'Olívia saját szövege.' ) && str_contains( $c, 'Utána is az övé.' ), 'the rest of her page is untouched' );
		$p = OYS_Products::get( 'egyeni90-duo-1' );
		ok( $p && 1500000 === (int) $p['price_cents'] && 2 === (int) $p['people'] && 90 === (int) $p['duration_min'], 'pair yoga, 90 minutes: 15 000 Ft' );
		eq( 0, (int) OYS_Products::get( 'kismama-5' )['validity_days'], 'the prenatal pass has no expiry' );
		ok( (bool) OYS_Services::get( 'relax' )['duo'], 'relaxation can be booked as a pair' );
		ok( 2000000 === (int) OYS_Products::get( 'relax-5' )['price_cents'] && 3200000 === (int) OYS_Products::get( 'relax-duo-5' )['price_cents'], 'relaxation pass 20 000 Ft, the pair\'s 32 000 Ft (Olívia, chat)' );
		// (the test site may count in dollars, and without WordPress's Hungarian language pack the thousands are „4,000”:
		// only the digits and the words are checked)
		$plain = fn( $t ) => trim( (string) preg_replace( array( '/(?<=\d)(?:&nbsp;|[\s,.\x{00A0}\x{202F}])(?=\d{3}\b)/u', '/(&nbsp;|[\s\x{00A0}\x{202F}$]|Ft)+/u', '/\s+\)/' ), array( '', ' ', ')' ), $t ) );
		$per   = OYS_I18n::with( 'hu', fn() => array_map( fn( $id ) => $plain( OYS_Frontend::per_session( (array) OYS_Products::get( $id ) ) ), array( 'relax-5', 'egyeni-duo-5', 'relax-1' ) ) );
		eq( 'Egy óra: 4000', $per[0], 'a pass: what one session comes to (Olívia: „milyen összegre jön ki egy óra”)' );
		eq( 'Egy óra: 10400 (fejenként 5200)', $per[1], 'a pass for two: and what it is each' );
		eq( '', $per[2], 'a single session: nothing to work out' );
		eq( array(), oy_migrate_prices(), 'once' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'online edition: a weekly class leaves out a date (23 December)', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	$day  = wp_date( 'N', time() + 9 * DAY_IN_SECONDS );
	// at 05:40: the test site's sample timetable has evening classes, and a weekly date never overlaps another class
	$tpl  = OYS_Schedule::save_template( array( 'class_slug' => 'hatha-flow', 'weekday' => (int) $day, 'start_time' => '05:40', 'duration_min' => 90, 'format' => 'online', 'online_capacity' => 20, 'active' => 1, 'valid_from' => wp_date( 'Y-m-d', time() + 8 * DAY_IN_SECONDS ) ) );
	OYS_Schedule::generate( 3 );
	$dates = fn( $status ) => array_map( fn( $r ) => wp_date( 'Y-m-d', oys_ts( $r->starts_at ) ), array_filter( OYS_Schedule::query( array( 'from' => oys_now(), 'status' => $status ) ), fn( $r ) => (int) $r->template_id === $tpl ) );
	eq( array( wp_date( 'Y-m-d', time() + 9 * DAY_IN_SECONDS ), wp_date( 'Y-m-d', time() + 16 * DAY_IN_SECONDS ) ), array_values( $dates( 'scheduled' ) ), 'nothing before the first date' );
	$skip = wp_date( 'Y-m-d', time() + 16 * DAY_IN_SECONDS );
	eq( 1, oy_import_skip_dates( $tpl, array( $skip ) ), 'the date is left out' );
	ok( ! in_array( $skip, $dates( 'scheduled' ), true ) && in_array( $skip, $dates( 'cancelled' ), true ), 'cancelled, not deleted' );
	OYS_Schedule::generate( 4 );
	ok( ! in_array( $skip, $dates( 'scheduled' ), true ), 'and not made again' );
	ok( in_array( wp_date( 'Y-m-d', time() + 23 * DAY_IN_SECONDS ), $dates( 'scheduled' ), true ), 'the week after goes on' );
} );

test( 'hathaflow edition: a neutral demo studio, none of Olivia\'s content', function () {
	update_option( 'oy_edition', 'hathaflow' );
	try {
		ok( oy_is_demo() && ! oy_online_only(), 'the demo edition' );
		eq( 'Hathaflow', oy_site_name(), 'site name' );
		eq( 'hello@example.com', oy_brand( 'email' ), 'a sample address, not Olivia\'s' );
		eq( '', oy_brand( 'instagram' ), 'no social links' );
		ok( '' === oy_areas_list(), 'no Fort Myers areas' );
		ok( ! str_contains( oy_title_line() . oy_brand( 'sub' ) . oy_brand( 'about' ), 'Olivia' ), 'labels: no Olivia' );
		eq( 'about', oy_page_slug( 'about' ), 'English addresses' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
	$data = json_decode( (string) file_get_contents( oy_content_file( 'hathaflow' ) ), true );
	$text = wp_json_encode( $data, JSON_UNESCAPED_UNICODE );
	ok( is_array( $data ) && ! str_contains( $text, '—' ), 'demo copy: valid, no em dash' );
	ok( ! preg_match( '/Olivia|Olívia|Kovacs|Kovács|Fort Myers|Florid|Samadhi/u', $text ), 'demo copy: no Olivia, no Fort Myers' );
	ok( str_contains( $text, 'demo' ), 'demo copy: says it is a demo' );
	ok( empty( array_diff( array_keys( $data['pages'] ), array_keys( OY_PAGE_SLUGS ) ) ), 'demo pages are theme pages' );
	foreach ( $data['sessions'] as $s ) {
		ok( isset( $data['classes'][ $s['class'] ] ), 'timetable: ' . $s['class'] . ' is a class of this edition' );
	}
	preg_match_all( '/\{\{(page|class):([a-z0-9\-]+)\}\}/', $text, $m, PREG_SET_ORDER );
	foreach ( $m as $token ) {
		ok( isset( $data[ 'page' === $token[1] ? 'pages' : 'classes' ][ $token[2] ] ), 'link target exists in this edition: ' . $token[0] );
	}
	eq( 'en', $data['setup']['studio']['languages'], 'one language: English' );
	eq( 'usd', $data['setup']['studio']['currency'], 'dollars' );
} );

/* ---------- HathaFlow Live (LiveKit) ---------- */

// In-process LiveKit server API (Twirp): remembers what was asked, answers like the server.
$GLOBALS['lk_calls'] = array();
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( false !== $pre || ! OYS_Live::configured() || ! str_starts_with( $url, OYS_Live::api_base() . '/twirp/' ) ) {
		return $pre;
	}
	$method = substr( $url, strrpos( $url, '/' ) + 1 );
	$body   = json_decode( $args['body'] ?? '{}', true ) ?: array();
	$GLOBALS['lk_calls'][] = array( $method, $body, $args['headers']['Authorization'] ?? '' );
	$json = array();
	if ( 'ListParticipants' === $method ) {
		$json = array( 'participants' => $GLOBALS['lk_participants'] ?? array() );
	}
	return array( 'headers' => array(), 'body' => wp_json_encode( (object) $json ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
}, 8, 3 );
function lk_calls( $method ) {
	return array_values( array_filter( $GLOBALS['lk_calls'], fn( $c ) => $c[0] === $method ) );
}
function live_on( array $more = array() ) {
	OYS_Settings::update( array_merge( array( 'livekit_url' => 'wss://olivia.livekit.test', 'livekit_api_key' => 'APItest', 'livekit_api_secret' => 'secret-for-tests', 'live_on' => 1, 'live_record' => 'group', 'live_summary' => 'auto', 'live_intro_minutes' => 10, 'live_chat_days' => 7, 'live_replay_days' => 7, 'live_keep_days' => 30, 'live_open_minutes' => 10, 'live_grid_max' => 25 ), $more ) );
	$GLOBALS['lk_calls'] = array();
}
function live_off() {
	OYS_Settings::update( array( 'livekit_url' => '', 'livekit_api_key' => '', 'livekit_api_secret' => '', 'ai_api_key' => '' ) );
	unset( $GLOBALS['lk_participants'] );
}
/** The claims of a LiveKit token, after checking its signature. */
function lk_claims( $jwt ) {
	[ $h, $p, $s ] = explode( '.', $jwt );
	$sig = rtrim( strtr( base64_encode( hash_hmac( 'sha256', "$h.$p", 'secret-for-tests', true ) ), '+/', '-_' ), '=' );
	return hash_equals( $sig, $s ) ? json_decode( base64_decode( strtr( $p, '-_', '+/' ) ), true ) : null;
}
/** A REST request as the logged-in teacher (the studio). */
function live_owner_req( $method, $path, $params = array(), $body = null ) {
	$req = new WP_REST_Request( $method, '/oys/v1' . $path );
	$req->set_query_params( $params );
	if ( null !== $body ) {
		$req->set_body( $body );
	}
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	$res = rest_do_request( $req );
	wp_set_current_user( 0 );
	return array( $res->get_status(), $res->get_data() );
}

test( 'live: online people get their own live page, never Zoom; studio people none', function () {
	live_on();
	OYS_Settings::update( array( 'zoom_account_id' => 'acc', 'zoom_client_id' => 'id', 'zoom_client_secret' => 'secret', 'zoom_auto' => 1 ) );
	try {
		ok( OYS_Live::enabled() && ! OYS_Zoom::enabled(), 'our live classes on, Zoom stays out' );
		$s    = make_session( array( 'format' => 'hybrid', 'online_price' => 600 ) );
		$st   = OYS_Bookings::get( OYS_Bookings::book_manual( make_user(), $s, 'comp', false ) );
		$on   = OYS_Bookings::get( OYS_Bookings::book_manual( make_user(), $s, 'comp', false, false, 'online' ) );
		$link = OYS_Bookings::join_link( $on, $s );
		eq( '', OYS_Bookings::join_link( $st, $s ), 'studio booking: no link' );
		parse_str( (string) parse_url( $link, PHP_URL_QUERY ), $q );
		eq( (int) $s->id, (int) $q['live'], 'link: the class' );
		eq( (int) $on->id, (int) $q['b'], 'link: the booking' );
		eq( OYS_Live::sign( $s->id, $on->id ), $q['k'], 'link: signed' );
		ok( str_starts_with( $link, oys_page_url( 'account' ) ), 'on the account page' );
		eq( 0, count( $GLOBALS['lk_calls'] ), 'booking calls nobody: the room is made when people join' );
		$typed = make_session( array( 'format' => 'online', 'online_url' => 'https://meet.example.test/x' ) );
		$tb    = OYS_Bookings::get( OYS_Bookings::book_manual( make_user(), $typed, 'comp', false ) );
		eq( 'https://meet.example.test/x', OYS_Bookings::join_link( $tb, $typed ), 'a link typed in by hand is kept' );
		ok( ! OYS_Live::who( $s, $st->id, OYS_Live::sign( $s->id, $st->id ) ), 'a studio booking cannot open the live room' );
		ok( ! OYS_Live::who( $s, $on->id, 'wrong' ), 'a forged link is refused' );
		$other = make_session( array( 'format' => 'online' ) );
		ok( ! OYS_Live::who( $other, $on->id, OYS_Live::sign( $other->id, $on->id ) ), 'a booking opens only its own class' );
		$who = OYS_Live::who( $s, $on->id, OYS_Live::sign( $s->id, $on->id ) );
		ok( $who && ! $who['owner'] && (int) $who['booking']->id === (int) $on->id, 'own link: participant' );
		OYS_Bookings::cancel( $on->id, array( 'by_studio' => true ) );
		ok( ! OYS_Live::who( $s, $on->id, OYS_Live::sign( $s->id, $on->id ) ), 'cancelled: the link no longer opens the room' );
	} finally {
		OYS_Settings::update( array( 'zoom_account_id' => '', 'zoom_client_id' => '', 'zoom_client_secret' => '' ) );
		live_off();
	}
} );

test( 'live: joining – only the people who booked, ten minutes before; the teacher goes live; tokens signed', function () {
	live_on();
	try {
		$s   = make_session( array( 'format' => 'online', 'in_hours' => 3 ) );
		$b   = OYS_Bookings::get( OYS_Bookings::book_manual( make_user( 'Anna' ), $s, 'comp', false ) );
		$who = OYS_Live::who( $s, $b->id, OYS_Live::sign( $s->id, $b->id ) );
		eq( 'before', OYS_Live::phase( $s ), 'three hours before: not open yet' );
		ok( is_wp_error( OYS_Live::join( $s, $who ) ), 'participants wait until the room opens' );
		$s = OYS_Schedule::get( OYS_Schedule::save( array( 'starts_at' => oys_utc_plus( 12 * MINUTE_IN_SECONDS ), 'ends_at' => oys_utc_plus( 72 * MINUTE_IN_SECONDS ) ), $s->id ) );
		eq( 'before', OYS_Live::phase( $s ), 'twelve minutes before: still closed (it opens ten minutes before)' );
		eq( 'open', OYS_Live::phase( $s, true ), 'the teacher can go live an hour before' );
		$s = OYS_Schedule::get( OYS_Schedule::save( array( 'starts_at' => oys_utc_plus( 8 * MINUTE_IN_SECONDS ), 'ends_at' => oys_utc_plus( 68 * MINUTE_IN_SECONDS ) ), $s->id ) );
		$j = OYS_Live::join( $s, $who );
		ok( ! is_wp_error( $j ) && 'wss://olivia.livekit.test' === $j['url'], 'eight minutes before: in, on the LiveKit server' );
		$c = lk_claims( $j['token'] );
		ok( is_array( $c ), 'the entry token is signed with the secret' );
		eq( 'APItest', $c['iss'], 'token: issued with the API key' );
		eq( 'b' . $b->id, $c['sub'], 'token: the booking is the identity' );
		eq( 'Anna', $c['name'], 'token: her name' );
		eq( OYS_Live::room_name( $s->id ), $c['video']['room'], 'token: only this class\'s room' );
		ok( true === $c['video']['roomJoin'] && empty( $c['video']['roomAdmin'] ), 'token: joins, no admin rights' );
		ok( $c['exp'] >= oys_ts( $s->ends_at ) && $c['exp'] <= oys_ts( $s->ends_at ) + 31 * MINUTE_IN_SECONDS, 'token: valid until half an hour after the class' );
		ok( true === $c['video']['canPublish'] && array( 'camera', 'microphone' ) === $c['video']['canPublishSources'], 'small class: students may turn their camera on' );
		ok( ! $j['owner'] && ! $j['record'] && null === $j['intro'], 'a participant does not record or transcribe' );
		eq( 'student', json_decode( $c['metadata'], true )['role'], 'token: a student' );

		$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
		wp_set_current_user( $admin );
		$owner = OYS_Live::who( $s );
		ok( $owner && $owner['owner'], 'the studio joins as the teacher' );
		$j = OYS_Live::join( $s, $owner );
		$c = lk_claims( $j['token'] );
		ok( str_starts_with( $c['sub'], 'teacher-' ) && true === $c['video']['canPublish'] && empty( $c['video']['canPublishSources'] ), 'the teacher sends picture, sound (and music) freely' );
		ok( $j['record'] && 10 === $j['intro']['minutes'] && 'en-US' === $j['intro']['lang'], 'the teacher records and writes down the opening words, in the class\'s language' );
		eq( oys_ts( $s->starts_at ) * 1000, $j['intro']['start'], 'from the start of the class' );

		$big = make_session( array( 'format' => 'online', 'capacity' => 40, 'in_hours' => 0.1 ) );
		$bb  = OYS_Bookings::get( OYS_Bookings::book_manual( make_user(), $big, 'comp', false, true ) );
		wp_set_current_user( 0 );
		$c = lk_claims( OYS_Live::join( $big, OYS_Live::who( $big, $bb->id, OYS_Live::sign( $big->id, $bb->id ) ) )['token'] );
		ok( false === $c['video']['canPublish'] && true === $c['video']['canSubscribe'], 'big class: only the teacher is on screen' );
		wp_set_current_user( $admin );
		$p  = make_session( array( 'kind' => 'private', 'format' => 'online', 'in_hours' => 0.1 ) );
		$jp = OYS_Live::join( $p, OYS_Live::who( $p ) );
		ok( ! $jp['record'] && null === $jp['intro'] && $jp['twoWay'], 'private session: two-way, not recorded, no summary (by default)' );
		live_on( array( 'live_record' => 'none' ) );
		ok( ! OYS_Live::join( $s, $owner )['record'], 'recording can be switched off' );
		wp_set_current_user( 0 );

		OYS_Schedule::cancel_session( $s->id );
		ok( 1 === count( lk_calls( 'DeleteRoom' ) ) && OYS_Live::room_name( $s->id ) === lk_calls( 'DeleteRoom' )[0][1]['room'], 'cancelled class: the room closes' );
		$auth = lk_claims( substr( lk_calls( 'DeleteRoom' )[0][2], 7 ) );
		ok( ! empty( $auth['video']['roomCreate'] ), 'the server API is called with a signed server token' );
	} finally {
		wp_set_current_user( 0 );
		live_off();
	}
} );

test( 'live: the teacher mutes everyone (not herself)', function () {
	live_on();
	try {
		$s = make_session( array( 'format' => 'online', 'in_hours' => 0.1 ) );
		$b = OYS_Bookings::get( OYS_Bookings::book_manual( make_user(), $s, 'comp', false, true ) );
		OYS_Live::ensure_row( $s );
		$GLOBALS['lk_participants'] = array(
			array( 'identity' => 'teacher-1', 'tracks' => array( array( 'sid' => 'TR_t', 'type' => 'AUDIO', 'muted' => false ) ) ),
			array( 'identity' => 'b1', 'tracks' => array( array( 'sid' => 'TR_a', 'type' => 'AUDIO', 'muted' => false ), array( 'sid' => 'TR_v', 'type' => 'VIDEO', 'muted' => false ) ) ),
			array( 'identity' => 'b2', 'tracks' => array( array( 'sid' => 'TR_b', 'type' => 'AUDIO', 'muted' => true ) ) ),
		);
		list( $code ) = api( 'POST', '/live/' . $s->id . '/mute-all?b=' . $b->id . '&k=' . OYS_Live::sign( $s->id, $b->id ) );
		eq( 403, $code, 'a participant cannot mute the others' );
		list( $code, $data ) = live_owner_req( 'POST', '/live/' . $s->id . '/mute-all' );
		ok( 200 === $code && 1 === $data['muted'], 'one microphone muted' );
		$m = lk_calls( 'MutePublishedTrack' );
		ok( 1 === count( $m ) && 'b1' === $m[0][1]['identity'] && 'TR_a' === $m[0][1]['track_sid'] && true === $m[0][1]['muted'], 'the open student microphone, not the teacher, not the video' );
	} finally {
		live_off();
	}
} );

test( 'settings page: secrets (LiveKit, Stripe, Zoom) are never printed back into the page', function () {
	if ( ! class_exists( 'OYS_Admin' ) ) {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once OYS_DIR . 'includes/admin/class-admin.php';
	}
	$before = OYS_Settings::all();
	OYS_Settings::update( array( 'livekit_url' => 'wss://test-proj.livekit.cloud', 'livekit_api_key' => 'APIabc123', 'livekit_api_secret' => 'lk-secret-should-not-show', 'stripe_live_secret' => 'sk_live_should_not_show' ) );
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	ob_start();
	OYS_Admin::page_settings();
	$html = ob_get_clean();
	wp_set_current_user( 0 );
	update_option( OYS_Settings::OPTION, $before );
	ok( str_contains( $html, 'name="s[livekit_api_secret]"' ) && str_contains( $html, 'name="s[livekit_url]"' ) && str_contains( $html, 'name="s[livekit_api_key]"' ), 'the LiveKit fields are on the settings page' );
	ok( ! str_contains( $html, 'lk-secret-should-not-show' ) && ! str_contains( $html, 'sk_live_should_not_show' ), 'the saved secrets are not in the page' );
	ok( str_contains( $html, 'wss://test-proj.livekit.cloud' ), 'the URL (not a secret) is shown' );
	ok( in_array( 'livekit_api_secret', OYS_Admin::SECRETS, true ) && in_array( 'stripe_live_secret', OYS_Admin::SECRETS, true ), 'an empty secret field keeps the saved one' );
} );

test( 'signed links are bound to the site (on a network one teacher\'s link must not open another\'s class)', function () {
	$a = array( OYS_Live::sign( 7, 3 ), OYS_Stripe::order_key( 5 ), OYS_Newsletter::unsubscribe_url( 9 ) );
	$keep = $GLOBALS['blog_id'];
	$GLOBALS['blog_id'] = 2;
	$b = array( OYS_Live::sign( 7, 3 ), OYS_Stripe::order_key( 5 ), OYS_Newsletter::unsubscribe_url( 9 ) );
	$GLOBALS['blog_id'] = $keep;
	ok( $a[0] !== $b[0] && $a[1] !== $b[1] && $a[2] !== $b[2], 'the same ids on another site give another signature' );
	eq( $a[0], OYS_Live::sign( 7, 3 ), 'stable on the same site' );
} );

test( 'live: the test class – open any time, test participants without bookings, never on the timetable or bookable', function () {
	live_on();
	try {
		$s = OYS_Live::open_test();
		ok( OYS_Live::is_test( $s ) && 'open' === OYS_Live::phase( $s ) && 'open' === OYS_Live::phase( $s, true ), 'open right away, for the teacher and the participants' );
		ok( ! in_array( (int) $s->id, array_map( fn( $x ) => (int) $x->id, OYS_Schedule::upcoming_public( 30 ) ), true ), 'not on the public timetable' );
		ok( '' !== OYS_Schedule::closed_reason( $s ), 'not bookable' );
		$links = OYS_Live::test_links();
		eq( OYS_Live::TEST_PEOPLE, count( $links['people'] ), 'a link for each test participant' );
		parse_str( (string) wp_parse_url( $links['people'][2], PHP_URL_QUERY ), $q );
		$who = OYS_Live::who( $s, (int) $q['b'], $q['k'] );
		ok( $who && ! $who['owner'] && str_contains( $who['name'], '2' ), 'the participant link lets test participant 2 in (no booking, no login)' );
		ok( null === OYS_Live::who( $s, (int) $q['b'], 'wrong' ), 'not with a wrong signature' );
		ok( null === OYS_Live::who( make_session( array( 'format' => 'online', 'in_hours' => 0.1 ) ), (int) $q['b'], $q['k'] ), 'and a test link opens no other class' );
		$r = OYS_Live::join( $s, $who );
		ok( ! is_wp_error( $r ) && str_starts_with( $r['me'], 'b' ) && false === $r['owner'], 'the test participant gets a token' );
		ok( OYS_Live::post_message( $s, $who, 'Szia!' ) > 0, 'and can write in the chat' );
		list( $code, $data ) = api( 'GET', '/live/' . $s->id . '/chat?b=' . $q['b'] . '&k=' . $q['k'] );
		ok( 200 === $code && 1 === count( $data['messages'] ) && $data['messages'][0]['mine'], 'sees the message as their own' );
		$again = OYS_Live::open_test();
		eq( (int) $s->id, (int) $again->id, 'opening it again keeps the same class' );
		list( , $data ) = api( 'GET', '/live/' . $s->id . '/chat?b=' . $q['b'] . '&k=' . $q['k'] );
		eq( 0, count( $data['messages'] ), 'and starts afresh (the chat is empty)' );
	} finally {
		live_off();
	}
} );

test( 'Áron, 16 December: the class never breaks – a new room, the backup project, the emergency link', function () {
	live_on( array( 'livekit2_url' => 'wss://backup.livekit.test', 'livekit2_api_key' => 'APIbackup', 'livekit2_api_secret' => 'backup-secret', 'live_emergency_url' => 'https://meet.example.test/oliviajoga' ) );
	$GLOBALS['lk_down'] = false;
	$net = function ( $pre, $args, $url ) {
		$ok = array( 'headers' => array(), 'body' => '{}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
		if ( str_starts_with( $url, 'https://backup.livekit.test/twirp/' ) ) {
			$GLOBALS['lk_calls'][] = array( 'backup:' . substr( $url, strrpos( $url, '/' ) + 1 ), json_decode( $args['body'] ?? '{}', true ), $args['headers']['Authorization'] ?? '' );
			return $ok;
		}
		if ( ! empty( $GLOBALS['lk_down'] ) && str_starts_with( $url, 'https://olivia.livekit.test/twirp/' ) ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		}
		return $pre;
	};
	add_filter( 'pre_http_request', $net, 5, 3 );
	try {
		$s    = make_session( array( 'format' => 'online', 'in_hours' => 0.1 ) );
		$b    = OYS_Bookings::get( OYS_Bookings::book_manual( make_user( 'Rita' ), $s, 'comp', false, true ) );
		$q    = '?b=' . $b->id . '&k=' . OYS_Live::sign( $s->id, $b->id );
		$base = OYS_Live::room_name( $s->id );
		list( , $j0 ) = api( 'POST', '/live/' . $s->id . '/join' . $q );
		ok( 0 === $j0['gen'] && 'wss://olivia.livekit.test' === $j0['url'] && false === $j0['backup'] && $base === lk_claims( $j0['token'] )['video']['room'], 'at first: the first room, in the first project' );
		// the teacher's „New room” (the service answers): a new room in the same project, the old one closes
		$GLOBALS['lk_calls'] = array();
		list( $code, $j1 ) = live_owner_req( 'POST', '/live/' . $s->id . '/failover', array( 'gen' => 0, 'reason' => 'manual' ) );
		ok( 200 === $code && 1 === $j1['gen'] && $base . '-r1' === lk_claims( $j1['token'] )['video']['room'] && 'wss://olivia.livekit.test' === $j1['url'], 'New room: the next room, same project' );
		ok( (bool) array_filter( lk_calls( 'DeleteRoom' ), fn( $c ) => $base === $c[1]['room'] ), '… the old room closes (whoever is left there comes over)' );
		list( , $again ) = live_owner_req( 'POST', '/live/' . $s->id . '/failover', array( 'gen' => 0, 'reason' => 'connect' ) );
		eq( 1, $again['gen'], 'a second request from the old room does not move it again' );
		list( , $poll ) = api( 'GET', '/live/' . $s->id . '/chat' . $q );
		ok( 1 === $poll['gen'] && '' === $poll['sos'], 'the participants\' chat poll brings the new room (their browser goes over by itself)' );
		// the first project's service does not answer: the class moves to the backup project
		$GLOBALS['lk_down'] = true;
		list( , $j2 ) = live_owner_req( 'POST', '/live/' . $s->id . '/failover', array( 'gen' => 1, 'reason' => 'connect' ) );
		[ $h, $pl, $sg ] = explode( '.', $j2['token'] );
		$claims = json_decode( base64_decode( strtr( $pl, '-_', '+/' ) ), true );
		$signed = hash_equals( rtrim( strtr( base64_encode( hash_hmac( 'sha256', "$h.$pl", 'backup-secret', true ) ), '+/', '-_' ), '=' ), $sg );
		ok( 2 === $j2['gen'] && 'wss://backup.livekit.test' === $j2['url'] && true === $j2['backup'] && $signed && 'APIbackup' === $claims['iss'] && $base . '-r2' === $claims['video']['room'], 'the service does not answer: the new room is in the backup project, the token signed with its key' );
		list( , $jb ) = api( 'POST', '/live/' . $s->id . '/join' . $q );
		ok( 'wss://backup.livekit.test' === $jb['url'] && null === lk_claims( $jb['token'] ) && 2 === $jb['gen'], 'the participants come into the backup project too' );
		// the emergency link: only the teacher switches it; everyone's poll brings it
		list( $code ) = api( 'POST', '/live/' . $s->id . '/sos' . $q, array( 'on' => 1 ) );
		eq( 403, $code, 'a participant cannot send everyone to the emergency link' );
		list( , $sos ) = live_owner_req( 'POST', '/live/' . $s->id . '/sos', array( 'on' => 1 ) );
		list( , $poll ) = api( 'GET', '/live/' . $s->id . '/chat' . $q );
		ok( 'https://meet.example.test/oliviajoga' === $sos['sos'] && 'https://meet.example.test/oliviajoga' === $poll['sos'], 'the teacher sends everyone there: every participant\'s poll brings the link' );
		live_owner_req( 'POST', '/live/' . $s->id . '/sos', array( 'on' => 0 ) );
		list( , $poll ) = api( 'GET', '/live/' . $s->id . '/chat' . $q );
		eq( '', $poll['sos'], '… and off again' );
		// the end: the room in the backup project closes; the way back in stops
		$GLOBALS['lk_calls'] = array();
		live_owner_req( 'POST', '/live/' . $s->id . '/end' );
		ok( (bool) array_filter( $GLOBALS['lk_calls'], fn( $c ) => 'backup:DeleteRoom' === $c[0] && $base . '-r2' === $c[1]['room'] ), '„End the class” closes the room where the class is (the backup project)' );
		list( $code, $err ) = api( 'POST', '/live/' . $s->id . '/join' . $q );
		ok( 409 === $code && 'oys_live_over' === $err['code'], 'after the end the browser trying to get back in is told „over” (it shows the page after the class)' );
		OYS_Live::wipe( $s->id );
		ok( 0 === OYS_Live::gen( $s->id ) && false === get_option( 'oys_live_emergency_' . $s->id ), 'the class\'s data goes: no room number, no emergency flag' );
		// the browser's side
		$js = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
		ok( str_contains( $js, "comeBack(t.backLost); // the network, the service, the room closed or moved" ) && str_contains( $js, "back.timer = setTimeout(tryBack, Math.min(10000, 1000 * Math.pow(2, back.tries - 1)));" ), 'whoever drops out is taken back in by the browser, again and again (1, 2, 4 … 10 seconds)' );
		ok( str_contains( $js, "var go = cfg.owner && back.tries % 3 === 0" ) && str_contains( $js, "api('/failover', { method: 'POST', body: { gen: curGen, reason: 'connect' } })" ), 'the teacher: after two failed tries the class moves to a new room' );
		ok( str_contains( $js, 'rec.clones.camera = cam.track.mediaStreamTrack.clone();' ) && str_contains( $js, 'rec.clones[k].enabled = !off;' ), 'the recording is made from copies of the camera and microphone (it goes on through a drop; quiet when she mutes)' );
		ok( str_contains( $js, 'musicPublish(); // the music plays on: to the new room' ) && str_contains( $js, "if (reason === R.CLIENT_INITIATED || reason === R.DUPLICATE_IDENTITY || reason === R.PARTICIPANT_REMOVED) {" ), 'the music goes on in the new room; leaving, another device and being taken out are not drops' );
		ok( in_array( 'livekit2_api_secret', OYS_Admin::SECRETS, true ), 'the backup project\'s secret is kept like the first one\'s' );
		eq( array( 'Megszakadt a kapcsolat', 'Mindenki a vész-linkre', 'Új szoba (ha akadozik)' ), OYS_I18n::with( 'hu', fn() => array( __( 'The connection dropped', 'olivia-studio' ), __( 'Everyone to the emergency link', 'olivia-studio' ), __( 'New room (if it is not working well)', 'olivia-studio' ) ) ), 'in Hungarian' );
	} finally {
		remove_filter( 'pre_http_request', $net, 5 );
		unset( $GLOBALS['lk_down'] );
		OYS_Settings::update( array( 'livekit2_url' => '', 'livekit2_api_key' => '', 'livekit2_api_secret' => '', 'live_emergency_url' => '' ) );
		live_off();
	}
} );

test( 'live: raise hand – the teacher sees it in her chat poll and lowers it', function () {
	live_on();
	try {
		$s  = make_session( array( 'format' => 'online', 'in_hours' => 0.1 ) );
		$b  = OYS_Bookings::get( OYS_Bookings::book_manual( make_user( 'Anna' ), $s, 'comp', false, true ) );
		$q  = '?b=' . $b->id . '&k=' . OYS_Live::sign( $s->id, $b->id );
		list( $code, $data ) = api( 'POST', '/live/' . $s->id . '/hand' . $q, array( 'up' => true ) );
		ok( 200 === $code && array( 'b' . $b->id ) === $data['hands'], 'the student raises a hand' );
		list( , $data ) = api( 'GET', '/live/' . $s->id . '/chat' . $q );
		ok( true === $data['hand'] && null === $data['hands'], 'the student sees only her own hand, not the others' );
		list( , $data ) = live_owner_req( 'GET', '/live/' . $s->id . '/chat' );
		$h = (array) $data['hands'];
		ok( isset( $h[ 'b' . $b->id ] ) && '' !== $h[ 'b' . $b->id ], 'the teacher gets the raised hand with the name' );
		list( $code ) = api( 'POST', '/live/' . $s->id . '/hand?b=' . $b->id . '&k=wrong', array( 'up' => true ) );
		eq( 403, $code, 'not with a wrong link' );
		live_owner_req( 'POST', '/live/' . $s->id . '/hand', array( 'up' => false, 'identity' => 'b' . $b->id ) );
		list( , $data ) = api( 'GET', '/live/' . $s->id . '/chat' . $q );
		ok( false === $data['hand'], 'the teacher lowered it' );
	} finally {
		live_off();
	}
} );

test( 'live: the recording – only the teacher records, pieces in order, the participants watch it, deleted later', function () {
	live_on();
	try {
		$s = make_session( array( 'format' => 'online', 'in_hours' => 0.1 ) );
		$b = OYS_Bookings::get( OYS_Bookings::book_manual( make_user(), $s, 'comp', false, true ) );
		$k = OYS_Live::sign( $s->id, $b->id );
		list( $code ) = api( 'POST', '/live/' . $s->id . '/rec?b=' . $b->id . '&k=' . $k, array( 'mime' => 'video/webm' ) );
		eq( 403, $code, 'a participant cannot record' );
		list( $code, $data ) = live_owner_req( 'POST', '/live/' . $s->id . '/rec', array( 'mime' => 'video/webm;codecs=vp8,opus' ) );
		ok( 200 === $code && preg_match( '/^[a-z0-9]{12}$/', $data['id'] ), 'the teacher starts a recording' );
		$rid = $data['id'];
		list( $code, $data ) = live_owner_req( 'POST', '/live/' . $s->id . '/rec/' . $rid . '/chunk', array( 'seq' => 0 ), 'AAAA' );
		ok( 200 === $code && 1 === $data['seq'], 'first piece saved' );
		list( $code, $data ) = live_owner_req( 'POST', '/live/' . $s->id . '/rec/' . $rid . '/chunk', array( 'seq' => 0 ), 'AAAA' );
		ok( 200 === $code && 1 === $data['seq'], 'the same piece again (a retry) is not saved twice' );
		list( $code, $data ) = live_owner_req( 'POST', '/live/' . $s->id . '/rec/' . $rid . '/chunk', array( 'seq' => 2 ), 'CCCC' );
		ok( 409 === $code && 1 === $data['data']['seq'], 'a gap is refused, with the piece expected' );
		live_owner_req( 'POST', '/live/' . $s->id . '/rec/' . $rid . '/chunk', array( 'seq' => 1 ), 'BBBB' );
		$row  = OYS_Live::row( $s->id );
		$recs = OYS_Live::recordings( $row );
		eq( 'AAAABBBB', file_get_contents( OYS_Live::rec_dir() . '/' . $recs[0]['file'] ), 'the file is the pieces in order' );
		ok( str_contains( OYS_Live::rec_dir(), '/oys-live-' ) && is_file( OYS_Live::rec_dir() . '/index.php' ), 'kept in a folder nobody can guess, not listed' );
		eq( array(), OYS_Live::watchable( $row ), 'not watchable while recording' );
		live_owner_req( 'POST', '/live/' . $s->id . '/rec/' . $rid . '/stop', array( 'seconds' => 3600 ) );
		$rec = OYS_Live::watchable( OYS_Live::row( $s->id ) );
		ok( 1 === count( $rec ) && 60 === $rec[0]['minutes'] && 'video/webm' === $rec[0]['mime'], 'stopped: watchable, 60 minutes' );
		list( $code ) = live_owner_req( 'POST', '/live/' . $s->id . '/rec/' . $rid . '/chunk', array( 'seq' => 2 ), 'DDDD' );
		eq( 410, $code, 'a closed recording takes no more pieces (gone: the browser drops it)' );
		$url = OYS_Live::replay_url( $s->id, $rid, OYS_Live::who( $s, $b->id, $k ) );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
		ok( (int) $q['oys_replay'] === (int) $s->id && $q['rec'] === $rid && $q['k'] === $k, 'the participant\'s replay address carries their own signed link' );

		// A recording left open (the teacher closed the page) is closed after the class.
		$s2 = make_session( array( 'format' => 'online', 'in_hours' => 0.1 ) );
		list( , $d2 ) = live_owner_req( 'POST', '/live/' . $s2->id . '/rec', array( 'mime' => 'video/mp4' ) );
		live_owner_req( 'POST', '/live/' . $s2->id . '/rec/' . $d2['id'] . '/chunk', array( 'seq' => 0 ), 'MP4' );
		OYS_Schedule::save( array( 'starts_at' => oys_utc_plus( -2 * HOUR_IN_SECONDS ), 'ends_at' => oys_utc_plus( -HOUR_IN_SECONDS ) ), $s2->id );
		OYS_Live::process();
		$r2 = OYS_Live::watchable( OYS_Live::row( $s2->id ) );
		ok( 1 === count( $r2 ) && 'video/mp4' === $r2[0]['mime'], 'closed and watchable after the class' );
		eq( 'done', OYS_Live::row( $s2->id )->state, 'processed' );

		// After `live_keep_days` the files go.
		$file = OYS_Live::rec_dir() . '/' . OYS_Live::recordings( OYS_Live::row( $s2->id ) )[0]['file'];
		OYS_Schedule::save( array( 'starts_at' => oys_utc_plus( -40 * DAY_IN_SECONDS ), 'ends_at' => oys_utc_plus( -40 * DAY_IN_SECONDS + HOUR_IN_SECONDS ) ), $s2->id );
		OYS_Live::clean_up();
		ok( ! is_file( $file ) && array() === OYS_Live::recordings( OYS_Live::row( $s2->id ) ), 'deleted after 30 days' );
		wp_delete_file( OYS_Live::rec_dir() . '/' . $recs[0]['file'] );
	} finally {
		live_off();
	}
} );

/** A finished recording of a class that is moved $days_ago into the past (the live tests' REST, as the studio). */
function hub_recorded_class( $days_ago, $args = array() ) {
	$s = make_session( array_merge( array( 'format' => 'online', 'in_hours' => 0.1 ), $args ) );
	list( , $d ) = live_owner_req( 'POST', '/live/' . $s->id . '/rec', array( 'mime' => 'video/mp4' ) );
	live_owner_req( 'POST', '/live/' . $s->id . '/rec/' . $d['id'] . '/chunk', array( 'seq' => 0 ), 'MP4DATA' );
	live_owner_req( 'POST', '/live/' . $s->id . '/rec/' . $d['id'] . '/stop', array( 'seconds' => 75 * 60 ) );
	$end = time() - (int) round( $days_ago * DAY_IN_SECONDS );
	OYS_Schedule::save( array( 'starts_at' => gmdate( 'Y-m-d H:i:s', $end - 90 * MINUTE_IN_SECONDS ), 'ends_at' => gmdate( 'Y-m-d H:i:s', $end ) ), $s->id );
	return array( OYS_Schedule::get( $s->id ), $d['id'] );
}

test( 'hub: the recordings – newest first, play and save, the participants\' days, test rooms out, a teacher sees her own', function () {
	global $wpdb;
	live_on();
	$files = array();
	// The test site keeps the UI tests' recorded classes (after a day of full runs, hundreds in the last month): the list
	// reads at most 300, so the 10-day-old class fell out (2 January 2027). Set aside here, rolled back after the test.
	$wpdb->query( 'UPDATE ' . OYS_Live::table() . " SET recordings = '' WHERE recordings LIKE '%finished%'" );
	try {
		// Áron, 18 December: „a stúdió hubba tedd bele a felvételeket is, hogy könnyen el lehessen érni”
		list( $old, $old_rec ) = hub_recorded_class( 10 );
		list( $new, $new_rec ) = hub_recorded_class( 1 );
		list( $test ) = hub_recorded_class( 1 );
		$wpdb->update( OYS_Install::table( 'sessions' ), array( 'kind' => 'test' ), array( 'id' => $test->id ) );
		OYS_Bookings::book_manual( make_user(), $new, 'comp', false, true );
		foreach ( array( $old, $new, $test ) as $x ) {
			foreach ( OYS_Live::recordings( OYS_Live::row( $x->id ) ) as $r ) {
				$files[] = OYS_Live::rec_dir() . '/' . $r['file'];
			}
		}
		wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
		$r   = OYS_Hub_Classes::recordings( 1000 ); // the test site keeps the UI tests' recorded classes too
		$ids = array_map( fn( $i ) => $i['id'], $r['items'] );
		ok( in_array( (int) $new->id, $ids, true ) && in_array( (int) $old->id, $ids, true ), 'the recorded classes are listed' );
		ok( array_search( (int) $new->id, $ids, true ) < array_search( (int) $old->id, $ids, true ), 'newest first' );
		ok( ! in_array( (int) $test->id, $ids, true ), 'the test room is not listed' );
		$n = array_values( array_filter( $r['items'], fn( $i ) => $i['id'] === (int) $new->id ) )[0];
		$o = array_values( array_filter( $r['items'], fn( $i ) => $i['id'] === (int) $old->id ) )[0];
		eq( 75, $n['minutes'], 'its length' );
		eq( 1, $n['booked'], 'how many booked it' );
		ok( $n['open'] && ! $o['open'], 'the participants can watch it for 7 days, then no more' );
		ok( '' !== $n['until'] && '' !== $n['gone'], 'until when they can watch it, when it is deleted' );
		$part = $n['parts'][0];
		eq( $new_rec, $part['id'], 'the part' );
		parse_str( (string) parse_url( $part['play'], PHP_URL_QUERY ), $q );
		ok( (int) $q['oys_replay'] === (int) $new->id && $q['rec'] === $new_rec && empty( $q['dl'] ), 'played from the teacher\'s own address' );
		parse_str( (string) parse_url( $part['download'], PHP_URL_QUERY ), $q );
		ok( '1' === (string) ( $q['dl'] ?? '' ), 'saved with the download address' );
		ok( false === $r['canDrive'] && false === $n['canDrive'], 'no Drive button while the Drive is not connected' );
		eq( OYS_Live::url( $new->id ), $n['page'], 'the class page (memo)' );
		$recent = array_map( fn( $i ) => $i['id'], OYS_Hub_Classes::recordings( 1000, 3 )['items'] ); // the test site keeps the UI tests' classes too
		ok( in_array( (int) $new->id, $recent, true ) && ! in_array( (int) $old->id, $recent, true ), 'on Today: only the last 3 days' );
		ok( count( OYS_Hub_Classes::recordings( 2, 3 )['items'] ) <= 2, '… at most two' );
		eq( 1, OYS_Hub_Classes::sheet( $new )['recs'], 'the class sheet knows it has a recording' );
		eq( 0, OYS_Hub_Classes::sheet( make_session( array( 'format' => 'online' ) ) )['recs'], '… and when it has none' );

		// REST: the list, one class, the Drive refused while not connected
		$res = rest_do_request( new WP_REST_Request( 'GET', '/oys/v1/hub/recordings' ) );
		ok( 200 === $res->get_status() && count( $res->get_data()['items'] ) >= 2, 'GET hub/recordings' );
		$req = new WP_REST_Request( 'GET', '/oys/v1/hub/recordings' );
		$req->set_query_params( array( 'class' => $old->id ) );
		eq( array( (int) $old->id ), array_map( fn( $i ) => $i['id'], rest_do_request( $req )->get_data()['items'] ), 'one class (its sheet)' );
		$res = rest_do_request( new WP_REST_Request( 'POST', '/oys/v1/hub/recordings/' . $new->id . '/' . $new_rec . '/drive' ) );
		eq( 409, $res->get_status(), 'to the Drive: not connected yet' );

		// a teacher sees her own classes' recordings only
		$t   = make_teacher();
		$uid = OYS_Teachers::give_access( $t->id );
		$wpdb->update( OYS_Install::table( 'sessions' ), array( 'teacher_id' => $t->id ), array( 'id' => $old->id ) );
		wp_set_current_user( $uid );
		eq( array( (int) $old->id ), array_map( fn( $i ) => $i['id'], OYS_Hub_Classes::recordings()['items'] ), 'the teacher: only her own class' );
		$req = new WP_REST_Request( 'GET', '/oys/v1/hub/recordings' );
		$req->set_query_params( array( 'class' => $new->id ) );
		eq( 404, rest_do_request( $req )->get_status(), 'another teacher\'s class: not hers' );
		wp_set_current_user( 0 );
		eq( 401, rest_do_request( new WP_REST_Request( 'GET', '/oys/v1/hub/recordings' ) )->get_status(), 'logged out: no' );
	} finally {
		wp_set_current_user( 0 );
		foreach ( $files as $f ) {
			if ( is_file( $f ) ) {
				wp_delete_file( $f );
			}
		}
		live_off();
	}
} );

test( 'live: the class chat stays after class, people remove their own messages', function () {
	live_on();
	try {
		$s  = make_session( array( 'format' => 'online', 'in_hours' => 0.1 ) );
		$a  = OYS_Bookings::get( OYS_Bookings::book_manual( make_user( 'Anna' ), $s, 'comp', false, true ) );
		$c  = OYS_Bookings::get( OYS_Bookings::book_manual( make_user( 'Csilla' ), $s, 'comp', false, true ) );
		$ka = OYS_Live::sign( $s->id, $a->id );
		list( $code, $data ) = api( 'POST', '/live/' . $s->id . '/chat?b=' . $a->id . '&k=' . $ka, array( 'body' => "Hi everyone!\nSee you on the mat" ) );
		eq( 200, $code, 'participant writes with their own link' );
		$mid = $data['id'];
		list( $code ) = api( 'POST', '/live/' . $s->id . '/chat?b=' . $a->id . '&k=' . $ka, array( 'body' => 'again' ) );
		eq( 400, $code, 'two seconds between messages' );
		list( $code ) = api( 'POST', '/live/' . $s->id . '/chat?b=' . $a->id . '&k=bad', array( 'body' => 'x' ) );
		eq( 403, $code, 'a forged link cannot write' );
		list( $code, $data ) = api( 'GET', '/live/' . $s->id . '/chat?b=' . $c->id . '&k=' . OYS_Live::sign( $s->id, $c->id ) );
		eq( 200, $code, 'the other participant reads' );
		eq( 1, count( $data['messages'] ), 'one message' );
		eq( "Hi everyone!\nSee you on the mat", $data['messages'][0]['body'], 'line breaks kept' );
		ok( ! $data['messages'][0]['mine'] && ! $data['messages'][0]['can_del'], 'not hers: she cannot remove it' );
		list( $code ) = api( 'DELETE', '/live/' . $s->id . '/chat/' . $mid . '?b=' . $c->id . '&k=' . OYS_Live::sign( $s->id, $c->id ) );
		eq( 403, $code, 'someone else\'s message stays' );

		// After class: still there, people can keep talking for `live_chat_days`.
		$s = OYS_Schedule::get( OYS_Schedule::save( array( 'starts_at' => oys_utc_plus( -3 * DAY_IN_SECONDS ), 'ends_at' => oys_utc_plus( -3 * DAY_IN_SECONDS + HOUR_IN_SECONDS ) ), $s->id ) );
		eq( 'over', OYS_Live::phase( $s ), 'class over' );
		delete_transient( 'oys_live_chat_' . md5( $s->id . '|b' . $c->id ) );
		list( $code ) = api( 'POST', '/live/' . $s->id . '/chat?b=' . $c->id . '&k=' . OYS_Live::sign( $s->id, $c->id ), array( 'body' => 'Thank you, it was lovely' ) );
		eq( 200, $code, 'three days later: still talking' );
		list( , $data ) = api( 'GET', '/live/' . $s->id . '/chat?b=' . $a->id . '&k=' . $ka . '&after=' . $mid );
		eq( 1, count( $data['messages'] ), 'only the new message after the last one seen' );
		list( $code ) = api( 'DELETE', '/live/' . $s->id . '/chat/' . $mid . '?b=' . $a->id . '&k=' . $ka );
		eq( 200, $code, 'she removes her own message' );
		list( , $data ) = api( 'GET', '/live/' . $s->id . '/chat?b=' . $c->id . '&k=' . OYS_Live::sign( $s->id, $c->id ) . '&after=' . $mid );
		ok( in_array( $mid, $data['gone'], true ), 'the others see it go' );
		live_on( array( 'live_chat_days' => 2 ) );
		delete_transient( 'oys_live_chat_' . md5( $s->id . '|b' . $a->id ) );
		list( $code, $data ) = api( 'POST', '/live/' . $s->id . '/chat?b=' . $a->id . '&k=' . $ka, array( 'body' => 'late' ) );
		eq( 400, $code, 'after `live_chat_days` the chat closes' );
		list( $code, $data ) = api( 'GET', '/live/' . $s->id . '/chat?b=' . $a->id . '&k=' . $ka );
		ok( 200 === $code && false === $data['open'] && 1 === count( $data['messages'] ), 'but it can still be read' );
	} finally {
		live_off();
	}
} );


test( 'live: after class – the opening words, written down in the teacher\'s browser, summarised by the AI', function () {
	live_on();
	OYS_Settings::update( array( 'ai_api_key' => 'sk-ant-test', 'ai_model' => 'claude-opus-5', 'languages' => 'hu', 'default_lang' => 'hu' ) );
	$sent = null;
	$fake = function ( $pre, $args, $url ) use ( &$sent ) {
		if ( ! str_starts_with( $url, OYS_AI::api_url() ) ) {
			return $pre;
		}
		$sent  = json_decode( $args['body'], true );
		$reply = array( 'stop_reason' => 'end_turn', 'content' => array( array( 'type' => 'text', 'text' => wp_json_encode( array( 'summary' => 'Olivia arról beszélt, hogy a légzés vezeti a mozdulatot.' ) ) ) ) );
		return array( 'headers' => array(), 'body' => wp_json_encode( $reply ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	};
	add_filter( 'pre_http_request', $fake, 5, 3 );
	try {
		$s = make_session( array( 'format' => 'online', 'in_hours' => 0.1 ) );
		$b = OYS_Bookings::get( OYS_Bookings::book_manual( make_user(), $s, 'comp', false, true ) );
		$k = OYS_Live::sign( $s->id, $b->id );
		list( $code ) = api( 'POST', '/live/' . $s->id . '/transcript?b=' . $b->id . '&k=' . $k, array( 'text' => 'hello' ) );
		eq( 403, $code, 'only the teacher\'s words are written down' );
		live_owner_req( 'POST', '/live/' . $s->id . '/transcript', array( 'text' => 'Sziasztok, ma a légzésre figyelünk.' ) );
		live_owner_req( 'POST', '/live/' . $s->id . '/transcript', array( 'text' => 'A légzés vezeti a mozdulatot.' ) );
		eq( 'Sziasztok, ma a légzésre figyelünk. A légzés vezeti a mozdulatot.', OYS_Live::row( $s->id )->transcript, 'the pieces add up' );
		$s = OYS_Schedule::get( OYS_Schedule::save( array( 'starts_at' => oys_utc_plus( -2 * HOUR_IN_SECONDS ), 'ends_at' => oys_utc_plus( -HOUR_IN_SECONDS ) ), $s->id ) );
		ok( ! OYS_Live::add_transcript( $s, 'late words' ), 'nothing is added after the opening minutes' );
		OYS_Live::process();
		$row = OYS_Live::row( $s->id );
		eq( 'done', $row->state, 'processed' );
		eq( 'Olivia arról beszélt, hogy a légzés vezeti a mozdulatot.', $row->summary, 'summary stored' );
		eq( 'published', $row->summary_status, 'shown right away (auto)' );
		ok( str_contains( $sent['system'], 'Hungarian' ) && str_contains( $sent['system'], 'not quote her word for word' ), 'Hungarian, not word for word' );
		ok( str_contains( $sent['messages'][0]['content'], 'A légzés vezeti a mozdulatot.' ), 'the transcript is sent' );
		eq( 'json_schema', $sent['output_config']['format']['type'], 'structured answer' );

		$_GET = array( 'live' => $s->id, 'b' => $b->id, 'k' => $k );
		$page = OYS_Live::page();
		ok( str_contains( $page, 'a légzés vezeti a mozdulatot' ) && str_contains( $page, 'data-live-messages' ) && ! str_contains( $page, 'data-live-join' ), 'live page after class: summary and chat, the video is gone' );
		$_GET = array( 'live' => $s->id );
		ok( str_contains( OYS_Live::page(), 'oys-auth' ), 'without the link: log in' );

		// Review mode: the teacher reads it first.
		live_on( array( 'live_summary' => 'review' ) );
		$s2 = make_session( array( 'format' => 'online', 'in_hours' => 0.1 ) );
		live_owner_req( 'POST', '/live/' . $s2->id . '/transcript', array( 'text' => 'A légzés vezeti a mozdulatot.' ) );
		OYS_Schedule::save( array( 'starts_at' => oys_utc_plus( -2 * HOUR_IN_SECONDS ), 'ends_at' => oys_utc_plus( -HOUR_IN_SECONDS ) ), $s2->id );
		OYS_Live::process();
		eq( 'draft', OYS_Live::row( $s2->id )->summary_status, 'review: waits for the teacher' );
		$_GET = array( 'live' => $s2->id );
		ok( ! str_contains( OYS_Live::page(), 'légzés vezeti' ), 'review: participants do not see it yet' );
		$_GET = array();
	} finally {
		remove_filter( 'pre_http_request', $fake, 5 );
		OYS_Settings::update( array( 'languages' => 'en,hu,es', 'default_lang' => 'en' ) );
		live_off();
	}
} );

/* ---------- 1.8.1: sending server (SMTP), welcome email, Hungarian dates, shared mobile IPs ---------- */

test( 'emails: the studio\'s own SMTP server, its sender for WordPress\'s emails, and a reply-to address', function () {
	$before = OYS_Settings::all();
	try {
		OYS_Settings::update( array( 'smtp_host' => 'smtp.example.test', 'smtp_port' => 587, 'smtp_secure' => 'tls', 'smtp_user' => 'login@example.test', 'smtp_pass' => 'key-123', 'email_from' => 'info@studio.test', 'email_from_name' => 'Studio', 'email_reply_to' => 'olivia@example.test' ) );
		require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
		$m = new PHPMailer\PHPMailer\PHPMailer();
		OYS_Mailer::smtp( $m );
		eq( 'smtp', $m->Mailer, 'sends through SMTP' );
		ok( 'smtp.example.test' === $m->Host && 587 === (int) $m->Port && 'tls' === $m->SMTPSecure, 'server, port and STARTTLS' );
		ok( $m->SMTPAuth && 'login@example.test' === $m->Username && 'key-123' === $m->Password, 'with the login and key' );
		eq( 'info@studio.test', apply_filters( 'wp_mail_from', 'wordpress@studio.test' ), 'WordPress\'s own emails (password reset) come from the studio' );
		eq( 'someone@else.test', apply_filters( 'wp_mail_from', 'someone@else.test' ), 'another sender is left alone' );
		eq( 'Studio', apply_filters( 'wp_mail_from_name', 'WordPress' ), 'and with the studio\'s name' );
		$sent = array();
		$grab = function ( $args ) use ( &$sent ) {
			$sent[] = $args;
			return $args;
		};
		add_filter( 'wp_mail', $grab );
		OYS_Emails::send( 'anna@example.test', 'Hello', 'Hello', '<p>Hi</p>' );
		remove_filter( 'wp_mail', $grab );
		$h = implode( "\n", (array) ( $sent[0]['headers'] ?? array() ) );
		ok( str_contains( $h, 'From: Studio <info@studio.test>' ) && str_contains( $h, 'Reply-To: Studio <olivia@example.test>' ), 'customer emails: From the studio, answers to the reply-to address' );
		OYS_Settings::update( array( 'smtp_host' => '' ) );
		$m2 = new PHPMailer\PHPMailer\PHPMailer();
		OYS_Mailer::smtp( $m2 );
		eq( 'mail', $m2->Mailer, 'no server set: sends as before' );
		ok( str_contains( OYS_Mailer::describe(), 'spam' ), 'and the admin says what that means' );
	} finally {
		update_option( OYS_Settings::OPTION, $before );
	}
} );

test( 'emails page: the SMTP key is never printed back into the page', function () {
	if ( ! class_exists( 'OYS_Admin' ) ) {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once OYS_DIR . 'includes/admin/class-admin.php';
	}
	$before = OYS_Settings::all();
	OYS_Settings::update( array( 'smtp_host' => 'smtp-relay.brevo.com', 'smtp_user' => 'olivia-login', 'smtp_pass' => 'xsmtpsib-should-not-show' ) );
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	ob_start();
	OYS_Admin::page_emails();
	$html = ob_get_clean();
	wp_set_current_user( 0 );
	update_option( OYS_Settings::OPTION, $before );
	ok( str_contains( $html, 'name="s[smtp_host]"' ) && str_contains( $html, 'name="s[smtp_pass]"' ) && str_contains( $html, 'name="s[email_reply_to]"' ), 'the SMTP and reply-to fields are on the emails page' );
	ok( ! str_contains( $html, 'xsmtpsib-should-not-show' ), 'the saved key is not in the page' );
	ok( str_contains( $html, 'smtp-relay.brevo.com' ) && str_contains( $html, 'olivia-login' ), 'the server and login are shown' );
	ok( str_contains( $html, 'oys-smtp-test' ), 'with a test button' );
	ok( in_array( 'smtp_pass', OYS_Admin::SECRETS, true ), 'listed as a secret' );
} );

test( 'welcome email: thanks for signing up and lists the next classes to book', function () {
	$u   = make_user( 'Vera' );
	// the soonest class (the email lists the next three: at 21:10 Budapest the seeded schedule and another test's class
	// for tomorrow came before one in 30 hours – 30 December)
	$s   = make_session( array( 'in_hours' => 0.02 ) );
	$log = sent_mails( fn() => OYS_Emails::welcome( $u ) );
	ok( isset( $log[0] ) && str_contains( $log[0]['html'], 'Next classes' ), 'the next classes are in the email' );
	ok( isset( $log[0] ) && str_contains( $log[0]['html'], esc_url( oys_book_url( $s->id ) ) ), 'with a booking link' );
	OYS_Schedule::save( array( 'status' => 'cancelled' ), $s->id );
	ok( ! str_contains( OYS_Emails::upcoming_html( 50 ), esc_url( oys_book_url( $s->id ) ) ), 'a cancelled class is not offered' );
} );

test( 'join reminder: the "set up where the camera sees your mat" tip is there once', function () {
	$u   = make_user( 'Ida' );
	$s   = make_session( array( 'format' => 'online', 'online_url' => 'https://meet.example/x', 'in_hours' => 0.2 ) );
	$id  = OYS_Bookings::book_manual( $u, $s, 'comp', false, true, 'online' ); // forced: online booking closes shortly before
	$log = sent_mails( fn() => OYS_Emails::join_reminder( $id ) );
	eq( 1, substr_count( $log[0]['html'] ?? '', 'camera sees your mat' ), 'not repeated' );
	ok( str_contains( $log[0]['html'] ?? '', 'https://meet.example/x' ), 'the link is in it' );
} );

test( 'hungarian dates: a full stop after the short month, none before a suffix', function () {
	$hu = fn() => 'hu_HU';
	add_filter( 'locale', $hu );
	try {
		eq( 'M. j.', oys_date_format( 'M j' ), 'nov. 7.' );
		eq( 'Y. M. j.', oys_date_format( 'M j, Y' ), '2026. nov. 7.' );
		eq( '2026. november 20-ig érvényes', oys_hu_suffix( '2026. november 20.-ig érvényes' ), 'until: the date drops its full stop' );
		eq( 'dec. 16-án', oys_hu_suffix( 'dec. 16.-án' ), 'on: too' );
		eq( 'Mindenki 3. a sorban', oys_hu_suffix( 'Mindenki 3. a sorban' ), 'other text stays' );
	} finally {
		remove_filter( 'locale', $hu );
	}
	eq( '20.-ig', oys_hu_suffix( '20.-ig' ), 'not Hungarian: unchanged' );
} );

test( 'rate limiting: many people behind one mobile IP are not locked out together', function () {
	$_SERVER['REMOTE_ADDR'] = '100.64.9.' . wp_rand( 1, 250 );
	for ( $i = 0; $i < OYS_Security::MAX_LOGIN_FAILS + 4; $i++ ) {
		OYS_Security::record_failure( 'typo' . $i . '@example.test' );
	}
	ok( ! OYS_Security::login_locked( 'careful@example.test' ), 'ten mistyped logins from one network: the next person can still log in' );
	for ( $i = 0; $i < OYS_Security::MAX_IP_FAILS; $i++ ) {
		OYS_Security::record_failure( 'bot' . $i . '@example.test' );
	}
	ok( OYS_Security::login_locked( 'careful@example.test' ), 'a real attack from one address is still stopped' );
	ok( OYS_Security::MAX_SIGNUPS >= 10, 'up to ten sign-ups per address in 15 minutes' );
} );

test( 'emails page: only the emails of features in use are listed, all of them with ?all=1', function () {
	if ( ! class_exists( 'OYS_Admin' ) ) {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once OYS_DIR . 'includes/admin/class-admin.php';
	}
	$before   = OYS_Settings::all();
	$products = get_option( OYS_Products::OPTION );
	try {
		update_option( OYS_Products::OPTION, array( 'p5' => array( 'name' => '5 classes', 'kind' => 'online_pack', 'credits' => 5, 'price_cents' => 1300000, 'active' => 1, 'giftable' => 1 ) ) );
		OYS_Settings::update( array( 'birthday_on' => 0, 'raffle_period' => 'off', 'max_guests' => 0 ) );
		ok( ! OYS_Email_Templates::in_use( 'membership_started' ) && ! OYS_Email_Templates::in_use( 'birthday' ) && ! OYS_Email_Templates::in_use( 'raffle_winner' ) && ! OYS_Email_Templates::in_use( 'guest_invite' ), 'no memberships, birthdays, draws or guests: their emails are not in use' );
		ok( OYS_Email_Templates::in_use( 'booking_confirmed' ) && OYS_Email_Templates::in_use( 'pass_purchased' ) && OYS_Email_Templates::in_use( 'gift_card' ) && OYS_Email_Templates::in_use( 'join_reminder' ), 'bookings, passes, gifts, the join link: in use' );
		wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
		ob_start();
		OYS_Admin::page_emails();
		$html = ob_get_clean();
		$_GET['all'] = 1;
		ob_start();
		OYS_Admin::page_emails();
		$all = ob_get_clean();
		unset( $_GET['all'] );
		wp_set_current_user( 0 );
		ok( ! str_contains( $html, 'edit=membership_started' ) && str_contains( $html, 'edit=booking_confirmed' ), 'the page lists only those in use' );
		ok( str_contains( $html, 'all=1' ), 'with a link to show all' );
		ok( str_contains( $all, 'edit=membership_started' ), 'show all: every email is there' );
	} finally {
		update_option( OYS_Settings::OPTION, $before );
		update_option( OYS_Products::OPTION, $products );
	}
} );

test( 'admin in Hungarian: the emails page has no English left', function () {
	if ( ! class_exists( 'OYS_Admin' ) ) {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once OYS_DIR . 'includes/admin/class-admin.php';
	}
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	$html = OYS_I18n::with( 'hu', function () {
		ob_start();
		OYS_Admin::page_emails();
		return ob_get_clean();
	} );
	wp_set_current_user( 0 );
	foreach ( array( 'Sent when', 'Edit text', 'Booking confirmation', 'Customer', 'Online: link to join', 'days before unused classes expire' ) as $en ) {
		ok( ! str_contains( $html, '>' . $en ), 'not in English: ' . $en );
	}
	ok( str_contains( $html, 'Mikor megy ki' ) && str_contains( $html, 'Szöveg szerkesztése' ), 'Hungarian column and button' );
} );

/** A small real JPEG in the media library (for the page editor test). */
function self_test_image() {
	$up   = wp_upload_dir();
	$file = $up['path'] . '/oye-test.jpg';
	$im   = imagecreatetruecolor( 40, 30 );
	imagejpeg( $im, $file );
	imagedestroy( $im );
	$id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'oye-test', 'post_status' => 'inherit' ), $file );
	require_once ABSPATH . 'wp-admin/includes/image.php';
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
	return $id;
}

test( 'page editor: saved text and photo show to everyone, links, booking and prices stay as they are', function () {
	if ( ! function_exists( 'oye_pass' ) ) {
		require_once dirname( __DIR__, 2 ) . '/olivia-yoga/inc/page-editor.php';
	}
	delete_option( 'oye_edits' );
	$html = '<section><p class="hero__lead">Élő online jóga <b>minden</b> szerdán.</p><a class="way" href="/x"><h3>Csoportos jóga</h3><p>Szerdánként.</p></a>'
		. '<p><a class="btn" href="/book">Óra foglalása</a></p><div class="oys-schedule"><p>Szerda 18:30</p></div><h1><span class="hero__l1">Online</span> <mark>jóga</mark></h1>'
		. '<div class="frame"><img class="photo" src="/wp-content/themes/x/assets/img/online-yoga-living-room-1200.jpg" srcset="/a-600.jpg 600w" data-oyp="online-yoga-living-room" alt=""></div></section>';
	eq( $html, oye_pass( $html ), 'nothing saved: the page is untouched' );
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	wp_set_current_user( $admin );
	$img = self_test_image();
	$res = oye_apply(
		array(
			oye_text_key( 'Élő online jóga <b>minden</b> szerdán.' ) => array( 'v' => 'Új szöveg <script>x</script><em>itt</em>', 'def' => 'Élő online jóga <b>minden</b> szerdán.' ),
			oye_text_key( 'Csoportos jóga' ) => array( 'v' => 'Csoportos online jóga' ),
			oye_text_key( 'jóga' ) => array( 'v' => 'JÓGA!' ),
			oye_text_key( 'Óra foglalása' ) => array( 'v' => 'nem írható' ),
			oye_text_key( 'Szerda 18:30' ) => array( 'v' => 'nem írható' ),
		),
		array( 'i:online-yoga-living-room' => array( 'id' => $img, 'fx' => 30, 'fy' => 20 ) )
	);
	wp_set_current_user( 0 );
	ok( $res['ok'], 'saved' );
	$out = oye_pass( $html );
	ok( str_contains( $out, '<p class="hero__lead">Új szöveg x<em>itt</em></p>' ), 'the text, only with simple formatting (no script)' );
	ok( str_contains( $out, '<h3>Csoportos online jóga</h3>' ), 'a title inside a card link is text' );
	ok( str_contains( $out, '<mark>JÓGA!</mark>' ), 'a part of the big title' );
	ok( str_contains( $out, '>Óra foglalása</a>' ) && str_contains( $out, '<p>Szerda 18:30</p>' ), 'button labels and the booking plugin are not edited' );
	$copy = (int) get_post_meta( $img, 'oye_web_copy', true );
	ok( $copy && str_contains( $out, wp_get_attachment_image_url( $copy, 'large' ) ) && ! str_contains( $out, 'srcset' ) && str_contains( $out, 'object-position:30% 20%' ), 'the photo: a web copy of the new one, with its crop point' );
	$page = '<html><body><header><p>Fejléc</p></header><main id="main">' . $html . '</main><footer>x</footer></body></html>';
	$full = oye_filter_page( $page );
	ok( str_contains( $full, '<header><p>Fejléc</p></header>' ) && str_contains( $full, 'Csoportos online jóga' ), 'only <main> goes through the editor' );
	delete_option( 'oye_edits' );
	delete_option( 'oye_edits_meta' );
	delete_option( 'oye_edits_prev' );
} );

/** A real JPEG of the given size in the uploads folder (a sub-folder like „2026/11” if given), as an attachment. */
function self_test_photo( $name, $w, $h, $sub = '', $alt = '' ) {
	$up  = wp_upload_dir();
	$dir = '' === $sub ? $up['path'] : $up['basedir'] . '/' . $sub;
	wp_mkdir_p( $dir );
	$file = $dir . '/' . $name;
	$im   = imagecreatetruecolor( $w, $h );
	imagefilledrectangle( $im, 0, 0, (int) ( $w / 2 ), $h, imagecolorallocate( $im, 200, 120, 160 ) );
	imagejpeg( $im, $file, 90 );
	imagedestroy( $im );
	$id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => pathinfo( $name, PATHINFO_FILENAME ), 'post_status' => 'inherit' ), $file );
	require_once ABSPATH . 'wp-admin/includes/image.php';
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
	if ( '' !== $alt ) {
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
	}
	return $id;
}

test( 'photos on the online edition: Hungarian names and texts with the keywords (Olívia, 14 November)', function () {
	$imgs = oy_images();
	$data = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	$used = array( 'olivia-golden-backbend', 'olivia-golden-hour-arms', 'olivia-dancer-home', 'private-tree-pose', 'kovacs-olivia-online-jogaoktato-mosolyog-esti-fenyben', 'online-jogaora-otthon-a-nappaliban-a-teven', 'prenatal-ball-training', 'olivia-terrace-profile', 'olivia-riverside-profile', 'olivia-sunset-smile', 'olivia-sunlit-portrait' );
	array_walk_recursive( $data, function ( $v ) use ( &$used, $imgs ) {
		if ( is_string( $v ) && isset( $imgs[ $v ] ) ) {
			$used[] = $v;
		}
	} );
	$missing = array_values( array_filter( array_unique( $used ), fn( $k ) => empty( $imgs[ $k ]['hu']['file'] ) || empty( $imgs[ $k ]['hu']['alt'] ) ) );
	eq( array(), $missing, 'every photo of the online site has a Hungarian name and text' );
	$bad = array();
	$names = array();
	foreach ( $imgs as $k => $m ) {
		if ( empty( $m['hu'] ) ) {
			continue;
		}
		if ( ! preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $m['hu']['file'] ) || preg_match( '/Olivia Kovacs|\b(the|with|in a)\b/', $m['hu']['alt'] ) ) {
			$bad[] = $k;
		}
		$names[] = $m['hu']['file'];
	}
	eq( array(), $bad, 'names: lower case, no accents, hyphens; texts: Hungarian' );
	eq( count( $names ), count( array_unique( $names ) ), 'every name once' );
	update_option( 'oy_edition', 'hu-online' );
	try {
		$html = oy_photo( 'olivia-dancer-home' );
		ok( str_contains( $html, 'alt="Kovács Olívia táncos pózban otthon, a nappaliban – online jóga otthonról"' ), 'a theme photo: its Hungarian text' );
		$att = self_test_photo( 'journal-test.jpg', 400, 300 );
		update_post_meta( $att, 'oy_key', 'journal-19' );
		ok( str_contains( oy_photo( $att ), 'alt="' . esc_attr( $imgs['journal-19']['hu']['alt'] ) . '"' ), 'a journal photo with no text of its own: the Hungarian one' );
		update_post_meta( $att, '_wp_attachment_image_alt', 'Olívia saját leírása' );
		ok( str_contains( oy_photo( $att ), 'alt="Olívia saját leírása"' ), 'a text someone wrote stays' );
		update_post_meta( $att, '_wp_attachment_image_alt', 'Kovács Olívia - jóga' );
		ok( str_contains( oy_photo( $att ), 'alt="' . esc_attr( $imgs['journal-19']['hu']['alt'] ) . '"' ) || ! preg_match( '/kovács|olívia/iu', $imgs['journal-19']['hu']['alt'] ), 'Áron 26 Nov: a thinner text whose words are all in ours („Kovács Olívia - online jóga otthonról”) gives way to the one that describes the photo' );
		ok( oye_thinner( 'Kovács Olívia - online jóga otthonról', 'Kovács Olívia táncos pózban otthon, a nappaliban – online jóga otthonról' ) && ! oye_thinner( 'Olívia saját leírása', 'Kovács Olívia táncos pózban otthon' ), '… the page editor too: her chosen photo keeps a text of its own, a thinner copy of the place\'s description gives way' );
		update_post_meta( $att, '_wp_attachment_image_alt', 'Olívia saját leírása' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
	ok( str_contains( oy_photo( 'olivia-dancer-home' ), 'alt="Olivia Kovacs in dancer pose in a living room"' ), 'the US site keeps its own text' );
} );

test( 'page editor: a photo Olívia puts on a page gets a web copy – 1920 px at most, Hungarian name and text, the original stays', function () {
	eq( 'img-7309.jpg', oye_file_name( 'IMG_7309.JPG' ), 'upload name: lower case' );
	eq( 'tukorpoz-2-olivia.jpeg', oye_file_name( 'Tükörpóz 2 – Olívia.jpeg' ), 'upload name: no accents, no spaces' );
	eq( 'kovacs-olivia-joga-elet', oye_slug( 'Kovács Olívia – a jóga és az élet' ), 'a name from a text: without the articles' );
	$big  = self_test_photo( 'IMG_7309.jpg', 2600, 1300 );
	$copy = oye_web_copy( $big, 'Kovács Olívia táncos pózban otthon – online jóga' );
	$meta = wp_get_attachment_metadata( $copy );
	ok( $copy && $copy !== $big, 'a new attachment' );
	ok( (bool) preg_match( '/^kovacs-olivia-tancos-pozban-otthon-online-joga(-\d+)?\.jpg$/', basename( (string) get_attached_file( $copy ) ) ), 'named after the text' );
	ok( 1920 === (int) $meta['width'] && 960 === (int) $meta['height'], '1920 px wide' );
	eq( 'Kovács Olívia táncos pózban otthon – online jóga', get_post_meta( $copy, '_wp_attachment_image_alt', true ), 'with the text' );
	ok( ! empty( $meta['sizes']['medium_large'] ) && ! empty( $meta['sizes']['large'] ), 'with the smaller sizes for phones' );
	ok( wp_attachment_is_image( $big ) && file_exists( (string) get_attached_file( $big ) ), 'the original stays in the media library' );
	eq( $copy, oye_web_copy( $big, 'más' ), 'once: the same copy next time' );
	eq( $copy, oye_web_copy( $copy, 'más' ), 'a copy is not copied again' );
	$own = self_test_photo( 'photo.jpg', 800, 600, '', 'online jóga csoportos egyéni' );
	ok( (bool) preg_match( '/^online-joga-csoportos-egyeni(-\d+)?\.jpg$/', basename( (string) get_attached_file( oye_web_copy( $own, 'a hely szövege' ) ) ) ), 'her own text wins over the place\'s' );
	$theme = self_test_photo( 'theme.jpg', 600, 400 );
	update_post_meta( $theme, 'oy_key', 'deck-down-dog' );
	eq( $theme, oye_web_copy( $theme, 'x' ), 'the theme\'s own photos are left as they are' );
	update_option( 'oy_edition', 'hu-online' );
	try {
		$hers = self_test_photo( 'instasize_250511180406.jpg', 1178, 1113, '2026/11' );
		$c    = oye_web_copy( $hers, 'Kovács Olívia jógaoktató oldalsó hátrahajlásban naplementekor – online hatha jóga' );
		ok( (bool) preg_match( '/^kovacs-olivia-tancos-poz-otthon-nappali-elo-online-jogaora(-\d+)?\.jpg$/', basename( (string) get_attached_file( $c ) ) ), 'her photo of 14 November: the name we gave it after looking at it' );
		eq( 'Kovács Olívia táncos pózban otthon, a nappaliban – élő online jógaóra otthonról', get_post_meta( $c, '_wp_attachment_image_alt', true ), '… and the text (it is not the backbend of the place)' );
		// saved in the editor: the page shows the copy, in the size the screen needs
		delete_option( 'oye_edits' );
		$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
		wp_set_current_user( $admin );
		$up = self_test_photo( 'DSC_0042.jpg', 2400, 1600 );
		oye_apply( array(), array( 'i:olivia-golden-backbend' => array( 'id' => $up, 'alt' => '' ) ) );
		wp_set_current_user( 0 );
		$e   = oye_edits();
		$web = (int) $e['i']['i:olivia-golden-backbend']['id'];
		ok( $web !== $up && (int) get_post_meta( $web, 'oye_web', true ) === $up, 'saved: the web copy is on the page' );
		ok( (bool) preg_match( '/^kovacs-olivia-jogaoktato-oldalso-hatrahajlasban-naplementekor-online-hatha-joga(-\d+)?\.jpg$/', basename( (string) get_attached_file( $web ) ) ), 'no text of its own: named after the place\'s Hungarian text' );
		$out = oye_pass( '<div class="frame"><img class="photo" src="/x/olivia-golden-backbend-1200.jpg" sizes="(min-width: 960px) 52vw, 92vw" data-oyp="olivia-golden-backbend" alt="régi"></div>' );
		ok( str_contains( $out, 'srcset="' ) && str_contains( $out, '768w' ) && str_contains( $out, 'sizes="(min-width: 960px) 52vw, 92vw"' ), 'the page: srcset with the smaller sizes' );
		delete_option( 'oye_edits' );
		delete_option( 'oye_edits_meta' );
		delete_option( 'oye_edits_prev' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'online edition, live update: the theme\'s photos get Hungarian names and texts, the photos Olívia put on the pages a web copy', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	update_option( 'oy_edition', 'hu-online' );
	try {
		$imgs = oy_images();
		$att  = self_test_photo( 'olivia-dancer-home.jpg', 1200, 1133, '', $imgs['olivia-dancer-home']['alt'] );
		update_post_meta( $att, 'oy_key', 'olivia-dancer-home' );
		wp_update_post( array( 'ID' => $att, 'post_title' => $imgs['olivia-dancer-home']['alt'] ) );
		$old_url = wp_get_attachment_image_url( $att, 'medium' );
		$post    = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Képes írás', 'post_content' => '<p><img src="' . $old_url . '" alt=""></p>' ) );
		$kept = self_test_photo( 'olivia-childs-pose.jpg', 600, 800, '', 'Olívia saját szövege' );
		update_post_meta( $kept, 'oy_key', 'olivia-childs-pose' );
		$hers = self_test_photo( 'prenatal-training.jpg', 500, 750, '2026/11' );
		update_option( 'oye_edits', array( 't' => array(), 'i' => array( 'i:prenatal-ball-training' => array( 'id' => $hers ) ) ) );
		delete_option( 'oy_images_rev' );
		$log  = oy_migrate_images();
		$file = (string) get_attached_file( $att );
		ok( (bool) preg_match( '/^kovacs-olivia-tancos-poz-nappali-online-joga-otthon(-\d+)?\.jpg$/', basename( $file ) ) && file_exists( $file ), 'the theme photo: its Hungarian name' );
		$meta = wp_get_attachment_metadata( $att );
		$base = pathinfo( $file, PATHINFO_FILENAME );
		ok( ! empty( $meta['sizes'] ) && array() === array_filter( $meta['sizes'], fn( $s ) => ! str_starts_with( $s['file'], $base . '-' ) || ! file_exists( dirname( $file ) . '/' . $s['file'] ) ), 'its sizes too' );
		eq( $imgs['olivia-dancer-home']['hu']['alt'], get_post_meta( $att, '_wp_attachment_image_alt', true ), 'the Hungarian text' );
		eq( $imgs['olivia-dancer-home']['hu']['alt'], get_post_field( 'post_title', $att ), 'the Hungarian title' );
		ok( str_contains( get_post_field( 'post_content', $post ), wp_get_attachment_image_url( $att, 'medium' ) ) && ! str_contains( get_post_field( 'post_content', $post ), $old_url ), 'a post shows it at its new address' );
		eq( 'Olívia saját szövege', get_post_meta( $kept, '_wp_attachment_image_alt', true ), 'a text someone wrote stays' );
		$web = (int) oye_edits()['i']['i:prenatal-ball-training']['id'];
		ok( $web !== $hers && (bool) preg_match( '/^kismamatorna-online-fitneszlabda-kovacs-olivia(-\d+)?\.jpg$/', basename( (string) get_attached_file( $web ) ) ), 'her photo on the page: a web copy with the name we gave it' );
		ok( str_contains( implode( ' · ', $log ), 'web copies of 1 photos' ), 'logged' );
		eq( array(), oy_migrate_images(), 'once' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
		delete_option( 'oye_edits' );
	}
} );

test( 'online edition, Olívia\'s doc of 14 November: timetable cards, the hero button, no big name in the footer, line breaks', function () {
	require_once get_template_directory() . '/inc/typography.php';
	update_option( 'oy_edition', 'hu-online' );
	try {
		$online = (object) array( 'format' => 'online', 'kind' => 'group', 'class_slug' => 'hatha-flow' );
		if ( function_exists( 'oys_is_online' ) && oys_is_online( $online ) ) {
			eq( 'Csoportos flow jóga', apply_filters( 'oys_card_title', 'Csoportos online flow jóga', $online ), 'a card: „online” is on its tag, not in the title' );
		}
		$flow = get_page_by_path( 'hatha-flow', OBJECT, 'oy_class' );
		eq( $flow ? get_the_title( $flow ) : '5 alkalmas bérlet', apply_filters( 'oys_price_card_title', '5 alkalmas bérlet', array( 'kind' => 'online_pack' ) ), 'a group pass card: the class above the price, like the one-to-one cards' );
		eq( 'Egyéni online jóga', apply_filters( 'oys_price_card_title', 'Egyéni online jóga', array( 'kind' => 'private_pack' ) ), 'a one-to-one card keeps its service' );
		$studio = (object) array( 'format' => 'studio', 'kind' => 'group', 'class_slug' => 'x' );
		eq( 'Online jóga a teremben', apply_filters( 'oys_card_title', 'Online jóga a teremben', $studio ), 'a class in a room keeps its title' );
		ob_start();
		get_template_part( 'template-parts/front-online' );
		$home = ob_get_clean();
		ok( str_contains( $home, 'oj-hero-cta' ) && ! str_contains( $home, 'oj-twins' ), 'the hero: one button (Bejelentkezés és árak)' );
		ob_start();
		load_template( get_template_directory() . '/footer.php', false );
		$foot = ob_get_clean();
		ok( str_contains( $foot, 'footer__bottom' ) && ! str_contains( $foot, 'footer__word' ), 'no big name in the footer' );
		$t = oy_typo_html( '<body><p>Élő jóga a nappalidból. Kezdőket is várok, 8 000 Ft, 90 perc – szerdán</p><script>var a = "a b";</script></body>' );
		ok( str_contains( $t, "a\u{00A0}nappalidból" ) && str_contains( $t, "Kezdőket\u{00A0}is" ) && str_contains( $t, "8\u{00A0}000\u{00A0}Ft" ) && str_contains( $t, "90\u{00A0}perc" ) && str_contains( $t, "perc\u{00A0}–" ), 'Hungarian line breaks: short words, numbers with units, no dash at a line start' );
		ok( str_contains( $t, 'var a = "a b";' ), 'scripts are left alone' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
	ob_start();
	load_template( get_template_directory() . '/footer.php', false );
	ok( str_contains( ob_get_clean(), 'footer__word' ), 'the US site keeps its big name' );
} );

test( 'online edition, live update: the About page broken up – only while its text is still the theme\'s, every sentence of hers stays', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	update_option( 'oy_edition', 'hu-online' );
	try {
		$old  = (string) file_get_contents( __DIR__ . '/fixtures/about-online-3.8.0.html' );
		$data = json_decode( (string) file_get_contents( oy_content_file() ), true );
		$new  = $data['pages']['about']['content'];
		preg_match_all( '~<(?:p|li)>(.*?)</(?:p|li)>~s', $old, $m );
		// except what she later asked to take out (Olívia's doc, 14 November: the „_replace” pairs with nothing in their place)
		$out = array();
		foreach ( array_filter( $data['pages']['about']['_replace'] ?? array(), fn( $r ) => '' === $r[1] ) as $r ) {
			preg_match_all( '~<(?:p|li)>(.*?)</(?:p|li)>~s', $r[0], $mm );
			$out = array_merge( $out, $mm[1] );
		}
		$missing = array_filter( $m[1], fn( $x ) => ! str_contains( $new, $x ) && ! in_array( $x, $out, true ) );
		eq( array(), array_values( $missing ), 'every paragraph of the old page is in the new one, word for word, but those she asked out (her page-editor changes keep applying)' );
		foreach ( array( 'oj-chapter', 'oj-trainings', 'oj-note', 'oj-statement', 'oj-path', 'oj-areas', 'oj-places', 'oj-ways', 'oj-secret' ) as $c ) {
			ok( str_contains( $new, $c ), 'the new page has: ' . $c );
		}
		$page = get_page_by_path( oy_page_slug( 'about' ) );
		$id   = $page ? $page->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Rólam', 'post_name' => oy_page_slug( 'about' ) ) );
		kses_remove_filters();
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $old ) ) );
		kses_init_filters();
		delete_option( 'oy_about_rev' );
		ok( in_array( 'about: the new layout', oy_migrate_about(), true ), 'the theme\'s text: the new layout' );
		$saved = get_post_field( 'post_content', $id );
		ok( str_contains( $saved, 'oj-path' ) && str_contains( $saved, 'Amiben ma segítek' ) && ! str_contains( $saved, '{{class:' ), 'saved, with her other areas and real links' );
		eq( array(), oy_migrate_about(), 'once' );
		wp_update_post( array( 'ID' => $id, 'post_content' => $old . '<p>Olívia saját bekezdése.</p>' ) );
		delete_option( 'oy_about_rev' );
		eq( array( 'about: kept as it is (changed on the site)' ), oy_migrate_about(), 'changed on the site: left as it is' );
		ok( str_contains( get_post_field( 'post_content', $id ), 'Olívia saját bekezdése.' ), '… her paragraph is there' );
		$fig = do_shortcode( '[oy_figure photo="olivia-dancer-home" class="oj-float"]' );
		ok( str_contains( $fig, '<figure class="oj-figure oj-float">' ) && str_contains( $fig, 'data-oyp="olivia-dancer-home"' ), 'a photo in the text, one the page editor can swap' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'online edition, live update: her raw journal photos fill the frame, the prenatal kit „may be needed”', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	update_option( 'oy_edition', 'hu-online' );
	try {
		$imgs = oy_images();
		ok( 1800 === (int) $imgs['journal-01']['h'] && file_exists( get_template_directory() . '/assets/img/' . oy_image_file( 'journal-01' ) . '-1200.jpg' ), 'the theme ships the raw photo' );
		$att = self_test_photo( 'hatha-jogaora-nyujto-gyakorlatok-forditott-harcos.jpg', 900, 849, '', $imgs['journal-06']['hu']['alt_prev'] );
		update_post_meta( $att, 'oy_key', 'journal-06' );
		$post = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'A nyújtás hatása' ) );
		set_post_thumbnail( $post, $att );
		update_post_meta( $post, 'oy_art', '1' );
		$kit  = wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Online kismamatorna', 'post_name' => 'kismamatorna', 'post_content' => "<h2>Mire lesz szükséged?</h2>\n<ul>\n<li>Gumiszalag</li>\n</ul>\n<p>Ha valamelyik eszköz még nincs meg, írj, és megmutatom, mivel helyettesítheted otthon.</p>" ) );
		delete_option( 'oy_doc1114_rev' );
		$log  = oy_migrate_doc_1114();
		$meta = wp_get_attachment_metadata( $att );
		ok( 1200 === (int) $meta['width'] && 800 === (int) $meta['height'], 'the journal photo: her raw one (1200 × 800)' );
		eq( 'hatha-jogaora-nyujto-gyakorlatok-forditott-harcos.jpg', basename( (string) get_attached_file( $att ) ), '… under its Hungarian name' );
		eq( $imgs['journal-06']['hu']['alt'], get_post_meta( $att, '_wp_attachment_image_alt', true ), '… with the text of the new photo' );
		eq( '', get_post_meta( $post, 'oy_art', true ), 'the post fills the frame' );
		$c = get_post_field( 'post_content', $kit );
		ok( str_contains( $c, 'Mire lehet szükséged?' ) && str_contains( $c, 'Nem feltétlenül kell mindegyik' ) && str_contains( $c, '<li>Gumiszalag</li>' ), 'prenatal: „may be needed”, the list stays' );
		ok( (bool) preg_match( '/journal: [1-9]\d* raw photos, [1-9]\d* posts fill the frame/', implode( ' · ', $log ) ), 'logged' );
		eq( array(), oy_migrate_doc_1114(), 'once' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'online edition, live update: 2015 on her timeline, the web copy of her Fitmummy photo gets our name and text', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	update_option( 'oy_edition', 'hu-online' );
	try {
		$data  = json_decode( (string) file_get_contents( oy_content_file() ), true );
		$pair  = $data['pages']['about']['_insert'][0];
		$page  = get_page_by_path( oy_page_slug( 'about' ) );
		$id    = $page ? $page->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Rólam', 'post_name' => oy_page_slug( 'about' ) ) );
		wp_update_post( array( 'ID' => $id, 'post_content' => "<ol>\n" . $pair[0] . "\n<li><b>Ma</b> élő online órák.</li>\n</ol>" ) );
		$src  = self_test_photo( '877949486_122357927816006820_7146063380598239498_n.jpg', 900, 1200, '2026/11' );
		$copy = self_test_photo( '877949486-122357927816006820-7146063380598239498-n.jpg', 900, 1200, '2026/11' );
		update_post_meta( $copy, 'oye_web', $src );
		delete_option( 'oy_1114c_rev' );
		$log = oy_migrate_1114c();
		$c   = get_post_field( 'post_content', $id );
		ok( str_contains( $c, $pair[0] . "\n" . $pair[1] ), 'the 2015 line after the „19 évesen” one' );
		ok( (bool) preg_match( '/^fitmummy-pre-es-postnatalis-trenerkepzes-kovacs-olivia(-\d+)?\.jpg$/', basename( (string) get_attached_file( $copy ) ) ), 'the web copy: our name' );
		ok( str_starts_with( (string) get_post_meta( $copy, '_wp_attachment_image_alt', true ), 'Fitmummy pre- és postnatális trénerképzés' ), '… and our text' );
		ok( in_array( 'about: 2015 on the timeline', $log, true ), 'logged' );
		eq( array(), oy_migrate_1114c(), 'once' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'online edition, live update: 2018 on her timeline, the kit list for every class, „charge your device” (Olívia, 14 November)', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	update_option( 'oy_edition', 'hu-online' );
	try {
		$data   = json_decode( (string) file_get_contents( oy_content_file() ), true );
		$pairs  = $data['pages']['about']['_insert'];
		$li2015 = $pairs[0][1];
		$li2018 = $pairs[1][1];
		ok( (bool) preg_match( '/2015-től.*\n<li><b>Otthon, online<\/b>[^\n]*\n' . preg_quote( $li2018, '/' ) . '/', $data['pages']['about']['content'] ), 'a fresh site: 2015, home practice, 2018' );
		$about = get_page_by_path( oy_page_slug( 'about' ) );
		$aid   = $about ? $about->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Rólam', 'post_name' => oy_page_slug( 'about' ) ) );
		$home   = '<li><b>Otthon, online</b> a négy fal között kezdtem jógázni, és nem telt el nap gyakorlás nélkül.</li>';
		$li2023 = '<li><b>2023</b> hatha jógaoktató lettem (Yoga Alliance International), utána tibeti hangtál- és hangmasszázs-terapeuta.</li>';
		$gone   = array_column( array_filter( $data['pages']['about']['_replace'], fn( $r ) => '' === $r[1] ), 0 );
		wp_update_post( array( 'ID' => $aid, 'post_content' => "<ol>\n" . $pairs[0][0] . "\n" . $li2015 . "\n" . $home . "\n" . $li2023 . "\n<li><b>Ma</b> élő online órák.</li>\n</ol>\n" . implode( '', array_slice( $gone, 1 ) ) . '<p>Saját bekezdésem.</p>' ) );
		$kit    = $data['pages']['schedule-pricing']['_replace'];
		$prices = get_page_by_path( oy_page_slug( 'schedule-pricing' ) );
		$pid    = $prices ? $prices->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Bejelentkezés és árak', 'post_name' => oy_page_slug( 'schedule-pricing' ) ) );
		$minr   = array_values( array_filter( $kit, fn( $r ) => str_contains( $r[0], 'legalább 3 fővel' ) ) )[0];
		wp_update_post( array( 'ID' => $pid, 'post_content' => "<ul>\n" . $kit[0][0] . "\n<li>Saját mondatom</li>\n" . $kit[1][0] . "\n</ul>\n<p>Kérlek, foglalj előre. " . $minr[0] . ' Kezdőket is várok.</p>' ) );
		$f    = array_values( array_filter( $data['faqs'], fn( $x ) => 'Mit kell előkészítenem az online jóga órára?' === ( $x['_prev']['q'] ?? '' ) ) )[0];
		$faq  = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => $f['_prev']['q'], 'post_content' => wpautop( esc_html( $f['_prev']['a'] ) ) ) );
		$mine = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => $f['_prev']['q'], 'post_content' => '<p>Ezt én írtam át.</p>' ) );
		$works = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => 'Tényleg működik a jóga online?', 'post_content' => '<p>Az ő válasza.</p>' ) );
		$gone  = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => $data['faqs_removed'][0]['q'], 'post_content' => '<p>Gumiszalag.</p>' ) );
		$other = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => 'Várandós vagyok. Gyakorolhatok veled?', 'post_content' => '<p>Igen.</p>' ) );
		$gf    = array_values( array_filter( $data['faqs'], fn( $x ) => 'Ajándékozhatok jógát?' === ( $x['_prev']['q'] ?? '' ) ) )[0];
		$gift  = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => $gf['_prev']['q'], 'post_content' => wpautop( esc_html( $gf['_prev']['a'] ) ) ) );
		$cf    = array_values( array_filter( $data['faqs'], fn( $x ) => 'Mi a lemondási szabály?' === $x['q'] ) )[0];
		$canc  = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => $cf['q'], 'post_content' => wpautop( esc_html( $cf['_prev']['a'] ) ) ) );
		$soon  = $data['classes']['egyeni-online-joga']['_replace'][0];
		$class = get_page_by_path( 'egyeni-online-joga', OBJECT, 'oy_class' );
		$cid   = $class ? $class->ID : wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Egyéni online jóga', 'post_name' => 'egyeni-online-joga' ) );
		wp_update_post( array( 'ID' => $cid, 'post_content' => '<p>Kérj időpontot. ' . $soon[0] . ', amit egy kattintással elfogadsz.</p>' ) );
		$img   = oy_images()['journal-01'];
		$att   = self_test_photo( 'hatha-jogaora-nyujto-gyakorlatok-forditott-harcos-x.jpg', 600, 900 );
		update_post_meta( $att, 'oy_key', 'journal-01' );
		update_post_meta( $att, 'oy_pos', $img['pos_prev'] );
		delete_option( 'oy_1114d_rev' );
		$log = oy_migrate_1114d();
		ok( str_contains( get_post_field( 'post_content', $cid ), 'Hamarosan visszaírok' ), 'one-to-one class: „soon”, not „within a day”' );
		eq( $img['pos'], get_post_meta( $att, 'oy_pos', true ), 'the journal photo: the focus lower, she is in the frame' );
		$c   = get_post_field( 'post_content', $aid );
		ok( 1 === substr_count( $c, '2018-tól' ), 'About: 2018 (massage) once' );
		ok( ! str_contains( $c, '19 évesen' ), 'About: „19 évesen” out of the timeline („ezt szedjük ki rólamnál”)' );
		ok( str_contains( $c, $li2015 . "\n" . $home . "\n" . $li2018 ), 'About: „Otthon, online” between 2015 and 2018, word for word (her edit of it stays)' );
		ok( str_contains( $c, $li2023 . "\n<li><b>2023–2026</b>" ), 'About: 2023–2026 (her events) after 2023' );
		ok( ! str_contains( $c, '2023 óta vagyok' ) && ! str_contains( $c, 'Évek személyi edzőként' ) && str_contains( $c, 'Saját bekezdésem.' ), 'About: the two parts she asked out are gone, the rest stays' );
		ok( ! str_contains( $c, 'oj-creds' ) && ! str_contains( $c, 'Tibeti hangtál és hangmasszázs operátor' ), 'About: the three training cards out too („Ezt a részt szedjük ki a rólamból”)' );
		$p = get_post_field( 'post_content', $pid );
		ok( str_contains( $p, $kit[0][1] ) && str_contains( $p, $kit[1][1] ) && str_contains( $p, 'Saját mondatom' ), 'prices page: the kit for every class and „charge it”, her own line stays' );
		ok( str_contains( $p, $minr[1] ) && str_contains( $minr[1], 'automatikusan lemondja' ), 'prices page: under three people the class is called off automatically 3 hours before' );
		ok( str_contains( get_post_field( 'post_content', $faq ), 'töltsd fel' ), 'the FAQ answer: charge your device' );
		eq( 'Mit kell előkészítenem az órára?', get_post_field( 'post_title', $faq ), 'the FAQ question: „Mit kell előkészítenem az órára?”' );
		$a = get_post_field( 'post_content', $faq );
		ok( str_contains( $a, 'Kismamatorna:' ) && str_contains( $a, 'magasabb ülőpárna' ) && str_contains( $a, 'egy könyv is pótolja' ) && str_contains( $a, 'kérdezz bátran' ), '… for each service, with her final list (yoga block or a book, a higher cushion, ask me)' );
		eq( 'trash', get_post_status( $gone ), 'the prenatal kit question: in the bin („Ez a kérdés pedig törlődhet”)' );
		eq( 'publish', get_post_status( $other ), '… the other questions stay' );
		ok( str_contains( get_post_field( 'post_content', $canc ), '3 órával a kezdés előtt kevesebben vagytok, a rendszer automatikusan lemondja' ), 'the cancellation FAQ: called off automatically 3 hours before, with an email' );
		ok( in_array( 'FAQ removed: ' . $data['faqs_removed'][0]['q'], $log, true ), '… logged' );
		eq( '<p>Ezt én írtam át.</p>', get_post_field( 'post_content', $mine ), 'an answer she rewrote stays hers' );
		eq( 'Mit kell előkészítenem az órára?', get_post_field( 'post_title', $mine ), '… under the question she asked for' );
		eq( 'Ajándékozhatok jógát, kismamatornát, stretchinget és mobilizációt vagy relaxációt és légzést?', get_post_field( 'post_title', $gift ), 'the gift question: every service' );
		ok( str_contains( get_post_field( 'post_content', $gift ), 'relaxációt és légzést is megveheted ajándékutalványként' ), '… and so the answer' );
		eq( 'Tényleg működik a csoportos jóga online?', get_post_field( 'post_title', $works ), 'the FAQ question: „csoportos”' );
		eq( '<p>Az ő válasza.</p>', get_post_field( 'post_content', $works ), '… its answer as it was' );
		ok( in_array( 'page: about', $log, true ) && in_array( 'page: schedule-pricing', $log, true ), 'logged' );
		eq( array(), oy_migrate_1114d(), 'once' );
		update_option( 'oy_edition', 'fort-myers' );
		delete_option( 'oy_1114d_rev' );
		eq( array(), oy_migrate_1114d(), 'only on the online edition' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'online edition, Olívia\'s doc of 14 November: „az óra visszanézhető még 1 hétig” – highlighted in more places', function () {
	update_option( 'oy_edition', 'hu-online' );
	$keep = array( 'live_record' => OYS_Settings::get( 'live_record' ), 'live_replay_days' => OYS_Settings::get( 'live_replay_days' ) );
	try {
		OYS_Settings::update( array( 'live_record' => 'group', 'live_replay_days' => 7 ) );
		eq( 7, oy_replay_days(), 'a week, from the booking settings (one place)' );
		$note = oy_replay_note();
		ok( str_contains( $note, 'class="oj-replay"' ) && str_contains( $note, esc_html__( 'You can watch it again for a week.', 'olivia-yoga' ) ), 'the highlighted note' );
		ok( str_contains( do_shortcode( '[oy_schedule]' ), 'oj-replay' ), '… under the timetables (prices page)' );
		ob_start();
		load_template( get_template_directory() . '/template-parts/front-online.php', false );
		$home = (string) ob_get_clean();
		ok( 1 === substr_count( $home, 'way__len--replay' ) && str_contains( $home, esc_html( oy_replay_label() ) ), 'home: a chip on the group class box' );
		ok( str_contains( $home, 'class="oj-replay"' ), 'home: … and the note under the timetable' );
		ok( str_contains( (string) file_get_contents( get_template_directory() . '/single-oy_class.php' ), "oy_replay_note( 'oj-replay--aside' )" ), 'the group class page: beside its button' );
		$group  = make_session( array( 'format' => 'online' ) );
		$priv   = make_session( array( 'format' => 'online', 'kind' => 'private' ) );
		$link   = make_session( array( 'format' => 'online', 'online_url' => 'https://example.com/room' ) );
		$studio = make_session();
		$card   = new ReflectionMethod( 'OYS_Frontend', 'session_card' );
		$card->setAccessible( true );
		ok( str_contains( $card->invoke( null, $group ), 'oys-replay-note' ), 'booking page: an online group class can be watched again' );
		ok( ! str_contains( $card->invoke( null, $priv ), 'oys-replay-note' ), '… not a one-to-one (not recorded)' );
		eq( '', OYS_Live::replay_text( $link ), '… not a class on a link typed in by hand' );
		eq( '', OYS_Live::replay_text( $studio ), '… not one in the studio' );
		$join = new ReflectionMethod( 'OYS_Emails', 'join_html' );
		$join->setAccessible( true );
		$b    = OYS_Bookings::get( OYS_Bookings::book_manual( make_user( 'Replay' ), $group, 'comp', false, false, 'online' ) );
		ok( $b && str_contains( $join->invoke( null, $b, $group ), esc_html( OYS_Live::replay_text( $group ) ) ), 'the confirmation and reminder emails: with the join link' );
		OYS_Settings::update( array( 'live_record' => 'none' ) );
		eq( '', oy_replay_note(), 'not recorded: no note' );
		eq( '', OYS_Live::replay_text( $group ), '… and nothing when booking' );
	} finally {
		OYS_Settings::update( $keep );
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'Olívia\'s doc of 14 November: the brush wave dissolves at its ends; every home page picture comes to colour under the cursor', function () {
	$d = oy_brush_d( 400, 100, 22, 30 );
	preg_match( '/^M([\d.]+) ([\d.]+) L([\d.]+) ([\d.]+)/', $d, $m );
	ok( (bool) preg_match( '/ L400\.0 50\.0 L400\.0 50\.0 /', $d ) || abs( (float) $m[2] - 50 ) < .01, 'the stroke tapers to nothing at its ends (no cut edge)' );
	$on = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $on, '.oj-brush.oj-blob, .oj-brush.oj-band { overflow: visible; -webkit-mask: linear-gradient(90deg, transparent' ), '… and fades out' );
	ok( str_contains( $on, '.home main .photo:hover, .home main .frame:hover img' ), 'home: every picture in colour under the cursor, linked or not' );
} );

test( 'Olívia\'s doc of 14 November: „legyen extrább, legyél nagyon kreatív” – the one-to-one block and the stretching / relaxation cards; only the group class can be watched again', function () {
	update_option( 'oy_edition', 'hu-online' );
	try {
		foreach ( array( 'stretching' => '60 perc', 'relaxacio-legzes' => '30 perc' ) as $slug => $len ) {
			$cl = get_page_by_path( $slug, OBJECT, 'oy_class' );
			$id = $cl ? $cl->ID : wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => $slug, 'post_name' => $slug ) );
			update_post_meta( $id, 'oy_duration', $len );
		}
		ob_start();
		load_template( get_template_directory() . '/template-parts/front-online.php', false );
		$home = (string) ob_get_clean();
		ok( 4 === substr_count( $home, 'class="oj-fit__item oj-fit__item--' ) && str_contains( $home, 'oj-fit__item--sun' ) && ! str_contains( $home, 'class="oj-bubble' ), 'one-to-one: four of the reasons as soft boxes in her four colours, not the long bubble list („túl hosszú ez a felsorolás”)' );
		ok( str_contains( $home, esc_url( oy_class_url( 'egyeni-online-joga' ) ) . '">' . esc_html__( 'More about one-to-one yoga', 'olivia-yoga' ) ), '… and a link to the one-to-one page, where the whole list is (the extra „Kinek ajánlom még?” link went with „túl katyvaszos”)' );
		// Olívia, 14 November: „Ez még itt túl katyvaszos, legyen letisztultabb” – one quiet line, the buttons, a small gift link
		ok( (bool) preg_match( '~<p class="oj-private__facts">[^<]+ · [^<]+ · [^<]+</p>~u', $home ), '… the length, the pair price and „from your living room” in one quiet line' );
		ok( ! str_contains( $home, 'class="oj-voucher"' ) && ! str_contains( $home, 'oj-fit__more' ), '… no voucher box and no extra link („túl katyvaszos”)' );
		ok( ! str_contains( $home, 'oj-private .oj-checklist' ) && ! str_contains( $home, 'and as a gift: surprise' ), '… no plain tick list' );
		ok( ! str_contains( $home, 'oj-more__card' ) && ! str_contains( $home, 'id="more-title"' ), 'stretching and relaxation are no longer on the home page („szedjük ki inkább a főoldalról”) – they have their own pages' );
		ok( str_contains( $home, esc_html__( 'I guide you in real time. Afterwards the class chat stays open, and a group class can be watched again for a week: only I am on the recording, nobody else.', 'olivia-yoga' ) ), 'step 4: only a group class, only she is on the recording' );
		$css = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
		ok( str_contains( $css, '.oj-voucher { position: relative;' ) && str_contains( $css, '.oj-more__stamp { position: absolute;' ), 'the styles are there' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'Olívia, 1 January 2027: her evening photo kept for later – the one-to-one block and the contact card keep their photos („A magán jógánál ne változtass”, „A kapcsolatnál tetszik a mostani kép”)', function () {
	update_option( 'oy_edition', 'hu-online' );
	try {
		ob_start();
		load_template( get_template_directory() . '/template-parts/front-online.php', false );
		$home = (string) ob_get_clean();
		$priv = preg_match( '~<section class="section oj-private".*?</section>~s', $home, $pm ) ? $pm[0] : '';
		ok( ( str_contains( $priv, 'private-tree-pose-1200.jpg' ) || str_contains( $priv, 'magan-jogaora-fa-poz-kovacs-olivia' ) ) && ! str_contains( $home, 'mosolyog-esti-fenyben' ), 'the one-to-one block keeps the tree pose' );
		$card = oy_page_aside( 'contact' );
		ok( str_contains( $card, 'portre-napfeny' ) || str_contains( $card, 'olivia-sunlit-portrait' ), 'the contact card keeps the sunlit portrait' );
		ok( ! str_contains( $card, 'mosolyog-esti-fenyben' ), '… not the evening photo' );
		$im = oy_images()['kovacs-olivia-online-jogaoktato-mosolyog-esti-fenyben'] ?? array();
		$f1 = get_template_directory() . '/assets/img/kovacs-olivia-online-jogaoktato-mosolyog-esti-fenyben-1200.jpg';
		$s1 = is_file( $f1 ) ? getimagesize( $f1 ) : array( 0, 0 );
		ok( 1200 === $s1[0] && 900 === $s1[1] && 'Kovács Olívia online jógaoktató mosolyog a meleg esti fényben, széttárt karokkal' === ( $im['hu']['alt'] ?? '' ), 'the evening photo waits in the theme for an article or anything later, with its Hungarian name and text' );
		$used = '';
		foreach ( array_merge( glob( get_template_directory() . '/*.php' ), glob( get_template_directory() . '/template-parts/*.php' ), glob( get_template_directory() . '/inc/*.php' ) ) as $f ) {
			$used .= (string) file_get_contents( $f );
		}
		ok( ! str_contains( $used, "'kovacs-olivia-online-jogaoktato-mosolyog-esti-fenyben'" ), '… not used anywhere yet' );
		ok( ! is_file( get_template_directory() . '/assets/img/kovacs-olivia-jogaoktato-mosolyog-esti-fenyben-egyeni-online-joga-1200.jpg' ), '… the first crop made for the one-to-one block is gone' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'Olívia, 2 January 2027: eight new sunset photos kept in the theme for later („Küldök pár friss fotót, ezeket is mentsd el és használhatod később”)', function () {
	$imgs = oy_images();
	$used = '';
	foreach ( array_merge( glob( get_template_directory() . '/*.php' ), glob( get_template_directory() . '/template-parts/*.php' ), glob( get_template_directory() . '/inc/*.php' ) ) as $f ) {
		$used .= (string) file_get_contents( $f );
	}
	foreach ( array( 'kovacs-olivia-joga-naplemente-tengerpart-allo-egyensuly', 'kovacs-olivia-joga-naplemente-kezeben-a-nap', 'kovacs-olivia-joga-naplemente-kezeben-a-nap-siraly', 'kovacs-olivia-joga-naplemente-kezeben-a-nap-tengerparton', 'kovacs-olivia-tancos-aszana-naplemente-tengerpart-nap-folott', 'kovacs-olivia-tancos-aszana-naplemente-tengerpart-csillogo-viz', 'kovacs-olivia-egylabas-kerek-aszana-naplemente-tengerpart' ) as $k ) {
		$m  = $imgs[ $k ] ?? array();
		$f1 = get_template_directory() . '/assets/img/' . $k . '-1200.jpg';
		$f2 = get_template_directory() . '/assets/img/' . $k . '-600.jpg';
		$s1 = is_file( $f1 ) ? getimagesize( $f1 ) : array( 0, 0 );
		$s2 = is_file( $f2 ) ? getimagesize( $f2 ) : array( 0, 0 );
		$ex = function_exists( 'exif_read_data' ) && is_file( $f1 ) ? (array) @exif_read_data( $f1 ) : array();
		ok( 1080 === $s1[0] && 1920 === $s1[1] && 600 === $s2[0] && $s1[0] === (int) ( $m['w'] ?? 0 ) && $s1[1] === (int) ( $m['h'] ?? 0 ) && empty( $ex['GPSLatitude'] ) && empty( $ex['Make'] ), $k . ': the whole still, nothing enlarged, no phone data' );
		ok( $k === ( $m['hu']['file'] ?? '' ) && str_starts_with( (string) ( $m['hu']['alt'] ?? '' ), 'Kovács Olívia' ) && false === mb_stripos( (string) $m['hu']['alt'], 'póz' ), '… its Hungarian name and text (ászana, never póz)' );
		ok( ! str_contains( $used, "'" . $k . "'" ), '… waiting for later, not used yet' );
	}
} );

test( 'Olívia, 2 January 2027: the gift card page gets her dancer ászana at sunset („lecserélheted az egyik most küldött naplementés fotóra”) – once, not over a photo she chose', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	update_option( 'oy_edition', 'hu-online' );
	$gifts = (int) get_option( 'oys_page_gifts' );
	if ( ! get_post( $gifts ) ) {
		$gifts = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Ajándékutalvány', 'post_name' => 'ajandekutalvany' ) );
		update_option( 'oys_page_gifts', $gifts );
	}
	try {
		$portrait = oy_import_image( 'olivia-sunlit-portrait' );
		set_post_thumbnail( $gifts, $portrait );
		delete_option( 'oy_gift_photo_0102_rev' );
		$log  = oy_migrate_gift_photo_0102();
		$now  = (int) get_post_thumbnail_id( $gifts );
		ok( 'kovacs-olivia-tancos-aszana-naplemente-tengerpart' === get_post_meta( $now, 'oy_key', true ) && str_contains( implode( ' ', $log ), 'gift card page' ), 'the sunlit portrait → her dancer ászana at sunset' );
		eq( 'Kovács Olívia táncos ászanában (natarádzsászana) naplementekor a tengerparton, sziluett', get_post_meta( $now, '_wp_attachment_image_alt', true ), '… with its Hungarian text' );
		eq( '50% 12%', get_post_meta( $now, 'oy_pos', true ), '… its focus: the sun below the wave, her whole arch in the frame' );
		eq( array(), oy_migrate_gift_photo_0102(), 'once' );
		// a photo she chose herself stays
		$hers = self_test_photo( 'olivia-own-gift.jpg', 800, 600 );
		set_post_thumbnail( $gifts, $hers );
		delete_option( 'oy_gift_photo_0102_rev' );
		oy_migrate_gift_photo_0102();
		eq( $hers, (int) get_post_thumbnail_id( $gifts ), 'her own photo is not replaced' );
		$demo = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
		eq( 'kovacs-olivia-tancos-aszana-naplemente-szeles', $demo['studio_pages']['gifts']['photo'], 'a new site gets it at once (since the same day the wide one)' );
		ok( str_contains( (string) file_get_contents( dirname( __DIR__, 2 ) . '/hpv/hpv.php' ), 'oy_migrate_gift_photo_0102()' ), 'it runs with the update' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'Olívia, 2 January 2027: the gift card page – the same sunset dancer warmer and wide, her whole figure („Tegyél már rá egy kis színt és teljesen le vagyok vágva”)', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	update_option( 'oy_edition', 'hu-online' );
	$gifts = (int) get_option( 'oys_page_gifts' );
	if ( ! get_post( $gifts ) ) {
		$gifts = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Ajándékutalvány', 'post_name' => 'ajandekutalvany' ) );
		update_option( 'oys_page_gifts', $gifts );
	}
	try {
		set_post_thumbnail( $gifts, oy_import_image( 'kovacs-olivia-tancos-aszana-naplemente-tengerpart' ) );
		delete_option( 'oy_gift_photo_0102b_rev' );
		$log = oy_migrate_gift_photo_0102b();
		$now = (int) get_post_thumbnail_id( $gifts );
		ok( 'kovacs-olivia-tancos-aszana-naplemente-szeles' === get_post_meta( $now, 'oy_key', true ) && str_contains( implode( ' ', $log ), 'whole figure' ), 'the tall crop → the wide, warmer one' );
		$f = get_template_directory() . '/assets/img/kovacs-olivia-tancos-aszana-naplemente-szeles-1200.jpg';
		$s = getimagesize( $f );
		ok( 1800 === $s[0] && 1350 === $s[1], '… 4:3, so the 4:3 header on a phone shows all of it (and a wider screen still her whole figure)' );
		$im = imagecreatefromjpeg( $f );
		$px = imagecolorsforindex( $im, imagecolorat( $im, 1700, 300 ) );
		ok( $px['red'] > $px['blue'] + 60, '… warm at its far edge too (the sky continued, not a grey band)' );
		eq( array(), oy_migrate_gift_photo_0102b(), 'once' );
		$hers = self_test_photo( 'olivia-own-gift-2.jpg', 800, 600 );
		set_post_thumbnail( $gifts, $hers );
		delete_option( 'oy_gift_photo_0102b_rev' );
		oy_migrate_gift_photo_0102b();
		eq( $hers, (int) get_post_thumbnail_id( $gifts ), 'her own photo is not replaced' );
		ok( str_contains( (string) file_get_contents( dirname( __DIR__, 2 ) . '/hpv/hpv.php' ), 'oy_migrate_gift_photo_0102b()' ), 'it runs with the update' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'Olívia, 2 January 2027: the gift card categories fold („Az ajándékutalványnál a különböző kategóriák lenyithatóak legyenek”); the newsletter at most twice a month', function () {
	$js = (string) file_get_contents( get_template_directory() . '/assets/site.js' );
	$at = strpos( $js, '(function foldGifts() {' );
	$fn = false === $at ? '' : substr( $js, (int) $at, 3200 );
	ok( '' !== $fn && str_contains( $fn, "querySelectorAll('.oys-gift-groups')" ) && str_contains( $fn, "b.className = 'oys-gift-group__toggle';" ) && str_contains( $fn, "list.classList.add('oys-gift-groups--fold');" ), 'site.js: each category\'s title becomes a button' );
	ok( str_contains( $fn, "if (x[0].querySelector('input:checked')) start = i;" ) && str_contains( $fn, "all.forEach(function (x) { x[0].classList.remove('is-open');" ), '… the chosen gift\'s category is open, opening another closes it' );
	ok( str_contains( $fn, "if (!document.getElementById('oy-online-css')) return;" ), '… on the online site only' );
	$css = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $css, '.oys-gift-groups--fold .oys-gift-group:not(.is-open) > .oys-gifts { display: none; }' ) && str_contains( $css, '.oys-gift-groups--fold .oys-gift-group.is-open .oj-fold__icon { transform: rotate(45deg); background: var(--pink); }' ), 'a closed category shows only its title row; the round plus turns into ×' );
	$min = (string) file_get_contents( get_template_directory() . '/assets/online.min.css' );
	ok( str_contains( $min, '.oys-gift-groups--fold' ), '… in the minified file too' );
	ob_start();
	echo OYS_Frontend::sc_gift_cards(); // phpcs:ignore
	$html = (string) ob_get_clean();
	ok( substr_count( $html, '<section class="oys-gift-group' ) >= 1 && str_contains( $html, '<h3 class="oys-gift-group__title">' ) && str_contains( $html, '<div class="oys-gifts' ), 'the page still has the categories, their titles and their gifts for it (the test site has one; the online site five)' );
	$po = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/languages/olivia-studio-hu_HU.po' );
	ok( str_contains( $po, 'msgstr "Kérem a hírlevelet az új órákról és eseményekről (legfeljebb havonta 2x)."' ) && ! str_contains( $po, 'havonta néhányszor' ), 'the newsletter box: „legfeljebb havonta 2x” („A hírlevélhez pedig azt írd, legfeljebb havonta 2x”)' );
} );

test( 'Olívia, 2 January 2027: „A felső sáv eddig is ott volt? Az nem kell” – on a phone no band with the logo at the top; the way home stays in the menu', function () {
	$css  = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	$at   = strpos( $css, '„A felső sáv eddig is ott volt? Az nem kell”' );
	$tail = false === $at ? '' : substr( $css, (int) $at );
	ok( str_contains( $tail, '@media (max-width: 759px) {' ) && str_contains( $tail, '.site-header { display: none; }' ) && str_contains( $tail, ':root { --header-h: 0px; }' ), 'phones (below 760 px): no header band, nothing counts on its height' );
	ok( str_contains( $tail, 'body { padding-top: env(safe-area-inset-top, 0px); }' ) && str_contains( $tail, '.drawer { padding-top: calc(18px + env(safe-area-inset-top, 0px)); }' ), '… the page and the menu keep clear of the notch in the home-screen app' );
	ok( strrpos( $css, '.site-header { display: none; }' ) > strrpos( $css, '.site-header .oj-brand .oj-logo { height: 58px; }' ), '… after the old phone header rules, so it wins' );
	$min = (string) file_get_contents( get_template_directory() . '/assets/online.min.css' );
	ok( str_contains( $min, '.site-header{display:none}' ), '… in the minified file the browser loads too' );
	update_option( 'oy_edition', 'hu-online' );
	try {
		ok( str_contains( oy_menu( true ), 'menu-item--home' ), 'the phone menu (Menü) starts with „Főoldal”' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
	$site = (string) file_get_contents( get_template_directory() . '/assets/site.css' );
	ok( ! str_contains( $site, 'Az nem kell' ), 'only the online site (its own stylesheet): the other editions keep their header' );
} );

test( 'Olívia, 1 January 2027: „Sose használd a póz szót, ászana legyen” – the texts of the site and the studio guide', function () {
	$po = (string) file_get_contents( get_template_directory() . '/languages/hu_HU.po' );
	foreach ( array(
		'Nem videót követsz: együtt gyakorlunk, élőben. Ha bekapcsolod a kamerádat, látlak, és segítek az ászanákban.',
		'Nem kötelező. Ha bekapcsolod, élőben láthatjuk egymást, és tudok segíteni az ászanákban. A felvételen csak én látszom.',
		'Nem kötelező. Ha látlak, tudok segíteni az ászanákban.',
		'Ha bekapcsolod a kamerádat, élőben láthatjuk egymást, és tudok segíteni az ászanákban.',
	) as $hu ) {
		ok( str_contains( $po, 'msgstr "' . $hu . '"' ), '„' . $hu . '”' );
	}
	ok( str_contains( $po, 'Az ászanák kaput nyitnak a meditáció felé' ), '„Az ászanák kaput nyitnak a meditáció felé”' );
	// what is left is only in photo descriptions for the other edition (not shown on the Hungarian site)
	$left = array_filter( explode( "\n", $po ), fn( $l ) => str_starts_with( $l, 'msgstr' ) && false !== mb_stripos( $l, 'póz' ) );
	$alts = array_filter( $left, fn( $l ) => (bool) preg_match( '/^msgstr "(Olivia Kovacs|Privát jógaóra|Csapat|Gyakorlók) [^"]*pózban[^"]*"$/u', $l ) );
	eq( count( $left ), count( $alts ), 'no other Hungarian text of the theme says póz' );
	$guide = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/views/studio-guide-hu.php' );
	ok( ! str_contains( $guide, 'póz' ) && str_contains( $guide, 'például egy ászana helyes beállítását' ), 'the studio guide: „egy ászana helyes beállítását”' );
	$st = (string) file_get_contents( dirname( __DIR__, 3 ) . '/marketing/STILUS.md' );
	ok( str_contains( $st, 'Soha nem „póz”, „pózok”, „pózban”: mindig ászana' ) && str_contains( $st, '„csoportos flow”' ), 'the rule is in the post style guide too' );
} );

test( 'Olívia, 1 January 2027: the guest\'s photo (with her consent) in the live group block of the home page, in addition to her own photos', function () {
	update_option( 'oy_edition', 'hu-online' );
	try {
		ob_start();
		load_template( get_template_directory() . '/template-parts/front-online.php', false );
		$home = (string) ob_get_clean();
		$how  = preg_match( '~<section class="section section--pale" id="how".*?</section>~s', $home, $m ) ? $m[0] : '';
		ok( str_contains( $how, '<figure class="oj-guest-shot"><div class="frame">' ) && str_contains( $how, 'online-jogaora-otthon-a-nappaliban-a-teven-1200.jpg' ) && str_contains( $how, 'alt="Egy vendég otthon, a nappaliban gyakorol, a tévén Kovács Olívia élő online jógaórája"' ), 'the live group block: the guest at home, the class on her TV, with its Hungarian name and text' );
		$po = (string) file_get_contents( get_template_directory() . '/languages/hu_HU.po' );
		ok( ! str_contains( $how, '<figcaption' ) && ! str_contains( $po, 'Egy vendégem otthon' ), '… without a caption (2 January 2027: „Ezt az egy vendégem szöveget szedd ki”)' );
		ok( strpos( $how, 'oj-guest-shot' ) > strpos( $how, 'class="lead"' ) && strpos( $how, 'oj-guest-shot' ) < strpos( $how, 'class="places"' ), '… right after „not a video, we practise together, live”, before the list (on a phone not next to the other photo)' );
		ok( str_contains( $how, 'olivia-dancer-home' ) || str_contains( $how, 'kovacs-olivia' ), '… her own photo beside it stays: nothing of hers replaced' );
		$f1 = get_template_directory() . '/assets/img/online-jogaora-otthon-a-nappaliban-a-teven-1200.jpg';
		$s1 = is_file( $f1 ) ? getimagesize( $f1 ) : array( 0, 0 );
		$ex = function_exists( 'exif_read_data' ) && is_file( $f1 ) ? (array) @exif_read_data( $f1 ) : array();
		ok( 1200 === $s1[0] && 960 === $s1[1] && empty( $ex['GPSLatitude'] ) && empty( $ex['Make'] ), '… 5:4, and no data from her phone in the file (no place, no camera)' );
		$css = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
		ok( str_contains( $css, '.oj-guest-shot .frame { aspect-ratio: 5 / 4;' ), '… the frame fits the photo' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'Olívia\'s doc of 14 November, evening: class types as tags in the kit answer, the gift cards soft and in groups with the chosen one shown, a long title beside its photo, „Rólam” in the footer, every article on one page', function () {
	update_option( 'oy_edition', 'hu-online' );
	try {
		$html = oy_faq_tags( "<p>Jóga: jógaszőnyeg.</p>\n<p>Kismamatorna: labda.</p>\n<p>Ha: Nap ☼</p>" );
		ok( str_contains( $html, '<span class="oj-faq-tag oj-faq-tag--lilac">Jóga</span>jógaszőnyeg.' ) && str_contains( $html, 'oj-faq-tag--sage">Kismama jóga és torna</span>' ), 'the kit answer: each class type as a tag in its colour (with today\'s name, 28 December)' );
		ok( str_contains( $html, '<p>Ha: Nap' ), '… other answers untouched' );
		ok( str_contains( oy_page_head( 'Ajándékutalvány', '', array(), 'gifts' ), 'page-head--word' ) && ! str_contains( oy_page_head( 'Rólam', '', array(), 'about' ), 'page-head--word' ), 'one long word in a title: smaller, beside the photo' );
		eq( 'About me', oy_brand( 'about' ), 'footer: „Rólam”' );
		$data = json_decode( (string) file_get_contents( oy_content_file() ), true );
		eq( 'kovacs-olivia-tancos-aszana-naplemente-szeles', $data['studio_pages']['gifts']['photo'], 'the gift card page: her photo, not the singing bowls (since 2 January 2027 her sunset dancer, wide)' );
		$fn = (string) file_get_contents( get_template_directory() . '/functions.php' );
		ok( str_contains( $fn, "\$q->set( 'nopaging', true );" ), 'Jógáról: every article on one page' );
		ok( str_contains( (string) file_get_contents( get_template_directory() . '/home.php' ), "oy_journal_lists( \$wp_query->posts, \$limbs )" ), '… the eight limbs at the end (since 29 December in a fold under the newest articles)' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
	$keep_s = get_option( 'oys_services' );
	update_option( 'oys_services', array( 'prenatal' => array( 'label' => 'Online kismamatorna', 'class' => 'kismamatorna' ) ) );
	$groups = OYS_Frontend::gift_groups( array(
		array( 'id' => 'a', 'name' => 'Jegy', 'kind' => 'online_pack', 'price_cents' => 300000 ),
		array( 'id' => 'b', 'name' => 'Kismama', 'kind' => 'private_single', 'service' => 'prenatal', 'price_cents' => 800000 ),
		array( 'id' => 'c', 'name' => 'Valami', 'kind' => 'membership', 'price_cents' => 100 ),
		array( 'id' => 'd', 'name' => 'Bérlet', 'kind' => 'online_pack', 'price_cents' => 1300000 ),
	) );
	false === $keep_s ? delete_option( 'oys_services' ) : update_option( 'oys_services', $keep_s );
	eq( array( 'group', 'prenatal', 'other' ), array_keys( $groups ), 'gift cards: in groups by what they are for, the rest last' );
	eq( 'Online kismamatorna', $groups['prenatal']['label'], '… each one-to-one service under its own name' );
	eq( 2, count( $groups['group']['items'] ), '… the group yoga ones together' );
	$css = (string) file_get_contents( OYS_DIR . 'assets/oys.css' );
	ok( ! str_contains( $css, 'box-shadow: 6px 6px 0 var(--oys-ink)' ) && str_contains( $css, '.oys-gift-chosen {' ), '… softer, and the chosen one is shown above the form' );
	ok( str_contains( (string) file_get_contents( OYS_DIR . 'assets/oys.js' ), '[data-oys-gift-chosen]' ), '… updated when another is chosen' );
	ok( str_contains( (string) file_get_contents( OYS_DIR . 'includes/class-frontend.php' ), '<span class="oys-gift-chosen__ico">' ) && str_contains( $css, '.oys-gift-chosen { display: grid; grid-template-columns: auto 1fr auto;' ) && str_contains( $css, '.oys-gift-chosen__price { padding: .45rem .95rem; border-radius: 999px;' ) && 'A választott ajándék' === OYS_I18n::with( 'hu', fn() => __( 'Your gift', 'olivia-studio' ) ), '… the chosen gift apart: the icon, a small label over its name, the price as a pill (Áron, 7 December: „elszeparáltabban, szebben”)' );
	ok( str_contains( $css, '.oys-form[data-oys-gift-form] .oys-card { display: grid; gap: 1.15rem; }' ) && str_contains( $css, '.oys-form[data-oys-gift-form] .oys-card > .btn { justify-self: start; margin-top: .35rem; }' ), '… room between the parts of the gift form, the button not on the message (Áron, 7 December: „a gomb ne lógjon bele”)' );
} );

test( 'Olívia\'s doc of 14 November, late evening: forints (not dollars) when the price changes on the booking form, no „buy a single ticket” option, the contact card without „Online, live”', function () {
	$keep = OYS_Settings::get( 'currency' );
	OYS_Settings::update( array( 'currency' => 'huf' ) );
	$m = new ReflectionMethod( 'OYS_Frontend', 'party_script' );
	$m->setAccessible( true );
	$js = $m->invoke( null );
	OYS_Settings::update( array( 'currency' => $keep ) );
	ok( str_contains( $js, '"\\u00a0Ft";}' ) && ! str_contains( $js, 'el.textContent="$"' ), 'booking form: the total in forints when guests are added' );
	$src = (string) file_get_contents( OYS_DIR . 'includes/class-frontend.php' );
	ok( str_contains( $src, "if ( \$price > 0 && (int) \$p['credits'] <= 1 && 'intro' !== \$p['kind'] ) {" ), 'no „Buy a 1-class ticket and use it” next to paying by card (the same thing)' );
	update_option( 'oy_edition', 'hu-online' );
	try {
		ok( ! str_contains( oy_page_aside( 'contact' ), esc_html__( 'Online, live', 'olivia-yoga' ) ), 'contact card: no „Online, élőben”' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
	ok( str_contains( (string) file_get_contents( get_template_directory() . '/assets/site.css' ), '@media (min-width: 1000px) and (max-height: 740px)' ), 'the side card on a short screen: a slimmer photo, so all of it stays in view' );
} );

test( 'Áron, 16 November: the private offer email says a discount code can be used when paying', function () {
	$sent = array();
	$cap  = function ( $null, $atts ) use ( &$sent ) {
		$sent[] = $atts['message'];
		return true;
	};
	add_filter( 'pre_wp_mail', $cap, 10, 2 );
	try {
		global $wpdb;
		$uid = make_user( 'Ajánlat' );
		$wpdb->insert( OYS_Install::table( 'private_requests' ), array( 'user_id' => $uid, 'topic' => 'yoga', 'duration_min' => 60, 'people' => 1, 'location_type' => 'online', 'preferred' => 'Bármikor', 'status' => 'new', 'created_at' => oys_now() ) );
		$rid = (int) $wpdb->insert_id;
		$sid = OYS_Privates::offer( $rid, wp_date( 'Y-m-d H:i', time() + 3 * DAY_IN_SECONDS ), 60, 800000, 'Online' );
		$mail = implode( "\n", $sent );
		ok( ! is_wp_error( $sid ) && str_contains( $mail, 'If you have a discount code, you can use it when you pay' ), 'the offer email: „if you have a discount code, use it when you pay” (Áron: „rakd bele, hogyha kedvezménykódod van, akkor a fizetésnél érvényesíthető”)' );
	} finally {
		remove_filter( 'pre_wp_mail', $cap, 10 );
	}
} );

test( 'Áron, 16 November: a private request always says what it is for – the service and what was asked – in both emails, the admin and the account', function () {
	$sent = array();
	$cap  = function ( $null, $atts ) use ( &$sent ) {
		$sent[] = array( is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : $atts['to'], $atts['subject'], $atts['message'] );
		return true;
	};
	add_filter( 'pre_wp_mail', $cap, 10, 2 );
	try {
		global $wpdb;
		$uid     = make_user( 'Kérő' );
		$offered = OYS_Services::offered();
		$topic   = $offered ? (string) array_key_first( $offered ) : 'yoga';
		$wpdb->insert( OYS_Install::table( 'private_requests' ), array( 'user_id' => $uid, 'topic' => $topic, 'duration_min' => 60, 'people' => 2, 'location_type' => 'online', 'preferred' => 'Kedd este 19 után', 'notes' => 'Fáj a derekam', 'status' => 'new', 'created_at' => oys_now() ) );
		$req   = OYS_Privates::get( (int) $wpdb->insert_id );
		$label = OYS_Privates::topic_label( $topic, 2 );
		$rows  = OYS_Privates::summary( $req );
		OYS_Emails::private_request_received( $req );
		$user  = get_userdata( $uid );
		$cust  = array_values( array_filter( $sent, fn( $m ) => $user->user_email === $m[0] ) );
		$staff = array_values( array_filter( $sent, fn( $m ) => $user->user_email !== $m[0] ) );
		ok( 6 === count( $rows ) && in_array( $label, $rows, true ) && in_array( 'Kedd este 19 után', $rows, true ), 'the request in one list: service, length, how many, where, the times that suit, the note' );
		ok( $cust && str_contains( $cust[0][2], esc_html( $label ) ) && str_contains( $cust[0][2], 'Kedd este 19 után' ) && str_contains( $cust[0][2], 'Fáj a derekam' ), '… the customer\'s email repeats what they asked for' );
		ok( ! OYS_Email_Templates::enabled( 'studio_private' ) || ( $staff && str_contains( $staff[0][1], $label ) && str_contains( $staff[0][2], esc_html( $label ) ) && str_contains( $staff[0][2], 'Kedd este 19 után' ) && str_contains( $staff[0][2], $user->user_email ) ), '… and the studio\'s email has the service in its subject and every detail in it, not only the admin' );
		$adm = (string) file_get_contents( OYS_DIR . 'includes/admin/class-admin.php' );
		$fe  = (string) file_get_contents( OYS_DIR . 'includes/class-frontend.php' );
		ok( str_contains( $adm, "'</td><td><b>' . esc_html( OYS_Privates::topic_label( \$r->topic ?? '', (int) \$r->people ) ) . '</b><br>'" ) && str_contains( $fe, "esc_html__( 'Preferred times', 'olivia-studio' ) . ': ' . esc_html( \$r->preferred )" ), '… the admin list leads with the service; the account shows the times asked for until an offer comes' );
	} finally {
		remove_filter( 'pre_wp_mail', $cap, 10 );
	}
} );

test( 'Olívia\'s doc of 14 November, night: a gift for two goes to two email addresses; Jógáról lists every article; page-head text clear of the photo wave', function () {
	$sent = array();
	$cap  = function ( $null, $atts ) use ( &$sent ) {
		$sent[] = array( is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : $atts['to'], $atts['message'] );
		return true;
	};
	add_filter( 'pre_wp_mail', $cap, 10, 2 );
	$keep = get_option( OYS_Products::OPTION );
	$all  = OYS_Products::all();
	$all['pair-gift-test'] = array( 'id' => 'pair-gift-test', 'name' => 'Páros teszt', 'kind' => 'private_single', 'service' => '', 'people' => 2, 'credits' => 1, 'validity_days' => 30, 'price_cents' => 1200000, 'active' => 1, 'giftable' => 1 );
	update_option( OYS_Products::OPTION, $all );
	try {
		$buyer = make_user( 'Giver' );
		$oid   = OYS_Orders::create( array( 'user_id' => $buyer, 'type' => 'gift', 'product_id' => 'pair-gift-test', 'description' => 'x', 'amount_cents' => 1200000, 'meta' => array( 'recipient_name' => 'Kata', 'recipient_email' => 'kata@example.com', 'message' => '', 'recipient_name2' => 'Péter', 'recipient_email2' => 'peter@example.com' ) ) );
		OYS_Gifts::issue_for_order( OYS_Orders::get( $oid ) );
		$to = array_column( $sent, 0 );
		ok( in_array( 'kata@example.com', $to, true ) && in_array( 'peter@example.com', $to, true ), 'a gift for two: both get it by email' );
		$kata = array_values( array_filter( $sent, fn( $m ) => 'kata@example.com' === $m[0] ) )[0][1];
		$code = preg_match( '/OY-[A-Z0-9]{4}-[A-Z0-9]{4}/', $kata, $mm ) ? $mm[0] : '';
		$pet  = array_values( array_filter( $sent, fn( $m ) => 'peter@example.com' === $m[0] ) )[0][1];
		ok( '' !== $code && str_contains( $pet, $code ), '… with the same code (one of them redeems it, they book together)' );
		ok( str_contains( $kata, 'Péter' ) && str_contains( $pet, 'Kata' ), '… each email names the other one' );
		$src = (string) file_get_contents( OYS_DIR . 'includes/class-frontend.php' );
		ok( str_contains( $src, 'name="recipient_email2"' ) && str_contains( $src, 'data-people="' ), 'the gift form: a second address for a pair gift' );
	} finally {
		remove_filter( 'pre_wp_mail', $cap, 10 );
		update_option( OYS_Products::OPTION, $keep );
	}
	$cards = (string) file_get_contents( get_template_directory() . '/template-parts/cards.php' );
	ok( ! str_contains( $cards, '$posts = $args' ), 'the cards template no longer overwrites the main list (Jógáról showed only the eight limbs)' );
	ok( str_contains( (string) file_get_contents( get_template_directory() . '/assets/online.css' ), 'calc(53vw - var(--oj-bleed, 20px) - 96px)' ), 'page heads: the text never runs into the photo wave' );
} );

test( 'Olívia\'s doc of 14 November, night: the service boxes get soft, feminine line art on a peach patch with a pink curve', function () {
	foreach ( array( 'group', 'home', 'prenatal', 'mobility', 'lotus' ) as $n ) {
		$a = oy_way_art( $n );
		ok( str_contains( $a, 'class="wa-1"' ) && str_contains( $a, 'wa-breathe' ) && ! str_contains( $a, '<path' ), 'service box art: soft pastel circles, no drawing („gyerekes ez a rajzos piktogram”): ' . $n );
	}
	update_option( 'oy_edition', 'hu-online' );
	try {
		ob_start();
		load_template( get_template_directory() . '/template-parts/front-online.php', false );
		$home = (string) ob_get_clean();
		eq( 5, substr_count( $home, 'class="way__icon way__art"' ) + substr_count( $home, '<span class="way__pic">' ), 'home: all five boxes use it, or – since „ezeket a boxokat csináld meg olyasmi stílusban mint ezek” – the class photo with the wavy edge' );
		ok( str_contains( $home, '>' . esc_html__( 'Get to know me', 'olivia-yoga' ) . '<' ) && ! str_contains( $home, esc_html__( 'Meet Olivia', 'olivia-yoga' ) ), 'home: „Ismerj meg”, not „Ismerd meg Olíviát”' );
		ok( str_contains( (string) file_get_contents( get_template_directory() . '/assets/online.css' ), '.oj-modules:not(.oj-modules--why) li::before { position: absolute;' ), 'prenatal modules: a pastel circle peeking into each box\'s corner, not a dot' );
		$css = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
		ok( str_contains( $css, '.oj-modules:not(.oj-modules--why) li:nth-child(4n + 2) { --dot: var(--pink); }' ) && str_contains( $css, '.oj-modules:not(.oj-modules--why) li::after { display: none; }' ), '… in the site\'s own four colours, one circle each' );
		ok( str_contains( $css, '.oj-more__list li::before { -webkit-mask: none; mask: none;' ), 'the stretching / relaxation reasons: a pastel dot, not the wave' );
		ob_start();
		load_template( get_template_directory() . '/header.php', false );
		$head = (string) ob_get_clean();
		ok( (bool) preg_match( '~<a class="btn btn--orchid btn--sm header-cta" href="[^"]*">.*?' . preg_quote( esc_html__( 'My account', 'olivia-yoga' ), '~' ) . '</a>~s', $head ), 'the header button: „Fiókom”' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'Olívia\'s doc of 14 November, night: „Online órák” – the two blocks out, the classes as photo cards, „Melyik órát válasszam?” as colourful boxes, a new first sentence, waves instead of dashes', function () {
	update_option( 'oy_edition', 'hu-online' );
	$data = json_decode( (string) file_get_contents( oy_content_file() ), true );
	update_option( 'oy_edition', 'fort-myers' );
	$pg   = $data['pages']['classes'];
	ok( ! str_contains( $pg['content'], 'Alapvetően minden hatha jóga óra' ) && ! str_contains( $pg['content'], 'Miért jó az online jógaóra?' ), 'the intro and „Miért jó az online jógaóra?” out („ez a 2 blokk jöjjön ki”)' );
	ok( 5 === substr_count( $pg['content'], 'class="oj-guide__box' ) && str_contains( $pg['content'], '{{class:relaxacio-legzes}}' ), '„Melyik órát válasszam?”: five boxes, the links kept' );
	ok( str_contains( $pg['content'], 'Egyéni órán csak rád figyelek' ) && ! str_contains( $pg['content'], 'Egyéni órán csak neked tanítok' ), 'a new first sentence for „Egyéni online órák”' );
	ok( ! str_contains( $data['classes']['hatha-flow']['content'], 'napüdvözlet' ), 'the group class: no sun salutations in its description („nem napüdvözletezünk”)' );
	ok( str_contains( oy_page_head( 'X', '', array(), 'x', '', '<img src="a.jpg" sizes="(min-width: 960px) 36vw, 90vw">' ), 'sizes="(min-width: 960px) 66vw, 100vw"' ), 'page-head photos: the large version is asked for, so they are not blurred („miért esik így szét a minősége?”)' );
	update_option( 'oy_edition', 'hu-online' );
	try {
		$page = get_page_by_path( oy_page_slug( 'yoga-classes' ) );
		$id   = $page ? $page->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Online jógaórák', 'post_name' => oy_page_slug( 'yoga-classes' ) ) );
		$old  = array_values( array_filter( $pg['_replace'], fn( $r ) => str_contains( $r[0], 'Melyik órát válasszam?' ) ) )[0];
		$first = array_values( array_filter( $pg['_replace'], fn( $r ) => str_contains( $r[1], 'csak rád figyelek' ) ) )[0];
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => oy_resolve_tokens( $old[0] ) . '<p>' . $first[0] . ' Saját mondatom.</p>' ) ) );
		delete_option( 'oy_1114d_rev' );
		oy_migrate_1114d();
		$c = get_post_field( 'post_content', $id );
		ok( str_contains( $c, 'class="oj-guide__box oj-guide__box--lilac" href="' . oy_class_url( 'hatha-flow' ) ) && str_contains( $c, 'csak rád figyelek' ) && str_contains( $c, 'Saját mondatom.' ), 'live update: the boxes in (links as on the site), the sentence changed, her own words stay' );
		ok( str_contains( oy_classes_list(), 'class="oj-class-cards"' ) && ! str_contains( oy_classes_list(), 'class-row__thumb' ), 'the classes as cards, the photo inside the card' );
		ok( str_contains( do_shortcode( '[oy_art name="lotus"]' ), 'way__art' ), '[oy_art]: the soft line drawing' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
	$css = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $css, '.entry ul:not([class]) li:not([class])::before { -webkit-mask: none; mask: none; left: .15rem; top: .62em; width: 9px;' ), 'lists: a soft pastel dot, not a dash („a gondolatjelek bénák”) and not a wave' );
} );

test( 'Olívia\'s doc of 14 November, late night: the group class – a short relaxation, one part of the body in focus, no start dates, the kit; „elfogadhatsz”; the five classes and the five questions laid out', function () {
	update_option( 'oy_edition', 'hu-online' );
	$data = json_decode( (string) file_get_contents( oy_content_file() ), true );
	update_option( 'oy_edition', 'fort-myers' );
	$hf = $data['classes']['hatha-flow'];
	ok( ! str_contains( $hf['content'], 'hosszú relaxáció' ) && ! str_contains( $hf['excerpt'], 'hosszú relaxáció' ) && str_contains( $hf['content'], 'csend és relaxáció' ), 'the group class: the relaxation is not long („A relaxáció nem hosszú”)' );
	ok( ! str_contains( $data['pages']['classes']['content'], 'hosszú relaxáció' ) && ! str_contains( $data['pages']['about']['content'], 'hosszú relaxáció' ), '… nor on the classes page and the About page' );
	ok( str_contains( $hf['content'], 'a vállra, a csípőre vagy a gerincre' ), '… every class focuses on one part of the body („pl. váll, csípő, gerinc”)' );
	ok( ! str_contains( $hf['content'], 'december 16' ), '… the start dates out („ez a rész nem kell”)' );
	ok( false !== mb_stripos( $hf['content'], 'jógaheveder' ) && false !== mb_stripos( $hf['content'], 'jógatégl' ) && false !== mb_stripos( $hf['content'], 'pléd' ), '… the kit on the page („ide belefogalmazhatjuk az eszközöket”)' );
	foreach ( array( 'hatha-flow', 'egyeni-online-joga', 'stretching', 'relaxacio-legzes' ) as $k ) {
		$kc = $data['classes'][ $k ]['content'];
		ok( 1 === substr_count( $kc, '<h2>Mire lesz szükséged?</h2>' ) && str_contains( $kc, 'töltsd fel' ) && ! str_contains( $kc, 'Kell hozzá egy jógaszőnyeg' ), $k . ': what to have ready, in its own part („Minden szolgáltatás aloldalon külön bekezdésbe írd, hogy milyen eszköz szükséges”)' );
	}
	ok( str_contains( $data['classes']['kismamatorna']['content'], '<h2>Mire lehet szükséged?</h2>' ), '… the prenatal page has had its own already' );
	ok( str_contains( $data['classes']['relaxacio-legzes']['content'], 'illóolaj' ) && str_contains( $data['classes']['stretching']['content'], 'edzőszőnyeg' ), '… each with its own kit (from the FAQ answer)' );
	$wp  = (string) file_get_contents( get_template_directory() . '/assets/wp.css' );
	$sc  = (string) file_get_contents( get_template_directory() . '/assets/site.css' );
	ok( str_contains( $wp, '@media (min-width: 783px) { body.admin-bar { --wp-bar: 32px; } }' ) && str_contains( $sc, '.aside-sticky { position: sticky; top: calc(var(--header-h) + var(--wp-bar, 0px) + 24px);' ), 'logged in: the side box sticks under the admin bar too, its top is not cut off („kicsit levágódik itt is a box teteje”)' );
	$all = (string) wp_json_encode( array( $data['pages'], $data['classes'] ), JSON_UNESCAPED_UNICODE );
	ok( ! str_contains( preg_replace( '/"_replace":\[.*?\]\]/s', '', $all ), 'elfogadsz, és kifizeted' ) && str_contains( $data['pages']['classes']['content'], 'egy kattintással elfogadhatod, aztán kifizetheted, vagy lefoglalhatod a bérletedből' ), '„elfogadhatsz, ki tudod fizetni vagy a bérletedből foglalhatsz” – in natural Hungarian' );
	$texts = implode( ' ', array_map( fn( $c ) => $c['content'] . ( $c['excerpt'] ?? '' ), $data['classes'] ) ) . $data['pages']['classes']['content'];
	foreach ( array( 'fókuszál, például', 'a te idődben', 'És egy telefon', 'dolgozol, az orvosod', 'friss anyukaként' ) as $calque ) {
		ok( ! str_contains( $texts, $calque ), 'natural Hungarian, no „' . $calque . '” (Áron: „Nem magyaros amit csinálsz”)' );
	}
	$eg   = $data['classes']['egyeni-online-joga']['content'];
	$list = substr( $eg, (int) strpos( $eg, '<div class="oj-groups">' ) );
	$list = substr( $list, 0, (int) strpos( $list, '<h2>' ) );
	ok( str_contains( $eg, '<h2 id="kinek-szol">' ) && substr_count( $list, '<li>' ) >= 11 && str_contains( $list, 'hospitálnál' ), 'the one-to-one page: the whole list of whom it is for („majd csak az aloldalon kell ezt mind megjeleníteni”)' );
	ok( 4 === substr_count( $list, '<div class="oj-group oj-group--' ) && 4 === substr_count( $list, '<h3>' ) && ! str_contains( $eg, 'oj-cols' ), '… in four soft boxes by theme, not one long list („legyen szebben összeszedve”)' );
	$css0 = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $css0, '.entry .oj-groups { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr));' ), '… two by two' );
	$olds = array_column( $data['classes']['egyeni-online-joga']['_replace'], 0 );
	ok( (bool) array_filter( $olds, fn( $o ) => str_contains( $o, '<div class="oj-cols">' ) ), '… the live page changes from the two-column list too' );
	$css = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $css, '.oj-class-cards--lead > :first-child { grid-column: 1 / -1; flex-direction: row; }' ) && str_contains( $css, '@media (min-width: 1080px) { .oj-class-cards--lead { grid-template-columns: repeat(4, minmax(0, 1fr)); } }' ), 'the five classes: the group class wide on top, the four one-to-one ones in one row („az 5. egy új sorban van”)' );
	ok( str_contains( $css, 'grid-template-areas: "art q go" "art name go" "art text go";' ) && str_contains( $css, '.entry .oj-guide { grid-template-columns: 1fr; gap: .8rem; }' ), '„Melyik órát válasszam?”: one row per question, read from left to right („nem felhasználóbarát az elrendezés”)' );
	update_option( 'oy_edition', 'hu-online' );
	$five = 5 === count( oy_classes() );
	ok( $five === str_contains( oy_class_cards(), 'oj-class-cards--lead' ), 'the wide first card only when there are five classes' );
	$post    = get_page_by_path( 'hatha-flow', OBJECT, 'oy_class' );
	$made    = ! $post;
	$id      = $post ? $post->ID : wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Csoportos online flow jóga', 'post_name' => 'hatha-flow' ) );
	$keep    = $post ? array( $post->post_content, $post->post_excerpt ) : null;
	$olds    = array_values( array_map( fn( $r ) => $r[0], array_filter( $hf['_replace'], fn( $r ) => (bool) preg_match( '/megérkezzen a figyelme\.<\/p>$|hosszú relaxáció|december 16|Segíthet egy jógaheveder/u', $r[0] ) ) ) );
	try {
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => implode( "\n", $olds ) . "\n<p>Saját mondatom.</p>\n[oy_booking_link]", 'post_excerpt' => $hf['_excerpt_prev'] ) ) );
		delete_option( 'oy_1114d_rev' );
		oy_migrate_1114d();
		$c = get_post_field( 'post_content', $id );
		ok( str_contains( $c, 'rövid relaxáció' ) && str_contains( $c, 'a csípőre vagy a gerincre' ) && ! str_contains( $c, 'december 16' ) && str_contains( $c, 'Saját mondatom.' ), 'live update: the group class\'s text changed, her own words stay' );
		ok( 1 === substr_count( $c, '<h2>Mire lesz szükséged?</h2>' ) && false !== mb_stripos( $c, 'jógatégl' ) && strpos( $c, 'Mire lesz szükséged?' ) < strpos( $c, '[oy_booking_link]' ), 'live update: the kit in its own part, before the booking button' );
		delete_option( 'oy_1114d_rev' );
		oy_migrate_1114d();
		ok( 1 === substr_count( get_post_field( 'post_content', $id ), '<h2>Mire lesz szükséged?</h2>' ), '… only once, however often the update runs' );
		ok( get_post_field( 'post_excerpt', $id ) === $hf['excerpt'], 'live update: the card\'s short text too, while it is still the old one' );
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_excerpt' => 'Az én szövegem.' ) ) );
		delete_option( 'oy_1114d_rev' );
		oy_migrate_1114d();
		ok( 'Az én szövegem.' === get_post_field( 'post_excerpt', $id ), '… a short text she wrote herself stays' );
	} finally {
		if ( $made ) {
			wp_delete_post( $id, true );
		} else {
			wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $keep[0], 'post_excerpt' => $keep[1] ) ) );
		}
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'Olívia\'s doc of 14 November, past midnight: the prenatal modules three in a row; the one-to-one page\'s questions as cards, her own words kept', function () {
	$css = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $css, '.oj-modules--why { grid-template-columns: repeat(auto-fill, minmax(max(12.5rem, calc((100% - 1.5rem) / 3)), 1fr)); }' ), 'the nine prenatal modules: at most three in a row, never a lone ninth („Legyen 3 vagy 4 egy sorban”)' );
	ok( str_contains( $css, '.oj-modules--pairs { grid-template-columns: repeat(auto-fill, minmax(max(14rem, calc((100% - .75rem) / 2)), 1fr)); }' ), 'the one-to-one page\'s four questions two by two' );
	$h  = 'Miben segíthet az egyéni online jóga?';
	$in = "<p>Bevezető</p>\n<h2>$h</h2>\n<h3>Fáj a hátad?</h3>\n<p>A saját szövegem.</p>\n<h3>Fáj a derekad?</h3>\n<p>Második, <strong>vastagon</strong>.</p>\n<h2 id=\"kinek-szol\">Kinek szól</h2>\n<p>x</p>";
	$out = oy_h3_cards( $in, $h );
	ok( str_contains( $out, '<ul class="oj-modules oj-modules--why oj-modules--pairs">' ) && str_contains( $out, '<li><strong>Fáj a hátad?</strong><span>A saját szövegem.</span></li>' ) && str_contains( $out, '<span>Második, <strong>vastagon</strong>.</span>' ) && str_contains( $out, "<h2 id=\"kinek-szol\">Kinek szól</h2>\n<p>x</p>" ) && str_starts_with( $out, "<p>Bevezető</p>\n<h2>$h</h2>" ), 'the questions become cards from whatever is on the page, so the words she changed herself stay („legyen szebben összeszedve”)' );
	$odd = "<h2>$h</h2>\n<p>Bevezető</p>\n<h3>A</h3>\n<p>x</p>\n<h3>B</h3>\n<p>y</p>\n<h2>Z</h2>";
	$two = "<h2>$h</h2>\n<h3>A</h3>\n<p>x</p>\n<p>x2</p>\n<h3>B</h3>\n<p>y</p>\n<h2>Z</h2>";
	ok( oy_h3_cards( $odd, $h ) === $odd && oy_h3_cards( $two, $h ) === $two && oy_h3_cards( '<p>semmi</p>', $h ) === '<p>semmi</p>', '… a part that looks different is left as it is' );
	update_option( 'oy_edition', 'hu-online' );
	$post = get_page_by_path( 'egyeni-online-joga', OBJECT, 'oy_class' );
	$made = ! $post;
	$id   = $post ? $post->ID : wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Egyéni online jóga', 'post_name' => 'egyeni-online-joga' ) );
	$keep = $post ? $post->post_content : '';
	try {
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $in ) ) );
		delete_option( 'oy_1114d_rev' );
		oy_migrate_1114d();
		ok( str_contains( get_post_field( 'post_content', $id ), '<li><strong>Fáj a hátad?</strong><span>A saját szövegem.</span></li>' ), 'live update: the one-to-one page\'s questions as cards' );
	} finally {
		if ( $made ) {
			wp_delete_post( $id, true );
		} else {
			wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $keep ) ) );
		}
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'Olívia\'s doc of 14 November, past midnight: the home page\'s questions – „Sérülésem…” last, „Miért jó online jógázni?” off the home page', function () {
	update_option( 'oy_edition', 'hu-online' );
	$data = json_decode( (string) file_get_contents( oy_content_file() ), true );
	$home = array_values( array_map( fn( $f ) => $f['q'], array_filter( $data['faqs'], fn( $f ) => '1' === (string) ( $f['home'] ?? '' ) ) ) );
	ok( 'Sérülésem vagy egészségügyi problémám van. Jöhetek?' === end( $home ) && ! in_array( 'Miért jó online jógázni?', $home, true ), 'a fresh site: the injury question is the last on the home page, „Miért jó online jógázni?” only on the FAQ page' );
	ok( in_array( 'Mi van, ha késve érkezem, vagy akadozik a net?', $home, true ), '… and the late-arrival / bad-connection question on the home page too („ezt a kérdést még tedd a gyikhez a főoldalra”)' );
	$oc = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( ! in_array( 'Mennyire nehezek a csoportos jóga órák?', $home, true ), '… „Mennyire nehezek a csoportos jóga órák?” off the home page („így túl hosszú”)' );
	ok( str_contains( $oc, '.oj-facts svg { width: 18px; height: 18px; padding: 0; border-radius: 0; background: none; color: var(--orchid); }' ), 'the three facts without the dark circles („túl csicsás ez a box”)' );
	ok( str_contains( $oc, '.section__head h2, .entry > h2, .oj-split__text h2, .prose > h2 { line-height: 1.26; }' ), 'the big titles: room for the capitals\' accents („belelóg az é betű ékezete a vesszőbe”)' );
	ok( str_contains( $oc, '.oys-private-box p { max-width: none; font-size: .97rem; }' ) && str_contains( $oc, '.oys-private-box p { white-space: nowrap; }' ), 'the one-to-one box under the timetable: its sentence on one line („Ezt próbáljuk meg egy sorba írni”)' );
	ob_start();
	load_template( get_template_directory() . '/template-parts/front-online.php', false );
	$front = (string) ob_get_clean();
	ok( ! str_contains( $front, 'oj-voucher__go' ), 'the gift line without the little arrow („ez a nyilacska nem tetszik”)' );
	ok( ! str_contains( $front, esc_html__( 'Four reasons people choose live online yoga, and stay.', 'olivia-yoga' ) ), 'the line under „Miért jó online jógázni?” is gone („Ezt szedjük ki”)' );
	ok( ! str_contains( $front, esc_html__( 'A one-to-one session is shaped entirely around you. It is for you, for example:', 'olivia-yoga' ) ) && ! str_contains( $data['classes']['egyeni-online-joga']['content'], 'Neked szól például' ), '… and „Az egyéni óra teljesen hozzád igazodik. Neked szól például:” („ezt is szedjük ki”)' );
	$made = array();
	try {
		$made[] = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => 'Miért jó online jógázni?', 'menu_order' => 1 ) );
		$made[] = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => 'Utolsó a főoldalon eddig', 'menu_order' => 40 ) );
		$made[] = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => 'Sérülésem vagy egészségügyi problémám van. Jöhetek?', 'menu_order' => 17 ) );
		update_post_meta( $made[0], 'oy_home', '1' );
		update_post_meta( $made[1], 'oy_home', '1' );
		update_post_meta( $made[2], 'oy_home', '' );
		delete_option( 'oy_1114d_rev' );
		oy_migrate_1114d();
		ok( '' === get_post_meta( $made[0], 'oy_home', true ) && '1' === get_post_meta( $made[2], 'oy_home', true ), 'live update: on and off the home page' );
		ok( (int) get_post_field( 'menu_order', $made[2] ) > 40, '… and the injury question after every other home question' );
		$list = oy_faq_list( true );
		ok( strrpos( $list, 'Sérülésem vagy egészségügyi problémám van. Jöhetek?' ) > strrpos( $list, 'Utolsó a főoldalon eddig' ) && ! str_contains( $list, 'Miért jó online jógázni?' ), '… the home list shows it last' );
	} finally {
		foreach ( $made as $id ) {
			wp_delete_post( $id, true );
		}
		update_option( 'oy_edition', 'fort-myers' );
	}
} );

test( 'Olívia\'s doc of 14 November, past midnight: „Mire lesz szükséged?” up front on every class page, as cards', function () {
	update_option( 'oy_edition', 'hu-online' );
	$data = json_decode( (string) file_get_contents( oy_content_file() ), true );
	update_option( 'oy_edition', 'fort-myers' );
	foreach ( array( 'hatha-flow', 'egyeni-online-joga', 'stretching', 'relaxacio-legzes', 'kismamatorna' ) as $k ) {
		$c = $data['classes'][ $k ]['content'];
		preg_match_all( '~<h2[^>]*>(.*?)</h2>~', $c, $h );
		ok( isset( $h[1][1] ) && str_starts_with( $h[1][1], 'Mire le' ) && str_contains( $c, '<ul class="oj-kit">' ), $k . ': the kit is the second part of the page, as cards („kerüljön jóval előrébb! legyen egy kicsit látványosabb”)' );
	}
	$kit   = '<h2>Mire lesz szükséged?</h2><ul class="oj-kit"><li><b>Új</b></li></ul>';
	$page  = "<h2>Első</h2>\n<p>a</p>\n<h2>Második</h2>\n<p>b</p>\n<h2>Mire lesz szükséged?</h2>\n<p>régi</p>\n<h2>Árak</h2>\n<p>c</p>";
	$out   = oy_kit_up( $page, $kit );
	ok( ! str_contains( $out, 'régi' ) && strpos( $out, 'oj-kit' ) < strpos( $out, 'Második' ) && strpos( $out, 'oj-kit' ) > strpos( $out, 'Első' ) && 1 === substr_count( $out, 'Mire lesz szükséged?' ), 'live update: the old part goes, the cards come after the first part' );
	$her   = "<h2>Első</h2>\n<p>a</p>\n<h2>Más</h2>\n<h2>Mire lehet szükséged?</h2>\n<ul>\n<li>Saját eszközöm</li>\n</ul>\n<p>Saját mondatom.</p>\n<h2>Árak</h2>";
	$out   = oy_kit_up( $her, null );
	ok( str_contains( $out, "<ul class=\"oj-kit\">\n<li>Saját eszközöm</li>" ) && str_contains( $out, 'Saját mondatom.' ) && strpos( $out, 'Mire lehet' ) < strpos( $out, '<h2>Más</h2>' ), '… the prenatal page keeps her own list, only moved and in the card style' );
	ok( oy_kit_up( '<h2>A</h2><p>x</p>', null ) === '<h2>A</h2><p>x</p>', '… a page without that part and without new cards is left alone' );
	$css = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $css, '.entry ul.oj-kit { list-style: none;' ) && str_contains( $css, '.entry ul.oj-kit li::before {' ), 'the kit cards with the peeking pastel circles' );
} );

test( 'Olívia\'s doc of 14 November, past midnight: the price cards look the same on the prices page; the kit in the booking email; the training card on About', function () {
	$css = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $css, '.entry .price ul li:not([class])::before { content: ""; position: absolute; left: 0; top: .5em; width: 10px; height: 6px; border-radius: 0;' ), 'the prices page: the cards\' lists with their own ticks, like on the home page („pontosan ugyanúgy nézzen ki mint a főoldalon”)' );
	ok( str_contains( $css, '.entry .credential:not(.credential--aside) { position: relative;' ) && str_contains( $css, 'grid-template-columns: clamp(110px, 24%, 160px) minmax(0, 1fr);' ), 'About: the Fitmummy training as a card, the photo beside the caption („ez itt hülyén néz ki”)' );
	$page = "<h2>Első</h2>\n<h2>Mire lesz szükséged?</h2>\n<ul class=\"oj-kit\">\n<li><b>Jógaszőnyeg</b><span>ez mindenképp kell</span></li>\n<li>Gumiszalag</li>\n</ul>\n<p class=\"oj-kit-device\">Kell még egy kamerás telefon is.</p>\n<h2>Árak</h2>";
	$kit  = oy_kit_items( $page );
	ok( array( array( 'Jógaszőnyeg', 'ez mindenképp kell' ), array( 'Gumiszalag', '' ) ) === $kit['items'] && 'Kell még egy kamerás telefon is.' === $kit['note'], 'the kit of a class page as data: the cards and the line under them' );
	ok( array() === oy_kit_items( '<p>nincs</p>' ), '… nothing for a page without it' );
	$id = wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Teszt kit', 'post_name' => 'teszt-kit-ora', 'post_content' => $page ) );
	try {
		$html = OYS_Emails::kit_html( (object) array( 'class_slug' => 'teszt-kit-ora-duo', 'kind' => 'private' ) );
		ok( str_contains( $html, '<b>Jógaszőnyeg</b> – ez mindenképp kell' ) && str_contains( $html, '<b>Gumiszalag</b></li>' ) && str_contains( $html, 'Kell még egy kamerás telefon is.' ), 'the booking email: what to have ready, from the class\'s page, a pair session too („a visszaigazoló emailbe is írd!”)' );
		ok( '' === OYS_Emails::kit_html( (object) array( 'class_slug' => 'nincs-ilyen-ora', 'kind' => 'group' ) ), '… and nothing when the class has no kit' );
	} finally {
		wp_delete_post( $id, true );
	}
	$id   = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Csere', 'post_name' => 'email-csere-teszt', 'post_content' => 'Írj: <a href="mailto:Regi.Cim@example.com">regi.cim@example.com</a>' ) );
	$keep = OYS_Settings::get( 'notify_email' );
	$rep  = OYS_Settings::get( 'email_reply_to' );
	try {
		OYS_Settings::update( array( 'notify_email' => 'regi.cim@example.com', 'email_reply_to' => 'regi.cim@example.com' ) );
		oy_swap_email( 'regi.cim@example.com', 'uj@example.com', array( 'notify_email' ) );
		ok( 'Írj: <a href="mailto:uj@example.com">uj@example.com</a>' === get_post_field( 'post_content', $id ), 'the email address: the new one in the page text, the link too („e-mail címnél mindenhol írd át az info@oliviajoga.online-ra”)' );
		ok( 'uj@example.com' === OYS_Settings::get( 'email_reply_to' ) && 'regi.cim@example.com' === OYS_Settings::get( 'notify_email' ), '… and in the booking settings, but the booking notices still go where they went' );
	} finally {
		wp_delete_post( $id, true );
		OYS_Settings::update( array( 'notify_email' => $keep, 'email_reply_to' => $rep ) );
	}
	update_option( 'oy_edition', 'hu-online' );
	ok( '' === oy_pictogram( 'home', 'lilac' ) && '' === do_shortcode( '[oy_picto icon="group" tone="sage"]' ), 'online: no pictograms anywhere, in the templates nor in the page texts („Piktogramokat szedjük ki mindenhonnan”)' );
	$ed = (string) oy_brand( 'email' );
	update_option( 'oy_edition', 'fort-myers' );
	ok( str_contains( oy_pictogram( 'home', 'lilac' ), 'class="picto' ), '… the other sites keep theirs' );
	$oc2 = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $oc2, '#intro .prose > p:not(.btn-row) { position: relative;' ) && str_contains( $oc2, '#intro .prose[data-reveal]:not(.is-visible):not(.is-in) > p:not(.btn-row) { opacity: 0;' ), 'home intro: her paragraphs as cards that come in one by one and lift under the mouse („legyen kicsit interaktívabb”)' );
	update_option( 'oy_edition', 'hu-online' );
	ob_start();
	load_template( get_template_directory() . '/template-parts/front-online.php', false );
	$fr = (string) ob_get_clean();
	update_option( 'oy_edition', 'fort-myers' );
	ok( ! str_contains( $fr, esc_html__( 'One-to-one sessions for a stiff body and an overloaded mind.', 'olivia-yoga' ) ), 'the line under „Stretching, relaxáció és légzés” is gone („Ezt szedjük ki”)' );
	ok( ! str_contains( $fr, 'oj-only-me' ), 'the home page: no „A képedet csak én látom” badge („szedjük ki mindenhonnan”)' );
	$p_pren = strpos( $fr, 'id="kismamatorna"' );
	$p_priv = strpos( $fr, 'id="egyeni"' );
	ok( false !== $p_pren && false !== $p_priv && $p_priv < $p_pren, 'home: the one-to-one block comes before the prenatal block again (Áron, 7 December: „ezt a 2 blokkot cseréld ki a főoldalon”)' );
	$p_price  = strpos( $fr, 'id="pricing"' );
	$p_breath = strpos( $fr, 'section--breath oj-breath-peach' );
	$p_faq    = strpos( $fr, 'id="faq"' );
	ok( false !== $p_price && false !== $p_breath && false !== $p_faq && $p_price < $p_breath && $p_breath < $p_faq, 'home: the breathing lotus between the prices and the questions (Áron, 7 December: „ezt a blokkot a főoldalon tegyük az árak és a gyik közé”)' );
	ok( str_contains( $fr, '<section class="section section--pale oj-prenatal"' ) && str_contains( $fr, '<section class="section oj-private"' ), '… each block keeps its own background (the green card of the one-to-one block stays on the light one)' );
	$w_pren = strpos( $fr, esc_html__( 'Prenatal fitness online', 'olivia-yoga' ) . '</h3>' );
	$w_priv = strpos( $fr, esc_html__( 'Individual online yoga', 'olivia-yoga' ) . '</h3>' );
	ok( false !== $w_pren && false !== $w_priv && $w_pren < $w_priv, '… and the boxes at the top in the same order' );
	ok( str_contains( $fr, esc_html__( 'Wednesday evenings together, everyone from home', 'olivia-yoga' ) ) && str_contains( $fr, 'class="steps__title"' ) && ! str_contains( $fr, esc_html__( 'A real class, just in your living room', 'olivia-yoga' ) ), 'home: the block above the next classes is about the live group class, with a short „Így működik” („ez a blokk inkább az élő csoportos online jógáról szóljon röviden”)' );
	ok( str_contains( $oc2, '.steps li::before { content: counter(s);' ) && str_contains( $oc2, '.steps li { grid-template-columns: 2.6rem 1fr; gap: 1rem; align-items: start; padding: .7rem 0; border-bottom: 0; }' ), '… plain numbers in soft circles, no lines between the steps („sima szám, nem 01, 02”)' );
	ok( ! str_contains( $oc2, 'width: 28px; height: 4px' ) && str_contains( $oc2, '.places li::before { content: ""; grid-column: 1; grid-row: 1;' ) && ! str_contains( $oc2, '.places li > div::before' ), '… and round marks instead of the short lines („A vonalak helyett … kerek, körös, letisztult megoldás”), before the title, not under its letters („nem tetszik, hogy belelóg a szövegbe a kör”)' );
	ok( preg_match( '#<h2 id="faq-title">([^<]*)</h2>#', $fr, $fq ) && esc_html__( 'Got a question?', 'olivia-yoga' ) === $fq[1] && ! str_contains( $fr, esc_html__( 'The question everyone asks first, and a few others.', 'olivia-yoga' ) ), 'home FAQ: not the first question as the title („ez kicsit erőltetett, ne ez legyen a fő kérdés”)' );
	$op = oy_opening( '<p>Fél óra, ami csak a megnyugvásról szól.<br>Légzőgyakorlatokkal segítek.</p><h2>Miért?</h2>', 'lilac' );
	ok( str_starts_with( $op, '<div class="oj-opening oj-opening--lilac"><p class="oj-opening__tag">Fél óra, ami csak a megnyugvásról szól.</p><p>Légzőgyakorlatokkal segítek.</p></div><h2>' ), 'class page: the opening lines in a soft box, the first sentence large („ezek az alcímek is legyenek egy kicsit megdesignolva”)' );
	$op2 = oy_opening( '<p class="iu-text_1">Egyéni óra.<br><br>Ez a 60 perc.<br><br>Minden órát felmérés előz meg.</p>', 'sage' );
	ok( 3 === substr_count( $op2, '<p' ) && str_contains( $op2, '<p>Minden órát felmérés előz meg.</p></div>' ), '… an empty line in her text starts a new paragraph in the box' );
	$op3 = oy_opening( '<p>Csoportos órán a csoportnak tanítok.<br>Egyéni órán neked: a te testedre.<br>Videón látlak.</p>', 'pink:2' );
	ok( str_starts_with( $op3, '<div class="oj-opening oj-opening--pink"><p class="oj-opening__pre">Csoportos órán a csoportnak tanítok.</p><p class="oj-opening__tag">Egyéni órán neked: a te testedre.</p><p>Videón látlak.</p></div>' ), '… one-to-one yoga: the „Egyéni órán neked” line is the large one, the line before it small above it („pont az egyéni legyen kiemelve”)' );
	ok( '<h2>Mi történik?</h2><p>Szöveg.</p>' === oy_opening( '<h2>Mi történik?</h2><p>Szöveg.</p>' ) && '<p>Egy mondat.</p>' === oy_opening( '<p>Egy mondat.</p>' ), '… a page that starts otherwise stays as it is' );
	update_option( 'oy_edition', 'hu-online' );
	$pd = oy_pricing_design( '<h2>Csoportos online flow jóga szerdánként</h2><p>Szerdánként 18:30-tól 20:00-ig, 90 percben. A gyakorlás alatt részed lesz légzésben.</p><p>Minden óra élő, itt az oldalon, a böngésződben. Nem kötelező kamerát kapcsolnod, de ha kapcsolsz, csak én látlak.</p><div class="block-wide">x</div>' );
	$pd2 = oy_pricing_design( '<h2>Csoportos</h2><p>A gyakorlás.</p><h2 id="gift-cards">Ajándékutalványok</h2><p>Ajándékozz jógát.</p><p class="btn-row"><a class="btn btn--primary" href="/ajandekutalvany/">Ajándékutalvány vásárlása</a></p><h2>Jó tudni</h2><p><strong>Lemondás:</strong> 12 órával előtte.</p>' . "\n" . '<p><strong>Új vagy a jógában?</strong> Olvasd el.</p>' );
	$pd3 = oy_pricing_design( '<h2>Csoportos</h2><p>A gyakorlás.</p><h2>Jó tudni</h2><p><strong>Lemondás:</strong> a csoportos órát 12 órával előtte még ingyen lemondhatod.<br>Az egyéni órát 24 órával előtte.</p>' );
	$ln2 = oy_lines( '<p>Egy.<br>Kettő.</p><p>Három.<br>Négy.</p><div class="oj-secret"><p>Titok.</p></div>' );
	$fa  = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => 'Mit kell előkészítenem az órára? (teszt)', 'post_content' => "Jóga: szőnyeg.\n\nKismamatorna: párna." ) );
	$fah = do_shortcode( '[oy_faq_answer q="Mit kell előkészítenem az órára? (teszt)"]' );
	wp_delete_post( $fa, true );
	$ln  = oy_lines( '<p>Egy.<br>Kettő.</p><div class="oj-note"><p>A.<br>B.</p></div><p class="btn-row">x<br>y</p><p>Csak egy.</p><p>Három.<br>Négy.<br></p>' );
	$fl  = oy_lines( '<h2>Hogyan működik?</h2><p>Kérj időpontot. Visszaírok. Az óra élő.</p><p class="btn-row">gomb</p><h2>Mit csinálunk egy órán?</h2><p>Átmelegítéssel kezdünk, utána nyújtunk, végül relaxáció. Minden alkalom az előzőre épít.</p><h2>Mi történik egy online flow jógaórán?</h2><p>Megérkezünk.<br>Bemelegítünk.</p><p>Lelassulunk.</p><h2>Mire lesz szükséged?</h2><h2>Hogyan zajlik egy élő online óra?</h2><p>Lefoglalod. Megkapod a linket. Böngészőben fut. Belépsz előtte. Látlak.</p>' );
	$an  = oy_answer_lines( '<div class="answer"><p>A tapasztalataim alapján is:<br>– alvászavarok<br>– túlgondolás</p></div><div class="answer"><p>Előbb az orvos.<br>Aztán szólj.</p></div>' );
	$cb = oy_callback_form();
	update_option( 'oy_edition', 'fort-myers' );
	ok( str_contains( $pd, '<div class="oj-info"><ul class="oj-info__facts">' ) && str_contains( $pd, '</ul></div><div class="block-wide">' ) && ! str_contains( $pd, 'részed lesz' ) && ! str_contains( $pd, 'csak én látlak' ) && ! str_contains( $pd, '18:30-tól' ), 'Bejelentkezés és árak: the group facts as chips, without what the chips repeat („ezek az infok is legyenek már kicsit megdesignolva”); since 19 November without the sentence about the class either („ez a mondat nem is kell ide”)' );
	$hupo = (string) file_get_contents( get_template_directory() . '/languages/hu_HU.po' );
	ok( str_contains( $pd2, '<span>book ahead</span>' ) && str_contains( $pd2, '<span>starts with at least 3 people</span>' ) && str_contains( $pd2, '<span>beginners welcome</span>' ) && str_contains( $hupo, "msgid \"book ahead\"\nmsgstr \"foglalj előre\"" ) && str_contains( $hupo, "msgstr \"legalább 3 fővel indul\"" ) && str_contains( $hupo, "msgstr \"kezdőket is szeretettel várok\"" ), 'prices page: the note under the timetable as chips next to „a kamera nem kötelező” („ezek az infók is jöhetnek ide”)' );
	ok( str_contains( $pd2, '</h2><div class="oj-gift"><span class="oj-gift__icon" aria-hidden="true">' ) && str_contains( $pd2, '<p>Ajándékozz jógát.</p><p class="btn-row">' ) && str_contains( $pd2, '</a></p></div></div><h2>Jó tudni</h2>' ), '… the gift vouchers as a card of their own, her words and the button inside („szebben feltüntetve”)' );
	ok( str_starts_with( $fah, '<div class="oj-faq-answer">' ) && str_contains( $fah, 'oj-faq-tag--lilac">Jóga</span>' ) && str_contains( $fah, 'oj-faq-tag--sage">Kismama jóga és torna</span>' ), '… „Amire szükséged lesz”: the FAQ answer itself, by class, as on the FAQ page („pontosan ugyanazt, amit a gyiknél, külön szedve”)' );
	ok( str_starts_with( $ln, '<div class="oj-lines oj-lines--lilac"><p>Egy.</p><p>Kettő.</p></div><div class="oj-note"><p>A.<br>B.</p></div><p class="btn-row">x<br>y</p><p>Csak egy.</p><div class="oj-lines oj-lines--pink"><p>Három.</p><p>Négy.</p></div>' ), 'her sentences on lines of their own: a soft box per paragraph, the colour changing; inside a designed box or a button row they stay („Szépítsd ezeket, akár új boxxal”)' );
	ok( str_contains( $fl, '<h2>Hogyan működik?</h2><ol class="oj-flow oj-flow--n3"><li><span class="oj-flow__n" aria-hidden="true">1</span><p>Kérj időpontot.</p></li>' ) && str_contains( $fl, '<p>Az óra élő.</p></li></ol><p class="btn-row">gomb</p>' ) && str_contains( $fl, '<p>Átmelegítéssel kezdünk</p></li><li><span class="oj-flow__n" aria-hidden="true">2</span><p>Utána nyújtunk</p></li><li><span class="oj-flow__n" aria-hidden="true">3</span><p>Végül relaxáció.</p></li></ol><p class="oj-flow__note">Minden alkalom az előzőre épít.</p>' ) && str_contains( $fl, 'oj-flow--n3"><li><span class="oj-flow__n" aria-hidden="true">1</span><p>Megérkezünk.</p>' ) && str_contains( $fl, '<p>Lelassulunk.</p></li></ol><h2>Mire lesz szükséged?</h2>' ) && str_contains( $fl, '<h2>Hogyan zajlik egy élő online óra?</h2><ol class="oj-flow oj-flow--n5">' ) && 5 === substr_count( substr( $fl, (int) strpos( $fl, 'Hogyan zajlik' ) ), '<li>' ), '… „Hogyan működik?”, „Mit csinálunk…”, „Mi történik…”: numbered steps from her lines or sentences („folyamatábra vagy lépésről lépésre ábra az összes aloldalra”)' );
	ok( str_contains( $an, '<p>A tapasztalataim alapján is:</p><ul class="oj-dashes"><li>alvászavarok</li><li>túlgondolás</li></ul>' ) && str_contains( $an, '<p>Előbb az orvos.</p><p>Aztán szólj.</p>' ), '… in the FAQ answers the dashed lines are a list, the other lines paragraphs' );
	ok( str_contains( $pd2, '<div class="oj-keynotes"><div class="oj-keynote oj-keynote--sun"><span class="oj-keynote__icon" aria-hidden="true">' ) && str_contains( $pd2, '<p class="oj-keynote__label">Új vagy a jógában?</p><p>Olvasd el.</p></div></div></div>' ), '… „Új vagy a jógában?” and the like as cards of their own („ezek is külön legyenek szebben kiemelve”)' );
	ok( (bool) preg_match( '#<p class="oj-policy"><svg[^>]*>.*?</svg><span><b>Lemondás:</b> 12 órával előtte\. If you paid for the group class but cannot be there, you can still watch it again for a week and join the conversation afterwards\.</span></p>#s', $pd2 ) && ! str_contains( $pd2, 'oj-keynote__label">Lemondás' ), '… „Lemondás” in the design of the note under the replay line, with a capital, and the missed-class sentence (Olívia, 19 Nov)' );
	ok( str_contains( $pd3, '<b>Lemondás:</b> A csoportos órát 12 órával előtte még ingyen lemondhatod. If you paid' ) && str_contains( $pd3, 'afterwards.<br>Az egyéni órát' ), '… the capital A, and the sentence goes with the group class, before the one-to-one line' );
	ok( str_contains( $ln2, '<div class="oj-lines oj-lines--lilac">' ) && str_contains( $ln2, '<div class="oj-lines oj-lines--sage"><p>Három.</p>' ) && ! str_contains( $ln2, 'oj-lines--pink' ), '… a line box right before the pink note is not pink („ez legyen más színű”)' );
	ok( str_contains( $cb, 'name="action" value="oy_callback"' ) && str_contains( $cb, 'type="tel" name="phone"' ) && 1 === substr_count( $cb, '<input type="tel"' ) && '' === oy_callback_form(), 'contact: a „Visszahívást kérek” box with only a phone field, on the online site only' );
	update_option( 'oy_edition', 'hu-online' );
	oy_main_transform_set( 'opening', 'pink' );
	$mt = oy_main_transform( '<main><div class="main-col entry"><p>Egy mondat.<br>Még egy.</p><h2>X</h2></div><aside>a</aside></main>' );
	unset( $GLOBALS['oy_main_x'] );
	update_option( 'oy_edition', 'fort-myers' );
	ok( str_contains( $mt, '<div class="main-col entry"><div class="oj-opening oj-opening--pink"><p class="oj-opening__tag">Egy mondat.</p><p>Még egy.</p></div><h2>X</h2></div><aside>a</aside>' ) || str_contains( $mt, '<div class="main-col entry">' . "\n" . '<div class="oj-opening oj-opening--pink">' ), 'the box is made on the finished page, after Olívia\'s own edits are in (they are keyed by the original text)' );
	ok( has_action( 'template_redirect' ) && str_contains( (string) file_get_contents( get_template_directory() . '/inc/helpers.php' ), "ob_start( 'oy_main_transform' ); // before the page editor's buffer (1000)" ) && ! str_contains( (string) file_get_contents( get_template_directory() . '/single-oy_class.php' ), 'oy_opening(' ), '… not inside the template, where her edits are not in yet' );
	$tail = substr( $oc2, (int) strpos( $oc2, '„ezek a hullámok az egész rólamban bénák, módosíts”' ) );
	$tail = (string) preg_replace( '/[^}]*oj-flow--wave[^}]*\}/', '', $tail ); // the flow class's wave (asked for later) is a line on purpose
	$tail = (string) preg_replace( '/\.oj-ways p:nth-child\(4\)::before \{[^}]*\}/', '', $tail ); // 19 Dec: the fourth About icon redrawn in white for its Evergreen circle – the same icon, not a wave
	$tail = (string) preg_replace( '/\.entry \.oj-note(?::nth-of-type\([^)]*\)|\.oj-note--i-[a-z]+)? \{[^}]*--ico: url\([^}]*\}/', '', $tail ); // 29 Dec: the „Tudtad?” stickers – drawn icons (a bulb, a face, sparkles, a bubble), not waves
	ok( str_contains( $tail, '.entry .oj-chapter::after { content: none; }' ) && str_contains( $tail, '-webkit-mask: none; mask: none; }' ) && ! preg_match( '/stroke=|M2 9C7 3/', $tail ), 'About: round marks instead of the small waves – before the chapters, around the statement, in the lists („ezek a hullámok az egész rólamban bénák”)' );
	$old = get_page_by_path( 'teachers' );
	$tp  = $old ? (int) $old->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Teachers', 'post_name' => 'teachers' ) );
	update_option( 'oy_edition', 'hu-online' );
	$nix = oy_noindex_page_ids();
	$sq  = apply_filters( 'wp_sitemaps_posts_query_args', array(), 'page' );
	update_option( 'oy_edition', 'fort-myers' );
	ok( in_array( $tp, $nix, true ) && in_array( $tp, (array) ( $sq['post__not_in'] ?? array() ), true ) && ! in_array( $tp, oy_noindex_page_ids(), true ), 'sitemap: the noindex pages (booking, account, and the „Teachers” page on the online site) are not in it' );
	if ( ! $old ) {
		wp_delete_post( $tp, true );
	}
	$fn = (string) file_get_contents( get_template_directory() . '/functions.php' );
	ok( str_contains( $fn, "return oy_online_only() ? array( 'Anton', 'Cabin' ) : array( 'Anton', 'Quicksand' );" ) && str_contains( $oc2, ':root { --f-text: "Cabin",' ), 'the online site\'s text in Cabin instead of Quicksand („mindenhol ahol quicksand betűtípus van, Cabint szeretnék helyette”); the other sites keep Quicksand' );
	$sj2 = (string) file_get_contents( get_template_directory() . '/assets/site.js' );
	ok( str_contains( $sj2, '(function foldPrices() {' ) && str_contains( $sj2, "list.classList.add('oys-pricing--fold')" ) && str_contains( $oc2, '.oys-pricing--fold .price-group:not(.is-open) > :not(.price-group__head) { display: none; }' ), 'prices: each service folds under its title, on desktop and phone, one open at a time („az árak … legyen lenyitható, külön szolgáltatásokra. Egyszerre csak 1”)' );
	ok( str_contains( $fr, 'nem kell semmit letöltened' ) || str_contains( $fr, esc_html__( 'Your own link comes by email and is waiting in your account. It opens in your browser, there is nothing to download.', 'olivia-yoga' ) ), 'the link step says there is nothing to download („írjuk oda, hogy nem kell semmit letöltenie”)' );
	$cj = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	ok( '' === ( $cj['faqs_home']['Tényleg működik a csoportos jóga online?'] ?? null ) && '' === $cj['faqs'][0]['home'], 'home FAQ: „Tényleg működik a csoportos jóga online?” is off the home page, on the live site too („ezt a kérdést szedjük ki a főoldalról”)' );
	ok( str_contains( $oc2, '.section--pale.oj-prenatal { background: var(--lilac-soft); }' ), 'home: the prenatal block on the pastel lilac of the site („a háttere a főoldalon lehet az a pasztell lila, amit használunk”)' );
	update_option( 'oy_edition', 'hu-online' );
	$pg = apply_filters( 'oys_pricing_groups', array() );
	update_option( 'oy_edition', 'fort-myers' );
	ok( isset( $pg['classes'][1] ) && ! str_contains( $pg['classes'][1], 'drop-in' ) && ! str_contains( $pg['classes'][1], 'alkalmi jeggyel' ), 'prices: the group classes without „Gyere alkalmi jeggyel, vagy spórolj bérlettel” („kiszedhetjük”)' );
	$ij = json_decode( (string) file_get_contents( get_template_directory() . '/assets/img/images.json' ), true );
	ok( 7 === count( array_filter( array( 'journal-04', 'journal-10', 'journal-16', 'journal-19', 'journal-20', 'journal-22', 'journal-24' ), fn( $k ) => '50% 22%' === ( $ij[ $k ]['pos_prev'] ?? '' ) && (int) explode( ' ', $ij[ $k ]['pos'] )[1] > 22 ) ), 'Jógáról: seven photos show more of their lower part, where she is („ezeket a képeket is csúsztassuk feljebb”), only where the focus is still the old one' );
	$po = oy_poses( 'tul' ) . oy_poses( 'alul' );
	ok( 14 === substr_count( $po, '<li class="oj-pose">' ) && str_contains( $po, 'Ha túlműködik a pajzsmirigy' ) && str_contains( $po, 'Ha alulműködik a pajzsmirigy' ) && str_contains( $po, '/assets/img/poses/fejenallas-sirsaszana-joga-pajzsmirigy-kovacs-olivia-900.jpg 900w' ) && '' === oy_poses( 'x' ), 'thyroid article: the poses for an over- and an underactive thyroid, as cards with her photos („hiányzik a lényeg, a kép”)' );
	ok( 28 === count( glob( get_template_directory() . '/assets/img/poses/*.jpg' ) ), '… the photos ship with the theme, two sizes each' );
	preg_match_all( '#<img src="[^"]*/poses/([^"]+)-600\.jpg"[^>]*alt="([^"]*)"#', $po, $pm, PREG_SET_ORDER );
	$files_ok = 14 === count( $pm );
	foreach ( $pm as $one ) {
		$files_ok = $files_ok && preg_match( '/^[a-z0-9]+(-[a-z0-9]+)+-joga-pajzsmirigy-kovacs-olivia$/', $one[1] ) && is_file( get_template_directory() . '/assets/img/poses/' . $one[1] . '-900.jpg' )
			&& str_contains( $one[2], 'Kovács Olívia mutatja be, jógaászana pajzsmirigy-' ) && preg_match( '/\(\S+\)/u', $one[2] );
	}
	ok( $files_ok, 'Áron 26 Nov: every pose photo has its keywords in the file name (ascii, hyphens) and an alt that describes it with the keywords (halpóz (Matszjászana) – Kovács Olívia mutatja be, jógaászana pajzsmirigy-túlműködésre)' );
	$tp2 = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Pajzsmirigy', 'post_name' => 'pajzsmirigy-harmonizalas-jogaval', 'post_content' => "<p>A jóga erre kiváló eszköz.</p>\n<p>Ezek az ászanák akkor is nagyon jó hatással vannak.</p>" ) );
	update_option( 'oy_edition', 'hu-online' );
	delete_option( 'oy_1114d_rev' );
	oy_migrate_1114d();
	delete_option( 'oy_1114d_rev' );
	oy_migrate_1114d();
	update_option( 'oy_edition', 'fort-myers' );
	$tc = (string) get_post_field( 'post_content', $tp2 );
	ok( 1 === substr_count( $tc, '[oy_poses set="tul"]' ) && strpos( $tc, '[oy_poses set="alul"]' ) < strpos( $tc, 'Ezek az ászanák akkor is' ) && strpos( $tc, 'kiváló eszköz' ) < strpos( $tc, '[oy_poses' ), '… on the live site the two blocks go in once, before „Ezek az ászanák akkor is…”, her words stay' );
	wp_delete_post( $tp2, true );
	$scp = (string) file_get_contents( get_template_directory() . '/inc/shortcodes.php' );
	$sjs = (string) file_get_contents( get_template_directory() . '/assets/site.js' );
	ok( str_contains( $scp, "'<details class=\"oj-price oj-price--pair\"><summary class=\"oj-price__head\">'" ) && str_contains( $scp, "'<div class=\"oj-price oj-price--solo\"><div class=\"oj-price__head\">'" ) && ! str_contains( $scp, 'name="oj-prices-' ) && str_contains( $sjs, "window.matchMedia('(min-width: 700px)')" ) && str_contains( $sjs, "d.open = true; d.classList.add('is-static');" ) && str_contains( $oc2, '.entry details.oj-price > summary.oj-price__head { list-style: none; cursor: pointer; margin: 0; }' ), 'class pages: the price cards alone stay open, the pair cards fold on a phone and are open on a wider screen („a két egyedüli maradhat kinyitva, a párosok maradjanak csak lenyithatóak”)' );
	ok( str_contains( $oc2, '@media (min-width: 1100px) { .nav a { font-size: 1.02rem; } }' ), 'the menu a little larger on desktop („egy picit mehet nagyobb betűméretre a navigációs menü”)' );
	$ab_old = "<h2>Miért lettem jógaoktató?</h2>\n<h3 class=\"oj-chapter\">A kezdetek</h3>\n<p>Gyerekkor.</p>\n[oy_figures photos=\"korall-stretching-circuit,outdoor-group-bands\"]\n<p>Mellette.</p>\n<h3 class=\"oj-chapter\">Amikor jött a jóga</h3>\n<p>Stressz.</p>\n<div class=\"oj-path\">\n<h3>Az utam</h3>\n<ol>\n<li>Gyerekként</li>\n</ol>\n</div>\n<h2>Képzések és tanítás</h2>\n[oy_figure photo=\"olivia-side-plank-festival\" class=\"oj-float oj-float--left\"]\n<p>A 2023-as képzés.</p>\n<p>2026-ban pedig kismamák.</p>\n[oy_fitmummy]\n<div class=\"oj-places\">\n<h3>Ahol eddig tanítottam</h3>\n<p>Helyek.</p>\n</div>\n<h2>A matracon túl</h2>\n<p>Marketing.</p>\n<div class=\"oj-secret\"><p>Titok.</p></div>\n<p>[oy_booking_link label=\"Gyakorolj velem\"]</p>\n<h2>Gyakorolj velem élőben</h2>";
	$abp    = get_page_by_path( 'rolam' );
	$abid   = $abp ? $abp->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Rólam', 'post_name' => 'rolam' ) );
	$ab_was = (string) get_post_field( 'post_content', $abid );
	wp_update_post( array( 'ID' => $abid, 'post_content' => $ab_old ) );
	update_option( 'oy_edition', 'hu-online' );
	delete_option( 'oy_1114d_rev' );
	oy_migrate_1114d();
	delete_option( 'oy_1114d_rev' );
	oy_migrate_1114d();
	update_option( 'oy_edition', 'fort-myers' );
	$ab = (string) get_post_field( 'post_content', $abid );
	ok( str_starts_with( $ab, '<div class="oj-path">' ) && 1 === substr_count( $ab, 'oj-path' ) && str_contains( $ab, "A kezdetek</h3>\n[oy_figures photos=\"about-gym-class,outdoor-group-bands\"]\n<p>Gyerekkor.</p>" ) && str_contains( $ab, "Amikor jött a jóga</h3>\n[oy_figures photos=\"about-rock-warrior,about-meadow-stretch\"]" ) && str_contains( $ab, "<h2>A matracon túl</h2>\n[oy_figure photo=\"journal-15\" class=\"oj-figure--wide\"]" ) && ! str_contains( $ab, 'korall-stretching-circuit' ) && 3 === substr_count( $ab, '[oy_figures' ), 'About: the timeline first, the photos under „A kezdetek”, „Amikor jött a jóga” and „A matracon túl”, once („rólamot még kicsit módosítsuk sorrendben”)' );
	ok( 1 === substr_count( $ab, 'oj-trainings' ) && str_contains( $ab, "<div class=\"oj-trainings\">\n\n[oy_figure photo=\"olivia-side-plank-festival\"]\n\n[oy_fitmummy]\n\n<p>A 2023-as képzés.</p>\n\n<p>2026-ban pedig kismamák.</p>\n\n</div>" ) && ! str_contains( $ab, 'oj-float--left' ), '… the trainings in two columns: her photo over the 2023 training, the Fitmummy card over the 2026 one („ne legyenek üres helyek, legyen szépen eloszlatva”)' );
	ok( str_contains( $ab, "<h3>Ahol eddig tanítottam</h3>\n[oy_figure photo=\"park-class-seated\" class=\"oj-figure--wide\"]\n<p>Helyek.</p>" ) && 1 === substr_count( $ab, 'park-class-seated' ), '… „Ahol eddig tanítottam” gets her festival photo, wide, once' );
	$prid = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Bejelentkezés és árak', 'post_name' => 'orarend-es-arak', 'post_content' => "<h2>Csoportos</h2>\n[oy_schedule]\n<p>Kérlek, foglalj előre, hogy időben megkapd a linket. Az órák legalább 3 fővel indulnak.</p>\n<h2>Jó tudni</h2>\n<h3>Amire szükséged lesz</h3>\n<ul>\n<li>Szőnyeg</li>\n</ul>\n<p><strong>Bérlet:</strong> 8 hétig.</p>\n<p><strong>Lemondás:</strong> 12 óra.</p>" ) );
	$clid = get_page_by_path( 'online-jogaorak' ) ? 0 : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Online órák', 'post_name' => 'online-jogaorak', 'post_content' => '<span class="oj-guide__text">Fél óra. Egy hosszú nap végén is belefér.</span>' ) );
	$lnid = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Link teszt', 'post_content' => '<p><a href="' . home_url( '/orarend-es-arak/' ) . '">árak</a>, <a href="' . home_url( '/online-jogaorak/hatha-flow/' ) . '">óra</a>, <a href="/online-jogaorak/">órák</a>, a szóban: online-jogaorak/</p>' ) );
	update_option( 'oy_edition', 'hu-online' );
	delete_option( 'oy_1114d_rev' );
	oy_migrate_1114d();
	delete_option( 'oy_1114d_rev' );
	oy_migrate_1114d();
	update_option( 'oy_edition', 'fort-myers' );
	$prc = (string) get_post_field( 'post_content', $prid );
	ok( 'bejelentkezes-es-arak' === get_post_field( 'post_name', $prid ) && ( ! $clid || 'online-orak' === get_post_field( 'post_name', $clid ) ), 'addresses: /orarend-es-arak/ → /bejelentkezes-es-arak/, /online-jogaorak/ → /online-orak/ („maradt az aloldal neve”)' );
	ok( ! str_contains( $prc, 'foglalj előre' ) && ! str_contains( $prc, 'Bérlet:' ) && str_contains( $prc, "<h3>Amire szükséged lesz</h3>\n[oy_faq_answer q=\"Mit kell előkészítenem\"]\n<p><strong>Lemondás:</strong>" ) && 1 === substr_count( $prc, 'oy_faq_answer' ), '… on the prices page: the note under the timetable out (it is in the chips), no pass paragraph, the kit as the FAQ answer, once' );
	ok( ! $clid || str_contains( (string) get_post_field( 'post_content', $clid ), 'Egy hosszú nap végén vagy a terápiádhoz kiegészítésként.' ), '… the relaxation box: „Egy hosszú nap végén vagy a terápiádhoz kiegészítésként.”' );
	$lnc = (string) get_post_field( 'post_content', $lnid );
	ok( str_contains( $lnc, home_url( '/bejelentkezes-es-arak/' ) ) && str_contains( $lnc, home_url( '/online-orak/hatha-flow/' ) ) && str_contains( $lnc, 'href="/online-orak/"' ) && str_contains( $lnc, 'a szóban: online-jogaorak/' ), '… the links to them on the site follow (only links, not the words)' );
	wp_delete_post( $prid, true );
	wp_delete_post( $lnid, true );
	if ( $clid ) {
		wp_delete_post( $clid, true );
	}
	update_option( 'oy_edition', 'hu-online' );
	ok( 'bejelentkezes-es-arak' === oy_page_slug( 'schedule-pricing' ) && 'online-orak' === oy_page_slug( 'yoga-classes' ) && array( 'page', 'schedule-pricing' ) === OY_ONLINE_MOVED['orarend-es-arak'] && array( 'page', 'yoga-classes' ) === OY_ONLINE_MOVED['online-jogaorak'], '… the theme uses the new addresses, the old ones redirect' );
	update_option( 'oy_edition', 'fort-myers' );
	update_option( 'oy_edition', 'hu-online' );
	$tr = apply_filters( 'the_content', "<div class=\"oj-trainings\">\n\n[oy_figure photo=\"olivia-side-plank-festival\"]\n\n[oy_fitmummy]\n\n<p>A.</p>\n\n<p>B.</p>\n\n</div>" );
	update_option( 'oy_edition', 'fort-myers' );
	ok( str_contains( $tr, '<figure class="oj-figure ' ) && str_contains( $tr, '<figure class="credential' ) && ! preg_match( '~<p>\s*<figure|<br\s*/?>\s*<figure|</figure>\s*<br~', $tr ), '… the two pictures render as figures, not inside paragraphs' );
	$row = '[oy_figures photos="about-painting-embrace,about-painting-mask,about-painting-birds,about-sunset-river,about-henna-arm" class="oj-duo--row"]';
	ok( 1 === substr_count( $ab, $row ) && str_contains( $ab, "<p>Titok.</p></div>\n" . $row . "\n<p>[oy_booking_link" ), '… and „A matracon túl” ends with a row of five smaller photos in her order, after the little secret, before the button, once („a szöveg végére meg kisebben ezek a képek jöhetnek”)' );
	$row4 = '[oy_figures photos="about-painting-embrace,about-painting-birds,about-painting-mask,about-sunset-river" class="oj-duo--row"]';
	wp_update_post( array( 'ID' => $abid, 'post_content' => str_replace( $row, $row4, $ab ) ) );
	update_option( 'oy_edition', 'hu-online' );
	delete_option( 'oy_1114d_rev' );
	oy_migrate_1114d();
	update_option( 'oy_edition', 'fort-myers' );
	$ab4 = (string) get_post_field( 'post_content', $abid );
	ok( 1 === substr_count( $ab4, $row ) && ! str_contains( $ab4, $row4 ), '… the row that went out with four photos gets her henna as the fifth, in her order' );
	update_option( 'oy_edition', 'hu-online' );
	$rh = do_shortcode( $row );
	update_option( 'oy_edition', 'fort-myers' );
	ok( str_contains( $rh, '<div class="oj-duo oj-duo--row oj-duo--n5">' ) && 5 === substr_count( $rh, '<figure' ) && str_contains( $rh, 'naplementében' ), '… the row is the photo grid with its own class, with Hungarian alt texts' );
	wp_update_post( array( 'ID' => $abid, 'post_content' => $ab_was ) );
	$ij2 = json_decode( (string) file_get_contents( get_template_directory() . '/assets/img/images.json' ), true );
	ok( 9 === count( array_filter( array( 'about-gym-class', 'about-rock-warrior', 'about-meadow-stretch', 'article-fish-pose', 'about-painting-embrace', 'about-painting-birds', 'about-painting-mask', 'about-sunset-river', 'about-henna-arm' ), fn( $k ) => isset( $ij2[ $k ]['hu']['alt'] ) && is_file( get_template_directory() . '/assets/img/' . $k . '-600.jpg' ) && is_file( get_template_directory() . '/assets/img/' . $k . '-1200.jpg' ) ) ), '… her new photos ship with the theme, with Hungarian alt texts' );
	$hcj = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	$exc = array_map( fn( $c ) => (string) ( $c['excerpt'] ?? '' ), $hcj['classes'] );
	ok( str_ends_with( $exc['hatha-flow'], 'egy kis jógafilozófiával fűszerezve.' ) && ! str_contains( $exc['hatha-flow'], 'Kezdőket' ) && str_contains( $exc['egyeni-online-joga'], 'kezdőként tanulnál, gyorsabban fejlődnél vagy a stresszből keresel kiutat. Kezdőket is szeretettel várok.' ) && str_contains( $exc['kismamatorna'], 'jóga és relaxáció kombinációja a trimeszteredhez' ) && str_contains( $exc['stretching'], 'online dinamikus nyújtás és mobilizáció' ) && ! str_contains( $exc['relaxacio-legzes'], 'kíméletes' ) && 5 === count( array_filter( $hcj['classes'], fn( $c ) => ! empty( $c['_excerpt_prev'] ) ) ), 'class cards: her new short texts (philosophy, beginners to one-to-one, dynamic stretching, no gentle stretching), only where the old text is still there' );
	ok( ! str_contains( (string) wp_json_encode( array( $hcj['pages']['classes']['content'], $hcj['classes']['hatha-flow']['content'] ), JSON_UNESCAPED_UNICODE ), 'tudok segíteni a pózokban' ) && in_array( array( 'látlak, és tudok segíteni a pózokban.', 'látlak, és jobban tudlak korrigálni és segíteni.' ), $hcj['pages']['classes']['_replace'], true ), '… „jobban tudlak korrigálni és segíteni” instead of „tudok segíteni a pózokban”' );
	ok( str_contains( (string) $hcj['classes']['relaxacio-legzes']['content'], 'És oda-vissza működik: az idegrendszered állapota meglátszik a légzéseden' ) && str_contains( (string) $hcj['classes']['relaxacio-legzes']['content'], 'a hőérzetedre, a hangulatodra, a tempódra és a kitartásodra' ) && 1 === count( array_filter( (array) $hcj['classes']['relaxacio-legzes']['_replace'], fn( $r ) => str_starts_with( (string) $r[0], '<p>A légzés az egyetlen' ) ) ), 'relaxation: „Miért a légzés?” says it works both ways – calm or energy, warmth, mood, pace, stamina („írd bele szépen megfogalmazva”)' );
	ok( str_contains( (string) file_get_contents( get_template_directory() . '/footer.php' ), "\$link( 'schedule-pricing', oy_schedule_label() )" ), '… the footer link says „Bejelentkezés és árak” too („ezt is írjuk át bejelentkezés és árakra”)' );
	$fmid = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => '„Te foglalkozol mással is, vagy csak a jógával?”', 'post_name' => 'foglalkozol-massal-is', 'post_content' => '<p>Legnagyobb meglepetésemre…</p>' ) );
	update_option( 'oy_edition', 'hu-online' );
	delete_option( 'oy_1114d_rev' );
	oy_migrate_1114d();
	delete_option( 'oy_1114d_rev' );
	oy_migrate_1114d();
	update_option( 'oy_edition', 'fort-myers' );
	$fmp = get_post( $fmid );
	ok( 'Törődni magaddal nem luxus, hanem példamutatás' === $fmp->post_title && str_contains( $fmp->post_content, 'A legtöbb mai népbetegség nem ott kezdődik, ahol fáj' ) && str_ends_with( trim( $fmp->post_content ), '<p><strong>Legyen több olyan gondolat, amiben jó lakni!</strong></p>' ) && ! str_contains( $fmp->post_content, 'boldog új évet' ) && 'torodni-magaddal-nem-luxus' === $fmp->post_name && has_post_thumbnail( $fmid ), 'journal: „Foglalkozol mással is?” becomes her post – her title, „Legyen több olyan gondolat…” at the end, the fish pose photo, the same address' );
	ok( 1 === substr_count( $fmp->post_content, '<ul class="oj-causes">' ) && 8 === substr_count( $fmp->post_content, '<span class="oj-causes__why">' ) && str_contains( $fmp->post_content, '<ol class="oj-chain"><li><span>Gondolat</span></li><li><span>Idegrendszer</span></li><li><span>Hormonrendszer</span></li><li><span>Immunválasz</span></li></ol>' ) && ! preg_match( '#\x{27A1}|\x{1F64F}|<blockquote#u', $fmp->post_content ) && str_contains( $fmp->post_content, 'talpreflexológiával kezdtem.)' ), '… its address follows the title and the emoji give way to the site\'s own cards and chain („itt is javítsd az url slugot és az emojik helyett legyen az oldal stílusához illeszkedő design”)' );
	wp_delete_post( $fmid, true );
	eq( oy_arrow_marks( '<ul>' . "\n" . '<li><strong>A</strong> ➡️ b</li>' . "\n" . '<li><strong>C</strong>➡ d</li>' . "\n" . '</ul>' . "\n" . '<p>Egy ➡️ jó mondat.</p><blockquote><p>x ➡️ y ➡️ z</p></blockquote><p>(Masszázzsal kezdtem 🙏)</p>' ), '<ul class="oj-causes">' . "\n" . '<li><span class="oj-causes__name"><strong>A</strong></span><span class="oj-causes__why">b</span></li>' . "\n" . '<li><span class="oj-causes__name"><strong>C</strong></span><span class="oj-causes__why">d</span></li>' . "\n" . '</ul>' . "\n" . '<p>Egy ➡️ jó mondat.</p><ol class="oj-chain"><li><span>X</span></li><li><span>Y</span></li><li><span>Z</span></li></ol><p>(Masszázzsal kezdtem.)</p>', 'the arrows: a list of „a ➡️ b” becomes cards, a line of two or more arrows a chain, one arrow in a sentence stays, the hands go' );
	$hcj2 = $hcj;
	ok( isset( $hcj2['posts']['torodni-magaddal-nem-luxus'] ) && ! isset( $hcj2['posts']['foglalkozol-massal-is'] ) && ! preg_match( '#\x{27A1}|\x{1F64F}#u', (string) $hcj2['posts']['torodni-magaddal-nem-luxus']['content'] ) && 'torodni-magaddal-nem-luxus' === OY_ONLINE_POST_MOVED['foglalkozol-massal-is'] && 'torodni-magaddal-nem-luxus' === OY_ONLINE_POST_SLUGS['do-you-do-anything-besides-yoga'], '… on a new site too, and both old addresses redirect to the new one in one step' );
	$hdr = (string) file_get_contents( get_template_directory() . '/header.php' );
	ok( str_contains( $hdr, "oy_online_only() ? '002E2C' : '2B5036'" ) && str_contains( $hdr, "oy_online_only() ? 'E63462' : 'EE3F9A'" ), 'the favicon: Evergreen with a Magenta Bloom circle like the logo on the online site, the studio site keeps its own („favicont is igazítsd a jelenlegi színekhez”)' );
	$ocss2 = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $ocss2, ':root { --sandy: #F7934C; --tangerine: #FFAC81; }' ) && str_contains( $ocss2, '.oj-hero { background: var(--sun); }' ) && str_contains( $ocss2, '.oj-hero .oj-trio .oj-breath--w1::before { background: var(--paper); }' ) && str_contains( $ocss2, '.oj-hero .oj-trio .oj-breath--w2::before { background: var(--pink); }' ) && str_contains( $ocss2, '.oj-hero .oj-trio .oj-breath--w3::before { background: var(--tangerine); }' ), 'the hero: Bright Gold, the words on Platinum, Magenta Bloom and Tangerine Dream („háttér egésze legyen ffdf22 színű, jóga legyen f0edee színű hátterű, kismamatorna e63462 és a mobilizáció ffac81”)' );
	update_option( 'oy_edition', 'hu-online' );
	$heads = array();
	foreach ( array( 'relaxacio-legzes', 'egyeni-online-joga', 'hatha-flow', 'kismamatorna' ) as $hs ) {
		preg_match( '/page-head--([a-z]+)/', oy_page_head( 'X', '', array(), 'c' . $hs ), $hm );
		$heads[ $hs ] = $hm[1] ?? '';
	}
	update_option( 'oy_edition', 'fort-myers' );
	eq( $heads, array( 'relaxacio-legzes' => 'cream', 'egyeni-online-joga' => 'one', 'hatha-flow' => 'flow', 'kismamatorna' => 'pre' ), 'the class page heads in each class\'s own colour: relaxation light yellow, one-to-one Tangerine Dream, group flow Evergreen, prenatal Magenta Bloom („az azonos témák legyenek azonos színűek”)' );
	update_option( 'oy_edition', 'hu-online' );
	$hues = array_map( 'oy_class_hue', array( 'hatha-flow', 'kismamatorna', 'egyeni-online-joga', 'stretching', 'relaxacio-legzes' ) );
	ob_start();
	get_template_part( 'template-parts/front-online' );
	$fo = (string) ob_get_clean();
	preg_match( '/page-head--([a-z]+)/', oy_page_head( 'X', '', array(), 'contact' ), $hc );
	preg_match( '/page-head--([a-z]+)/', oy_page_head( 'X', '', array(), 'faq' ), $hf );
	update_option( 'oy_edition', 'fort-myers' );
	eq( $hues, array( 'flow', 'pre', 'one', 'mob', 'rel' ), 'one colour per class on the online site („csoportos óra legyen a zöldünk fehér betűvel, kismamatorna magenta, egyéni online jóga tangerine, stretching … sötétzöld”)' );
	ok( str_contains( $fo, 'way way--flow' ) && str_contains( $fo, 'way way--pre' ) && str_contains( $fo, 'way way--one' ) && str_contains( $fo, 'way way--mob' ) && str_contains( $fo, 'way way--rel' ) && ( ! str_contains( $fo, 'way--photo' ) || str_contains( $fo, '<span class="way__pic">' ) ), '… the home cards wear them, with the class photo and the wavy edge of the page heads when there is one („ezeket a boxokat csináld meg olyasmi stílusban mint ezek”)' );
	eq( array( $hc[1] ?? '', $hf[1] ?? '' ), array( 'sun', 'cream' ), 'contact on Bright Gold, FAQ on the light yellow („itt is legyen a sárgánk”, „krémszínű vagy halvány sárga”)' );
	ok( 'gyakori-kerdesek' === OY_ONLINE_SLUGS['faq'] && array( 'page', 'faq' ) === OY_ONLINE_MOVED['gyik'] && 'csoportos-online-flow-joga' === OY_ONLINE_CLASS_PATHS['hatha-flow'] && 'online-kismamatorna' === OY_ONLINE_CLASS_PATHS['kismamatorna'] && 'online-stretching-es-mobilizacio' === OY_ONLINE_CLASS_PATHS['stretching'] && 'relaxacio-es-legzes' === OY_ONLINE_CLASS_PATHS['relaxacio-legzes'] && has_filter( 'post_type_link' ) && has_filter( 'request' ), 'the addresses follow the titles: FAQ and the four class pages (the classes keep their own name inside, the old addresses redirect) („aloldal urleket ellenőrizd mindenhol”)' );
	ok( str_contains( $fo, 'data-oyp="home-hero"' ) && ! preg_match( '/hero__photo">[^<]*<img[^>]*data-oyp="olivia-golden-backbend"/', $fo ), 'the hero photo has its own key in the page editor, apart from the group class photo („ide tehessek külön képet”)' );
	ok( isset( oy_images()['flow-group-lakeside-deck']['hu']['file'] ) && str_contains( (string) file_get_contents( get_template_directory() . '/inc/demo-import.php' ), "oy_import_image( 'flow-group-lakeside-deck' )" ) && str_contains( $ocss2, '.way--mob .way__pic img, .way--mob .way__pic .photo { object-position: 55% 116% !important;' ) && str_contains( $ocss2, '.price__each { font-size: .92rem; }' ), 'her lakeside deck photo for the group class everywhere, her head in the stretching card, the per person price as big as the per session tag' );
	ok( str_contains( $ocss2, '.entry ol.oj-flow--wave > li:nth-child(n) { --c: var(--sun); --s: var(--card); }' ) && str_contains( $ocss2, "stroke='%23002E2C' stroke-opacity='.55'" ) && str_contains( $ocss2, '.entry .oj-lines--lilac { --tone: var(--sun); --soft: var(--sun-soft); }' ), 'the flow wave in two colours only, the breath box yellow („jó hullám csak ne legyen ennyire színes”, „ez legyen sárga”)' );
	ok( str_contains( $ocss2, '.oj-price--solo { --bg: var(--sun-soft); --edge: var(--sun); }' ) && str_contains( $ocss2, '.price--lilac, .price--paper { --tone: var(--sun-soft);' ) && str_contains( $ocss2, '.page-head--sage { --tone: var(--orchid); }' ), 'the prices yellow on every page, the pair price magenta, the old sage heads magenta („minden aloldalon az árak legyenek sárgák és ez a szín vagy magenta”)' );
	ok( preg_match( '/@media \(max-width: 759px\) \{\s*\.btn-row \.text-link,[^}]*\.site-footer nav li a, \.footer__bottom a \{ display: inline-flex; align-items: center; min-height: 44px; \}/', $ocss2 ) && str_contains( $ocss2, '.oys-private-box__list a { display: flex; align-items: center; min-height: 44px;' ), 'on a phone every link and button outside running text is at least 44px tall („nézd meg az összes gombot”)' );
	$sp_page = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true )['pages']['schedule-pricing'];
	ok( str_contains( $sp_page['content'], 'időpontot tudsz kérni, és hamarosan visszaírok. Az árakat lent találod.</p>' ) && ! str_contains( $sp_page['content'], 'kismamatornába beépül' ) && in_array( array( 'időpontot kérsz, és hamarosan visszaírok. Az árakat lent találod.', 'időpontot tudsz kérni, és hamarosan visszaírok. Az árakat lent találod.' ), $sp_page['_replace'], true ), 'prices page: the second paragraph out, the first says she can ask for a time („a második bekezdést szedjük ki … időpontot tudsz kérni”)' );
	update_option( 'oy_edition', 'hu-online' );
	$lt = array( oy_login_text( 'x', 'Get New Password', 'default' ), oy_login_text( 'x', 'Username or Email Address', 'default' ), oy_login_text( 'x', 'Get New Password', 'olivia-studio' ), oy_login_text( 'x', '<strong>Error:</strong> The email could not be sent. Your site may not be correctly configured.', 'default' ) );
	update_option( 'oy_edition', 'fort-myers' );
	ok( 'Új jelszót kérek' === $lt[0] && 'E-mail cím' === $lt[1] && 'x' === $lt[2] && str_starts_with( $lt[3], '<strong>Hoppá:</strong>' ) && has_filter( 'login_headerurl' ) && has_filter( 'retrieve_password_notification_email' ) && ! empty( has_filter( 'login_display_language_dropdown' ) ), 'the forgotten password screens in the site\'s look and voice, the way back to the account page, the reset email in the studio\'s look („kérj elfelejtett jelszót stb.”)' );
	eq( trim( oy_md( '<h2>Árak</h2><p>Egy <strong>óra</strong> <a href="/rolam/">Rólam</a></p><ul><li>egy</li><li>kettő</li></ul><nav><a href="/x/">menü</a></nav><button>Gomb</button>' ) ), "## Árak\n\nEgy **óra** [Rólam](" . home_url( '/rolam/' ) . ")\n\n- egy\n- kettő", 'pages as Markdown for the language models: headings, emphasis, links, lists; no menus or buttons' );
	update_option( 'oy_edition', 'hu-online' );
	oy_llms_flush();
	$llms = oy_llms_txt();
	$full = oy_llms_full();
	$robots = apply_filters( 'robots_txt', "User-agent: *\nDisallow: /wp-admin/\n", true );
	$lgraph = oy_seo_online_graph( array( array( '@type' => 'Person', '@id' => 'x#olivia' ), array( '@type' => 'Organization', '@id' => 'x#business', 'makesOffer' => array() ) ), home_url( '/' ) );
	$iu_on  = apply_filters( 'iu_llms_enabled', true );
	update_option( 'oy_edition', 'fort-myers' );
	$iu_us  = apply_filters( 'iu_llms_enabled', true );
	oy_llms_flush();
	ok( false === $iu_on && true === $iu_us, 'the parent theme\'s AI files stay off where the online site serves its own (the head links and robots groups came twice), and run on the US site' );
	ok( in_array( 'https://oliviajoga.hu/', $lgraph[0]['sameAs'], true ) && in_array( 'https://oliviajoga.hu/rolam', $lgraph[0]['sameAs'], true ) && in_array( 'https://oliviajoga.hu/', $lgraph[1]['sameAs'], true ), 'the schema ties the two sites to one person: oliviajoga.hu in Olívia\'s and the studio\'s sameAs („az AI-ok ajánlják Oliviát”)' );
	$sections = preg_split( '/^## .*$/m', $llms );
	$listed   = true;
	foreach ( array_slice( $sections, 1 ) as $sec ) {
		foreach ( array_filter( array_map( 'trim', explode( "\n", $sec ) ) ) as $line ) {
			$listed = $listed && (bool) preg_match( '/^- \[[^\]]+\]\([^)]+\)/', $line );
		}
	}
	ok( 1 === preg_match_all( '/^# /m', $llms ) && str_starts_with( $llms, '# ' ) && str_contains( $llms, "\n> " ) && $listed && str_contains( $llms, '## Online órák' ) && str_contains( $llms, "\n## Optional\n" ) && str_contains( $llms, 'online kismamatorna' ) && str_contains( $llms, 'online jóga' ) && str_contains( $llms, 'Yoga Alliance International' ) && str_contains( $llms, '/llms-full.txt' ) && ! str_contains( $llms, '?p=' ) && strlen( $llms ) < 12000, 'llms.txt as llmstxt.org describes it: one H1, a summary in a quote, facts without headings (with the main Hungarian searches), then H2 sections of links only, the secondary ones under Optional; small enough for a model\'s context' );
	ok( str_contains( $full, '# Teljes tartalom' ) && strlen( $full ) > strlen( $llms ), '… and llms-full.txt with the text of every class, page, question and post' );
	ok( str_contains( $llms, 'elsődleges, aktuális oldala' ) && str_contains( $llms, 'más foglalási rendszert nem használ' ) && str_contains( $llms, 'Budai Perinatális Központ csapatában is tanított; ma csak online tanít' ) && ! preg_match( '/zenamu/i', $full ), 'Áron 25 Nov: the online site is her main one (booking only here), the Budai Perinatális Központ in the past tense' );
	ok( str_contains( $robots, 'User-agent: OAI-SearchBot' ) && str_contains( $robots, 'User-agent: GPTBot' ) && str_contains( $robots, 'User-agent: ClaudeBot' ) && str_contains( $robots, 'User-agent: Claude-SearchBot' ) && str_contains( $robots, 'User-agent: Google-Extended' ) && str_contains( $robots, 'User-agent: PerplexityBot' ) && ! str_contains( $robots, 'anthropic-ai' ) && str_contains( $robots, '/llms.txt' ), 'robots.txt lets the AI crawlers in by name (OpenAI, Anthropic, Google, Perplexity …) and points to llms.txt' );
	ok( 'Jógaoktató, pre- és postnatális tréner' === $lgraph[0]['jobTitle'] && 3 === count( $lgraph[0]['hasCredential'] ) && isset( $lgraph[1]['hasOfferCatalog'] ) && ! isset( $lgraph[1]['makesOffer'] ), 'structured data in Hungarian: her real qualifications, the classes as a catalogue of services' );
	ok( (bool) preg_match( '/^[a-f0-9]{32}$/', oy_indexnow_key() ) && false === oy_indexnow_send( array( home_url( '/' ) ) ) && has_action( 'oy_indexnow_all' ), 'IndexNow: the site has its own key; a local or test copy never announces itself' );
	update_option( 'oy_edition', 'hu-online' );
	$icon  = get_site_icon_url( 32 );
	$thx   = oy_thanks();
	update_option( 'oy_edition', 'fort-myers' );
	ok( str_ends_with( $icon, '/assets/img/favicon-online-32.png' ) && is_file( get_template_directory() . '/assets/img/og-online.jpg' ) && is_file( get_template_directory() . '/assets/img/apple-touch-icon-online-clear.png' ), 'the online site has real icon files (not WordPress\'s logo at /favicon.ico) and a 1200×630 share picture' );
	$was = get_current_user_id();
	wp_set_current_user( 0 );
	$eps = apply_filters( 'rest_endpoints', array( '/wp/v2/users' => array(), '/wp/v2/users/(?P<id>[\d]+)' => array(), '/wp/v2/pages' => array() ) );
	wp_set_current_user( $was );
	ok( array( '/wp/v2/pages' ) === array_keys( $eps ), 'the REST user list is not public (it showed the login names)' );
	ok( str_contains( $thx, 'Amíg vársz' ) && str_contains( $thx, 'Vissza a főoldalra' ) && function_exists( 'oy_migrate_1116' ), 'a thank-you page after a call-back request or a message („nincs köszönő oldal”)' );
	update_option( 'oy_edition', 'hu-online' );
	$_GET['t'] = 'visszahivas';
	$thx2      = oy_thanks();
	unset( $_GET['t'] );
	ob_start();
	oy_consent_head();
	$gah = ob_get_clean();
	ob_start();
	oy_consent_bar();
	$gab = ob_get_clean();
	$gaf = oy_consent_footer_link();
	$ga_on = oy_ga4_id();
	$priv_was  = get_option( 'wp_page_for_privacy_policy' );
	$priv_id   = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Adatvédelem (teszt)', 'post_name' => 'adatvedelem-teszt' ) );
	update_option( 'wp_page_for_privacy_policy', $priv_id );
	wp_update_post( array( 'ID' => $priv_id, 'post_content' => "<p>Olívia saját bekezdése.</p>\n<h2>Sütik</h2>\n<p>Az oldal csak a működéséhez szükséges sütiket használja (például hogy bejelentkezve maradj a fiókodban). Reklám- vagy követő sütit nem használunk.</p>\n<h2>Kik férnek hozzá?</h2>\n<p>Az oktató, valamint azok a szolgáltatók, akik nélkül az oldal nem működne: a weboldal üzemeltetője és tárhelye (HelloProVision), a Stripe (fizetés), az Intuit QuickBooks (könyvelés) és a LiveKit (élő videó). Adatot nem adunk el, és reklámcélra nem adunk át senkinek.</p>\n<h2>A jogaid</h2>" ) );
	$ga_rev = get_option( 'oy_ga4_rev' );
	delete_option( 'oy_ga4_rev' );
	$galog = oy_migrate_ga4();
	$galog2 = oy_migrate_ga4();
	$gapriv = get_post( $priv_id )->post_content;
	wp_delete_post( $priv_id, true );
	update_option( 'wp_page_for_privacy_policy', $priv_was );
	false === $ga_rev ? delete_option( 'oy_ga4_rev' ) : update_option( 'oy_ga4_rev', $ga_rev );
	// shorter titles in the search results for the 8 long article titles (CRM task 186228556, 19 Nov); hers stay
	$tdata  = json_decode( (string) file_get_contents( oy_content_file() ), true );
	$tlong  = array_filter( (array) $tdata['posts'], fn( $p ) => ! empty( $p['seo_title'] ) );
	$t_zene = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Zene a jóga órán: te hogy szereted?', 'post_name' => 'zene-a-jogaoran' ) );
	$t_own  = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Ászana', 'post_name' => 'a-joga-8-aga-aszana' ) );
	update_post_meta( $t_own, 'oy_seo_title', 'Olívia saját címe' );
	$t_rev = get_option( 'oy_titles_rev' );
	delete_option( 'oy_titles_rev' );
	$tlog  = oy_migrate_titles_1119();
	$tlog2 = oy_migrate_titles_1119();
	$t_m1  = get_post_meta( $t_zene, 'oy_seo_title', true );
	$t_m2  = get_post_meta( $t_own, 'oy_seo_title', true );
	wp_delete_post( $t_zene, true );
	wp_delete_post( $t_own, true );
	false === $t_rev ? delete_option( 'oy_titles_rev' ) : update_option( 'oy_titles_rev', $t_rev );
	ok( count( $tlong ) >= 8 && ! array_filter( $tlong, fn( $p ) => mb_strlen( $p['seo_title'] ) > 60 ) && 'Zene a jóga órán: te hogy szereted? | Olívia Jóga' === $t_m1 && 'Olívia saját címe' === $t_m2 && $tlog && ! $tlog2, 'the long article titles get a search title of at most 60 characters, once; a title she set herself stays' );
	update_option( 'oy_edition', 'fort-myers' );
	$ga_other = oy_ga4_id();
	ok( 'G-WM1P5R67VJ' === $ga_on && '' === $ga_other, 'GA4 only where it was set up: the online site\'s measurement ID, nothing on the other editions' );
	ok( str_contains( $gah, "gtag('consent', 'default', { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied'" ) && str_contains( $gah, '"G-WM1P5R67VJ"' ) && ! preg_match( '~<script[^>]+src=["\']https://www\.googletagmanager\.com~', $gah ) && str_contains( $gah, 'if (/^(all|stats|granted)$/.test(c)) { w.oyLoadGa(); }' ) && ! str_contains( $gah, 'ad_storage: \'granted\'' ) && str_contains( $gah, 'px = ""' ), 'Google Analytics only after a yes: Consent Mode v2 all denied by default, gtag.js not loaded until the visitor accepts, and a yes is for measuring only, never ads („sütibannerrel – hozzájárulás után töltődjön”)' );
	ok( str_contains( $gab, 'id="oy-consent"' ) && str_contains( $gab, '>Elfogadom</button>' ) && str_contains( $gab, '>Csak a szükségesek</button>' ) && str_contains( $gab, 'Adatkezelési tájékoztató</a>' ) && str_contains( $gab, "d.cookie = 'oy_consent=' + v" ) && ! str_contains( $gab, 'Beállítások</button>' ) && ! str_contains( $gab, 'Meta' ) && str_contains( $gaf, 'href="#cookie-settings">Sütibeállítások</a>' ), '… the cookie bar in Hungarian, as easy to say no as yes, and „Sütibeállítások” in the footer opens it again' );
	ok( str_contains( $thx2, 'gtag("event","generate_lead",{lead_type:"visszahivas"})' ) && str_contains( $thx2, 'event:"generate_lead"' ), '… the thank-you page counts a lead in GA4 („a köszönőoldal mérési eseménye maradjon”)' );
	ok( str_contains( $gapriv, 'Olívia saját bekezdése.' ) && str_contains( $gapriv, 'a Google Analytics (Google Ireland Limited) is méri' ) && str_contains( $gapriv, '<a href="#cookie-settings">Sütibeállítások</a>' ) && str_contains( $gapriv, 'ha hozzájárulsz, a Google Analytics (az oldal látogatottságának mérése)' ) && ! str_contains( $gapriv, 'Reklám- vagy követő sütit nem használunk' ) && 1 === count( $galog ) && array() === $galog2, '… and the privacy page tells about it: only its two paragraphs change, the rest of the page stays as Olívia left it' );
	update_option( 'oy_edition', 'hu-online' );
	update_option( 'oy_meta_pixel', '1234567890123456' );
	ob_start();
	oy_consent_head();
	$pxh = ob_get_clean();
	ob_start();
	oy_consent_bar();
	$pxb = ob_get_clean();
	$pxp = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Adatvédelem (pixel teszt)', 'post_name' => 'adatvedelem-pixel-teszt', 'post_content' => $gapriv ) );
	$px_was = get_option( 'wp_page_for_privacy_policy' );
	update_option( 'wp_page_for_privacy_policy', $pxp );
	$GLOBALS['post'] = get_post( $pxp );
	setup_postdata( $GLOBALS['post'] );
	$pxc = apply_filters( 'the_content', $gapriv );
	update_option( 'oy_meta_pixel', '' );
	$pxc0 = apply_filters( 'the_content', $gapriv );
	wp_reset_postdata();
	wp_delete_post( $pxp, true );
	update_option( 'wp_page_for_privacy_policy', $px_was );
	update_option( 'oy_edition', 'fort-myers' );
	$px_reg = get_registered_settings();
	ok( str_contains( $pxh, 'px = "1234567890123456"' ) && str_contains( $pxh, 'if (/^(all|ads)$/.test(c)) { w.oyLoadPixel(); }' ) && ! preg_match( '~<script[^>]+src=["\']https://connect\.facebook\.net~', $pxh ) && isset( $px_reg['oy_meta_pixel'] ) && ! empty( $px_reg['oy_meta_pixel']['show_in_rest'] ), 'Meta Pixel („csinálj meta pixelt Oliviának”): set by its ID through the REST settings; fbevents.js only after a yes to marketing – a statistics-only yes of before is never taken for one' );
	ok( str_contains( $pxb, 'name="oy-stats"' ) && str_contains( $pxb, 'name="oy-ads"' ) && str_contains( $pxb, '>Beállítások</button>' ) && str_contains( $pxb, 'a Meta (Facebook, Instagram) pedig azt, hogy mit érnek el a hirdetéseink' ) && str_contains( $pxb, '(px ? /^(all|stats|ads|denied)$/ : /^(all|stats|ads|denied|granted)$/)' ), '… the bar then names both, and „Beállítások” lets the visitor say yes to statistics and marketing one by one' );
	ok( str_contains( $pxc, 'Meta Pixel (Meta Platforms Ireland Limited)' ) && str_contains( $pxc, 'és a Meta (a hirdetéseink mérése)' ) && ! str_contains( $pxc, 'Reklámsütit nem használunk' ) && ! str_contains( $pxc0, 'Meta Pixel' ) && str_contains( $pxc0, 'Reklámsütit nem használunk' ) && str_contains( $thx2, 'fbq("track","Lead"' ), '… the privacy page tells about Meta only while the pixel is on, and the thank-you page sends a Lead to Meta' );
	$ft16 = (string) file_get_contents( get_template_directory() . '/footer.php' );
	$js16 = (string) file_get_contents( get_template_directory() . '/assets/site.js' );
	$oc17 = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $ft16, '<nav class="tabbar" aria-label="Gyors menü" data-action-bar data-tabbar>' ) && str_contains( $ft16, "array( oy_book_url(), 'calendar', 'Foglalás', 'book' === \$oy_here, true )" ) && str_contains( $ft16, 'class="tabbar__item tabbar__menu" type="button" aria-expanded="false" aria-controls="drawer" data-nav-toggle' ) && str_contains( $js16, "document.querySelectorAll('[data-nav-toggle]')" ) && str_contains( $oc17, '.site-header .nav-toggle, .site-header .header-cta { display: none; }' ) && str_contains( $oc17, '.tabbar__item--main { margin-top: -26px; }' ), 'on a phone the online site works like an app: only the logo on top, one bar at the bottom – Órák · Foglalás (raised) · Fiók · Menü, the menu opens and closes from there (Áron: „App-szerű legyen”)' );
	$fe2  = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/class-frontend.php' );
	$oc18 = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $fe2, '<div class="oys-account__hello"><div class="oys-account__me"><a class="oys-avatar"' ) && str_contains( $fe2, "self::avatar_html( \$user_id ) . '</a><h2>'" ) && ! str_contains( $fe2, "'</a></nav><div class=\"oys-account__body\">'" ) && str_contains( (string) file_get_contents( get_template_directory() . '/page.php' ), "'account' === \$studio && is_user_logged_in()" ) && str_contains( $oc18, '.entry .oys-account__nav { display: flex; flex-wrap: wrap; justify-content: center; gap: .3rem;' ) && str_contains( $oc18, '.entry .oys-card { border: 0; border-radius: 24px; background: #fff;' ) && ! preg_match( '/\.entry \.oys-[a-z_-]+[^{]*\{[^}]*box-shadow: \d+px \d+px 0 /', $oc18 ), 'the account in the site\'s look: a greeting card with „Kilépés” and the numbers, the tabs all in view (19 Nov: tiles on a phone), white rounded cards – no black frames or hard shadows in the booking screens (Áron: „Ez így csúnya nagyon … illeszkedjen mindenhez”)' );
	switch_to_locale( 'hu_HU' );
	$done_fmt = oys_date_format( 'l, F j \a\t g:i a' );
	restore_previous_locale();
	$fe = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/class-frontend.php' );
	ok( 'F j., l, G:i' === $done_fmt && str_contains( $fe, '<dl class="oys-done__ticket">' ) && str_contains( $fe, "'<span class=\"oys-done__badge\" aria-hidden=\"true\">' . oys_icon( 'check' )" ) && str_contains( (string) file_get_contents( get_template_directory() . '/page.php' ), "' layout--return'" ), 'after paying: a tick, the booking as a small ticket (class, when, where), the date in Hungarian („december 16., szerda, 18:30”, not „… at 18:30”), and no big head over it (Áron: „Nem tetszik”)' );
	$oc16 = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	$oc16 = substr( $oc16, (int) strpos( $oc16, 'Olívia, 16 November' ) );
	ok( str_contains( $oc16, '.oj-class-card--flow:hover, .oj-class-card--pre:hover, .oj-class-card--mob:hover' ) && str_contains( $oc16, '.oj-class-card:hover, .oj-class-card:focus-visible { color: var(--ink); }' ), 'Olívia, 16 November: the class cards keep their text colour on hover („ugyanolyan színű a felirat mint a háttér ha ráviszem a kurzort”)' );
	ok( false === apply_filters( 'wp_img_tag_add_auto_sizes', true ), '… pictures in the cards are chosen by our sizes, not „auto” (a wide photo cropped to 4:3 came out blurred: „kicsiben nagyon szétesett a kép minősége”)' );
	ok( str_contains( $oc16, '.entry ol.oj-flow--wave > li > .oj-flow__n { box-shadow: none !important; }' ) && str_contains( $oc16, 'top: 1.35rem; bottom: calc(-1rem - 1.35rem);' ), '… the wave runs on unbroken: the dots sit on it, and on a phone each piece goes from one dot\'s centre to the next („mobilon kicsit szakadozik a vonal”)' );
	ok( str_contains( $oc16, '.section--pale.oj-prenatal { background: var(--sun-soft); }' ) && str_contains( $oc16, '.oj-prenatal .oj-waved--soft > .oj-blob:not(.oj-brush) .oj-blob__front { fill: var(--tangerine); }' ), '… home, prenatal block: light yellow ground, Tangerine and light yellow behind the photo instead of green and yellow' );
	update_option( 'oy_edition', 'hu-online' );
	$cl_in  = '<h2 id="egyeni-orak">Egyéni online órák</h2><p>Csak rád figyelek.</p><ul><li>Kezdőknek</li></ul><p>Időpontot a fiókodban kérhetsz.</p><h2>Hogyan zajlik egy élő online óra?</h2><p>x</p>';
	$cl_out = oy_private_callout_html( $cl_in );
	$cl_off = oy_private_callout( $cl_in ); // not on the Online órák page: as it was
	update_option( 'oy_edition', 'fort-myers' );
	ok( str_contains( $cl_out, '<section class="oj-callout oj-callout--one" aria-labelledby="egyeni-orak"><h2 id="egyeni-orak">Egyéni online órák</h2><p>Csak rád figyelek.</p><ul class="oj-callout__list"><li>Kezdőknek</li></ul>' ) && str_contains( $cl_out, 'topic=egyeni-joga' ) && str_contains( $cl_out, '>Időpontot kérek</a>' ) && str_contains( $cl_out, 'Időpontot a fiókodban kérhetsz.</p><p class="btn-row oj-callout__cta">' ) && str_contains( $cl_out, '</section>' . "\n" . '<h2>Hogyan zajlik' ) && $cl_out === oy_private_callout_html( $cl_out ) && $cl_in === $cl_off && has_filter( 'the_content', 'oy_private_callout' ), '… the Online órák page: „Egyéni online órák” in a box of its own with „Időpontot kérek” („legyen szebben kiemelve és legyen cta”), her text untouched' );
	ok( str_contains( $ocss2, '.page-head--sandy { --tone: var(--sandy); }' ) && str_contains( $ocss2, '.page-head--forest { --tone: var(--forest); }' ) && str_contains( $ocss2, '.page-head--tangerine { --tone: var(--tangerine); }' ) && str_contains( $ocss2, '.page-head--forest h1, .page-head--forest .lead { color: #fff; }' ), '… on the Evergreen head the title and the text are white' );
	ok( str_contains( $ocss2, '.way--lilac { --tone: var(--lilac-soft); }' ) && str_contains( $ocss2, '.page-head--lilac { --tone: var(--lilac-soft); }' ) && ! str_contains( $ocss2, 'rgba(166, 235, 205' ), 'no mint anywhere: the old mint tone is Tangerine Dream, whole cards and heads its light peach („ezeket a kék háttereket hagyjuk el mindenhol, figyelj az új színekre”)' );
	ok( str_contains( $ocss2, '.oj-hero .hero__visual > .oj-blob:not(.oj-brush) .oj-blob__back { fill: var(--forest); }' ), 'the hero: the back wave behind the photo Evergreen („itt a hátsó hullám még legyen a zöld szín”)' );
	ok( str_contains( $ocss2, '.nav .sub-menu a:hover, .nav .sub-menu a:focus-visible { background: var(--sun); }' ), 'the classes dropdown: the line under the cursor in Bright Gold („legyen ugyanaz a sárga szín mint amit most küldtem a palettán”)' );
	ok( str_contains( (string) file_get_contents( get_template_directory() . '/template-parts/front-online.php' ), "oy_class_url( 'hatha-flow' ), 'group', 'tangerine', 'hatha-flow' )" ) && str_contains( $ocss2, '.way--tangerine { --tone: var(--tangerine); }' ) && str_contains( $ocss2, '.way--tangerine .way__art .wa-3 { fill: var(--sandy); }' ) && str_contains( $ocss2, '.section--pale.oj-prenatal { background: var(--sage-soft); }' ), 'the home page: the group flow card in Tangerine Dream, the prenatal section on the light sage („ez is legyen a tangerine dream színű a főoldalon”, „itt legyen valami semlegesebb, szebb színű háttér”)' );
	ok( str_contains( $ocss2, '.hatha__orb--moon span { color: var(--ink); transform: translateX(-8%); }' ), 'the moon of the home page: THA dark on the lit part, so it shows on Frozen Water („nem látszik a felirat”)' );
	ok( str_contains( $ocss2, '.oj-hero .hero__visual > .oj-blob:not(.oj-brush) .oj-blob__front { fill: var(--paper); }' ) && str_contains( $ocss2, '.oj-waved--soft > .oj-blob:not(.oj-brush) .oj-blob__front { fill: var(--forest); }' ) && str_contains( $ocss2, '.oj-brush .oj-blob__back { fill: var(--sun); }' ) && str_contains( $ocss2, '.session__time { background: var(--sun); }' ) && str_contains( $ocss2, 'body:has([data-action-bar]) .book-fab { display: none; }' ) && str_contains( $ocss2, '.drawer .sub-menu .current-menu-item > a { background: var(--sun);' ) && str_contains( $ocss2, '#intro .prose > p:not(.btn-row) { padding-right: 3.6rem; }' ), 'her long list: the waves in the palette, the hero\'s front wave Platinum, yellow time boxes, one booking button on a phone, yellow classes in the phone menu, About\'s text clear of the circles' );
	ok( str_contains( oy_flows( '<h2>Mi történik egy online flow jógaórán?</h2><p>Megérkezéssel kezdünk.<br>Aztán bemelegítünk.<br>Van, ami a légzéssel áramlik.<br>Az óra utolsó része lelassul.</p>' ), 'oj-flow--wave' ) && ! str_contains( oy_flows( '<h2>Hogyan működik?</h2><p>Egy.<br>Kettő.<br>Három.</p>' ), 'oj-flow--wave' ) && str_contains( $ocss2, '.entry ol.oj-flow--wave.oj-flow--n4 > li:nth-child(3) { --y: 26px; }' ), 'the flow class: its steps as a wave rising to the focus and down to the slow end, instead of a flow chart („folyamatábra helyett legyen valami kreatív hullám”)' );
	ok( str_contains( $ocss2, '.way__art .wa-3 { fill: var(--tangerine); opacity: 1; }' ) && str_contains( $ocss2, '.oj-fit__item::before, .oj-fit__item::after { display: none; }' ) && str_contains( $ocss2, '.section--pale.oj-prenatal .oj-modules li, .oj-modules:not(.oj-modules--why) li { background: #fff; }' ) && str_contains( $ocss2, '.oj-modules:not(.oj-modules--why) li:nth-child(3n) { --dot: var(--fern); }' ), 'the class cards\' circle in Tangerine Dream, the „who is it for” cards cleaner, the prenatal tiles in natural greens' );
	$ocss = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	$pal = substr( $ocss, (int) strpos( $ocss, '--forest: #002E2C;' ) - 40 );
	ok( str_contains( $pal, '--forest: #002E2C;' ) && str_contains( $pal, '--lilac-soft: #FFE2CC;' ) && str_contains( $pal, '--sun: #FFDF22;' ) && str_contains( $pal, '--pink: #E63462;' ) && str_contains( $pal, '--orchid: #DB2E5C;' ) && str_contains( $pal, '--paper: #F0EDEE;' ) && str_contains( $pal, '--sage-soft: #DEE5D3;' ) && ! preg_match( '/#D92B86|#9C6ADE|rgba\(217, 43, 134/i', substr( $ocss, 0, (int) strpos( $ocss, '--forest: #013220;' ) ) ) && str_contains( $ocss, ':root { --lilac: #FFAC81; --lilac-soft: #FFE2CC; --lilac-mark: #FFAC81; }' ) && ! preg_match( '/#(DAFFEF|EFFFF8|B9F0D8|A6EBCD)\b/i', substr( $ocss, (int) strpos( $ocss, '--forest: #002E2C;' ) ) ) && ! str_contains( $ocss, '.way--lilac { --tone: var(--lilac-mark); }' ), 'online site: her newest palette everywhere – Evergreen #002E2C, Platinum, Bright Gold, Magenta Bloom, Tangerine Dream, with the Frozen Water and light sage she kept („legyen ez az új paletta, ez alapján cserélj, de figyelj az előző szabályokra”)' );
	ok( str_contains( $ocss, '.oj-logo [fill="#D92B86"] { fill: var(--orchid); }' ) && str_contains( (string) file_get_contents( get_template_directory() . '/header.php' ), 'oy_theme_color()' ) && str_contains( (string) file_get_contents( get_template_directory() . '/functions.php' ), "oy_online_only() ? '#002E2C'" ), '… her logo and the browser colour too (the look\'s own colour when the studio chose one)' );
	ok( str_contains( $ocss, '.oj-fit__item { padding: 1.3rem 1.4rem 1.35rem; border-radius: 24px; background: linear-gradient(' ), 'home: the one-to-one block\'s four cards a little nicer („ezek legyenek kicsit szebbek”)' );
	ok( str_contains( $ocss, '.oj-area { --soft: var(--lilac-soft);' ) && str_contains( $ocss, '.entry .oj-area h3 a::after { content: ""; position: absolute; inset: 0;' ), 'About, „Amiben ma segítek”: new cards – pastel, a circle in the corner, the whole card a link („az elosztás jó, de a design legyen más”)' );
	ok( str_contains( $ocss, '.section--pale.oj-prenatal .oj-modules li { background: var(--sage-soft); }' ), 'Home: the prenatal module tiles are pastel green on the lilac section („Ezeknél lehet az a pasztell zöld szín”)' );
	$sj = (string) file_get_contents( get_template_directory() . '/assets/site.js' );
	ok( str_contains( $sj, "window.matchMedia('(max-width: 699px)')" ) && str_contains( $sj, "ul.classList.add('oj-modules--fold')" ) && str_contains( $oc2, '.oj-modules--fold li > span { display: none; }' ), 'the prenatal cards fold on a phone, a tap opens one („ezek legyenek lenyithatóak mert mobilon így túl hosszú lesz”)' );
	ok( preg_match( '/prefers-reduced-motion: no-preference\) \{[^@]*\.hatha__orb--sun \{[^}]*animation: oj-ha 12s/', $oc2 ) && str_contains( $oc2, '@keyframes oj-ha {' ) && str_contains( $oc2, '@keyframes oj-tha-fill {' ) && str_contains( $fr, '<span class="hatha__word" aria-hidden="true">Hatha</span>' ), 'Ha–Tha: the sun and the moon drift into one circle with HATHA across it, and part again („egyik átmegy a másikba és oda-vissza”); only with motion allowed' );
	$ft = (string) file_get_contents( get_template_directory() . '/footer.php' );
	ok( str_contains( $ft, '<a href="https://helloprovision.com/" target="_blank" rel="noopener">HelloProVision</a>' ) && ! str_contains( $ft, 'aronritok.com' ), 'footer: „Készítette: HelloProVision”, linked, in a new window (Áron, 19 November: „helloprovision csinálta a webet, a megszokott módon”)' );
	ok( str_contains( $ft, '<a href="<?php echo esc_url( $oy_l[1] ); ?>" target="_blank" rel="noopener">' ) && str_contains( $ft, "oy_page_link( 'privacy-policy' ) ); ?>\" target=\"_blank\" rel=\"noopener\">" ) && str_contains( (string) file_get_contents( get_template_directory() . '/inc/helpers.php' ), "add_action( 'wp_footer', 'oy_new_window_script', 99 );" ), 'the ÁSZF, impresszum and privacy links open in a new window, in the footer and in page texts (Olívia, 16 November)' );
	update_option( 'oy_edition', 'hu-online' );
	$cd = json_decode( (string) file_get_contents( oy_content_file() ), true );
	update_option( 'oy_edition', 'fort-myers' );
	ok( ! str_contains( (string) wp_json_encode( array( $cd['faqs'], $cd['pages'], $cd['classes'] ), JSON_UNESCAPED_UNICODE ), 'A képedet csak én látom' ), '… nowhere in the texts: live we can see each other, only the recording shows just Olívia' );
	$tid = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Kamera', 'post_name' => 'kamera-teszt', 'post_content' => 'Ha bekapcsolod, igen. A képedet csak én látom, a többiek nem. Vége.' ) );
	oy_swap_text( 'A képedet csak én látom, a többiek nem.', 'Élőben a többiek is láthatnak.' );
	ok( 'Ha bekapcsolod, igen. Élőben a többiek is láthatnak. Vége.' === get_post_field( 'post_content', $tid ), 'live update: the sentence changes where it is written' );
	wp_delete_post( $tid, true );
	$lj = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/assets/live.js' );
	ok( str_contains( $lj, 'function seesEveryone()' ) && str_contains( $lj, 'autoSubscribe: seesEveryone()' ) && 2 === substr_count( $lj, 'if (seesEveryone() || isTeacher(p)) {' ), 'the live room: where cameras may be on, everyone sees everyone („élőben láthassuk egymást”)' );
	ok( 'info@oliviajoga.online' === $ed, 'the online site\'s own address is info@oliviajoga.online' );
	$faq = oy_faq_list();
	$js  = (string) file_get_contents( get_template_directory() . '/assets/site.js' );
	ok( ( '' === $faq || substr_count( $faq, '<details name="oy-faq"' ) === substr_count( $faq, '<details' ) ) && str_contains( $js, "document.addEventListener('toggle'" ), 'the questions: only one open at a time („gyiknél egyszerre csak 1 legyen megnyitva”)' );
	$src = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/class-emails.php' );
	ok( str_contains( $src, '. self::kit_html( $s )' ) && substr_count( $src, 'self::kit_html( $s )' ) >= 2, '… in the confirmation and in a guest\'s invite' );
} );

test( 'Olívia\'s doc of 14 November: the side column is never cut off while scrolling; her two training photos in one line', function () {
	$css = (string) file_get_contents( get_template_directory() . '/assets/site.css' );
	ok( (bool) preg_match( '/\.aside-sticky \{ position: sticky; top: calc\(var\(--header-h\) \+ var\(--wp-bar, 0px\) \+ 24px\); align-self: start; \}/', $css ) && ! str_contains( $css, 'scrollbar-width: none' ), 'the side column: no hidden inner scroll that cuts its bottom off' );
	$js = (string) file_get_contents( get_template_directory() . '/assets/site.js' );
	ok( str_contains( $js, 'function fitAsides' ) && str_contains( $js, "el.style.position = 'static'" ) && ! str_contains( $js, "el.style.top = room + 'px'" ), '… it follows the page only when the whole of it fits; a taller one scrolls with the page (neither top nor bottom cut off)' );
	ok( str_contains( $js, "var foldSteps = ['is-compact', 'is-tight'," ) && str_contains( $js, 'for (var i = 0; i < foldSteps.length && el.offsetHeight > room; i++) el.classList.add(foldSteps[i]);' ) && strpos( $js, 'el.classList.add(foldSteps[i])' ) < strpos( $js, "el.style.position = 'static'" ), '… before giving up it makes itself smaller – the photos go – so it stays whole and in view („ez megint kicsit levágódik ahogy görgetek lejjebb”)' );
	ok( str_contains( $css, '.aside-sticky.is-compact .aside-card .frame { display: none; }' ) && str_contains( $css, '.aside-sticky.is-tight .credential img { display: none; }' ) && ! str_contains( $css, 'line-clamp: 3' ), '… the smaller steps hide photos, never cut a text short („lemaradt a vége”)' );
	update_option( 'oy_edition', 'hu-online' );
	$pol = OYS_Settings::get( 'cancel_policy' );
	try {
		OYS_Settings::update( array( 'cancel_policy' => 'A csoportos órát 12 órával előtte lemondhatod. A később lemondott óra elhasználódik. Az egyéni órát 24 órával előtte lehet áttenni vagy lemondani.' ) );
		$p = oy_cancel_note( 'x', 'private' );
		$g = oy_cancel_note( 'x', 'group' );
		ok( str_contains( $p, 'Az egyéni órát 24 órával' ) && ! str_contains( $p, 'csoportos' ) && str_contains( $g, 'A csoportos órát 12 órával' ) && str_contains( $g, 'elhasználódik' ) && ! str_contains( $g, 'egyéni' ), 'the side box: only the cancellation rule of that kind of class, so it fits whole' );
		OYS_Settings::update( array( 'cancel_policy' => 'Bármelyik órát 12 órával előtte lemondhatod.' ) );
		ok( str_contains( oy_cancel_note( 'x', 'private' ), 'Bármelyik órát' ), '… and all of it when no sentence is about one-to-one sessions' );
		$tpl = (string) file_get_contents( get_template_directory() . '/single-oy_class.php' );
		ok( str_contains( $tpl, '$aside_pics = ! oy_online_only();' ) && str_contains( $tpl, '$aside_photo && $aside_pics' ) && str_contains( $tpl, '$prenatal && $aside_pics' ), 'online: the side box without pictures on every class page, the prenatal one too („legyen ez is kép nélküli mint a többinél, egységesen és fixált”)' );
	} finally {
		OYS_Settings::update( array( 'cancel_policy' => $pol ) );
		update_option( 'oy_edition', 'fort-myers' );
	}
	ok( str_contains( $css, '@media (min-width: 1000px) and (max-height: 880px)' ), '… and on a short laptop screen it is tighter, so it fits' );
	$on = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( ! str_contains( $on, '.oj-duo .oj-figure:nth-child(2) { margin-top' ), 'About: the two photos in one line, no step' );
} );

test( 'online edition, Olívia\'s doc of 14 November, last points: one level for yoga, prenatal and mobility; no labels or breadcrumbs; who made the site', function () {
	update_option( 'oy_edition', 'hu-online' );
	try {
		eq( '', oy_kicker( 'Egyéni órák' ), 'no small label over the headings' );
		eq( '', oy_crumbs( array( array( 'Órák', home_url( '/' ) ), array( 'Egyéni online jóga', '' ) ) ), 'no breadcrumb over the page titles' );
		ob_start();
		load_template( get_template_directory() . '/template-parts/front-online.php', false );
		$home = (string) ob_get_clean();
		ok( (bool) preg_match( '/<h1[^>]*>.*oj-breath--w1.*oj-breath--w2.*oj-breath--w3.*<\/h1>/s', $home ), 'the hero: three equal marks' );
		ok( ! str_contains( $home, 'class="kicker"' ), 'home: no labels' );
		// since 16 November the intro too: „itt legyen halványsárga és magenta a hullám és ugyanolyan mint ezeknél”
		ok( 3 === substr_count( $home, 'oj-waved--soft' ) && 0 === substr_count( $home, 'oj-brush' ) && str_contains( $home, 'oj-intro-wave' ), 'one-to-one, prenatal and the intro: the hero\'s soft wave (pale yellow and magenta by the intro)' );
		ob_start();
		load_template( get_template_directory() . '/footer.php', false );
		$foot = (string) ob_get_clean();
		ok( str_contains( $foot, '<span class="footer__credit">Készítette <a href="https://helloprovision.com/" target="_blank" rel="noopener">HelloProVision</a></span>' ) || str_contains( $foot, 'href="https://helloprovision.com/" target="_blank" rel="noopener">HelloProVision</a>' ), 'footer: who made the site, linked (HelloProVision)' );
		$css = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
		ok( ! str_contains( $css, '.ways--five .way:nth-child(2), .ways--five .way:nth-child(5) { top' ), 'the five boxes in straight lines' );
		ok( 9 === preg_match_all( '/\.oj-modules li:nth-child\(\d\) \{ --dot: (#[0-9A-F]{6}); \}/', $css, $m ) && 9 === count( array_unique( $m[1] ) ), 'nine modules, nine colours' );
		ok( str_contains( $home, 'section--breath oj-breath-peach' ) && ! str_contains( $home, 'Egy perc a foglalás' ), 'the breathing lotus on peach; no line under „Heti élő órák”' );
		ok( ! str_contains( $home, 'id="classes"' ), 'no „Online órák” list on the home page' );
		$note = oy_cancel_note();
		ok( str_contains( $note, 'oj-policy' ) && str_contains( str_replace( '<br>', ' ', $note ), esc_html( (string) OYS_Settings::get( 'cancel_policy' ) ) ), 'the cancellation rule, from the booking settings' );
		ok( ! str_contains( do_shortcode( '[oy_schedule]' ), 'oj-policy' ) && str_contains( $home, 'oj-policy' ), '… under the timetable on the home page (on the prices page it is at the bottom only, Olívia 19 Nov)' );
		$side = oy_page_aside( 'about' );
		ok( str_contains( $side, 'aside-card--practice' ) && ! str_contains( $side, 'aside-list"><li>' . oy_icon( 'check' ) ), 'About side column: the next class and the services, not the trainings again' );
		// 19 Dec: „Ezt javítsd meg. Lehetnek itt pöttyök/körök is nyíl helyett”
		ok( (bool) preg_match( '#<li><a class="aside-class" href="[^"]+"><span class="aside-class__dot" aria-hidden="true"></span><span class="aside-class__text"><span class="aside-class__name">[^<]+</span>#', $side ) && ! str_contains( $side, oy_icon( 'arrow' ) ), '… a coloured dot instead of the arrow, the whole row one link' );
		ok( str_contains( $css, '.oj-prenatal .oj-waved--soft > .oj-blob:not(.oj-brush) .oj-blob__back { fill: var(--forest); }' ) && strrpos( $css, '.oj-prenatal .oj-waved--soft > .oj-blob:not(.oj-brush) .oj-blob__back { fill: var(--forest); }' ) > strrpos( $css, '.oj-prenatal .oj-waved--soft > .oj-blob:not(.oj-brush) .oj-blob__back { fill: color-mix(' ), '19 Dec, „a sárga hullámot cseréljük a zöldre”: behind the prenatal photo the back wave is Evergreen (after the old pale yellow, so it wins)' );
		ok( str_contains( $css, "@media (max-width: 759px) {\n\t.aside-list li:has(> a) { align-items: center; }\n\t.aside-list li:has(> a) > svg { margin-top: 0; }\n}" ), '„Írj nekem” on a phone: the icon in the middle of its 44px link, not above the text' );
		ok( str_contains( $css, '.aside-class__dot { width: 12px; height: 12px; margin-top: calc(.7em - 6px); border-radius: 50%; background: var(--tangerine); }' ) && str_contains( $css, '.aside-card--practice .aside-list a.aside-class { display: grid;' ) && str_contains( $css, 'min-height: 44px;' ), '… on the title\'s line, in the palette\'s colours, still 44px for a thumb' );
		$duo = do_shortcode( '[oy_figures photos="korall-stretching-circuit,outdoor-group-bands"]' );
		ok( str_contains( $duo, 'class="oj-duo oj-duo--n2"' ) && 2 === substr_count( $duo, '<figure' ) && str_contains( $duo, 'gumiszalaggal' ), 'About: her two training photos side by side, with Hungarian text' );
		ok( (bool) preg_match( '/\[oys_schedule[^\]]*next="3"/', (string) file_get_contents( get_template_directory() . '/template-parts/front-online.php' ) ), 'the timetable: the next three classes' );
		$data = json_decode( (string) file_get_contents( oy_content_file() ), true );
		eq( 10, (int) $data['setup']['studio']['weeks_ahead'], 'weekly classes made 10 weeks ahead' );
	} finally {
		update_option( 'oy_edition', 'fort-myers' );
	}
	eq( '<p class="kicker">X</p>', oy_kicker( 'X' ), 'the other editions keep their labels' );
} );

test( 'one-to-one request: every length on its own line, the 5-session passes, „a pair” and „with a friend” (Olívia, 14 November)', function () {
	$products = get_option( OYS_Products::OPTION );
	$services = get_option( OYS_Services::OPTION );
	try {
		update_option( OYS_Services::OPTION, array( 'egyeni-joga' => array( 'label' => 'Private yoga', 'class' => 'private-yoga', 'duration' => 60, 'duo' => 1, 'sort' => 10 ), 'prenatal' => array( 'label' => 'Prenatal', 'class' => 'prenatal', 'duration' => 60, 'duo' => 1, 'sort' => 20 ) ) );
		$mk = fn( $kind, $svc, $people, $min, $credits, $price ) => array( 'name' => "$svc $people $min $credits", 'kind' => $kind, 'credits' => $credits, 'validity_days' => 42, 'price_cents' => $price, 'service' => $svc, 'people' => $people, 'duration_min' => $min, 'active' => 1 );
		update_option( OYS_Products::OPTION, array(
			'a' => $mk( 'private_single', 'egyeni-joga', 1, 60, 1, 800000 ), 'b' => $mk( 'private_single', 'egyeni-joga', 2, 60, 1, 1200000 ),
			'c' => $mk( 'private_single', 'egyeni-joga', 1, 90, 1, 1000000 ), 'd' => $mk( 'private_pack', 'egyeni-joga', 1, 90, 5, 4300000 ),
			'e' => $mk( 'private_single', 'prenatal', 1, 60, 1, 800000 ), 'f' => $mk( 'private_single', 'prenatal', 2, 60, 1, 1200000 ),
		) );
		eq( 4300000, OYS_Services::pack_price( 'egyeni-joga', 1, 90 ), 'pass price by service, people and length' );
		eq( 0, OYS_Services::pack_price( 'egyeni-joga', 2, 90 ), '… 0 when not sold' );
		$m    = new ReflectionMethod( 'OYS_Frontend', 'private_form' );
		$m->setAccessible( true );
		$html = (string) $m->invoke( null );
		ok( (bool) preg_match( '/<li>90 minutes: [^<]+<\/li>/', $html ), 'the 90 minutes on a line of their own' );
		ok( str_contains( $html, '5-session pass:' ), 'the passes listed' );
		ok( str_contains( $html, 'as a pair' ) && str_contains( $html, 'with a friend' ), 'yoga: as a pair; prenatal: with a friend' );
	} finally {
		update_option( OYS_Products::OPTION, $products );
		update_option( OYS_Services::OPTION, $services );
	}
} );

test( 'Arovia payments through the CRM: the site registers itself, every Stripe call is signed, events come back signed', function () {
	$calls = array();
	$fake  = function ( $pre, $args, $url ) use ( &$calls ) {
		if ( ! str_starts_with( $url, OYS_HPV_Pay::base() ) ) {
			return $pre;
		}
		$path = substr( $url, strlen( OYS_HPV_Pay::base() ) );
		$body = (string) ( $args['body'] ?? '' );
		$in   = json_decode( $body, true );
		$json = array();
		$code = 200;
		if ( '/register' === $path ) {
			// the CRM asks the site to prove the registration came from it
			$c     = wp_generate_password( 32, false );
			$r     = new WP_REST_Request( 'GET', '/oys/v1/hpv-proof' );
			$r->set_param( 'c', $c );
			$proof = OYS_HPV_Pay::proof( $r )->get_data()['proof'] ?? '';
			$json  = hash_equals( hash_hmac( 'sha256', 'proof.' . $c, $in['secret'] ), $proof ) && home_url() === $in['url'] ? array( 'ok' => true, 'site' => 's_unit', 'mode' => 'test' ) : array( 'message' => 'no proof' );
			$code  = isset( $json['ok'] ) ? 200 : 403;
		} elseif ( '/stripe' === $path ) {
			$h  = $args['headers'];
			$ok = 's_unit' === $h['X-HPV-Site'] && hash_equals( hash_hmac( 'sha256', $h['X-HPV-Time'] . '.' . $body, OYS_HPV_Pay::state()['secret'] ), $h['X-HPV-Signature'] );
			$calls[] = array( $in['method'], $in['path'], $in['params'], $ok );
			if ( ! $ok ) {
				$code = 401;
			} elseif ( '/v1/checkout/sessions' === $in['path'] ) {
				$json = array( 'id' => 'cs_hpv_1', 'url' => 'https://checkout.stripe.test/arovia' );
			} elseif ( str_starts_with( $in['path'], '/v1/checkout/sessions/cs_hpv_1' ) ) {
				$json = array( 'id' => 'cs_hpv_1', 'status' => 'complete', 'payment_status' => 'paid', 'amount_total' => 3000, 'payment_intent' => array( 'id' => 'pi_hpv_1', 'latest_charge' => array( 'receipt_url' => 'https://pay.stripe.test/r' ) ) );
			} elseif ( '/v1/refunds' === $in['path'] ) {
				$json = array( 'id' => 're_hpv_1', 'amount' => (int) ( $in['params']['amount'] ?? 3000 ), 'payment_intent' => $in['params']['payment_intent'] );
			} else {
				$code = 403;
				$json = array( 'message' => 'This Stripe call is not allowed through the CRM.' );
			}
		}
		return array( 'headers' => array(), 'body' => wp_json_encode( $json ), 'response' => array( 'code' => $code, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	};
	add_filter( 'pre_http_request', $fake, 4, 3 );
	delete_option( OYS_HPV_Pay::OPTION );
	OYS_Settings::update( array( 'pay_provider' => 'hpv' ) );
	ok( OYS_HPV_Pay::active() && ! OYS_Settings::payments_ready(), 'CRM payments chosen, not connected yet' );
	ok( true === OYS_HPV_Pay::register() && OYS_Settings::payments_ready(), 'registered: the CRM checked the proof, no key typed in anywhere' );
	$stripe_before = count( $GLOBALS['stripe_calls'] );

	$u        = make_user();
	$s        = make_session();
	$order_id = OYS_Orders::create( array( 'user_id' => $u, 'type' => 'dropin', 'session_id' => $s->id, 'amount_cents' => 3000 ) );
	OYS_Bookings::hold( $u, $s, $order_id );
	$url = OYS_Stripe::start_checkout( $order_id, 'Hatha Flow', 'szerda' );
	eq( 'https://checkout.stripe.test/arovia', $url, 'the Stripe page comes through the CRM' );
	eq( $stripe_before, count( $GLOBALS['stripe_calls'] ), 'not a single direct Stripe call from the site' );
	ok( $calls && $calls[0][3] && ! isset( $calls[0][2]['customer'] ) && ! empty( $calls[0][2]['customer_email'] ), 'signed, with the buyer\'s e-mail, no saved Stripe customer' );

	// the CRM forwards the Stripe event, signed with the site's secret
	$event = array( 'id' => 'evt_hpv_' . wp_generate_password( 6, false ), 'type' => 'checkout.session.completed', 'data' => array( 'object' => array( 'id' => 'cs_hpv_1', 'payment_status' => 'paid', 'status' => 'complete' ) ) );
	$send  = function ( $event, $secret ) {
		$payload = wp_json_encode( $event );
		$t       = time();
		$r       = new WP_REST_Request( 'POST', '/oys/v1/hpv-webhook' );
		$r->set_body( $payload );
		$r->set_header( 'x-hpv-site', 's_unit' );
		$r->set_header( 'x-hpv-time', (string) $t );
		$r->set_header( 'x-hpv-signature', hash_hmac( 'sha256', $t . '.' . $payload, $secret ) );
		return OYS_HPV_Pay::webhook( $r );
	};
	eq( 400, $send( $event, 'not-the-secret' )->get_status(), 'a forged event is refused' );
	eq( 'pending', OYS_Orders::get( $order_id )->status, 'and changes nothing' );
	eq( 200, $send( $event, OYS_HPV_Pay::state()['secret'] )->get_status(), 'the real one is accepted' );
	$o = OYS_Orders::get( $order_id );
	ok( 'paid' === $o->status && 'pi_hpv_1' === $o->stripe_payment_intent, 'the order is paid, with the payment intent for refunds' );

	$res = OYS_Stripe::refund( $order_id, 1000 );
	ok( ! is_wp_error( $res ) && 'partially_refunded' === OYS_Orders::get( $order_id )->status, 'a refund goes through the CRM too' );
	eq( 'pi_hpv_1', end( $calls )[2]['payment_intent'], 'refund of this payment' );
	ok( is_wp_error( OYS_Stripe::request( 'GET', '/v1/balance' ) ), 'anything else is refused by the CRM' );

	remove_filter( 'pre_http_request', $fake, 4 );
	OYS_Settings::update( array( 'pay_provider' => 'stripe' ) );
	delete_option( OYS_HPV_Pay::OPTION );
} );

test( 'terms of sale: the line under the pay buttons links the ÁSZF when the site has one', function () {
	eq( '', OYS_Frontend::terms_note(), 'no terms page, no line' );
	$f = fn() => 'https://example.test/aszf/';
	add_filter( 'oys_terms_url', $f );
	$html = OYS_I18n::with( 'hu', fn() => OYS_Frontend::terms_note() );
	remove_filter( 'oys_terms_url', $f );
	ok( str_contains( $html, 'href="https://example.test/aszf/"' ) && str_contains( $html, 'általános szerződési feltételeket' ), 'Hungarian line with the link' );
} );

test( 'customers from Motibro: every column kept, nobody emailed, an existing account keeps what was entered, a second run changes nothing', function () {
	$mails = 0;
	$cap   = function ( $r ) use ( &$mails ) {
		$mails++;
		return true;
	};
	add_filter( 'pre_wp_mail', $cap, 5 );
	$existing = OYS_Customers::find_or_create( 'mar.itt@example.test', 'Meglévő Vendég' );
	update_user_meta( $existing, 'oys_phone', '+36 1 111 1111' );
	$rows = array(
		array( 'Id' => '900001', 'Vezetéknév' => 'Teszt', 'Keresztnév' => 'Anna', 'Becenév' => 'Panni', 'Email' => 'Teszt.Anna@Example.test', 'Telefonszám' => '6301234567.0', 'Nem' => 'Nő', 'Születési idő' => '1985-03-04 00:00:00', 'Regisztráció időpontja' => '2025.08.29.', 'Első óralátogatás időpontja' => '2025-09-16 19:15:00', 'Utolsó óralátogatás időpontja' => '2026-11-11 18:30:00', 'Megjegyzés' => '', 'Kurzusok' => 'Hatha flow jóga 21. kerület, INGYENES hatha flow jóga', 'Aktív tanfolyamtagság' => '', 'Számlázási név' => 'Teszt Anna', 'Ország' => 'HU', 'Irányítószám' => '3534.0', 'Város' => 'Miskolc', 'Számlázási cím' => 'Fő utca 1.', 'Adószám' => '' ),
		array( 'Id' => '900002', 'Vezetéknév' => 'Email', 'Keresztnév' => 'Nélküli', 'Email' => '', 'Telefonszám' => '06201234567', 'Regisztráció időpontja' => '2024.01.02.' ),
		array( 'Id' => '900003', 'Vezetéknév' => 'Vendég', 'Keresztnév' => 'Meglévő', 'Email' => 'mar.itt@example.test', 'Telefonszám' => '06309999999', 'Város' => 'Budapest' ),
		array( 'Id' => '', 'Vezetéknév' => '', 'Keresztnév' => '', 'Email' => '' ),
	);
	$dry = OYS_Import::import( $rows, 'motibro', true );
	eq( array( 2, 1, 0, 1 ), array( $dry['created'], $dry['updated'], $dry['unchanged'], $dry['skipped'] ), 'check only: 2 new, 1 to fill, 1 empty row skipped' );
	ok( ! get_user_by( 'email', 'teszt.anna@example.test' ), '… and nothing written' );
	$res = OYS_Import::import( $rows );
	eq( array( 2, 1, 0, 1 ), array( $res['created'], $res['updated'], $res['unchanged'], $res['skipped'] ), 'import: 2 created, 1 filled, 1 skipped' );
	$u = get_user_by( 'email', 'teszt.anna@example.test' );
	$m = fn( $k ) => (string) get_user_meta( $u->ID, $k, true );
	ok( $u && in_array( 'oys_customer', $u->roles, true ) && 'Anna' === $u->first_name && 'Teszt' === $u->last_name && 'Panni' === $u->nickname, 'name, nickname, customer role' );
	eq( array( '06301234567', 'Nő', '1985-03-04', '2025-08-29', '2025-09-16 19:15', '2026-11-11 18:30', 'Hatha flow jóga 21. kerület, INGYENES hatha flow jóga', 'Teszt Anna', 'HU', '3534', 'Miskolc', 'Fő utca 1.', '900001', 'motibro' ), array( $m( 'oys_phone' ), $m( 'oys_gender' ), $m( 'oys_birth_date' ), $m( 'oys_registered' ), $m( 'oys_first_visit' ), $m( 'oys_last_visit' ), $m( 'oys_courses' ), $m( 'oys_billing_name' ), $m( 'oys_billing_country' ), $m( 'oys_billing_zip' ), $m( 'oys_billing_city' ), $m( 'oys_billing_address' ), $m( 'oys_ext_id' ), $m( 'oys_ext_source' ) ), 'every column kept (the phone the export wrote as a decimal back to 06…, the postcode without .0)' );
	ok( str_starts_with( $u->user_registered, '2025-08-29' ), 'the account is registered on the day of the Motibro registration' );
	ok( '' === $m( 'oys_marketing' ) && ! OYS_Customers::has_waiver( $u->ID ), 'not subscribed to the newsletter, no agreement marked accepted' );
	$no = get_users( array( 'meta_key' => 'oys_ext_id', 'meta_value' => '900002', 'fields' => 'all' ) );
	ok( $no && '' === $no[0]->user_email && 'motibro-900002' === $no[0]->user_login && '06201234567' === get_user_meta( $no[0]->ID, 'oys_phone', true ), 'a guest without an email is kept too' );
	ok( '+36 1 111 1111' === get_user_meta( $existing, 'oys_phone', true ) && 'Budapest' === get_user_meta( $existing, 'oys_billing_city', true ) && '900003' === get_user_meta( $existing, 'oys_ext_id', true ), 'an existing account keeps its phone, gets the imported data' );
	$again = OYS_Import::import( $rows );
	eq( array( 0, 0, 3 ), array( $again['created'], $again['updated'], $again['unchanged'] ), 'the same file again changes nothing' );
	eq( 0, $mails, 'nobody is emailed' );
	remove_filter( 'pre_wp_mail', $cap, 5 );
	$tmp = wp_tempnam( 'x.csv' );
	file_put_contents( $tmp, "\xEF\xBB\xBFId;Vezetéknév;Keresztnév;Email\n900004;Csv;Elek;csv.elek@example.test\n" );
	$csv = OYS_Import::read_file( $tmp, 'lista.csv' );
	unlink( $tmp );
	eq( array( array( 'Id' => '900004', 'Vezetéknév' => 'Csv', 'Keresztnév' => 'Elek', 'Email' => 'csv.elek@example.test' ) ), $csv, 'a .csv export (semicolons, BOM) is read too' );
	ok( false !== has_action( 'rest_api_init' ) && class_exists( 'ZipArchive' ), 'the REST route and the .xlsx reader are there' );
} );

test( 'going live: the manager can check the site from outside (X-OYS-Auth, /status), never a secret in the answer', function () {
	ok( has_filter( 'determine_current_user', array( 'OYS_Ops', 'header_auth' ) ) && 0 === OYS_Ops::header_auth( 0 ), 'the header login is there and does nothing without the header' );
	$_SERVER['HTTP_X_OYS_AUTH'] = base64_encode( 'nobody:wrong pass' );
	$_SERVER['HTTPS']           = 'on';
	$_SERVER['REQUEST_URI']     = '/wp-json/oys/v1/status';
	eq( 0, OYS_Ops::header_auth( 0 ), 'a wrong application password lets nobody in' );
	// The right one, base64 or plain "user:pass" (11.17: the same simple value on both sites), only for the REST API.
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
	list( $pw ) = WP_Application_Passwords::create_new_application_password( $admin->ID, array( 'name' => 'header test' ) );
	add_filter( 'application_password_is_api_request', '__return_true' );
	$_SERVER['HTTP_X_OYS_AUTH'] = base64_encode( $admin->user_login . ':' . $pw );
	eq( $admin->ID, OYS_Ops::header_auth( 0 ), 'base64(user:pass) logs the admin in' );
	$_SERVER['HTTP_X_OYS_AUTH'] = $admin->user_login . ':' . $pw;
	eq( $admin->ID, OYS_Ops::header_auth( 0 ), 'plain user:pass too' );
	$_SERVER['HTTP_X_OYS_AUTH'] = $admin->user_login . ':nope';
	eq( 0, OYS_Ops::header_auth( 0 ), 'plain with a wrong password: nobody' );
	$_SERVER['HTTP_X_OYS_AUTH'] = 'Bearer ' . $admin->user_login . ':' . $pw;
	eq( $admin->ID, OYS_Ops::header_auth( 0 ), 'a Bearer prefix is fine' );
	$_SERVER['HTTP_X_OYS_AUTH'] = $pw;
	eq( $admin->ID, OYS_Ops::header_auth( 0 ), 'the application password alone: found among the admins' );
	$_SERVER['HTTP_X_OYS_AUTH'] = $admin->user_email . ':' . $pw;
	eq( $admin->ID, OYS_Ops::header_auth( 0 ), 'email:pass' );
	// a bare password that happens to read as base64 with a „:” in it (one in about fifteen) still works
	$tricky = '';
	for ( $i = 0; $i < 4000 && '' === $tricky; $i++ ) {
		$c      = wp_generate_password( 24, false );
		$dec    = base64_decode( $c, true );
		$tricky = is_string( $dec ) && str_contains( $dec, ':' ) ? $c : '';
	}
	$apw  = WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS;
	$keep = get_user_meta( $admin->ID, $apw, true );
	$set  = function ( $plain ) use ( $admin, $apw, $keep ) {
		$rows = $keep;
		$last = count( $rows ) - 1;
		$rows[ $last ]['password'] = method_exists( 'WP_Application_Passwords', 'hash_password' ) ? WP_Application_Passwords::hash_password( $plain ) : wp_hash_password( $plain );
		update_user_meta( $admin->ID, $apw, $rows );
	};
	$set( $tricky );
	$_SERVER['HTTP_X_OYS_AUTH'] = $tricky;
	$got = OYS_Ops::header_auth( 0 );
	update_user_meta( $admin->ID, $apw, $keep );
	ok( '' !== $tricky && $admin->ID === $got, 'a bare password that reads as base64 with a „:” in it is still tried as the password' );
	$_SERVER['HTTP_X_OYS_AUTH'] = 'stale saved secret';
	$_SERVER['HTTP_X_OJ_REMOTE'] = $pw;
	eq( $admin->ID, OYS_Ops::header_auth( 0 ), 'X-OJ-Remote wins when X-OYS-Auth is overridden by a stale value' );
	unset( $_SERVER['HTTP_X_OJ_REMOTE'] );
	$_SERVER['HTTP_X_OYS_AUTH'] = $admin->user_login . ':' . $pw;
	$_SERVER['REQUEST_URI']     = '/fiokom/';
	eq( 0, OYS_Ops::header_auth( 0 ), 'not outside the REST API' );
	$_SERVER['REQUEST_URI']     = '/wp-json/oys/v1/status';
	remove_filter( 'application_password_is_api_request', '__return_true' );
	unset( $_SERVER['HTTP_X_OYS_AUTH'], $_SERVER['HTTPS'] );
	OYS_Settings::update( array( 'stripe_secret_key' => 'sk_test_hidden_123' ) );
	$st   = OYS_Ops::status();
	$json = wp_json_encode( $st );
	OYS_Settings::update( array( 'stripe_secret_key' => '' ) );
	ok( isset( $st['mail']['smtp'], $st['payments']['provider'], $st['site']['search_engines'], $st['schedule']['upcoming_60_days'], $st['people']['customers'] ) && ! str_contains( (string) $json, 'sk_test_hidden_123' ) && 'set' === $st['settings']['stripe_secret_key'], 'the status: mail, payments, search engines, schedule, customers – keys only as set or missing' );
	$hpv0 = get_option( OYS_HPV_Pay::OPTION );
	update_option( OYS_HPV_Pay::OPTION, array( 'secret' => 'hpvsecret_hidden_456', 'site' => 's1', 'mode' => 'live', 'registered' => time(), 'error' => '' ), false );
	$st   = OYS_Ops::status();
	$json = wp_json_encode( $st );
	false === $hpv0 ? delete_option( OYS_HPV_Pay::OPTION ) : update_option( OYS_HPV_Pay::OPTION, $hpv0, false );
	ok( 'live' === $st['payments']['crm']['mode'] && '' !== $st['payments']['crm']['registered'] && is_array( $st['payments']['orders_30d'] ) && array_key_exists( 'last_paid', $st['payments']['orders_30d'] ) && ! str_contains( (string) $json, 'hpvsecret_hidden_456' ), 'the status shows the CRM payment mode and the orders by status, never the CRM secret' );
} );

test( 'reviews (Olívia, 11.17): only attended students write, name/first name/anonymous, nothing shows before approval, one request each', function () {
	update_option( OYS_Reviews::SINCE, gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) );
	$u = make_user( 'Reka' );
	update_user_meta( $u, 'first_name', 'Réka' );
	update_user_meta( $u, 'last_name', 'Kiss' );
	wp_update_user( array( 'ID' => $u, 'display_name' => 'Réka Kiss' ) );
	ok( ! OYS_Reviews::can_write( $u ), 'no class attended: cannot write' );
	ok( is_wp_error( OYS_Reviews::save( $u, 'Nagyon jó óra volt, köszönöm!', 'full', true ) ), 'not saved without a class' );
	$s  = make_session( array( 'in_hours' => -6 ) );
	$bk = OYS_Bookings::book_manual( $u, $s, 'comp', false, true );
	OYS_Bookings::set_attendance( $bk, 'attended' );
	ok( OYS_Reviews::can_write( $u ), 'attended: can write' );

	// the signed link identifies the student without logging in; a forged one does not
	$url = OYS_Reviews::url( $u );
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
	$_REQUEST['t'] = $q['t'];
	eq( $u, OYS_Reviews::who(), 'the signed link is the student' );
	$_REQUEST['t'] = $u . '-0000000000aaaaaaaaaa';
	eq( 0, OYS_Reviews::who(), 'a forged link is nobody' );
	unset( $_REQUEST['t'] );

	ok( is_wp_error( OYS_Reviews::save( $u, 'Jó', 'full', true ) ), 'too short: not saved' );
	ok( is_wp_error( OYS_Reviews::save( $u, 'Nagyon jó óra volt, köszönöm!', 'full', false ) ), 'without agreeing: not saved' );
	$push = array();
	$cap  = function ( $ok, $uid ) use ( &$push ) { $push[] = $uid; return false; };
	add_filter( 'oys_push_allowed', $cap, 10, 2 );
	$id = OYS_Reviews::save( $u, "Nagyon jó óra volt, köszönöm!\r\n\r\n\r\n\r\n<b>Jövök</b> még.", 'full', true );
	remove_filter( 'oys_push_allowed', $cap, 10 );
	ok( is_int( $id ) && 'pending' === get_post_status( $id ), 'saved, waiting for approval' );
	eq( "Nagyon jó óra volt, köszönöm!\n\nJövök még.", get_post( $id )->post_content, 'no tags, no endless empty lines' );
	ok( (bool) $push, 'the studio gets a push' );
	eq( 'Hatha Flow', get_post_meta( $id, '_oys_class', true ), 'the class it was about' );
	eq( '', OYS_Reviews::display(), 'nothing on the site before approval' );

	wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
	$html = OYS_Reviews::display();
	ok( str_contains( $html, 'Réka Kiss' ) && str_contains( $html, 'Hatha Flow' ) && str_contains( $html, 'id="velemenyek"' ), 'approved: on the site with the full name' );
	ok( ! str_contains( $html, '@example.test' ), 'never the email address' );
	OYS_Reviews::save( $u, 'Nagyon jó óra volt, köszönöm! Jövök még.', 'first', true );
	eq( $id, OYS_Reviews::of( $u )->ID, 'one review per student: changed, not a second one' );
	eq( 'pending', get_post_status( $id ), 'a changed review waits again' );
	wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
	$html = OYS_Reviews::display();
	ok( str_contains( $html, '<b>Réka</b>' ) && ! str_contains( $html, 'Kiss' ), 'first name only' );
	update_post_meta( $id, '_oys_display', 'anon' );
	ok( ! str_contains( OYS_Reviews::display(), 'Réka' ), 'without a name: no name at all' );

	// the request: once, only for classes after the switch-on, not for the studio
	$v = make_user( 'Vera' );
	$s2 = make_session( array( 'in_hours' => -8 ) );
	OYS_Bookings::set_attendance( OYS_Bookings::book_manual( $v, $s2, 'comp', false, true ), 'attended' );
	$old = make_user( 'Regi' );
	$s3  = make_session( array( 'in_hours' => -24 * 60 ) );
	OYS_Bookings::set_attendance( OYS_Bookings::book_manual( $old, $s3, 'comp', false, true ), 'attended' );
	$log = sent_mails( fn() => OYS_Reviews::ask_now() );
	$to  = array_column( $log, 'to' );
	ok( in_array( get_userdata( $v )->user_email, $to, true ), 'the student of a recent class is asked' );
	ok( ! in_array( get_userdata( $old )->user_email, $to, true ), 'a class from before the switch-on: no request (no mass email)' );
	ok( ! in_array( get_userdata( $u )->user_email, $to, true ), 'who has written already: not asked' );
	$mine = array_values( array_filter( $log, fn( $m ) => get_userdata( $v )->user_email === $m['to'] ) )[0] ?? array();
	ok( str_contains( $mine['html'] ?? '', 'velemeny' ) && str_contains( $mine['html'] ?? '', 't=' . $v . '-' ), 'the email has the student\'s own link' );
	eq( 0, count( array_filter( array_column( sent_mails( fn() => OYS_Reviews::ask_now() ), 'to' ), fn( $e ) => get_userdata( $v )->user_email === $e ) ), 'asked once only' );

	// the privacy page tells about reviews; the form page stays out of search engines
	$pp = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Adatvédelem', 'post_content' => '<ul><li><strong>Hírlevél:</strong> csak ha feliratkozol.</li></ul>' ) );
	update_option( 'wp_page_for_privacy_policy', $pp );
	$GLOBALS['post'] = get_post( $pp );
	setup_postdata( $GLOBALS['post'] );
	ok( str_contains( OYS_Reviews::privacy( get_post( $pp )->post_content ), 'oys-privacy-reviews' ), 'the privacy page: a line about reviews after the newsletter' );
	wp_reset_postdata();
	OYS_Reviews::ensure_page();
	$page = get_post( (int) get_option( 'oys_review_page' ) );
	ok( $page && str_contains( $page->post_content, '[oys_review_form]' ) && 'velemeny' === $page->post_name, 'the form page /velemeny/' );
	$args = OYS_Reviews::sitemap( array(), 'page' );
	ok( in_array( $page->ID, $args['post__not_in'], true ), 'not in the sitemap' );
} );

test( 'helpers: money and periods', function () {
	eq( '$25', oys_money( 2500, 'usd' ), 'whole dollars' );
	eq( '$25.50', oys_money( 2550, 'usd' ), 'cents' );
	eq( 2550, oys_cents_from_input( '$25.50' ), 'parse input' );
	eq( 'per month', OYS_Products::period_label( array( 'interval' => 'month', 'interval_count' => 1 ) ), 'monthly label' );
	eq( 'every 3 months', OYS_Products::period_label( array( 'interval' => 'month', 'interval_count' => 3 ) ), 'quarterly label' );
} );

test( 'Olivia, 16 November: a spot from the waitlist is not booked in by itself – everyone gets an email, first to book gets it', function () {
	eq( 0, (int) OYS_Settings::get( 'waitlist_auto' ), 'by default no automatic move-in' );
	ok( ! OYS_Email_Templates::in_use( 'waitlist_promoted' ) && OYS_Email_Templates::in_use( 'waitlist_spot_open' ), 'the Emails page shows only the „a spot opened” email' );
	$s     = make_session( array( 'capacity' => 1 ) );
	$first = make_user( 'Elso' );
	OYS_Passes::grant( $first, array( 'credits' => 1 ) );
	$bid    = OYS_Bookings::book_with_credit( $first, $s, false );
	$member = make_user( 'Tag' );
	make_membership( $member, 0 );
	$holder = make_user( 'Berletes' );
	OYS_Passes::grant( $holder, array( 'credits' => 5 ) );
	$plain = make_user( 'Sima' );
	foreach ( array( $member, $holder, $plain ) as $u ) {
		OYS_Bookings::join_waitlist( $u, $s->id );
	}
	$_GET['session'] = (int) $s->id;
	wp_set_current_user( $plain );
	try {
		$html = OYS_Frontend::sc_book();
	} finally {
		wp_set_current_user( 0 );
		unset( $_GET['session'] );
	}
	ok( str_contains( $html, 'on the waitlist. When a spot opens, we email everyone on the waitlist straight away, and whoever books first gets it.' ) && ! str_contains( $html, 'booked in automatically' ), 'the booking page says so (no „booked in automatically”)' );
	$log  = sent_mails( fn() => OYS_Bookings::cancel( $bid, array( 'notify' => false ) ) );
	ok( ! OYS_Bookings::active_for( $member, $s->id ) && ! OYS_Bookings::active_for( $holder, $s->id ), 'nobody is booked in by themselves (not the member, not the pass holder)' );
	eq( 1, OYS_Schedule::spots_left( OYS_Schedule::get( $s->id ) ), 'the spot stays free' );
	$to = array_map( fn( $m ) => is_array( $m['to'] ) ? implode( ',', $m['to'] ) : $m['to'], $log );
	sort( $to );
	$want = array_map( fn( $u ) => get_userdata( $u )->user_email, array( $member, $holder, $plain ) );
	sort( $want );
	eq( $want, $to, 'all three on the waitlist get the email' );
	ok( str_contains( $log[0]['html'] ?? '', esc_url( oys_book_url( $s->id ) ) ) && str_contains( $log[0]['html'] ?? '', 'Book now' ), 'with a button to book the class' );
	eq( 3, count( OYS_Bookings::waitlist( $s->id ) ), 'everyone stays on the waitlist until they book' );
	ok( ! is_wp_error( OYS_Bookings::book_with_credit( $holder, OYS_Schedule::get( $s->id ), false ) ), 'the first to book gets the spot' );
	eq( 0, OYS_Bookings::waitlist_position( $holder, $s->id ), 'and leaves the waitlist' );
	ok( is_wp_error( OYS_Bookings::book_with_membership( $member, OYS_Schedule::get( $s->id ), false ) ), 'the next one is too late: the class is full again' );
	$again = sent_mails( fn() => OYS_Schedule::release_seats( $s->id, 0 ) );
	eq( 0, count( $again ), 'no second email to the same people within a quarter of an hour' );
	OYS_Settings::update( array( 'waitlist_auto' => 1 ) );
	ok( OYS_Email_Templates::in_use( 'waitlist_promoted' ), 'switched on in Settings: the „moved in” email is back on the Emails page' );
	OYS_Settings::update( array( 'waitlist_auto' => 0 ) );
} );

test( 'Olivia, 16 November: the pass extension when the studio cancels is a default – a private client can have their own number', function () {
	$default = make_user( 'Alap' );
	$own     = make_user( 'Sajat' );
	$none    = make_user( 'Nulla' );
	update_user_meta( $own, 'oys_cancel_extend_days', 14 );
	update_user_meta( $none, 'oys_cancel_extend_days', 0 );
	eq( 7, OYS_Passes::cancel_extend_days_for( $default ), 'nothing set: the default (7)' );
	eq( 14, OYS_Passes::cancel_extend_days_for( $own ), 'their own number' );
	eq( 0, OYS_Passes::cancel_extend_days_for( $none ), '0: no extension for them' );
	$run = function ( $u ) {
		$s    = make_session( array( 'kind' => 'private', 'capacity' => 1 ) );
		$pass = OYS_Passes::get( OYS_Passes::grant( $u, array( 'product_id' => 'p', 'name' => 'private', 'kind' => OYS_Bookings::credit_kind( $s ), 'credits' => 5, 'validity_days' => 56, 'order_id' => 0, 'source' => 'purchase' ) ) );
		$b    = OYS_Bookings::book_with_credit( $u, $s, false );
		ok( ! is_wp_error( $b ), 'booked with the private pass' );
		OYS_Schedule::cancel_session( $s->id, 'test' );
		return (int) round( ( oys_ts( OYS_Passes::get( $pass->id )->expires_at ) - oys_ts( $pass->expires_at ) ) / DAY_IN_SECONDS );
	};
	eq( 7, $run( $default ), 'the studio cancels: 7 days longer by default' );
	eq( 14, $run( $own ), 'with their own number: 14 days longer' );
	eq( 0, $run( $none ), 'with 0: not extended' );
	OYS_Settings::update( array( 'cancel_extend_days' => 0 ) );
	try {
		eq( 14, $run( $own ), 'the default switched off: their own number still counts' );
		eq( 0, $run( $default ), 'and the others get nothing' );
	} finally {
		OYS_Settings::update( array( 'cancel_extend_days' => 7 ) );
	}
} );

test( 'Áron, 16 November – the Hub: a customer writes, the studio hears once, answers, the customer gets it by email and in the account', function () {
	$u = make_user( 'Hubvendeg' );
	$t = OYS_Hub::thread_for( $u );
	ok( $t && (int) $t->user_id === $u, 'a conversation for the customer' );
	eq( (int) $t->id, (int) OYS_Hub::thread_for( $u )->id, 'one conversation per customer' );
	$log = sent_mails( fn() => OYS_Hub::add( $t, array( 'body' => 'Szia! Kérdésem van a térdemről.', 'from_studio' => false, 'author_id' => $u ) ) );
	eq( 1, count( $log ), 'the studio gets an email' );
	ok( str_contains( $log[0]['html'] ?? '', 'Kérdésem van a térdemről' ) && str_contains( $log[0]['html'] ?? '', 'page=oys#t' . $t->id ), 'with the message and a link to the conversation in the Hub' );
	eq( 1, (int) OYS_Hub::get( $t->id )->unread_studio, 'unread for the studio' );
	$again = sent_mails( fn() => OYS_Hub::add( $t, array( 'body' => 'És még valami.', 'from_studio' => false, 'author_id' => $u ) ) );
	eq( 0, count( $again ), 'a second message within a quarter hour: no second email' );
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	wp_set_current_user( $admin );
	try {
		ok( OYS_Hub::counts()['messages'] >= 1, 'counted on the Hub' );
		$items = OYS_Hub::inbox( 'unread' );
		ok( in_array( 't' . $t->id, array_column( $items, 'key' ), true ), 'in the Hub list among the unread' );
		$reply = sent_mails( fn() => OYS_Hub::add( $t, array( 'body' => 'Tegyél egy takarót a térded alá.', 'from_studio' => true, 'author_id' => $admin ) ) );
		eq( get_userdata( $u )->user_email, $reply[0]['to'] ?? '', 'the answer goes to the customer by email' );
		ok( str_contains( $reply[0]['html'] ?? '', 'Tegyél egy takarót' ), 'with the answer in it' );
		eq( 0, (int) OYS_Hub::get( $t->id )->unread_studio, 'answered: no longer unread for the studio' );
		eq( 1, OYS_Hub::customer_unread( $u ), 'the customer has one unread conversation' );
		$note = sent_mails( fn() => OYS_Hub::add( $t, array( 'body' => 'Belső: meniszkusz', 'from_studio' => true, 'kind' => 'note' ) ) );
		eq( 0, count( $note ), 'an internal note is not emailed' );
		wp_set_current_user( $u );
		$_GET['tab'] = 'messages';
		$html        = OYS_Frontend::sc_account();
		unset( $_GET['tab'] );
		ok( str_contains( $html, 'Tegyél egy takarót' ) && ! str_contains( $html, 'meniszkusz' ), 'the account shows the answer, not the internal note' );
		eq( 0, OYS_Hub::customer_unread( $u ), 'seen in the account: read' );
	} finally {
		wp_set_current_user( 0 );
	}
} );

test( 'Áron, 16 November – the Hub: the website form and a private request land in the conversation', function () {
	OYS_Hub::on_contact( array( 'name' => 'Web Látogató', 'email' => 'weblatogato@example.test', 'phone' => '+36 1 234', 'topic' => 'Kismama jóga', 'message' => 'Mikor kezdhetek?' ) );
	$t = OYS_Hub::thread_for( 0, 'weblatogato@example.test' );
	ok( $t && 0 === (int) $t->user_id && 'Web Látogató' === $t->name, 'a conversation by email address' );
	$m = OYS_Hub::messages( $t->id );
	ok( 'contact' === $m[0]->kind && str_contains( $m[0]->body, 'Mikor kezdhetek?' ) && str_contains( $m[0]->body, 'Kismama jóga' ), 'with the topic and the message' );
	$u = wp_insert_user( array( 'user_login' => 'weblatogato', 'user_email' => 'weblatogato@example.test', 'user_pass' => 'x-12345678', 'first_name' => 'Web', 'role' => 'oys_customer' ) );
	eq( (int) $t->id, (int) OYS_Hub::thread_for( $u )->id, 'when they register with that address, the conversation becomes theirs' );
	global $wpdb;
	$wpdb->insert( OYS_Install::table( 'private_requests' ), array( 'user_id' => $u, 'topic' => 'yoga', 'duration_min' => 60, 'people' => 1, 'location_type' => 'online', 'preferred' => 'Hétfő este', 'status' => 'new', 'created_at' => oys_now() ) );
	$r = OYS_Privates::get( (int) $wpdb->insert_id );
	OYS_Hub::on_private_request( $r );
	$last = array_values( array_filter( OYS_Hub::messages( $t->id ), fn( $m ) => 'request' === $m->kind ) );
	ok( $last && str_contains( $last[0]->body, 'Hétfő este' ) && (int) $last[0]->ref_id === (int) $r->id, 'the request with what was asked, linked to the request' );
} );

test( 'Áron, 14 December: a recorded class can be watched again – in the account, with an email once; on the TV', function () {
	live_on();
	$u = make_user( 'Replay' );
	$s = make_session( array( 'format' => 'online', 'in_hours' => 5 ) );
	$b = OYS_Bookings::get( OYS_Bookings::book_manual( $u, $s, 'comp', false ) );
	try {
		$s = OYS_Schedule::get( OYS_Schedule::save( array( 'starts_at' => oys_utc_plus( -3 * HOUR_IN_SECONDS ), 'ends_at' => oys_utc_plus( -2 * HOUR_IN_SECONDS ) ), $s->id ) );
		eq( array(), OYS_Live::replays_for_user( $u ), 'no recording: nothing to watch again' );
		$id = OYS_Live::rec_start( $s, 'video/mp4' )['id'];
		OYS_Live::rec_chunk( $s, $id, 0, str_repeat( 'v', 2048 ) );
		$log = sent_mails( function () use ( $s, $id ) {
			OYS_Live::rec_stop( $s, $id, 3600 );
			OYS_Live::process_one( OYS_Live::row( $s->id ) );
		} );
		$r = OYS_Live::replays_for_user( $u );
		ok( 1 === count( $r ) && (int) $r[0][0]->id === (int) $s->id && 60 === $r[0][2] && $r[0][3] === oys_ts( $s->ends_at ) + 7 * DAY_IN_SECONDS, 'recorded: the customer can watch it again, 60 minutes, for 7 days' );
		$mine = array_values( array_filter( $log, fn( $m ) => get_userdata( $u )->user_email === $m['to'] ) );
		ok( 1 === count( $mine ) && str_contains( $mine[0]['html'] ?? '', 'live=' . $s->id ) && str_contains( $mine[0]['html'] ?? '', 'b=' . $b->id ), 'the email „The recording is ready”, with their own link' );
		eq( 0, count( sent_mails( fn() => OYS_Live::process_one( OYS_Live::row( $s->id ) ) ) ), '… once' );
		wp_set_current_user( $u );
		$_GET['tab'] = 'bookings';
		$html        = OYS_Frontend::sc_account();
		unset( $_GET['tab'] );
		wp_set_current_user( 0 );
		ok( str_contains( $html, 'class="oys-replays"' ) && str_contains( $html, esc_url( OYS_Live::url( $s->id, (int) $b->id ) ) ), 'the account: „Watch again” above the bookings, with the button' );
		ok( OYS_Email_Templates::in_use( 'replay_ready' ), 'the email is listed under Emails (it can be edited or switched off)' );
		eq( 'Visszanézheted: ' . oys_session_title( $s ), OYS_I18n::with( 'hu', fn() => OYS_Email_Templates::fill( OYS_Email_Templates::get( 'replay_ready', 'hu' )['subject'], OYS_Email_Templates::vars_for( $u, $s ) ) ), 'in Hungarian: „Visszanézheted: …”' );
		$s2 = OYS_Schedule::get( OYS_Schedule::save( array( 'ends_at' => oys_utc_plus( -8 * DAY_IN_SECONDS ), 'starts_at' => oys_utc_plus( -8 * DAY_IN_SECONDS - HOUR_IN_SECONDS ) ), $s->id ) );
		eq( array(), OYS_Live::replays_for_user( $u ), 'after 7 days it is gone from the list' );
	} finally {
		OYS_Live::wipe( $s->id );
		wp_set_current_user( 0 );
		live_off();
	}
	$js  = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
	$css = (string) file_get_contents( OYS_DIR . 'assets/oys.css' );
	ok( str_contains( $js, "v.setAttribute('x-webkit-airplay', 'allow');" ) && str_contains( $js, 'v.remote.prompt().catch(castHelp);' ) && str_contains( $js, 'v.webkitShowPlaybackTargetPicker();' ), 'the recording to the TV: AirPlay on Apple, Cast on Chrome and Android' );
	ok( str_contains( $js, "menuItem(t.tv, 'tv', castHelp, 'is-tv');" ) && str_contains( $js, "var steps = { ios: t.castIos, android: t.castAndroid, pc: t.castPc };" ), 'the live class to the TV (under More): screen mirroring, the steps for this device first' );
	ok( str_contains( $js, "navigator.wakeLock.request('screen')" ) && str_contains( $js, "keepAwake(on);" ) && str_contains( $js, "document.visibilityState === 'visible' && root.classList.contains('is-live')" ), 'in the class the phone screen stays on, asked again after a tab switch, let go on leaving' );
	ok( str_contains( $css, '@media (orientation: landscape) and (max-height: 520px) {' ), 'a phone held sideways: the picture beside the chat' );
} );

test( 'Áron, 14 December: the teacher starts the recording herself; after it stops: her computer, the Drive, or as set', function () {
	$js = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
	ok( ! str_contains( $js, 'at(join.start, startRec)' ) && str_contains( $js, "recBtn.classList.toggle('is-go', !on && !rec.started);" ), 'no automatic start: „Start recording” is the first thing to press once everyone is in („a kis baszakodás ne legyen benne”)' );
	ok( str_contains( $js, 'recChoices(item.id, j);' ) && str_contains( $js, "a.setAttribute('download', '');" ) && str_contains( $js, "api('/rec/' + id + '/drive', { method: 'POST' })" ), 'after the last piece is saved: „Save to my computer”, „Save to the Drive”, or „Fine, it stays here”' );
	$calls = array();
	$put   = array();
	$fake  = function ( $pre, $args, $url ) use ( &$calls, &$put ) {
		if ( str_starts_with( $url, 'https://oauth2.googleapis.com/token' ) ) {
			$calls[] = 'token:' . ( $args['body']['grant_type'] ?? '' );
			return array( 'headers' => array(), 'body' => wp_json_encode( array( 'access_token' => 'at-' . count( $calls ), 'expires_in' => 3600, 'refresh_token' => 'rt-1', 'scope' => OYS_Drive::SCOPE ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
		}
		if ( str_starts_with( $url, OYS_Drive::API . 'about?' ) ) {
			$calls[] = 'about';
			return array( 'headers' => array(), 'body' => wp_json_encode( array( 'user' => array( 'emailAddress' => 'studio@example.test', 'displayName' => 'Olívia Stúdió' ) ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
		}
		if ( str_starts_with( $url, OYS_Drive::API . 'files' ) ) {
			$calls[] = 'folder:' . ( json_decode( $args['body'], true )['name'] ?? '' );
			return array( 'headers' => array(), 'body' => wp_json_encode( array( 'id' => 'folder-1' ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
		}
		if ( str_starts_with( $url, OYS_Drive::UPLOAD ) ) {
			$calls[] = 'session:' . ( json_decode( $args['body'], true )['name'] ?? '' ) . '|' . implode( ',', json_decode( $args['body'], true )['parents'] ?? array() );
			return array( 'headers' => array( 'location' => 'https://upload.test/s1' ), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
		}
		if ( 'https://upload.test/s1' === $url ) {
			preg_match( '#bytes (\d+)-(\d+)/(\d+)#', $args['headers']['Content-Range'], $m );
			$put[] = array( (int) $m[1], (int) $m[2], strlen( $args['body'] ) );
			if ( (int) $m[2] + 1 < (int) $m[3] ) {
				return array( 'headers' => array( 'range' => 'bytes=0-' . $m[2] ), 'body' => '', 'response' => array( 'code' => 308, 'message' => 'Resume' ), 'cookies' => array(), 'filename' => null );
			}
			return array( 'headers' => array(), 'body' => wp_json_encode( array( 'id' => 'file-1', 'webViewLink' => 'https://drive.google.com/file/d/file-1/view' ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
		}
		return $pre;
	};
	add_filter( 'pre_http_request', $fake, 7, 3 );
	$small = fn() => 262144;
	add_filter( 'oys_drive_chunk', $small );
	live_on();
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	$s     = make_session( array( 'format' => 'online', 'in_hours' => -0.5 ) );
	try {
		wp_set_current_user( $admin );
		$who = OYS_Live::who( $s );
		$rec = function () use ( $s ) {
			$id = OYS_Live::rec_start( $s, 'video/webm' )['id'];
			OYS_Live::rec_chunk( $s, $id, 0, str_repeat( 'x', 700000 ) );
			OYS_Live::rec_stop( $s, $id, 600 );
			return $id;
		};
		OYS_Settings::update( array( 'google_client_id' => 'cid.apps.googleusercontent.com', 'google_client_secret' => 'csecret', 'live_rec_after' => 'ask' ) );
		ok( OYS_Drive::configured() && ! OYS_Drive::connected(), 'the Google client set, the Drive not yet connected' );
		$a = OYS_Drive::auth_url( 'st8' );
		ok( str_contains( $a, rawurlencode( OYS_Drive::SCOPE ) ) && str_contains( $a, 'access_type=offline' ) && str_contains( $a, rawurlencode( admin_url( 'admin-post.php?action=oys_drive_callback' ) ) ), 'connecting: Google\'s consent screen with the drive.file permission only, a lasting permission, back to the site' );
		$r1 = $rec();
		$c1 = OYS_Live::rec_choices( $s, $r1, $who );
		ok( $c1['finished'] && str_contains( $c1['download'], 'dl=1' ) && ! $c1['canDrive'] && 'ask' === $c1['after'], 'a stopped recording: „Save to my computer” right away; no Drive button while the Drive is not connected' );
		$q = new WP_REST_Request( 'POST', '/oys/v1/live/' . $s->id . '/rec/' . $r1 . '/drive' );
		$q->set_param( 'id', $s->id );
		$q->set_param( 'rec', $r1 );
		ok( is_wp_error( OYS_Live::rest_rec_drive( $q ) ), '… „Save to the Drive” says the Drive is not connected yet' );
		// 19 December: „kösse össze … egy drive fiókkal …, mert a szerverről 1 hónap múlva törlődik az összes felvétel”
		if ( ! class_exists( 'OYS_Admin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/admin.php';
			require_once OYS_DIR . 'includes/admin/class-admin.php';
		}
		$GLOBALS['current_screen'] = WP_Screen::get( 'toplevel_page_oys-dashboard' );
		ob_start();
		OYS_Admin::drive_notice();
		$note = ob_get_clean();
		ok( str_contains( $note, 'data-drive-notice' ) && str_contains( $note, 'page=oys-settings#live' ) && str_contains( $note, max( 1, (int) OYS_Settings::get( 'live_keep_days' ) ) . ' days' ), 'a recording on the server and no Drive: the Studio\'s pages ask for one (the days until the server deletes it)' );
		ok( in_array( array( (int) $s->id, $r1 ), OYS_Drive::server_only(), true ) && 0 === OYS_Drive::queue_all(), '… the recording is only on the server, and nothing can go to the Drive yet' );
		eq( array( 'email' => '', 'name' => '' ), OYS_Drive::account(), '… no account before connecting' );
		ok( true === OYS_Drive::exchange( 'code-1' ) && OYS_Drive::connected(), 'the Drive connected (the code from Google\'s consent screen)' );
		eq( array( 'email' => 'studio@example.test', 'name' => 'Olívia Stúdió' ), OYS_Drive::account(), '„melyik e-mail címmel van ez a drive?”: the connected Google account, from Google' );
		OYS_Drive::account();
		eq( 1, count( array_keys( $calls, 'about', true ) ), '… asked once, then kept with the tokens' );
		ob_start();
		OYS_Admin::drive_notice();
		eq( '', ob_get_clean(), 'connected: the Studio stops asking' );
		ob_start();
		OYS_Admin::page_settings();
		$page = ob_get_clean();
		ok( str_contains( $page, 'Connected with this Google account: studio@example.test (Olívia Stúdió)' ) && str_contains( $page, '„' . OYS_Drive::folder_name() . '”' ), 'settings: the account and the folder\'s name' );
		$left = count( OYS_Drive::server_only() ); // the test site's other classes have recordings too
		ok( str_contains( $page, 'data-drive-all' ) && str_contains( $page, sprintf( _n( 'Save the earlier recording to the Drive (%d)', 'Save the earlier recordings to the Drive (%d)', $left, 'olivia-studio' ), $left ) ) && ! str_contains( $page, 'data-drive-folder' ), '… a button for the recordings made before (how many); no folder link before the folder exists' );
		ok( OYS_Live::rec_choices( $s, $r1, $who )['canDrive'], '… now the teacher can send it to the Drive' );
		eq( array( 'drive' => 'queued' ), OYS_Live::rest_rec_drive( $q )->get_data(), '„Save to the Drive”: on its way' );
		add_filter( 'oys_drive_run_seconds', $long = fn() => 30 );
		OYS_Drive::run();
		$done = array_values( array_filter( OYS_Live::recordings( OYS_Live::row( $s->id ) ), fn( $x ) => $x['id'] === $r1 ) )[0];
		ok( 'done' === $done['drive'] && 'https://drive.google.com/file/d/file-1/view' === $done['drive_link'], 'uploaded: the recording is on the Drive, with its link' );
		ok( 3 === count( $put ) && 0 === $put[0][0] && 262143 === $put[0][1] && 699999 === $put[2][1], '… in pieces, each one going on where Google says the last one ended (a 1 GB class does not time out)' );
		ok( in_array( 'folder:' . sprintf( '%s – recordings', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ), $calls, true ) && (bool) preg_grep( '#^session:.*' . preg_quote( oys_session_title( $s ), '#' ) . '\.webm\|folder-1$#', $calls ), '… into the site\'s own folder, named by the class\'s day, time and title' );
		ok( str_contains( OYS_Live::drive_html( $done ), 'https://drive.google.com/file/d/file-1/view' ), 'after the class: „On the Drive: open”' );
		eq( 'https://drive.google.com/drive/folders/folder-1', OYS_Drive::folder_url(), '„hol találom a driveon a felvételeket?”: the folder\'s own link once it is made' );
		ob_start();
		OYS_Admin::page_settings();
		$page = ob_get_clean();
		ok( str_contains( $page, 'data-drive-folder' ) && str_contains( $page, 'href="https://drive.google.com/drive/folders/folder-1"' ) && $left - 1 === count( OYS_Drive::server_only() ) && ! in_array( array( (int) $s->id, $r1 ), OYS_Drive::server_only(), true ), 'settings: „Open the folder on the Drive”; the sent one is no longer counted as only on the server' );
		$hubr = OYS_Hub_Classes::recordings( 1000 );
		ok( 'studio@example.test' === $hubr['driveAccount'] && 'https://drive.google.com/drive/folders/folder-1' === $hubr['driveFolder'], 'the Hub\'s Recordings: which account, and its folder' );
		ok( is_wp_error( OYS_Live::rest_rec_drive( $q ) ), '… and it is not sent twice' );
		OYS_Settings::update( array( 'live_rec_after' => 'drive' ) );
		$r2   = $rec();
		$two  = array_values( array_filter( OYS_Live::recordings( OYS_Live::row( $s->id ) ), fn( $x ) => $x['id'] === $r2 ) )[0];
		ok( '' === (string) ( $two['drive'] ?? '' ), 'set to „Save it to the Drive by itself”: not part by part while the class goes on (Áron, 30 December: one file)' );
		global $wpdb;
		$aged = array_map( fn( $x ) => array_merge( $x, array( 'last' => time() - 300 ) ), OYS_Live::recordings( OYS_Live::row( $s->id ) ) );
		$wpdb->update( OYS_Live::table(), array( 'recordings' => wp_json_encode( $aged ) ), array( 'session_id' => (int) $s->id ) );
		OYS_Live_Fast::finish( (int) $s->id ); // after the class: its parts joined, then
		$two  = array_values( array_filter( OYS_Live::recordings( OYS_Live::row( $s->id ) ), fn( $x ) => $x['id'] === $r2 ) )[0];
		ok( 'queued' === ( $two['drive'] ?? '' ) && 'drive' === OYS_Live::rec_choices( $s, $r2, $who )['after'], '… once the class is finished, it goes to the Drive without asking' );
		OYS_Settings::update( array( 'live_rec_after' => 'site' ) );
		$r3    = $rec();
		$three = array_values( array_filter( OYS_Live::recordings( OYS_Live::row( $s->id ) ), fn( $x ) => $x['id'] === $r3 ) )[0];
		ok( '' === ( $three['drive'] ?? '' ), '„It stays on the site”: nothing goes to the Drive by itself' );
		global $wpdb;
		$others = $wpdb->get_results( $wpdb->prepare( 'SELECT session_id, recordings FROM ' . OYS_Live::table() . ' WHERE session_id <> %d', $s->id ) ); // put back afterwards
		$mine   = array_values( array_filter( OYS_Drive::server_only(), fn( $x ) => (int) $s->id === $x[0] ) );
		eq( array( array( (int) $s->id, $r3 ) ), $mine, 'only on the server, of this class: the one that stayed on the site (the queued and the done ones are not)' );
		$all = count( OYS_Drive::server_only() );
		eq( $all, OYS_Drive::queue_all(), '„Save the earlier recordings to the Drive”: every one only on the server sets off' );
		foreach ( $others as $o ) {
			$wpdb->update( OYS_Live::table(), array( 'recordings' => $o->recordings ), array( 'session_id' => $o->session_id ) );
		}
		$three = array_values( array_filter( OYS_Live::recordings( OYS_Live::row( $s->id ) ), fn( $x ) => $x['id'] === $r3 ) )[0];
		ok( 'queued' === $three['drive'] && 0 === (int) $three['drive_tries'] && ! in_array( array( (int) $s->id, $r3 ), OYS_Drive::server_only(), true ), '… on its way, its tries counted from 0' );
		$f3 = OYS_Live::rec_dir() . '/' . $three['file'];
		OYS_Schedule::save( array( 'starts_at' => oys_utc_plus( -33 * DAY_IN_SECONDS ), 'ends_at' => oys_utc_plus( -33 * DAY_IN_SECONDS + HOUR_IN_SECONDS ) ), $s->id );
		OYS_Live::clean_up();
		ok( is_file( $f3 ) && 3 === count( OYS_Live::recordings( OYS_Live::row( $s->id ) ) ), 'past the 30 days but on its way to the Drive: the server keeps it until it is there' );
		OYS_Schedule::save( array( 'starts_at' => oys_utc_plus( -40 * DAY_IN_SECONDS ), 'ends_at' => oys_utc_plus( -40 * DAY_IN_SECONDS + HOUR_IN_SECONDS ) ), $s->id );
		OYS_Live::clean_up();
		ok( ! is_file( $f3 ) && array() === OYS_Live::recordings( OYS_Live::row( $s->id ) ), '… a week longer at most' );
		eq( array( 'Mentés a gépemre', 'Mentés a Drive-ra', 'Kérdezze meg az oktatót: a gépére vagy a Drive-ra' ), OYS_I18n::with( 'hu', fn() => array( __( 'Save to my computer', 'olivia-studio' ), __( 'Save to the Drive', 'olivia-studio' ), __( 'Ask the teacher: her computer or the Drive', 'olivia-studio' ) ) ), 'in Hungarian' );
	} finally {
		remove_filter( 'pre_http_request', $fake, 7 );
		remove_filter( 'oys_drive_chunk', $small );
		if ( isset( $long ) ) {
			remove_filter( 'oys_drive_run_seconds', $long );
		}
		wp_clear_scheduled_hook( OYS_Drive::HOOK );
		delete_option( OYS_Drive::TOKENS );
		delete_option( OYS_Drive::FOLDER );
		delete_transient( 'oys_drive_lock' );
		$GLOBALS['current_screen'] = null;
		OYS_Settings::update( array( 'google_client_id' => '', 'google_client_secret' => '', 'live_rec_after' => 'ask' ) );
		OYS_Live::wipe( $s->id );
		wp_set_current_user( 0 );
		live_off();
	}
} );

test( 'Áron, 14 December: „Óra befejezése”, full names, the room\'s order, full screen on a phone, the tools fold away', function () {
	live_on();
	try {
		$s  = make_session( array( 'format' => 'online', 'in_hours' => 3 ) );
		$u  = make_user( 'Anna' );
		update_user_meta( $u, 'last_name', 'Kiss' );
		$b  = OYS_Bookings::get( OYS_Bookings::book_manual( $u, $s, 'comp', false ) );
		$s  = OYS_Schedule::get( OYS_Schedule::save( array( 'starts_at' => oys_utc_plus( -5 * MINUTE_IN_SECONDS ), 'ends_at' => oys_utc_plus( 55 * MINUTE_IN_SECONDS ) ), $s->id ) );
		$who = OYS_Live::who( $s, $b->id, OYS_Live::sign( $s->id, $b->id ) );
		eq( 'Kiss Anna', OYS_I18n::with( 'hu', fn() => OYS_Live::who( $s, $b->id, OYS_Live::sign( $s->id, $b->id ) )['name'] ), 'the full name in the chat and on the picture, as it is said in Hungarian („mindenkinek a teljes nevén”)' );
		eq( 'Anna Kiss', OYS_I18n::with( 'en', fn() => OYS_Live::who( $s, $b->id, OYS_Live::sign( $s->id, $b->id ) )['name'] ), '… „Anna Kiss” in English' );
		eq( 'open', OYS_Live::phase( $s ), 'the class is on' );
		$j = OYS_Live::join( $s, $who );
		ok( ! is_wp_error( $j ) && oys_ts( $s->ends_at ) * 1000 === $j['end'], 'joining tells when the class ends (the teacher\'s steps)' );
		OYS_Live::ensure_row( $s );
		$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
		$req = new WP_REST_Request( 'POST', '/oys/v1/live/' . $s->id . '/end' );
		$req->set_param( 'id', $s->id );
		$req->set_param( 'b', $b->id );
		$req->set_param( 'k', OYS_Live::sign( $s->id, $b->id ) );
		ok( is_wp_error( OYS_Live::rest_end( $req ) ), 'only the teacher can end the class' );
		ok( ! OYS_Live::ended( $s->id ), '… nothing changed' );
		wp_set_current_user( $admin );
		$req2 = new WP_REST_Request( 'POST', '/oys/v1/live/' . $s->id . '/end' );
		$req2->set_param( 'id', $s->id );
		ok( ! is_wp_error( OYS_Live::rest_end( $req2 ) ) && OYS_Live::ended( $s->id ), 'the teacher ends the class' );
		ok( (bool) array_filter( lk_calls( 'DeleteRoom' ), fn( $c ) => OYS_Live::room_name( $s->id ) === $c[1]['room'] ), '… the room closes for everyone' );
		eq( 'over', OYS_Live::phase( $s ), '… the page shows the class as over' );
		eq( 'over', OYS_Live::phase( $s, true ), '… for the teacher too' );
		wp_set_current_user( 0 );
		$again = OYS_Live::join( $s, $who );
		ok( is_wp_error( $again ) && str_contains( $again->get_error_message(), 'over' ), '… and nobody gets back in' );
		eq( 'scheduled', OYS_Schedule::get( $s->id )->status, '… the class itself stays as it was (reviews, reports, the timetable)' );
		ok( 'room' !== OYS_Live::row( $s->id )->state, '… the summary is made now, not 15 minutes later' );
		OYS_Live::wipe( $s->id );
		ok( ! OYS_Live::ended( $s->id ), 'a test room started afresh opens again' );
	} finally {
		wp_set_current_user( 0 );
		live_off();
	}
	$js  = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
	$css = (string) file_get_contents( OYS_DIR . 'assets/oys.css' );
	ok( str_contains( $js, "endBtn = button(t.endClass, 'is-end', endClass, 'end', true);" ) && str_contains( $js, "if ((!rec.on && !rec.busy && !rec.queue.length) || waited > 90000) {" ) && str_contains( $js, "api('/end', { method: 'POST' })" ), '„Óra befejezése”: the music stops, the recording is closed and uploaded first, then the room ends' );
	ok( str_contains( $js, "if (err && err.code === 'oys_live_over') {" ) && str_contains( $js, "showLobby(t.ended);" ) && str_contains( $js, "setTimeout(function () { window.location.reload(); }, 3000); // the page after the class: chat, recording" ), '… the participants (their room closed, the way back in says „over”) read that the class is over, then see the page after the class' );
	ok( str_contains( $js, "var text = need ? t.stepRec : (late ? t.stepLate : t.stepOn);" ) && str_contains( $css, '.oys-live__btn.is-end.is-due { animation: oys-join 1.8s infinite; }' ), 'a line over the picture says what to do now (start the recording when everyone is in, at the end „End the class”); in the last five minutes the button pulses' );
	ok( str_contains( $js, "if (!need && !late) {" ) && str_contains( $js, "stepEl.hidden = true;" ), '… „the class is on” goes after a few seconds; the recording and the last minutes stay' );
	ok( str_contains( $js, 'score += hands[p.identity] ? 8 : 0;' ) && str_contains( $js, 'score += p.isCameraEnabled ? 2 : 0;' ) && str_contains( $js, 'el.style.order = String(-score);' ), 'the order: a raised hand, who is speaking, cameras on, then the rest' );
	ok( str_contains( $js, "root.classList.add('is-full');" ) && str_contains( $css, '.oys-live.is-live.is-full .oys-live__chat, .oys-live.is-live.is-full .oys-live__tiles { display: none !important; }' ), 'full screen on a phone (the iPhone too): the picture alone, the buttons on it' );
	eq( 'Óra befejezése', OYS_I18n::with( 'hu', fn() => __( 'End the class', 'olivia-studio' ) ), 'in Hungarian' );
} );

test( 'Áron, 15 December: the room like the modern meeting apps („túl sok információ … minden gomb egyforma”)', function () {
	$js  = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
	$css = (string) file_get_contents( OYS_DIR . 'assets/oys.css' );
	$php = (string) file_get_contents( OYS_DIR . 'includes/class-live.php' );
	ok( str_contains( $js, "b.innerHTML = '<span class=\"oys-live__ico\"></span><span class=\"oys-live__lbl\"></span>';" ) && str_contains( $css, '.oys-live__ico { position: relative; display: grid; place-items: center; width: 52px; height: 52px; border-radius: 50%;' ), 'one row of round buttons, each with an icon and a short name' );
	ok( str_contains( $js, "setBtn(mic, t.microphone, m ? 'mic' : 'micOff', m ? t.micOn : t.micOff);" ) && str_contains( $css, '.oys-live__btn.is-off .oys-live__ico { background: var(--rm-red); color: #fff; }' ), 'the microphone and the camera: the name stays, the state is in the icon and the colour (red = off)' );
	ok( str_contains( $js, "button(t.leave, 'is-leave', function () {" ) && str_contains( $js, "}, 'leave', true);" ) && str_contains( $css, '.oys-live__dock--side { position: absolute; top: .2rem; right: 0; }' ), 'Leave apart on the right, in red (no leaving by mistake)' );
	ok( str_contains( $js, "chatBtn = button(t.chat, 'is-chat', function () { setChat(!chatIsOpen(), true); }, 'chat');" ) && str_contains( $js, "return !!cfg.owner && window.matchMedia('(min-width: 900px)').matches;" ) && str_contains( $js, "localStorage.setItem('oys-live-chat', on ? '1' : '0');" ), 'the chat opens with its button: closed for the participants at first, open for the teacher on her laptop; the choice is kept' );
	ok( str_contains( $js, 'window.oysLiveChatNew(m); // in the room with the chat closed' ) && str_contains( $js, "toastTimer = setTimeout(hideToast, 6000);" ) && str_contains( $js, "b.textContent = unread > 9 ? '9+' : String(unread);" ), 'a new message with the chat closed: a count on the Chat button and a short preview (a tap opens the chat)' );
	ok( str_contains( $js, "var moreBtn = button(t.more, 'is-more', function () { togglePop(menu, moreBtn); }, 'more');" ) && str_contains( $js, "menuItem(t.muteAll, 'muteAll'," ) && str_contains( $js, "if (e.key === 'Escape') {" ), 'everything else under More (full screen, TV, camera and microphone; for the teacher: mute everyone, leave); Esc or a tap elsewhere closes it' );
	ok( str_contains( $js, "musicPop = popover('oys-live__musicpop', t.music);" ) && str_contains( $js, "recBtn = button(t.recShort, 'is-record', function () {" ) && str_contains( $js, "recBtn.classList.toggle('is-recording', on);" ), 'the teacher: Record and Music are buttons of their own, the music in its own panel, REC in the top bar' );
	ok( str_contains( $js, "clockEl.textContent = (t.minLeft || '%d').replace('%d', Math.max(1, Math.ceil((join.end - now) / 60000)));" ) && str_contains( $php, "'start'  => oys_ts( \$session->starts_at ) * 1000," ), 'the top bar: when it starts, then the minutes left (yellow in the last five), how many are in' );
	ok( str_contains( $css, '.oys-live.is-live.chat-open .oys-live__grid { grid-template-columns: minmax(0, 1fr) clamp(300px, 26vw, 372px); }' ) && str_contains( $css, "@media (max-width: 899px) and (orientation: portrait) {" ), 'the chat beside the picture on a computer, a card over the picture on a phone (the buttons stay under it)' );
	ok( str_contains( $css, '.oys-live:not(.is-live):not(.is-over) .oys-live__chat { display: none; }' ) && str_contains( $php, "'<ul class=\"oys-live__tips oys-lobby__tips\" aria-label=\"'" ), 'the waiting room alone: the card with the button and short tips, the chat waits inside' );
	eq( array( 'Kéz fel', 'Felvétel', 'Zene', 'Kamera és mikrofon', 'még 5 perc', 'Kezdés: 18:30', 'Chat bezárása' ), OYS_I18n::with( 'hu', fn() => array( __( 'Hand', 'olivia-studio' ), __( 'Record', 'olivia-studio' ), __( 'Music', 'olivia-studio' ), __( 'Camera and microphone', 'olivia-studio' ), sprintf( __( '%d min left', 'olivia-studio' ), 5 ), sprintf( __( 'Starts at %s', 'olivia-studio' ), '18:30' ), __( 'Close the chat', 'olivia-studio' ) ) ), 'in Hungarian' );
} );

test( 'Áron, 14 December: the camera and the microphone are chosen in the room (the iPhone camera, the wireless microphone)', function () {
	$js = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
	ok( str_contains( $js, "LK.Room.getLocalDevices(d[0], false)" ) && str_contains( $js, "[['videoinput', t.camera], ['audioinput', t.microphone]]" ) && str_contains( $js, 'wrap.hidden = list.length < 2;' ) && str_contains( $js, "devItem = menuItem(t.devicesTitle, 'devices', function () { togglePop(devSheet); }, 'is-devs');" ), 'two lists under More → Camera and microphone for whoever sends picture and sound, only when there is a choice' );
	ok( str_contains( $js, 'room.switchActiveDevice(kind, id)' ) && str_contains( $js, "localStorage.setItem(DEV_KEY + kind, id);" ) && str_contains( $js, "return cfg.owner ? applySavedDevices() : null;" ), '… the choice is remembered, and the teacher\'s device comes back the next time she goes live' );
	ok( str_contains( $js, "rec.restart = true; // the recorder holds the old camera / microphone" ) && str_contains( $js, "if (rec.restart) {\n\t\t\t\t\trec.restart = false;\n\t\t\t\t\trec.wanted = true;\n\t\t\t\t\tsetTimeout(startRec, 500);" ), '… a running recording goes on in a new part with the new device' );
	eq( array( 'Kamera', 'Mikrofon' ), OYS_I18n::with( 'hu', fn() => array( __( 'Camera', 'olivia-studio' ), __( 'Microphone', 'olivia-studio' ) ) ), 'in Hungarian' );
} );

test( 'Áron, 14 December (screenshots from the iPhone and the laptop): after joining, the waiting room leaves the room', function () {
	$css = (string) file_get_contents( OYS_DIR . 'assets/oys.css' );
	ok( str_contains( $css, '.oys-live [hidden], .oys-live.is-live .oys-lobby { display: none !important; }' ) && strpos( $css, '.oys-lobby { display: block !important;' ) < strpos( $css, '.oys-live [hidden]' ), 'the lobby\'s display !important no longer beats [hidden]: the waiting room goes, the picture fills the room, the countdown hides in an open room' );
	ok( str_contains( $css, '.oys-live__pop .oys-live__music .btn:hover { background: var(--rm-btn-h); }' ) && str_contains( $css, '.oys-live__btn:hover .oys-live__ico { background: var(--rm-btn-h); }' ), 'the teacher\'s buttons stay readable under the mouse („olvashatatlan a szöveg”)' );
} );

test( 'Áron, 14 December – music in the live class: „A zenét … fejleszd bele”', function () {
	$js  = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
	$php = (string) file_get_contents( OYS_DIR . 'includes/class-live.php' );
	ok( str_contains( $php, '<div class="oys-live__music" data-live-music>' ) && str_contains( $php, '<input type="file" accept="audio/*" multiple data-live-music-files>' ) && str_contains( $php, 'data-live-music-vol>' ) && str_contains( $php, 'data-live-music-room>' ), 'the teacher\'s bar: choose music files, play, next, a volume for the participants and one for the room' );
	$ob = strpos( $php, "( \$who['owner'] ? '<div class=\"oys-live__owner\" data-live-owner hidden>" );
	$mb = strpos( $php, 'data-live-music>' );
	ok( false !== $ob && false !== $mb && $ob < $mb && strpos( $php, ": '' );", $mb ) > $mb && 1 === substr_count( $php, 'data-live-music>' ), '… only the teacher has it' );
	ok( str_contains( $js, 'music.src = music.ctx.createMediaElementSource(music.el);' ) && str_contains( $js, 'music.bus.connect(music.send);' ) && str_contains( $js, 'music.monitor.connect(music.ctx.destination);' ), 'the music goes through the browser\'s mixer, not the microphone (its speech filters would cut it)' );
	ok( str_contains( $js, "publishTrack(track, { name: 'music', source: LK.Track.Source.ScreenShareAudio, audioPreset: preset, dtx: false, forceStereo: true })" ), '… to the participants as its own clean stereo track' );
	ok( str_contains( $js, 'music.send.connect(rec.mix);' ) && str_contains( $js, "if (micTrack && music.ctx && music.ctx.state === 'running') {" ) && str_contains( $js, 'tracks.push(mixed || micTrack);' ), '… and on the recording, with her voice (without the mixer: the voice alone, as before)' );
	ok( str_contains( $js, "musicCtx(); // started by this click" ) && str_contains( $js, "if (music.el) {\n\t\t\tmusicStop();" ), 'the mixer wakes with „Go live”; leaving stops the music' );
	eq( array( 'Zene kiválasztása', 'Zene indítása', 'Zene szünet', 'Résztvevőknél', 'Itt nálad' ), OYS_I18n::with( 'hu', fn() => array( __( 'Choose music', 'olivia-studio' ), __( 'Play music', 'olivia-studio' ), __( 'Pause the music', 'olivia-studio' ), __( 'For the participants', 'olivia-studio' ), __( 'Here in the room', 'olivia-studio' ) ) ), 'in Hungarian' );
	ok( str_contains( (string) file_get_contents( OYS_DIR . 'assets/live-lab.js' ), "if (tr.source !== 'screen_share_audio') { mic = tr; }" ), 'the test lab does not take the music for the microphone' );
} );

test( 'Áron, 9 December – the Hub says where each message came from: „rakj forrásmegjelölést, hogy lássuk, honnan írtak (kapcsolat űrlap, fiókon belül stb)”', function () {
	global $wpdb;
	$page  = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Kapcsolat forrásteszt', 'post_name' => 'kapcsolat-forrasteszt' ) );
	$front = get_option( 'page_on_front' );
	$show  = get_option( 'show_on_front' );
	$home  = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Kezdőlap forrásteszt' ) );
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	try {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $home );
		// the theme's contact form: the page it was sent from (the browser's referrer)
		$_REQUEST['_wp_http_referer'] = get_permalink( $page ) . ( str_contains( get_permalink( $page ), '?' ) ? '&' : '?' ) . 'oy_sent=0';
		eq( $page, oy_sent_from_page(), 'the contact form knows the page it was sent from' );
		$_REQUEST['_wp_http_referer'] = home_url( '/' );
		eq( (int) $home, oy_sent_from_page(), '… the home page too' );
		unset( $_REQUEST['_wp_http_referer'] );
		eq( 0, oy_sent_from_page(), '… and 0 when it is not known' );
		ok( str_contains( (string) file_get_contents( get_template_directory() . '/inc/shortcodes.php' ), "'page_id' => oy_sent_from_page()," ), '… and passes it on to the Hub' );
		do_action( 'oys_contact_message', array( 'name' => 'Forrás Ági', 'email' => 'forras.agi@example.test', 'phone' => '', 'topic' => '', 'message' => 'Kérdésem van.', 'page_id' => $page ) );
		do_action( 'oys_contact_message', array( 'name' => 'Forrás Ági', 'email' => 'forras.agi@example.test', 'phone' => '', 'topic' => '', 'message' => 'A főoldalról.', 'page_id' => $home ) );
		do_action( 'oys_contact_message', array( 'name' => 'Forrás Ági', 'email' => 'forras.agi@example.test', 'phone' => '', 'topic' => '', 'message' => 'Régi módon.' ) );
		$ct = OYS_Hub::thread_for( 0, 'forras.agi@example.test' );
		$cm = OYS_Hub::messages( $ct->id );
		$hu = fn( $m, $short = false ) => OYS_I18n::with( 'hu', fn() => OYS_Hub::source( $m, $short ) );
		eq( array( 'Kapcsolati űrlap · Kapcsolat forrásteszt', 'Kapcsolati űrlap · Főoldal', 'Kapcsolati űrlap' ), array_map( $hu, $cm ), 'the contact form, with its page (the home page by name), or without one for the older messages' );
		eq( 'Kapcsolati űrlap', $hu( $cm[0], true ), '… in the list: „Kapcsolati űrlap”' );
		// a customer from their account, a private request, the studio
		$u  = make_user( 'Forrasvendeg' );
		$t  = OYS_Hub::thread_for( $u );
		$ml = sent_mails( fn() => OYS_Hub::add( $t, array( 'body' => 'Szia, a fiókomból írok.', 'from_studio' => false, 'author_id' => $u ) ) );
		$wpdb->insert( OYS_Install::table( 'private_requests' ), array( 'user_id' => $u, 'topic' => 'yoga', 'duration_min' => 60, 'people' => 1, 'location_type' => 'online', 'preferred' => 'Kedd', 'status' => 'new', 'created_at' => oys_now() ) );
		$rq = OYS_Privates::get( (int) $wpdb->insert_id );
		OYS_Hub::on_private_request( $rq );
		OYS_Hub::add( $t, array( 'body' => 'Szia!', 'from_studio' => true, 'author_id' => $admin, 'notify' => false ) );
		$tm = OYS_Hub::messages( $t->id );
		eq( array( 'A fiókjából, az Üzenetek fülről', 'Egyéni óra kérés, a fiókjából', '' ), array_map( $hu, $tm ), 'their account\'s Messages tab, a private request from their account; nothing on the studio\'s own answer' );
		ok( 1 === count( $ml ) && ( str_contains( $ml[0]['html'] ?? '', 'Honnan: A fiókjából, az Üzenetek fülről' ) || str_contains( $ml[0]['html'] ?? '', 'Where from: From their account, Messages tab' ) ), 'the studio\'s email says where it came from' );
		eq( OYS_Hub::source( $tm[0] ), OYS_Hub::shape_thread_msg( $tm[0] )['source'], 'the Hub (web and app) gets it with each message' );
		wp_set_current_user( $admin );
		$tags = array_column( OYS_Hub::inbox( 'all' ), 'tag', 'key' );
		wp_set_current_user( 0 );
		eq( OYS_Hub::source( $cm[2], true ), $tags[ 't' . $ct->id ] ?? null, 'the list: where they last wrote from (contact form)' );
		eq( OYS_Hub::source( $tm[1], true ), $tags[ 't' . $t->id ] ?? null, '… (a private request, the studio\'s answer after it does not count)' );
		$js = (string) file_get_contents( OYS_DIR . 'assets/hub.js' );
		ok( str_contains( $js, "} else if ( ! m.studio && m.source ) {" ) && str_contains( $js, "esc( m.source || T.website )" ) && str_contains( (string) file_get_contents( OYS_DIR . 'assets/hub.css' ), '.hub-msg__tag--quiet' ), 'the Hub shows it on top of each customer message' );
		eq( 'Üzenet a fiókjából: Forrasvendeg', OYS_I18n::with( 'hu', fn() => sprintf( __( 'Message from their account: %s', 'olivia-studio' ), 'Forrasvendeg' ) ), 'Notifications: „Üzenet a fiókjából: …”' );
		ok( str_contains( (string) file_get_contents( OYS_DIR . 'includes/class-activity.php' ), "sprintf( __( 'Contact form: %s', 'olivia-studio' ), \$who )" ) && str_contains( (string) file_get_contents( OYS_DIR . 'includes/class-studio-app.php' ), "OYS_Hub::source( \$m, true ) . ' · '" ), '… „Kapcsolati űrlap: …”; the phone app\'s notification too' );
	} finally {
		wp_set_current_user( 0 );
		unset( $_REQUEST['_wp_http_referer'] );
		update_option( 'show_on_front', $show );
		update_option( 'page_on_front', $front );
		wp_delete_post( $page, true );
		wp_delete_post( $home, true );
	}
} );

test( 'Áron, 16 November – the Hub: class chats with unread counts, an email about them outside the class, a photo in the chat', function () {
	$s = make_session( array( 'format' => 'online', 'capacity' => 8, 'in_hours' => -30 ) );
	$u = make_user( 'Chatelo' );
	$who = array( 'owner' => false, 'booking' => (object) array( 'id' => 999999 ), 'user_id' => $u, 'name' => 'Chatelő K.' );
	$log = sent_mails( fn() => OYS_Live::post_message( $s, $who, 'Köszönöm az órát!' ) );
	eq( 1, count( $log ), 'a message after the class: the studio gets an email' );
	ok( str_contains( $log[0]['html'] ?? '', 'Köszönöm az órát!' ) && str_contains( $log[0]['html'] ?? '', 'page=oys#c' . $s->id ), 'with the message and a link to the class chat in the Hub' );
	delete_transient( 'oys_live_chat_' . md5( $s->id . '|b999999' ) );
	$again = sent_mails( fn() => OYS_Live::post_message( $s, $who, 'Még egy.' ) );
	eq( 0, count( $again ), 'one email per class per quarter hour' );
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	wp_set_current_user( $admin );
	try {
		$chat = array_values( array_filter( OYS_Hub::class_chats(), fn( $c ) => (int) $c['session']->id === (int) $s->id ) );
		eq( 2, $chat[0]['unread'] ?? -1, 'two unread messages in this class chat' );
		$id = OYS_Hub::post_to_class( $s, 'Nagyon örülök!' );
		ok( ! is_wp_error( $id ), 'the studio answers from the Hub' );
		$chat = array_values( array_filter( OYS_Hub::class_chats(), fn( $c ) => (int) $c['session']->id === (int) $s->id ) );
		eq( 0, $chat[0]['unread'], 'answered: read' );
		// a photo, resized and with a random name
		$img = imagecreatetruecolor( 2400, 1800 );
		$tmp = tempnam( sys_get_temp_dir(), 'oystest' ) . '.jpg';
		imagejpeg( $img, $tmp, 90 );
		$path = OYS_Hub::save_image( array( 'tmp_name' => $tmp, 'name' => 'IMG_1234.jpg', 'size' => filesize( $tmp ), 'error' => 0 ) );
		ok( is_string( $path ) && preg_match( '#^\d{4}/\d{2}/[0-9a-f]{32}\.jpg$#', $path ), 'saved under a random name' );
		$size = getimagesize( OYS_Hub::image_dir()[0] . '/' . $path );
		eq( 1600, max( $size[0], $size[1] ), 'resized to 1600 px' );
		$bad = tempnam( sys_get_temp_dir(), 'oystest' ) . '.jpg';
		file_put_contents( $bad, '<?php echo 1;' );
		ok( is_wp_error( OYS_Hub::save_image( array( 'tmp_name' => $bad, 'name' => 'x.jpg', 'size' => 13, 'error' => 0 ) ) ), 'not a photo: refused' );
		delete_transient( 'oys_live_chat_' . md5( $s->id . '|u' . $admin ) ); // the 2-second flood guard after the answer above
		$pid = OYS_Live::post_message( $s, array( 'owner' => true, 'booking' => null, 'user_id' => $admin, 'name' => 'Olívia' ), '', $path );
		$msg = array_values( array_filter( OYS_Live::messages( $s->id ), fn( $m ) => (int) $m->id === (int) $pid ) );
		ok( $msg && $msg[0]->image === $path && str_contains( OYS_Hub::shape_chat_msg( $msg[0] )['image'], '/oys-chat/' . $path ), 'a photo alone goes into the class chat' );
	} finally {
		wp_set_current_user( 0 );
	}
} );

test( 'Áron, 16 November – the Hub: only the studio and teachers, a teacher only their own classes; the REST routes refuse customers', function () {
	$u = make_user( 'Kivancsi' );
	wp_set_current_user( $u );
	try {
		$res = rest_do_request( new WP_REST_Request( 'GET', '/oys/v1/hub/inbox' ) );
		ok( $res->get_status() >= 401, 'a customer can\'t read the Hub' );
	} finally {
		wp_set_current_user( 0 );
	}
	$tid  = OYS_Teachers::save( array( 'name' => 'Hub Tanár', 'email' => 'hubtanar@example.test' ) );
	$tu   = wp_insert_user( array( 'user_login' => 'hubtanar', 'user_email' => 'hubtanar@example.test', 'user_pass' => 'x-12345678', 'role' => 'oys_teacher' ) );
	global $wpdb;
	$wpdb->update( OYS_Install::table( 'teachers' ), array( 'user_id' => $tu ), array( 'id' => $tid ) );
	OYS_Teachers::flush();
	$mine  = make_session( array( 'format' => 'online', 'teacher' => $tid, 'in_hours' => -40 ) );
	$other = make_session( array( 'format' => 'online', 'in_hours' => -41 ) );
	foreach ( array( $mine, $other ) as $s ) {
		$wpdb->insert( OYS_Install::table( 'live_chat' ), array( 'session_id' => $s->id, 'user_id' => 1, 'name' => 'X', 'body' => 'hello', 'created_at' => oys_now() ) );
	}
	wp_set_current_user( $tu );
	try {
		$ids = array_map( fn( $c ) => (int) $c['session']->id, OYS_Hub::class_chats() );
		ok( in_array( (int) $mine->id, $ids, true ) && ! in_array( (int) $other->id, $ids, true ), 'the teacher sees their own class chat only' );
		ok( is_wp_error( OYS_Hub::post_to_class( $other, 'x' ) ), 'and can\'t write in another teacher\'s' );
		$res = rest_do_request( new WP_REST_Request( 'GET', '/oys/v1/hub/chat/' . $other->id ) );
		eq( 404, $res->get_status(), 'not even through the REST route' );
	} finally {
		wp_set_current_user( 0 );
	}
} );

test( 'Áron, 16 November: the price cards ask for a time or sell the pass; the calendar shows the bookable 6 weeks; the waiting room counts down', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	update_option( 'oy_edition', 'hu-online' );
	try {
		oy_migrate_prices();
		$cards = oy_price_cards( 'egyeni-joga' );
		ok( str_contains( $cards, 'topic=egyeni-joga' ) && str_contains( $cards, 'length=90' ) && str_contains( $cards, 'people=2' ), 'each card asks for a time with its service, length and number of people' );
		ok( 4 === substr_count( $cards, 'oj-price__act' ) && str_contains( $cards, 'product=' ), 'and buys its 5-session pass straight away' );
	} finally {
		delete_option( 'oy_edition' );
	}
	eq( 42, (int) OYS_Settings::get( 'booking_window_days' ), 'bookable 6 weeks ahead' );
	$in   = make_session( array( 'format' => 'online', 'capacity' => 8, 'in_hours' => 24 * 10 ) );
	$out  = make_session( array( 'format' => 'online', 'capacity' => 8, 'in_hours' => 24 * 50 ) );
	$priv = make_session( array( 'format' => 'online', 'kind' => 'private', 'capacity' => 1, 'in_hours' => 24 * 11 ) );
	$html = do_shortcode( '[oys_calendar]' );
	ok( str_contains( $html, 'class="oys-cal"' ) && str_contains( $html, esc_url( oys_book_url( $in->id ) ) ), 'the calendar: a class in 10 days links to its booking' );
	ok( ! str_contains( $html, esc_url( oys_book_url( $out->id ) ) ), 'nothing beyond the 6 weeks' );
	ok( ! str_contains( $html, esc_url( oys_book_url( $priv->id ) ) ), 'no private sessions' );
	// Áron, 16 November: „A naptár csúnya, legyen lapozható” – by month, with arrows, whole weeks in every month
	$panels = array_slice( explode( '<section class="oys-cal__month"', $html ), 1 );
	ok( count( $panels ) >= 2 && count( $panels ) <= 3, 'the six weeks as two or three months' );
	ok( ! array_filter( $panels, fn( $p ) => 0 !== substr_count( $p, 'class="oys-cal__day' ) % 7 ), 'every month in whole weeks, Monday to Sunday' );
	ok( 1 === substr_count( $html, ' data-start' ) && str_contains( $panels[0], 'data-cal-go="-1" disabled' ) && str_contains( end( $panels ), 'disabled aria-hidden="true"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5l7 7-7 7"' ), 'it opens on one month; no arrow before the first or after the last' );
	$withclass = array_values( array_filter( $panels, fn( $p ) => str_contains( $p, esc_url( oys_book_url( $in->id ) ) ) ) );
	ok( $withclass && str_contains( $withclass[0], 'class="oys-cal__item' ) && str_contains( $withclass[0], 'class="session__book oys-cal__go' ), 'the class is listed under its month, with its button on its own' );
	// Áron, 16 November: „Foglalva vagy nem jo.” – a booked class says it once, with a tick, and offers the next step
	$guest = make_user( 'Naptar' );
	OYS_Bookings::book_manual( $guest, $in, 'comp', false, true, 'online' );
	$soon = make_session( array( 'format' => 'online', 'capacity' => 8, 'in_hours' => 3 ) );
	OYS_Bookings::book_manual( $guest, $soon, 'comp', false, true, 'online' );
	wp_set_current_user( $guest );
	try {
		$html  = do_shortcode( '[oys_calendar]' );
		$items = array_values( array_filter( explode( '<li class="oys-cal__item', $html ), fn( $p ) => str_starts_with( $p, ' is-mine' ) ) );
		eq( 2, count( $items ), 'both booked classes are marked as the guest\'s' );
		$label = esc_html__( 'You\'re booked', 'olivia-studio' );
		ok( ! array_filter( $items, fn( $p ) => 1 !== substr_count( $p, $label ) || str_contains( $p, 'session__status' ) || ! str_contains( $p, 'class="oys-cal__ok"' ) ), 'it says „booked” once, with a tick – no second line, no grey pill' );
		$far = current( array_filter( $items, fn( $p ) => str_contains( $p, esc_html( wp_date( oys_date_format( 'M j' ), oys_ts( $in->starts_at ) ) ) ) ) );
		ok( $far && str_contains( $far, 'session__book--mine oys-cal__go" href="' . esc_url( oys_account_url() ) . '"' ), 'a class days away: the button goes to the guest\'s bookings' );
		ok( (bool) array_filter( $items, fn( $p ) => str_contains( $p, esc_html__( 'Join the class', 'olivia-studio' ) ) ), 'an online class in a few hours: the button is the way in' );
		ok( str_contains( $html, ' has-mine' ) && str_contains( $html, '<i class="is-mine"></i>' ), 'the day in the grid shows it is the guest\'s class' );
		$card = do_shortcode( '[oys_schedule days="14"]' );
		ok( str_contains( $card, 'session__status is-booked' ) && str_contains( $card, 'session__book--mine' ), 'the class card: the tick and the same next step' );
	} finally {
		wp_set_current_user( 0 );
		OYS_Schedule::cancel_session( $soon->id, 'test' );
	}
	foreach ( array( $in, $out, $priv ) as $s ) {
		OYS_Schedule::cancel_session( $s->id, 'test' );
	}
	$s   = make_session( array( 'format' => 'online', 'capacity' => 8, 'in_hours' => 30 ) );
	$u   = make_user( 'Varo' );
	$bid = OYS_Bookings::book_manual( $u, $s, 'comp', false, true, 'online' );
	wp_set_current_user( $u );
	$_GET['live'] = $s->id;
	try {
		$page = OYS_Live::page();
	} finally {
		unset( $_GET['live'] );
		wp_set_current_user( 0 );
	}
	if ( OYS_Live::uses_live( $s ) ) {
		ok( str_contains( $page, 'data-live-count' ) && str_contains( $page, 'data-u="h"' ) && str_contains( $page, 'oys-lobby__opens' ), 'the waiting room: a countdown and when the room opens' );
	} else {
		ok( true, 'live rooms are off on this test site' );
	}
} );

test( 'Áron, 16 November – the Studio on the phone: its own link, an installable app with the logo, the guide', function () {
	eq( 'hub', OYS_Studio_App::match( '/studio/' ), '/studio/ is the Hub' );
	eq( 'hub', OYS_Studio_App::match( '/studio?open=inbox' ), 'also without the slash' );
	eq( 'guide', OYS_Studio_App::match( '/studio/utmutato/' ), '/studio/utmutato/ is the guide' );
	eq( 'guide', OYS_Studio_App::match( '/studio/' . rawurlencode( 'útmutató' ) . '/' ), 'with the accents too' );
	eq( 'manifest', OYS_Studio_App::match( '/', array( 'oys_app' => 'manifest' ) ), 'the manifest' );
	eq( 'sw', OYS_Studio_App::match( '/', array( 'oys_app' => 'sw' ) ), 'the service worker' );
	eq( '', OYS_Studio_App::match( '/studios/' ), 'other addresses are not ours' );
	eq( '', OYS_Studio_App::match( '/blog/studio/' ), 'not ours either' );
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	ok( str_ends_with( OYS_Studio_App::hub_target( 'inbox', $admin ), 'page=oys#inbox' ), '/studio/?open=inbox opens the messages' );
	ok( str_ends_with( OYS_Studio_App::hub_target( 't12', $admin ), 'page=oys#t12' ), 'and a conversation' );
	ok( str_ends_with( OYS_Studio_App::hub_target( '"><script>', $admin ), 'page=oys' ), 'anything else: just the Hub' );
	$m = OYS_Studio_App::manifest();
	ok( str_ends_with( $m['start_url'], '/studio/' ) && 'standalone' === $m['display'], 'the app starts at /studio/, in its own window' );
	eq( 3, count( $m['icons'] ), 'three icons, one maskable' );
	foreach ( array( 'icon-192.png', 'icon-512.png', 'icon-maskable-512.png', 'apple-touch-icon.png' ) as $f ) {
		$size = getimagesize( OYS_DIR . 'assets/app/' . $f );
		ok( $size && $size[0] === $size[1] && $size[0] >= 180, $f . ' is there, square' );
	}
	ok( str_contains( OYS_Studio_App::head_tags(), 'rel="manifest"' ) && str_contains( OYS_Studio_App::head_tags(), 'apple-touch-icon' ), 'the Hub page carries the manifest and the home-screen icon' );
	$sw = OYS_Studio_App::worker();
	ok( str_contains( $sw, "addEventListener('push'" ) && str_contains( $sw, 'notificationclick' ) && ! str_contains( $sw, "'fetch'" ), 'the worker shows notifications and never sits between the page and the server' );
	wp_set_current_user( $admin );
	try {
		ob_start();
		OYS_Studio_App::render_guide();
		$g = ob_get_clean();
	} finally {
		wp_set_current_user( 0 );
	}
	ok( str_contains( $g, 'Az első lépéseid' ) && str_contains( $g, 'Főképernyőhöz adás' ) && str_contains( $g, '/studio/' ), 'the guide: first steps, how to put it on the phone, the link' );
	ok( str_contains( $g, 'name="viewport"' ) && str_contains( $g, 'noindex' ), 'made for the phone, not for search engines' );
} );

test( 'Áron, 16 November – the Studio app: notifications on the phone about messages and class chats', function () {
	delete_option( OYS_Studio_App::SUBS );
	$v = OYS_Studio_App::vapid();
	ok( $v && 87 === strlen( $v['public'] ) && str_contains( $v['private'], 'PRIVATE KEY' ), 'a VAPID key pair is made on first use' );
	eq( $v['public'], OYS_Studio_App::vapid()['public'], 'and kept' );
	$jwt = explode( '.', OYS_Studio_App::jwt( 'https://push.example.test/abc', $v ) );
	eq( 3, count( $jwt ), 'a signed token for the push service' );
	eq( 64, strlen( base64_decode( strtr( $jwt[2], '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $jwt[2] ) % 4 ) % 4 ) ) ), 'ES256: a 64-byte signature' );
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	ok( ! OYS_Studio_App::subscribe( $admin, 'http://evil.test/x' ), 'only https push addresses' );
	$ep = 'https://push.example.test/send/olivia-phone';
	ok( OYS_Studio_App::subscribe( $admin, $ep, 'iPhone' ), 'her phone is switched on' );
	eq( 1, OYS_Studio_App::devices( $admin ), 'one device' );
	$pings = array();
	$fake  = function ( $pre, $args, $url ) use ( &$pings ) {
		if ( str_starts_with( $url, 'https://push.example.test/' ) ) {
			$pings[] = array( $url, $args['headers'] );
			return array( 'response' => array( 'code' => str_contains( $url, 'gone' ) ? 410 : 201, 'message' => '' ), 'body' => '', 'headers' => array(), 'cookies' => array() );
		}
		return $pre;
	};
	add_filter( 'pre_http_request', $fake, 4, 3 );
	try {
		$u = make_user( 'Pushvendeg' );
		$t = OYS_Hub::thread_for( $u );
		OYS_Hub::add( $t, array( 'body' => 'Szia! Holnap tudok jönni?', 'from_studio' => false, 'author_id' => $u ) );
		$item = OYS_Studio_App::pull( $ep );
		eq( 1, count( $item ), 'a customer writes: a notification waits for her phone' );
		ok( str_contains( $item[0]['body'] ?? '', 'Holnap tudok jönni?' ) && str_ends_with( $item[0]['url'] ?? '', '/studio/?open=t' . $t->id ), 'with the message, opening the conversation' );
		eq( array(), OYS_Studio_App::pull( $ep ), 'taken once' );
		OYS_Studio_App::flush();
		ok( count( $pings ) >= 1 && str_starts_with( $pings[0][1]['Authorization'] ?? '', 'vapid t=' ) && 'high' === ( $pings[0][1]['Urgency'] ?? '' ), 'an empty push, signed, high urgency' );
		OYS_Hub::add( $t, array( 'body' => 'Persze, várlak!', 'from_studio' => true, 'author_id' => $admin ) );
		eq( array(), OYS_Studio_App::pull( $ep ), 'her own answer: no notification' );
		$s   = make_session( array( 'format' => 'online', 'capacity' => 8, 'in_hours' => -30 ) );
		$who = array( 'owner' => false, 'booking' => (object) array( 'id' => 999998 ), 'user_id' => $u, 'name' => 'Push V.' );
		OYS_Live::post_message( $s, $who, 'Köszi a mai órát!' );
		$item = OYS_Studio_App::pull( $ep );
		ok( str_contains( $item[0]['body'] ?? '', 'Köszi a mai órát!' ) && str_ends_with( $item[0]['url'] ?? '', '/studio/?open=c' . $s->id ), 'a class chat message after the class: a notification' );
		$now = make_session( array( 'format' => 'online', 'capacity' => 8, 'in_hours' => 0 ) );
		OYS_Studio_App::on_class_chat( 0, $now, $who );
		eq( array(), OYS_Studio_App::pull( $ep ), 'during the class: none' );
		$tt  = make_teacher();
		$tlu = wp_insert_user( array( 'user_login' => 'pushtanar', 'user_email' => 'pushtanar@example.test', 'user_pass' => 'x-12345678', 'role' => 'oys_teacher' ) );
		global $wpdb;
		$wpdb->update( OYS_Install::table( 'teachers' ), array( 'user_id' => $tlu ), array( 'id' => $tt->id ) );
		OYS_Teachers::flush();
		OYS_Studio_App::subscribe( $tlu, 'https://push.example.test/send/teacher' );
		OYS_Hub::add( $t, array( 'body' => 'Még egy kérdés.', 'from_studio' => false, 'author_id' => $u ) );
		eq( array(), OYS_Studio_App::pull( 'https://push.example.test/send/teacher' ), 'a teacher hears only about their own conversations' );
		eq( 1, count( OYS_Studio_App::pull( $ep ) ), 'the studio does' );
		// Áron, 26 November: „mindig az előző értesítő jön meg, nem az aktuális” – two in one request (one push): both
		// come, the newest first, and nothing is left behind for the next push
		OYS_Studio_App::notify( $admin, 'Első', 'egy' );
		OYS_Studio_App::notify( $admin, 'Második', 'kettő' );
		$both = OYS_Studio_App::pull( $ep );
		ok( 2 === count( $both ) && 'Második' === $both[0]['title'] && 'Első' === $both[1]['title'] && '' !== (string) $both[0]['tag'], 'two waiting: both, the newest first (an older worker shows the first: the current one)' );
		OYS_Studio_App::notify( $admin, 'Harmadik', 'három' );
		$next = OYS_Studio_App::pull( $ep );
		ok( 1 === count( $next ) && 'Harmadik' === $next[0]['title'], 'the next push brings the next one, not the one before' );
		$again = OYS_Studio_App::recent( $ep );
		ok( 'Harmadik' === ( $again[0]['title'] ?? '' ) && ! empty( $again[0]['quiet'] ) && $again[0]['tag'] === $next[0]['tag'], 'a push with nothing new: the latest again, quietly, under its own tag (it replaces itself)' );
		$subs = OYS_Studio_App::subs();
		$subs[ md5( $ep ) ]['queue'] = array( array( 'title' => 'Régi', 'body' => '', 'url' => '', 'tag' => 'x', 'at' => time() - 2 * DAY_IN_SECONDS ) );
		update_option( OYS_Studio_App::SUBS, $subs, false );
		eq( array(), OYS_Studio_App::pull( $ep ), 'older than a day: no longer news' );
		$sw = OYS_Studio_App::worker();
		ok( str_contains( $sw, 'for (const item of items.slice().reverse())' ) && str_contains( $sw, "cache: 'no-store'" ), 'the worker shows every one, the newest on top' );
		OYS_Studio_App::subscribe( $admin, 'https://push.example.test/send/gone' );
		OYS_Studio_App::ping( 'https://push.example.test/send/gone' );
		ok( ! isset( OYS_Studio_App::subs()[ md5( 'https://push.example.test/send/gone' ) ] ), 'a device the push service no longer knows is forgotten' );
		wp_set_current_user( $u );
		eq( 403, rest_do_request( new WP_REST_Request( 'GET', '/oys/v1/hub/push' ) )->get_status(), 'customers have no push settings' );
		wp_set_current_user( $admin );
		$res = rest_do_request( new WP_REST_Request( 'GET', '/oys/v1/hub/push' ) );
		ok( 200 === $res->get_status() && $v['public'] === $res->get_data()['key'] && str_ends_with( $res->get_data()['link'], '/studio/' ), 'the Hub gets the key and the link' );
		$test = rest_do_request( new WP_REST_Request( 'POST', '/oys/v1/hub/push/test' ) );
		ok( $test->get_data()['devices'] >= 1, 'a test notification goes to her devices' );
		OYS_Studio_App::flush();
	} finally {
		wp_set_current_user( 0 );
		remove_filter( 'pre_http_request', $fake, 4 );
		remove_action( 'shutdown', array( 'OYS_Studio_App', 'flush' ) );
		delete_option( OYS_Studio_App::SUBS );
	}
} );

test( 'Áron, 16 November – the Hub\'s Today: valid passes, locked sessions, what expires soon', function () {
	$before = array_column( OYS_Hub::passes_summary(), 'value', 'label' );
	$u = make_user( 'Berletes' );
	$s = make_session( array( 'in_hours' => 50 ) );
	OYS_Passes::grant( $u, array( 'credits' => 5 ) );
	OYS_Passes::grant( $u, array( 'credits' => 2, 'validity_days' => 5 ) );
	$id = OYS_Bookings::book_party( $u, $s, array( 'method' => 'credit', 'guests' => array(), 'notify' => false ) );
	ok( is_int( $id ), 'booked from a pass' );
	$after = array_column( OYS_Hub::passes_summary(), 'value', 'label' );
	$valid = __( 'Valid passes', 'olivia-studio' );
	$lock  = __( 'Locked sessions', 'olivia-studio' );
	eq( (int) $before[ $valid ] + 2, (int) $after[ $valid ], 'two more valid passes' );
	eq( (int) $before[ $lock ] + 1, (int) $after[ $lock ], 'one more locked session (taken from a pass for a class ahead)' );
	$soon = array_values( array_filter( OYS_Hub::passes_summary(), fn( $r ) => __( 'Expiring in 14 days', 'olivia-studio' ) === $r['label'] ) );
	ok( $soon && 'warn' === $soon[0]['tone'], 'a pass expiring within 14 days is flagged' );
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	wp_set_current_user( $admin );
	try {
		ok( ! empty( OYS_Hub::today()['passes'] ), 'the studio sees it on the Hub\'s Today' );
	} finally {
		wp_set_current_user( 0 );
	}
	$tu = wp_insert_user( array( 'user_login' => 'berlettanar', 'user_email' => 'berlettanar@example.test', 'user_pass' => 'x-12345678', 'role' => 'oys_teacher' ) );
	wp_set_current_user( $tu );
	try {
		ok( empty( OYS_Hub::today()['passes'] ), 'a teacher does not' );
	} finally {
		wp_set_current_user( 0 );
	}
} );

test( 'Áron, 16 November (Motibro) – the Hub: the week, the attendance sheet after class, the live room fills it in, the reports', function () {
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	$s     = make_session( array( 'format' => 'online', 'capacity' => 8, 'in_hours' => -5 ) );
	$a     = make_user( 'Jelenlet A' );
	$b     = make_user( 'Jelenlet B' );
	$c     = make_user( 'Jelenlet C' );
	foreach ( array( $a, $b, $c ) as $u ) {
		OYS_Passes::grant( $u, array( 'credits' => 5, 'kind' => 'online' ) );
	}
	$ids = array();
	foreach ( array( $a, $b, $c ) as $u ) {
		$ids[ $u ] = OYS_Bookings::book_manual( $u, $s, 'comp', false, true, 'online' );
	}
	wp_set_current_user( $admin );
	try {
		$week = OYS_Hub_Classes::week( wp_date( 'Y-m-d', oys_ts( $s->starts_at ) ) );
		eq( 7, count( $week['days'] ), 'the week: Monday to Sunday' );
		$found = array_merge( ...array_map( fn( $d ) => array_column( $d['classes'], 'id' ), $week['days'] ) );
		ok( in_array( (int) $s->id, $found, true ), 'the class is in its week' );
		$card = OYS_Hub_Classes::card( $s );
		eq( 0, $card['open'], 'nothing to mark after class any more (Áron, 15 December)' );
		ok( ! in_array( (int) $s->id, array_column( OYS_Hub_Classes::to_mark(), 'id' ), true ), 'no „after class: who came?” on Today' );
		$sheet = OYS_Hub_Classes::sheet( $s );
		eq( 3, count( $sheet['people'] ), 'the sheet lists the three' );
		OYS_Hub_Classes::mark( $s, $ids[ $a ], 'attended' );
		OYS_Hub_Classes::mark( $s, $ids[ $b ], 'no_show' );
		eq( 'attended', OYS_Bookings::get( $ids[ $a ] )->status, 'one tap: here' );
		eq( 'no_show', OYS_Bookings::get( $ids[ $b ] )->status, 'one tap: did not come' );
		ok( is_wp_error( OYS_Hub_Classes::mark( $s, 999999, 'attended' ) ), 'a booking of another class is refused' );
		eq( 1, OYS_Hub_Classes::mark_rest( $s ), '„Everyone came” marks the one left' );
		eq( 'attended', OYS_Bookings::get( $ids[ $c ] )->status, 'the last one too' );
		$res = rest_do_request( new WP_REST_Request( 'GET', '/oys/v1/hub/week' ) );
		eq( 200, $res->get_status(), 'the week over REST' );
		$rep = OYS_Hub_Classes::report( wp_date( 'Y-m', oys_ts( $s->starts_at ) ) );
		$k   = array_column( $rep['kpis'], 1, 0 );
		ok( (int) $k[ __( 'Came', 'olivia-studio' ) ] >= 2 && (int) $k[ __( 'Booked but did not come', 'olivia-studio' ) ] >= 1, 'the month: who came, who did not' );
		ok( str_contains( $rep['export'], 'oys_hub_export' ), 'an Excel export link' );
	} finally {
		wp_set_current_user( 0 );
	}
	// the live room fills the sheet in: who came in attended, who did not did not come
	$s2 = make_session( array( 'format' => 'online', 'capacity' => 8, 'in_hours' => -6 ) );
	$x  = OYS_Bookings::book_manual( $a, $s2, 'comp', false, true, 'online' );
	$y  = OYS_Bookings::book_manual( $b, $s2, 'comp', false, true, 'online' );
	OYS_Hub_Classes::on_join( $s2, array( 'owner' => false, 'booking' => OYS_Bookings::get( $x ) ) );
	OYS_Hub_Classes::on_join( $s2, array( 'owner' => false, 'booking' => OYS_Bookings::get( $x ) ) );
	eq( array( (int) $x ), OYS_Hub_Classes::joined( $s2->id ), 'the room remembers who came in, once' );
	OYS_Hub_Classes::auto_attendance();
	$live = OYS_Live::uses_live( $s2 );
	eq( 'attended', OYS_Bookings::get( $x )->status, 'in the room: here' );
	eq( $live ? 'no_show' : 'attended', OYS_Bookings::get( $y )->status, $live ? 'not in the room: did not come' : 'no live room on this site: everyone booked is here' );
	$u = make_user( 'Nemstudio' );
	wp_set_current_user( $u );
	try {
		eq( 403, rest_do_request( new WP_REST_Request( 'GET', '/oys/v1/hub/reports' ) )->get_status(), 'customers get no reports' );
	} finally {
		wp_set_current_user( 0 );
	}
} );

test( 'Áron, 16 November (Motibro automations) – pushes on bookings, „who came?” after class, the morning summary, retention emails, visits and quick add on the sheet', function () {
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	$saved = get_option( OYS_Studio_App::SUBS );
	$got   = array();
	$spy   = function ( $user, $title, $body, $url, $tag, $n ) use ( &$got ) {
		$got[] = compact( 'user', 'title', 'body', 'url', 'tag', 'n' );
	};
	$fake  = fn( $pre, $args, $url ) => str_contains( $url, 'push.example.test' ) ? array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 201, 'message' => 'Created' ), 'cookies' => array() ) : $pre;
	add_action( 'oys_push_notified', $spy, 10, 6 );
	add_filter( 'pre_http_request', $fake, 4, 3 );
	try {
		update_option( OYS_Studio_App::SUBS, array(), false );
		OYS_Studio_App::subscribe( $admin, 'https://push.example.test/send/auto' );
		OYS_Hub::save_prefs( $admin, array() );
		$p = OYS_Hub::prefs( $admin );
		ok( $p['push_bookings'] && $p['push_sheet'] && $p['push_daily'], 'the three phone notifications are on by default' );

		// a customer books → the studio's phone
		$s = make_session( array( 'format' => 'online', 'capacity' => 2, 'in_hours' => 30 ) );
		$u = make_user( 'Pushfoglalo' );
		wp_set_current_user( $u );
		$bid = OYS_Bookings::book_manual( $u, $s, 'comp', false, true, 'online' );
		$hit = array_values( array_filter( $got, fn( $g ) => (int) $g['user'] === (int) $admin && str_contains( $g['title'], 'Pushfoglalo' ) ) );
		ok( $hit && str_contains( $hit[0]['url'], 'open=s' . $s->id ), 'a new booking: a push that opens the class' );
		$got = array();
		OYS_Bookings::cancel( $bid, array( 'notify' => false ) );
		ok( (bool) array_filter( $got, fn( $g ) => str_contains( $g['title'], 'Pushfoglalo' ) ), 'a cancellation: a push' );
		$got = array();
		OYS_Bookings::join_waitlist( $u, $s->id );
		ok( (bool) array_filter( $got, fn( $g ) => 'w' . $s->id === $g['tag'] ), 'someone on the waitlist: a push' );
		OYS_Bookings::leave_waitlist( $u, $s->id );
		// the studio books someone in itself → no push to itself
		wp_set_current_user( $admin );
		$got = array();
		OYS_Bookings::book_manual( make_user( 'Studiofoglal' ), $s, 'comp', false, true, 'online' );
		eq( array(), $got, 'what the studio does itself: no push' );
		// switched off
		OYS_Hub::save_prefs( $admin, array( 'push_bookings' => 0 ) );
		ok( ! OYS_Hub::prefs( $admin )['push_bookings'] && OYS_Hub::prefs( $admin )['push_daily'], 'one switch off, the others kept' );
		wp_set_current_user( make_user( 'Csendes' ) );
		$got = array();
		OYS_Bookings::book_manual( get_current_user_id(), $s, 'comp', false, true, 'online' );
		eq( array(), $got, 'bookings switched off: no push' );
		OYS_Hub::save_prefs( $admin, array( 'push_bookings' => 1 ) );
		wp_set_current_user( 0 );

		// „who came?” 10–70 minutes after the class, once
		$over = make_session( array( 'format' => 'online', 'in_hours' => -1.4 ) ); // ended about 25 minutes ago
		$v1   = make_user( 'Regi' );
		$v2   = make_user( 'Uj' );
		$old  = make_session( array( 'format' => 'online', 'in_hours' => -24 * 70 ) );
		$ob   = OYS_Bookings::book_manual( $v1, $old, 'comp', false, true, 'online' );
		OYS_Bookings::set_attendance( $ob, 'attended' );
		OYS_Bookings::book_manual( $v1, $over, 'comp', false, true, 'online' );
		OYS_Bookings::book_manual( $v2, $over, 'comp', false, true, 'online' );
		$got = array();
		OYS_Hub_Auto::sheet_reminders();
		$hit = array_values( array_filter( $got, fn( $g ) => 's' . $over->id === $g['tag'] ) );
		eq( array(), $hit, 'no „who came?” push after class any more (Áron, 15 December)' );
		$got = array();
		OYS_Hub_Auto::sheet_reminders();
		eq( array(), array_filter( $got, fn( $g ) => 's' . $over->id === $g['tag'] ), 'only once' );
		ok( str_contains( OYS_Studio_App::hub_target( 's' . $over->id, $admin ), '#s' . $over->id ), 'the app link opens the sheet' );

		// the morning summary
		$text = OYS_Hub_Auto::summary( $admin );
		ok( '' !== $text, 'the morning: the day and what is waiting' );
		$got = array();
		eq( 1, OYS_Hub_Auto::morning_send(), 'the morning push goes to the phone' );
		update_option( 'oys_daily_push', wp_date( 'Y-m-d' ), false );
		$got = array();
		OYS_Hub_Auto::morning();
		eq( array(), $got, 'once a day' );

		// the sheet: visits, first class, quick add
		wp_set_current_user( $admin );
		$sheet = OYS_Hub_Classes::sheet( OYS_Schedule::get( $over->id ) );
		$by    = array_column( $sheet['people'], null, 'user' );
		ok( $by[ $v2 ]['first'], 'never came before: „First class”' );
		ok( ! $by[ $v1 ]['first'] && $by[ $v1 ]['away'] && str_contains( $by[ $v1 ]['visit'], '2' ), 'came before, long ago: class no. 2, back after a long time' );
		$v3 = make_user( 'Gyors' );
		OYS_Passes::grant( $v3, array( 'credits' => 3, 'kind' => 'online' ) );
		ok( true === OYS_Hub_Classes::add( OYS_Schedule::get( $over->id ), $v3 ), 'quick add after class' );
		$row = array_values( array_filter( OYS_Bookings::for_session( $over->id, array( 'attended' ) ), fn( $b ) => (int) $b->user_id === $v3 ) );
		ok( $row && 'credit' === $row[0]->paid_with, 'with their pass, marked as came' );
		ok( is_wp_error( OYS_Hub_Classes::add( OYS_Schedule::get( $over->id ), $v3 ) ), 'not twice' );
		$req = new WP_REST_Request( 'POST', '/oys/v1/hub/class/' . $over->id . '/add' );
		$req->set_body_params( array( 'user' => make_user( 'Restben' ) ) );
		eq( 200, rest_do_request( $req )->get_status(), 'quick add over REST' );
		eq( OYS_VERSION, OYS_Hub::rest_poll()->get_data()['v'], 'the open app learns the version (and reloads itself on a new one)' );
		wp_set_current_user( 0 );
	} finally {
		remove_action( 'oys_push_notified', $spy, 10 );
		remove_filter( 'pre_http_request', $fake, 4 );
		update_option( OYS_Studio_App::SUBS, $saved ?: array(), false );
		wp_set_current_user( 0 );
	}

	// the customer emails: off until the studio switches them on
	ok( ! OYS_Email_Templates::enabled( 'we_miss_you' ) && ! OYS_Email_Templates::enabled( 'weekly_digest' ), 'the two new customer emails start switched off' );
	$mails = array();
	$catch = function ( $null, $atts ) use ( &$mails ) {
		$mails[] = $atts;
		return true;
	};
	add_filter( 'pre_wp_mail', $catch, 5, 2 );
	try {
		$d = make_user( 'Lemorzsolodo' );
		foreach ( array( -24 * 50, -24 * 55 ) as $h ) {
			$x = make_session( array( 'in_hours' => $h ) );
			OYS_Bookings::set_attendance( OYS_Bookings::book_manual( $d, $x, 'comp', false, true ), 'attended' );
		}
		$now = new DateTimeImmutable( 'next tuesday 11:00', wp_timezone() );
		eq( 0, OYS_Hub_Auto::retention_send( $now )['missed'], 'switched off: nothing goes' );
		OYS_Email_Templates::save( 'we_miss_you', array( 'enabled' => 1 ) );
		OYS_Email_Templates::save( 'weekly_digest', array( 'enabled' => 1 ) );
		$mails = array();
		ok( OYS_Hub_Auto::retention_send( $now )['missed'] >= 1, '„we miss you” to those drifting away' );
		ok( (bool) array_filter( $mails, fn( $m ) => str_contains( (string) $m['to'], 'lemorzsolodo' ) ), 'to her' );
		$mails = array();
		OYS_Hub_Auto::retention_send( $now );
		eq( array(), array_filter( $mails, fn( $m ) => str_contains( (string) $m['to'], 'lemorzsolodo' ) ), 'not again for 60 days' );
		// Saturday: next week's classes, to the newsletter subscribers
		$mon = new DateTimeImmutable( 'monday next week 18:00', wp_timezone() );
		make_session( array( 'in_hours' => ( $mon->getTimestamp() - time() ) / HOUR_IN_SECONDS ) );
		$sub = make_user( 'Hirlevel' );
		update_user_meta( $sub, 'oys_marketing', '1' );
		$no  = make_user( 'Nemkeri' );
		$mails = array();
		delete_option( 'oys_weekly_digest' );
		$sat = new DateTimeImmutable( 'saturday this week 10:30', wp_timezone() );
		ok( OYS_Hub_Auto::retention_send( $sat )['weekly'] >= 1, 'Saturday: the weekly classes go out' );
		$to_sub = array_values( array_filter( $mails, fn( $m ) => str_contains( (string) $m['to'], 'hirlevel' ) ) );
		ok( $to_sub && str_contains( $to_sub[0]['message'], 'oys_unsub' ), 'to the subscriber, with the unsubscribe link' );
		eq( array(), array_filter( $mails, fn( $m ) => str_contains( (string) $m['to'], 'nemkeri' ) ), 'not to those who did not ask for the newsletter' );
		$mails = array();
		OYS_Hub_Auto::retention_send( $sat );
		eq( array(), array_filter( $mails, fn( $m ) => str_contains( (string) $m['to'], 'hirlevel' ) ), 'once a week' );
	} finally {
		remove_filter( 'pre_wp_mail', $catch, 5 );
		OYS_Email_Templates::save( 'we_miss_you', array( 'enabled' => 0 ) );
		OYS_Email_Templates::save( 'weekly_digest', array( 'enabled' => 0 ) );
	}
} );

test( 'Áron, 16 November: Motibro valid passes and class visits → the customers (history, credits), nobody emailed, a second run changes nothing', function () {
	$mails = 0;
	$count = function () use ( &$mails ) {
		$mails++;
		return true;
	};
	$pushes = 0;
	$spy    = function () use ( &$pushes ) {
		$pushes++;
	};
	add_filter( 'pre_wp_mail', $count, 1 );
	add_action( 'oys_push_notified', $spy );
	try {
		$known = make_user( 'Ismert' );
		update_user_meta( $known, 'oys_ext_id', '990001' );
		update_user_meta( $known, 'oys_ext_source', 'motibro' );
		$kmail = get_userdata( $known )->user_email;
		$visit = fn( $id, $mail, $name, $when, $title = 'Hatha flow jóga 18. kerület', $place = 'Prána Jógaközpont', $used = 'Hatha flow jóga bérlet - 5 alkalom (60p)', $money = '2300.0' ) => array(
			'Vendég neve' => $name, 'Email' => $mail, 'Vendég ID' => $id, 'Óra időpontja' => $when, 'Óra elnevezése' => $title, 'Kurzus neve' => $title,
			'Tanfolyam neve' => '', 'Oktató' => 'Teszt Oktató', 'Helyszín' => $place, 'Terem' => 'kerti terem', 'Bérletfelhasználás' => $used,
			'Órára jutó bevétel (HUF)' => $money, 'Számla' => 'Igen', 'Megjegyzés' => '',
		);
		$rows = array(
			$visit( '990001', $kmail, 'Ismert Teszt', '2025-03-03 17:45' ),
			$visit( '990002', 'uj.vendeg.motibro@example.test', 'Újvendég Anna', '2025-03-03 17:45' ),
			$visit( '990001', $kmail, 'Ismert Teszt', '2025-03-10 17:45' ),
			$visit( '990001', $kmail, 'Ismert Teszt', '2025-04-01 18:00', 'Slow flow jóga 11. kerület', 'Budai PK', 'Slow flow jóga - 1 alkalom (90p)', '5000.0' ),
			$visit( '990003', '', 'Emailnelkuli Bea', '2025-03-10 17:45' ),
			$visit( '990001', $kmail, 'Ismert Teszt', '2026-01-31 10:00', 'HANGjóga 2026.01.31. - 18. kerület', 'Prána Jógaközpont', 'HANGjóga jegy', '8000.0' ),
		);
		eq( 'visits', OYS_Import::detect( $rows ), 'the visits export is recognised by its columns' );
		$dry = OYS_Import::import_any( $rows, 'motibro', true );
		ok( 4 === $dry['classes_created'] && 6 === $dry['visits_added'] && 2 === $dry['customers_created'], 'check only: 4 classes, 6 visits, 2 new customers' );
		eq( 0, (int) count( get_users( array( 'search' => 'uj.vendeg.motibro@example.test', 'search_columns' => array( 'user_email' ) ) ) ), 'check only changes nothing' );
		$res = OYS_Import::import_any( $rows, 'motibro', false );
		ok( 4 === $res['classes_created'] && 6 === $res['visits_added'] && 2 === $res['customers_created'] && 0 === $res['skipped'], 'imported: 4 classes, 6 visits, 2 new customers' );
		$new = get_user_by( 'email', 'uj.vendeg.motibro@example.test' );
		ok( $new && 'Anna' === $new->first_name && 'Újvendég' === $new->last_name && '990002' === get_user_meta( $new->ID, 'oys_ext_id', true ), 'a new guest: „Vezetéknév Keresztnév” split, the Motibro id kept' );
		ok( str_starts_with( $new->user_registered, '2025-03-0' ), 'registered on the day of their first class there (not a new customer of today)' );
		$hist = OYS_Bookings::for_user( $known, 'past', array( 'attended' ) );
		eq( 4, count( $hist ), 'the known guest has the 4 classes in the history' );
		ok( 'import' === $hist[0]->paid_with && str_contains( (string) $hist[0]->note, 'Motibro:' ), 'marked as from the earlier system, with the Motibro pass in the note' );
		global $wpdb;
		$slow = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . OYS_Install::table( 'sessions' ) . ' WHERE title = %s', 'Slow flow jóga 11. kerület' ) );
		ok( $slow && 90 * 60 === oys_ts( $slow->ends_at ) - oys_ts( $slow->starts_at ) && str_contains( $slow->location, 'Budai PK' ) && 'studio' === $slow->format, 'the class: 90 minutes for slow flow, the place kept' );
		$hang = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . OYS_Install::table( 'sessions' ) . ' WHERE title = %s', 'HANGjóga 2026.01.31. - 18. kerület' ) );
		eq( 'event', $hang->kind, 'a dated special is an event' );
		$first = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . OYS_Install::table( 'sessions' ) . ' WHERE title = %s AND starts_at = %s', 'Hatha flow jóga 18. kerület', oys_local_to_utc( '2025-03-03 17:45:00' ) ) );
		eq( 2, (int) $first->booked, 'two people in the first class' );
		// the history counts on the attendance sheet
		$s     = make_session( array( 'format' => 'online', 'in_hours' => 30 ) );
		$v     = OYS_Hub_Classes::visits( $s, array( $known ) );
		ok( ! $v[ $known ]['first'] && str_contains( $v[ $known ]['line'], '5' ), 'online, the known guest comes for the 5th time, not the first' );
		$again = OYS_Import::import_any( $rows, 'motibro', false );
		ok( 0 === $again['classes_created'] && 0 === $again['visits_added'] && 6 === $again['visits_there'], 'a second run changes nothing' );

		// valid passes (Olívia, 16 November): what is left is collected, not bookable online; redeemable by value
		$prow = fn( $mail, $used, $locked, $left, $exp ) => array( 'Vendég' => 'Ismert Teszt', 'Email' => $mail, 'Felhasznált alkalmak' => $used, 'Zárolt alkalmak' => $locked, 'Hátralévő alkalmak' => $left, 'Lejárat' => $exp, 'Bérlet neve' => 'Hatha flow jóga bérlet - 5 alkalom (60p)', 'Oktató' => 'Teszt Oktató' );
		$passes = array( $prow( $kmail, 2, 1, 2, '2027-01-15' ), $prow( 'uj.vendeg.motibro@example.test', 0, 0, 5, '2027-03-01' ), $prow( 'nincs.ilyen@example.test', 1, 0, 4, '2027-02-01' ) );
		eq( 'passes', OYS_Import::detect( $passes ), 'the passes export is recognised' );
		$p = OYS_Import::import_any( $passes, 'motibro', false );
		ok( 'held' === $p['mode'] && 3 === $p['created'] && 11 === $p['credits'] && 1 === $p['locked'], 'three passes collected, 11 sessions left, 1 locked in Motibro' );
		eq( 0, OYS_Passes::available_for( $known, $s, 'online' ), 'not bookable online' );
		$held = OYS_Held::for_user( $known );
		ok( 1 === count( $held ) && 2 === $held[0]['left'] && 230000 === $held[0]['per_cents'] && 460000 === OYS_Held::value_cents( $held[0] ), 'collected for the studio: 2 sessions, worth what they paid there (2 × 2 300 Ft)' );
		ok( (bool) get_user_by( 'email', 'nincs.ilyen@example.test' ), 'a pass holder not here yet becomes a customer' );
		[ $hn, $hs ] = OYS_Held::totals();
		ok( $hn >= 3 && $hs >= 11, 'the totals on the Hub' );
		wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
		ok( 2 === OYS_Hub::customer_card( $known )['held'][0]['left'], 'the Hub card shows it when the customer writes' );
		ok( (bool) array_filter( OYS_Hub::passes_summary(), fn( $t ) => 'tag' === $t['icon'] && str_contains( $t['value'], '11' ) ), 'and a tile on Today' );
		wp_set_current_user( 0 );
		$same = OYS_Import::import_any( $passes, 'motibro', false );
		eq( 3, $same['unchanged'], 'the same file again changes nothing' );
		$passes[0] = $prow( $kmail, 3, 0, 1, '2027-01-15' );
		$upd       = OYS_Import::import_any( $passes, 'motibro', false );
		ok( 1 === $upd['updated'] && 1 === OYS_Held::for_user( $known )[0]['left'], 'a newer export (one more used there) updates it' );
		// the end of November: what is left becomes online credits until 27 January (or the pass's own later day)
		$late = OYS_Import::import_any( array( $passes[0], $passes[1] ), 'motibro', false, 'passes', '2027-01-27' );
		ok( 'online' === $late['mode'] && 2 === $late['created'] && 1 === $late['missing'], 'online until 27 January; the pass no longer in the export is flagged' );
		eq( 1, OYS_Passes::available_for( $known, $s, 'online' ), 'now bookable online: the 1 left' );
		$pass = OYS_Passes::for_user( $known, true )[0];
		ok( '2027-01-27' === wp_date( 'Y-m-d', oys_ts( $pass->expires_at ) ) && 'motibro' === $pass->source && 1 === (int) $pass->expiry_notice_sent, 'until 27 January, no expiry email' );
		$newp = OYS_Passes::for_user( $new->ID, true )[0];
		eq( '2027-03-01', wp_date( 'Y-m-d', oys_ts( $newp->expires_at ) ), 'a pass valid longer keeps its own day' );
		eq( array(), OYS_Held::for_user( $known ), 'no longer in the list to redeem' );
		$again = OYS_Import::import_any( array( $passes[0], $passes[1] ), 'motibro', false, 'passes', '2027-01-27' );
		eq( 2, $again['unchanged'], 'the same late export again changes nothing' );
		// redeem by value; the earlier bookable passes moved into the list
		$third = OYS_Held::for_user( get_user_by( 'email', 'nincs.ilyen@example.test' )->ID )[0];
		ok( ! empty( $third['missing'] ), 'the one missing from the newer export is marked' );
		$r = OYS_Held::act( $third['key'], 'redeem', 'egyéni óra' );
		ok( 'redeemed' === $r['status'] && str_contains( $r['note'], 'egyéni óra' ), 'redeemed, with what for' );
		global $wpdb;
		$old = make_user( 'Regibérlet' );
		$wpdb->insert( OYS_Install::table( 'passes' ), array( 'user_id' => $old, 'product_id' => 'motibro-0123456789abcdef', 'name' => 'Hatha flow jóga bérlet - 5 alkalom (60p)', 'kind' => 'online', 'credits_total' => 5, 'credits_left' => 3, 'expires_at' => oys_utc_plus( 20 * DAY_IN_SECONDS ), 'source' => 'motibro', 'created_at' => oys_now() ) );
		$conv = OYS_Held::from_passes( 'motibro' );
		ok( $conv['held'] >= 1 && 0 === OYS_Passes::balance( $old, 'online' ) && 3 === OYS_Held::for_user( $old )[0]['left'], 'the passes imported as bookable earlier move into the list' );
	} finally {
		remove_filter( 'pre_wp_mail', $count, 1 );
		remove_action( 'oys_push_notified', $spy );
	}
	eq( 0, $mails, 'nobody was emailed' );
	eq( 0, $pushes, 'no phone notification' );
} );

test( 'Olívia, 17 November (chat): the one-to-one rule on its own line; the flow class tunes in first, arrives second, no „rövid”; „minden ászanához”', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	$data = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	$hf   = $data['classes']['hatha-flow']['content'];
	$flow = oy_flows( $hf );
	preg_match_all( '#<li><span class="oj-flow__n" aria-hidden="true">(\d)</span><p>([^<]*)#u', $flow, $st );
	ok( str_contains( $flow, 'oj-flow--n5 oj-flow--wave' ) && 5 === count( $st[0] ), 'five steps on the wave' );
	ok( str_starts_with( $st[2][0] ?? '', 'Ráhangolódunk az órára: pár percet beszélek arról a témáról, amit a jógafilozófiából hoztam' ) && str_contains( $st[2][0], 'ászanákban.' ), '1. tuning in: the theme she brings from yoga philosophy' );
	ok( str_starts_with( $st[2][1] ?? '', 'Megérkezünk: néhány perc légzés' ), '2. arriving: a few minutes of breathing' );
	ok( ! str_contains( $hf, 'rövid relaxáció' ) && str_contains( $hf, 'néhány pillanat csend és relaxáció.' ), 'no „rövid” before the relaxation' );
	ok( ! str_contains( $hf, 'pózhoz' ) && str_contains( $hf, 'minden ászanához adok könnyebb és erősebb változatot' ), '„minden ászanához”' );
	ok( str_contains( $data['pages']['schedule-pricing']['content'], 'visszakapod az alkalmat.<br>Az egyéni órát 24 órával' ), 'prices page: the one-to-one rule on its own line' );
	// the live site: the old text changes, and her own version of the paragraph (her lines, her words) follows it
	update_option( 'oy_edition', 'hu-online' );
	$p1   = 'Megérkezéssel kezdünk: néhány perc légzés, hogy a napot a nappali ajtaján kívül hagyd. Aztán fokozatosan melegítünk be: talajgyakorlatokkal.';
	$p2   = 'Az óra utolsó része lelassul: nyújtás, néhány pillanat csend és egy rövid relaxáció.';
	$p3   = 'Az óráimra kezdőket is szeretettel várok: minden pózhoz adok könnyebb és erősebb változatot.';
	$hers = 'Megérkezéssel kezdünk: néhány perc légzés, hogy a napot a nappali ajtaján kívül hagyd.<br>Aztán fokozatosan melegítünk be: talajgyakorlatok segítségével.';
	$post = get_page_by_path( 'hatha-flow', OBJECT, 'oy_class' );
	$id   = $post ? $post->ID : wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Csoportos online flow jóga', 'post_name' => 'hatha-flow' ) );
	$was  = $post ? $post->post_content : null;
	$e0   = get_option( 'oye_edits' );
	$m0   = get_option( 'oye_edits_meta' );
	try {
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => "<h2>Mi történik egy online flow jógaórán</h2>\n<p>$p1</p>\n<p>$p2</p>\n<h2>Kinek szól</h2>\n<p>$p3</p>" ) ) );
		update_option( 'oye_edits', array( 't' => array( oye_text_key( $p1 ) => $hers ), 'i' => array() ) );
		update_option( 'oye_edits_meta', array( oye_text_key( $p1 ) => array( 'def' => $p1, 'user' => 'Olívia' ) ) );
		delete_option( 'oy_1117_rev' );
		oy_migrate_1117();
		$c  = get_post_field( 'post_content', $id );
		$ed = oye_edits()['t'];
		$k1 = oye_text_key( oy_1117_swap( oy_1117_pairs()['hatha-flow']['content'], $p1 ) );
		ok( str_contains( $c, '<p>' . OY_1117_TUNE . '<br>Megérkezünk: néhány perc légzés' ) && str_contains( $c, 'csend és relaxáció.' ) && str_contains( $c, 'minden ászanához adok' ), 'live update: the page\'s own text changes' );
		ok( 1 === count( $ed ) && isset( $ed[ $k1 ] ) && $ed[ $k1 ] === OY_1117_TUNE . '<br>Megérkezünk: néhány perc légzés, hogy a napot a nappali ajtaján kívül hagyd.<br>Aztán fokozatosan melegítünk be: talajgyakorlatok segítségével.', 'her own version follows the paragraph: tuning in on a line of its own, her words kept' );
		ok( 'Olívia' === ( get_option( 'oye_edits_meta' )[ $k1 ]['user'] ?? '' ), '… and the editor still knows it as hers' );
		$page = oy_lines( oye_pass( apply_filters( 'the_content', $c ) ) );
		preg_match_all( '#<li><span class="oj-flow__n" aria-hidden="true">(\d)</span><p>([^<]*)#u', $page, $st2 );
		ok( 4 === count( $st2[0] ) && str_starts_with( $st2[2][0], 'Ráhangolódunk' ) && str_starts_with( $st2[2][1], 'Megérkezünk' ) && str_contains( $st2[2][2], 'talajgyakorlatok segítségével' ), 'on the page: 1. tuning in, 2. arriving, then her steps' );
		update_option( 'oye_edits', array( 't' => array(), 'i' => array() ) );
		$own = oy_lines( oye_pass( apply_filters( 'the_content', $c ) ) );
		preg_match_all( '#<li><span class="oj-flow__n" aria-hidden="true">(\\d)</span><p>([^<]*)#u', $own, $st3 );
		ok( 4 === count( $st3[0] ) && str_starts_with( $st3[2][0], 'Ráhangolódunk' ) && str_starts_with( $st3[2][1], 'Megérkezünk' ), 'without her version: the page\'s own lines, 1. tuning in, 2. arriving' );
		update_option( 'oye_edits', array( 't' => $ed, 'i' => array() ) );
		$n = count( $ed );
		oy_migrate_1117();
		ok( count( oye_edits()['t'] ) === $n && get_post_field( 'post_content', $id ) === $c, 'once only' );
	} finally {
		null === $was ? wp_delete_post( $id, true ) : wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $was ) ) );
		false === $e0 ? delete_option( 'oye_edits' ) : update_option( 'oye_edits', $e0 );
		false === $m0 ? delete_option( 'oye_edits_meta' ) : update_option( 'oye_edits_meta', $m0 );
		delete_option( 'oy_1117_rev' );
		delete_option( 'oy_edition' );
	}
	update_option( 'oy_edition', 'hu-online' );
	$keep = OYS_Settings::get( 'cancel_policy' );
	try {
		OYS_Settings::update( array( 'cancel_policy' => 'A csoportos órát 12 órával előtte lemondhatod. A később lemondott óra elhasználódik. Az egyéni órát 24 órával előtte lehet áttenni vagy lemondani.' ) );
		ok( str_contains( oy_cancel_note(), 'elhasználódik. If you paid for the group class' ) && str_contains( oy_cancel_note(), 'afterwards.<br>Az egyéni órát 24 órával' ), '„Lemondás:” under the timetable: the one-to-one rule starts a new line (the missed-class sentence stays with the group rule)' );
		ok( ! str_contains( oy_cancel_note( 'x', 'private' ), '<br>' ) && ! str_contains( oy_cancel_note( 'x', 'group' ), 'egyéni' ), '… a class page still shows only its own rule' );
	} finally {
		OYS_Settings::update( array( 'cancel_policy' => $keep ) );
		delete_option( 'oy_edition' );
	}
} );

test( 'Olívia, 17 November (chat): the group class page has its prices like the others; no „-tól” on any price', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	$keep = get_option( OYS_Products::OPTION );
	update_option( 'oy_edition', 'hu-online' );
	try {
		$all = array(); // only these: the group card picks the single ticket and the biggest pass on sale
		$all['t-group-1'] = array( 'name' => '1 alkalmas online jóga jegy', 'kind' => 'online_pack', 'credits' => 1, 'validity_days' => 56, 'price_cents' => 300000, 'duration_min' => 90, 'active' => 1, 'sort' => 1 );
		$all['t-group-5'] = array( 'name' => '5 alkalmas bérlet', 'kind' => 'online_pack', 'credits' => 5, 'validity_days' => 56, 'price_cents' => 1300000, 'duration_min' => 90, 'active' => 1, 'sort' => 2 );
		$all['t-solo-60'] = array( 'name' => 'Egyéni 60', 'kind' => 'private_single', 'service' => 't-solo', 'people' => 1, 'credits' => 1, 'price_cents' => 800000, 'duration_min' => 60, 'active' => 1, 'sort' => 3 );
		update_option( OYS_Products::OPTION, $all );
		$g = do_shortcode( '[oy_prices service="group"]' );
		ok( str_contains( $g, 'oj-price oj-price--solo' ) && str_contains( $g, esc_html( oys_money( 300000 ) ) ) && str_contains( $g, esc_html( oys_money( 1300000 ) ) ) && str_contains( $g, esc_html( oys_money( 260000 ) ) ), 'the group card: one class, the 5-class pass and its price per class' );
		ok( str_contains( $g, 'product=t-group-5' ) && str_contains( $g, esc_url( oy_book_url() ) ) && str_contains( $g, esc_html__( 'In a group', 'olivia-yoga' ) ), '… book a class or buy the pass, „Csoportban”' );
		$solo = oy_price_cards( 't-solo' );
		ok( ! str_contains( $solo, 'oj-price__from' ) && ! str_contains( $g, 'oj-price__from' ) && str_contains( $solo, esc_html( oys_money( 800000 ) ) ), 'no price in a card\'s head (no „-tól”, and not twice): the rows say it' );
		$data = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
		ok( str_contains( $data['classes']['hatha-flow']['content'], "<h2>Árak</h2>\n[oy_prices service=\"group\"]\n[oy_booking_link]" ), 'the group class page: „Árak” before the booking button' );
		$post = get_page_by_path( 'hatha-flow', OBJECT, 'oy_class' );
		$id   = $post ? $post->ID : wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Csoportos online flow jóga', 'post_name' => 'hatha-flow' ) );
		$was  = $post ? $post->post_content : null;
		try {
			wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => "<h2>Online, élőben</h2>\n<p>Élő.</p>\n[oy_booking_link]" ) ) );
			delete_option( 'oy_1117_rev' );
			oy_migrate_1117();
			$c = get_post_field( 'post_content', $id );
			ok( 1 === substr_count( $c, '<h2>Árak</h2>' ) && strpos( $c, '[oy_prices service="group"]' ) < strpos( $c, '[oy_booking_link]' ), 'live update: the prices on the group class page, once' );
		} finally {
			null === $was ? wp_delete_post( $id, true ) : wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $was ) ) );
			delete_option( 'oy_1117_rev' );
		}
	} finally {
		false === $keep ? delete_option( OYS_Products::OPTION ) : update_option( OYS_Products::OPTION, $keep );
		delete_option( 'oy_edition' );
	}
} );

test( 'Olívia and Áron, 17 November: stretching and relaxation explain how it works (payment too); the questions keep the tapped one in place; touch buttons 44 px', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	$data = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	foreach ( oy_1117_how() as $slug => $text ) {
		ok( str_contains( $data['classes'][ $slug ]['content'], '<p>' . $text . '</p>' ) && str_contains( $text, 'kifizetheted' ) && str_contains( $text, 'javaslattal' ), $slug . ': the steps with the answer, accepting and paying, in her word („javaslattal”)' );
	}
	update_option( 'oy_edition', 'hu-online' );
	$made = array();
	$e0   = get_option( 'oye_edits' );
	try {
		foreach ( array_keys( oy_1117_how() ) as $slug ) {
			$p = get_page_by_path( $slug, OBJECT, 'oy_class' );
			$made[ $slug ] = $p ? array( $p->ID, $p->post_content ) : array( wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => $slug, 'post_name' => $slug ) ), null );
			wp_update_post( wp_slash( array( 'ID' => $made[ $slug ][0], 'post_content' => "<h2>Hogyan működik?</h2>\n<p>" . OY_1117_HOW_OLD . "</p>\n[oy_private_link]" ) ) );
		}
		update_option( 'oye_edits', array( 't' => array( oye_text_key( OY_1117_HOW_OLD ) => 'Kérj időpontot a fiókodban, és visszaírok egy javaslattal.' ), 'i' => array() ) );
		delete_option( 'oy_1117_rev' );
		oy_migrate_1117();
		foreach ( oy_1117_how() as $slug => $text ) {
			ok( str_contains( get_post_field( 'post_content', $made[ $slug ][0] ), '<p>' . $text . '</p>' ), 'live update: ' . $slug );
		}
		ok( ! isset( oye_edits()['t'][ oye_text_key( OY_1117_HOW_OLD ) ] ), '… and her edit of the old shared text goes' );
	} finally {
		foreach ( $made as $m ) {
			null === $m[1] ? wp_delete_post( $m[0], true ) : wp_update_post( wp_slash( array( 'ID' => $m[0], 'post_content' => $m[1] ) ) );
		}
		false === $e0 ? delete_option( 'oye_edits' ) : update_option( 'oye_edits', $e0 );
		delete_option( 'oy_1117_rev' );
		delete_option( 'oy_edition' );
	}
	ok( ! str_contains( (string) file_get_contents( get_template_directory() . '/functions.php' ), '>@oliivia_yoga<' ), 'the Instagram name without „@” („ide nem kell @”)' );
	$js  = (string) file_get_contents( get_template_directory() . '/assets/site.js' );
	ok( str_contains( $js, "closest('details > summary')" ) && str_contains( $js, 'pinned.el.getBoundingClientRect().top - pinned.top' ), 'a tapped folding title stays where it was when the open one above closes' );
	// 23 Dec: „gyiknél oldd meg a főoldalon, hogy ha lenyitom, ne ugorjon fel” – open, close and correct in one step
	ok( str_contains( $js, "if (opening) Array.prototype.forEach.call(list.children, function (o) { if (o !== d && o.tagName === 'DETAILS' && o.open && o.getAttribute('name') === name) o.open = false; });" ) && str_contains( $js, "d.open = opening;\n\t\t\tsettle();" ) && str_contains( $js, "!d.classList.contains('is-static')" ), 'the questions open and close in the page script, in one step with the correction (no moment in between for any browser to show); the fixed price cards are left alone' );
	ok( str_contains( (string) file_get_contents( get_template_directory() . '/assets/site.css' ), '.faq { overflow-anchor: none; }' ), '… and the browser\'s own scroll correction does not come on top of it' );
	$css = (string) file_get_contents( get_template_directory() . '/assets/site.css' );
	ok( str_contains( $css, '@media (pointer: coarse), (max-width: 759px) { .btn, .btn--sm { min-height: 44px; } .oys-waiver > summary { display: flex; align-items: center; min-height: 44px; } }' ), 'buttons and the agreement\'s title at least 44 px high on a touch screen (tablets too)' );
} );


test( 'Áron 26 Nov: newsletter signup on the studio\'s sites – double opt-in, sent from here, one letter per address, unsubscribe, 30 days', function () {
	global $wpdb;
	$r1  = null;
	$log = sent_mails( function () use ( &$r1 ) { $r1 = OYS_Newsletter::subscribe( 'Anna.Teszt@Example.test', 'Anna', 'hu-esemenyek', 'https://oliviajoga.hu/esemenyek' ); } );
	eq( 'sent', $r1, 'a new address: the confirmation goes out' );
	$row = OYS_Newsletter::list_by_email( 'anna.teszt@example.test' );
	ok( $row && 'pending' === $row->status && 'hu-esemenyek' === $row->source, 'waits for the click, with where it came from' );
	ok( 1 === count( $log ) && str_contains( $log[0]['html'], 'oys_nl_confirm=' . $row->id . '.' ), 'the email has the confirmation link' );
	eq( 'wait', OYS_Newsletter::subscribe( 'anna.teszt@example.test' ), 'signing up again within 10 minutes: no second email' );
	ok( ! in_array( (int) $row->id, array_map( fn( $r ) => (int) $r->id, OYS_Newsletter::list_recipients() ), true ), 'not confirmed: no newsletter' );
	preg_match( '/oys_nl_confirm=([0-9]+\.[a-f0-9]+)/', $log[0]['html'], $m );
	add_filter( 'wp_die_handler', fn() => function ( $msg, $t, $args ) { throw new RuntimeException( 'die:' . ( $args['response'] ?? 0 ) ); } );
	$_GET['oys_nl_confirm'] = $row->id . '.bad';
	try { OYS_Newsletter::maybe_list_link(); } catch ( RuntimeException $e ) { eq( 'die:400', $e->getMessage(), 'a forged link is refused' ); }
	$_GET['oys_nl_confirm'] = $m[1];
	try { OYS_Newsletter::maybe_list_link(); } catch ( RuntimeException $e ) { eq( 'die:200', $e->getMessage(), 'the thank-you page' ); }
	unset( $_GET['oys_nl_confirm'] );
	eq( 'confirmed', OYS_Newsletter::list_get( $row->id )->status, 'confirmed' );
	eq( 'already', OYS_Newsletter::subscribe( 'anna.teszt@example.test' ), 'already subscribed' );
	// a customer with the tick whose address is on the list too: one letter
	$c   = make_user( 'Cili' );
	update_user_meta( $c, 'oys_marketing', '1' );
	$cid = OYS_Newsletter::list_add( get_userdata( $c )->user_email );
	$id  = OYS_Newsletter::save( array( 'subject' => 'Hírek', 'body' => "Szia {first_name}!\n\nÚj esemény." ) );
	$n   = OYS_Newsletter::send( $id );
	$log = sent_mails( fn() => OYS_Newsletter::process_queue( 1000 ) );
	$to  = array_column( $log, 'to' );
	ok( in_array( 'anna.teszt@example.test', $to, true ), 'the confirmed address gets the newsletter' );
	eq( 1, count( array_keys( $to, get_userdata( $c )->user_email, true ) ), 'a customer on the list too: one letter' );
	eq( $n, count( $log ), 'as many went out as were counted' );
	$mine = array_values( array_filter( $log, fn( $x ) => 'anna.teszt@example.test' === $x['to'] ) )[0];
	ok( str_contains( $mine['html'], 'Szia Anna!' ) && str_contains( $mine['html'], 'oys_nl_unsub=' . $row->id . '.' ), 'her name, her own unsubscribe link' );
	preg_match( '/oys_nl_unsub=([0-9]+\.[a-f0-9]+)/', $mine['html'], $m );
	$_GET['oys_nl_unsub'] = $m[1];
	try { OYS_Newsletter::maybe_list_link(); } catch ( RuntimeException $e ) { eq( 'die:200', $e->getMessage(), 'unsubscribed with one click' ); }
	unset( $_GET['oys_nl_unsub'] );
	remove_all_filters( 'wp_die_handler' );
	eq( 'unsubscribed', OYS_Newsletter::list_get( $row->id )->status, 'off the list' );
	update_user_meta( $c, 'oys_marketing', '' );
	eq( 'unsubscribed', OYS_Newsletter::list_get( $cid )->status, 'a customer who unticks in the account is off the list too' );
	// 30 days (the privacy notice): unconfirmed and unsubscribed addresses go
	$wpdb->update( OYS_Install::table( 'subscribers' ), array( 'unsub_at' => gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ) ), array( 'id' => $row->id ) );
	OYS_Newsletter::subscribe( 'bea@example.test' );
	OYS_Newsletter::subscribe( 'cecil@example.test' );
	$bea = OYS_Newsletter::list_by_email( 'bea@example.test' );
	$cec = OYS_Newsletter::list_by_email( 'cecil@example.test' );
	$wpdb->update( OYS_Install::table( 'subscribers' ), array( 'mailed_at' => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ) ), array( 'id' => $cec->id ) );
	OYS_Newsletter::list_cleanup();
	ok( ! OYS_Newsletter::list_get( $row->id ) && ! OYS_Newsletter::list_get( $cec->id ) && OYS_Newsletter::list_get( $bea->id ), 'unsubscribed or unconfirmed for 30 days: deleted; a fresh signup stays' );
} );

test( 'Áron 26 Nov: the signup form posted from oliviajoga.hu – back to the form, consent, robots, a foreign address, at most 6 an hour', function () {
	add_filter( 'oys_newsletter_back_hosts', $hosts = fn( $h ) => array_merge( (array) $h, array( 'oliviajoga.hu' ) ) );
	$_SERVER['REMOTE_ADDR'] = '203.0.113.' . wp_rand( 10, 250 );
	$go = function ( array $post ) {
		$_POST = $post;
		$to    = '';
		$f     = function ( $loc ) use ( &$to ) { $to = $loc; throw new RuntimeException( 'redirect' ); };
		add_filter( 'wp_redirect', $f, 1 );
		try { OYS_Newsletter::handle_subscribe(); } catch ( RuntimeException $e ) { unset( $e ); }
		remove_filter( 'wp_redirect', $f, 1 );
		$_POST = array();
		return $to;
	};
	$back = 'https://oliviajoga.hu/esemenyek#hirlevel-esemenyek';
	eq( 'https://oliviajoga.hu/esemenyek?hirlevel=ok#hirlevel-esemenyek', $go( array( 'email' => 'dia@example.test', 'consent' => '1', 'source' => 'hu-esemenyek', 'back' => $back ) ), 'back to the same form on oliviajoga.hu, „ok”' );
	ok( OYS_Newsletter::list_by_email( 'dia@example.test' ), 'the signup is saved here' );
	eq( 'https://oliviajoga.hu/esemenyek?hirlevel=hiba#hirlevel-esemenyek', $go( array( 'email' => 'eva@example.test', 'source' => 'hu-esemenyek', 'back' => $back ) ), 'no consent: not saved' );
	ok( ! OYS_Newsletter::list_by_email( 'eva@example.test' ), '… and nothing saved' );
	$go( array( 'email' => 'robot@example.test', 'consent' => '1', 'website' => 'spam', 'back' => $back ) );
	ok( ! OYS_Newsletter::list_by_email( 'robot@example.test' ), 'a robot filling the hidden field: nothing saved' );
	$evil = $go( array( 'email' => 'fia@example.test', 'consent' => '1', 'back' => 'https://evil.example/x' ) );
	eq( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( $evil, PHP_URL_HOST ), 'a foreign address to come back to: back to this site instead' );
	$last = '';
	for ( $i = 0; $i < 6; $i++ ) {
		$last = $go( array( 'email' => 'many' . $i . '@example.test', 'consent' => '1', 'back' => $back ) );
	}
	ok( str_contains( $last, 'hirlevel=hiba' ) && ! OYS_Newsletter::list_by_email( 'many5@example.test' ), 'at most 6 signups an hour from one connection' );
	remove_filter( 'oys_newsletter_back_hosts', $hosts );
	$f = OYS_Newsletter::form_html( array( 'source' => 'online-lablec', 'title' => 'Hírlevél', 'back' => 'https://oliviajoga.online/' ) );
	ok( str_contains( $f, 'name="action" value="oys_nl_subscribe"' ) && str_contains( $f, 'name="consent" value="1" required' ) && str_contains( $f, 'name="website" tabindex="-1"' ) && str_contains( $f, 'value="online-lablec"' ), 'the form: consent required, the robot trap, where it was filled in' );
	ok( ! str_contains( $f, 'live online' ) && ! str_contains( OYS_Email_Templates::get( 'newsletter_confirm' )['message'], 'live online' ) && ! str_contains( (string) file_get_contents( get_template_directory() . '/footer.php' ), 'live online classes' ), 'the newsletter texts: events and workshops, no live online classes (Áron: „az élő online órákat szedjük ki”)' );
	ok( str_contains( (string) file_get_contents( get_template_directory() . '/footer.php' ), "OYS_Newsletter::form_html( array( 'source' => 'online-lablec'" ), 'the online site\'s footer has the signup („a footerbe is rakd be”)' );
	ok( str_contains( (string) file_get_contents( get_template_directory() . '/assets/online.css' ), '.footer__nl .oys-nl__title { font-family: var(--f-display); font-weight: 400; text-transform: uppercase; letter-spacing: .08em;' ), 'the footer\'s „Hírlevél”: wider letters, no faux bold („nagyobb táv a betűk között”)' );
} );

test( 'Áron 26 Nov: the newsletter to people chosen one by one, their sessions left next to them; Hungarian AI drafts; save and test', function () {
	$a = make_user( 'Aliz' );   // no tick, 3 sessions online
	$b = make_user( 'Bori' );   // the newsletter tick
	$c = make_user( 'Csilla' ); // no tick, sessions from Motibro
	update_user_meta( $b, 'oys_marketing', '1' );
	OYS_Passes::grant( $a, array( 'credits' => 3 ) );
	OYS_Held::put( 'motibro-test-nl', $c, array( 'name' => '5 alkalmas bérlet', 'used' => 3, 'locked' => 0, 'left' => 2, 'expires' => '2026-12-31' ) );
	$list = array_column( OYS_Newsletter::pick_list(), null, 'email' );
	$pa   = $list[ strtolower( get_userdata( $a )->user_email ) ] ?? array();
	ok( 'user' === ( $pa['type'] ?? '' ) && empty( $pa['subscribed'] ) && 3 === ( $pa['online'] ?? 0 ), 'a guest without the tick is on the list, with 3 sessions online' );
	ok( ! empty( $list[ strtolower( get_userdata( $b )->user_email ) ]['subscribed'] ), 'the subscriber is marked' );
	eq( 2, $list[ strtolower( get_userdata( $c )->user_email ) ]['held'] ?? 0, 'the sessions from Motibro still to redeem' );
	$id = OYS_Newsletter::save( array( 'subject' => 'A bérletedről', 'body' => "Szia {first_name}!\n\nInfó." ) );
	ob_start();
	( new ReflectionMethod( 'OYS_Admin', 'newsletter_pick' ) )->invoke( null, OYS_Newsletter::get( $id ) );
	$html = ob_get_clean();
	ok( preg_match( '/name="pick_users\[\]" value="' . $b . '" checked/', $html ) && preg_match( '/name="pick_users\[\]" value="' . $a . '">/', $html ), 'who asked for the newsletter is ticked at first, the others can be ticked' );
	ok( str_contains( $html, '3 sessions' ) && str_contains( $html, 'from Motibro 2, to redeem' ) && str_contains( $html, 'data-oys-pick-set="sessions"' ) && str_contains( $html, 'data-oys-pick-q' ), 'the sessions next to the names, a search, quick choices' );
	ok( is_wp_error( OYS_Newsletter::send( $id, array( 'users' => array(), 'subs' => array() ) ) ) && 'draft' === OYS_Newsletter::get( $id )->status, 'nobody chosen: not sent, still a draft' );
	eq( 2, OYS_Newsletter::send( $id, array( 'users' => array( $a, $c, $c ), 'subs' => array() ) ), 'two people chosen (once each)' );
	$to = array_column( sent_mails( fn() => OYS_Newsletter::process_queue( 1000 ) ), 'to' );
	ok( in_array( get_userdata( $a )->user_email, $to, true ) && in_array( get_userdata( $c )->user_email, $to, true ) && ! in_array( get_userdata( $b )->user_email, $to, true ), 'exactly the people chosen (without the tick too), not the subscriber who was not chosen' );
	eq( 'picked', OYS_Newsletter::get( $id )->audience, 'remembered as chosen one by one' );
	// the AI writes Hungarian on a Hungarian site („angolul írja meg a szöveget … magyarul kell lennie”)
	OYS_Settings::update( array( 'ai_api_key' => 'sk-ant-test', 'default_lang' => 'hu' ) );
	$sent = null;
	$fake = function ( $pre, $args, $url ) use ( &$sent ) {
		if ( ! str_starts_with( $url, OYS_AI::api_url() ) ) {
			return $pre;
		}
		$sent = json_decode( $args['body'], true );
		return array( 'headers' => array(), 'body' => wp_json_encode( array( 'stop_reason' => 'end_turn', 'content' => array( array( 'type' => 'text', 'text' => wp_json_encode( array( 'subject' => 'Decemberi workshop', 'preheader' => 'Gyere el', 'body' => "Szia {first_name}!\n\nÖlelés, Olívia", 'button_label' => 'Foglalok' ) ) ) ) ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	};
	add_filter( 'pre_http_request', $fake, 5, 3 );
	$d = OYS_AI::draft_newsletter( 'decemberi workshop' );
	remove_filter( 'pre_http_request', $fake, 5 );
	OYS_Settings::update( array( 'ai_api_key' => '', 'default_lang' => 'en' ) );
	ok( str_contains( $sent['system'] ?? '', 'MAGYARUL' ) && str_contains( $sent['system'], 'tegezve' ) && str_contains( $sent['system'], 'Szia {first_name}!' ) && ! str_contains( $sent['system'], 'English' ), 'the prompt asks for Hungarian, informal „te”, „Szia {first_name}!”' );
	ok( str_contains( $sent['messages'][0]['content'] ?? '', 'Órarend a következő három hétre' ), 'the timetable in Hungarian as context' );
	eq( 'Decemberi workshop', $d['subject'] ?? '', 'the draft' );
	// save and send a test to me, in one click („lehessen kiküldeni hírleveleknél tesztet is”)
	$admin = file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/admin/class-admin.php' );
	ok( str_contains( $admin, "name=\"and_test\" value=\"1\"" ) && str_contains( $admin, 'OYS_Newsletter::send_test( $id, $me )' ), 'the editor: „Save and send a test to me”' );
	$log = sent_mails( fn() => OYS_Newsletter::send_test( $id, 'olivia@example.test' ) );
	ok( 1 === count( $log ) && str_starts_with( $log[0]['subject'], '[Test] ' ), 'the test, marked as a test' );
} );

test( 'Áron 26 Nov: „Online foglalhatóvá” – what it does, the email to the guest only when asked, a test to me first', function () {
	$c = make_user( 'Dora' );
	OYS_Held::put( 'motibro-test-on', $c, array( 'name' => '5 alkalmas bérlet', 'used' => 2, 'locked' => 0, 'left' => 3, 'expires' => '2026-12-20' ) );
	$log = sent_mails( fn() => OYS_Emails::held_online( 'motibro-test-on', 'olivia@example.test', '2027-01-27' ) );
	ok( 1 === count( $log ) && 'olivia@example.test' === $log[0]['to'] && str_starts_with( $log[0]['subject'], '[Test] ' ), 'the test goes to me, marked as a test' );
	ok( str_contains( $log[0]['html'], 'Dora' ) && str_contains( $log[0]['html'], '3 sessions' ) && str_contains( $log[0]['html'], '5 alkalmas bérlet' ), '… with the guest\'s own name, sessions and pass' );
	$log = sent_mails( fn() => OYS_Held::act( 'motibro-test-on', 'online', '', '2027-01-27' ) );
	eq( 0, count( $log ), 'making them bookable online sends nothing by itself' );
	$p = OYS_Passes::for_user( $c, true );
	ok( 1 === count( $p ) && 3 === (int) $p[0]->credits_left && str_starts_with( (string) $p[0]->expires_at, '2027-01-2' ), 'the 3 sessions are an online pass in her account, until 27 January' );
	eq( '2027-01-27', OYS_Held::get( 'motibro-test-on' )['until'] ?? '', 'the day is kept for the email' );
	$log = sent_mails( fn() => OYS_Held::notify( 'motibro-test-on' ) );
	ok( 1 === count( $log ) && get_userdata( $c )->user_email === $log[0]['to'] && ! str_starts_with( $log[0]['subject'], '[Test]' ), 'then the email to the guest' );
	ok( str_contains( OYS_Held::get( 'motibro-test-on' )['note'], 'Email sent to the guest' ), 'noted on the row' );
	// the passes moved online by the import (before the list kept the day): the email takes the day and the sessions from the online pass
	$c2 = make_user( 'Erika' );
	OYS_Held::put( 'motibro-test-imp', $c2, array( 'name' => '5 alkalmas bérlet', 'used' => 1, 'locked' => 0, 'left' => 4, 'expires' => '2026-12-05' ) );
	OYS_Held::to_online( 'motibro-test-imp', '2027-01-27' );
	$all = OYS_Held::all();
	unset( $all['motibro-test-imp']['until'] );
	update_option( OYS_Held::OPTION, $all, false );
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'UPDATE ' . OYS_Install::table( 'passes' ) . " SET credits_left = 3 WHERE product_id = 'motibro-test-imp' AND user_id = %d", $c2 ) ); // she booked one since
	$log  = sent_mails( fn() => OYS_Held::notify( 'motibro-test-imp' ) );
	$want = wp_date( get_option( 'date_format' ), strtotime( '2027-01-27 12:00:00 UTC' ) );
	ok( 1 === count( $log ) && str_contains( $log[0]['html'], $want ) && str_contains( $log[0]['html'], '3 sessions' ), 'an imported pass: until 27 January, the 3 sessions left now (' . $want . ')' );
	ok( OYS_Email_Templates::in_use( 'held_online' ), 'listed on the Emails page while there are Motibro passes' );
	$box = OYS_Held::admin_box();
	ok( str_contains( $box, 'name="test" value="1"' ) && str_contains( $box, 'Email the guest' ) && str_contains( $box, 'No email goes out unless you tick' ), 'each row: a test to me, the email to the guest, and what the button does' );
	$po = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/languages/olivia-studio-hu_HU.po' );
	ok( str_contains( $po, 'msgstr "Teszt magamnak"' ) && str_contains( $po, 'Érvényes eddig: {until}.' ), 'in Hungarian: „Teszt magamnak”, the guest\'s email' );
} );

test( 'Áron 26 Nov: „rendszerüzenetek az összes angol … az adminba angol” – the email editor opens in the site\'s language (a Hungarian site: Hungarian), the test and the save go there too', function () {
	require_once OYS_DIR . 'includes/admin/class-admin.php';
	$was = OYS_Settings::get( 'default_lang' );
	$wl  = OYS_Settings::get( 'languages' );
	OYS_Settings::update( array( 'languages' => 'hu', 'default_lang' => 'hu' ) );
	$m = new ReflectionMethod( 'OYS_Admin', 'email_lang' );
	unset( $_GET['lang'] );
	eq( array( 'hu', 'hu', 'hu' ), array( $m->invoke( null ), $m->invoke( null, '' ), $m->invoke( null, 'en' ) ), 'no ?lang (and a language the site does not offer): Hungarian, not English' );
	$src = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/admin/class-admin.php' );
	ok( ! str_contains( $src, "email_lang( wp_unslash( \$_POST['lang'] ?? 'en' ) )" ) && ! str_contains( $src, "email_lang( \$in['lang'] ?? 'en' )" ) && str_contains( $src, "esc_html( \$l['native'] )" ), 'saving, the test and „back to the original” follow it; the tabs say „Magyar”' );
	OYS_Settings::update( array( 'languages' => $wl, 'default_lang' => $was ) );
} );

test( 'Áron 26 Nov: the Motibro past closed – „akit nem hozott át most Olivia online-ra, azok kuka”; the online passes checked; a word to one guest', function () {
	$keep = get_option( OYS_Held::OPTION, array() );
	update_option( OYS_Held::OPTION, array(), false );
	$a = make_user( 'Holdon' );
	$b = make_user( 'Holdoff' );
	OYS_Held::put( 'motibro-t-on', $a, array( 'name' => '5 alkalmas', 'used' => 2, 'locked' => 0, 'left' => 3, 'expires' => '2027-02-03' ) );
	OYS_Held::put( 'motibro-t-off', $b, array( 'name' => '5 alkalmas', 'used' => 3, 'locked' => 0, 'left' => 2, 'expires' => '2027-05-05' ) );
	OYS_Held::to_online( 'motibro-t-on', '2027-02-03' );
	$res = OYS_Held::close_rest();
	eq( array( 'motibro-t-off' ), $res['closed'], 'only what was not moved online is closed' );
	ok( 'closed' === OYS_Held::get( 'motibro-t-off' )['status'] && str_contains( OYS_Held::get( 'motibro-t-off' )['note'], 'closed' ) && ! OYS_Held::for_user( $b ) && 0 === OYS_Held::totals()[0], '… kept as a record, gone from the guest\'s account and the counts' );
	ok( ! str_contains( OYS_Held::admin_box(), 'Holdoff' ), '… and from the list on the Customers page' );
	$w = OYS_Held::with_passes();
	ok( 3 === $w['motibro-t-on']['pass']['left'] && 'online' === $w['motibro-t-on']['pass']['kind'] && null === $w['motibro-t-off']['pass'], 'each online row with its pass as it is now' );
	// a word to one guest: a test to the studio (preview button), then to the guest (her own link), noted on the row
	$log = sent_mails( fn() => OYS_Held::email_customer( $a, 'Privát óra', 'Privát óra a bérletedből', "Szia {first_name}!\n\n{password_button}\n\nÖlelés", 'motibro-t-on', 'olivia@example.test' ) );
	ok( 1 === count( $log ) && 'olivia@example.test' === $log[0]['to'] && str_starts_with( $log[0]['subject'], '[Test] ' ) && str_contains( html_entity_decode( $log[0]['html'] ), 'oys_welcome=preview' ) && ! str_contains( OYS_Held::get( 'motibro-t-on' )['note'], 'Privát óra' ), 'the test copy: to the studio, a preview button, not noted' );
	$log = sent_mails( fn() => OYS_Held::email_customer( $a, 'Privát óra', 'Privát óra a bérletedből', "Szia {first_name}!\n\n{password_button}\n\nÖlelés", 'motibro-t-on' ) );
	ok( 1 === count( $log ) && get_userdata( $a )->user_email === $log[0]['to'] && str_contains( $log[0]['html'], 'Szia Holdon!' ) && str_contains( html_entity_decode( $log[0]['html'] ), 'oys_welcome=' . $a . '.' ) && str_contains( OYS_Held::get( 'motibro-t-on' )['note'], '„Privát óra”' ), 'to the guest: her name, her own one-tap link, noted on the row' );
	ok( isset( rest_get_server()->get_routes()['/oys/v1/customers/(?P<id>\d+)/email'], rest_get_server()->get_routes()['/oys/v1/customers/held/close-rest'] ), 'both over REST, for the studio' );
	// „a Viviennek 1 órára lehessen privát órára a 3 bérletét”
	$res = OYS_Held::act( 'motibro-t-on', 'private', '', '', 1 );
	$w   = OYS_Held::with_passes()['motibro-t-on']['pass'];
	ok( ! is_wp_error( $res ) && 'private' === $res['status'] && 'private' === $w['kind'] && 1 === $w['left'] && 1 === $w['total'] && str_starts_with( (string) $w['expires'], '2027-02-0' ), 'her 3 online sessions: one 60-minute private class, same last day' );
	$priv = make_session( array( 'kind' => 'private', 'format' => 'online', 'capacity' => 1 ) );
	eq( 1, OYS_Passes::available_for( $a, $priv, 'online' ), '… which pays for a private class' );
	ok( is_wp_error( OYS_Held::act( 'motibro-t-off', 'private', '', '', 1 ) ), 'only a row already moved online' );
	// „Amire Olivia nem kattintott, hogy menjen e-mail neki, ő ne kapja meg a bérletet”
	$d = make_user( 'Nomail' );
	OYS_Held::put( 'motibro-t-nomail', $d, array( 'name' => '5 alkalmas', 'used' => 1, 'locked' => 0, 'left' => 4, 'expires' => '2027-06-30' ) );
	OYS_Held::to_online( 'motibro-t-nomail', '2027-06-30' );
	$r = OYS_Held::act( 'motibro-t-nomail', 'revoke' );
	ok( ! is_wp_error( $r ) && 'closed' === $r['status'] && ! OYS_Passes::for_user( $d ) && str_contains( $r['note'], 'no email' ), 'taken back: the online pass is gone, the row closed and noted' );
	$f = make_user( 'Booked' );
	OYS_Held::put( 'motibro-t-booked', $f, array( 'name' => '5 alkalmas', 'used' => 1, 'locked' => 0, 'left' => 4, 'expires' => '2027-06-30' ) );
	OYS_Held::to_online( 'motibro-t-booked', '2027-06-30' );
	$pf = OYS_Passes::for_user( $f )[0];
	global $wpdb;
	$wpdb->insert( OYS_Install::table( 'bookings' ), array( 'session_id' => make_session( array( 'format' => 'online' ) )->id, 'user_id' => $f, 'pass_id' => $pf->id, 'status' => 'confirmed', 'created_at' => oys_now() ) );
	ok( is_wp_error( OYS_Held::act( 'motibro-t-booked', 'revoke' ) ) && 1 === count( OYS_Passes::for_user( $f ) ), 'already used for a booking: nothing changes, and it says so' );
	// „azokat javítsd ki, hogy nem 2075-ig jók”: Motibro's „never” does not win over the day the studio gives
	$c = make_user( 'Farfuture' );
	OYS_Held::put( 'motibro-t-far', $c, array( 'name' => '5 alkalmas', 'used' => 3, 'locked' => 0, 'left' => 2, 'expires' => '2075-05-17' ) );
	OYS_Held::to_online( 'motibro-t-far', '2027-01-27' );
	$fp = OYS_Held::with_passes()['motibro-t-far']['pass'];
	ok( str_starts_with( (string) $fp['expires'], '2027-01-2' ), 'moved online with a 2075 day there: valid until the day given (2027-01-27), not 2075' );
	global $wpdb;
	$wpdb->update( OYS_Install::table( 'passes' ), array( 'expires_at' => '2075-05-17 21:59:59' ), array( 'id' => $fp['id'] ) );
	$far = OYS_Held::far_passes( '2030-01-01' );
	ok( in_array( $fp['id'], array_column( $far, 'id' ), true ), 'the passes valid absurdly far ahead are listed' );
	$res = OYS_Held::set_pass_expiry( $fp['id'], '2027-01-27' );
	ok( str_starts_with( (string) $res['expires'], '2027-01-2' ) && ! in_array( $fp['id'], array_column( OYS_Held::far_passes( '2030-01-01' ), 'id' ), true ) && '2027-01-27' === OYS_Held::get( 'motibro-t-far' )['until'], '… and set to a real last day, noted on the row' );
	update_option( OYS_Held::OPTION, $keep, false );
} );

test( 'Áron 26 Nov: notes and reminders – „legyen egy emlékeztető, hogy júliusban sorsolnia kell … ami utána küldi értesítést Oliviának”', function () {
	$staff = wp_insert_user( array( 'user_login' => 'notes.staff.' . wp_rand(), 'user_email' => 'notes.staff.' . wp_rand() . '@example.test', 'user_pass' => wp_generate_password(), 'role' => 'administrator', 'display_name' => 'Olívia' ) );
	wp_set_current_user( $staff );
	delete_option( OYS_Notes::OPT );
	$local = wp_date( 'Y-m-d', time() + 200 * DAY_IN_SECONDS ) . ' 09:00';
	$id    = OYS_Notes::save( array( 'title' => 'Félévi sorsolás: privát óra', 'text' => "Akik a legtöbbet jártak.\nKimutatás a Hubban.", 'due' => $local, 'repeat' => 'half', 'user' => $staff ) );
	$n     = OYS_Notes::get( $id );
	eq( $local, wp_date( 'Y-m-d H:i', oys_ts( $n['due'] ) ), 'the time is kept in the site\'s time zone (9:00 stays 9:00)' );
	ok( 'half' === $n['repeat'] && $staff === $n['user'] && '' === $n['sent'], 'every half year, for her' );
	eq( '', OYS_Notes::save( array( 'title' => 'Csak jegyzet' ) ) ? OYS_Notes::get( 2 )['due'] : 'x', 'no day: a plain note' );
	// due: push + email, once; a repeating one moves on half a year
	$all = OYS_Notes::all();
	$all[ $id ]['due'] = gmdate( 'Y-m-d H:i:s', time() - 60 );
	update_option( OYS_Notes::OPT, $all, false );
	$pushed = array();
	$hook   = function ( $u, $t, $b ) use ( &$pushed ) { $pushed[] = array( $u, $t, $b ); };
	add_action( 'oys_push_notified', $hook, 10, 3 );
	$log = sent_mails( fn() => OYS_Notes::run() );
	remove_action( 'oys_push_notified', $hook, 10 );
	ok( 1 === count( $pushed ) && $staff === (int) $pushed[0][0] && str_contains( $pushed[0][1], 'Félévi sorsolás' ), 'at its time: on her phone' );
	ok( 1 === count( $log ) && get_userdata( $staff )->user_email === $log[0]['to'] && str_contains( $log[0]['subject'], 'Félévi sorsolás' ) && str_contains( $log[0]['html'], 'Kimutatás a Hubban' ), '… and by email, with the note' );
	$n = OYS_Notes::get( $id );
	ok( $n['due'] > oys_utc_plus( 150 * DAY_IN_SECONDS ) && $n['due'] < oys_utc_plus( 200 * DAY_IN_SECONDS ) && '' === $n['done'], 'a half-yearly one moves on to its next time' );
	eq( 0, count( sent_mails( fn() => OYS_Notes::run() ) ), 'and does not come again until then' );
	// once: stays open as due, until ticked done
	$one = OYS_Notes::save( array( 'title' => 'Egyszeri', 'due' => wp_date( 'Y-m-d H:i', time() + 3 * DAY_IN_SECONDS ) ) );
	$soon = OYS_Notes::soon( $staff );
	ok( in_array( $one, array_column( $soon, 'id' ), true ) && ! in_array( $id, array_column( $soon, 'id' ), true ), 'the Hub\'s first page: the ones in the next 7 days' );
	OYS_Notes::done( $one );
	ok( ! in_array( $one, array_column( OYS_Notes::soon( $staff ), 'id' ), true ), 'done: off the first page' );
	// the page, the Hub, REST
	ob_start();
	OYS_Notes::page();
	$page = ob_get_clean();
	ok( str_contains( $page, 'Félévi sorsolás: privát óra' ) && str_contains( $page, 'name="due_date"' ) && str_contains( $page, 'name="repeat"' ) && str_contains( $page, 'Every half year' ), 'the page: write, when, repeat, the list' );
	$hub = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/assets/hub.js' );
	ok( str_contains( $hub, 'T.notesTitle' ) && str_contains( $hub, "B.notes + '#note-'" ) && array_key_exists( 'notes', OYS_Hub::today() ), 'the Hub shows them and links to the page' );
	$req = new WP_REST_Request( 'POST', '/oys/v1/hub/notes' );
	$req->set_body_params( array( 'title' => 'REST jegyzet', 'due' => wp_date( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ), 'user' => $staff ) );
	$res = rest_do_request( $req );
	ok( 200 === $res->get_status() && '09:00' === wp_date( 'H:i', oys_ts( $res->get_data()['due'] ) ), 'over REST too (a day alone: 9:00)' );
	wp_set_current_user( 0 );
	ok( in_array( rest_do_request( new WP_REST_Request( 'GET', '/oys/v1/hub/notes' ) )->get_status(), array( 401, 403 ), true ), '… for the studio only' );
	delete_option( OYS_Notes::OPT );
} );

test( 'Áron 26 Nov: „A hírlevelekhez kellene egy időzítés is” – a draft goes out at its time to the people chosen, a word the day before', function () {
	$staff = wp_insert_user( array( 'user_login' => 'sched.staff.' . wp_rand(), 'user_email' => 'sched.staff.' . wp_rand() . '@example.test', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	wp_set_current_user( $staff );
	$a  = make_user( 'Anna' );
	$b  = make_user( 'Bori' );
	$id = OYS_Newsletter::save( array( 'subject' => 'Januári hírlevél', 'body' => "Szia {first_name}!\n\nBoldog új évet!" ) );
	ok( is_wp_error( OYS_Newsletter::schedule( $id, gmdate( 'Y-m-d H:i:s', time() - 60 ), array( 'users' => array( $a ), 'subs' => array() ) ) ), 'not into the past' );
	ok( is_wp_error( OYS_Newsletter::schedule( $id, oys_utc_plus( 3 * DAY_IN_SECONDS ), array( 'users' => array(), 'subs' => array() ) ) ), 'not to nobody' );
	ok( true === OYS_Newsletter::schedule( $id, oys_utc_plus( 3 * DAY_IN_SECONDS ), array( 'users' => array( $a, $b ), 'subs' => array() ) ), 'scheduled' );
	$s = OYS_Newsletter::scheduled( $id );
	ok( 2 === $s['count'] && $staff === $s['by'] && empty( $s['warned'] ), '… for 2 people, by her' );
	OYS_Newsletter::run_schedule();
	ok( 'draft' === OYS_Newsletter::get( $id )->status, 'before the time: still a draft (and can still change)' );
	OYS_Newsletter::save( array( 'subject' => 'Januári hírlevél', 'body' => "Szia {first_name}!\n\nBoldog új évet! Javított szöveg." ), $id );
	// the day before: a word on her phone
	$all = OYS_Newsletter::schedules();
	$all[ $id ]['at'] = oys_utc_plus( 20 * HOUR_IN_SECONDS );
	update_option( OYS_Newsletter::SCHEDULE, $all, false );
	$pushed = array();
	$hook   = function ( $u, $t ) use ( &$pushed ) { $pushed[] = array( $u, $t ); };
	add_action( 'oys_push_notified', $hook, 10, 2 );
	OYS_Newsletter::run_schedule();
	OYS_Newsletter::run_schedule();
	ok( 1 === count( $pushed ) && $staff === (int) $pushed[0][0] && 'Newsletter tomorrow' === $pushed[0][1], 'a day before: once, on her phone' );
	// the time: queued for exactly those two, with the latest text
	$all = OYS_Newsletter::schedules();
	$all[ $id ]['at'] = gmdate( 'Y-m-d H:i:s', time() - 60 );
	update_option( OYS_Newsletter::SCHEDULE, $all, false );
	OYS_Newsletter::run_schedule();
	remove_action( 'oys_push_notified', $hook, 10 );
	$n = OYS_Newsletter::get( $id );
	ok( 'sending' === $n->status && 2 === (int) $n->total && 'picked' === $n->audience && ! OYS_Newsletter::scheduled( $id ), 'at the time: in the queue, for the 2 chosen; the timing is gone' );
	ok( 2 === count( $pushed ) && 'Newsletter on its way' === $pushed[1][1], '… and a word that it is on its way' );
	$log = sent_mails( fn() => OYS_Newsletter::process_queue( 10 ) );
	ok( 2 === count( $log ) && str_contains( $log[0]['html'], 'Javított szöveg' ), 'they get it, as it was at that moment' );
	// a deleted draft's timing just goes away
	$id2 = OYS_Newsletter::save( array( 'subject' => 'x', 'body' => 'y' ) );
	OYS_Newsletter::schedule( $id2, oys_utc_plus( HOUR_IN_SECONDS ), array( 'users' => array( $a ), 'subs' => array() ) );
	OYS_Newsletter::delete( $id2 );
	OYS_Newsletter::run_schedule();
	ok( ! OYS_Newsletter::scheduled( $id2 ), 'a deleted draft: its timing is gone too' );
	$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/admin/class-admin.php' );
	ok( str_contains( $admin, 'name="send_date"' ) && str_contains( $admin, 'name="schedule" value="1"' ) && str_contains( $admin, "'newsletter_unschedule'" ) && str_contains( $admin, 'data-later=' ), 'the editor: a day and time, „Schedule it”, „Cancel the timing”' );
	$cron = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/class-cron.php' );
	ok( str_contains( $cron, 'OYS_Newsletter::run_schedule();' ) && str_contains( $cron, 'OYS_Notes::run();' ), 'every few minutes: the timed letters and the reminders' );
	wp_set_current_user( 0 );
} );

test( '19 Dec: „A hírlevélnél legyen időzítő!” – the timer under the Save buttons: a day, a time, save and schedule in one step', function () {
	if ( ! class_exists( 'OYS_Admin' ) ) {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once OYS_DIR . 'includes/admin/class-admin.php';
	}
	$staff = wp_insert_user( array( 'user_login' => 'timer.staff.' . wp_rand(), 'user_email' => 'timer.staff.' . wp_rand() . '@example.test', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	wp_set_current_user( $staff );
	$a = make_user( 'Ágota' );
	update_user_meta( $a, 'oys_marketing', '1' ); // at least one who asked for the newsletter
	$id = OYS_Newsletter::save( array( 'subject' => 'Februári órák', 'body' => "Szia {first_name}!\n\nÚj órák jönnek." ) );
	try {
		ok( is_wp_error( OYS_Admin::newsletter_schedule_from_editor( $id, '', '10:00' ) ) && ! OYS_Newsletter::scheduled( $id ), 'no day: not scheduled (the page says why; the draft is saved)' );
		ok( is_wp_error( OYS_Admin::newsletter_schedule_from_editor( $id, wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ), '10:00' ) ), 'a day gone by: not scheduled' );
		$day = wp_date( 'Y-m-d', time() + 2 * DAY_IN_SECONDS );
		ok( true === OYS_Admin::newsletter_schedule_from_editor( $id, $day, '07:30' ), 'a day and a time: scheduled' );
		$s = OYS_Newsletter::scheduled( $id );
		eq( $day . ' 07:30', wp_date( 'Y-m-d H:i', oys_ts( $s['at'] ) ), '… at that time, in the studio\'s time zone' );
		ok( null === $s['pick'] && $s['count'] === count( OYS_Newsletter::subscribers() ) + count( OYS_Newsletter::list_recipients() ), '… to everyone who asked for the newsletter (as the list below ticks them at first)' );
		OYS_Admin::newsletter_schedule_from_editor( $id, $day, 'xx' );
		eq( '09:00', wp_date( 'H:i', oys_ts( OYS_Newsletter::scheduled( $id )['at'] ) ), 'a broken time: 9:00' );
		// people chosen one by one earlier (under „Who gets it?”): a new day keeps them
		OYS_Newsletter::schedule( $id, oys_utc_plus( 3 * DAY_IN_SECONDS ), array( 'users' => array( $a ), 'subs' => array() ) );
		OYS_Admin::newsletter_schedule_from_editor( $id, wp_date( 'Y-m-d', time() + 5 * DAY_IN_SECONDS ), '18:00' );
		$s = OYS_Newsletter::scheduled( $id );
		ok( array( $a ) === $s['pick']['users'] && 1 === $s['count'] && '18:00' === wp_date( 'H:i', oys_ts( $s['at'] ) ), 'a new day keeps the people chosen before' );
		// the page: the timer sits in the editor's form, under the Save buttons, prefilled when scheduled
		$_GET['edit'] = $id;
		ob_start();
		OYS_Admin::page_newsletter();
		$page = (string) ob_get_clean();
		unset( $_GET['edit'] );
		$form = substr( $page, (int) strpos( $page, 'data-nl-form' ) );
		$form = substr( $form, 0, (int) strpos( $form, '</form>' ) );
		ok( str_contains( $form, 'data-nl-when' ) && str_contains( $form, 'name="and_schedule" value="1"' ) && str_contains( $form, 'name="send_date" data-nl-date value="' . wp_date( 'Y-m-d', time() + 5 * DAY_IN_SECONDS ) . '"' ) && str_contains( $form, 'name="send_time" value="18:00"' ), 'the editor\'s form has the timer, filled with the planned day and time' );
		ok( str_contains( $form, 'Save and change the timing' ) && str_contains( $form, 'It goes to the people chosen under „Who gets it?” below.' ), '… „Save and change the timing”, and who it goes to' );
		ok( strpos( $form, 'data-nl-when' ) > strpos( $form, 'and_test' ), '… under the Save buttons' );
		// a new letter: the timer is there before the first save
		$_GET['edit'] = 0;
		ob_start();
		OYS_Admin::page_newsletter();
		$fresh = (string) ob_get_clean();
		unset( $_GET['edit'] );
		ok( str_contains( $fresh, 'data-nl-when' ) && str_contains( $fresh, 'Save and schedule' ) && str_contains( $fresh, 'after the first save' ), 'a new letter: the timer is there at once (save and schedule in one step)' );
		eq( array( 'Időzítés', 'Mentés és időzítés', 'A piszkozat elmentve, de nincs időzítve: %s' ), OYS_I18n::with( 'hu', fn() => array( __( 'Timing', 'olivia-studio' ), __( 'Save and schedule', 'olivia-studio' ), __( 'Draft saved, but not scheduled: %s', 'olivia-studio' ) ) ), 'in Hungarian' );
		$js = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/assets/newsletter-editor.js' );
		ok( str_contains( $js, "b.hasAttribute( 'data-nl-schedule' ) && day && ! day.value" ), 'the script: „Save and schedule” with no day asks for the day instead of sending the form off' );
	} finally {
		OYS_Newsletter::unschedule( $id );
		OYS_Newsletter::delete( $id );
		wp_set_current_user( 0 );
	}
} );

test( 'Áron 26 Nov: „küldj egy push üzenetet a telefonjára” – a push to a member of the studio, by the site owner only', function () {
	$routes = rest_get_server()->get_routes();
	ok( isset( $routes['/oys/v1/hub/push/send'] ), 'the route' );
	$guest = make_user( 'Pushguest' );
	wp_set_current_user( $guest );
	$res = rest_do_request( new WP_REST_Request( 'POST', '/oys/v1/hub/push/send' ) );
	ok( in_array( $res->get_status(), array( 401, 403 ), true ), 'not for a guest' );
	$admin = wp_insert_user( array( 'user_login' => 'push.admin.' . wp_rand(), 'user_email' => 'push.admin.' . wp_rand() . '@example.test', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	wp_set_current_user( $admin );
	$req = new WP_REST_Request( 'POST', '/oys/v1/hub/push/send' );
	$req->set_param( 'user', $guest );
	eq( 400, rest_do_request( $req )->get_status(), 'only to the studio, never to a guest' );
	$req->set_param( 'user', $admin );
	$req->set_param( 'body', 'Szia!' );
	$res = rest_do_request( $req );
	ok( 200 === $res->get_status() && array_key_exists( 'devices', $res->get_data() ), 'to the studio: how many devices got it' );
	wp_set_current_user( 0 );
} );

test( 'Áron 26 Nov: the newsletter to the Motibro guests – {password_button}: each guest\'s own one-tap link, a preview in the studio\'s test, the real link in a test to a guest test account', function () {
	$mail = 'nl.motibro.' . wp_rand() . '@example.test';
	$g    = wp_insert_user( array( 'user_login' => $mail, 'user_email' => $mail, 'user_pass' => wp_generate_password(), 'first_name' => 'Kata', 'role' => 'oys_customer' ) );
	update_user_meta( $g, 'oys_imported_at', current_time( 'mysql', true ) );
	$staff = wp_insert_user( array( 'user_login' => 'nl.staff.' . wp_rand(), 'user_email' => 'nl.staff.' . wp_rand() . '@example.test', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	$id = OYS_Newsletter::save( array( 'subject' => 'Gyere vissza', 'body' => "Szia {first_name}!\n\nRégen láttalak.\n\n{password_button}\n\nKöszi!", 'button_label' => 'Foglalok', 'button_url' => home_url( '/foglalas/' ) ) );
	$n  = OYS_Newsletter::get( $id );
	[ , $h ] = OYS_Newsletter::email_for( $n, $g );
	ok( preg_match( '/<a href="([^"]+)"[^>]*>Set my password<\/a>/', $h, $m ) && str_contains( html_entity_decode( $m[1] ), '?oys_welcome=' . $g . '.' ) && 'ok' === OYS_Welcome::check( explode( 'oys_welcome=', html_entity_decode( $m[1] ) )[1] )[0], 'sent to a guest: „Set my password” with their own working link' );
	ok( strpos( $h, 'Régen láttalak' ) < strpos( $h, 'Set my password</a>' ) && strpos( $h, 'Set my password</a>' ) < strpos( $h, 'Köszi!' ) && ! str_contains( $h, '{password_button}' ), '… where the placeholder stood, the rest of the text as it was' );
	$before = count( (array) get_user_meta( $staff, OYS_Welcome::META, true ) );
	[ , $p ] = OYS_Newsletter::email_for( $n, $staff, true );
	ok( str_contains( html_entity_decode( $p ), '?oys_welcome=preview' ), 'the admin\'s preview: a link that only says it is a preview' );
	$log = array();
	$f   = function ( $r, $a ) use ( &$log ) { $log[] = $a; return true; };
	add_filter( 'pre_wp_mail', $f, 1, 2 );
	OYS_Newsletter::send_test( $id, get_userdata( $staff )->user_email );
	OYS_Newsletter::send_test( $id, $mail );
	remove_filter( 'pre_wp_mail', $f, 1 );
	ok( 2 === count( $log ) && str_contains( html_entity_decode( $log[0]['message'] ), '?oys_welcome=preview' ) && str_contains( html_entity_decode( $log[1]['message'] ), '?oys_welcome=' . $g . '.' ) && str_contains( html_entity_decode( $log[1]['message'] ), 'oys_unsub=preview' ), 'a test to the studio: preview; a test to a guest test account: the real link (the unsubscribe link still harmless)' );
	$jel = OYS_Newsletter::save( array( 'subject' => 'x', 'body' => "Szia!\n\n{jelszo_gomb}" ) );
	[ , $h2 ] = OYS_Newsletter::email_for( OYS_Newsletter::get( $jel ), $g );
	ok( str_contains( $h2, 'Set my password</a>' ), '{jelszo_gomb} works too' );
	$sub = OYS_Newsletter::list_get( OYS_Newsletter::list_add( 'nl.list.' . wp_rand() . '@example.test', 'Lili' ) );
	[ , $h3 ] = OYS_Newsletter::email_for_list( $n, $sub );
	ok( str_contains( $h3, 'Create my account</a>' ) && ! str_contains( $h3, 'oys_welcome' ), 'a signup-form address (no account): „Create my account”' );
	$row = current( array_filter( OYS_Newsletter::pick_list(), fn( $r ) => 'user' === $r['type'] && $g === $r['id'] ) );
	ok( ! empty( $row['motibro'] ) && 0 === (int) $row['online'] + (int) $row['held'], 'the picker knows who came from Motibro with no sessions left' );
	$admin = file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/admin/class-admin.php' );
	ok( str_contains( $admin, 'data-oys-pick-set="motibro-none"' ) && str_contains( $admin, "'motibro-none' === w && '1' === r.dataset.motibro && 0 === +r.dataset.sessions" ), '… with a quick tick: „Motibróból, alkalom nélkül”' );
	$routes = rest_get_server()->get_routes();
	ok( isset( $routes['/oys/v1/newsletters'], $routes['/oys/v1/newsletters/(?P<id>\d+)'], $routes['/oys/v1/newsletters/(?P<id>\d+)/test'] ), 'the drafts over REST for the studio (read, change a draft, one test – no send to the list)' );
	wp_set_current_user( 0 );
	$res = rest_do_request( new WP_REST_Request( 'GET', '/oys/v1/newsletters/' . $id ) );
	ok( in_array( $res->get_status(), array( 401, 403 ), true ), '… not for anyone else' );
	OYS_Newsletter::delete( $id );
	OYS_Newsletter::delete( $jel );
} );

test( 'Áron 26 Nov: „hülyebiztosra” – the Motibro email\'s button is the guest\'s own link: a password, logged in, what is missing, then booking', function () {
	$go    = function ( callable $fn ) {
		$to = '';
		$f  = function ( $loc ) use ( &$to ) { $to = $loc; throw new RuntimeException( 'redirect' ); };
		add_filter( 'wp_redirect', $f, 1 );
		try { $fn(); } catch ( RuntimeException $e ) { unset( $e ); }
		remove_filter( 'wp_redirect', $f, 1 );
		return $to;
	};
	$mails = function ( callable $fn ) {
		$log = array();
		$f   = function ( $r, $a ) use ( &$log ) { $log[] = $a; return true; };
		add_filter( 'pre_wp_mail', $f, 1, 2 );
		$fn();
		remove_filter( 'pre_wp_mail', $f, 1 );
		return $log;
	};
	$post  = function ( $action, array $fields = array() ) {
		$_POST    = array_merge( array( '_wpnonce' => wp_create_nonce( $action ) ), $fields );
		$_REQUEST = $_POST;
	};
	$mail = 'beata.' . wp_rand() . '@example.test';
	$c    = wp_insert_user( array( 'user_login' => $mail, 'user_email' => $mail, 'user_pass' => wp_generate_password(), 'first_name' => 'Beáta', 'last_name' => 'Nagy', 'role' => 'oys_customer' ) );
	update_user_meta( $c, 'oys_imported_at', current_time( 'mysql', true ) );
	update_user_meta( $c, 'oys_phone', '+36 30 123 4567' );
	update_user_meta( $c, 'oys_area', 'Budapest' );
	OYS_Held::put( 'motibro-test-pw', $c, array( 'name' => 'Hatha flow jóga bérlet - 5 alkalom (60p)', 'used' => 3, 'locked' => 0, 'left' => 2, 'expires' => '2027-01-27' ) );
	OYS_Held::to_online( 'motibro-test-pw', '2027-01-27' );

	// the email
	$log = sent_mails( fn() => OYS_Held::notify( 'motibro-test-pw' ) );
	$h   = $log[0]['html'] ?? '';
	ok( 1 === count( $log ) && preg_match( '/<a href="([^"]+)"[^>]*>Set my password<\/a>/', $h, $m ) && str_contains( html_entity_decode( $m[1] ), '?oys_welcome=' . $c . '.' ), 'the button: „Set my password”, her own link („Hülye biztosat csináld meg”)' );
	$link = html_entity_decode( $m[1] ?? '' );
	ok( ! str_contains( $link, '@' ) && ! str_contains( $link, 'wp-login' ), '… no email address in it, no WordPress screen' );
	ok( strpos( $h, 'Set my password</a>' ) < strpos( $h, 'How it goes' ) && str_contains( $h, 'logged in straight away' ) && str_contains( $h, esc_html( $mail ) ) && str_contains( $h, 'I have an account' ) && ! str_contains( $h, 'Log in and book' ), '… right under the first paragraph; then 3 steps, and how to log in next time' );
	$log = sent_mails( fn() => OYS_Emails::held_online( 'motibro-test-pw', 'olivia@example.test' ) );
	ok( str_contains( html_entity_decode( $log[0]['html'] ?? '' ), '?oys_welcome=preview' ), 'the test copy to me: a preview link (her own link stays valid)' );
	$hu = OYS_Email_Templates::get( 'held_online', 'hu' );
	ok( 'Jelszót állítok be' === $hu['button'] && str_contains( $hu['closing'], 'Utána rögtön be is lépsz' ) && str_contains( $hu['closing'], '„Van fiókom” fül' ) && str_contains( $hu['closing'], 'részvételi nyilatkozatot' ) && str_contains( $hu['closing'], 'egy gombnyomással kérhetsz újat' ), 'in Hungarian: „Jelszót állítok be”, „Utána rögtön be is lépsz”, the agreement, a new link with one tap' );

	// arriving: the key into a cookie, the page on a clean address
	wp_set_current_user( 0 );
	parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $q );
	$key                 = (string) ( $q['oys_welcome'] ?? '' );
	$_GET['oys_welcome'] = $key;
	$to                  = $go( fn() => OYS_Welcome::arrive() );
	unset( $_GET['oys_welcome'] );
	ok( str_contains( $to, 'oys_view=setpass' ) && ! str_contains( $to, 'oys_welcome' ) && ( $_COOKIE['oys_welcome'] ?? '' ) === $key, 'tapped: the key goes into a cookie, the page opens on a clean address' );
	$_GET['oys_view'] = 'setpass';
	$page             = OYS_Frontend::sc_account();
	ok( str_contains( $page, 'Choose your password' ) && str_contains( $page, 'value="' . esc_attr( $mail ) . '" readonly' ) && 1 === substr_count( $page, 'name="password"' ) && str_contains( $page, 'Save and log in' ) && str_contains( $page, 'id="oys-setpass-show" checked' ), 'the page: her address shown (that is how she logs in), one password field shown while typing, „Save and log in”' );

	// saving
	$post( 'oys_setpass', array( 'password' => 'rovid' ) );
	$to = $go( fn() => OYS_Welcome::handle() );
	ok( str_contains( $to, 'oys_view=setpass' ) && ! is_user_logged_in(), 'too short: back to the page, not logged in' );
	oys_render_flash();
	$post( 'oys_setpass', array( 'password' => 'jogajoga123' ) );
	$to = $go( fn() => OYS_Welcome::handle() );
	ok( get_current_user_id() === $c && wp_check_password( 'jogajoga123', get_userdata( $c )->user_pass, $c ) && str_contains( $to, 'tab=profile' ) && empty( $_COOKIE['oys_welcome'] ), 'saved: logged in at once, on her profile (the agreement and the newsletter are missing)' );
	ok( str_contains( oys_render_flash(), 'logged in' ), '… „Done, you\'re logged in! One last step …”' );
	$_GET['tab'] = 'profile';
	unset( $_GET['oys_view'] );
	$prof = OYS_Frontend::sc_account();
	unset( $_GET['tab'] );
	ok( str_contains( $prof, 'id="oys-p-todo"' ) && strpos( $prof, 'id="oys-p-todo"' ) < strpos( $prof, 'Your details' ) && strpos( $prof, 'id="oys-p-waiver"' ) < strpos( $prof, 'Your details' ) && 2 === substr_count( $prof, 'name="oys_marketing"' ), 'the profile: the two missing things first, with their own Save' );
	$post( 'oys_profile', array( 'first_name' => 'Beáta', 'last_name' => 'Nagy', 'oys_phone' => '+36 30 123 4567', 'oys_area' => 'Budapest', 'oys_marketing' => '0', 'waiver' => '1' ) );
	$to = $go( fn() => OYS_Customers::handle_profile() );
	ok( oys_page_url( 'book' ) === $to && ! OYS_Customers::missing( $c ), 'agreement accepted, newsletter answered: straight on to the timetable' );
	oys_render_flash();

	// the same link again, a link that ran out, a wrong one
	wp_set_current_user( 0 );
	$_COOKIE['oys_welcome'] = $key;
	$_GET['oys_view']       = 'setpass';
	$page                   = OYS_Frontend::sc_account();
	ok( 'used' === OYS_Welcome::check( $key )[0] && str_contains( $page, 'already set your password with this link' ) && str_contains( $page, 'id="oys-login"' ) && str_contains( $page, 'value="' . esc_attr( $mail ) . '"' ) && ! isset( $_GET['oys_email'] ), 'the same link again: once only – the login, her address already filled in' );
	$old  = OYS_Welcome::issue( $c );
	$list = get_user_meta( $c, OYS_Welcome::META, true );
	foreach ( $list as $i => $t ) {
		$list[ $i ]['until'] = empty( $t['used'] ) ? time() - 60 : $t['until'];
	}
	update_user_meta( $c, OYS_Welcome::META, $list );
	$_COOKIE['oys_welcome'] = $old;
	$page                   = OYS_Frontend::sc_account();
	ok( str_contains( $page, 'This link has run out' ) && str_contains( $page, 'Send me a new link' ), 'after 30 days: „Send me a new link”' );
	delete_transient( 'oys_welcome_sent_' . $c );
	$post( 'oys_welcome_again' );
	$sent = $mails( fn() => $go( fn() => OYS_Welcome::handle_again() ) );
	ok( 1 === count( $sent ) && $mail === $sent[0]['to'], '… one tap: a new link to her address' );
	$sent = $mails( fn() => $go( fn() => OYS_Welcome::handle_again() ) );
	eq( 0, count( $sent ), '… at most once in 10 minutes' );
	oys_render_flash();
	ok( array( 'bad', null ) === OYS_Welcome::check( $c . '.' . str_repeat( 'a', 32 ) ), 'a wrong key: nothing about whose it would be' );
	unset( $_GET['oys_view'], $_COOKIE['oys_welcome'] );

	// WordPress's own reset link: a guest comes to the same page, the studio keeps WordPress's screen
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = array( 'action' => 'rp', 'key' => get_password_reset_key( get_userdata( $c ) ), 'login' => get_userdata( $c )->user_login );
	$_REQUEST                  = $_GET;
	$to                        = $go( fn() => OYS_Welcome::from_reset_link() );
	ok( str_contains( $to, 'oys_view=setpass' ) && 'ok' === OYS_Welcome::check( $_COOKIE['oys_welcome'] ?? '' )[0], 'a guest\'s „forgotten password” link: the same page (a password, logged in)' );
	$staff = wp_insert_user( array( 'user_login' => 'staff.' . wp_rand(), 'user_email' => 'staff.' . wp_rand() . '@example.test', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	$_GET     = array( 'action' => 'rp', 'key' => get_password_reset_key( get_userdata( $staff ) ), 'login' => get_userdata( $staff )->user_login );
	$_REQUEST = $_GET;
	eq( '', $go( fn() => OYS_Welcome::from_reset_link() ), '… the studio\'s own accounts keep WordPress\'s screen' );
	$_GET = $_REQUEST = $_POST = array();
	unset( $_COOKIE['oys_welcome'] );

	// signing up again with her address
	delete_transient( 'oys_welcome_sent_' . $c );
	$post( 'oys_register', array( 'first_name' => 'Beáta', 'last_name' => 'Nagy', 'email' => $mail, 'phone' => '+36 30 123 4567', 'area' => 'Budapest', 'password' => '12345678', 'waiver' => '1', 'redirect_to' => oys_account_url() ) );
	$sent = $mails( fn() => $go( fn() => OYS_Customers::handle_register() ) );
	$fl   = oys_render_flash();
	ok( 1 === count( $sent ) && $mail === $sent[0]['to'] && str_contains( $fl, 'You already have an account' ) && 1 === count( get_users( array( 'search' => $mail, 'search_columns' => array( 'user_email' ) ) ) ), 'signing up again with her address: the link to her, not an error and not a second account' );
	$_POST = $_REQUEST = array();

	// the reset email: for a guest, logged in at once; how to log in later
	update_option( 'oy_edition', 'hu-online' );
	$u  = get_userdata( $c );
	$rm = apply_filters( 'retrieve_password_notification_email', array( 'to' => $u->user_email, 'subject' => '', 'message' => '', 'headers' => '' ), 'k3y', $u->user_login, $u );
	update_option( 'oy_edition', 'fort-myers' );
	ok( str_contains( $rm['message'], 'utána rögtön be is lépsz' ) && str_contains( $rm['message'], 'Később így lépsz be:' ) && str_contains( $rm['message'], '„Van fiókom” fülre' ) && str_contains( $rm['message'], esc_url( add_query_arg( 'oys_view', 'login', oys_account_url() ) ) ), 'the „Új jelszó” email: logged in straight after, and how to log in later (the account page on „Van fiókom”)' );
	ok( str_contains( oy_login_text( 'x', 'Your password has been reset.', 'default' ), '„Van fiókom” fülön' ), 'the WordPress screen (the studio\'s accounts) says it too' );
	$src = (string) file_get_contents( get_template_directory() . '/inc/login.php' );
	ok( str_contains( $src, "\$account = add_query_arg( 'oys_view', 'login'," ), '„Vissza a belépéshez” opens the account page on the „Van fiókom” tab' );

	// a saved copy of the old texts (the studio saved the email unchanged) goes to the new ones; her own words stay
	require_once get_template_directory() . '/inc/demo-import.php';
	$keep = get_option( OYS_Email_Templates::OPTION, array() );
	$opt  = $keep;
	$opt['held_online'] = array( 'tr' => array( 'hu' => array( 'subject' => 'Saját tárgy', 'closing' => 'Lépj be ezzel az e-mail-címmel, és foglalj az órarendből. Először jársz az új oldalon? A belépésnél kattints az „Elfelejtetted a jelszavad?” linkre, és egy perc alatt beállíthatod a jelszavad.', 'button' => 'Belépés és foglalás' ) ) );
	update_option( OYS_Email_Templates::OPTION, $opt, false );
	update_option( 'oy_edition', 'hu-online' );
	delete_option( 'oy_1126b_rev' );
	$mlog = oy_migrate_1126b();
	$hu   = OYS_Email_Templates::get( 'held_online', 'hu' );
	ok( 'Saját tárgy' === $hu['subject'] && 'Jelszót állítok be' === $hu['button'] && str_contains( $hu['closing'], 'Van fiókom' ) && 2 === count( $mlog ) && ! oy_migrate_1126b(), 'the update (once): the old closing and button go to the new ones, her own subject stays' );
	$opt['held_online']['tr']['hu'] = array( 'closing' => 'Olívia saját szövege.', 'button' => 'Gyere!' );
	update_option( OYS_Email_Templates::OPTION, $opt, false );
	delete_option( 'oy_1126b_rev' );
	$mlog = oy_migrate_1126b();
	ok( 'Gyere!' === OYS_Email_Templates::get( 'held_online', 'hu' )['button'] && str_contains( implode( ' ', $mlog ), 'own text kept' ), 'texts she wrote herself are kept (and the log says so)' );
	$st = OYS_Ops::status();
	ok( isset( $st['emails']['held_online']['hu'] ) && in_array( 'button', $st['emails']['held_online']['hu'], true ) && array_key_exists( 'setup', $st ), 'the status says which emails have her own texts (names only)' );
	update_option( OYS_Email_Templates::OPTION, $keep, false );
	update_option( 'oy_edition', 'fort-myers' );
	wp_set_current_user( 0 );
} );

test( 'Áron 26 Nov: one class a week, 5-class passes – no reminder about a pass about to expire, and the Emails page does not list it', function () {
	global $wpdb;
	$u  = make_user( 'Emese' );
	$p  = OYS_Passes::grant( $u, array( 'credits' => 3, 'validity_days' => 5, 'name' => '5-class pass' ) );
	$wpdb->update( OYS_Install::table( 'passes' ), array( 'created_at' => oys_utc_plus( -60 * DAY_IN_SECONDS ) ), array( 'id' => $p ) );
	OYS_Settings::update( array( 'pass_expiry_days' => 0 ) );
	eq( 0, count( sent_mails( fn() => OYS_Cron::send_pass_expiry() ) ), '0 days: no reminder' );
	ok( ! OYS_Email_Templates::in_use( 'pass_expiring' ), 'not listed among the emails' );
	OYS_Settings::update( array( 'pass_expiry_days' => 7 ) );
	require_once get_template_directory() . '/inc/demo-import.php';
	update_option( 'oy_edition', 'hu-online' );
	delete_option( 'oy_1126_rev' );
	$log = oy_migrate_1126();
	eq( 0, (int) OYS_Settings::get( 'pass_expiry_days' ), 'the online site: switched off once on the update' );
	ok( $log && ! oy_migrate_1126(), '… once' );
	update_option( 'oy_edition', 'fort-myers' );
	$data = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	eq( 0, $data['setup']['studio']['pass_expiry_days'] ?? null, 'a new online site starts without it' );
	ok( str_contains( $data['privacy']['content'], 'az oliviajoga.online és az oliviajoga.hu feliratkozó űrlapján' ) && str_contains( $data['privacy']['content'], 'a leiratkozott címet 30 nap után töröljük' ), 'the privacy notice: the signup forms, sent from oliviajoga.online, 30 days' );
} );


/* ---------- The live class test lab (Áron, 26 November: „teljes környezet, tesztkörnyezet … éles kulcsokkal … minden funkció”) ---------- */

/** LiveKit's answers for the lab: the rooms it made, one person, the token check, the live page's headers. */
function lab_mock( $fail = false ) {
	$GLOBALS['lab_made']  = array();
	$GLOBALS['lab_valid'] = 0;
	$f = function ( $pre, $args, $url ) use ( $fail ) {
		if ( str_contains( $url, '/rtc/validate?access_token=' ) ) {
			++$GLOBALS['lab_valid'];
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
			$ok = null !== lk_claims( $q['access_token'] ?? '' );
			return array( 'headers' => array(), 'body' => $ok ? 'success' : 'invalid token', 'response' => array( 'code' => $ok ? 200 : 401, 'message' => '' ), 'cookies' => array(), 'filename' => null );
		}
		if ( 'HEAD' === ( $args['method'] ?? '' ) && str_contains( $url, 'live=' ) ) {
			return array( 'headers' => array( 'permissions-policy' => 'camera=(self), microphone=(self)' ), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
		}
		if ( ! str_contains( $url, '/twirp/livekit.RoomService/' ) ) {
			return $pre;
		}
		if ( $fail ) {
			return array( 'headers' => array(), 'body' => '{"code":"unauthenticated","msg":"invalid API key"}', 'response' => array( 'code' => 401, 'message' => '' ), 'cookies' => array(), 'filename' => null );
		}
		$method = substr( $url, strrpos( $url, '/' ) + 1 );
		$body   = json_decode( $args['body'] ?? '{}', true ) ?: array();
		$GLOBALS['lk_calls'][] = array( $method, $body, '' );
		$json = array();
		if ( 'CreateRoom' === $method ) {
			$GLOBALS['lab_made'][ $body['name'] ] = true;
			$json = array( 'name' => $body['name'] );
		} elseif ( 'DeleteRoom' === $method ) {
			unset( $GLOBALS['lab_made'][ $body['room'] ] );
		} elseif ( 'ListRooms' === $method ) {
			$json = array( 'rooms' => array_map( fn( $n ) => array( 'name' => $n, 'num_participants' => 0 ), array_keys( $GLOBALS['lab_made'] ) ) );
		} elseif ( 'ListParticipants' === $method ) {
			$json = array( 'participants' => $GLOBALS['lk_participants'] ?? array() );
		} elseif ( 'GetParticipant' === $method ) {
			$json = array_values( array_filter( $GLOBALS['lk_participants'] ?? array(), fn( $p ) => $p['identity'] === $body['identity'] ) )[0] ?? array();
		}
		return array( 'headers' => array(), 'body' => wp_json_encode( (object) $json ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	};
	add_filter( 'pre_http_request', $f, 5, 3 );
	return $f;
}

test( 'Áron 26 Nov: the live class test lab – three rooms that behave like the real classes, every moment of a class, the links', function () {
	live_on();
	$small = OYS_Live_Lab::ensure_room( 'small' );
	$big   = OYS_Live_Lab::ensure_room( 'big' );
	$priv  = OYS_Live_Lab::ensure_room( 'private' );
	ok( OYS_Live::is_test( $small ) && OYS_Live::is_test( $big ) && OYS_Live::is_test( $priv ) && 3 === count( array_unique( array( $small->id, $big->id, $priv->id ) ) ), 'three hidden test rooms (kind „test”)' );
	eq( $small->id, OYS_Live_Lab::ensure_room( 'small' )->id, 'made once' );
	ok( OYS_Live::two_way( $small ) && ! OYS_Live::two_way( $big ) && OYS_Live::two_way( $priv ), 'small and one-to-one: two-way; big: only the teacher' );
	ok( OYS_Live::records( $small ) && OYS_Live::records( $big ) && ! OYS_Live::records( $priv ), 'recorded like a group class; the one-to-one not' );
	ok( OYS_Live::summarises( $small ) && ! OYS_Live::summarises( $priv ), 'summary in groups, not one-to-one' );
	ok( ! in_array( (int) $small->id, array_map( fn( $x ) => (int) $x->id, OYS_Schedule::query( array( 'kind' => array( 'group', 'event' ), 'from' => oys_utc_plus( -DAY_IN_SECONDS ), 'limit' => 500 ) ) ), true ), 'not on the timetable' );
	// the links
	$l = OYS_Live_Lab::links( $small );
	ok( 4 === count( $l['people'] ) && str_contains( $l['teacher'], 'live=' . $small->id ), 'the teacher link and four participant links' );
	parse_str( (string) wp_parse_url( $l['people'][2], PHP_URL_QUERY ), $q );
	$who = OYS_Live::who( $small, (int) $q['b'], $q['k'] );
	ok( $who && ! empty( $who['test'] ) && ! $who['owner'], 'a participant link works without login (a test participant, no booking)' );
	ok( ! OYS_Live::who( $small, (int) $q['b'], $q['k'] . 'x' ), 'a changed link does not get in' );
	ok( OYS_Live::who( $small, OYS_Live::TEST_BASE + 6, OYS_Live::sign( $small->id, OYS_Live::TEST_BASE + 6 ) ) && ! OYS_Live::who( $small, OYS_Live::TEST_BASE + 7, OYS_Live::sign( $small->id, OYS_Live::TEST_BASE + 7 ) ), 'room for six test devices, no more' );
	// the moments of a class
	OYS_Live_Lab::set_phase( 'small', 'wait' );
	$s = OYS_Schedule::get( $small->id );
	ok( 'waiting' === OYS_Live_Lab::moment( $s ) && 'before' === OYS_Live::phase( $s ) && 'open' === OYS_Live::phase( $s, true ), 'waiting room: participants wait, the teacher can go in' );
	OYS_Live_Lab::set_phase( 'small', 'soon' );
	$s = OYS_Schedule::get( $small->id );
	ok( 'open' === OYS_Live_Lab::moment( $s ) && oys_ts( $s->starts_at ) > time(), 'starts in 3 minutes: the room is open, the class not started' );
	OYS_Live_Lab::set_phase( 'small', 'open' );
	$s = OYS_Schedule::get( $small->id );
	eq( 'live', OYS_Live_Lab::moment( $s ), 'start now: the class is on' );
	$j = OYS_Live::join( $s, $who );
	$c = lk_claims( $j['token'] );
	ok( $c && true === $c['video']['canPublish'] && $c['video']['room'] === OYS_Live::room_name( $s->id ), 'small group: the participant may send picture and sound, in this room only' );
	OYS_Live_Lab::set_phase( 'big', 'open' );
	$b  = OYS_Schedule::get( $big->id );
	$cb = lk_claims( OYS_Live::join( $b, OYS_Live::who( $b, OYS_Live::TEST_BASE + 1, OYS_Live::sign( $b->id, OYS_Live::TEST_BASE + 1 ) ) )['token'] );
	ok( $cb && false === $cb['video']['canPublish'], 'big group: the participant only watches' );
	// over: everyone out, the recording closed, the summary written now
	$rec = OYS_Live::rec_start( $s, 'video/webm' );
	OYS_Live::rec_chunk( $s, $rec['id'], 0, 'abc' );
	$GLOBALS['lk_calls'] = array();
	OYS_Live_Lab::set_phase( 'small', 'over' );
	$s = OYS_Schedule::get( $small->id );
	ok( 'over' === OYS_Live_Lab::moment( $s ) && 1 === count( lk_calls( 'DeleteRoom' ) ), 'over: the video room closes' );
	eq( 'finished', OYS_Live::recordings( OYS_Live::row( $s->id ) )[0]['status'] ?? '', '… and the recording is closed at once, watchable' );
	// afresh
	OYS_Live_Lab::set_phase( 'small', 'fresh' );
	ok( ! OYS_Live::row( $small->id ) && 'live' === OYS_Live_Lab::moment( OYS_Schedule::get( $small->id ) ), 'afresh: recordings and chat gone, open again' );
	// the device check on a test room's page
	$_GET = array( 'live' => $small->id, 'b' => $q['b'], 'k' => $q['k'] );
	$html = OYS_Live::page();
	$_GET = array();
	preg_match( '/data-oys-diag="([^"]+)"/', $html, $m );
	$cfg = $m ? json_decode( html_entity_decode( $m[1] ), true ) : array();
	$dc  = lk_claims( $cfg['token'] ?? '' );
	ok( $dc && str_starts_with( $dc['video']['room'], 'oys-lab-net-' . $small->id . '-' ) && true === $dc['video']['canPublish'], 'the test room page: „Check this device”, in a room of its own (the class is not disturbed)' );
	live_off();
} );

test( 'Áron 26 Nov: the lab\'s automatic check on the LiveKit project – the server, a room, the entry tokens, chat, hand, recording, the page header', function () {
	live_on();
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	$f     = lab_mock();
	$steps = OYS_Live_Lab::auto_check();
	remove_filter( 'pre_http_request', $f, 5 );
	$bad = array_filter( $steps, fn( $x ) => 'bad' === $x[0] );
	ok( ! $bad, 'every step passes against LiveKit (' . implode( '; ', array_map( fn( $x ) => $x[1] . ': ' . $x[2], $bad ) ) . ')' );
	$titles = implode( ' | ', array_column( $steps, 1 ) );
	ok( str_contains( $titles, 'The LiveKit server answers' ) && str_contains( $titles, 'A room made, changed and deleted' ) && str_contains( $titles, 'Class chat' ) && str_contains( $titles, 'Raised hand' ) && str_contains( $titles, 'Recording: a piece' ) && str_contains( $titles, 'Camera and microphone allowed' ), 'the steps: server, room, chat, hand, recording, page header' );
	ok( 1 === count( lk_calls( 'CreateRoom' ) ) && 1 === count( lk_calls( 'DeleteRoom' ) ) && ! $GLOBALS['lab_made'], 'its own room is deleted again' );
	eq( 6, $GLOBALS['lab_valid'], 'LiveKit checked the teacher\'s and a participant\'s entry token of all three rooms' );
	$small = OYS_Live_Lab::room( 'small' );
	ok( ! OYS_Live::messages( $small->id ) && ! OYS_Live::hands( $small->id ) && ! OYS_Live::recordings( OYS_Live::row( $small->id ) ), 'it leaves nothing behind: no message, no hand, no recording' );
	ok( ! empty( OYS_Live_Lab::state()['run']['steps'] ), 'the result is kept for the page' );
	ok( ! str_contains( wp_json_encode( $steps, JSON_UNESCAPED_UNICODE ), 'secret-for-tests' ) && str_contains( wp_json_encode( $steps, JSON_UNESCAPED_UNICODE ), 'APIt…est' ), 'the key is shown shortened, the secret never' );
	// LiveKit refuses the key
	$f     = lab_mock( true );
	$steps = OYS_Live_Lab::auto_check();
	remove_filter( 'pre_http_request', $f, 5 );
	ok( 'bad' === ( array_values( array_filter( $steps, fn( $x ) => str_contains( $x[1], 'does not answer' ) ) )[0][0] ?? '' ), 'a wrong key: „The LiveKit server does not answer”, with LiveKit\'s reason' );
	wp_set_current_user( 0 );
	live_off();
} );

test( 'Áron 26 Nov: the lab shows who is in each room (from LiveKit), mutes and takes people out; devices report their check', function () {
	live_on();
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	OYS_Live_Lab::set_phase( 'small', 'open' );
	$small = OYS_Live_Lab::room( 'small' );
	OYS_Live::ensure_row( $small );
	$GLOBALS['lk_participants'] = array(
		array( 'identity' => 'teacher-1', 'name' => 'Olívia', 'state' => 'ACTIVE', 'joined_at' => (string) time(), 'tracks' => array( array( 'sid' => 'TR_v', 'type' => 'VIDEO', 'source' => 'CAMERA', 'width' => 1280, 'height' => 720 ), array( 'sid' => 'TR_a', 'type' => 'AUDIO', 'source' => 'MICROPHONE' ) ) ),
		array( 'identity' => 'b4000000001', 'name' => 'Test participant 1', 'state' => 'ACTIVE', 'joined_at' => (string) time(), 'tracks' => array( array( 'sid' => 'TR_b', 'type' => 'AUDIO', 'source' => 'MICROPHONE', 'muted' => false ) ) ),
	);
	$f = lab_mock();
	list( $code, $data ) = live_owner_req( 'GET', '/live-lab' );
	ok( 200 === $code && 2 === count( $data['rooms']['small']['people'] ?? array() ), 'the monitor: two people in the small room' );
	$t = $data['rooms']['small']['people'][0];
	ok( $t['teacher'] && 'Olívia' === $t['name'] && '1280×720' === $t['tracks'][0]['size'] && 'audio' === $t['tracks'][1]['kind'], '… the teacher with her camera (1280×720) and microphone' );
	$GLOBALS['lk_calls'] = array();
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	OYS_Live_Lab::act( 'small', 'mute', 'b4000000001' );
	OYS_Live_Lab::act( 'small', 'remove', 'b4000000001' );
	ok( 'TR_b' === ( lk_calls( 'MutePublishedTrack' )[0][1]['track_sid'] ?? '' ) && 'b4000000001' === ( lk_calls( 'RemoveParticipant' )[0][1]['identity'] ?? '' ), 'muting a participant\'s microphone, taking them out' );
	wp_set_current_user( 0 );
	list( $code ) = api( 'GET', '/live-lab' );
	ok( in_array( $code, array( 401, 403 ), true ), 'the monitor is only for the studio' );
	remove_filter( 'pre_http_request', $f, 5 );
	// a device's check, from its own test link
	$b      = OYS_Live::TEST_BASE + 2;
	$report = array( 'device' => 'iPhone · Safari 18', 'caps' => array( 'secure' => true, 'webrtc' => true, 'media' => true, 'recorder' => 'video/mp4', 'speech' => false, 'fullscreen' => true ), 'checks' => array( array( 'name' => 'Connecting to signal connection via WebSocket', 'status' => 'success', 'note' => '' ), array( 'name' => 'Can connect via TURN', 'status' => 'failed', 'note' => '<b>timeout</b>' ), array( 'name' => 'x', 'status' => 'hacked' ) ) );
	list( $code ) = api( 'POST', '/live/' . $small->id . '/diag?b=' . $b . '&k=' . OYS_Live::sign( $small->id, $b ), $report );
	$d = OYS_Live_Lab::state()['devices'][0] ?? array();
	ok( 200 === $code && 'iPhone · Safari 18' === $d['device'] && false === $d['ok'] && 'timeout' === $d['checks'][1]['note'] && 'idle' === $d['checks'][2]['status'] && 'Test participant 2' === $d['who'], 'the report is kept (cleaned): one failed line, so not ok' );
	list( $code ) = api( 'POST', '/live/' . $small->id . '/diag?b=' . $b . '&k=wrong', $report );
	eq( 403, $code, 'a forged link can\'t report' );
	$real = make_session( array( 'format' => 'online' ) );
	list( $code ) = api( 'POST', '/live/' . $real->id . '/diag?b=' . $b . '&k=' . OYS_Live::sign( $real->id, $b ), $report );
	eq( 403, $code, 'only the test rooms take reports' );
	unset( $GLOBALS['lk_participants'] );
	live_off();
} );

test( 'Áron 26 Nov: the lab page – the check, the rooms with their moments and links (QR), the devices, the checklist, in Hungarian', function () {
	live_on();
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	OYS_Live_Lab::set_phase( 'small', 'open' );
	OYS_Live_Lab::set_phase( 'private', 'wait' );
	OYS_Live_Lab::save_checks( array( 's' => array( 'teacher_join' => 'ok', 'hand' => 'bad', 'zzz' => 'ok' ), 'n' => array( 'hand' => 'iPhone: the hand did not show' ) ) );
	list( $ok, $bad, $total ) = OYS_Live_Lab::tally();
	ok( 1 === $ok && 1 === $bad && $total >= 30, 'the checklist: one works, one problem, ' . $total . ' points' );
	eq( 'iPhone: the hand did not show', OYS_Live_Lab::state()['checks']['hand']['n'], 'the note is kept' );
	ob_start();
	OYS_Live_Lab::page();
	$html = ob_get_clean();
	ok( str_contains( $html, 'id="check"' ) && str_contains( $html, 'id="rooms"' ) && str_contains( $html, 'id="devices"' ) && str_contains( $html, 'id="list"' ), 'four parts: check, rooms, devices, checklist' );
	ok( 3 === substr_count( $html, 'data-lab-room=' ) && 15 === substr_count( $html, 'name="phase"' ), 'three rooms, five moments each' );
	ok( substr_count( $html, 'data-lab-qr=' ) >= 8 && str_contains( $html, 'is-waiting' ) && str_contains( $html, 'is-live' ), 'QR codes for the links; the moment of each room' );
	ok( str_contains( $html, 'data-oys-diag=' ) && str_contains( $html, 'value="bad" checked' ) && str_contains( $html, 'iPhone: the hand did not show' ), 'the device check here, the ticks and notes' );
	ok( ! str_contains( $html, 'secret-for-tests' ), 'the secret is never on the page' );
	OYS_Live_Lab::new_round();
	ok( ! OYS_Live_Lab::state()['checks'] && 1 === count( OYS_Live_Lab::state()['rounds'] ), 'a new round: empty ticks, the old numbers kept' );
	$po = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/languages/olivia-studio-hu_HU.po' );
	ok( str_contains( $po, 'msgstr "Élő óra teszt"' ) && str_contains( $po, 'msgstr "Eszköz ellenőrzése"' ) && str_contains( $po, 'msgstr "3 perc múlva kezdődik"' ) && str_contains( $po, '„Élő adás indítása” gombra' ), 'in Hungarian, with the real button names' );
	$hub = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/admin/class-hub-admin.php' );
	ok( str_contains( $hub, "\$a( 'oys-live-lab' )" ), 'in the Studio app\'s menu too' );
	ok( is_file( WP_PLUGIN_DIR . '/olivia-studio/assets/vendor/qrcode-generator.js' ) && is_file( WP_PLUGIN_DIR . '/olivia-studio/assets/live-diag.js' ) && is_file( WP_PLUGIN_DIR . '/olivia-studio/assets/live-lab.js' ), 'its scripts are there' );
	wp_set_current_user( 0 );
	live_off();
} );


test( 'Olívia 26 Nov: the unsubscribe link of the preview and the test email does nothing; the studio can switch a customer\'s newsletter back on', function () {
	$o = make_user( 'Olivia' );
	update_user_meta( $o, 'oys_marketing', '1' );
	$id = OYS_Newsletter::save( array( 'subject' => 'Hírek', 'body' => "Szia {first_name}!\n\nÚj workshop." ) );
	$n  = OYS_Newsletter::get( $id );
	[ , $html ] = OYS_Newsletter::email_for( $n, $o, true );
	ok( str_contains( $html, 'oys_unsub=preview' ) && ! str_contains( $html, 'oys_unsub=' . $o . '.' ), 'the preview: a harmless unsubscribe link' );
	$log = sent_mails( fn() => OYS_Newsletter::send_test( $id, get_userdata( $o )->user_email ) );
	ok( 1 === count( $log ) && str_contains( $log[0]['html'], 'oys_unsub=preview' ), 'the test email too' );
	$admin = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/admin/class-admin.php' );
	ok( str_contains( $admin, 'OYS_Newsletter::email_for( $n, get_current_user_id(), true )' ), 'the admin preview uses it' );
	add_filter( 'wp_die_handler', fn() => function ( $msg, $t, $args ) { throw new RuntimeException( 'die:' . ( $args['response'] ?? 0 ) ); } );
	$_GET['oys_unsub'] = 'preview';
	try { OYS_Newsletter::maybe_unsubscribe(); } catch ( RuntimeException $e ) { eq( 'die:200', $e->getMessage(), '„This is only a preview”' ); }
	unset( $_GET['oys_unsub'] );
	remove_all_filters( 'wp_die_handler' );
	eq( '1', get_user_meta( $o, 'oys_marketing', true ), '… and she is still subscribed' );
	[ , $real ] = OYS_Newsletter::email_for( $n, $o );
	ok( str_contains( $real, 'oys_unsub=' . $o . '.' ), 'the real newsletter keeps the real link' );
	// switched back on by the studio (her own click from before)
	update_user_meta( $o, 'oys_marketing', '' );
	list( $code, $data ) = live_owner_req( 'GET', '/customers/' . $o . '/newsletter' );
	ok( 200 === $code && false === $data['newsletter'] && 'Olivia' === get_userdata( $o )->first_name, 'the studio sees it is off' );
	$req = new WP_REST_Request( 'POST', '/oys/v1/customers/' . $o . '/newsletter' );
	$req->set_param( 'on', 1 );
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	$res = rest_do_request( $req );
	wp_set_current_user( 0 );
	ok( 200 === $res->get_status() && true === $res->get_data()['newsletter'] && '1' === get_user_meta( $o, 'oys_marketing', true ), 'switched on again' );
	list( $code ) = api( 'GET', '/customers/' . $o . '/newsletter' );
	ok( in_array( $code, array( 401, 403 ), true ), 'only the studio' );
	ok( str_contains( $admin, "self::form( 'customer_newsletter'" ), 'and on the customer\'s page: „Switch it on (they asked for it)”' );
} );


test( 'Áron 26 Nov: a guest from Motibro completing the account – the participation agreement and a yes or no on the newsletter are required', function () {
	$id = wp_insert_user( array( 'user_login' => 'motibro.guest.' . wp_rand(), 'user_email' => 'motibro.guest.' . wp_rand() . '@example.test', 'user_pass' => wp_generate_password(), 'first_name' => 'Zsófi', 'last_name' => 'Kiss', 'role' => 'oys_customer' ) );
	update_user_meta( $id, 'oys_imported_at', current_time( 'mysql', true ) );
	update_user_meta( $id, 'oys_phone', '+36 30 111 2222' );
	update_user_meta( $id, 'oys_area', 'Budapest' );
	$m = OYS_Customers::missing( $id );
	ok( isset( $m['waiver'], $m['oys_marketing'] ) && 2 === count( $m ), 'an imported guest: the agreement and the newsletter question are missing' );
	wp_set_current_user( $id );
	$html = ( new ReflectionMethod( 'OYS_Frontend', 'tab_profile' ) )->invoke( null, $id );
	ok( preg_match( '/name="oys_marketing" value="1" required>/', $html ) && preg_match( '/name="oys_marketing" value="0" required>/', $html ), 'the profile: yes or no, required, nothing chosen in advance' );
	ok( str_contains( $html, 'name="waiver" value="1" required' ) && str_contains( $html, 'id="oys-p-waiver"' ), '… and the agreement inside the same form, required' );
	// saved without them: still missing
	OYS_Customers::save_profile( $id, array( 'first_name' => 'Zsófi', 'last_name' => 'Kiss', 'oys_phone' => '+36 30 111 2222', 'oys_area' => 'Budapest' ) );
	ok( 2 === count( OYS_Customers::missing( $id ) ), 'saved without them: still asked' );
	OYS_Customers::save_profile( $id, array( 'first_name' => 'Zsófi', 'last_name' => 'Kiss', 'oys_phone' => '+36 30 111 2222', 'oys_area' => 'Budapest', 'waiver' => '1', 'oys_marketing' => '0' ) );
	ok( ! OYS_Customers::missing( $id ) && OYS_Customers::has_waiver( $id ) && '' === get_user_meta( $id, 'oys_marketing', true ) && OYS_Customers::marketing_answered( $id ), '„no, thank you” is an answer: complete, not subscribed' );
	OYS_Customers::save_profile( $id, array( 'oys_marketing' => '1' ) );
	eq( '1', get_user_meta( $id, 'oys_marketing', true ), 'changing it to yes later' );
	$html = ( new ReflectionMethod( 'OYS_Frontend', 'tab_profile' ) )->invoke( null, $id );
	ok( preg_match( '/name="oys_marketing" value="1" required checked/', $html ) && ! str_contains( $html, 'id="oys-p-waiver"' ) && str_contains( $html, 'Read it again' ), 'answered: the choice is shown; the agreement as accepted' );
	wp_set_current_user( 0 );
	$u = make_user( 'Signed' );
	ok( OYS_Customers::marketing_answered( $u ) && ! isset( OYS_Customers::missing( $u )['oys_marketing'] ), 'someone who signed up on the site already answered (the box on the form)' );
} );

test( 'Áron 26 Nov: Notifications – „értesítések fület az adminba is, meg a mobilapra is … Minden ilyen tevékenységről”', function () {
	global $wpdb;
	$wpdb->query( 'DELETE FROM ' . OYS_Activity::table() );
	$staff = wp_insert_user( array( 'user_login' => 'act.staff.' . wp_rand(), 'user_email' => 'act.staff.' . wp_rand() . '@example.test', 'user_pass' => wp_generate_password(), 'role' => 'administrator', 'display_name' => 'Olívia' ) );
	wp_set_current_user( 0 );
	$last = fn() => OYS_Activity::feed( '', 0, 1 )['items'][0] ?? array();
	$count = fn() => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . OYS_Activity::table() );

	// a website message: in the Hub as a conversation, here with who and what, and it opens the conversation
	do_action( 'oys_contact_message', array( 'name' => 'Kiss Anna', 'email' => 'anna.act@example.test', 'phone' => '', 'topic' => 'Egyéni óra', 'message' => 'Szeretnék egy egyéni órát kérni péntekre.' ) );
	$it = $last();
	ok( 'contact' === ( $it['type'] ?? '' ) && str_contains( $it['title'], 'Kiss Anna' ) && str_contains( $it['detail'], 'péntekre' ) && preg_match( '/^t\d+$/', $it['open'] ), 'a website message: who, what, and it opens the conversation' );
	do_action( 'oys_callback_request', '+36 30 123 4567' );
	ok( 'callback' === $last()['type'] && str_contains( $last()['title'], '+36 30 123 4567' ), 'a call-back request with the phone number (it was only an email before)' );

	// accounts: a new account, once; logins on the website's form; a password asked for and set; the profile done
	$u = make_user( 'Aktiv' );
	OYS_Activity::on_signup( $u );
	$n = $count();
	OYS_Activity::on_signup( $u );
	ok( 'signup' === $last()['type'] && $n === $count(), 'a new account is listed once' );
	do_action( 'wp_login', 'x', get_userdata( $u ) );
	ok( 'login' === $last()['type'] && str_contains( $last()['title'], 'Aktiv' ), 'a login on the website' );
	$n = $count();
	do_action( 'wp_login_failed', get_userdata( $u )->user_email );
	eq( $n, $count(), 'a failed login elsewhere (wp-login.php, robots) is not news' );
	$_POST['action'] = 'oys_login';
	do_action( 'wp_login_failed', get_userdata( $u )->user_email );
	do_action( 'wp_login_failed', 'nobody.here@example.test' );
	unset( $_POST['action'] );
	$f = OYS_Activity::feed( '', 0, 2 )['items'];
	ok( 'login_failed' === $f[0]['type'] && str_contains( $f[0]['title'], 'nobody.here@example.test' ) && 'login_failed' === $f[1]['type'] && str_contains( $f[1]['title'], 'Aktiv' ), '… a failed one on the website\'s form: with the name, or the address typed' );
	do_action( 'retrieve_password', get_userdata( $u )->user_login );
	ok( 'reset_request' === $last()['type'], 'asked for a new password' );
	do_action( 'after_password_reset', get_userdata( $u ), 'x' );
	ok( 'password_set' === $last()['type'], '… and set it' );
	OYS_Activity::on_profile( $u, true );
	ok( 'completed' === $last()['type'] && 'accounts' === $last()['cat'], 'the profile complete: can book now' );

	// bookings, payments
	$s = make_session();
	OYS_Passes::grant( $u, array( 'credits' => 2 ) );
	$bid = OYS_Bookings::book_party( $u, $s, array( 'method' => 'credit', 'notify' => false ) );
	ok( 'booked' === $last()['type'] && 's' . $s->id === $last()['open'] && str_contains( $last()['title'], 'Aktiv' ), 'a booking, which opens the class' );
	OYS_Bookings::cancel( $bid, array( 'notify' => false ) );
	ok( 'cancelled' === $last()['type'], 'a cancellation' );
	$oid = OYS_Orders::create( array( 'user_id' => $u, 'description' => 'Csoportos flow jóga', 'amount_cents' => 300000, 'currency' => 'huf' ) );
	ok( 'checkout' === $last()['type'] && str_contains( $last()['detail'], 'Csoportos flow jóga' ), 'a checkout started, with what and how much' );
	OYS_Orders::mark_unpaid( $oid, 'failed' );
	ok( 'failed' === $last()['type'] && 'payments' === $last()['cat'], 'a failed payment' );
	$o2 = OYS_Orders::create( array( 'user_id' => $u, 'description' => 'Bérlet', 'amount_cents' => 2000000, 'currency' => 'huf' ) );
	OYS_Orders::mark_unpaid( $o2, 'expired' );
	ok( 'abandoned' === $last()['type'], 'a checkout left without paying' );

	// the newsletter: signup from oliviajoga.hu, confirmed
	$where = OYS_Activity::nl_where( 'footer', 'https://oliviajoga.hu/esemenyek/' );
	ok( str_contains( $where, 'oliviajoga.hu/esemenyek/' ) && str_contains( $where, 'footer' ), 'where a newsletter signup came from: the site, the page, the form' );
	OYS_Newsletter::subscribe( 'act.nl@example.test', 'Nóra', 'footer', 'https://oliviajoga.hu/' );
	$row = OYS_Newsletter::list_by_email( 'act.nl@example.test' );
	OYS_Newsletter::confirm( $row->id );
	ok( 'nl_confirmed' === $last()['type'] && str_contains( $last()['title'], 'act.nl@example.test' ), 'a newsletter signup confirmed' );
	OYS_Newsletter::list_unsubscribe( $row->id );
	ok( 'nl_unsub' === $last()['type'], '… and an unsubscribe' );

	// what the studio does itself is not news to it
	wp_set_current_user( $staff );
	$n = $count();
	OYS_Activity::on_signup( make_user( 'ByStudio' ) );
	do_action( 'wp_login', 'x', get_userdata( $staff ) );
	eq( $n, $count(), 'the studio\'s own doings are not listed' );
	wp_set_current_user( 0 );

	// the push: the important ones, to whoever wants them
	$keep = get_option( OYS_Studio_App::SUBS );
	delete_option( OYS_Studio_App::SUBS );
	$ep = 'https://push.example.test/send/activity';
	OYS_Studio_App::subscribe( $staff, $ep, 'iPhone' );
	OYS_Activity::on_signup( make_user( 'Pushy' ) );
	$got = OYS_Studio_App::pull( $ep );
	ok( 1 === count( $got ) && str_contains( $got[0]['title'], 'Pushy' ) && str_contains( $got[0]['url'], 'open=alerts' ), 'a new account arrives on the phone and opens Notifications' );
	OYS_Activity::on_booked( OYS_Bookings::book_party( $u, $s, array( 'method' => 'credit', 'notify' => false ) ) );
	$pushes = array_filter( OYS_Studio_App::pull( $ep ), fn( $p ) => str_starts_with( (string) $p['tag'], 'act-' ) );
	eq( array(), array_values( $pushes ), 'a booking: listed, but no second push (the booking push already comes)' );
	OYS_Hub::save_prefs( $staff, array( 'push_activity' => 0 ) );
	OYS_Activity::on_signup( make_user( 'Quiet' ) );
	eq( array(), OYS_Studio_App::pull( $ep ), 'switched off in My settings: listed, no push' );
	ok( 0 === OYS_Hub::prefs( $staff )['push_activity'] && 1 === OYS_Hub::prefs( $u )['push_activity'], 'the switch is per person, on by default' );
	OYS_Hub::save_prefs( $staff, array( 'push_activity' => 1 ) );
	false === $keep ? delete_option( OYS_Studio_App::SUBS ) : update_option( OYS_Studio_App::SUBS, $keep, false );

	// reading: unread, seen, by category, REST for the studio only
	wp_set_current_user( $staff );
	$unread = OYS_Activity::unread();
	ok( $unread >= 15, 'unread for the studio: everything above (' . $unread . ')' );
	$pay = OYS_Activity::feed( 'payments' );
	ok( $pay['items'] && ! array_filter( $pay['items'], fn( $i ) => 'payments' !== $i['cat'] ) && $pay['cats']['payments'] >= 3, 'a category on its own, with its count' );
	$res = rest_do_request( new WP_REST_Request( 'GET', '/oys/v1/hub/activity' ) );
	ok( 200 === $res->get_status() && $res->get_data()['items'][0]['new'] && '' !== $res->get_data()['items'][0]['time'] && '' !== $res->get_data()['items'][0]['dayLabel'], 'the list over REST: new ones marked, with the day and the time' );
	$req = new WP_REST_Request( 'POST', '/oys/v1/hub/activity/seen' );
	$req->set_param( 'upto', $res->get_data()['items'][0]['id'] );
	eq( 0, rest_do_request( $req )->get_data()['unread'], 'opened: nothing new' );
	$poll = rest_do_request( new WP_REST_Request( 'GET', '/oys/v1/hub/poll' ) )->get_data();
	ok( array_key_exists( 'activity', $poll ) && 0 === $poll['activity'], 'the Hub\'s poll brings the number for the tab' );
	wp_set_current_user( $u );
	eq( 403, rest_do_request( new WP_REST_Request( 'GET', '/oys/v1/hub/activity' ) )->get_status(), 'a customer cannot read it' );
	wp_set_current_user( $staff );

	// everywhere: the Hub tab, Studio → Notifications, the bell
	$js = (string) file_get_contents( OYS_DIR . 'assets/hub.js' );
	ok( str_contains( $js, "[ 'alerts', 'bell', T.alerts ]" ) && str_contains( $js, 'data-panel="alerts"' ) && str_contains( $js, "api( 'activity?cat='" ), 'the Hub (admin and phone app) has a Notifications tab' );
	ok( str_contains( OYS_Studio_App::hub_target( 'alerts', $staff ), '#alerts' ), 'the app opens on it from a push' );
	if ( ! class_exists( 'OYS_Hub_Admin' ) ) {
		require_once OYS_DIR . 'includes/admin/class-hub-admin.php';
	}
	$_GET['page'] = 'oys-activity';
	ok( str_contains( (string) file_get_contents( OYS_DIR . 'includes/admin/class-hub-admin.php' ), "array( 'oys', 'oys-hub', 'oys-activity' )" ) && 'alerts' === ( new ReflectionMethod( 'OYS_Hub_Admin', 'boot_data' ) )->invoke( null )['start'], 'Studio → Notifications opens the Hub on the tab' );
	unset( $_GET['page'] );
	wp_set_current_user( 0 );
	OYS_Activity::log( 'signup', array( 'title' => 'Új fiók: Teszt', 'user' => make_user( 'Bell' ) ) );
	wp_set_current_user( $staff );
	require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
	$bar = new WP_Admin_Bar();
	OYS_Activity::admin_bar( $bar );
	$node = $bar->get_node( 'oys-activity' );
	ok( $node && str_contains( $node->href, 'page=oys-activity' ) && str_contains( $node->title, '>1<' ), 'the bell in the admin bar, with the number' );

	// the last 30 days filled in once, in time order, nothing „new”; Motibro's guests are not new accounts
	$old = make_user( 'Imported' );
	update_user_meta( $old, 'oys_imported_at', current_time( 'mysql', true ) );
	$wpdb->query( 'DELETE FROM ' . OYS_Activity::table() );
	$n = OYS_Activity::backfill();
	$all = OYS_Activity::feed( '', 0, 200 )['items'];
	$ids = array_column( $all, 'id' );
	ok( $n > 5 && $all && array_filter( $all, fn( $i ) => 'signup' === $i['type'] && str_contains( $i['title'], 'Aktiv' ) ) && ! array_filter( $all, fn( $i ) => 'signup' === $i['type'] && str_contains( $i['title'], 'Imported' ) ), 'the history: accounts made here, not the ones brought over from Motibro' );
	ok( array_filter( $all, fn( $i ) => 'contact' === $i['type'] ) && array_filter( $all, fn( $i ) => 'checkout' === $i['type'] ) && array_filter( $all, fn( $i ) => 'nl_confirmed' === $i['type'] ), '… messages, payments, the newsletter too' );
	eq( 0, OYS_Activity::unread( $staff ), '… nothing of it counts as new' );
	$desc = $ids;
	rsort( $desc );
	ok( $ids === $desc, 'newest first' );
	$wpdb->insert( OYS_Activity::table(), array( 'created_at' => oys_utc_plus( -200 * DAY_IN_SECONDS ), 'type' => 'login', 'cat' => 'accounts', 'title' => 'Régi', 'ref' => 'old-one' ) );
	OYS_Activity::prune();
	eq( '0', (string) $wpdb->get_var( "SELECT COUNT(*) FROM " . OYS_Activity::table() . " WHERE ref = 'old-one'" ), 'kept for 180 days' );
	wp_set_current_user( 0 );
} );

test( 'Áron 26 Nov (video from the iPhone app): „nem lehet görgetni … amikor átkattintunk egy új fülre … mindenhol javítsd”', function () {
	$css = (string) file_get_contents( OYS_DIR . 'assets/hub.css' );
	$js  = (string) file_get_contents( OYS_DIR . 'assets/hub.js' );
	$ph  = substr( $css, (int) strpos( $css, 'The Hub on a phone and in the iPhone app' ) );
	ok( str_contains( $ph, 'body.oys-hub-screen .hub-view { height: auto; overflow: visible; }' ) && str_contains( $ph, 'body.oys-hub-screen .hub-main { position: static;' ) && str_contains( $ph, 'body.oys-hub-screen .hub-items { overflow: visible; }' ), 'on a phone the page itself scrolls: no inner scroll boxes that iOS freezes after a tab switch' );
	ok( str_contains( $ph, 'body.oys-hub-screen .hub-nav { position: fixed;' ) && str_contains( $ph, 'padding: env(safe-area-inset-top, 0px) 0 calc(68px + env(safe-area-inset-bottom, 0px));' ), 'the bottom bar is fixed, nothing ends up under it, the status bar and the home bar keep their space' );
	ok( str_contains( $ph, 'height: var(--hub-vv-h, 100vh);' ) && str_contains( $js, "root.style.setProperty( '--hub-vv-h'" ), 'a conversation is a full-screen layer inside what is visible, the keyboard does not cover the message box' );
	ok( str_contains( $js, "document.documentElement.classList.toggle( 'oys-hub-locked', layer )" ) && str_contains( $ph, 'html.oys-hub-locked' ) && str_contains( $js, "nudge( $( '[data-msgs]' ) );" ), 'behind a layer the page stays still, and the layer\'s own list scrolls at once (nudged after every render)' );
	ok( str_contains( $ph, 'overscroll-behavior-y: none' ) && str_contains( $ph, '.hub input, .hub textarea, .hub select, .hub-sheet input, .hub-sheet textarea, .hub-sheet select { font-size: 16px !important; }' ), 'no rubber-banding, no zoom on tapping a field' );
	ok( str_contains( $ph, '.hub-nav__tab--settings { display: none; }' ) && str_contains( $js, 'hub-tile hub-tile--phone" data-goview="settings"' ), 'five tabs on a phone; My settings is the first tile under More' );
	ok( str_contains( $css, 'p.hub-more { margin: 10px 2px 0; }' ), 'the More view is no longer pushed down by the „more” link style' );
	ok( str_contains( (string) file_get_contents( OYS_DIR . 'includes/admin/class-hub-admin.php' ), "admin_viewport_meta', fn( \$m ) => self::is_hub_screen() ? \$m . ',viewport-fit=cover'" ), 'the Hub uses the whole iPhone screen and keeps the bars free itself' );
} );

test( 'Áron 26 Nov: „Nincs helyszíni fizetés … online fizetés van csak. Meg a motibrós azonosítókat … szedjük ki”', function () {
	if ( ! class_exists( 'OYS_Admin' ) ) {
		require_once OYS_DIR . 'includes/admin/class-admin.php';
	}
	$u = make_user( 'Adatlap' );
	update_user_meta( $u, 'oys_ext_source', 'motibro' );
	update_user_meta( $u, 'oys_ext_id', 'MB-998877' );
	update_user_meta( $u, 'oys_billing_address', 'Minta utca 1.' );
	update_user_meta( $u, 'oys_tax_number', '12345678-1-42' );
	update_user_meta( $u, 'oys_first_visit', '2024-03-05 18:00' );
	update_user_meta( $u, 'oys_note', 'Térdére figyelni' );
	$keep = OYS_Settings::get( 'pay_later' );
	$page = function () use ( $u ) {
		ob_start();
		( new ReflectionMethod( 'OYS_Admin', 'page_customer' ) )->invoke( null, $u );
		return (string) ob_get_clean();
	};
	OYS_Settings::update( array( 'pay_later' => 'off' ) );
	$html = $page();
	ok( ! str_contains( $html, 'Pay at the studio' ) && ! str_contains( $html, 'Fizetés a helyszínen' ), 'online only: no „Pay at the studio: allowed” on the customer page' );
	ok( ! str_contains( $html, 'MB-998877' ) && ! str_contains( $html, 'Minta utca 1.' ) && ! str_contains( $html, '12345678-1-42' ), '… no Motibro id, no billing data from Motibro' );
	ok( str_contains( $html, '2024-03-05 18:00' ) && str_contains( $html, 'Térdére figyelni' ), '… what still helps stays: the first class, the note' );
	OYS_Settings::update( array( 'pay_later' => 'all' ) );
	ok( str_contains( $page(), 'pay_later_reset' ) || str_contains( $page(), 'Pay at the studio' ) || str_contains( $page(), 'Fizetés a helyszínen' ), 'a studio that takes payment on the spot still sees it' );
	OYS_Settings::update( array( 'pay_later' => $keep ) );
} );

test( 'Áron, 15 December: an unfinished card payment does not stay „Fizetés elkezdve” for ever – the site asks Stripe', function () {
	global $wpdb;
	$asked = array();
	$fake  = function ( $pre, $args, $url ) use ( &$asked ) {
		if ( ! str_starts_with( $url, OYS_Stripe::api_base() ) || ! preg_match( '#/v1/checkout/sessions/(cs_sweep_\w+)#', $url, $m ) ) {
			return $pre;
		}
		$asked[] = $m[1];
		$code    = 200;
		$json    = array( 'id' => $m[1], 'status' => 'open', 'payment_status' => 'unpaid' );
		if ( 'cs_sweep_exp' === $m[1] ) {
			$json['status'] = 'expired';
		} elseif ( 'cs_sweep_paid' === $m[1] ) {
			$json = array( 'id' => $m[1], 'status' => 'complete', 'payment_status' => 'paid', 'amount_total' => 300000, 'payment_intent' => array( 'id' => 'pi_sweep', 'latest_charge' => array( 'receipt_url' => 'https://pay.stripe.test/r' ) ) );
		} elseif ( 'cs_sweep_err' === $m[1] ) {
			$code = 404;
			$json = array( 'error' => array( 'message' => 'No such checkout.session' ) );
		}
		return array( 'headers' => array(), 'body' => wp_json_encode( $json ), 'response' => array( 'code' => $code, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	};
	add_filter( 'pre_http_request', $fake, 4, 3 );
	$t     = OYS_Install::table( 'orders' );
	$order = function ( $cs, $minutes_ago ) use ( $wpdb, $t ) {
		$u  = make_user( 'Sweep' );
		$s  = make_session();
		$id = OYS_Orders::create( array( 'user_id' => $u, 'type' => 'dropin', 'session_id' => $s->id, 'amount_cents' => 300000 ) );
		OYS_Bookings::hold( $u, $s, $id );
		OYS_Orders::update( $id, array( 'stripe_session_id' => $cs ) );
		$wpdb->update( $t, array( 'created_at' => oys_utc_plus( -$minutes_ago * MINUTE_IN_SECONDS ) ), array( 'id' => $id ) );
		delete_transient( 'oys_sweep_' . $id );
		return $id;
	};
	$exp  = $order( 'cs_sweep_exp', 40 );
	$paid = $order( 'cs_sweep_paid', 40 );
	$err  = $order( 'cs_sweep_err', 40 );
	$open = $order( 'cs_sweep_new', 8 ); // the guest may still be typing her card
	$old  = $order( 'cs_sweep_old', 60 * 24 * 10 );
	OYS_Stripe::sweep( 10 );
	eq( 'expired', OYS_Orders::get( $exp )->status, 'the Stripe page ran out → „Félbehagyva”' );
	eq( array(), array_filter( OYS_Bookings::for_order( $exp ), fn( $b ) => 'pending' === $b->status ), '… and her seat is free' );
	ok( 'paid' === OYS_Orders::get( $paid )->status && 'pi_sweep' === OYS_Orders::get( $paid )->stripe_payment_intent, 'a payment whose webhook got lost is booked as paid' );
	ok( 'pending' === OYS_Orders::get( $open )->status && ! in_array( 'cs_sweep_new', $asked, true ), 'an 8-minute-old one is not asked about: the page is still open' );
	ok( ! in_array( 'cs_sweep_old', $asked, true ), 'nothing older than a week' );
	eq( 'pending', OYS_Orders::get( $err )->status, 'a session Stripe can\'t find stays as it is' );
	$asked = array();
	OYS_Stripe::sweep( 10 );
	ok( ! in_array( 'cs_sweep_err', $asked, true ) && ! in_array( 'cs_sweep_exp', $asked, true ), '… and is not asked again every five minutes; the finished ones are not asked again' );
	ok( false !== has_action( 'oys_frequent', array( 'OYS_Cron', 'frequent' ) ) && str_contains( (string) file_get_contents( OYS_DIR . 'includes/class-cron.php' ), 'OYS_Stripe::sweep()' ), 'it runs with the five-minute jobs' );
	remove_filter( 'pre_http_request', $fake, 4 );
	foreach ( array( $exp, $paid, $err, $open, $old ) as $id ) {
		delete_transient( 'oys_sweep_' . $id );
		$wpdb->update( $t, array( 'status' => 'failed' ), array( 'id' => $id, 'status' => 'pending' ) );
	}
} );

test( 'Áron, 15 December: „ez így félrevezető mindenkinek” – an opened payment page says „Még nem fizetett”', function () {
	global $wpdb;
	eq( 'Még nem fizetett', OYS_I18n::with( 'hu', fn() => OYS_Orders::statuses()['pending'] ), 'the payments list: „Még nem fizetett”, not „Fizetés elkezdve”' );
	eq( 'Még nem fizetett', OYS_I18n::with( 'hu', fn() => OYS_Memberships::statuses()['incomplete'] ), '… the same for a membership whose first payment is not done' );
	eq( 'Megnyitotta a fizetési oldalt: %s', OYS_I18n::with( 'hu', fn() => __( 'Opened the payment page: %s', 'olivia-studio' ) ), 'the studio feed: „Megnyitotta a fizetési oldalt”' );
	eq( 'még nem fizetett', OYS_I18n::with( 'hu', fn() => __( 'not paid yet', 'olivia-studio' ) ), '… „még nem fizetett”, not „most a fizetési oldalon van”' );
	$src = (string) file_get_contents( OYS_DIR . 'includes/class-activity.php' ) . file_get_contents( OYS_DIR . 'includes/class-orders.php' );
	ok( ! str_contains( $src, "'Checkout started" ) && ! str_contains( $src, 'on the payment page now' ), 'the old words are gone from the code' );
	$guide = (string) file_get_contents( OYS_DIR . 'includes/views/studio-guide-hu.php' );
	ok( str_contains( $guide, 'Még nem fizetett' ) && ! str_contains( $guide, 'Fizetés elkezdve' ) && str_contains( $guide, 'A Stripe-ban ilyenkor még nem látszik semmi' ), 'the Studio guide explains it' );

	// the entries already in the feed get the new words (database upgrade)
	$wpdb->insert( OYS_Activity::table(), array( 'created_at' => oys_now(), 'type' => 'checkout', 'cat' => 'payments', 'title' => 'Fizetést kezdett: Próba Vendég', 'detail' => 'Alkalmi jegy · 3 000 Ft · most a fizetési oldalon van', 'ref' => 'oc-mig-' . wp_generate_password( 6, false ) ) );
	$id = (int) $wpdb->insert_id;
	update_option( 'oys_db_version', '18' );
	OYS_Install::maybe_upgrade();
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT title, detail FROM ' . OYS_Activity::table() . ' WHERE id = %d', $id ) );
	ok( 'Megnyitotta a fizetési oldalt: Próba Vendég' === $row->title && 'Alkalmi jegy · 3 000 Ft · még nem fizetett' === $row->detail, 'an old „Fizetést kezdett … most a fizetési oldalon van” entry now reads right' );
	eq( OYS_DB_VERSION, get_option( 'oys_db_version' ), 'the upgrade ran once' );
	$wpdb->delete( OYS_Activity::table(), array( 'id' => $id ) );
} );

test( 'Áron, 15 December (iPhone screenshot): the bottom bar does not ride up over the keyboard while typing', function () {
	$js  = (string) file_get_contents( get_template_directory() . '/assets/site.js' );
	$css = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $js, "addEventListener('focusin'" ) && str_contains( $js, "doc.classList.add('is-typing')" ) && str_contains( $js, "doc.classList.remove('is-typing')" ), 'a field that opens the keyboard marks the page as typing, leaving it clears it' );
	ok( str_contains( $js, ':not([type=checkbox])' ) && str_contains( $js, ':not([type=submit])' ), '… ticks and buttons do not count' );
	ok( str_contains( $css, '.is-typing body:not(.nav-open) .tabbar { display: none; }' ), 'while typing the bar steps aside (not while the menu is open)' );
} );

test( 'Áron, 15 December: „Oda menjen egy szemecske, hogy megnézze a jelszót” – an eye in every password field', function () {
	$js  = (string) file_get_contents( OYS_DIR . 'assets/oys.js' );
	$css = (string) file_get_contents( OYS_DIR . 'assets/oys.css' );
	ok( str_contains( $js, "document.querySelectorAll('input[type=\"password\"]').forEach(eye)" ) && str_contains( $js, "p.type = show ? 'text' : 'password'" ), 'every password field gets the eye; a tap shows the password, another hides it' );
	ok( str_contains( $js, "addEventListener('mousedown', function (e) { e.preventDefault(); })" ), '… the phone keyboard stays open' );
	ok( str_contains( $js, "p.form.addEventListener('submit', function () { set(false); })" ), '… hidden again on sending, so the browser still offers to save it' );
	ok( str_contains( $css, '.oys-pw__eye {' ) && str_contains( $css, 'width: 44px; height: 44px;' ), 'a 44 px target inside the field' );
	eq( 'Jelszó megjelenítése', OYS_I18n::with( 'hu', fn() => __( 'Show password', 'olivia-studio' ) ), '„Jelszó megjelenítése”' );
	eq( 'Jelszó elrejtése', OYS_I18n::with( 'hu', fn() => __( 'Hide password', 'olivia-studio' ) ), '„Jelszó elrejtése”' );
	OYS_Frontend::assets();
	$inline = implode( '', (array) wp_scripts()->get_data( 'olivia-studio', 'before' ) );
	ok( str_contains( $inline, 'window.oysPw=' ), 'the words come with the page, in its language' );
	ok( str_contains( (string) file_get_contents( OYS_DIR . 'includes/class-welcome.php' ), 'id="oys-setpass-password" data-oys-eye="0"' ), 'the welcome page keeps its own „show while I type” switch' );
} );

test( 'Áron, 15 December: no „came / did not come” – Olivia edits the list (someone wrote on Messenger that they can\'t come)', function () {
	global $wpdb;
	$admin = make_user( 'Olivia Roster' );
	get_userdata( $admin )->set_role( 'administrator' );
	$prev = get_current_user_id();
	wp_set_current_user( $admin );
	$hours = (int) OYS_Settings::get( 'cancel_hours' );
	$early = make_session( array( 'format' => 'online', 'in_hours' => $hours + 24 ) );
	$late  = make_session( array( 'format' => 'online', 'in_hours' => max( 1, $hours - 2 ) ) );
	$past  = make_session( array( 'format' => 'online', 'in_hours' => -2 ) );
	$who   = array();
	foreach ( array( 'Messenger', 'Keso', 'Mar', 'Megbocsat', 'Utana' ) as $n ) {
		$who[ $n ] = make_user( $n );
		OYS_Passes::grant( $who[ $n ], array( 'credits' => 5, 'kind' => 'online' ) );
	}
	try {
		$b1 = OYS_Bookings::book_with_credit( $who['Messenger'], $early, false, 'online' );
		$b2 = OYS_Bookings::book_with_credit( $who['Keso'], $late, false, 'online' );
		$b3 = OYS_Bookings::book_with_credit( $who['Megbocsat'], $late, false, 'online' );
		$b4 = OYS_Bookings::book_manual( $who['Utana'], $past, 'comp', false, true, 'online' );
		OYS_Bookings::set_attendance( $b4, 'no_show' ); // the old automatic marking ran already
		ok( ! is_wp_error( $b1 ) && ! is_wp_error( $b2 ) && ! is_wp_error( $b3 ), 'three people booked with their passes' );
		$bal = fn( $u ) => OYS_Passes::balance( $u, 'online' );
		eq( 4, $bal( $who['Messenger'] ), 'booking took one class from the pass' );

		$sheet = OYS_Hub_Classes::sheet( $early );
		ok( $sheet['canCancel'] && $hours === $sheet['hours'] && false === $sheet['people'][0]['late'], 'the list can be edited; in time → the class goes back' );
		ok( true === OYS_Hub_Classes::sheet( $late )['people'][0]['late'], 'inside the window → late' );

		$mails = sent_mails( function () use ( $early, $b1, &$done ) { $done = OYS_Hub_Classes::cancel( $early, $b1 ); } );
		eq( 'Lemondva. Az alkalom visszakerült a bérletére.', OYS_I18n::with( 'hu', fn() => __( 'Cancelled. The class is back on their pass.', 'olivia-studio' ) ), 'what she reads (hu)' );
		eq( 'Cancelled. The class is back on their pass.', $done, 'in time: cancelled, the class back on the pass' );
		eq( 'cancelled', OYS_Bookings::get( $b1 )->status, '… off the list' );
		eq( 5, $bal( $who['Messenger'] ), '… the pass has it back' );
		$to = array_column( $mails, 'to' );
		ok( in_array( get_userdata( $who['Messenger'] )->user_email, $to, true ), 'the guest gets the usual cancellation email' );
		ok( 1 === count( $mails ), '… and Olivia gets no „X cancelled” about what she did herself' );

		eq( 'Cancelled. By the rules the class is used up.', OYS_Hub_Classes::cancel( $late, $b2 ), 'late: by the rules the class is used up' );
		ok( 'late_cancelled' === OYS_Bookings::get( $b2 )->status && 4 === $bal( $who['Keso'] ), '… late cancel, the pass stays at 4' );
		eq( 'Cancelled. The class is back on their pass.', OYS_Hub_Classes::cancel( $late, $b3, true ), 'late, but „Give the class back anyway”' );
		ok( 'cancelled' === OYS_Bookings::get( $b3 )->status && 5 === $bal( $who['Megbocsat'] ), '… the pass has it back' );

		ok( ! is_wp_error( OYS_Hub_Classes::cancel( $past, $b4 ) ) && 'late_cancelled' === OYS_Bookings::get( $b4 )->status, 'after the class too, even if it was marked already (she hears about it later)' );
		ok( is_wp_error( OYS_Hub_Classes::cancel( $early, $b4 ) ), 'a booking of another class is refused' );
		ok( is_wp_error( OYS_Hub_Classes::cancel( $early, $b1 ) ), 'a cancelled one can not be cancelled again' );

		// a customer still can't cancel after the start (only the studio can)
		$c  = make_user( 'Ugyfel' );
		$cs = make_session( array( 'format' => 'online', 'in_hours' => -0.2 ) );
		$cb = OYS_Bookings::book_manual( $c, $cs, 'comp', false, true, 'online' );
		ok( is_wp_error( OYS_Bookings::cancel( $cb ) ), 'the customer\'s own cancel after the start is still refused' );

		// through the Hub's REST
		$b5  = OYS_Bookings::book_with_credit( $who['Mar'], $early, false, 'online' );
		$req = new WP_REST_Request( 'POST', '/' . OYS_Hub::NS . '/hub/class/' . (int) $early->id . '/cancel' );
		$req->set_param( 'booking', $b5 );
		$res = rest_do_request( $req );
		$d   = $res->get_data();
		ok( 200 === $res->get_status() && 'Cancelled. The class is back on their pass.' === ( $d['done'] ?? '' ) && ! in_array( $b5, array_column( $d['people'], 'booking' ), true ), 'the app: one tap + confirm, the sheet comes back without them and says what happened' );

		// the app: no „came / did not come” any more
		$js = (string) file_get_contents( OYS_DIR . 'assets/hub.js' );
		ok( ! str_contains( $js, 'data-mark=' ) && ! str_contains( $js, 'data-all="attended"' ) && ! str_contains( $js, 'T.autoLive' ), 'the ✓ / ✕ buttons, „Everyone came” and the auto-marking note are gone' );
		ok( str_contains( $js, 'data-cancel="' ) && str_contains( $js, 'data-forgive' ) && str_contains( $js, "'class/' + d.id + '/cancel'" ), 'instead: „Lemondás” per person, with „Mégis visszakapja az alkalmat” when late' );
		ok( ! str_contains( $js, "[ 'push_sheet', T.pushSheet ]" ), 'no „who came?” notification setting' );
		eq( 'Lemondod %s foglalását?', OYS_I18n::with( 'hu', fn() => __( 'Cancel %s\'s booking?', 'olivia-studio' ) ), '„Lemondod … foglalását?”' );
		eq( 'Mégis visszakapja az alkalmat', OYS_I18n::with( 'hu', fn() => __( 'Give the class back anyway', 'olivia-studio' ) ), '„Mégis visszakapja az alkalmat”' );
		$guide = (string) file_get_contents( OYS_DIR . 'includes/views/studio-guide-hu.php' );
		ok( str_contains( $guide, 'Lemondás valaki helyett' ) && ! str_contains( $guide, '✓ Itt volt' ), 'the Studio guide explains the new way' );
		$admin_src = (string) file_get_contents( OYS_DIR . 'includes/admin/class-admin.php' );
		ok( ! str_contains( $admin_src, '<button name="do" value="no_show"' ) && str_contains( $admin_src, 'OYS_Hub_Classes::cancel( $s, (int) $_POST[\'booking\'], ! empty( $_POST[\'forgive\'] ) )' ), 'the desktop list: no „Here / No-show”, the same cancel' );
	} finally {
		wp_set_current_user( $prev );
	}
} );

test( 'Áron, 15 December: „Csinálj 3 kupont, ami 100% kedvezményt ad.”', function () {
	global $wpdb;
	$t    = OYS_Install::table( 'coupons' );
	$keep = get_option( 'oy_edition' );
	$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE note LIKE %s", $wpdb->esc_like( 'Áron, 2026-12-15 – 100%' ) . '%' ) );
	delete_option( 'oy_coupons_1215_rev' );
	update_option( 'oy_edition', 'hu-online' );
	$log  = oy_migrate_coupons_1215();
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE note LIKE %s ORDER BY id", $wpdb->esc_like( 'Áron, 2026-12-15 – 100%' ) . '%' ) );
	eq( 3, count( $rows ), 'three codes on the online site' );
	ok( 3 === count( array_filter( $rows, fn( $c ) => 'percent' === $c->kind && 100 === (int) $c->value && 1 === (int) $c->max_uses && 'classes' === $c->applies && ! $c->expires_at && 0 === (int) $c->user_id ) ), 'each 100% off a drop-in class („csak alkalmi órákra”), single use, anyone, no end date' );
	eq( 3, count( array_unique( array_column( $rows, 'code' ) ) ), 'three different random codes' );
	ok( $log && str_contains( $log[0], '3 coupon' ), 'the update log says so (not the codes)' );
	ok( ! str_contains( implode( ' ', $log ), $rows[0]->code ), '… the codes are not in the log' );
	eq( array(), oy_migrate_coupons_1215(), 'once' );
	$wpdb->delete( $t, array( 'id' => $rows[0]->id ) );
	oy_migrate_coupons_1215();
	eq( 2, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE note LIKE %s", $wpdb->esc_like( 'Áron, 2026-12-15 – 100%' ) . '%' ) ), 'a code deleted on the site does not come back with the next update' );
	// with a code: a drop-in class is free, no Stripe page
	$u  = make_user( 'Kupon' );
	$s  = make_session( array( 'price' => 300000 ) );
	$c  = OYS_Coupons::validate( $rows[1]->code, $u, 'classes' );
	ok( ! is_wp_error( $c ), 'the code works for a drop-in class' );
	ok( is_wp_error( OYS_Coupons::validate( $rows[1]->code, $u, 'passes' ) ), '… not for a pass' );
	// the codes already made on the live site as „passes and classes” become classes only, keeping their codes
	$wpdb->query( $wpdb->prepare( "UPDATE $t SET applies = 'all' WHERE note LIKE %s", $wpdb->esc_like( 'Áron, 2026-12-15 – 100%' ) . '%' ) );
	$before = $wpdb->get_col( $wpdb->prepare( "SELECT code FROM $t WHERE note LIKE %s ORDER BY id", $wpdb->esc_like( 'Áron, 2026-12-15 – 100%' ) . '%' ) );
	delete_option( 'oy_coupons_1215b_rev' );
	$log2 = oy_migrate_coupons_1215b();
	eq( array( 'classes' ), array_values( array_unique( $wpdb->get_col( $wpdb->prepare( "SELECT applies FROM $t WHERE note LIKE %s", $wpdb->esc_like( 'Áron, 2026-12-15 – 100%' ) . '%' ) ) ) ), 'the live codes: drop-in classes only' );
	eq( $before, $wpdb->get_col( $wpdb->prepare( "SELECT code FROM $t WHERE note LIKE %s ORDER BY id", $wpdb->esc_like( 'Áron, 2026-12-15 – 100%' ) . '%' ) ), '… the same codes (already sent ones still work)' );
	ok( $log2 && str_contains( $log2[0], 'drop-in classes only' ), '… and the update log says so' );
	eq( array(), oy_migrate_coupons_1215b(), '… once' );
	delete_option( 'oy_coupons_1215b_rev' );
	$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE note LIKE %s", $wpdb->esc_like( 'Áron, 2026-12-15 – 100%' ) . '%' ) );
	update_option( 'oy_edition', $keep );
	delete_option( 'oy_coupons_1215_rev' );
	ok( str_contains( (string) file_get_contents( dirname( realpath( OYS_DIR ) ) . '/hpv/hpv.php' ), 'oy_migrate_coupons_1215()' ), 'it runs with the theme update' );
} );

test( 'Áron, 16 December: „kikapcsolom, utána nem kapcsol vissza” – the camera turned on again shows one\'s own picture', function () {
	$js = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
	ok( str_contains( $js, 'function selfVideo()' ) && str_contains( $js, 'attachVideo(pub.track, lp, true)' ), 'one\'s own picture is put back when the camera is on again (LiveKit only unmutes it, no new publication)' );
	ok( str_contains( $js, "} else {\n\t\t\t\t\tselfVideo();" ) && str_contains( $js, "selfVideo(); // the camera is on again" ), '… from the camera button and from LiveKit\'s „unmuted” too' );
	$fake = (string) file_get_contents( dirname( realpath( OYS_DIR ) ) . '/dev/tests/live-devices/fake-lk.js' );
	ok( str_contains( $fake, 'RoomEvent.TrackUnmuted : RoomEvent.TrackMuted' ), 'the device tests\' LiveKit mutes like the real one (dev/tests/live-devices/toggle.js)' );
} );

test( 'Áron, 16 December: the teacher\'s music – start / stop, a timeline to see and drag', function () {
	$js   = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
	$html = (string) file_get_contents( OYS_DIR . 'includes/class-live.php' );
	ok( str_contains( $html, 'data-live-music-seek ' ) && str_contains( $html, 'data-live-music-at' ) && str_contains( $html, 'data-live-music-len' ), 'a timeline: where the song is and how long it is' );
	ok( str_contains( $html, 'data-live-music-prev' ) && str_contains( $html, 'data-live-music-play' ) && str_contains( $html, 'data-live-music-stop' ) && str_contains( $html, 'data-live-music-next' ), '⏮ ▶/⏸ ⏹ ⏭' );
	ok( str_contains( $js, "music.el.currentTime = +seekIn.value" ) && str_contains( $js, "['timeupdate', 'loadedmetadata', 'durationchange', 'seeked', 'emptied']" ), 'dragging the timeline jumps there; it follows the song' );
	ok( str_contains( $js, 'if (music.el.currentTime > 3 || music.files.length < 2)' ), '⏮: past the first seconds the song from the start, else the previous one' );
	eq( 'Zene leállítása', OYS_I18n::with( 'hu', fn() => __( 'Stop the music', 'olivia-studio' ) ), '„Zene leállítása”' );
	eq( 'Hol tart a zene – húzd, hogy beleugorj', OYS_I18n::with( 'hu', fn() => __( 'Where the music is – drag to jump', 'olivia-studio' ) ), '„Hol tart a zene – húzd, hogy beleugorj”' );
	ok( is_file( dirname( realpath( OYS_DIR ) ) . '/dev/tests/live-devices/music.js' ), 'the browser test: dev/tests/live-devices/music.js' );
} );

test( 'Áron, 16 December: „itt a chat nagyon csúnya” – the chat beside the class afterwards as a messenger card', function () {
	$css = (string) file_get_contents( OYS_DIR . 'assets/oys.css' );
	$js  = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
	ok( str_contains( $css, '.oys-live__send { width: 44px; height: 44px;' ) && str_contains( $css, '.oys-live__send span { position: absolute; width: 1px;' ), 'the send button: round, the icon only (the word squeezed the text field)' );
	ok( str_contains( $css, '.oys-live:not(.is-live) .oys-live__messages { min-height: 260px;' ) && str_contains( $css, '.oys-live:not(.is-live) .oys-live__form { gap: .45rem; padding:' ), 'a card: the head, the messages on a soft background, the writing row at the bottom' );
	ok( str_contains( $js, "area.style.overflowY = area.scrollHeight + 2 > 132 ? 'auto' : 'hidden';" ) && str_contains( $css, '.oys-live__form textarea { overflow-y: hidden; }' ), 'no scroll bar in the text field until it is five lines long' );
} );

test( 'Áron, 16 December: the visitor\'s own time beside the class times; a class going on now is not „upcoming”', function () {
	$s = make_session( array( 'in_hours' => 30 ) );
	$h = oys_local_hint( $s->starts_at, $s->ends_at );
	ok( str_contains( $h, 'data-oys-local="' . oys_ts( $s->starts_at ) . '"' ) && str_contains( $h, 'data-oys-local-end="' . oys_ts( $s->ends_at ) . '"' ) && str_contains( $h, ' hidden' ), 'a hidden mark with the class\'s start and end (oys.js fills it only in another time zone)' );
	$js = (string) file_get_contents( OYS_DIR . 'assets/oys.js' );
	ok( str_contains( $js, "if (!here || here === L.tz || !marks.length)" ) && str_contains( $js, "hm(L.tz, a) === hm(here, a) && ymd(L.tz, a) === ymd(here, a)" ), '… nothing when the device keeps the studio\'s clock (Budapest, Vienna)' );
	eq( '%1$s · nálad: %2$s', OYS_I18n::with( 'hu', fn() => __( '%1$s · your time: %2$s', 'olivia-studio' ) ), '„magyar idő · nálad: 12:30–14:00”' );
	eq( 'magyar idő', OYS_I18n::with( 'hu', fn() => __( 'Hungarian time', 'olivia-studio' ) ), '„magyar idő”' );
	OYS_Frontend::assets();
	ok( str_contains( implode( '', (array) wp_scripts()->get_data( 'olivia-studio', 'before' ) ), 'window.oysLocal=' ), 'the page tells oys.js the studio\'s time zone' );
	$src = (string) file_get_contents( OYS_DIR . 'includes/class-frontend.php' ) . file_get_contents( OYS_DIR . 'includes/class-live.php' );
	ok( substr_count( $src, 'oys_local_hint(' ) >= 5, 'in the timetable, on the class page, in the account (now and upcoming) and in the live room\'s head' );

	// the account: „Most zajlik” apart from „Közelgő”
	$u    = make_user( 'Zajlik' );
	foreach ( array( 'oys_phone' => '+36301234567', 'oys_area' => 'Budapest' ) as $k => $v ) {
		update_user_meta( $u, $k, $v );
	}
	update_user_meta( $u, 'last_name', 'Teszt' );
	$on   = make_session( array( 'format' => 'online', 'in_hours' => -0.3 ) );
	$next = make_session( array( 'format' => 'online', 'in_hours' => 48 ) );
	OYS_Bookings::book_manual( $u, $on, 'comp', false, true, 'online' );
	OYS_Bookings::book_manual( $u, $next, 'comp', false, true, 'online' );
	$prev = get_current_user_id();
	wp_set_current_user( $u );
	$html = OYS_I18n::with( 'hu', fn() => OYS_Frontend::sc_account( array() ) );
	wp_set_current_user( $prev );
	ok( str_contains( $html, '<dt>Most zajlik</dt><dd>1</dd>' ) && str_contains( $html, '<dt>Közelgő</dt><dd>1</dd>' ), 'the numbers: 1 happening now, 1 upcoming (not 2)' );
	ok( str_contains( $html, '<h3>Most zajlik</h3>' ) && strpos( $html, '<h3>Most zajlik</h3>' ) < strpos( $html, 'Közelgő foglalások' ), '„Most zajlik” first, then „Közelgő foglalások”' );
	$now_part = substr( $html, strpos( $html, 'oys-list--now' ), strpos( $html, 'Közelgő foglalások' ) - strpos( $html, 'oys-list--now' ) );
	ok( ! str_contains( $now_part, 'oys_cancel' ), '… the class going on can\'t be cancelled from there' );
	// the teacher pressed „Óra befejezése” before the planned end: it is over, neither „now” nor „upcoming”
	update_option( 'oys_live_ended_' . (int) $on->id, time(), false );
	wp_set_current_user( $u );
	$html = OYS_I18n::with( 'hu', fn() => OYS_Frontend::sc_account( array() ) );
	wp_set_current_user( $prev );
	delete_option( 'oys_live_ended_' . (int) $on->id );
	ok( ! str_contains( $html, '<dt>Most zajlik</dt>' ) && ! str_contains( $html, '<h3>Most zajlik</h3>' ) && str_contains( $html, '<dt>Közelgő</dt><dd>1</dd>' ), 'a class its teacher has ended is over: no „Most zajlik”, no „Belépés”, no „Lemondás”' );
} );

test( 'Áron, 16 December (the first class): the names in the small tiles stay inside; the music does not start again at the end', function () {
	$css = (string) file_get_contents( OYS_DIR . 'assets/oys.css' );
	$js  = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
	ok( str_contains( $css, '.oys-live.is-live .oys-live__tiles .oys-live__tile:not(.has-video) figcaption { left: .3rem; right: .3rem;' ) && str_contains( $css, '-webkit-line-clamp: 2;' ), 'without a camera the name stays inside the tile, centred, at most two lines (dev/tests/live-devices/names.js)' );
	ok( str_contains( $js, 'if (music.i < music.files.length - 1) {' ) && str_contains( $js, "musicLoad(0);\n\t\t\tmusicSync();" ), 'after the last (or the only) song the music stops; no starting again (dev/tests/live-devices/music.js)' );
} );

test( 'Áron, 16 December: „a visszajátszó nagyon-nagyon-nagyon nehezen töltődik be” – the recording is rewritten with its table in front', function () {
	$fix = dirname( realpath( OYS_DIR ) ) . '/dev/tests/fixtures/chrome-recording-fragmented.mp4';
	$out = get_temp_dir() . 'oys-fast-' . wp_generate_password( 6, false ) . '.mp4';
	$box = function ( $file ) {
		$d   = (string) file_get_contents( $file );
		$out = array();
		$p   = 0;
		while ( $p + 8 <= strlen( $d ) ) {
			$n = unpack( 'N', substr( $d, $p, 4 ) )[1];
			if ( $n < 8 ) {
				break;
			}
			$out[] = array( substr( $d, $p + 4, 4 ), $p, $n );
			$p    += $n;
		}
		return array( $d, $out );
	};
	list( $orig, $ob ) = $box( $fix );
	ok( in_array( 'moof', array_column( $ob, 0 ), true ), 'the test file is a real Chrome recording: fragments (moof + mdat), the table without the samples' );
	ok( true === OYS_Live_Fast::remux( $fix, $out ), 'rewritten' );
	list( $d, $nb ) = $box( $out );
	eq( array( 'ftyp', 'moov', 'mdat' ), array_column( $nb, 0 ), 'one table in front, then the data: the player knows everything from the first bytes' );
	// the movie header (Chrome writes version 1): its length set, its playback rate untouched (a 4-byte slip broke both once)
	$mv = strpos( $d, 'mvhd' );
	$v  = ord( $d[ $mv + 4 ] );
	eq( 1, $v, 'mvhd version 1, as Chrome writes it' );
	$ts   = unpack( 'N', substr( $d, $mv + 4 + 20, 4 ) )[1];
	$dur  = unpack( 'J', substr( $d, $mv + 4 + 24, 8 ) )[1];
	$rate = unpack( 'N', substr( $d, $mv + 4 + 32, 4 ) )[1];
	ok( $dur > 0 && abs( $dur / $ts - 10.9 ) < 0.3, 'its length: about 10.9 seconds (' . round( $dur / max( 1, $ts ), 2 ) . ')' );
	eq( 0x00010000, $rate, '… and its playback rate is still 1.0' );
	// every sample: the stsz tables count as many as the fragments had (55 pictures + 182 sounds)
	$n = 0;
	$p = 0;
	while ( false !== ( $p = strpos( $d, 'stsz', $p ) ) ) {
		$n += unpack( 'N', substr( $d, $p + 12, 4 ) )[1];
		$p += 4;
	}
	eq( 237, $n, 'all 237 samples are in the table' );
	eq( strlen( $orig ) - array_sum( array_map( fn( $b ) => 'mdat' === $b[0] ? 0 : $b[2], $ob ) ) - 8 * count( array_filter( $ob, fn( $b ) => 'mdat' === $b[0] ) ), end( $nb )[2] - 8, 'the data is the same amount, byte for byte (nothing encoded again)' );
	eq( 'skip', OYS_Live_Fast::remux( $out, $out . '.again' ), 'a plain MP4 is left as it is' );
	@unlink( $out );
	@unlink( $out . '.again' );
	ok( is_wp_error( OYS_Live_Fast::remux( __FILE__, $out ) ) && ! file_exists( $out ), 'a file it can\'t read: an error, nothing written' );
	ok( has_action( 'oys_frequent', array( 'OYS_Live_Fast', 'run' ) ), 'it runs with the five-minute jobs, one recording at a time' );
	ok( str_contains( (string) file_get_contents( OYS_DIR . 'includes/class-live.php' ), "@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a long range" ), 'a long replay range is not cut off by PHP\'s time limit' );
} );

test( 'Áron, 30 December („Azt írja, hogy 100 perc videó, de amúgy csak 15. Valamiért kifagyott”): the replay is never cut short', function () {
	global $wpdb;
	$fix  = dirname( realpath( OYS_DIR ) ) . '/dev/tests/fixtures/chrome-recording-fragmented.mp4';
	$orig = (string) file_get_contents( $fix );
	$tops = array();
	for ( $p = 0; $p + 8 <= strlen( $orig ); ) {
		$n      = unpack( 'N', substr( $orig, $p, 4 ) )[1];
		$tops[] = array( substr( $orig, $p + 4, 4 ), $p, $n );
		$p     += max( 8, $n );
	}
	$moofs = array_values( array_filter( $tops, fn( $b ) => 'moof' === $b[0] ) );
	$mid   = $moofs[ (int) floor( count( $moofs ) / 2 ) ][1];
	$count = function ( $file ) {
		$d = (string) file_get_contents( $file );
		$n = 0;
		$p = 0;
		while ( false !== ( $p = strpos( $d, 'stsz', $p ) ) ) {
			$n += unpack( 'N', substr( $d, $p + 12, 4 ) )[1];
			$p += 4;
		}
		return $n;
	};
	$dir = get_temp_dir();
	// a damaged piece in the middle (e.g. a piece written twice, or half): everything after it is kept
	$bad = $dir . 'oys-rec-damaged.mp4';
	file_put_contents( $bad, substr( $orig, 0, $mid ) . str_repeat( "\x00\x13junk", 30000 ) . substr( $orig, $mid ) );
	ok( true === OYS_Live_Fast::remux( $bad, $bad . '.fast' ), 'a recording with a damaged piece in the middle is still rewritten' );
	eq( 237, $count( $bad . '.fast' ), '… with every picture and sound before and after the damage (237 samples, as the whole file)' );
	eq( 30000 * 6, OYS_Live_Fast::$skipped, '… the damaged bytes stepped over, no more' );
	ok( abs( OYS_Live_Fast::$seconds - 10.9 ) < 0.4, '… and its real length measured (' . round( OYS_Live_Fast::$seconds, 2 ) . ' s)' );
	// a long tail it can't read: the file stays as it is – a shorter copy never replaces the whole recording
	$tail = $dir . 'oys-rec-tail.mp4';
	file_put_contents( $tail, $orig . str_repeat( 'x', 5 * 1048576 ) );
	$res = OYS_Live_Fast::remux( $tail, $tail . '.fast' );
	ok( is_wp_error( $res ) && str_contains( $res->get_error_message(), 'could be read' ) && ! file_exists( $tail . '.fast' ), 'a file it can\'t read to the end: nothing is replaced (before, the part it could read replaced all of it)' );
	foreach ( array( $bad, $bad . '.fast', $tail, $tail . '.fast' ) as $x ) {
		@unlink( $x );
	}
	// the button says how long the video really is; the teacher sees when it ran longer than what reached the file
	$s    = make_session( array( 'format' => 'online', 'in_hours' => -3 ) );
	OYS_Live::ensure_row( $s );
	$id   = 'gaptest' . strtolower( wp_generate_password( 5, false, false ) );
	$file = $id . '-x.mp4';
	copy( $fix, OYS_Live::rec_dir() . '/' . $file );
	$r = array( 'id' => $id, 'file' => $file, 'mime' => 'video/mp4', 'status' => 'finished', 'seq' => 3, 'bytes' => filesize( $fix ), 'started' => time() - 7000, 'last' => time() - 800, 'minutes' => 100 );
	( new ReflectionMethod( 'OYS_Live', 'save_recordings' ) )->invoke( null, $s->id, array( $r ) );
	ok( true === OYS_Live_Fast::one( (int) $s->id, $r ), 'rewritten' );
	$r = OYS_Live::recordings( OYS_Live::row( $s->id ) )[0];
	ok( 11 === (int) $r['media'] && 1 === (int) $r['minutes'] && 100 === (int) $r['wall'] && OYS_Live_Fast::VERSION === (int) $r['fast_v'], 'the button: the video\'s own length (1 minute), not the 100 minutes between start and stop (kept as „wall”)' );
	$note = OYS_Live::rec_gap_note( array( $r ) );
	ok( str_contains( $note, 'oys-rec-gap' ) && str_contains( $note, '100' ), 'the teacher\'s page: the recording ran for 100 minutes, only 1 minute reached the file' );
	eq( '', OYS_Live::rec_gap_note( array( array_merge( $r, array( 'minutes' => 98 ) ) ) ), '… nothing when the video is (nearly) as long as the recording ran' );
	eq( 'A felvétel 100 percig futott, de csak 1 percnyi videó került a fájlba: a kamera vagy a hang nem jutott el a felvevőhöz. Mostantól ilyenkor a felvétel magától új részben folytatódik.', OYS_I18n::with( 'hu', fn() => sprintf( __( 'The recording ran for %1$d minutes, but only %2$d minutes of video reached the file: the camera or the sound stopped reaching the recorder. From now on the recording goes on in a new part by itself when this happens.', 'olivia-studio' ), 100, 1 ) ), '… in Hungarian' );
	ok( abs( OYS_Live_Fast::duration( OYS_Live::rec_dir() . '/' . $file ) - 10.9 ) < 0.4 && 0 === (int) OYS_Live_Fast::duration( $fix ), 'the length is read from the table (a fragmented file says 0: it is measured after the rewrite)' );
	$src = (string) file_get_contents( OYS_DIR . 'includes/class-live-fast.php' );
	ok( str_contains( $src, "\$again = -1 === (int) ( \$r['fast'] ?? 0 ) && (int) ( \$r['fast_v'] ?? 0 ) < self::VERSION;" ) && str_contains( $src, "if ( 1 === (int) ( \$r['fast'] ?? 0 ) && ! isset( \$r['media'] ) && 'finished' === ( \$r['status'] ?? '' ) ) {" ), 'after the update: a recording that failed is tried again by this version, a ready one gets its real length (the class of 30 December included)' );
	wp_delete_file( OYS_Live::rec_dir() . '/' . $file );
	// the pieces of one recording are written one at a time; a piece sent again is not appended twice
	$s2  = make_session( array( 'format' => 'online', 'in_hours' => 0 ) );
	OYS_Live::ensure_row( $s2 );
	$rid = 'locktest' . strtolower( wp_generate_password( 4, false, false ) );
	$f2  = $rid . '-y.mp4';
	( new ReflectionMethod( 'OYS_Live', 'save_recordings' ) )->invoke( null, $s2->id, array( array( 'id' => $rid, 'file' => $f2, 'mime' => 'video/mp4', 'status' => 'recording', 'seq' => 0, 'bytes' => 0, 'started' => time() - 30, 'last' => time() ) ) );
	eq( array( 'seq' => 1 ), OYS_Live::rec_chunk( $s2, $rid, 0, 'AAAA' ), 'piece 1 written' );
	eq( array( 'seq' => 2 ), OYS_Live::rec_chunk( $s2, $rid, 1, 'BBBB' ), 'piece 2 written' );
	eq( array( 'seq' => 2 ), OYS_Live::rec_chunk( $s2, $rid, 1, 'BBBB' ), 'piece 2 sent again: already there' );
	eq( 'AAAABBBB', (string) file_get_contents( OYS_Live::rec_dir() . '/' . $f2 ), '… written once' );
	ok( str_contains( (string) file_get_contents( OYS_DIR . 'includes/class-live.php' ), "return self::with_lock( \$session->id, fn() => self::rec_chunk_locked( \$session, \$rec_id, \$seq, \$data, \$gap ) );" ), '… one at a time (a lock per class)' );
	OYS_Live::rec_stop( $s2, $rid, 20 );
	wp_delete_file( OYS_Live::rec_dir() . '/' . $f2 );
	// the recorder in the teacher's browser: a new part when a source stops or nothing comes for 35 seconds
	$js = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
	ok( str_contains( $js, "rec.clones[k].addEventListener('mute', function () { recLost(k); });" ) && str_contains( $js, "rec.clones[k].addEventListener('ended', function () { recLost(k); });" ), 'the recorder: a copy of the camera or microphone that stops (the camera taken again after the connection came back) → a new part with the camera of now' );
	ok( str_contains( $js, 'Date.now() - (rec.lastData || rec.started) > 35000' ) && str_contains( $js, 'Date.now() - rec.partAt > 180000' ), '… no piece for 35 seconds (it stands still) → a new part, once per standstill' );
	ok( str_contains( $js, 'music.ctx.onstatechange = function () {' ) && str_contains( $js, 'function recNewPart() {' ), '… the music mixer the sound goes through stops → it is woken, else a new part records the microphone' );
	ok( str_contains( (string) file_get_contents( OYS_DIR . 'includes/class-live.php' ), "sprintf( __( 'Part %1\$d (%2\$d min)', 'olivia-studio' ), \$i + 1, \$r['minutes'] )" ), '… the parts follow each other on the replay page („1. rész”, „2. rész”)' );
} );

test( 'Áron, 30 December („erre legyen mindig valami backup … akár duplán is mentsünk … az óra végén miután össze van fésülve egy fájlba”): two recordings, joined into one file', function () {
	$fix  = dirname( realpath( OYS_DIR ) ) . '/dev/tests/fixtures/chrome-recording-fragmented.mp4';
	$dir  = OYS_Live::rec_dir();
	$tmp  = get_temp_dir();
	$orig = (string) file_get_contents( $fix );
	$moof = strpos( $orig, 'moof' ) - 4; // the recording's start (its table) ends where the first fragment begins
	$send = function ( $s, $id, $data, $size = 50000 ) { // a recording's bytes in pieces, as the browser sends them
		$seq = 0;
		foreach ( str_split( $data, $size ) as $piece ) {
			$out = OYS_Live::rec_chunk( $s, $id, $seq++, $piece );
			if ( is_wp_error( $out ) ) {
				return $out;
			}
		}
		return $seq;
	};
	$recs = fn( $s ) => OYS_Live::recordings( OYS_Live::row( $s->id ) );
	$get  = function ( $s, $id ) use ( $recs ) {
		foreach ( $recs( $s ) as $r ) {
			if ( $r['id'] === $id ) {
				return $r;
			}
		}
		return null;
	};
	$age = function ( $s, $secs ) { // as if the class (and its last piece) were $secs ago
		global $wpdb;
		$recs = OYS_Live::recordings( OYS_Live::row( $s->id ) );
		foreach ( $recs as $i => $r ) {
			$recs[ $i ]['last'] = time() - $secs;
		}
		$wpdb->update( OYS_Live::table(), array( 'recordings' => wp_json_encode( $recs ) ), array( 'session_id' => (int) $s->id ) );
	};
	live_on();

	// 1. the recording and its backup at the same time: each its own file, its own count (one lock per class)
	$s  = make_session( array( 'format' => 'online', 'in_hours' => -2 ) );
	OYS_Live::ensure_row( $s );
	$m1 = OYS_Live::rec_start( $s, 'video/mp4' )['id'];
	$b1 = OYS_Live::rec_start( $s, 'video/mp4', 'backup' )['id'];
	ok( 'main' === $get( $s, $m1 )['role'] && 'backup' === $get( $s, $b1 )['role'], 'the recording and the backup (its own role)' );
	$pm = str_split( $orig, 40000 );
	foreach ( $pm as $i => $piece ) { // the two take turns, as two uploads at once do
		OYS_Live::rec_chunk( $s, $m1, $i, $piece );
		OYS_Live::rec_chunk( $s, $b1, $i, $piece );
	}
	eq( array( count( $pm ), count( $pm ) ), array( (int) $get( $s, $m1 )['seq'], (int) $get( $s, $b1 )['seq'] ), 'every piece of both counted (none overwritten by the other)' );
	ok( $orig === file_get_contents( $dir . '/' . $get( $s, $m1 )['file'] ) && $orig === file_get_contents( $dir . '/' . $get( $s, $b1 )['file'] ), '… both files whole' );
	eq( substr( $orig, 0, $moof ), (string) file_get_contents( $dir . '/' . $get( $s, $m1 )['file'] . '.init' ), 'the recording\'s start is kept from its first piece (to continue it, if pieces come late)' );
	OYS_Live::rec_stop( $s, $m1, 11 );
	OYS_Live::rec_stop( $s, $b1, 11 );
	eq( array(), array_values( array_filter( OYS_Live::watchable( OYS_Live::row( $s->id ) ), fn( $r ) => 'backup' === $r['role'] ) ), 'the backup is not on the replay page (only the recording)' );

	// 2. a piece that waited in the teacher's browser comes after the recording was closed: still appended
	$s2 = make_session( array( 'format' => 'online', 'in_hours' => -2 ) );
	OYS_Live::ensure_row( $s2 );
	$m2 = OYS_Live::rec_start( $s2, 'video/mp4' )['id'];
	$half = str_split( $orig, (int) ceil( strlen( $orig ) / 2 ) );
	OYS_Live::rec_chunk( $s2, $m2, 0, $half[0] );
	OYS_Live::process_one( OYS_Live::row( $s2->id ) ); // the class was over (the teacher closed the page)
	$age( $s2, 600 );
	OYS_Live::process_one( OYS_Live::row( $s2->id ) );
	eq( 'finished', $get( $s2, $m2 )['status'], 'closed after the class' );
	eq( array( 'seq' => 2 ), OYS_Live::rec_chunk( $s2, $m2, 1, $half[1] ), 'the late piece (sent from the browser\'s safekeeping) is taken' );
	ok( $orig === file_get_contents( $dir . '/' . $get( $s2, $m2 )['file'] ) && 1 === (int) $get( $s2, $m2 )['late'], '… onto its recording, which is rewritten afresh once nothing more comes' );
	eq( 410, OYS_Live::rec_chunk( $s, $m1, 99, 'z' )->get_error_data()['status'], 'one the teacher\'s browser closed itself (after its last piece) takes nothing more' );

	// 3. … and after it was rewritten: a continuation – the recording's start, then the late pieces – a part of its own
	$s3 = make_session( array( 'format' => 'online', 'in_hours' => -2 ) );
	OYS_Live::ensure_row( $s3 );
	$m3 = OYS_Live::rec_start( $s3, 'video/mp4' )['id'];
	OYS_Live::rec_chunk( $s3, $m3, 0, $orig );
	OYS_Live::rec_stop( $s3, $m3, 11, true ); // closed by the server (the teacher's page went away)
	ok( true === OYS_Live_Fast::one( (int) $s3->id, $get( $s3, $m3 ) ), 'rewritten' );
	$frag = substr( $orig, $moof ); // the fragments again, as late pieces
	eq( array( 'seq' => 2 ), OYS_Live::rec_chunk( $s3, $m3, 1, $frag ), 'a late piece after the rewrite is taken' );
	$cont = $get( $s3, $get( $s3, $m3 )['cont'] ?? '' );
	ok( $cont && $m3 === $cont['cont_of'] && 'finished' === $cont['status'] && file_get_contents( $dir . '/' . $cont['file'] ) === $orig, '… as a continuation: the start of the recording, then the late bytes – a whole recording again' );
	eq( array( 'seq' => 3 ), OYS_Live::rec_chunk( $s3, $m3, 2, 'x' ), 'the next late piece goes to the same continuation' );
	eq( strlen( $orig ) + 1, (int) $get( $s3, $cont['id'] )['bytes'], '… appended there' );
	// a piece lost in the browser: with gap the rest goes on after it (the rewrite steps over the spot)
	eq( 409, OYS_Live::rec_chunk( $s3, $m3, 5, 'y' )->get_error_data()['status'], 'a missing piece: refused…' );
	eq( array( 'seq' => 6 ), OYS_Live::rec_chunk( $s3, $m3, 5, 'y', true ), '… unless the browser says it is lost (gap)' );

	// 4. joining: two parts → one plain MP4, every sample, twice as long
	OYS_Live_Fast::remux( $fix, $tmp . 'oys-j1.mp4' );
	copy( $tmp . 'oys-j1.mp4', $tmp . 'oys-j2.mp4' );
	ok( true === OYS_Live_Fast::join( array( $tmp . 'oys-j1.mp4', $tmp . 'oys-j2.mp4' ), $tmp . 'oys-jj.mp4' ), 'two parts joined into one file' );
	$d = (string) file_get_contents( $tmp . 'oys-jj.mp4' );
	$n = 0;
	for ( $p = 0; false !== ( $p = strpos( $d, 'stsz', $p ) ); $p += 4 ) {
		$n += unpack( 'N', substr( $d, $p + 12, 4 ) )[1];
	}
	eq( 474, $n, '… with every sample of both (2 × 237)' );
	ok( abs( OYS_Live_Fast::$seconds - 2 * OYS_Live_Fast::duration( $tmp . 'oys-j1.mp4' ) ) < 0.2 && abs( OYS_Live_Fast::duration( $tmp . 'oys-jj.mp4' ) - OYS_Live_Fast::$seconds ) < 0.01, '… as long as the two together (' . round( OYS_Live_Fast::$seconds, 2 ) . ' s)' );
	eq( array( 'ftyp', 'moov', 'mdat' ), array_map( fn( $x ) => substr( $d, $x + 4, 4 ), array( 0, unpack( 'N', substr( $d, 0, 4 ) )[1], unpack( 'N', substr( $d, 0, 4 ) )[1] + unpack( 'N', substr( $d, unpack( 'N', substr( $d, 0, 4 ) )[1], 4 ) )[1] ) ), '… the table in front (it starts at once and jumps anywhere)' );
	ok( true === OYS_Live_Fast::join( array( $tmp . 'oys-jj.mp4', $tmp . 'oys-j1.mp4' ), $tmp . 'oys-jjj.mp4' ) && abs( OYS_Live_Fast::$seconds - 3 * OYS_Live_Fast::duration( $tmp . 'oys-j1.mp4' ) ) < 0.3, 'a joined file joins again (a late continuation after it)' );
	ok( OYS_Live_Fast::sig( $tmp . 'oys-j1.mp4' ) === OYS_Live_Fast::sig( $tmp . 'oys-jj.mp4' ) && '' !== OYS_Live_Fast::sig( $tmp . 'oys-j1.mp4' ), 'parts recorded the same way are told apart from others by their sample entries' );
	$other = substr_replace( (string) file_get_contents( $tmp . 'oys-j1.mp4' ), 'vp08', strpos( (string) file_get_contents( $tmp . 'oys-j1.mp4' ), 'vp09' ), 4 );
	file_put_contents( $tmp . 'oys-jx.mp4', $other );
	$res = OYS_Live_Fast::join( array( $tmp . 'oys-j1.mp4', $tmp . 'oys-jx.mp4' ), $tmp . 'oys-jbad.mp4' );
	ok( is_wp_error( $res ) && ! file_exists( $tmp . 'oys-jbad.mp4' ), 'parts recorded differently are not joined (they stay parts)' );
	ok( is_wp_error( OYS_Live_Fast::join( array( $fix ), $tmp . 'oys-jbad.mp4' ) ), 'only rewritten (plain) files are joined' );
	// Chrome writes the picture and the sound in either order (whichever came first): a part with them the other way round
	$d1   = (string) file_get_contents( $tmp . 'oys-j1.mp4' );
	$mo   = unpack( 'N', substr( $d1, 0, 4 ) )[1]; // the moov after the ftyp
	$kids = array();
	for ( $p = $mo + 8; $p < $mo + unpack( 'N', substr( $d1, $mo, 4 ) )[1]; $p += unpack( 'N', substr( $d1, $p, 4 ) )[1] ) {
		$kids[] = substr( $d1, $p, unpack( 'N', substr( $d1, $p, 4 ) )[1] );
	}
	$traks = array_values( array_filter( $kids, fn( $k ) => 'trak' === substr( $k, 4, 4 ) ) );
	$swap  = substr( $d1, 0, $mo + 8 ) . implode( '', array_filter( $kids, fn( $k ) => 'trak' !== substr( $k, 4, 4 ) ) ) . $traks[1] . $traks[0] . substr( $d1, $mo + unpack( 'N', substr( $d1, $mo, 4 ) )[1] );
	file_put_contents( $tmp . 'oys-jswap.mp4', $swap );
	ok( 2 === count( $traks ) && strlen( $swap ) === strlen( $d1 ) && OYS_Live_Fast::sig( $tmp . 'oys-jswap.mp4' ) === OYS_Live_Fast::sig( $tmp . 'oys-j1.mp4' ), 'a part with its sound before its picture is recorded the same way' );
	ok( true === OYS_Live_Fast::join( array( $tmp . 'oys-j1.mp4', $tmp . 'oys-jswap.mp4' ), $tmp . 'oys-jjs.mp4' ) && abs( OYS_Live_Fast::$seconds - 2 * OYS_Live_Fast::duration( $tmp . 'oys-j1.mp4' ) ) < 0.2, '… and joins: picture to picture, sound to sound' );

	// 5. after class: the parts of the recording joined, the backup's segments too; the recording complete → the backup goes
	$s5  = make_session( array( 'format' => 'online', 'in_hours' => -2 ) );
	OYS_Live::ensure_row( $s5 );
	$ids = array();
	foreach ( array( 'main', 'main', 'backup', 'backup' ) as $role ) {
		$id = OYS_Live::rec_start( $s5, 'video/mp4', $role )['id'];
		$send( $s5, $id, $orig );
		OYS_Live::rec_stop( $s5, $id, 11 );
		ok( true === OYS_Live_Fast::one( (int) $s5->id, $get( $s5, $id ) ), $role . ' part rewritten' );
		$ids[] = $id;
	}
	eq( 'wait', OYS_Live_Fast::finish( (int) $s5->id ), 'not while pieces may still come (two minutes of quiet first)' );
	$age( $s5, 300 );
	eq( 'done', OYS_Live_Fast::finish( (int) $s5->id ), 'then finished' );
	$w = OYS_Live::watchable( OYS_Live::row( $s5->id ) );
	ok( 1 === count( $w ) && 'main' === $w[0]['role'] && $ids[0] === $w[0]['parts'][0] && $ids[1] === $w[0]['parts'][1], 'one file on the replay page: the recording\'s two parts joined' );
	ok( abs( (int) $w[0]['media'] - 2 * OYS_Live_Fast::duration( $tmp . 'oys-j1.mp4' ) ) <= 1 && is_file( $dir . '/' . $w[0]['file'] ), '… as long as both parts (' . $w[0]['media'] . ' s)' );
	ok( ! is_file( $dir . '/' . $get( $s5, $ids[0] )['file'] ) && is_file( $dir . '/' . $get( $s5, $ids[0] )['file'] . '.init' ) && $w[0]['id'] === $get( $s5, $ids[0] )['merged'], '… the parts\' videos gone (the joined file has them), their starts kept' );
	$bk = array_values( array_filter( $recs( $s5 ), fn( $r ) => 'backup' === $r['role'] && empty( $r['merged'] ) ) );
	ok( 1 === count( $bk ) && 'dropped' === $bk[0]['status'] && ! is_file( $dir . '/' . $bk[0]['file'] ), 'the backup (its segments joined too) is deleted: the recording is complete' );
	eq( 'nothing', OYS_Live_Fast::finish( (int) $s5->id ), 'done once' );

	// 6. the recording stopped early (16 minutes of 100), the backup went on: the backup is the one people watch
	foreach ( range( 1, 8 ) as $i ) {
		copy( $tmp . 'oys-j1.mp4', $tmp . 'oys-p' . $i . '.mp4' );
	}
	OYS_Live_Fast::join( array_map( fn( $i ) => $tmp . 'oys-p' . $i . '.mp4', range( 1, 8 ) ), $tmp . 'oys-long.mp4' ); // ~87 s
	$s6 = make_session( array( 'format' => 'online', 'in_hours' => -2 ) );
	OYS_Live::ensure_row( $s6 );
	$mm = OYS_Live::rec_start( $s6, 'video/mp4' )['id'];
	$send( $s6, $mm, $orig );
	OYS_Live::rec_stop( $s6, $mm, 100 * 60 );
	OYS_Live_Fast::one( (int) $s6->id, $get( $s6, $mm ) );
	$bb = OYS_Live::rec_start( $s6, 'video/mp4', 'backup' )['id'];
	$send( $s6, $bb, (string) file_get_contents( $tmp . 'oys-long.mp4' ), 500000 );
	OYS_Live::rec_stop( $s6, $bb, 100 * 60 );
	OYS_Live::set_rec_fields( (int) $s6->id, $bb, array( 'fast' => 1, 'fast_v' => OYS_Live_Fast::VERSION, 'media' => 87 ) ); // a plain MP4 already
	$age( $s6, 300 );
	eq( 'done', OYS_Live_Fast::finish( (int) $s6->id ), 'finished' );
	$w = OYS_Live::watchable( OYS_Live::row( $s6->id ) );
	ok( 1 === count( $w ) && $bb === $w[0]['id'] && 1 === (int) $w[0]['primary'], 'the backup, more complete by more than a minute, is on the replay page' );
	$wo = OYS_Live::watchable( OYS_Live::row( $s6->id ), true );
	ok( 2 === count( $wo ) && in_array( $mm, array_column( $wo, 'id' ), true ) && 1 === (int) $get( $s6, $mm )['alt'], '… the teacher still sees the shorter recording' );
	$h = OYS_I18n::with( 'hu', fn() => ( new ReflectionMethod( 'OYS_Live', 'after_html' ) )->invoke( null, $s6, OYS_Live::row( $s6->id ), array( 'owner' => true, 'booking' => null, 'user_id' => 1, 'name' => 'T' ) ) );
	ok( str_contains( $h, 'A rövidebb felvétel' ), '… labelled „A rövidebb felvétel” for her' );
	// no recording at all (it never started), only the backup: the backup
	$s7 = make_session( array( 'format' => 'online', 'in_hours' => -2 ) );
	OYS_Live::ensure_row( $s7 );
	$b7 = OYS_Live::rec_start( $s7, 'video/mp4', 'backup' )['id'];
	$send( $s7, $b7, $orig );
	OYS_Live::rec_stop( $s7, $b7, 11 );
	OYS_Live_Fast::one( (int) $s7->id, $get( $s7, $b7 ) );
	$age( $s7, 300 );
	OYS_Live_Fast::finish( (int) $s7->id );
	eq( array( $b7 ), array_column( OYS_Live::watchable( OYS_Live::row( $s7->id ) ), 'id' ), 'only the backup recorded: it is the replay' );

	// 7. the quick job: a recording still marked as running long after the class is closed, then the class is finished
	$s8 = make_session( array( 'format' => 'online', 'in_hours' => -3 ) );
	OYS_Live::ensure_row( $s8 );
	$m8 = OYS_Live::rec_start( $s8, 'video/mp4' )['id'];
	$send( $s8, $m8, $orig );
	$age( $s8, 1200 );
	delete_transient( OYS_Live_Fast::LOCK );
	OYS_Live_Fast::run(); // closes it (the remux comes next run)
	eq( 'finished', $get( $s8, $m8 )['status'], 'a recording still „running” 20 minutes after its last piece, its class over: closed' );
	// a recording getting pieces when the class ends (it ran longer) is not closed under the teacher
	$s9 = make_session( array( 'format' => 'online', 'in_hours' => -1.25 ) ); // ended a quarter of an hour ago
	OYS_Live::ensure_row( $s9 );
	$m9 = OYS_Live::rec_start( $s9, 'video/mp4' )['id'];
	OYS_Live::rec_chunk( $s9, $m9, 0, 'abc' );
	OYS_Live::process_one( OYS_Live::row( $s9->id ) );
	eq( 'recording', $get( $s9, $m9 )['status'], 'the class ran longer: the recording getting pieces is not closed when the class is processed' );

	// 8. the teacher's browser: the backup recorder, the pieces kept until the server has them, slices of 2 MB
	$js   = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
	$safe = (string) file_get_contents( OYS_DIR . 'assets/rec-safe.js' );
	ok( str_contains( $js, "api('/rec', { method: 'POST', body: { mime: r.mimeType || mime || 'video/webm', role: 'backup' } })" ) && str_contains( $js, 'every: window.__oysBakEvery || 300000' ) && str_contains( $js, "applyConstraints({ width: { ideal: 640 }, height: { ideal: 360 }, frameRate: { ideal: 15, max: 15 } })" ), 'the backup: its own recorder, small, in five-minute segments from the camera of that moment' );
	ok( str_contains( $js, 'bak.halt = false;' ) && str_contains( $js, "function stopRec() {\n\t\trec.wanted = false;\n\t\tbakStop();" ), '… starts with the recording, stops with it' );
	ok( str_contains( $js, 'var max = 2097152;' ) && str_contains( $js, 'safe.put(item);' ) && str_contains( $js, 'safe.del(item.k);' ), 'every piece: slices of 2 MB, kept in the browser until the server has it' );
	ok( str_contains( $safe, "indexedDB.open('oys-rec', 1)" ) && str_contains( $safe, "r.status === 409 && seq >= 0 && seq < it.seq && !gap && !it.blob" ) && str_contains( $safe, 'Date.now() - (it.at || 0) > 21 * 86400000' ), '… what is kept goes up later (a lost piece skipped with gap; three weeks at most)' );
	ok( str_contains( $js, 'setInterval(flushKept, 120000);' ) && str_contains( (string) file_get_contents( OYS_DIR . 'assets/hub.js' ), 'window.OYSRecSafe.flush( B.nonce )' ), '… from the class page and from the studio' );
	ok( str_contains( (string) file_get_contents( OYS_DIR . 'includes/class-live.php' ), "wp_enqueue_script( 'oys-live', OYS_URL . 'assets/live.js', array( 'oys-rec-safe' ), OYS_VERSION, true );" ), 'rec-safe.js is loaded before the class page\'s script' );
	eq( 'A rövidebb felvétel (16 perc)', OYS_I18n::with( 'hu', fn() => sprintf( __( 'The shorter recording (%d min)', 'olivia-studio' ), 16 ) ), 'Hungarian' );

	foreach ( glob( $tmp . 'oys-j*.mp4' ) as $x ) {
		@unlink( $x );
	}
	foreach ( array_merge( glob( $tmp . 'oys-p*.mp4' ), array( $tmp . 'oys-long.mp4' ) ) as $x ) {
		@unlink( $x );
	}
	foreach ( array( $s, $s2, $s3, $s5, $s6, $s7, $s8, $s9 ) as $x ) {
		OYS_Live::wipe( $x->id );
	}
} );

test( 'Olívia, 31 December („az órai chatet … 1:30 körül kaptam hajnalban, mindig akkor kapok értesítést”): the notification travels inside the push', function () {
	$b64u = fn( $b ) => rtrim( strtr( base64_encode( $b ), '+/', '-_' ), '=' );
	$b64d = fn( $s ) => base64_decode( strtr( $s, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $s ) % 4 ) % 4 ) );
	// RFC 8291's own example (section 5 / appendix A), byte for byte
	$body = OYS_Studio_App::encrypt( 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4', 'BTBZMqHH6r4Tts7J_aSIgg', 'When I grow up, I want to be a watermelon', array( 'private' => 'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw', 'public' => 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8', 'salt' => 'DGv6ra1nlYgDCS1FRnbzlw' ) );
	eq( 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN', $b64u( (string) $body ), 'Web Push message encryption: RFC 8291\'s own example, byte for byte' );
	// a phone's keys (made here), and what the phone does with a push: it opens it with its private key
	$ua    = openssl_pkey_new( array( 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ) );
	$e     = openssl_pkey_get_details( $ua )['ec'];
	$p256  = $b64u( "\x04" . str_pad( $e['x'], 32, "\0", STR_PAD_LEFT ) . str_pad( $e['y'], 32, "\0", STR_PAD_LEFT ) );
	$auth  = $b64u( random_bytes( 16 ) );
	$open  = function ( $msg ) use ( $ua, $p256, $auth, $b64d ) {
		$salt  = substr( $msg, 0, 16 );
		$as    = substr( $msg, 21, ord( $msg[20] ) );
		$ct    = substr( $msg, 21 + ord( $msg[20] ) );
		$pem   = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' ) . $as ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
		$ecdh  = openssl_pkey_derive( openssl_pkey_get_public( $pem ), $ua, 32 );
		$ikm   = hash_hkdf( 'sha256', $ecdh, 32, "WebPush: info\0" . $b64d( $p256 ) . $as, $b64d( $auth ) );
		$cek   = hash_hkdf( 'sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt );
		$nonce = hash_hkdf( 'sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt );
		$plain = openssl_decrypt( substr( $ct, 0, -16 ), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr( $ct, -16 ) );
		return false === $plain ? null : $plain;
	};
	$item  = array( 'title' => 'Óra chatje: Csoportos online jóga, dec. 30.', 'body' => 'Miklovics Eszter: Boldog új évet!', 'url' => home_url( '/studio/?open=c5' ), 'tag' => 'c5' );
	$plain = OYS_Studio_App::payload( $item );
	$j     = json_decode( $plain, true );
	ok( 8030 === $j['web_push'] && $item['title'] === $j['notification']['title'] && $item['body'] === $j['notification']['body'] && $item['url'] === $j['notification']['navigate'] && 'c5' === $j['notification']['tag'], 'the notification itself, in the „declarative” form (Safari shows it even if the worker does not run)' );
	$m1 = OYS_Studio_App::encrypt( $p256, $auth, $plain );
	eq( $plain . "\x02", $open( (string) $m1 ), 'the phone opens it: the text, then the end mark' );
	ok( $m1 !== OYS_Studio_App::encrypt( $p256, $auth, $plain ), 'a new key and salt for every push' );
	ok( null === OYS_Studio_App::encrypt( 'short', $auth, $plain ) && null === OYS_Studio_App::encrypt( $p256, 'x', $plain ), 'keys that are not a phone\'s: nothing is sent encrypted' );

	// the device gives its keys when it is switched on (and on every opening of the Studio)
	delete_option( OYS_Studio_App::SUBS );
	delete_option( OYS_Studio_App::LOG );
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	$ep    = 'https://push.example.test/send/olivia-iphone';
	ok( OYS_Studio_App::subscribe( $admin, $ep, 'iPhone', array( 'p256dh' => $p256, 'auth' => $auth ) ), 'her phone, with its keys' );
	OYS_Studio_App::subscribe( $admin, $ep, 'iPhone' );
	eq( array( $p256, $auth ), array( OYS_Studio_App::subs()[ md5( $ep ) ]['p256dh'] ?? '', OYS_Studio_App::subs()[ md5( $ep ) ]['auth'] ?? '' ), '… kept when it comes again without them' );
	$pings = array();
	$fake  = function ( $pre, $args, $url ) use ( &$pings ) {
		if ( str_starts_with( $url, 'https://push.example.test/' ) ) {
			$pings[] = array( $url, $args['headers'], (string) $args['body'] );
			return array( 'response' => array( 'code' => str_contains( $url, 'gone' ) ? 410 : 201, 'message' => '' ), 'body' => '', 'headers' => array(), 'cookies' => array() );
		}
		return $pre;
	};
	add_filter( 'pre_http_request', $fake, 4, 3 );
	try {
		OYS_Studio_App::flush(); // what earlier tests left waiting
		$pings = array();
		OYS_Studio_App::notify( $admin, $item['title'], $item['body'], $item['url'], 'c5' );
		OYS_Studio_App::flush();
		$p = array_values( array_filter( $pings, fn( $x ) => $x[0] === $ep ) )[0] ?? array( '', array(), '' );
		ok( 'aes128gcm' === ( $p[1]['Content-Encoding'] ?? '' ) && 'high' === ( $p[1]['Urgency'] ?? '' ) && str_starts_with( $p[1]['Authorization'] ?? '', 'vapid t=' ) && (string) strlen( $p[2] ) === ( $p[1]['Content-Length'] ?? '' ), 'a notification: the push carries it, encrypted, signed, high urgency (no empty push the phone may hold back)' );
		$got = strlen( $p[2] ) > 100 ? json_decode( rtrim( (string) $open( $p[2] ), "\x02" ), true ) : array();
		eq( $item['title'], $got['notification']['title'] ?? '', '… and the phone reads the notification from the push itself' );
		eq( 1, count( OYS_Studio_App::pull( $ep ) ), 'it also waits on the server (for a worker not yet updated)' );
		// a device without keys (switched on before): an empty push, as before
		$old = 'https://push.example.test/send/old-device';
		OYS_Studio_App::subscribe( $admin, $old, 'Android' );
		$pings = array();
		OYS_Studio_App::notify( $admin, 'Új foglalás', 'Kiss Anna', home_url( '/studio/' ), 'b1' );
		OYS_Studio_App::flush();
		$by = array_column( $pings, 2, 0 );
		ok( '' === ( $by[ $old ] ?? 'x' ) && strlen( $by[ $ep ] ?? '' ) > 100, 'a device without keys: an empty push (it fetches the text), the one with keys: the notification in it' );
		// a push the push service does not take: written down
		OYS_Studio_App::subscribe( $admin, 'https://push.example.test/send/gone', 'old' );
		OYS_Studio_App::notify( $admin, 'Teszt', '', '', 't' );
		OYS_Studio_App::flush();
		$log = OYS_Studio_App::push_log( $admin );
		ok( array_filter( $log, fn( $l ) => 'Teszt' === $l['title'] && $l['ok'] ) && array_filter( $log, fn( $l ) => 'Teszt' === $l['title'] && 410 === $l['code'] && ! $l['ok'] ), 'the last pushes are listed in Hub → My settings (when they left, whether they were taken)' );
		ok( (bool) array_filter( (array) get_option( OYS_Studio_App::LOG ), fn( $l ) => 410 === (int) $l[2] ), '… a refused one too (and the gone device is switched off)' );
	} finally {
		remove_filter( 'pre_http_request', $fake, 4 );
		delete_option( OYS_Studio_App::SUBS );
	}
	$sw = OYS_Studio_App::worker();
	ok( str_contains( $sw, 'if (d && d.notification && d.notification.title) own = d.notification;' ) && str_contains( $sw, 'shown: 1' ), 'the worker shows the push\'s own notification at once (then only empties the queue)' );
	$hub = (string) file_get_contents( OYS_DIR . 'assets/hub.js' );
	ok( str_contains( $hub, "return { endpoint: sub.endpoint, ua: navigator.userAgent, keys: j.keys || {} };" ) && str_contains( $hub, "api( 'push', { method: 'POST', json: subJson( sub ) } ).catch( () => null );" ), 'the Studio sends the phone\'s keys (on every opening: the phones switched on before get them too)' );
	eq( 'nem ment át (410)', OYS_I18n::with( 'hu', fn() => sprintf( __( 'not taken (%d)', 'olivia-studio' ), 410 ) ), 'Hungarian' );

	// the class chat she reads or answers in the class's room counts as read in the Studio (the morning summary said it waited)
	live_on();
	$s   = make_session( array( 'format' => 'online', 'in_hours' => -20 ) );
	$who = array( 'owner' => false, 'booking' => (object) array( 'id' => 999997 ), 'user_id' => 0, 'name' => 'Román B.' );
	OYS_Live::post_message( $s, $who, 'Köszönjük! Boldog Új Évet!' );
	$unread = function () use ( $s, $admin ) {
		wp_set_current_user( $admin );
		foreach ( OYS_Hub::class_chats() as $c ) {
			if ( (int) $c['session']->id === (int) $s->id ) {
				return $c['unread'];
			}
		}
		return -1;
	};
	wp_set_current_user( $admin );
	ok( $unread() > 0, 'a participant wrote after the class: waiting in the Studio' );
	live_owner_req( 'GET', '/live/' . $s->id . '/chat', array( 'after' => 0 ) );
	ok( $unread() > 0, 'the room\'s page open in the background (not looked at): still waiting' );
	live_owner_req( 'GET', '/live/' . $s->id . '/chat', array( 'after' => 0, 'seen' => 1 ) );
	eq( 0, $unread(), 'she reads it on the class\'s page: read in the Studio too' );
	OYS_Live::post_message( $s, $who, 'Köszönöm az órát!' );
	OYS_Live::post_message( $s, array( 'owner' => true, 'booking' => null, 'user_id' => $admin, 'name' => 'Olívia' ), 'Boldog új évet nektek is!' );
	eq( 0, $unread(), 'she answers in the room: what came before is read' );
	ok( str_contains( (string) file_get_contents( OYS_DIR . 'assets/live.js' ), "api('/chat', { query: cfg.owner && !document.hidden ? { after: last, seen: 1 } : { after: last } })" ), '… only while the page is in front of her' );
} );

test( 'Olívia, 31 December („küldj egy értesítést nekem az órák előtt 1 nappal és jelölhessem be milyen eszköz kell majd, a vendégeknek óra előtt 1 órával … az emlékeztető emailt … ezek az eszközök legyenek benne”)', function () {
	live_on();
	$page = fn() => array( 'items' => array( array( 'Jógaszőnyeg', 'csúszásmentes' ), array( 'Kényelmes ruha', '' ) ), 'note' => 'Hozz vizet is.' );
	add_filter( 'oys_session_kit', $page, 99 );
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	try {
		$s   = make_session( array( 'format' => 'online', 'in_hours' => 20, 'online_capacity' => 10, 'online_url' => 'https://meet.example/kit' ) );
		$cat = OYS_I18n::with( 'hu', fn() => OYS_Kit::catalog( $s ) );
		$names = array_column( $cat, 0 );
		ok( 'Jógaszőnyeg' === $names[0] && true === $cat[0][2] && 'Kényelmes ruha' === $names[1], 'what she can tick: the class page\'s things first' );
		ok( in_array( 'Jógatégla', $names, true ) && in_array( 'Jógaheveder', $names, true ) && in_array( 'Szék', $names, true ) && 1 === count( array_keys( $names, 'Jógaszőnyeg', true ) ) && 1 === count( array_keys( $names, 'Kényelmes ruha', true ) ), '… then the usual ones (block, strap, chair …), none twice' );
		eq( $page(), OYS_Kit::for_email( $s ), 'until she ticks anything: the class page\'s list goes in the emails, as before' );
		OYS_I18n::with( 'hu', fn() => OYS_Kit::save( $s->id, array( 'Jógatégla', 'Jógaszőnyeg', '' ), 'kis labda' ) );
		$k = OYS_I18n::with( 'hu', fn() => OYS_Kit::for_email( $s ) );
		eq( array( array( 'Jógatégla', 'vagy két vastag könyv' ), array( 'Jógaszőnyeg', 'csúszásmentes' ) ), $k['items'], 'what she ticked, with the hints the list has for them' );
		eq( 'kis labda', $k['note'], '… and her own line' );
		// the reminder an hour before: the join link and the things
		$u  = make_user( 'Eszkozvendeg' );
		update_user_meta( $u, OYS_I18n::META, 'hu' ); // the emails go in the guest's language (on the site: Hungarian)
		$id = OYS_Bookings::book_manual( $u, $s, 'comp', false, true, 'online' );
		$log = sent_mails( fn() => OYS_I18n::with( 'hu', fn() => OYS_Emails::join_reminder( $id ) ) );
		$h   = $log[0]['html'] ?? '';
		ok( str_contains( $h, 'Jógatégla' ) && str_contains( $h, 'vagy két vastag könyv' ) && str_contains( $h, 'kis labda' ) && ! str_contains( $h, 'Kényelmes ruha' ), 'the reminder email before the class lists what she ticked (not the page\'s whole list)' );
		$mig = OYS_Settings::get( 'join_reminder_minutes' );
		OYS_Settings::update( array( 'join_reminder_minutes' => 30 ) );
		delete_option( 'oys_kit_m1' );
		OYS_Kit::migrate();
		eq( 60, (int) OYS_Settings::get( 'join_reminder_minutes' ), '„óra előtt 1 órával”: the reminder goes an hour before (it was the old 30 minutes)' );
		OYS_Settings::update( array( 'join_reminder_minutes' => 45 ) );
		delete_option( 'oys_kit_m1' );
		OYS_Kit::migrate();
		eq( 45, (int) OYS_Settings::get( 'join_reminder_minutes' ), '… a time she set herself stays' );
		OYS_Settings::update( array( 'join_reminder_minutes' => $mig ) );
		// a day before: a push to her phone, once, opening the class in the Studio
		delete_option( OYS_Studio_App::SUBS );
		delete_option( OYS_Kit::ASKED );
		$ep = 'https://push.example.test/send/kit-phone';
		OYS_Studio_App::subscribe( $admin, $ep, 'iPhone' );
		$fake = fn( $pre, $args, $url ) => str_starts_with( $url, 'https://push.example.test/' ) ? array( 'response' => array( 'code' => 201, 'message' => '' ), 'body' => '', 'headers' => array(), 'cookies' => array() ) : $pre;
		add_filter( 'pre_http_request', $fake, 4, 3 );
		$far  = make_session( array( 'format' => 'online', 'in_hours' => 30 ) );
		$soon = make_session( array( 'format' => 'online', 'in_hours' => 1 ) );
		OYS_I18n::with( 'hu', fn() => OYS_Kit::ask() );
		OYS_Studio_App::flush();
		$q    = array_values( array_filter( OYS_Studio_App::pull( $ep ), fn( $i ) => 'kit' . $s->id === $i['tag'] ) );
		ok( 1 === count( $q ) && 'Holnap: milyen eszköz kell?' === $q[0]['title'] && str_contains( $q[0]['body'], 'jelöld be' ) && str_ends_with( $q[0]['url'], '/studio/?open=s' . $s->id ), 'a day before: „Holnap: milyen eszköz kell?” on her phone, opening the class' );
		$asked = (array) get_option( OYS_Kit::ASKED );
		ok( isset( $asked[ (int) $s->id ] ) && ! isset( $asked[ (int) $far->id ] ) && ! isset( $asked[ (int) $soon->id ] ), '… for a class within a day (not one further away, not one in an hour)' );
		OYS_Kit::ask();
		OYS_Studio_App::flush();
		eq( array(), array_values( array_filter( OYS_Studio_App::pull( $ep ), fn( $i ) => 'kit' . $s->id === $i['tag'] ) ), '… once' );
		remove_filter( 'pre_http_request', $fake, 4 );
		delete_option( OYS_Studio_App::SUBS );
		// the class's card in the Studio: the list to tick, saved through the Studio's REST
		wp_set_current_user( $admin );
		$card = OYS_Hub_Classes::sheet( $s );
		ok( $card['kit'] && $card['kit']['chosen'] === array( 'Jógatégla', 'Jógaszőnyeg' ) && count( $card['kit']['catalog'] ) >= 8 && $card['kit']['asked'], 'the class\'s card: the list, what is ticked' );
		$req = new WP_REST_Request( 'POST', '/oys/v1/hub/class/' . $s->id . '/kit' );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( wp_json_encode( array( 'items' => array( 'Szék', 'Jógaheveder' ), 'extra' => '' ) ) );
		$res = rest_do_request( $req );
		ok( 200 === $res->get_status() && array( 'Szék', 'Jógaheveder' ) === $res->get_data()['kit']['chosen'], 'saved from the card' );
		eq( null, OYS_Hub_Classes::sheet( make_session( array( 'format' => 'online', 'in_hours' => -5 ) ) )['kit'], 'a class that is over: no list' );
		$hub = (string) file_get_contents( OYS_DIR . 'assets/hub.js' );
		ok( str_contains( $hub, 'function kitHtml( k ) {' ) && str_contains( $hub, "await send( 'kit', { items, extra:" ), 'the Studio\'s card shows the boxes and saves them' );
		eq( 'Eszközök az órára', OYS_I18n::with( 'hu', fn() => __( 'What people need for the class', 'olivia-studio' ) ), 'Hungarian' );
	} finally {
		remove_filter( 'oys_session_kit', $page, 99 );
	}
} );

test( 'Áron, 30 December („Zenét csináld meg hogy lehessen többet berakni / törölni és léptetni őket”) and Olívia, 31 December (the chat on her phone again)', function () {
	$js = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
	ok( str_contains( $js, "if (!music.files.some(function (x) { return x.name === f.name && x.size === f.size; })) {" ) && str_contains( $js, 'music.files.push(f);' ), 'music: the songs chosen go after the ones on the list (not instead of them)' );
	ok( str_contains( $js, "li.appendChild(b('play', t.musicThis + ': ' + name, (i + 1) + '. ' + name, 'oys-live__mtrack'));" ) && str_contains( $js, "var up = b('up', t.musicUp, '↑');" ) && str_contains( $js, "li.appendChild(b('del', t.musicDel + ': ' + name, '✕'));" ), '… a list: a song to play, up, down, off the list' );
	ok( str_contains( $js, '!e.target.isConnected' ), '… a button drawn anew by its own click does not close the panel' );
	ok( str_contains( (string) file_get_contents( OYS_DIR . 'includes/class-live.php' ), "<ol class=\"oys-live__music-list\" data-live-music-list hidden></ol>" ), '… in the music panel' );
	eq( 'Zene hozzáadása', OYS_I18n::with( 'hu', fn() => __( 'Add music', 'olivia-studio' ) ), '… Hungarian' );
	$hub = (string) file_get_contents( OYS_DIR . 'assets/hub.js' );
	ok( str_contains( $hub, "vv.height > Math.max( full, window.innerHeight || 0 ) - 120" ), 'the Studio\'s chat on a phone: the keyboard counts as open only when it takes room (not because a field still has the focus)' );
	ok( str_contains( $hub, "! f.closest( '.hub-conv, .hub-ctx, .hub-sheet' )" ) && str_contains( $hub, 'refitNow();' ), '… a field under the layer lets go of the focus, and the layer is measured again whenever one opens or closes' );
	ok( str_contains( $hub, "e.target.closest( '[data-msgs]' )" ), '… a tap on the messages closes the keyboard' );
} );

test( 'Áron, 30 December („Itt szétcsúszik a chat”): the conversation fills the phone screen when the keyboard is closed', function () {
	$js  = (string) file_get_contents( OYS_DIR . 'assets/hub.js' );
	$css = (string) file_get_contents( OYS_DIR . 'assets/hub.css' );
	ok( str_contains( $js, 'if ( ! isPhone() || ! typing() || vv.height > Math.max( full, window.innerHeight || 0 ) - 120 ) {' ) && str_contains( $js, "document.addEventListener( 'focusout', refit );" ) && str_contains( $js, "window.addEventListener( 'pageshow', refit );" ), 'the layer follows what is visible only while one types; it is measured again whenever the focus changes' );
	ok( str_contains( $css, 'height: var(--hub-vv-h, 100dvh);' ), '… otherwise it is the whole visible screen (the list no longer shows under it)' );
} );

test( 'Áron, 16 December: the class memo is Olivia\'s own – no „written with AI” line, „Miről szólt az óra”', function () {
	$src = (string) file_get_contents( OYS_DIR . 'includes/class-live.php' );
	ok( ! str_contains( $src, "'A short summary written with the help of AI, not word for word.'" ), 'no AI line under the memo' );
	ok( str_contains( $src, "esc_html__( 'What the class was about', 'olivia-studio' )" ) && ! str_contains( $src, "esc_html__( 'From the opening words', 'olivia-studio' )" ), 'the participants see „Miről szólt az óra”' );
	eq( 'Miről szólt az óra', OYS_I18n::with( 'hu', fn() => __( 'What the class was about', 'olivia-studio' ) ), '„Miről szólt az óra”' );
	eq( 'Az óra memója', OYS_I18n::with( 'hu', fn() => __( 'The class memo', 'olivia-studio' ) ), 'Olivia\'s box: „Az óra memója”' );
} );

test( 'Áron, 16 December („nem tölt be iPhone-ról”): H.264 first; the codecs noted; a replay this device can\'t play says so', function () {
	$js = (string) file_get_contents( OYS_DIR . 'assets/live.js' );
	ok( strpos( $js, "'video/mp4;codecs=avc1.64001F,mp4a.40.2'" ) < strpos( $js, "'video/mp4', 'video/webm;codecs=vp9,opus'" ), 'the recorder asks for H.264 + AAC by its full names before a plain „video/mp4” (Chrome would pick VP9)' );
	ok( str_contains( $js, "v.addEventListener('error', bad);" ) && str_contains( $js, 't.replayErr' ), 'a replay this device can\'t play: a note instead of turning for ever' );
	$fix = dirname( realpath( OYS_DIR ) ) . '/dev/tests/fixtures/chrome-recording-fragmented.mp4';
	eq( array( 'vp09', 'Opus' ), OYS_Live_Fast::codecs( $fix ), 'the codecs read from the file (this test recording: VP9 + Opus, as headless Chrome made it)' );
	ok( str_contains( (string) file_get_contents( OYS_DIR . 'includes/class-live.php' ), "data-codecs=\"' . esc_attr( (string) ( \$r['codecs'] ?? '' ) )" ), 'the replay button carries them' );
} );

test( 'Áron, 16 December („még most is sok idő volt, mire betöltött”): a ready recording is sent by the web server itself', function () {
	global $wpdb;
	$s   = make_session( array( 'format' => 'online', 'in_hours' => -3 ) );
	OYS_Live::ensure_row( $s );
	$fix = dirname( realpath( OYS_DIR ) ) . '/dev/tests/fixtures/chrome-recording-fragmented.mp4';
	$id  = 'pubtest' . strtolower( wp_generate_password( 5, false, false ) );
	$file = $id . '-x.mp4';
	copy( $fix, OYS_Live::rec_dir() . '/' . $file );
	$r = array( 'id' => $id, 'file' => $file, 'mime' => 'video/mp4', 'status' => 'finished', 'seq' => 3, 'bytes' => filesize( $fix ), 'started' => time() - 900, 'last' => time() - 800, 'minutes' => 1 );
	( new ReflectionMethod( 'OYS_Live', 'save_recordings' ) )->invoke( null, $s->id, array( $r ) );
	ok( true === OYS_Live_Fast::one( (int) $s->id, $r ), 'rewritten with its table in front' );
	$r   = OYS_Live::recordings( OYS_Live::row( $s->id ) )[0];
	$url = OYS_Live::pub_url( $r );
	ok( 1 === (int) $r['fast'] && preg_match( '/^[a-f0-9]{32}$/', (string) $r['pub'] ) && str_ends_with( $url, '/' . $r['pub'] . '.mp4' ), 'a fast address with 32 random hex characters' );
	$pub = OYS_Live::pub_dir() . '/' . $r['pub'] . '.mp4';
	ok( is_file( $pub ) && fileinode( $pub ) === fileinode( OYS_Live::rec_dir() . '/' . $r['file'] ), '… a second name of the same file (a hard link: no copy, no extra space)' );
	ok( str_contains( (string) file_get_contents( OYS_Live::pub_dir() . '/.htaccess' ), 'Options -Indexes' ) && is_file( OYS_Live::pub_dir() . '/index.php' ), '… in a folder that does not list its files' );
	$src = (string) file_get_contents( OYS_DIR . 'includes/class-live.php' );
	ok( str_contains( $src, "esc_url( self::pub_url( \$r ) ?: self::replay_url( \$session->id, \$r['id'], \$who ) )" ), 'the play button uses it (the PHP address only when there is none)' );
	// the replay days are over: the fast address goes, the file stays for the teacher
	$wpdb->update( OYS_Install::table( 'sessions' ), array( 'ends_at' => oys_utc_plus( -( (int) OYS_Settings::get( 'live_replay_days' ) + 1 ) * DAY_IN_SECONDS ) ), array( 'id' => $s->id ) );
	OYS_Live::clean_up();
	$r = OYS_Live::recordings( OYS_Live::row( $s->id ) )[0] ?? array();
	ok( ! is_file( $pub ) && '' === OYS_Live::pub_url( $r ) && is_file( OYS_Live::rec_dir() . '/' . $file ), 'after the replay days the fast address is gone, the recording is still there' );
	wp_delete_file( OYS_Live::rec_dir() . '/' . $file );
} );

test( 'Áron, 17 December („nézd át újra az oliviajoga.online seo elveit”): titles and descriptions for what people search', function () {
	$data = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	$s17  = $data['seo_1217'];
	$s07  = $data['seo_1207'];
	$bad  = array();
	$prev = array( 'hatha-flow' => 'hatha-flow-joga-online', 'kismamatorna' => 'online-kismamatorna' );
	foreach ( array( 'pages', 'classes', 'posts' ) as $g ) {
		foreach ( $s17[ $g ] as $k => $v ) {
			$was = $s07[ $g ][ $prev[ $k ] ?? $k ] ?? null;
			if ( isset( $v['title'] ) && ( mb_strlen( $v['title'] ) > 62 || substr_count( $v['title'], ' | ' ) + substr_count( $v['title'], ' – ' ) + substr_count( $v['title'], ' - ' ) > 1 || ! $was || $was['title'] !== $v['prev_title'] ) ) {
				$bad[] = $k . ' title';
			}
			if ( isset( $v['desc'] ) && ( mb_strlen( $v['desc'] ) > 158 || mb_strlen( $v['desc'] ) < 115 || preg_match( '/\d[\d ]* Ft/u', $v['desc'] ) || ! $was || $was['desc'] !== $v['prev_desc'] ) ) {
				$bad[] = $k . ' desc';
			}
		}
	}
	ok( ! $bad, 'every new title up to 62 characters with one separator, every description 115–158 with no prices, each replacing exactly the 7 December one' . ( $bad ? ' – ' . implode( ', ', $bad ) : '' ) );
	ok( str_contains( $s17['classes']['hatha-flow']['title'], 'Csoportos online jóga' ) && str_contains( $s17['classes']['egyeni-online-joga']['title'], 'Magán jógaóra' ) && str_contains( $s17['classes']['kismamatorna']['title'], 'kismama jóga' ) && str_contains( $s17['classes']['kismamatorna']['title'], 'kismamatorna' )
		&& str_contains( $s17['pages']['bejelentkezes-es-arak']['title'], 'jógaóra árak' ) && str_contains( $s17['pages']['online-orak']['title'], 'magán jógaóra' ) && str_contains( $s17['pages']['online-orak']['title'], 'csoportos' )
		&& str_contains( $s17['posts']['pajzsmirigy-harmonizalas-jogaval']['title'], 'Pajzsmirigy harmonizálás jógával' ) && str_contains( $s17['posts']['legzessel-barmit-elerhetsz']['title'], 'légzőgyakorlatok' ), '… the searched words in them: csoportos online jóga, magán jógaóra, kismama jóga, jógaóra árak, „harmonizálás jógával” (Áron: „miért nincs benne az oldalcímben, hogy JÓGÁVAL?”)' );
	eq( OY_SEO_PRICES_DESC, $s17['pages']['bejelentkezes-es-arak']['desc'], 'the prices page\'s stored description is the one the theme fills with today\'s prices' );
	$own   = wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Magán jóga', 'post_name' => 'egyeni-online-joga', 'post_content' => '<p>x</p>' ) );
	$pz    = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Pajzsmirigy harmonizálás jógával', 'post_name' => 'pajzsmirigy-harmonizalas-jogaval', 'post_content' => '<p>x</p>' ) );
	$lg    = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Légzéssel bármit elérhetsz', 'post_name' => 'legzessel-barmit-elerhetsz', 'post_content' => '<p>x</p>' ) );
	update_post_meta( $own, 'oy_seo_title', $s07['classes']['egyeni-online-joga']['title'] );
	update_post_meta( $own, 'oy_seo_desc', $s07['classes']['egyeni-online-joga']['desc'] );
	update_post_meta( $pz, 'oy_seo_title', $s07['posts']['pajzsmirigy-harmonizalas-jogaval']['title'] );
	update_post_meta( $lg, 'oy_seo_title', 'Az én címem a légzésről' ); // hers: stays
	update_option( 'oy_edition', 'hu-online' );
	delete_option( 'oy_seo_1217_rev' );
	$l1 = oy_migrate_seo_1217();
	$l2 = oy_migrate_seo_1217();
	update_option( 'oy_edition', 'fort-myers' );
	ok( (bool) $l1 && array() === $l2 && $s17['classes']['egyeni-online-joga']['title'] === get_post_meta( $own, 'oy_seo_title', true ) && $s17['classes']['egyeni-online-joga']['desc'] === get_post_meta( $own, 'oy_seo_desc', true )
		&& 'Pajzsmirigy harmonizálás jógával: alul- és túlműködésre' === get_post_meta( $pz, 'oy_seo_title', true ) && 'Az én címem a légzésről' === get_post_meta( $lg, 'oy_seo_title', true ), 'the migration sets them where the 7 December one stands, once; a title she wrote stays' );
} );

test( 'Áron, 17 December: today\'s prices in the prices page\'s description („jógaóra árak”, „magán jógaóra árak”, „kismamatorna árak”)', function () {
	$data     = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	$products = get_option( OYS_Products::OPTION );
	$currency = OYS_Settings::get( 'currency' );
	try {
		update_option( OYS_Products::OPTION, $data['setup']['products'] );
		OYS_Settings::update( array( 'currency' => 'huf' ) );
		$d1 = oy_seo_prices_desc();
		$p2 = $data['setup']['products'];
		$p2['kismama-1']['price_cents'] = 900000; // she changes one price: the description says it at once
		update_option( OYS_Products::OPTION, $p2 );
		$d2 = oy_seo_prices_desc();
		update_option( OYS_Products::OPTION, array() );
		$d3 = oy_seo_prices_desc();
	} finally {
		OYS_Settings::update( array( 'currency' => $currency ) );
		update_option( OYS_Products::OPTION, $products );
	}
	eq( 'Online jógaóra árak: csoportos óra 3 000 Ft, 5 alkalmas bérlet 13 000 Ft. Magán jógaóra és kismamatorna 60 percben 8 000 Ft, párban fejenként 6 000 Ft-tól.', $d1, 'the group price, the 5-class pass, one-to-one yoga and prenatal by the hour, the pair price each – from the price list' );
	eq( 'Online jógaóra árak: csoportos óra 3 000 Ft, 5 alkalmas bérlet 13 000 Ft. Magán jógaóra 60 percben 8 000 Ft, kismamatorna 60 percben 9 000 Ft.', $d2, '… a price she changes is in it at once (the pair price left out where it would not fit in 158)' );
	ok( '' === $d3 && mb_strlen( $d1 ) <= 158 && mb_strlen( $d2 ) <= 158 && ! str_contains( $d1, "\u{00A0}" ), '… nothing without prices (the stored one shows), never over 158 characters, plain spaces' );
} );

test( 'Áron, 17 December: a new FAQ question in her voice, linked to the class page; „Tartasz magán jógaórát?” out again', function () {
	$all0  = get_posts( array( 'post_type' => 'oy_faq', 'post_status' => 'any', 'numberposts' => -1 ) );
	foreach ( $all0 as $f ) {
		wp_delete_post( $f->ID, true );
	}
	foreach ( array( 'Elég ügyes vagyok a jógához?', 'Férfiak is jöhetnek az óráidra?', 'Mit kell előkészítenem az órára?', 'Várandós vagyok. Gyakorolhatok veled?', 'Mivel tudom fizetni a jóga órát?' ) as $i => $q ) {
		wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => $q, 'post_content' => '<p>x</p>', 'menu_order' => $i ) );
	}
	$one = wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Magán jóga', 'post_name' => 'egyeni-online-joga', 'post_content' => '<p>x</p>' ) );
	$pre = wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Egyéni kismamatorna', 'post_name' => 'kismamatorna', 'post_content' => '<p>x</p>' ) );
	update_option( 'oy_edition', 'hu-online' );
	delete_option( 'oy_faq_1217_rev' );
	$l1 = oy_migrate_faq_1217();
	delete_option( 'oy_faq_1217_rev' );
	$l2    = oy_migrate_faq_1217(); // it is there already: not again
	$order = wp_list_pluck( get_posts( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'menu_order', 'order' => 'ASC' ) ), 'post_title' );
	$kq    = get_posts( array( 'post_type' => 'oy_faq', 'numberposts' => 1, 'title' => 'Mi a különbség a kismamatorna és a kismama jóga között?' ) );
	$ka    = $kq ? oy_faq_tags( $kq[0]->post_content ) : '';
	$u1    = esc_url( oy_class_url( 'egyeni-online-joga' ) );
	$u2    = esc_url( oy_class_url( 'kismamatorna' ) );
	$ma    = oy_faq_tags( '<p>A részleteket és az árakat a magán jóga oldalán találod.</p>' );
	$again = oy_faq_tags( $ma );
	$old   = oy_faq_tags( '<p>Ha biztosra szeretnél menni, próbáld ki velem az egyéni <a href="' . $u1 . '">online jógát</a>.</p>' );
	update_option( 'oy_edition', 'fort-myers' );
	$data = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	ok( 1 === count( $l1 ) && array() === $l2 && ! in_array( 'Tartasz magán jógaórát?', array_column( $data['faqs'], 'q' ), true ), 'the new question goes in once; „Tartasz magán jógaórát?” is not in the content any more (Áron: „nem kell gyikbe”)' );
	eq( array( 'Elég ügyes vagyok a jógához?', 'Férfiak is jöhetnek az óráidra?', 'Mit kell előkészítenem az órára?', 'Várandós vagyok. Gyakorolhatok veled?', 'Mi a különbség a kismamatorna és a kismama jóga között?', 'Mivel tudom fizetni a jóga órát?' ), $order, '… after „Várandós vagyok…”, the ones after it one down' );
	ok( str_contains( $ka, 'az árakat az <a href="' . $u2 . '">egyéni kismamatorna</a> oldalán' ) && str_contains( $ma, 'az árakat a <a href="' . $u1 . '">magán jóga</a> oldalán' ) && str_contains( $u1, '/magan-jogaora/' ), '… its last sentence links the class page by the searched name' );
	ok( $again === $ma && 1 === substr_count( $old, '<a ' ) && 1 === substr_count( $ma, '<a ' ), '… not twice, and a sentence linked to the new address is not linked again' );
	ok( $kq && str_contains( $kq[0]->post_content, 'Ha terhestornát vagy várandós tornát keresel, ez az.' ), '… the answer from her pages, for those who search „terhestorna”' );
	// the live site had it for an hour: out again, to the trash; the FAQ page's description without it
	$gone = wp_insert_post( array( 'post_type' => 'oy_faq', 'post_status' => 'publish', 'post_title' => 'Tartasz magán jógaórát?', 'post_content' => '<p>Igen.</p>', 'menu_order' => 3 ) );
	update_option( 'oy_edition', 'hu-online' );
	$fp = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Gyakori kérdések', 'post_name' => oy_page_slug( 'faq' ), 'post_content' => '[oy_faq]' ) );
	update_post_meta( $fp, 'oy_seo_desc', OY_1217B_DESC_WAS );
	delete_option( 'oy_faq_1217b_rev' );
	$b1 = oy_migrate_faq_1217b();
	$b2 = oy_migrate_faq_1217b();
	$st = get_post_status( $gone );
	$fd = get_post_meta( $fp, 'oy_seo_desc', true );
	update_option( 'oy_edition', 'fort-myers' );
	ok( 2 === count( $b1 ) && array() === $b2 && 'trash' === $st && OY_1217B_DESC_NOW === $fd && $data['seo_1217']['pages']['gyakori-kerdesek']['desc'] === OY_1217B_DESC_NOW && mb_strlen( OY_1217B_DESC_NOW ) >= 115 && mb_strlen( OY_1217B_DESC_NOW ) <= 158, '„Tartasz magán jógaórát?” to the trash on the live site (she can bring it back), once; the FAQ page\'s description without it' );
} );

test( 'Áron, 17 December („a terméknevet átírhatod online magán jógára”): the one-to-one yoga\'s products', function () {
	$data     = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	$products = get_option( OYS_Products::OPTION );
	$p        = $data['setup']['products'];
	$p['egyeni-1']['name']        = 'Egyéni online jóga, 60 perc';
	$p['egyeni-5']['name']        = '5 alkalmas egyéni online jóga bérlet, 60 perc';
	$p['egyeni-5']['description'] = 'Öt 60 perces egyéni online jógaóra, 6 hétig érvényes.';
	$p['egyeni-duo-1']['name']    = 'Páros online jóga, 60 perc';
	$p['egyeni90-1']['name']      = 'Az én 90 percem'; // hers: stays
	$p['online-1']['name']        = '1 alkalmas online jóga jegy'; // the group ticket: not this
	update_option( OYS_Products::OPTION, $p );
	update_option( 'oy_edition', 'hu-online' );
	delete_option( 'oy_products_1217_rev' );
	$l1 = oy_migrate_products_1217();
	$l2 = oy_migrate_products_1217();
	$q  = get_option( OYS_Products::OPTION );
	update_option( 'oy_edition', 'fort-myers' );
	update_option( OYS_Products::OPTION, $products );
	ok( (bool) $l1 && array() === $l2 && 'Online magán jóga, 60 perc' === $q['egyeni-1']['name'] && '5 alkalmas online magán jóga bérlet, 60 perc' === $q['egyeni-5']['name'] && 'Öt 60 perces online magán jógaóra, 6 hétig érvényes.' === $q['egyeni-5']['description'] && 'Páros online magán jóga, 60 perc' === $q['egyeni-duo-1']['name'], 'the one-to-one yoga\'s products are „Online magán jóga, 60 perc”, the passes and the pair ones the same, once' );
	ok( 'Az én 90 percem' === $q['egyeni90-1']['name'] && '1 alkalmas online jóga jegy' === $q['online-1']['name'], '… a name she gave stays, the group ticket is not touched' );
	$left = array_filter( $data['setup']['products'], fn( $x ) => 'egyeni-joga' === ( $x['service'] ?? '' ) && false === mb_stripos( $x['name'], 'online magán jóga' ) );
	ok( ! $left, '… and so on a new site' );
} );

test( 'Áron, 18 December („képeknél is mindenhol írd át magán jóga órára …”): the one-to-one yoga\'s photos', function () {
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$up   = wp_upload_dir();
	$src  = get_template_directory() . '/assets/img/private-tree-pose-1200.jpg';
	$make = function ( $name, $alt, $title = null ) use ( $up, $src ) {
		$dst = $up['path'] . '/' . $name;
		copy( $src, $dst );
		$id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => $title ?? $alt, 'post_status' => 'inherit' ), $dst );
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $dst ) );
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		return $id;
	};
	$tree  = $make( 'egyeni-jogaora-fa-poz-kovacs-olivia.jpg', 'Egyéni jógaóra Kovács Olíviával: fa póz (vrikshászana) a jógateremben' );
	$raw   = $make( 'IMG_7309-teszt.jpg', 'online jóga csoportos egyéni privát élő', 'online_joga_csoportos_egyeni_privát_elo' );
	$copy  = $make( 'online-joga-csoportos-egyeni-privat-elo-kovacs-olivia-kitores.jpg', 'Kovács Olívia alacsony kitörésben a nappaliban – élő online jóga: csoportos és egyéni, privát órák' );
	$other = $make( 'kovacs-olivia-halpoz-joga-teszt.jpg', 'Kovács Olívia halpózban, egyéni gyakorlás közben' ); // not one of them: stays
	$old1  = wp_get_attachment_url( $tree );
	$old2  = wp_get_attachment_image_src( $copy, 'medium' )[0];
	$page  = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Képteszt', 'post_content' => '<p><img src="' . $old1 . '" alt="x"><img src="' . $old2 . '" alt="y"></p>' ) );
	$oyem  = get_option( 'oye_edits_meta', false );
	update_option( 'oye_edits_meta', array( 'k1' => array( 'def' => $old1 ) ), false );
	$moved0 = get_option( 'oy_img_moved', false );
	update_option( 'oy_edition', 'hu-online' );
	delete_option( 'oy_images_1218_rev' );
	$l1 = oy_migrate_images_1218();
	$l2 = oy_migrate_images_1218();
	$to1 = oy_img_moved_to( (string) wp_parse_url( $old1, PHP_URL_PATH ) );
	$to2 = oy_img_moved_to( (string) wp_parse_url( $old2, PHP_URL_PATH ) );
	$no  = oy_img_moved_to( '/wp-content/uploads/nincs-ilyen.jpg' );
	update_option( 'oy_edition', 'fort-myers' );
	$new1 = wp_get_attachment_url( $tree );
	$new2 = wp_get_attachment_image_src( $copy, 'medium' )[0];
	$c    = get_post_field( 'post_content', $page );
	$meta = get_option( 'oye_edits_meta' );
	$res  = array(
		'tree_file' => basename( $new1 ), 'tree_alt' => get_post_meta( $tree, '_wp_attachment_image_alt', true ), 'tree_title' => get_the_title( $tree ),
		'copy_file' => basename( wp_get_attachment_url( $copy ) ), 'copy_alt' => get_post_meta( $copy, '_wp_attachment_image_alt', true ),
		'raw_file' => basename( wp_get_attachment_url( $raw ) ), 'raw_alt' => get_post_meta( $raw, '_wp_attachment_image_alt', true ), 'raw_title' => get_the_title( $raw ),
		'other' => basename( wp_get_attachment_url( $other ) ) . ' | ' . get_post_meta( $other, '_wp_attachment_image_alt', true ),
		'files' => is_file( get_attached_file( $tree ) ) && ! is_file( $up['path'] . '/egyeni-jogaora-fa-poz-kovacs-olivia.jpg' ),
	);
	foreach ( array( $tree, $raw, $copy, $other ) as $a ) {
		wp_delete_attachment( $a, true );
	}
	false === $oyem ? delete_option( 'oye_edits_meta' ) : update_option( 'oye_edits_meta', $oyem, false );
	false === $moved0 ? delete_option( 'oy_img_moved' ) : update_option( 'oy_img_moved', $moved0, false );
	ok( (bool) $l1 && array() === $l2 && 'magan-jogaora-fa-poz-kovacs-olivia.jpg' === $res['tree_file'] && 'online-joga-csoportos-magan-jogaora-elo-kovacs-olivia-kitores.jpg' === $res['copy_file'] && $res['files'], 'file names: „egyeni-jogaora” → „magan-jogaora”, „egyeni-privat” → „magan-jogaora” (every size moves; once)' . ' ' . wp_json_encode( $res, JSON_UNESCAPED_UNICODE ) );
	ok( 'Magán jógaóra Kovács Olíviával: fa póz (vrikshászana) a jógateremben – online magán jóga' === $res['tree_alt'] && $res['tree_alt'] === $res['tree_title'] && 'Kovács Olívia alacsony kitörésben a nappaliban – élő online jóga: csoportos óra és magán jógaóra' === $res['copy_alt'] && 'online jóga csoportos és magán jóga élő' === $res['raw_alt'] && 'online jóga csoportos és magán jóga élő' === $res['raw_title'] && 'IMG_7309-teszt.jpg' === $res['raw_file'], '… alt texts and titles with accents: „Magán jógaóra …”, „… csoportos óra és magán jógaóra”; a camera file name stays' );
	ok( 'kovacs-olivia-halpoz-joga-teszt.jpg | Kovács Olívia halpózban, egyéni gyakorlás közben' === $res['other'], '… a photo that is not one of them is not touched' );
	ok( str_contains( $c, $new1 ) && str_contains( $c, $new2 ) && ! str_contains( $c, 'egyeni-' ) && $new1 === ( $meta['k1']['def'] ?? '' ), '… the pages and the page editor\'s saved images show the new files' );
	ok( $to1 === $new1 && $to2 === $new2 && '' === $no, '… and the old addresses (every size) lead to the new ones with a 301' );
	$data = json_decode( (string) file_get_contents( get_template_directory() . '/assets/img/images.json' ), true );
	ok( 'magan-jogaora-fa-poz-kovacs-olivia' === $data['private-tree-pose']['hu']['file'] && str_starts_with( $data['private-tree-pose']['hu']['alt'], 'Magán jógaóra' ), '… and so on a new site' );
} );

test( 'Áron, 18 December: the reviews on the online site from the third approved one on, without the line under them', function () {
	foreach ( get_posts( array( 'post_type' => OYS_Reviews::CPT, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $old ) {
		wp_delete_post( $old, true );
	}
	$uid  = wp_insert_user( array( 'user_login' => 'velemeny' . wp_rand( 1000, 9999 ), 'user_pass' => wp_generate_password(), 'user_email' => 'velemeny' . wp_rand( 1000, 9999 ) . '@example.com', 'first_name' => 'Anna', 'last_name' => 'Teszt' ) );
	$make = fn( $text, $status = 'publish' ) => wp_insert_post( array( 'post_type' => OYS_Reviews::CPT, 'post_status' => $status, 'post_author' => $uid, 'post_content' => $text, 'post_title' => $text ) );
	$r1   = $make( 'Nagyon jó óra volt, köszönöm!' );
	$make( 'Ez még jóváhagyásra vár.', 'pending' );
	$make( 'Ezt levette az oldalról.', 'draft' );
	update_option( 'oy_edition', 'hu-online' );
	$one = do_shortcode( '[oys_reviews]' );
	$r2  = $make( 'Második vélemény.' );
	$two = do_shortcode( '[oys_reviews]' );
	$r3  = $make( 'Harmadik vélemény.' );
	$hu  = do_shortcode( '[oys_reviews]' );
	update_option( 'oy_edition', 'fort-myers' );
	wp_delete_post( $r3, true );
	$us  = do_shortcode( '[oys_reviews]' );
	ok( '' === $one && '' === $two, 'one or two approved reviews: no block on the online site (Áron: „most még csak 1 vélemény van és így nem néz ki jól”); waiting and hidden ones do not count' );
	ok( str_contains( $hu, 'Nagyon jó óra volt, köszönöm!' ) && str_contains( $hu, 'Harmadik vélemény.' ) && ! str_contains( $hu, 'jóváhagyásra vár' ) && ! str_contains( $hu, 'oys-reviews__note' ), '… from the third approved one: the block, by itself („ha már jóvá van hagyva legalább 3, akkor tedd majd ki”), without the line under it' );
	ok( str_contains( $us, 'oys-reviews__note' ) && str_contains( $us, 'Második vélemény.' ), '… elsewhere (another studio\'s site) the plugin\'s block as it is' );
} );

test( 'Áron, 17 December („itt írd át magán jógára és egyéni kismamatornára”, „itt írd át magán jógaórára”): the one-to-one names', function () {
	$data  = json_decode( (string) file_get_contents( get_template_directory() . '/demo/content-hu-online.json' ), true );
	$sv0   = $data['setup']['services'];
	$sv    = $sv0;
	$sv['egyeni-joga']['label'] = 'Egyéni jóga';
	$sv['prenatal']['label']    = 'Privát kismamatorna';
	$sv['relax']['label']       = 'Az én relaxációm'; // hers: stays
	update_option( OYS_Services::OPTION, $sv );
	update_option( 'oy_edition', 'hu-online' );
	$cp = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Online órák', 'post_name' => oy_page_slug( 'yoga-classes' ), 'post_content' => '<a class="oj-guide__box" href="/x/"><span class="oj-guide__q">Új vagy?</span><span class="oj-guide__name">Egyéni jóga</span></a><a class="oj-guide__box" href="/y/"><span class="oj-guide__q">Babát vársz?</span><span class="oj-guide__name">Privát kismamatorna</span></a><p>Egyéni jóga marad a szövegben.</p>' ) );
	$ap = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Rólam', 'post_name' => oy_page_slug( 'about' ), 'post_content' => '<h3><a href="/z/">Egyéni online jóga</a></h3><p>csoportos és egyéni jóga</p>' ) );
	$oye = get_option( 'oye_edits', false );
	update_option( 'oye_edits', array( 't' => array( 'a' => 'Egyéni online jóga', 'b' => 'Privát kismamatorna', 'c' => 'Egyéni jóga, a saját szavaimmal.' ), 'i' => array() ) );
	delete_option( 'oy_names_1217_rev' );
	$l1  = oy_migrate_names_1217();
	$l2  = oy_migrate_names_1217();
	$sv2 = get_option( OYS_Services::OPTION );
	$e2  = oye_edits()['t'];
	$c2  = get_post_field( 'post_content', $cp );
	$a2  = get_post_field( 'post_content', $ap );
	update_option( 'oy_edition', 'fort-myers' );
	false === $oye ? delete_option( 'oye_edits' ) : update_option( 'oye_edits', $oye );
	ok( (bool) $l1 && array() === $l2 && 'Magán jóga' === $sv2['egyeni-joga']['label'] && 'Egyéni kismamatorna' === $sv2['prenatal']['label'] && 'Az én relaxációm' === $sv2['relax']['label'], 'the booking plugin\'s names (the „Egyéni órák” box, the price lists, the gift cards): Magán jóga, Egyéni kismamatorna; a name she gave stays' );
	ok( str_contains( $c2, '<span class="oj-guide__name">Magán jóga</span>' ) && str_contains( $c2, '<span class="oj-guide__name">Egyéni kismamatorna</span>' ) && str_contains( $c2, '<p>Egyéni jóga marad a szövegben.</p>' ), '… the boxes of „Melyik órát válasszam?” – only the names in them' );
	ok( str_contains( $a2, '<h3><a href="/z/">Magán jógaóra</a></h3>' ) && str_contains( $a2, 'csoportos és egyéni jóga' ), '… the About page\'s box: „Magán jógaóra”' );
	ok( 'Magán jógaóra' === $e2['a'] && 'Egyéni kismamatorna' === $e2['b'] && 'Egyéni jóga, a saját szavaimmal.' === $e2['c'], '… and where she saved the box in the page editor (her own sentences stay)' );
	eq( array( 'Magán jóga', 'Egyéni kismamatorna', 'Egyéni stretching és mobilizáció', 'Privát relaxáció és légzés' ), array_values( array_column( $sv0, 'label' ) ), '… and so on a new site' );
	ok( str_contains( $data['pages']['classes']['content'], '<span class="oj-guide__name">Magán jóga</span>' ) && str_contains( $data['pages']['about']['content'], '">Magán jógaóra</a></h3>' ) && 'magan-jogaora' === OY_ONLINE_CLASS_PATHS['egyeni-online-joga'], '… the new site\'s pages too, and the private yoga page at /online-orak/magan-jogaora/ (Áron: „írd át az url-jét erre”)' );
} );

test( 'Áron, 17 December: the finished page – links straight to a class\'s address, one comma in the home title, whose prices', function () {
	$one = wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Magán jóga', 'post_name' => 'egyeni-online-joga', 'post_content' => '<p>x</p>' ) );
	$hf  = get_page_by_path( 'hatha-flow', OBJECT, 'oy_class' );
	$hid = $hf ? $hf->ID : wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'Csoportos flow jóga', 'post_name' => 'hatha-flow', 'post_content' => '<p>x</p>' ) );
	update_option( 'oy_edition', 'hu-online' );
	update_option( 'oy_class_paths', array( 'hatha-flow' => 'hatha-flow-joga-online', 'egyeni-online-joga' => 'magan-jogaora' ) );
	update_option( 'oy_class_paths_old', array( 'hatha-flow' => array( 'csoportos-online-flow-joga' ), 'egyeni-online-joga' => array( 'egyeni-online-joga' ) ) );
	$u1   = get_permalink( $one );
	$u2   = get_permalink( $hid );
	$base = substr( $u1, 0, strrpos( untrailingslashit( $u1 ), '/' ) + 1 );
	oy_class_link_map( true );
	$in   = '<main><a href="' . $base . 'egyeni-online-joga/">a</a> <a href="' . $base . 'hatha-flow/#x">b</a> <a href="' . $base . 'csoportos-online-flow-joga/?q=1">c</a> <a href="' . $base . 'hatha-flow-joga-online/">d</a> <a href="' . $base . 'hatha-flow-extra/">e</a>'
		. '<h1 class="hero__title"><mark class="oj-breath">jóga,</mark><span class="sr-only">, </span> <mark>kismamatorna,</mark><span class="sr-only">, </span> <mark>mobilizáció</mark></h1><h2>Árak</h2></main>';
	$out  = oy_seo_html( $in );
	$GLOBALS['wp_query'] = new WP_Query( array( 'p' => $one, 'post_type' => 'oy_class' ) ); // the private yoga page
	$cls  = oy_seo_html( '<main><h1>Magán&nbsp;jóga</h1><h2>Árak</h2><h2>Más</h2><h2>Árak</h2></main>' );
	$hers = oy_seo_html( '<main><h1>Magán jóga</h1><h2>Az én áraim</h2></main>' );
	wp_reset_query();
	$GLOBALS['wp_query'] = $GLOBALS['wp_the_query'];
	update_option( 'oy_edition', 'fort-myers' );
	oy_class_link_map( true );
	ok( str_contains( $u1, '/magan-jogaora/' ) && str_contains( $out, 'href="' . $u1 . '">a<' ) && str_contains( $out, 'href="' . $u2 . '#x">b<' ) && str_contains( $out, 'href="' . $u2 . '?q=1">c<' ) && str_contains( $out, 'href="' . $u2 . '">d<' ) && str_contains( $out, 'href="' . $base . 'hatha-flow-extra/">e<' ), 'a link to a class\'s earlier address goes straight to the one it has now (/online-orak/egyeni-online-joga/ → /online-orak/magan-jogaora/), anchors and queries kept, other addresses untouched' );
	ok( str_contains( $out, '<mark class="oj-breath">jóga,</mark> <mark>kismamatorna,</mark> <mark>mobilizáció</mark>' ) && ! str_contains( $out, 'sr-only' ), '… the home title reads „Online jóga, kismamatorna, mobilizáció” (not „jóga, , kismamatorna, ,”): her commas, not the hidden ones too' );
	ok( str_contains( $out, '<h2>Árak</h2>' ) && str_contains( $cls, "<h2>Magán\u{00A0}jóga árai</h2><h2>Más</h2><h2>Árak</h2>" ) && str_contains( $hers, '<h2>Az én áraim</h2>' ), '… „Árak” over a class\'s price list says whose (Magán jóga árai), only there; a heading she wrote stays' );
	$src = (string) file_get_contents( get_template_directory() . '/inc/seo.php' );
	ok( str_contains( $src, "ob_start( 'oy_seo_html' )" ) && str_contains( $src, '}, 899 );' ) && str_contains( $src, "'Kismama jóga'" ) && str_contains( $src, "'Magán jógaóra'" ) && str_contains( $src, "'alternateName'" ), '… run on the finished page after the typography (buffer started before it, at 899); the searched names as other names of the services in the structured data' );
} );

test( 'Kérés a chatből, 2026-12-23: „Lehessen választani 1-2 féle arculatot … az adminban is” – Vivid, Sand, Earth', function () {
	$saved = get_option( 'oys_settings', array() );
	$set   = function ( $look ) use ( $saved ) {
		update_option( 'oys_settings', array_merge( is_array( $saved ) ? $saved : array(), array( 'look' => $look ) ) );
	};
	eq( '', OYS_Settings::defaults()['look'], 'the default is the site\'s own vivid palette' );
	$set( 'sand' );
	ob_start();
	OYS_Admin::page_settings();
	$off = ob_get_clean();
	ok( ! oys_looks_on() && '' === oys_look() && '' === oy_look() && str_ends_with( oys_look_css( 'oys' ), 'assets/oys.min.css' ) && ! str_contains( $off, 'name="s[look]"' ), '„ne olivia oldalán módosíts színeket”: on Olivia\'s sites (and the English test site) there is no look to choose, and a saved one changes nothing' );
	ok( ! str_contains( get_language_attributes(), 'data-look' ) && str_ends_with( oy_look_css( 'online' ), '/assets/online.min.css' ), '… her stylesheets as they are (minified)' );
	add_filter( 'oys_looks_on', '__return_true' ); // the Hungarian HathaFlow (edition hathaflow-hu) turns it on
	eq( array( '', 'sand', 'earth' ), array_keys( OYS_Settings::LOOKS ), 'three looks: Vivid, Sand, Earth' );
	eq( array_keys( OYS_Settings::LOOKS ), array_keys( OYS_Settings::look_names() ), '… each with a name and a line about it' );
	$set( '' );
	ok( '' === oys_look() && str_ends_with( oys_look_css( 'oys' ), 'assets/oys.min.css' ) && str_ends_with( oys_look_css( 'hub' ), 'assets/hub.css' ), 'Vivid: the plugin\'s own stylesheets' );
	ok( str_ends_with( oy_look_css( 'site' ), '/assets/site.min.css' ) && str_ends_with( oy_look_css( 'online' ), '/assets/online.min.css' ) && '#002E2C' === OYS_Studio_App::theme_color(), '… the theme\'s too, and the app bar stays Evergreen' );
	ok( ! str_contains( get_language_attributes(), 'data-look' ), '… no data-look on <html>' );
	$set( 'sand' );
	ok( 'sand' === oys_look() && 'sand' === oy_look() && str_ends_with( oys_look_css( 'oys' ), 'assets/looks/oys-sand.css' ) && str_ends_with( oys_look_css( 'hub' ), 'assets/looks/hub-sand.css' ), 'Sand: the booking pages and the Studio app load the recoloured copies' );
	ok( str_ends_with( oy_look_css( 'site' ), '/assets/looks/site-sand.css' ) && str_ends_with( oy_look_css( 'online' ), '/assets/looks/online-sand.css' ), '… and the site\'s stylesheets' );
	ok( str_contains( get_language_attributes(), 'data-look="sand"' ) && '#3B3129' === oy_theme_color() && '#3B3129' === OYS_Studio_App::theme_color(), '… <html data-look="sand">, the browser bar and the app in espresso' );
	$set( 'earth' );
	ok( 'earth' === oy_look() && str_ends_with( oys_look_css( 'oys' ), 'assets/looks/oys-earth.css' ) && '#3A4430' === oy_theme_color(), 'Earth: olive' );
	$set( 'neon' );
	eq( '', oys_look(), 'an unknown look falls back to Vivid' );
	$set( '' );
	add_filter( 'oy_look', $f = fn() => 'earth' );
	ok( 'earth' === oys_look() && 'earth' === oy_look(), 'a platform can choose the look per site (filter oy_look)' );
	remove_filter( 'oy_look', $f );
	foreach ( array( 'sand', 'earth' ) as $look ) {
		foreach ( array( 'olivia-yoga/assets/looks/site-', 'olivia-yoga/assets/looks/online-', 'olivia-studio/assets/looks/oys-', 'olivia-studio/assets/looks/hub-' ) as $f0 ) {
			$css = (string) @file_get_contents( dirname( __DIR__, 2 ) . '/' . $f0 . $look . '.css' );
			ok( strlen( $css ) > 20000 && ! preg_match( '/#(DB2E5C|E63462|FFDF22|FFAC81|002E2C|F0EDEE|072624)(?![0-9A-F])/i', preg_replace( '/\[[^\]\n]*\]/', '', $css ) ) && ! preg_match( '/%23(DB2E5C|E63462|FFDF22|FFAC81|002E2C)/i', $css ), $f0 . $look . '.css: there, and no colour of the vivid palette left in it' );
		}
	}
	$online = (string) file_get_contents( dirname( __DIR__, 2 ) . '/olivia-yoga/assets/looks/online-sand.css' );
	ok( str_contains( $online, '.oj-logo [fill="#D92B86"] { fill: var(--orchid); }' ) && str_contains( $online, '--orchid: #9E5A3C;' ) && str_contains( $online, '--paper: #F4EEE6;' ), '… the logo\'s attribute selector kept, the tokens in the look\'s colours' );
	ok( str_contains( (string) file_get_contents( dirname( __DIR__, 2 ) . '/olivia-studio/assets/looks/hub-sand.css' ), 'color: #1d8a5b' ), '… status colours keep their meaning (paid, here: green)' );
	exec( 'python3 ' . escapeshellarg( dirname( __DIR__ ) . '/build-looks.py' ) . ' --check 2>&1', $o, $code );
	eq( 0, $code, 'the looks are built from the current stylesheets (python3 dev/build-looks.py): ' . implode( ' ', $o ) );
	ob_start();
	OYS_Admin::page_settings();
	$page = ob_get_clean();
	ok( str_contains( $page, '<h2 id="look">' ) && 3 === substr_count( $page, 'name="s[look]"' ) && str_contains( $page, 'value="" checked' ) && str_contains( $page, '<i style="background:#3B3129"></i>' ), 'Studio → Settings: Look, three cards with their colours, the current one ticked' );
	$admin = (string) file_get_contents( dirname( __DIR__, 2 ) . '/olivia-studio/includes/admin/class-admin.php' );
	ok( str_contains( $admin, "if ( isset( \$clean['look'] ) && ! isset( OYS_Settings::LOOKS[ \$clean['look'] ] ) ) {" ), '… saving accepts only a known look' );
	remove_filter( 'oys_looks_on', '__return_true' );
	update_option( 'oys_settings', $saved );
} );

test( 'Kérés a chatből, 2026-12-23: „Legyen ott helyben majd az oldalon interaktívan, ahova írogathatja az észrevételeit” – the testers\' Help button', function () {
	$prev  = get_current_user_id();
	$mgr   = make_user( 'Tester' );
	( new WP_User( $mgr ) )->set_role( 'oys_manager' );
	$other = make_user( 'Teacher' );
	( new WP_User( $other ) )->set_role( 'oys_teacher' );
	$guest = make_user( 'Guest' );
	$team  = make_user( 'Team' );
	( new WP_User( $team ) )->set_role( 'administrator' );
	$call  = function ( $method, $body = null ) {
		$r = new WP_REST_Request( $method, '/oys/v1/feedback' );
		if ( $body ) {
			$r->set_header( 'Content-Type', 'application/json' );
			$r->set_body( wp_json_encode( $body ) );
		}
		return rest_do_request( $r );
	};
	$sent = array();
	$spy  = function ( $null, $atts ) use ( &$sent ) {
		$sent[] = $atts;
		return true;
	};
	$made = array();
	try {
		wp_set_current_user( $mgr );
		ok( ! OYS_Feedback::on() && in_array( $call( 'POST', array( 'text' => 'x y' ) )->get_status(), array( 401, 403 ), true ), 'off by default: Olivia\'s sites (and every site not being tested) have no Help button, and the API answers no' );
		$src = (string) file_get_contents( get_template_directory() . '/functions.php' );
		ok( str_contains( $src, "add_filter( 'oys_feedback_on', fn( \$on ) => \$on || oy_is_hathaflow_hu() );" ) && ! oy_is_hathaflow_hu(), '… the theme turns it on only for the Hungarian HathaFlow' );
		add_filter( 'oys_feedback_on', '__return_true' );
		add_filter( 'pre_wp_mail', $spy, 10, 2 );
		wp_set_current_user( $guest );
		ok( ! OYS_Feedback::can() && in_array( $call( 'GET' )->get_status(), array( 401, 403 ), true ), 'the guests of a studio do not see it' );
		wp_set_current_user( $mgr );
		wp_dequeue_script( 'oys-live' ); // an earlier test drew the live room, where the button stays out
		do_action( 'wp_enqueue_scripts' );
		ok( wp_script_is( 'oys-feedback', 'enqueued' ) && wp_style_is( 'oys-feedback', 'enqueued' ), 'the studio\'s people get the button on the site (and in the admin, the Studio app)' );
		$js = (string) file_get_contents( OYS_DIR . 'assets/feedback.js' );
		ok( str_contains( $js, "panel.addEventListener('paste'" ) && str_contains( $js, "c.toDataURL('image/jpeg', 0.85)" ) && str_contains( $js, 'url: location.href, page: document.title' ), '… a screenshot from a file or pasted (made smaller first); the page and the device go along by themselves' );
		ok( str_contains( (string) file_get_contents( OYS_DIR . 'includes/class-feedback.php' ), "wp_script_is( 'oys-live', 'enqueued' )" ), '… not in the live room (it has its own controls)' );
		wp_dequeue_script( 'oys-feedback' );
		wp_dequeue_style( 'oys-feedback' );
		$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
		$r   = $call( 'POST', array( 'kind' => 'bug', 'text' => 'A naptárban nem látom a hétfőt', 'url' => home_url( '/studio/' ), 'page' => 'Naptár', 'screen' => '390×844 @3', 'shot' => $png, 'call' => true, 'phone' => '+36 30 123 4567' ) );
		$id  = (int) ( $r->get_data()['id'] ?? 0 );
		$made[] = $id;
		$i   = $id ? OYS_Feedback::item( get_post( $id ) ) : array();
		ok( 200 === $r->get_status() && $id && 'bug' === $i['kind'] && 'new' === $i['status'] && 'Naptár' === $i['page'] && '390×844 @3' === $i['screen'] && '+36 30 123 4567' === $i['call'], 'sent: what it is, the text, the page, the screen and the call they asked for' );
		$file = trailingslashit( wp_upload_dir()['basedir'] ) . (string) get_post_meta( $id, '_oys_fb_shot', true );
		ok( str_contains( $i['shot'], '/oys-feedback/' ) && file_exists( $file ) && strlen( basename( $file ) ) > 30, '… the screenshot is kept under an address no one can guess' );
		ok( 1 === count( $sent ) && get_option( 'admin_email' ) === $sent[0]['to'] && str_contains( $sent[0]['message'], 'A naptárban nem látom a hétfőt' ) && str_contains( $sent[0]['message'], '+36 30 123 4567' ) && str_contains( $sent[0]['message'], 'page=oys-feedback' ), 'the team gets it by email: who, what, the page, the call, the screenshot, the list' );
		$mine = $call( 'GET' )->get_data()['mine'];
		ok( 1 === count( $mine ) && 'new' === $mine[0]['status'] && ! isset( $mine[0]['agent'] ), '„Your notes”: what they sent and where it stands' );
		eq( 400, $call( 'POST', array( 'text' => ' ' ) )->get_status(), 'nothing written: not sent' );
		eq( 400, $call( 'POST', array( 'text' => 'képpel', 'shot' => 'data:image/png;base64,QUFBQQ==' ) )->get_status(), 'something that is not a picture: not saved' );
		wp_set_current_user( $other );
		ok( OYS_Feedback::can() && array() === $call( 'GET' )->get_data()['mine'], 'a teacher of the studio can send too, and sees only their own notes' );
		wp_set_current_user( $mgr );
		ok( ! OYS_Feedback::team(), 'the studio is not the team: no list of everyone\'s notes' );
		wp_set_current_user( $team );
		ob_start();
		OYS_Feedback::page();
		$page = ob_get_clean();
		ok( OYS_Feedback::team() && str_contains( $page, 'A naptárban nem látom a hétfőt' ) && str_contains( $page, 'href="tel:+36301234567"' ) && str_contains( $page, 'oys-fbadmin__shot' ) && str_contains( $page, 'name="answer"' ), 'Studio → Help and feedback: every note with the screenshot, the call and a place to answer' );
		$sent = array();
		ok( OYS_Feedback::set_answer( $id, 'done', 'Javítottuk, köszönjük!' ) && 1 === count( $sent ) && get_userdata( $mgr )->user_email === $sent[0]['to'] && str_contains( $sent[0]['message'], 'Javítottuk, köszönjük!' ), 'the team answers: the tester gets it by email (and on the phone)' );
		ok( ! OYS_Feedback::set_answer( $id, 'done', 'Javítottuk, köszönjük!' ) && 1 === count( $sent ), '… once' );
		wp_set_current_user( $mgr );
		$mine = $call( 'GET' )->get_data()['mine'];
		ok( 'done' === $mine[0]['status'] && 'Javítottuk, köszönjük!' === $mine[0]['answer'], '… and in the panel: Done, with our answer' );
		for ( $n = 1; $n < OYS_Feedback::HOURLY; $n++ ) {
			$made[] = OYS_Feedback::add( $mgr, array( 'kind' => 'idea', 'text' => 'ötlet ' . $n ) );
		}
		eq( 429, $call( 'POST', array( 'text' => 'még egy' ) )->get_status(), 'at most ' . OYS_Feedback::HOURLY . ' notes an hour from one person' );
	} finally {
		remove_filter( 'oys_feedback_on', '__return_true' );
		remove_filter( 'pre_wp_mail', $spy, 10 );
		foreach ( array_filter( $made, 'is_int' ) as $p ) {
			$rel = (string) get_post_meta( $p, '_oys_fb_shot', true );
			if ( '' !== $rel ) {
				wp_delete_file( trailingslashit( wp_upload_dir()['basedir'] ) . $rel );
			}
			wp_delete_post( $p, true );
		}
		wp_set_current_user( $prev );
	}
} );

test( 'SEO round (28 December 2026): the theme\'s own fonts, minified stylesheets, short addresses', function () {
	// the fonts from the theme's folder, no Google Fonts request before the first text
	$dir   = get_template_directory() . '/assets/fonts/';
	$fonts = json_decode( (string) file_get_contents( $dir . 'fonts.json' ), true );
	$files = array();
	foreach ( (array) $fonts as $faces ) {
		foreach ( (array) $faces as $f ) {
			$files[] = (string) $f['file'];
		}
	}
	$real = array_filter( $files, fn( $f ) => is_readable( $dir . $f ) && filesize( $dir . $f ) > 5000 && 'wOF2' === substr( (string) file_get_contents( $dir . $f ), 0, 4 ) );
	ok( array( 'Anton', 'Cabin', 'Quicksand' ) === array_keys( (array) $fonts ) && 8 === count( $files ) && count( $real ) === count( $files ), 'the fonts: Anton, Cabin (normal and italic) and Quicksand, latin and latin-ext, every file a real woff2 in the theme' );
	ok( 3 === substr_count( (string) file_get_contents( $dir . 'OFL.txt' ), 'SIL OPEN FONT LICENSE' ), '… with their licence (OFL)' );
	$css = oy_font_faces( array( 'Anton', 'Cabin' ) );
	$uri = get_template_directory_uri() . '/assets/fonts/';
	ok( 6 === substr_count( $css, '@font-face{' ) && str_contains( $css, "@font-face{font-family:'Cabin';font-style:italic;font-weight:400 700;font-display:swap;src:url(" . $uri . "cabin-italic-latin-ext.woff2) format('woff2');unicode-range:U+0100-02BA" ) && str_contains( $css, "font-family:'Anton';font-style:normal;font-weight:400;font-display:swap;src:url(" . $uri . 'anton-normal-latin.woff2)' ) && ! str_contains( $css, 'Quicksand' ), 'the @font-face rules: swap, the local files, the unicode ranges (ő and ű in latin-ext)' );
	ok( str_contains( oy_font_faces( array( 'Anton', 'Quicksand' ) ), "font-family:'Quicksand'" ) && '' === oy_font_faces( array( 'Nope' ) ), '… Quicksand for the other sites; an unknown family adds nothing' );
	ob_start();
	do_action( 'wp_head' );
	$head = (string) ob_get_clean();
	$text = oy_online_only() ? 'cabin' : 'quicksand';
	ok( ! str_contains( $head, 'fonts.googleapis.com' ) && ! str_contains( $head, 'fonts.gstatic.com' ), 'the head asks nothing from Google Fonts (no stylesheet, no preconnect)' );
	ok( str_contains( $head, '<link rel="preload" href="' . $uri . 'anton-normal-latin.woff2" as="font" type="font/woff2" crossorigin>' ) && str_contains( $head, '<link rel="preload" href="' . $uri . $text . '-normal-latin.woff2" as="font" type="font/woff2" crossorigin>' ) && 2 === substr_count( $head, 'as="font"' ), '… the two fonts of the first screen preloaded' );
	$at = strpos( $head, '<style id="oy-fonts">@font-face{' );
	$st = strpos( $head, "rel='stylesheet'" ); // the stylesheets may have been printed by an earlier test already
	$fn = (string) file_get_contents( get_template_directory() . '/functions.php' );
	ok( false !== $at && ( false === $st || $at < $st ) && str_contains( substr( $fn, (int) strpos( $fn, '<style id="oy-fonts">' ), 300 ), "\n}, 1 );" ), '… their rules inline, early in the head (priority 1, the stylesheets print at 8)' );
	$login = (string) file_get_contents( get_template_directory() . '/inc/login.php' );
	ok( str_contains( $login, "oy_font_faces( array( 'Anton', \$text ) )" ) && ! str_contains( $login, 'fonts.googleapis' ), 'the password screens: the same local fonts' );
	$google = array();
	foreach ( array_merge( glob( get_template_directory() . '/*.php' ), glob( get_template_directory() . '/inc/*.php' ) ) as $php ) {
		foreach ( file( $php ) as $n => $line ) {
			if ( str_contains( $line, 'fonts.googleapis.com' ) && ! str_contains( $line, "'css'     =>" ) ) {
				$google[] = basename( $php ) . ':' . ( $n + 1 );
			}
		}
	}
	eq( array(), $google, 'Google Fonts only in the newsletter, for mail apps (not on the site)' );
	// the minified stylesheets, in step with their sources
	foreach ( array( get_template_directory() . '/assets/site.css', get_template_directory() . '/assets/wp.css', get_template_directory() . '/assets/online.css', OYS_DIR . 'assets/oys.css' ) as $src ) {
		$min  = substr( $src, 0, -4 ) . '.min.css';
		$body = is_readable( $min ) ? (string) file_get_contents( $min ) : '';
		$head = '/*! oy-min sha1:' . sha1_file( $src ) . ' */';
		ok( str_starts_with( $body, $head . "\n" ), basename( $min ) . ' matches ' . basename( $src ) . ' (else: python3 wordpress/dev/build-min.py)' );
		$rest = substr( $body, strlen( $head ) );
		ok( strlen( $body ) < filesize( $src ) && substr_count( $rest, '{' ) === substr_count( $rest, '}' ) && substr_count( $rest, '{' ) > 50 && ! str_contains( $rest, '/*' ), '… smaller, whole (every block closed), without comments' );
	}
	ok( str_ends_with( oy_look_css( 'site' ), '/assets/site.min.css' ) && str_ends_with( oy_look_css( 'wp' ), '/assets/wp.min.css' ) && str_ends_with( oys_look_css( 'oys' ), '/assets/oys.min.css' ) && str_ends_with( oys_look_css( 'hub' ), '/assets/hub.css' ), 'the pages load the minified copies; a stylesheet without one stays as it is' );
	// short addresses: a list, before WordPress's guess
	foreach ( array( 'arak' => array( 'page', 'schedule-pricing' ), 'orarend' => array( 'page', 'schedule-pricing' ), 'joga' => array( 'page', 'journal' ), 'blog' => array( 'page', 'journal' ), 'magan-jogaora' => array( 'class', 'egyeni-online-joga' ), 'kismama-joga' => array( 'class', 'kismamatorna' ), 'mobility' => array( 'class', 'stretching' ) ) as $from => $to ) {
		eq( $to, OY_ONLINE_MOVED[ $from ] ?? null, '/' . $from . '/ leads to its page' );
	}
	$ed = (string) file_get_contents( get_template_directory() . '/inc/edition.php' );
	ok( str_contains( $ed, "}, 9 ); // before WordPress's own guess for a missing address (redirect_canonical, 10)" ), '… before WordPress\'s own guess (/joga/ went to a random article)' );
	if ( oy_online_only() ) {
		global $wp_query;
		$prev_uri = $_SERVER['REQUEST_URI'] ?? '';
		$to       = '';
		$f        = function ( $loc ) use ( &$to ) { $to = $loc; throw new RuntimeException( 'redirect' ); };
		$level    = ob_get_level();
		add_filter( 'wp_redirect', $f, 1 );
		foreach ( array( '/arak/' => oy_page_link( 'schedule-pricing' ), '/joga/' => oy_page_link( 'journal' ) ) as $path => $want ) {
			$to                     = '';
			$_SERVER['REQUEST_URI'] = $path;
			$wp_query->set_404();
			try {
				do_action( 'template_redirect' );
			} catch ( RuntimeException $e ) {
				unset( $e );
			}
			eq( $want, $to, $path . ' → 301 to its page' );
		}
		remove_filter( 'wp_redirect', $f, 1 );
		while ( ob_get_level() > $level ) { // a later handler's output buffer, had the redirect not come
			ob_end_clean();
		}
		$_SERVER['REQUEST_URI'] = $prev_uri;
		$wp_query->init();
	}
} );

test( 'Page head titles sized by the words shown; the class names as people search them (28 December 2026)', function () {
	eq( array( ' page-head--long page-head--word', 19 ), oy_head_size( 'Online relaxációs óra és légzőgyakorlatok' ), 'a long title: smaller, and its longest part that cannot break („és légzőgyakorlatok”) goes to the CSS' );
	eq( array( ' page-head--mid', 9 ), oy_head_size( 'Privát relaxáció és légzés' ), '… one of 21–34 letters is a step smaller („inkább legyen kisebb”)' );
	eq( array( '', 9 ), oy_head_size( 'Kapcsolat' ), '… a short one keeps the full size' );
	$page = '<main><header class="page-head page-head--cream"><div class="container page-head__grid"><div class="page-head__text"><nav>x</nav><h1 style="--oy-h1-word:9">Online relaxációs óra és&nbsp;légzőgyakorlatok</h1><p class="lead">l</p></div></div></header><h1>other</h1></main>';
	$fit  = oy_head_fit( $page );
	ok( str_contains( $fit, '<header class="page-head page-head--cream page-head--long page-head--word">' ) && str_contains( $fit, "<h1 style=\"--oy-h1-word:19\">Online relaxációs\u{00A0}óra és&nbsp;légzőgyakorlatok</h1>" ) && str_contains( $fit, '<h1>other</h1>' ), 'her words in the page editor set the size after the fact: the classes and the longest part follow the title really shown, its words kept together (only the page head\'s)' );
	eq( $fit, oy_head_fit( $fit ), '… and doing it again changes nothing' );
	$back = oy_head_fit( str_replace( "Online relaxációs\u{00A0}óra és&nbsp;légzőgyakorlatok", 'Relaxáció', $fit ) );
	ok( str_contains( $back, '<header class="page-head page-head--cream">' ) && str_contains( $back, '<h1 style="--oy-h1-word:9">Relaxáció</h1>' ), '… a short title back to the full size' );
	ok( str_contains( oy_head_fit( '<header class="page-head page-head--one"><div><h1 class="x" style="color:red">Magán jógaóra</h1>' ), "<h1 class=\"x\" style=\"--oy-h1-word:13;color:red\">Magán\u{00A0}jógaóra</h1>" ), '… a title with its own style keeps it' );
	// „a kismama jóga pl legyen egy sor, legyen fasza a tördelés”
	$nb = "\u{00A0}";
	eq( "Online kismamatorna és{$nb}kismama{$nb}jóga", oy_keep_words( 'Online kismamatorna és kismama jóga' ), 'the words that belong together stay on one line: „és kismama jóga”' );
	eq( "Csoportos online{$nb}jóga élőben", oy_keep_words( 'Csoportos online jóga élőben' ), '… „online jóga”' );
	eq( "online mobility{$nb}edzés és{$nb}stretching", oy_keep_words( 'online mobility edzés és stretching' ), '… „mobility edzés”, „és stretching”' );
	eq( "Jóga, kismama{$nb}jóga, a{$nb}nappalidból", oy_keep_words( 'Jóga, kismama jóga, a nappalidból' ), '… never across a comma' );
	eq( "<span class=\"x y\">Magán{$nb}jógaóra</span> <b>és</b> más", oy_keep_words( '<span class="x y">Magán jógaóra</span> <b>és</b> más' ), '… in HTML only the text between the tags' );
	eq( oy_keep_words( oy_keep_words( 'Online relaxációs óra és légzőgyakorlatok' ) ), oy_keep_words( 'Online relaxációs óra és légzőgyakorlatok' ), '… twice changes nothing' );
	eq( array( ' page-head--long page-head--word', 15 ), oy_head_size( 'Online kismamatorna és kismama jóga' ), '„Online kismamatorna és kismama jóga” (35 letters): long, sized by „és kismama jóga”' );
	$sc = (string) file_get_contents( get_template_directory() . '/inc/shortcodes.php' );
	ok( 2 === substr_count( $sc, 'oy_keep_words( esc_html( get_the_title( $c ) ) )' ), 'the class cards and rows keep their words together too' );
	ok( str_contains( oy_page_head( 'Online kismamatorna és kismama jóga', '', array(), 'x' ), "<h1 style=\"--oy-h1-word:15\">Online kismamatorna és{$nb}kismama{$nb}jóga</h1>" ), 'oy_page_head() shows them kept together' );
	ok( str_contains( oy_page_head( 'Ajándékutalvány', '', array(), 'gift' ), '<h1 style="--oy-h1-word:15">Ajándékutalvány</h1>' ) && str_contains( oy_page_head( 'Ajándékutalvány', '', array(), 'gift' ), ' page-head--word"' ), 'oy_page_head() itself sets the longest word too' );
	ok( str_contains( (string) file_get_contents( get_template_directory() . '/inc/page-editor.php' ), "\$out   = function_exists( 'oy_head_fit' ) ? oy_head_fit( \$out ) : \$out;" ), 'the page editor\'s pass ends with it (her edits included)' );
	$css = (string) file_get_contents( get_template_directory() . '/assets/site.css' );
	ok( str_contains( $css, '@supports (width: 1cqi) {' ) && str_contains( $css, '.page-head__text { container-type: inline-size; }' ) && str_contains( $css, '--oy-h1-fit: calc(100cqi / (var(--oy-h1-word, 6) * .48)); font-size: min(clamp(3rem, 1.6rem + 6vw, 7rem), var(--oy-h1-fit));' ) && str_contains( (string) file_get_contents( get_template_directory() . '/assets/online.css' ), '.page-head--word h1 { font-size: min(clamp(2.4rem, 1.1rem + 3.9vw, 4.4rem), var(--oy-h1-fit)); overflow-wrap: normal; }' ), 'CSS: the title never wider than its column (longest part × .48em), browsers without container units keep the old sizes' );
	ok( str_contains( (string) file_get_contents( get_template_directory() . '/assets/online.css' ), "body .page-head h1 { line-height: 1.24; }" ), '… with room between the lines for the double accents (Ő, Ű) under a letter of the line above' );
	ok( str_contains( $css, '.page-head--mid h1 { font-size: min(clamp(2.6rem, 1.4rem + 4vw, 4.8rem), var(--oy-h1-fit)); }' ) && str_contains( $css, '.page-head--long h1 { font-size: min(clamp(2.4rem, 1.4rem + 3.3vw, 4.4rem), var(--oy-h1-fit)); }' ), '… and a step smaller: 21–34 letters up to 4.8rem, longer ones up to 4.4rem (a little bigger again, the same day: „egy picikét lehetnek nagyobbak a h1-ek”)' );
	// the class names, once, only where her current name stands, the address stays
	require_once get_template_directory() . '/inc/demo-import.php';
	$prev_ed = get_option( 'oy_edition' );
	update_option( 'oy_edition', 'hu-online' );
	delete_option( 'oy_class_names_1228_rev' );
	$ids = array();
	foreach ( OY_1228_CLASS_NAMES as $slug => $names ) {
		$post = get_page_by_path( $slug, OBJECT, 'oy_class' );
		$ids[ $slug ] = $post ? $post->ID : wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => $names[0], 'post_name' => $slug ) );
		wp_update_post( array( 'ID' => $ids[ $slug ], 'post_title' => $names[0] ) );
	}
	wp_update_post( array( 'ID' => $ids['stretching'], 'post_title' => 'Olívia saját neve' ) );
	$links = array_map( 'get_permalink', $ids );
	$log   = oy_migrate_class_names_1228();
	eq( 'Csoportos online jóga', get_the_title( $ids['hatha-flow'] ), 'Csoportos flow jóga → Csoportos online jóga' );
	eq( 'Magán jógaóra', get_the_title( $ids['egyeni-online-joga'] ), 'Magán jóga → Magán jógaóra' );
	eq( 'Kismama jóga és torna', get_the_title( $ids['kismamatorna'] ), 'Egyéni kismamatorna → Kismama jóga és torna' );
	eq( 'Relaxáció és légzőgyakorlatok', get_the_title( $ids['relaxacio-legzes'] ), 'Privát relaxáció és légzés → Relaxáció és légzőgyakorlatok' );
	$words = array();
	foreach ( OY_1228_CLASS_NAMES as $names ) {
		foreach ( explode( ' ', mb_strtolower( $names[1] ) ) as $w ) {
			$words[ $w ] = ( $words[ $w ] ?? 0 ) + 1;
		}
	}
	ok( 1 === ( $words['online'] ?? 0 ) && ! isset( $words['egyéni'] ) && 1 === max( array_diff_key( $words, array( 'jóga' => 1, 'és' => 1 ) ) ), '„ne legyen folyton ismétlődés”: „online” in one name only, „egyéni” in none, no other word twice (but „jóga”)' );
	ok( max( array_map( 'mb_strlen', array_column( OY_1228_CLASS_NAMES, 1 ) ) ) <= 30, '… and short (at most 30 letters)' );
	eq( 'Olívia saját neve', get_the_title( $ids['stretching'] ), 'a name she gave herself stays' );
	eq( $links, array_map( 'get_permalink', $ids ), 'every class keeps its address' );
	ok( 1 === count( $log ) && array() === oy_migrate_class_names_1228(), '… once' );
	// the mobility and the relaxation search titles (seo_1228): only where the 17 December one stands
	delete_option( 'oy_seo_1228_rev' );
	$seo = (array) ( json_decode( (string) file_get_contents( oy_content_file() ), true )['seo_1228']['classes'] ?? array() );
	update_post_meta( $ids['stretching'], 'oy_seo_title', $seo['stretching']['prev_title'] );
	update_post_meta( $ids['stretching'], 'oy_seo_desc', $seo['stretching']['prev_desc'] );
	update_post_meta( $ids['relaxacio-legzes'], 'oy_seo_title', 'Olívia saját címe' );
	$slog = oy_migrate_seo_1228();
	eq( 'Mobility edzés online: stretching privát órán, 60 perc', get_post_meta( $ids['stretching'], 'oy_seo_title', true ), 'the mobility class\'s search title starts with what people search: „Mobility edzés online …”' );
	ok( str_contains( (string) get_post_meta( $ids['stretching'], 'oy_seo_desc', true ), 'Privát, 60 perces online mobility edzés és stretching' ), '… its description too' );
	eq( 'Olívia saját címe', get_post_meta( $ids['relaxacio-legzes'], 'oy_seo_title', true ), '… a search title she wrote herself stays' );
	ok( array() !== $slog && array() === oy_migrate_seo_1228(), '… once' );
	foreach ( $seo as $x ) {
		ok( mb_strlen( $x['title'] ) <= 60 && mb_strlen( (string) ( $x['desc'] ?? '' ) ) <= 158, 'search title at most 60 letters, description at most 158: ' . $x['title'] );
	}
	update_option( 'oy_edition', $prev_ed );
	ok( str_contains( (string) file_get_contents( dirname( __DIR__, 2 ) . '/hpv/hpv.php' ), '$log = array_merge( $log, oy_migrate_class_names_1228() );' ) && str_contains( (string) file_get_contents( dirname( __DIR__, 2 ) . '/hpv/hpv.php' ), '$log = array_merge( $log, oy_migrate_seo_1228() );' ), 'they run with the update (hpv.php)' );
	$alt = OY_SEO_ALT_NAMES;
	ok( in_array( 'Csoportos flow jóga', $alt['hatha-flow'], true ) && in_array( 'Egyéni stretching és mobilizáció', $alt['stretching'], true ) && in_array( 'Mobility edzés', $alt['stretching'], true ) && in_array( 'Privát relaxáció és légzés', $alt['relaxacio-legzes'], true ), 'the old names stay as other names in the structured data' );
	ok( in_array( 'Kismamatorna', $alt['kismamatorna'], true ) && in_array( 'Online magán jógaóra', $alt['egyeni-online-joga'], true ) && in_array( 'Stretching', $alt['stretching'], true ), '… with the words the short names leave out („Kismamatorna”, „Online magán jógaóra”, „Stretching”)' );
} );

test( 'The same names everywhere, class addresses and search titles with what people search (28 December 2026, later)', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	$prev_ed = get_option( 'oy_edition' );
	update_option( 'oy_edition', 'hu-online' );
	// the relaxation class, the one-to-one services, the products, the boxes
	$rel = get_page_by_path( 'relaxacio-legzes', OBJECT, 'oy_class' );
	$rid = $rel ? $rel->ID : wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => 'x', 'post_name' => 'relaxacio-legzes' ) );
	$link = get_permalink( $rid );
	wp_update_post( array( 'ID' => $rid, 'post_title' => 'Relaxáció és légzőgyakorlatok' ) );
	$sv_was = get_option( OYS_Services::OPTION, null );
	$pr_was = get_option( OYS_Products::OPTION, null );
	$sv = is_array( $sv_was ) ? $sv_was : array();
	foreach ( OY_1228B_SERVICES as $key => $was ) {
		$sv[ $key ] = array_merge( (array) ( $sv[ $key ] ?? array() ), array( 'label' => $was ) );
	}
	$sv['egyeni-joga']['label'] = 'Olívia saját neve';
	update_option( OYS_Services::OPTION, $sv );
	$pr = is_array( $pr_was ) ? $pr_was : array();
	foreach ( OY_1228B_PRODUCTS as $id => $names ) {
		$pr[ $id ] = array_merge( (array) ( $pr[ $id ] ?? array() ), array( 'name' => $names[0] ) );
	}
	update_option( OYS_Products::OPTION, $pr );
	$cls = get_page_by_path( oy_page_slug( 'yoga-classes' ) );
	$abt = get_page_by_path( oy_page_slug( 'about' ) );
	$c_was = $cls ? $cls->post_content : '';
	$a_was = $abt ? $abt->post_content : '';
	if ( $cls ) {
		wp_update_post( wp_slash( array( 'ID' => $cls->ID, 'post_content' => $c_was . '<span class="oj-guide__name">Egyéni stretching és&nbsp;mobilizáció</span><span class="oj-guide__name">Privát relaxáció és légzés</span><span class="oj-guide__name">Egyéni kismamatorna</span>' ) ) );
	}
	if ( $abt ) {
		wp_update_post( wp_slash( array( 'ID' => $abt->ID, 'post_content' => $a_was . '<h3><a href="#">Kismamatorna</a></h3><h3><a href="#">Stretching és mobilizáció</a></h3><h3><a href="#">Relaxáció és légzés</a></h3>' ) ) );
	}
	delete_option( 'oy_names_1228b_rev' );
	$log = oy_migrate_names_1228b();
	eq( 'Vezetett relaxáció és légzőgyakorlatok', get_the_title( $rid ), 'the relaxation class: „Vezetett relaxáció és légzőgyakorlatok”, as in her page title' );
	eq( $link, get_permalink( $rid ), '… its address stays (the address change below is its own step)' );
	$sv = get_option( OYS_Services::OPTION );
	ok( 'Kismama jóga és torna' === $sv['prenatal']['label'] && 'Mobility edzés és stretching' === $sv['stretching']['label'] && 'Vezetett relaxáció és légzőgyakorlatok' === $sv['relax']['label'], 'the one-to-one services (box, price lists, gift cards, emails) have the new names' );
	eq( 'Olívia saját neve', $sv['egyeni-joga']['label'], '… a name she gave herself stays' );
	$pr = get_option( OYS_Products::OPTION );
	ok( 'Kismama jóga és torna, 60 perc' === $pr['kismama-1']['name'] && 'Mobility edzés és stretching párban, 60 perc' === $pr['stretching-duo-1']['name'] && 'Vezetett relaxáció és légzőgyakorlatok, 30 perc' === $pr['relax-1']['name'], '… and their products' );
	if ( $cls ) {
		$c = get_post( $cls->ID )->post_content;
		ok( str_contains( $c, '<span class="oj-guide__name">Mobility edzés és stretching</span>' ) && str_contains( $c, '<span class="oj-guide__name">Vezetett relaxáció és légzőgyakorlatok</span>' ) && str_contains( $c, '<span class="oj-guide__name">Kismama jóga és torna</span>' ) && ! str_contains( $c, 'Egyéni kismamatorna' ), 'the „Melyik órát válasszam?” boxes (a no-break space in the old name too)' );
	}
	if ( $abt ) {
		$a = get_post( $abt->ID )->post_content;
		ok( str_contains( $a, '<a href="#">Kismama jóga és torna</a></h3>' ) && str_contains( $a, '<a href="#">Mobility edzés és stretching</a></h3>' ) && str_contains( $a, '<a href="#">Vezetett relaxáció és légzőgyakorlatok</a></h3>' ), 'the About page boxes' );
	}
	ok( 'Vezetett relaxáció és légzőgyakorlatok' === OY_1228B_NAMES['Relaxáció és légzőgyakorlatok'] && 'Vezetett relaxáció és légzőgyakorlatok' === OY_1228B_NAMES['vezetett Relaxáció és légzőgyakorlatok'], '… her saved page-editor boxes and title too („Relaxáció és légzőgyakorlatok”, „vezetett Relaxáció és légzőgyakorlatok”)' );
	ok( array() !== $log && array() === oy_migrate_names_1228b(), '… once' );
	// the class addresses: what people search; the old ones lead there
	$old_paths = get_option( 'oy_class_paths', null );
	$old_hist  = get_option( 'oy_class_paths_old', null );
	$made = array();
	foreach ( array_keys( OY_1228_CLASS_PATHS + array( 'egyeni-online-joga' => 1 ) ) as $name ) { // the online edition's classes, where the test site lacks them
		if ( ! get_page_by_path( $name, OBJECT, 'oy_class' ) ) {
			$made[] = wp_insert_post( array( 'post_type' => 'oy_class', 'post_status' => 'publish', 'post_title' => $name, 'post_name' => $name ) );
		}
	}
	update_option( 'oy_class_paths', array( 'hatha-flow' => 'hatha-flow-joga-online', 'stretching' => 'stretching-mobility' ) );
	delete_option( 'oy_class_paths_old' );
	delete_option( 'oy_class_paths_1228_rev' );
	$plog  = oy_migrate_class_paths_1228();
	$paths = oy_class_paths();
	$hist  = get_option( 'oy_class_paths_old' );
	ok( 'csoportos-online-joga' === $paths['hatha-flow'] && 'mobility-edzes-stretching' === $paths['stretching'] && 'relaxacio-legzogyakorlatok' === $paths['relaxacio-legzes'] && 'magan-jogaora' === $paths['egyeni-online-joga'], 'the class addresses say what people search (csoportos-online-joga, mobility-edzes-stretching, relaxacio-legzogyakorlatok; magan-jogaora stays)' );
	ok( in_array( 'hatha-flow-joga-online', (array) $hist['hatha-flow'], true ) && in_array( 'stretching-mobility', (array) $hist['stretching'], true ) && in_array( 'relaxacio-es-legzes', (array) $hist['relaxacio-legzes'], true ), '… the old ones are kept, so they lead to the new (301) and the links in the texts follow' );
	eq( 'relaxacio-legzes', oy_class_key_for_path( 'relaxacio-es-legzes' ), '… the old address still finds its class' );
	ok( array() !== $plog && array() === oy_migrate_class_paths_1228(), '… once' );
	foreach ( OY_1228_CLASS_PATHS as $want ) {
		ok( (bool) preg_match( '/^[a-z0-9-]+$/', $want ) && strlen( $want ) <= 40, 'a plain address: ' . $want );
	}
	foreach ( $made as $id ) {
		wp_delete_post( $id, true );
	}
	null === $old_paths ? delete_option( 'oy_class_paths' ) : update_option( 'oy_class_paths', $old_paths );
	null === $old_hist ? delete_option( 'oy_class_paths_old' ) : update_option( 'oy_class_paths_old', $old_hist );
	// search titles and descriptions
	$seo = (array) ( json_decode( (string) file_get_contents( oy_content_file() ), true )['seo_1228b'] ?? array() );
	$all = array_merge( (array) ( $seo['pages'] ?? array() ), (array) ( $seo['classes'] ?? array() ) );
	ok( count( $all ) >= 9, 'search titles and descriptions for the pages and the classes' );
	foreach ( $all as $k => $x ) {
		ok( mb_strlen( (string) ( $x['title'] ?? '' ) ) <= 60 && mb_strlen( (string) ( $x['desc'] ?? '' ) ) <= 158, 'at most 60 / 158 letters: ' . $k );
	}
	$words = implode( ' ', array_map( fn( $x ) => mb_strtolower( ( $x['title'] ?? '' ) . ' ' . ( $x['desc'] ?? '' ) ), $all ) );
	foreach ( array( 'online jóga', 'kismamatorna', 'kismama jóga', 'magán jógaóra', 'mobility edzés', 'relaxáció', 'légzőgyakorlat' ) as $w ) {
		ok( str_contains( $words, $w ), '… with what people search: ' . $w );
	}
	$page = get_page_by_path( 'kapcsolat' );
	if ( $page ) {
		$t_was = get_post_meta( $page->ID, 'oy_seo_title', true );
		update_post_meta( $page->ID, 'oy_seo_title', '' );
		delete_option( 'oy_seo_1228b_rev' );
		oy_migrate_seo_1228b();
		eq( 'Kapcsolat: online jóga, kismamatorna, magánóra | Olívia Jóga', get_post_meta( $page->ID, 'oy_seo_title', true ), 'the contact page gets its new search title' );
		update_post_meta( $page->ID, 'oy_seo_title', $t_was );
	}
	ok( 1 === substr_count( (string) file_get_contents( dirname( __DIR__, 2 ) . '/olivia-yoga/languages/hu_HU.po' ), 'msgstr "Élő online jóga, kismamatorna, magán jógaóra | Olívia Jóga"' ), 'the home page\'s search title (the theme\'s text)' );
	$tags = oy_faq_tags( '<p>Kismamatorna: labda</p><p>Stretching és mobilizáció: heveder</p><p>Relaxáció és légzés: pléd</p><p>Jóga: matrac</p>' );
	ok( str_contains( $tags, 'oj-faq-tag--sage">Kismama jóga és torna</span>labda' ) && str_contains( $tags, 'oj-faq-tag--sun">Mobility edzés és stretching</span>heveder' ) && str_contains( $tags, 'oj-faq-tag--pink">Vezetett relaxáció és légzőgyakorlatok</span>pléd' ) && str_contains( $tags, 'oj-faq-tag--lilac">Jóga</span>matrac' ), 'the FAQ\'s class tags show today\'s names (her old words still work)' );
	$hpv = (string) file_get_contents( dirname( __DIR__, 2 ) . '/hpv/hpv.php' );
	ok( str_contains( $hpv, '$log = array_merge( $log, oy_migrate_names_1228b() );' ) && str_contains( $hpv, '$log = array_merge( $log, oy_migrate_class_paths_1228() );' ) && str_contains( $hpv, '$log = array_merge( $log, oy_migrate_seo_1228b() );' ), 'they run with the update (hpv.php)' );
	// back as it was
	if ( $cls ) {
		wp_update_post( wp_slash( array( 'ID' => $cls->ID, 'post_content' => $c_was ) ) );
	}
	if ( $abt ) {
		wp_update_post( wp_slash( array( 'ID' => $abt->ID, 'post_content' => $a_was ) ) );
	}
	null === $sv_was ? delete_option( OYS_Services::OPTION ) : update_option( OYS_Services::OPTION, $sv_was );
	null === $pr_was ? delete_option( OYS_Products::OPTION ) : update_option( OYS_Products::OPTION, $pr_was );
	update_option( 'oy_edition', $prev_ed );
} );

test( 'The four new articles go up together, „Írások” everywhere instead of „Jógáról” (chat, 29 December 2026)', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	$data  = json_decode( (string) file_get_contents( oy_content_file( 'hu-online' ) ), true );
	$cats  = array_unique( array_merge( ...array_values( array_map( fn( $p ) => (array) $p['category'], array_diff_key( $data['posts'], array_flip( array( 'abhyasa-es-vairagya', 'karacsony-palmafak-kozott', 'mi-az-a-mobility-edzes', 'kismama-joga-es-kismamatorna' ) ) ) ) ) ) );
	$dates = array();
	foreach ( array( 'abhyasa-es-vairagya', 'karacsony-palmafak-kozott', 'mi-az-a-mobility-edzes', 'kismama-joga-es-kismamatorna' ) as $slug ) {
		$p = $data['posts'][ $slug ] ?? null;
		ok( is_array( $p ), 'the article is in the content: ' . $slug );
		if ( ! $p ) {
			continue;
		}
		ok( '' !== trim( $p['title'] ) && '' !== trim( $p['excerpt'] ) && mb_strlen( $p['content'] ) > 1500, '… with a title, a lead and its text: ' . $slug );
		ok( in_array( $p['category'][0], $cats, true ), '… in one of the categories there are: ' . $slug . ' → ' . $p['category'][0] );
		ok( isset( oy_images()[ $p['photo'] ] ), '… its photo is one the theme has (the media library\'s copy is used where it is there): ' . $p['photo'] );
		ok( mb_strlen( $p['seo_title'] ) <= 60 && mb_strlen( $p['seo_desc'] ) <= 158 && mb_strlen( $p['seo_desc'] ) > 90, '… a search title and description that fit: ' . $slug );
		ok( ! preg_match( '/\[Kép|\*\*|^#|\n#|●|VARIAGYA|Valószínlű|kiegésztő|vártunk\.\. |  pont|kb 50/u', $p['content'] ), '… no markdown, placeholders or the typos the notes listed: ' . $slug );
		ok( substr_count( $p['content'], '<div' ) === substr_count( $p['content'], '</div>' ) && substr_count( $p['content'], '<ul>' ) === substr_count( $p['content'], '</ul>' ) && substr_count( $p['content'], '<ol>' ) === substr_count( $p['content'], '</ol>' ) && preg_match_all( '/<p[\s>]/', $p['content'] ) === substr_count( $p['content'], '</p>' ), '… whole markup: ' . $slug );
		preg_match_all( '/\[oy_figure photo="([a-z0-9-]+)" class="(?:oj-figure--wide(?: oj-figure--square)?|oj-float)"\]/', $p['content'], $f );
		ok( substr_count( $p['content'], '[oy_figure' ) === count( $f[1] ), '… its photos in the wide frame or beside the text (the tall one across the column is too big in an article): ' . $slug );
		foreach ( $f[1] as $key ) {
			ok( isset( oy_images()[ $key ] ) || in_array( $key, array( 'fitmummy-pre-es-postnatalis-trenerkepzes-kovacs-olivia', 'online-joga-csoportos-magan-jogaora-elo-kovacs-olivia-kitores' ), true ), '… a photo in the text the site has: ' . $key );
		}
		$date = oy_import_post_date( $p );
		ok( strtotime( $date ) < time(), '… dated in the past, so it is published at once, not scheduled: ' . $date );
		$dates[ $slug ] = $date;
	}
	ok( $dates['abhyasa-es-vairagya'] < $dates['karacsony-palmafak-kozott'] && $dates['karacsony-palmafak-kozott'] < $dates['mi-az-a-mobility-edzes'] && $dates['mi-az-a-mobility-edzes'] < $dates['kismama-joga-es-kismamatorna'], 'in their order: abhyasa (18 December), karácsony (24), mobility, kismama (28)' );
	eq( '2026-12-18 09:00:00', oy_import_post_date( array( 'date' => '2026-12-18', 'days_ago' => 3 ) ), 'a date of its own wins; a day gets 9 o\'clock' );
	eq( wp_date( 'Y-m-d 09:00:00', time() - 2 * DAY_IN_SECONDS ), oy_import_post_date( array( 'days_ago' => 2 ) ), '… the others are dated back as before' );
	$id = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'x', 'post_date' => oy_import_post_date( $data['posts']['kismama-joga-es-kismamatorna'] ) ) );
	eq( 'publish', get_post_status( $id ), '… WordPress publishes it (a date in the future would schedule it)' );
	wp_delete_post( $id, true );
	$k = $data['posts']['kismama-joga-es-kismamatorna']['content'];
	ok( str_contains( $k, '{{class:kismamatorna}}' ) && str_contains( $data['posts']['mi-az-a-mobility-edzes']['content'], '{{class:stretching}}' ) && str_contains( $data['posts']['mi-az-a-mobility-edzes']['content'], '{{class:hatha-flow}}' ) && str_contains( $data['posts']['mi-az-a-mobility-edzes']['content'], 'href="/abhyasa-es-vairagya/"' ), 'the articles link their class pages and each other' );
	ok( 5 === substr_count( $k, 'class="oj-note' ) && 5 === substr_count( $data['posts']['mi-az-a-mobility-edzes']['content'], 'class="oj-note' ), '… the „Tudtad?” parts in the site\'s boxes' );
	$imp = (string) file_get_contents( get_template_directory() . '/inc/demo-import.php' );
	ok( str_contains( $imp, "update_post_meta( \$id, 'oy_seo_desc', \$p['seo_desc'] );" ), '… their search descriptions go in with them' );
	// a photo of hers from the media library in the text, by its file name
	$att = wp_insert_post( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'post_title' => 'teszt' ) );
	update_post_meta( $att, '_wp_attached_file', '2026/11/teszt-kep-1229-scaled.jpg' );
	eq( $att, oy_media_by_name( 'teszt-kep-1229' ), 'a photo from the media library by its name (its „-scaled” copy too)' );
	ok( str_contains( oy_figure( 'teszt-kep-1229' ), '<figure class="oj-figure' ), '… [oy_figure] shows it' );
	eq( '', oy_figure( 'nincs-ilyen-kep-1229' ), '… a name there is none of: nothing, no broken image' );
	ok( str_contains( oy_figure( 'journal-05' ), 'journal-05' ), '… the theme\'s photos as before' );
	wp_delete_post( $att, true );
	// „Írások”: the posts page, its menu label, lead, search texts and the page editor's saved word; the old address leads there
	$prev_ed  = get_option( 'oy_edition' );
	$prev_pfp = get_option( 'page_for_posts' );
	$prev_oye = get_option( 'oye_edits', null );
	update_option( 'oy_edition', 'hu-online' );
	eq( 'irasok', oy_page_slug( 'journal' ), 'the posts page\'s address: /irasok/' );
	eq( array( 'page', 'journal' ), OY_ONLINE_MOVED['jogarol'] ?? null, '… /jogarol/ leads there' );
	$made = array();
	foreach ( array( 'irasok', 'jogarol' ) as $s ) {
		$old = get_page_by_path( $s );
		if ( $old ) {
			$made[] = array( 'park', $old->ID, $old->post_name );
			wp_update_post( array( 'ID' => $old->ID, 'post_name' => $s . '-park-1229' ) );
		}
	}
	$pg = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Jógáról', 'post_name' => 'jogarol', 'post_excerpt' => OY_1229_OLD_EXCERPTS[0] ) ) );
	update_post_meta( $pg, 'oy_seo_title', 'Jógáról: hatha jóga, légzés, meditáció | Olívia Jóga' );
	update_post_meta( $pg, 'oy_seo_desc', '' );
	update_option( 'page_for_posts', $pg );
	$menu = wp_create_nav_menu( 'Teszt 1229' );
	$item = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Jógáról', 'menu-item-object' => 'page', 'menu-item-object-id' => $pg, 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish' ) );
	$same = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => '', 'menu-item-object' => 'page', 'menu-item-object-id' => $pg, 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish' ) );
	wp_update_post( array( 'ID' => $item, 'post_title' => 'Jógáról' ) ); // a label of its own (WordPress keeps none when it is the page's title)
	update_option( 'oye_edits', array( 't' => array( 'a1' => 'Jógáról', 'a2' => 'Jógáról és mozgásról' ), 'i' => array() ) );
	delete_option( 'oy_irasok_1229_rev' );
	$log = oy_migrate_irasok_1229();
	$p   = get_post( $pg );
	ok( 'irasok' === $p->post_name && 'Írások' === $p->post_title, 'the page: „Írások” at /irasok/ (was „Jógáról”, /jogarol/)' );
	ok( str_contains( $p->post_excerpt, 'a mozgásról' ), '… its lead says not only yoga' );
	eq( $data['pages']['journal']['seo_title'], get_post_meta( $pg, 'oy_seo_title', true ), '… its search title' );
	eq( $data['pages']['journal']['seo_desc'], get_post_meta( $pg, 'oy_seo_desc', true ), '… and description' );
	ok( mb_strlen( $data['pages']['journal']['seo_title'] ) <= 60 && mb_strlen( $data['pages']['journal']['seo_desc'] ) <= 158 && str_contains( $data['pages']['journal']['seo_title'], 'mobility' ) && str_contains( $data['pages']['journal']['seo_title'], 'kismama' ), '… with what people search, in size' );
	eq( 'Írások', get_post_field( 'post_title', $item ), 'the menu label' );
	ok( 'Írások' === wp_setup_nav_menu_item( get_post( $item ) )->title && 'Írások' === wp_setup_nav_menu_item( get_post( $same ) )->title, '… shown, and one without a label of its own follows the page\'s new title' );
	$e = get_option( 'oye_edits' );
	ok( 'Írások' === $e['t']['a1'] && 'Jógáról és mozgásról' === $e['t']['a2'], 'a page-editor text that is only „Jógáról” follows; a sentence of hers stays' );
	ok( array() !== $log && array() === oy_migrate_irasok_1229(), '… once' );
	eq( $pg, oy_import_target( 'irasok', 'page' ), 'the import finds the page at its new address' );
	wp_update_post( array( 'ID' => $pg, 'post_name' => 'jogarol', 'post_title' => 'Blog' ) );
	eq( $pg, oy_import_target( 'irasok', 'page' ), '… and at the old one until it moves (never a second page)' );
	update_post_meta( $pg, 'oy_seo_title', 'Olívia saját címe' );
	delete_option( 'oy_irasok_1229_rev' );
	oy_migrate_irasok_1229();
	ok( 'Blog' === get_the_title( $pg ) && 'Olívia saját címe' === get_post_meta( $pg, 'oy_seo_title', true ), 'a title she gave stays' );
	wp_update_post( array( 'ID' => $pg, 'post_name' => 'irasok' ) );
	global $wp_query;
	$prev_uri = $_SERVER['REQUEST_URI'] ?? '';
	$to       = '';
	$f        = function ( $loc ) use ( &$to ) { $to = $loc; throw new RuntimeException( 'redirect' ); };
	$level    = ob_get_level();
	add_filter( 'wp_redirect', $f, 1 );
	foreach ( array( '/jogarol/' => get_permalink( $pg ), '/naplo/' => get_permalink( $pg ) ) as $path => $want ) {
		$to                     = '';
		$_SERVER['REQUEST_URI'] = $path;
		$wp_query->set_404();
		try {
			do_action( 'template_redirect' );
		} catch ( RuntimeException $ex ) {
			unset( $ex );
		}
		eq( $want, $to, $path . ' → 301 to „Írások”' );
	}
	remove_filter( 'wp_redirect', $f, 1 );
	while ( ob_get_level() > $level ) {
		ob_end_clean();
	}
	$_SERVER['REQUEST_URI'] = $prev_uri;
	$ed = (string) file_get_contents( get_template_directory() . '/inc/edition.php' );
	ok( str_contains( $ed, "str_starts_with( \$path, 'jogarol/' )" ), '… and what was under /jogarol/' );
	$seo = (string) file_get_contents( get_template_directory() . '/inc/seo.php' );
	ok( str_contains( $seo, "is_home() && (int) get_option( 'page_for_posts' ) && ! is_paged()" ) && ! str_contains( $seo, "'name' => 'Jógáról'" ), 'the posts page shows its own search title; the breadcrumb data says its name' );
	$po = (string) file_get_contents( dirname( __DIR__, 2 ) . '/olivia-yoga/languages/hu_HU.po' );
	ok( str_contains( $po, "msgid \"About yoga\"\nmsgstr \"Írások\"" ), 'the footer, the menu without one and the home page\'s label: „Írások”' );
	$guide = (string) file_get_contents( dirname( __DIR__, 2 ) . '/olivia-studio/includes/views/studio-guide-hu.php' );
	ok( str_contains( $guide, '(Írások)' ) && ! str_contains( $guide, 'Jógáról' ), 'the Studio guide too' );
	$hpv = (string) file_get_contents( dirname( __DIR__, 2 ) . '/hpv/hpv.php' );
	ok( str_contains( $hpv, '$log = array_merge( $log, oy_migrate_irasok_1229() );' ), 'it runs with the update (hpv.php)' );
	// back as it was
	wp_delete_nav_menu( $menu );
	wp_delete_post( $pg, true );
	foreach ( $made as $m ) {
		wp_update_post( array( 'ID' => $m[1], 'post_name' => $m[2] ) );
	}
	update_option( 'page_for_posts', $prev_pfp );
	null === $prev_oye ? delete_option( 'oye_edits' ) : update_option( 'oye_edits', $prev_oye );
	update_option( 'oy_edition', $prev_ed );
} );

test( 'The December articles get new photos of hers, named for search, and none is blurry (chat, 29 December 2026)', function () {
	require_once get_template_directory() . '/inc/demo-import.php';
	$data = json_decode( (string) file_get_contents( oy_content_file( 'hu-online' ) ), true );
	$raw  = (string) file_get_contents( oy_content_file( 'hu-online' ) );
	$imgs = oy_images();
	$dir  = get_template_directory() . '/assets/img/';
	$new  = array( 'kovacs-olivia-cernafuzes-vallcsavaras-mobility-edzes', 'kovacs-olivia-magas-kitores-felemelt-karokkal-mobility-edzes', 'kovacs-olivia-tengerparton-naplementekor-karacsony', 'karacsonyi-fenyekkel-diszitett-banyanfa', 'abhyasa-es-vairagya-a-joga-ket-alappillere', 'csoportos-jogaora-galamb-poz-abhyasa-kitarto-gyakorlas', 'kismamatorna-fitneszlabdaval-kovacs-olivia-kismama-trener' );
	foreach ( $new as $key ) {
		$m = $imgs[ $key ] ?? array();
		ok( ! empty( $m ), 'the theme has the photo: ' . $key );
		if ( ! $m ) {
			continue;
		}
		$big   = @getimagesize( $dir . oy_image_file( $key ) . '-1200.jpg' );
		$small = @getimagesize( $dir . oy_image_file( $key ) . '-600.jpg' );
		ok( $big && 1200 === $big[0] && (int) $m['h'] === $big[1] && 1200 === (int) $m['w'], '… sharp: the big file 1200 px wide, the size images.json says: ' . $key );
		ok( $small && 600 === $small[0], '… and the small one: ' . $key );
		ok( $key === ( $m['hu']['file'] ?? '' ) && preg_match( '/^[a-z0-9]+(-[a-z0-9]+){3,}$/', $key ), '… its file name is words people search („a képek fáljneveit mindenképp seozd”): ' . $key );
		ok( mb_strlen( (string) $m['hu']['alt'] ) > 50 && mb_strlen( (string) $m['alt'] ) > 40 && preg_match( '/Kovács Olívia|karácsony|jóga/u', (string) $m['hu']['alt'] ), '… a Hungarian alt text that says what is on it, with the words of the article: ' . $key );
		$times = 'kismamatorna-fitneszlabdaval-kovacs-olivia-kismama-trener' === $key ? 2 : 1; // the sharp copy of a photo the site had: where that one was (the class page, the article)
		ok( $times === substr_count( $raw, '"' . $key . '"' ) + substr_count( $raw, 'photo=\"' . $key . '\"' ), '… used only in its article, not elsewhere on the site („Használj már újakat”): ' . $key );
		ok( ! str_contains( $key, 'koredzes' ), '… not a circuit-training one („köredzésesek ne legyenek ezeknél”): ' . $key );
	}
	$mob = $data['posts']['mi-az-a-mobility-edzes'];
	preg_match_all( '/\[oy_figure photo="([a-z0-9-]+)"/', $mob['content'], $f );
	eq( 'kovacs-olivia-cernafuzes-vallcsavaras-mobility-edzes', $mob['photo'], 'mobility: the new cover, thread-the-needle, a move from the article („legyen a c”)' );
	ok( ! isset( $imgs['kovacs-olivia-kitores-naplementeben-mobility-edzes'] ) && ! file_exists( $dir . 'kovacs-olivia-kitores-naplementeben-mobility-edzes-1200.jpg' ), '… the sunset lunge that was there first is not left in the theme unused' );
	eq( array( 'kovacs-olivia-magas-kitores-felemelt-karokkal-mobility-edzes' ), $f[1], '… in the text only a new photo; the ones the site has elsewhere (the blurry group one among them) are out' );
	eq( 'kovacs-olivia-tengerparton-naplementekor-karacsony', $data['posts']['karacsony-palmafak-kozott']['photo'], 'Christmas: the beach at sunset on top' );
	ok( str_contains( $data['posts']['karacsony-palmafak-kozott']['content'], "<p>Nyilván egy pillanatig se panaszkodunk :D</p>\n[oy_figure photo=\"karacsonyi-fenyekkel-diszitett-banyanfa\" class=\"oj-figure--wide\"]\n<h2>Milyennek kell lennie a karácsonynak?</h2>" ) && ! str_contains( $data['posts']['karacsony-palmafak-kozott']['content'], 'oj-float' ), '… the banyan tree in lights across the column after „Nyilván egy pillanatig se panaszkodunk” (beside the text it left a gap: „ez is most szarul néz ki”)' );
	eq( 'kismamatorna-fitneszlabdaval-kovacs-olivia-kismama-trener', $data['posts']['kismama-joga-es-kismamatorna']['photo'], 'pregnancy article: the ball photo sharp, 1200 px (the copy on the page was 500 px: „ezekre figyelj hogy ne legyen ilyen szar minőségű”)' );
	ok( 2 === substr_count( $raw, '"photo": "kismamatorna-fitneszlabdaval-kovacs-olivia-kismama-trener"' ) && ! str_contains( $raw, '"photo": "prenatal-ball-training"' ) && str_contains( (string) file_get_contents( get_template_directory() . '/template-parts/front-online.php' ), "oy_photo( 'kismamatorna-fitneszlabdaval-kovacs-olivia-kismama-trener'" ), '… on the class page and the front page too, the small one nowhere' );
	ok( str_contains( $data['posts']['abhyasa-es-vairagya']['content'], "Segítségükkel elérhető a mély meditációs állapot.</p>\n[oy_figure photo=\"abhyasa-es-vairagya-a-joga-ket-alappillere\" class=\"oj-figure--wide\"]\n<h2>Abhyasa:" ), 'abhyasa: the graphic in the article, across the column after the lead (beside the text it left a gap on a computer: „ez is itt nézzen ki jobban asztalin”)' );
	eq( 2 / 3, $imgs['abhyasa-es-vairagya-a-joga-ket-alappillere']['h'] / $imgs['abhyasa-es-vairagya-a-joga-ket-alappillere']['w'], '… drawn 3:2 like the wide frame, so none of its words is cut off' );
	ok( ! isset( $imgs['abhyasa-vairagya-a-joga-ket-alappillere'] ) && ! file_exists( $dir . 'abhyasa-vairagya-a-joga-ket-alappillere-1200.jpg' ), '… the tall one is not left in the theme' );
	eq( 'csoportos-jogaora-galamb-poz-abhyasa-kitarto-gyakorlas', $data['posts']['abhyasa-es-vairagya']['photo'], 'abhyasa: on top a photo from a group class, from her group-classes folder („az E legyen”)' );
	ok( ! str_contains( $raw, 'online-joga-csoportos-magan-jogaora-elo-kovacs-olivia-kitores' ), 'pregnancy article: the blurry living-room photo is out („ilyenek ne legyenek már”)' );
	ok( '50% 88%' === $imgs['olivia-mandala-lunge']['pos'] && '50% 55%' === $imgs['olivia-mandala-lunge']['pos_prev'], 'the mandala photo: the focus lower, on her, not the wall above' );
	// the browser takes the big file for a photo across the column
	$prev_ed = get_option( 'oy_edition' );
	update_option( 'oy_edition', 'hu-online' );
	ok( str_contains( oy_figure( 'journal-05', 'oj-figure--wide' ), 'sizes="(min-width: 960px) 820px, 94vw"' ), 'a wide photo asks for the big file (it said 300px, so the browser took the small one and it was blurry)' );
	ok( str_contains( oy_figure( 'journal-05', 'oj-float' ), 'sizes="(min-width: 960px) 520px, 92vw"' ) && str_contains( oy_figure( 'journal-05' ), 'sizes="(min-width: 960px) 520px, 92vw"' ), '… one beside the text for its real width (42% of the column)' );
	$g = oy_figure( 'abhyasa-es-vairagya-a-joga-ket-alappillere', 'oj-figure--wide' );
	ok( str_contains( $g, 'abhyasa-es-vairagya-a-joga-ket-alappillere-1200.jpg' ) && str_contains( $g, 'alt="Abhyasa és vairagya, a jóga két alappillére' ) && str_contains( $g, 'class="oj-figure oj-figure--wide"' ), '… the graphic with its file name and alt text' );
	// the live articles, as the theme put them up on 29 December
	$park = array();
	foreach ( array_keys( OY_1229B_EDITS ) as $slug ) {
		$old = get_page_by_path( $slug, OBJECT, 'post' );
		if ( $old ) {
			$park[ $old->ID ] = $old->post_name;
			wp_update_post( array( 'ID' => $old->ID, 'post_name' => $slug . '-park-1229b' ) );
		}
	}
	$posts = array();
	foreach ( OY_1229B_EDITS as $slug => $edit ) {
		$as_up = array( // as they went up on 29 December: the graphic and the tree beside the text
			'abhyasa-es-vairagya'       => "<p>Bevezető.</p>\n<h2>Abhyasa: folyamatos, kitartó gyakorlás</h2>\n[oy_figure photo=\"abhyasa-vairagya-a-joga-ket-alappillere\" class=\"oj-float\"]\n<p>Szöveg.</p>\n<h2>Vairagya</h2>",
			'karacsony-palmafak-kozott' => "<p>Nyilván egy pillanatig se panaszkodunk :D</p>\n<h2>Milyennek kell lennie a karácsonynak?</h2>\n[oy_figure photo=\"karacsonyi-fenyekkel-diszitett-banyanfa\" class=\"oj-float\"]\n<p>Viszont…</p>",
		);
		$text  = $as_up[ $slug ] ?? "<p>Eleje.</p>\n" . implode( "<p>Közben.</p>\n", array_keys( $edit['swap'] ) ) . "\n<p>Vége.</p>";
		$posts[ $slug ] = wp_insert_post( wp_slash( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => $slug, 'post_name' => $slug, 'post_excerpt' => $edit['lead'][0] ?? 'Saját bevezető.', 'post_content' => $text ) ) );
		ok( 0 === count( array_filter( $edit['swap'], fn( $n, $o ) => '' !== $n && ! str_contains( $data['posts'][ $slug ]['content'], $n ), ARRAY_FILTER_USE_BOTH ) ) && 0 === count( array_filter( $edit['swap'], fn( $n, $o ) => '' === $n && str_contains( $data['posts'][ $slug ]['content'], $o ), ARRAY_FILTER_USE_BOTH ) ), '… the change is the same as in the content for a new site: ' . $slug );
	}
	$was  = self_test_photo( 'kovacs-olivia-kitores-naplementeben-1229c.jpg', 600, 900 );
	update_post_meta( $was, 'oy_key', 'kovacs-olivia-kitores-naplementeben-mobility-edzes' ); // the one that went up first, live
	set_post_thumbnail( $posts['mi-az-a-mobility-edzes'], $was );
	$hers = self_test_photo( 'olivia-sajat-karacsony-1229b.jpg', 600, 900 );
	set_post_thumbnail( $posts['karacsony-palmafak-kozott'], $hers );
	$man  = self_test_photo( 'kovacs-olivia-kitores-holdsarlo-poz-mandala-1229b.jpg', 600, 900 );
	update_post_meta( $man, 'oy_key', 'olivia-mandala-lunge' );
	update_post_meta( $man, 'oy_pos', '50% 55%' );
	set_post_thumbnail( $posts['abhyasa-es-vairagya'], $man ); // as live: the mandala photo the theme put there
	$ball = self_test_photo( 'kismamatorna-fitneszlabda-kovacs-olivia-1229d.jpg', 500, 750 );
	update_post_meta( $ball, 'oy_key', 'prenatal-ball-training' );
	set_post_thumbnail( $posts['kismama-joga-es-kismamatorna'], $ball ); // as live: the 500 px one
	$man2 = self_test_photo( 'kovacs-olivia-mandala-sajat-1229b.jpg', 600, 900 );
	update_post_meta( $man2, 'oy_key', 'olivia-mandala-lunge' );
	update_post_meta( $man2, 'oy_pos', '30% 20%' );
	delete_option( 'oy_article_photos_1229b_rev' );
	$log  = oy_migrate_article_photos_1229b();
	$c    = fn( $slug ) => (string) get_post_field( 'post_content', $posts[ $slug ] );
	preg_match_all( '/\[oy_figure photo="([a-z0-9-]+)"/', $c( 'mi-az-a-mobility-edzes' ), $mf );
	eq( array( 'kovacs-olivia-magas-kitores-felemelt-karokkal-mobility-edzes' ), $mf[1], 'live mobility article: the new photo in the text, the old four out' );
	$cover = (int) get_post_thumbnail_id( $posts['mi-az-a-mobility-edzes'] );
	ok( 'kovacs-olivia-cernafuzes-vallcsavaras-mobility-edzes' === get_post_meta( $cover, 'oy_key', true ) && str_contains( (string) get_attached_file( $cover ), 'kovacs-olivia-cernafuzes-vallcsavaras-mobility-edzes' ) && str_contains( (string) get_post_meta( $cover, '_wp_attachment_image_alt', true ), 'cérnafűzés' ), '… its cover: thread-the-needle in place of the sunset lunge that went up first („legyen a c”), in the media library with its search name and alt text' );
	ok( str_contains( $c( 'mi-az-a-mobility-edzes' ), '<div class="oj-formula"><p><span class="oj-formula__label">Röviden:</span> <b class="oj-formula__sum">mobilitás</b>' ) && ! str_contains( $c( 'mi-az-a-mobility-edzes' ), '<p>Röviden: mobilitás' ), '… its summary as a formula („ez legyen szebben kiemelve”)' );
	ok( str_contains( $c( 'mi-az-a-mobility-edzes' ), '<div class="oj-example"><p class="oj-example__label">Egy példa</p><div class="oj-example__pair"><p><b>Hajlékonyság</b>Ülve, kézzel a mellkasodhoz húzod a térded.</p><p><b>Mobilitás</b>Állva, kéz nélkül ugyanolyan magasra emeled, és ott is tartod.</p></div>' ) && ! str_contains( $c( 'mi-az-a-mobility-edzes' ), '<p>Egy példa: ha ülve' ), '… its example in a box of its own, two cards side by side („a példa is legyen kicsit másképp kiemelve”)' );
	ok( str_contains( (string) get_post_field( 'post_excerpt', $posts['kismama-joga-es-kismamatorna'] ), "várandósan?\nEgy pre- és postnatális tréner tanácsai." ) && 'Saját bevezető.' === get_post_field( 'post_excerpt', $posts['abhyasa-es-vairagya'] ), 'pregnancy article: the trainer\'s line on its own in the lead; another lead stays' );
	eq( $hers, (int) get_post_thumbnail_id( $posts['karacsony-palmafak-kozott'] ), 'a cover she chose herself stays' );
	$abh = (int) get_post_thumbnail_id( $posts['abhyasa-es-vairagya'] );
	ok( 'csoportos-jogaora-galamb-poz-abhyasa-kitarto-gyakorlas' === get_post_meta( $abh, 'oy_key', true ) && str_contains( (string) get_post_meta( $abh, '_wp_attachment_image_alt', true ), 'Csoportos jógaóra' ), 'abhyasa: the group-class photo on top, with its search name and alt text in place of the mandala photo the theme put there' );
	ok( "<p>Nyilván egy pillanatig se panaszkodunk :D</p>\n[oy_figure photo=\"karacsonyi-fenyekkel-diszitett-banyanfa\" class=\"oj-figure--wide\"]\n<h2>Milyennek kell lennie a karácsonynak?</h2>\n<p>Viszont…</p>" === $c( 'karacsony-palmafak-kozott' ), 'the banyan tree across the column before the heading, the one beside the text out' );
	ok( 1 === substr_count( $c( 'abhyasa-es-vairagya' ), '[oy_figure photo="abhyasa-es-vairagya-a-joga-ket-alappillere" class="oj-figure--wide"]' ) && ! str_contains( $c( 'abhyasa-es-vairagya' ), 'oj-float' ), '… the abhyasa graphic too' );
	$kis = (int) get_post_thumbnail_id( $posts['kismama-joga-es-kismamatorna'] );
	ok( 'kismamatorna-fitneszlabdaval-kovacs-olivia-kismama-trener' === get_post_meta( $kis, 'oy_key', true ) && 1200 === (int) ( wp_get_attachment_metadata( $kis )['width'] ?? 0 ), 'pregnancy article: the sharp ball photo on top, 1200 px, in place of the small one the theme put there' );
	ok( ! str_contains( $c( 'kismama-joga-es-kismamatorna' ), 'online-joga-csoportos-magan-jogaora-elo-kovacs-olivia-kitores' ) && str_contains( $c( 'kismama-joga-es-kismamatorna' ), '<p>Vége.</p>' ), 'the blurry one out of the pregnancy article, the text stays' );
	ok( '50% 88%' === get_post_meta( $man, 'oy_pos', true ) && '30% 20%' === get_post_meta( $man2, 'oy_pos', true ), 'the mandala photo\'s focus lower; one she set herself stays' );
	ok( array() !== $log && array() === oy_migrate_article_photos_1229b(), '… once' );
	$kfoc = self_test_photo( 'kismamatorna-fitneszlabdaval-1229e.jpg', 600, 900 ); // the ball photo as it went up in 3.12.120
	update_post_meta( $kfoc, 'oy_key', 'kismamatorna-fitneszlabdaval-kovacs-olivia-kismama-trener' );
	update_post_meta( $kfoc, 'oy_pos', '50% 62%' );
	delete_option( 'oy_article_photos_1229b_rev' );
	oy_migrate_article_photos_1229b();
	ok( '50% 40%' === get_post_meta( $kfoc, 'oy_pos', true ) && '50% 40%' === get_post_meta( $kis, 'oy_pos', true ), 'the ball photo\'s focus higher, so on a phone the wave does not cover her head („Ezt javitsd”)' );
	wp_update_post( array( 'ID' => $posts['abhyasa-es-vairagya'], 'post_content' => "<p>Bevezető.</p>\n<h2>Abhyasa: folyamatos, kitartó gyakorlás</h2>\n<p>Szöveg.</p>" ) );
	delete_option( 'oy_article_photos_1229b_rev' );
	oy_migrate_article_photos_1229b();
	eq( "<p>Bevezető.</p>\n[oy_figure photo=\"abhyasa-es-vairagya-a-joga-ket-alappillere\" class=\"oj-figure--wide\"]\n<h2>Abhyasa: folyamatos, kitartó gyakorlás</h2>\n<p>Szöveg.</p>", $c( 'abhyasa-es-vairagya' ), '… an abhyasa article without the graphic yet gets the wide one, once' );
	delete_option( 'oy_article_photos_1229b_rev' );
	oy_migrate_article_photos_1229b();
	ok( 1 === substr_count( $c( 'karacsony-palmafak-kozott' ), 'karacsonyi-fenyekkel-diszitett-banyanfa' ) && 1 === substr_count( $c( 'abhyasa-es-vairagya' ), '[oy_figure' ) && 1 === substr_count( $c( 'mi-az-a-mobility-edzes' ), '[oy_figure' ), '… run again, nothing goes in twice' );
	wp_update_post( array( 'ID' => $posts['mi-az-a-mobility-edzes'], 'post_content' => "<p>Eleje.</p>\n[oy_figure photo=\"kovacs-olivia-magas-kitores-otthon-mobilizacio\" class=\"oj-figure--wide\"]\n<p>Vége.</p>" ) );
	delete_option( 'oy_article_photos_1229b_rev' );
	oy_migrate_article_photos_1229b();
	eq( "<p>Eleje.</p>\n[oy_figure photo=\"kovacs-olivia-magas-kitores-felemelt-karokkal-mobility-edzes\" class=\"oj-figure--wide oj-figure--square\"]\n<p>Vége.</p>", $c( 'mi-az-a-mobility-edzes' ), 'the lunge as it went up: the closer crop under its new name, so no phone shows the old one from its cache („közelíts rám jobban és középen legyek”)' );
	$try_in = "<p>Eleje.</p>\n<h2>Három gyakorlat, amit már ma kipróbálhatsz</h2>\n<p>Csak ha jól esik:</p>\n<ol>\n<li>Egy.</li>\n<li>Kettő.</li>\n</ol>\n<p>Utána.</p>";
	wp_update_post( array( 'ID' => $posts['kismama-joga-es-kismamatorna'], 'post_content' => $try_in ) );
	delete_option( 'oy_article_photos_1229b_rev' );
	oy_migrate_article_photos_1229b();
	delete_option( 'oy_article_photos_1229b_rev' );
	oy_migrate_article_photos_1229b();
	eq( "<p>Eleje.</p>\n<div class=\"oj-try\">\n<h2>Három gyakorlat, amit már ma kipróbálhatsz</h2>\n<p>Csak ha jól esik:</p>\n<ol>\n<li>Egy.</li>\n<li>Kettő.</li>\n</ol>\n</div>\n<p>Utána.</p>", $c( 'kismama-joga-es-kismamatorna' ), 'live: the exercises in their box, her words as they are, once („Ezt az egészet kiemelheted egy boxba”)' );
	$sq = oy_images()['kovacs-olivia-magas-kitores-felemelt-karokkal-mobility-edzes'] ?? array();
	ok( 1200 === ( $sq['w'] ?? 0 ) && 1200 === ( $sq['h'] ?? 0 ) && '50% 50%' === ( $sq['pos'] ?? '' ) && ! isset( oy_images()['kovacs-olivia-magas-kitores-otthon-mobilizacio'] ) && ! file_exists( get_template_directory() . '/assets/img/kovacs-olivia-magas-kitores-otthon-mobilizacio-1200.jpg' ), '… square, her in the middle; the wide one with the room not left in the theme' );
	$ocss = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $ocss, '.entry .oj-figure--wide.oj-figure--square .frame { aspect-ratio: 1 / 1; }' ) && str_contains( $ocss, '.entry .oj-figure--wide.oj-figure--square { max-width: 640px; margin-left: auto; margin-right: auto; }' ), '… in a square frame, whole (the wide frame is 3:2 and would cut off her hands and feet), on a computer 640 px in the middle' );
	ok( str_contains( oy_figure( 'kovacs-olivia-magas-kitores-felemelt-karokkal-mobility-edzes', 'oj-figure--wide oj-figure--square' ), 'class="oj-figure oj-figure--wide oj-figure--square"' ), '… the shortcode keeps both classes' );
	update_option( 'oy_edition', 'fort-myers' );
	delete_option( 'oy_article_photos_1229b_rev' );
	eq( array(), oy_migrate_article_photos_1229b(), 'not on the Fort Myers site' );
	foreach ( $posts as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( array( $was, $hers, $man, $man2, $cover, $abh, $ball, $kis, $kfoc ) as $id ) {
		wp_delete_attachment( $id, true );
	}
	foreach ( $park as $id => $name ) {
		wp_update_post( array( 'ID' => $id, 'post_name' => $name ) );
	}
	update_option( 'oy_edition', $prev_ed );
	update_option( 'oy_article_photos_1229b_rev', '2026-12-29h' );
	ok( str_contains( (string) file_get_contents( dirname( __DIR__, 2 ) . '/hpv/hpv.php' ), '$log = array_merge( $log, oy_migrate_article_photos_1229b() );' ), 'it runs with the update (hpv.php)' );
} );

test( 'Írások: the newest articles first, the eight limbs in a fold; the mobility summary and the pregnancy lead set off (chat, 29 December 2026)', function () {
	$prev_ed = get_option( 'oy_edition' );
	update_option( 'oy_edition', 'hu-online' );
	$mk = fn( $id ) => (object) array( 'ID' => $id );
	$all   = array( $mk( 1 ), $mk( 2 ), $mk( 3 ), $mk( 4 ) ); // newest first, as the query gives them
	$limbs = array( $mk( 3 ), $mk( 2 ) );
	$l     = oy_journal_lists( $all, $limbs );
	eq( array( 1, 4 ), wp_list_pluck( $l['fresh'], 'ID' ), 'online: the newest articles on top, without the eight limbs' );
	eq( array( 3, 2 ), wp_list_pluck( $l['limbs'], 'ID' ), '… the eight limbs in their own order, for the fold' );
	eq( array( 1, 2, 3, 4 ), wp_list_pluck( oy_journal_lists( $all, array() )['fresh'], 'ID' ), '… on a later page (no fold) every article' );
	$home = (string) file_get_contents( get_template_directory() . '/home.php' );
	$fold = strpos( $home, '<details class="oj-limbs oj-limbs--fold"' );
	ok( false !== $fold && $fold < strpos( $home, "esc_html_e( 'Latest articles'" ) && ! preg_match( '/<details[^>]*\sopen/', $home ), 'the page: the eight limbs on top as one closed fold, then „Friss írások” („így kerülhet felülre”)' );
	ok( str_contains( $home, 'id="<?php echo esc_attr( OY_LIMBS_CATEGORY ); ?>"' ) && str_contains( (string) file_get_contents( get_template_directory() . '/assets/site.js' ), "if (el && el.tagName === 'DETAILS') el.open = true;" ), '… a link to the eight limbs (under each limb article) opens the fold' );
	ok( str_contains( $home, "<section class=\"oj-limbs\"" ) && str_contains( $home, "esc_html_e( 'All articles'" ), '… the other sites as before (the eight limbs on top, then every article)' );
	update_option( 'oy_edition', 'fort-myers' );
	eq( array( 1, 2, 3, 4 ), wp_list_pluck( oy_journal_lists( $all, $limbs )['fresh'], 'ID' ), '… there the list below is every article' );
	update_option( 'oy_edition', 'hu-online' );
	$po = (string) file_get_contents( get_template_directory() . '/languages/hu_HU.po' );
	ok( str_contains( $po, "msgid \"Latest articles\"\nmsgstr \"Friss írások\"" ) && str_contains( $po, "msgid \"%d articles\"\nmsgstr \"%d írás\"" ), '… in Hungarian: „Friss írások”, „8 írás”' );
	$css = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $css, '.oj-limbs--fold > summary { display: flex;' ) && str_contains( $css, '.oj-limbs--fold[open] .oj-fold__icon { transform: rotate(45deg);' ), '… the fold\'s styles: its title as the button, the round plus' );
	ok( str_contains( $css, '.oj-limbs--fold { margin: 0 0 -1rem;' ) && str_contains( $css, '.layout > .oj-all-title { margin-bottom: -2rem; }' ), '… no big gaps: 40px from the fold to the title, 24px to the cards (the page\'s grid gap is 56px)' );
	// the example in a box of its own
	$mob = (string) ( json_decode( (string) file_get_contents( oy_content_file( 'hu-online' ) ), true )['posts']['mi-az-a-mobility-edzes']['content'] ?? '' );
	ok( str_contains( $mob, '<p class="oj-example__label">Egy példa</p>' ) && ! str_contains( $mob, '<p>Egy példa:' ), 'mobility: the example in a box, two cards side by side („a példa is legyen kicsit másképp kiemelve”)' );
	eq( 'Egy példa Hajlékonyság Ülve, kézzel a mellkasodhoz húzod a térded. Mobilitás Állva, kéz nélkül ugyanolyan magasra emeled, és ott is tartod. A kettő között sokszor meglepően nagy a különbség, és a mobility edzés pont ezt a rést szűkíti.', trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( str_replace( array( '</p>', '</b>' ), array( '</p> ', '</b> ' ), (string) strstr( (string) strstr( $mob, '<div class="oj-example">' ), '<div class="oj-formula">', true ) ) ) ) ), '… the same words, her sentence in two halves' );
	ok( str_contains( $css, '.entry .oj-example__pair { display: grid; grid-template-columns: 1fr 1fr;' ) && str_contains( $css, '@media (max-width: 599px) { .entry .oj-example__pair { grid-template-columns: 1fr;' ), '… side by side on a computer, under each other on a phone' );
	// „Tudtad?” notes with a playful sticker out of the corner
	ok( str_contains( $css, '.entry .oj-note::before, .entry .oj-note::after { content: ""; position: absolute; left: auto; top: -26px; right: 20px;' ) && 14 === preg_match_all( '/--ico: url\("data:image\/svg\+xml,/', $css ) && str_contains( $css, '.entry .oj-note:nth-of-type(4n) {' ), '„Tudtad?”: a playful sticker hangs out of the top corner, four different ones in turn („bohókás ikonokkal … lógjon ki a keretből”)' );
	ok( str_contains( $css, 'padding: 2.15rem 1.75rem 1.6rem;' ) && str_contains( $css, '.entry .oj-note { margin-top: 2.4rem; padding: 1.95rem 1.2rem 1.3rem; }' ), '… the text below it, never under it; the old dot\'s indent gone, so the text is wider on a phone' );
	ok( str_contains( $css, '-webkit-mask: var(--ico) center / 34px no-repeat; mask: var(--ico) center / 34px no-repeat;' ) && str_contains( $css, '@media (prefers-reduced-motion: reduce) { .entry .oj-note::before, .entry .oj-note::after { transition: none; } }' ), '… the icon in the look\'s colours (a mask), no motion for those who turn it off' );
	// each „Tudtad?” sticker a drawing of what the note says
	$notes = array();
	foreach ( array( 'mi-az-a-mobility-edzes', 'kismama-joga-es-kismamatorna' ) as $slug ) {
		preg_match_all( '~<div class="oj-note[^"]*">.*?</div>~su', (string) ( json_decode( (string) file_get_contents( oy_content_file( 'hu-online' ) ), true )['posts'][ $slug ]['content'] ?? '' ), $nm );
		$notes = array_merge( $notes, $nm[0] );
	}
	$got = array();
	foreach ( $notes as $n ) {
		preg_match( '/oj-note--i-([a-z]+)/', oy_note_icons( $n ), $im );
		$got[] = $im[1] ?? '';
	}
	eq( array( 'ketchup', 'child', 'ruler', 'brain', 'bubbles', 'music', 'scale', 'relax', 'piston', 'lungs' ), $got, '„Tudtad?”: each sticker a drawing of what the note says – the ketchup bottle, the squatting toddler, the height in the morning, the brain, the bubbles, the music the baby hears, the balance, relaxin, the piston, the lungs („kapcsolódjon a mondanivalóhoz, pl. ketchupos flakon”)' );
	foreach ( array_keys( OY_NOTE_ICONS ) as $icon ) {
		ok( str_contains( $css, '.entry .oj-note.oj-note--i-' . $icon . ' { --ico: url("data:image/svg+xml,' ), '… its drawing: ' . $icon );
	}
	eq( '<div class="oj-note oj-note--sun oj-note--i-ketchup"><p><strong class="oj-note__tag">Tudtad?</strong> Olyan, mint a&nbsp;ketchup.</p></div>', oy_note_icons( '<div class="oj-note oj-note--sun"><p><strong>Tudtad?</strong> Olyan, mint a&nbsp;ketchup.</p></div>' ), '… the yellow ones too, whatever the spaces' );
	eq( '<div class="oj-note"><p><strong class="oj-note__tag">Tudtad?</strong> Valami más.</p></div>', oy_note_icons( '<div class="oj-note"><p><strong>Tudtad?</strong> Valami más.</p></div>' ), '„Tudtad?” a label of its own, like „Egy példa”, also where no drawing fits („a Tudtad feliratokat az Egy példához hasonlóan még emeld ki kicsit”)' );
	$easy = '<div class="oj-note"><p><strong>Ilyen egyszerű:</strong> lehet, hogy csak 5 perced van.</p></div>';
	eq( $easy, oy_note_icons( $easy ), '… a bold opening that runs on in its sentence („Ilyen egyszerű:”) stays as it is' );
	ok( str_contains( $css, '.entry .oj-note .oj-note__tag { display: table; margin: 0 0 .85rem; padding: .34rem .85rem; border-radius: 999px; background: var(--st); color: var(--ic);' ) && str_contains( $css, '.entry .oj-example > .oj-example__label { display: inline-block; margin: 0 0 1rem; padding: .34rem .85rem; border-radius: 999px;' ), '… the same pill as „Egy példa”, in its sticker\'s colours, on a line of its own' );
	$plain = '<div class="oj-note"><p>Ilyen egyszerű: lehet, hogy csak 5 perced van.</p></div>';
	eq( $plain, oy_note_icons( $plain ), '… a note about something else keeps a playful one, as before' );
	ok( 20 === has_filter( 'the_content', 'oy_note_icons' ), '… on every article' );
	ok( str_contains( $css, '.entry ol:not([class]) li::before, .prose ol li::before { content: counter(o); }' ), 'a numbered list: 1, 2, 3, no leading zero on this site („ne 01, 02 legyenek, hanem simán 1, 2 … ehhez az oldalhoz mindig”)' );
	// the three moves / exercises in a box, in both articles
	$all = json_decode( (string) file_get_contents( oy_content_file( 'hu-online' ) ), true )['posts'];
	foreach ( array( 'mi-az-a-mobility-edzes' => 'mozdulat', 'kismama-joga-es-kismamatorna' => 'gyakorlat' ) as $slug => $word ) {
		ok( 1 === preg_match( '~<div class="oj-try">\n<h2>Három ' . $word . ', amit már ma kipróbálhatsz</h2>\n<p>[^<]+</p>\n<ol>.*?</ol>\n</div>~su', $all[ $slug ]['content'] ), '„Három ' . $word . ', amit már ma kipróbálhatsz”: the title, its line and the list in one box („Ezt az egészet kiemelheted egy boxba … meg a másik cikknél is”): ' . $slug );
	}
	ok( str_contains( $css, '.entry .oj-try { clear: both;' ) && str_contains( $css, 'background: var(--sage-soft); }' ) && str_contains( $css, '.entry .oj-try > h2 { margin: 0 0 .8rem;' ), '… its style: a soft green box, the title inside it' );
	$wp = (string) file_get_contents( get_template_directory() . '/assets/wp.css' );
	ok( str_contains( $wp, '.entry ol:not([class]) li::before { content: "0" counter(o); position: absolute; left: 0; top: 0; font-family: var(--f-display); color: var(--orchid); font-size: 1.6rem; line-height: 1.75rem; }' ), 'a numbered list: the number on the first line of its text („Nincsenek a szamok egy sorban a szoveggel”)' );
	ok( str_contains( $wp, '.single-post .entry a:not([class]) { color: var(--orchid-dark); font-weight: 600; text-decoration: underline;' ) && str_contains( $wp, '.single-post .entry a:not([class]):hover { color: var(--orchid);' ), 'a link in an article in its own colour, underlined („legyenek más színűek, hogy egyértelmű legyen, hogy kattintható”); buttons (with a class) as they are' );
	foreach ( array( 'online-sand', 'online-earth' ) as $look ) {
		ok( str_contains( (string) file_get_contents( get_template_directory() . "/assets/looks/$look.css" ), '.entry .oj-example__pair' ), "… in the $look look too" );
	}
	ok( str_contains( (string) file_get_contents( get_template_directory() . '/assets/online.min.css' ), '.oj-example__pair' ) && str_contains( (string) file_get_contents( get_template_directory() . '/assets/wp.min.css' ), '.single-post .entry a:not([class])' ), '… and in the minified files the site loads' );
	// the mobility summary as a formula
	$data = json_decode( (string) file_get_contents( oy_content_file( 'hu-online' ) ), true );
	$mob  = $data['posts']['mi-az-a-mobility-edzes']['content'];
	ok( str_contains( $mob, '<div class="oj-formula"><p><span class="oj-formula__label">Röviden:</span> <b class="oj-formula__sum">mobilitás</b> <span class="oj-formula__op">=</span> <span class="oj-formula__term">hajlékonyság</span> <span class="oj-formula__op">+</span> <span class="oj-formula__term">erő</span> <span class="oj-formula__op">+</span> <span class="oj-formula__term">kontroll</span></p></div>' ) && ! str_contains( $mob, '<p>Röviden:' ), 'mobility: „Röviden: mobilitás = hajlékonyság + erő + kontroll” set off, each part a chip („ez legyen szebben kiemelve”)' );
	eq( 'Röviden: mobilitás = hajlékonyság + erő + kontroll', trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( '<div class="oj-formula"><p><span class="oj-formula__label">Röviden:</span> <b class="oj-formula__sum">mobilitás</b> <span class="oj-formula__op">=</span> <span class="oj-formula__term">hajlékonyság</span> <span class="oj-formula__op">+</span> <span class="oj-formula__term">erő</span> <span class="oj-formula__op">+</span> <span class="oj-formula__term">kontroll</span></p></div>' ) ) ), '… as text (search, a screen reader) the same sentence' );
	ok( str_contains( $css, '.entry .oj-formula p { display: flex;' ) && str_contains( $css, '.oj-formula__term { padding:' ), '… its styles' );
	ok( str_contains( $css, '.entry .oj-formula p > .oj-formula__sum + .oj-formula__op { order: 2; }' ) && str_contains( $css, '.entry .oj-formula p::after { content: ""; order: 3; flex-basis: 100%; height: 0;' ), '… on a phone MOBILITÁS = on its line, the three parts together on the next („Ezek telon legyenek uj sorban es a 3 egy sorban”)' );
	// the pregnancy article's lead: the trainer's line on its own
	$lead = $data['posts']['kismama-joga-es-kismamatorna']['excerpt'];
	ok( str_ends_with( $lead, "várandósan?\nEgy pre- és postnatális tréner tanácsai." ), 'pregnancy article: „Egy pre- és postnatális tréner tanácsai.” on a line of its own („új sorban”)' );
	$h = oy_page_head( 'Cím', $lead, array(), 'p1' );
	ok( str_contains( $h, 'várandósan?<span class="lead__tag">Egy pre- és postnatális tréner tanácsai.</span></p>' ), '… set off under the lead in the article\'s head' );
	ok( str_contains( oy_page_head( 'Cím', 'Egy sor, mint eddig.', array(), 'p2' ), '<p class="lead">Egy sor, mint eddig.</p>' ), '… a lead of one line as before' );
	ok( str_contains( $css, '.page-head .lead__tag { display: table;' ), '… its style' );
	ok( mb_strlen( $data['posts']['kismama-joga-es-kismamatorna']['seo_desc'] ) <= 158, '… its search description is its own, untouched' );
	update_option( 'oy_edition', $prev_ed );
} );

test( 'Account: one count of the classes on the passes online, „2 alkalom maradt” on a pass, the passes to buy grouped, the relaxation card inside its box (chat, 30 December 2026)', function () {
	global $wpdb;
	$uid = wp_insert_user( array( 'user_login' => 'passszam-1230', 'user_pass' => wp_generate_password(), 'user_email' => 'passszam-1230@example.test', 'first_name' => 'Lilla' ) );
	$pid = OYS_Passes::grant( $uid, array( 'name' => '5 alkalmas bérlet', 'kind' => 'online', 'credits' => 5 ) );
	$wpdb->update( OYS_Install::table( 'passes' ), array( 'credits_left' => 2 ), array( 'id' => $pid ) );
	$prev = get_option( 'oys_settings' );
	$set  = is_array( $prev ) ? $prev : array();
	$was  = get_current_user_id();
	wp_set_current_user( $uid );
	$_GET['tab'] = 'passes';
	$set['online_only'] = 1;
	update_option( 'oys_settings', $set );
	$html = OYS_Frontend::sc_account();
	preg_match_all( '~<div class="oys-stat oys-stat--lilac"><dt>[^<]*</dt><dd>(\d+)</dd></div>~', $html, $st );
	eq( array( '2' ), $st[1], 'online: one count of the classes on the passes – 2, not „0” beside „Online classes: 2” („Igen”)' );
	ok( str_contains( $html, '<p class="oys-pass__count"><b>2</b> <span>' ) && 1 === preg_match( '~<p class="oys-pass__used">[^<]*3[^<]*5[^<]*</p>~u', $html ), 'the pass: „2 alkalom maradt”, under the bar „Felhasználva: 3 · összesen: 5” („A 2/5 pontosan mit takar? … Ez is legyen egyértelmű!”)' );
	$set['online_only'] = 0;
	update_option( 'oys_settings', $set );
	preg_match_all( '~<div class="oys-stat oys-stat--lilac">~', OYS_Frontend::sc_account(), $st2 );
	eq( 2, count( $st2[0] ), '… a site with studio classes keeps both counts' );
	update_option( 'oys_settings', $prev );
	// the passes to buy: the group ones, then the one-to-one ones by service
	$buy     = array_filter( OYS_Products::purchasable(), fn( $p ) => 'intro' !== ( $p['kind'] ?? '' ) );
	$private = array_filter( $buy, fn( $p ) => str_starts_with( (string) $p['kind'], 'private_' ) || str_starts_with( (string) $p['kind'], 'prenatal_' ) );
	ok( ! $buy || str_contains( $html, '<h3>' ) && ! str_contains( $html, 'oys-buy__tag' ), 'passes to buy: under group titles, no tag over each name any more' );
	if ( count( $buy ) > count( $private ) ) {
		ok( str_contains( $html, '<section class="oys-buy-group"><h4 class="oys-buy-group__title">' ), '… the group classes under their title' );
	}
	if ( $private ) {
		ok( str_contains( $html, '<section class="oys-buy-group oys-buy-group--private"><h4 class="oys-buy-group__title">' ), '… the one-to-one passes under theirs („csoportosíts csoportos és egyéni órára”)' );
		$services = array_unique( array_filter( array_map( fn( $p ) => (string) ( $p['service'] ?? '' ), $private ) ) );
		foreach ( $services as $sv ) {
			ok( str_contains( $html, '<h5 class="oys-buy-service__title">' . esc_html( OYS_Services::label( $sv ) ) . '</h5>' ), '… each service with its own title („az egyéni órán belül a szolgáltatásokra”): ' . $sv );
		}
	}
	$src = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/includes/class-frontend.php' );
	ok( str_contains( $src, "private static function is_private_product( array \$p )" ), '… one rule for which pass is one-to-one' );
	// the request form's class cards: one under the other on a phone, nothing runs out of the box
	$oys = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/assets/oys.css' );
	ok( str_contains( $oys, '.oys-topics__list { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); gap: .5rem; }' ) && str_contains( $oys, '.oys-topic { position: relative; display: flex; min-width: 0; }' ), 'the request form: the class cards one under the other on a phone, „Vezetett relaxáció és légzőgyakorlatok” inside its box („a relaxációt csináld meg mert így szarul néz ki”)' );
	ok( str_contains( (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/assets/oys.min.css' ), 'minmax(min(100%,14rem),1fr)' ) || str_contains( (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/assets/oys.min.css' ), 'minmax(min(100%, 14rem), 1fr)' ), '… in the minified file the site loads' );
	$css = (string) file_get_contents( get_template_directory() . '/assets/online.css' );
	ok( str_contains( $css, '.entry .oys-buy-group { padding: clamp(1rem, 3vw, 1.4rem); border-radius: 24px; background: var(--sun-soft); }' ) && str_contains( $css, '.entry .oys-buy-group--private { background: var(--sage-soft); }' ), '… on the online site two soft panels: group classes, one-to-one' );
	$po = (string) file_get_contents( WP_PLUGIN_DIR . '/olivia-studio/languages/olivia-studio-hu_HU.po' );
	ok( str_contains( $po, "msgid \"class left\"\nmsgid_plural \"classes left\"\nmsgstr[0] \"alkalom maradt\"\nmsgstr[1] \"alkalom maradt\"" ) && str_contains( $po, "msgid \"Used: %1\$d · in total: %2\$d\"\nmsgstr \"Felhasználva: %1\$d · összesen: %2\$d\"" ), '… in Hungarian: „2 alkalom maradt”, „Felhasználva: 3 · összesen: 5”' );
	unset( $_GET['tab'] );
	wp_set_current_user( $was );
	$wpdb->delete( OYS_Install::table( 'passes' ), array( 'id' => $pid ) );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $uid );
} );

test( 'Every booking to the studio by email, not only the payments (chat, 28 December 2026)', function () {
	$sent = array();
	$cap  = function ( $null, $atts ) use ( &$sent ) {
		$sent[] = $atts;
		return true;
	};
	$ours = function () use ( &$sent ) { // by reference: an arrow function would keep the empty list it saw first
		return array_values( array_filter( $sent, fn( $m ) => str_contains( (string) $m['subject'], 'New booking' ) ) );
	};
	$to   = (string) OYS_Settings::get( 'notify_email' );
	$was  = get_current_user_id();
	wp_set_current_user( 0 ); // the customer books (or the waiting list, the payment) – not the studio
	add_filter( 'pre_wp_mail', $cap, 10, 2 );
	try {
		$s = make_session( array( 'capacity' => 5 ) );
		$u = make_user( 'Kredit' );
		OYS_Passes::grant( $u, array( 'credits' => 3 ) );
		$b    = OYS_Bookings::book_with_credit( $u, $s, false );
		$mine = $ours();
		ok( ! is_wp_error( $b ) && 1 === count( $mine ) && in_array( $to, (array) $mine[0]['to'], true ), 'a booking with a pass credit she already had: one email to the studio („MINDEN bejelentkezésről küldj emailt oliviának”)' );
		$body = (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) ( $mine[0]['message'] ?? '' ) ), ENT_QUOTES, 'UTF-8' ) );
		ok( str_contains( (string) $mine[0]['subject'], 'Kredit' ) && str_contains( $body, 'Booked with: Pass · 2 classes left on it' ) && str_contains( $body, '4 places left' ), '… who, how (the pass and what is left of it), the places left' );
		$sent  = array();
		$admin = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 );
		wp_set_current_user( $admin );
		OYS_Bookings::book_manual( make_user( 'Kezi' ), OYS_Schedule::get( $s->id ), 'admin', false );
		wp_set_current_user( 0 );
		ok( $admin && array() === $ours(), '… not when the studio adds someone itself' );
		OYS_Email_Templates::save( 'studio_booking', array( 'enabled' => 0 ) );
		$sent = array();
		$u2   = make_user( 'Kikapcs' );
		OYS_Passes::grant( $u2, array( 'credits' => 1 ) );
		OYS_Bookings::book_with_credit( $u2, OYS_Schedule::get( $s->id ), false );
		ok( array() === $ours(), '… none when it is switched off (Studio → Emails)' );
	} finally {
		OYS_Email_Templates::save( 'studio_booking', array( 'enabled' => 1 ) );
		remove_filter( 'pre_wp_mail', $cap, 10 );
		wp_set_current_user( $was );
	}
	$st = OYS_Ops::status();
	ok( isset( $st['push']['devices'], $st['push']['vapid'] ) && is_array( $st['push']['people'] ), 'the status report says whose phones get the pushes (bookings, payments, cancellations)' );
	$t = OYS_Email_Templates::registry()['studio_booking'] ?? array();
	ok( 'studio' === ( $t['to'] ?? '' ) && empty( $t['off'] ), 'on by default, listed among the studio\'s emails' );
	ok( 2 === substr_count( (string) file_get_contents( OYS_DIR . 'includes/class-bookings.php' ), 'OYS_Emails::studio_booking(' ), 'both ways to a booking send it: booked straight away (pass, membership, free, the waiting list) and after a card payment' );
} );

$t = $GLOBALS['oys_t'];
echo "\n{$t['pass']} assertions passed, {$t['fail']} failed\n";
exit( $t['fail'] ? 1 : 0 );
