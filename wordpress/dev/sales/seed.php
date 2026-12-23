<?php
/**
 * Demo data for the sales brochure screenshots – ONLY for a throwaway local site (never live).
 * Made-up guests (example.com e-mails), bookings, passes, payments, messages and one finished live class with a
 * recording, a memo and a chat. Run from the WordPress folder: php …/dev/sales/seed.php <replay.mp4>
 * Prints the URLs the screenshot script needs (JSON).
 */
require getcwd() . '/wp-load.php';
if ( false === strpos( home_url(), '127.0.0.1' ) ) {
	fwrite( STDERR, "Local sites only.\n" );
	exit( 1 );
}
require_once get_template_directory() . '/inc/demo-import.php';
if ( ! get_option( 'oys_sales_seeded' ) ) {
	oy_switch_edition( 'hu-online' );
}
OYS_Settings::update( array( 'live_on' => 1, 'livekit_url' => 'wss://local-demo.invalid', 'livekit_api_key' => 'devkey', 'livekit_api_secret' => 'devsecret-devsecret-devsecret-123', 'live_record' => 'group', 'live_replay_days' => 7, 'live_summary' => 'auto' ) );

function sales_user( $login, $first, $last, $role = 'subscriber', $pass = '' ) {
	$u = get_user_by( 'login', $login );
	$id = $u ? $u->ID : wp_insert_user( array( 'user_login' => $login, 'user_email' => $login . '.demo@example.com', 'user_pass' => $pass ?: wp_generate_password(), 'first_name' => $first, 'last_name' => $last, 'display_name' => $last . ' ' . $first, 'role' => $role ) );
	if ( $pass ) {
		wp_set_password( $pass, $id );
	}
	update_user_meta( $id, 'locale', 'hu_HU' );
	return (int) $id;
}

$admin = sales_user( 'olivia', 'Olívia', 'Kovács', 'administrator', 'olivia-demo-123' );
update_user_meta( $admin, 'oys_hub_prefs', array( 'chat_name' => 'Olívia' ) );
wp_set_current_user( $admin );

$people = array(
	array( 'lilla', 'Lilla', 'Fehér', 'pass', 2 ),
	array( 'dora', 'Dóra', 'Balogh', 'pass', 1 ),
	array( 'petra', 'Petra', 'Szalai', 'card', 0 ),
	array( 'noemi', 'Noémi', 'Varga', 'pass', 0 ),
	array( 'anna', 'Anna', 'Kertész', 'card', 0 ),
	array( 'zsofi', 'Zsófia', 'Molnár', 'pass', 3 ),
	array( 'kata', 'Katalin', 'Németh', 'pass', 2 ),
	array( 'eszter', 'Eszter', 'Horváth', 'none', 0 ),
	array( 'balint', 'Bálint', 'Farkas', 'card', 0 ),
	array( 'julia', 'Júlia', 'Lakatos', 'pass', 1 ),
	array( 'reka', 'Réka', 'Simon', 'unpaid', 0 ),
);
$products = OYS_Products::all();
$pack     = null;
$dropin   = null;
foreach ( $products as $p ) {
	if ( ! $pack && in_array( $p['kind'], array( 'pack', 'online_pack' ), true ) && 5 === (int) $p['credits'] ) {
		$pack = $p;
	}
	if ( ! $dropin && in_array( $p['kind'], array( 'dropin', 'online_dropin' ), true ) ) {
		$dropin = $p;
	}
}
$ids = array();
$n   = 0;
foreach ( $people as $x ) {
	$id = sales_user( 'demo-' . $x[0], $x[1], $x[2], 'subscriber', 'demo-guest-123' );
	update_user_meta( $id, 'oys_phone', sprintf( '+36 30 000 %04d', 1201 + $n ) );
	update_user_meta( $id, 'oys_area', 'Budapest' );
	update_user_meta( $id, 'oys_marketing', '1' );
	update_user_meta( $id, 'oys_marketing_at', oys_now() );
	OYS_Customers::record_waiver( $id );
	$ids[ $x[0] ] = $id;
	$n++;
}
update_user_meta( $ids['kata'], 'oys_health_notes', 'Érzékeny derék – kímélő változatokat kér.' );

global $wpdb;
$seeded = get_option( 'oys_sales_seeded' );
if ( ! $seeded ) {
	// payments: passes bought by card, drop-ins, one not paid yet
	$i = 0;
	foreach ( $people as $x ) {
		$uid = $ids[ $x[0] ];
		$i++;
		if ( 'pass' === $x[3] && $pack ) {
			$oid = OYS_Orders::create( array( 'user_id' => $uid, 'type' => 'pass', 'product_id' => $pack['id'], 'description' => $pack['name'], 'amount_cents' => (int) $pack['price_cents'] ) );
			OYS_Orders::mark_paid( $oid, array( 'payment_intent' => 'pi_demo_' . $i ) );
			$wpdb->update( OYS_Install::table( 'orders' ), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - ( 20 - $i ) * DAY_IN_SECONDS ), 'paid_at' => gmdate( 'Y-m-d H:i:s', time() - ( 20 - $i ) * DAY_IN_SECONDS + 120 ) ), array( 'id' => $oid ) );
			$pid = OYS_Passes::grant_product( $uid, $pack, $oid );
			OYS_Passes::adjust( $pid, max( 1, 5 - $x[4] ) );
		}
	}
	update_option( 'oys_sales_seeded', 1 );
}

// Zsófia (the guest in the account pictures) has classes left on a second pass
if ( ! get_option( 'oys_sales_zsofi' ) && $pack ) {
	$oid = OYS_Orders::create( array( 'user_id' => $ids['zsofi'], 'type' => 'pass', 'product_id' => $pack['id'], 'description' => $pack['name'], 'amount_cents' => (int) $pack['price_cents'] ) );
	OYS_Orders::mark_paid( $oid, array( 'payment_intent' => 'pi_demo_z2' ) );
	$pid = OYS_Passes::grant_product( $ids['zsofi'], $pack, $oid );
	OYS_Passes::adjust( $pid, 3 );
	update_option( 'oys_sales_zsofi', 1 );
}

// the class today (finished, recorded), next week's and the one after
$tz    = wp_timezone();
$at    = function ( $local ) use ( $tz ) {
	return ( new DateTime( $local, $tz ) )->getTimestamp();
};
$past_start = $at( 'today 18:30' );
$past       = (int) get_option( 'oys_sales_past' );
if ( ! $past || ! OYS_Schedule::get( $past ) ) {
	$past = OYS_Schedule::save( array( 'kind' => 'group', 'class_slug' => 'hatha-flow', 'title' => 'Csoportos flow jóga', 'format' => 'online', 'starts_at' => gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS ), 'ends_at' => gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS + 5400 ), 'capacity' => 12, 'status' => 'scheduled', 'price_cents' => $dropin ? (int) $dropin['price_cents'] : 300000, 'credits_allowed' => 1 ) );
	update_option( 'oys_sales_past', $past );
}
$next = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . OYS_Install::table( 'sessions' ) . " WHERE starts_at > %s AND status = 'scheduled' AND id <> %d ORDER BY starts_at LIMIT 2", gmdate( 'Y-m-d H:i:s' ), $past ) );

$booked = function ( $sid ) {
	return count( OYS_Bookings::for_session( $sid, array( 'confirmed', 'attended', 'no_show', 'pending' ) ) );
};
$book = function ( $key, $sid, $how ) use ( $ids, $dropin ) {
	$s   = OYS_Schedule::get( $sid );
	$uid = $ids[ $key ];
	if ( OYS_Bookings::active_for( $uid, $sid ) ) {
		return OYS_Bookings::active_for( $uid, $sid );
	}
	if ( 'pass' === $how ) {
		return OYS_Bookings::book_with_credit( $uid, $s, false, 'online' );
	}
	// paid by card: an order, paid
	$oid = OYS_Orders::create( array( 'user_id' => $uid, 'type' => 'dropin', 'product_id' => $dropin ? $dropin['id'] : '', 'session_id' => $sid, 'description' => $s->title ?: 'Csoportos flow jóga', 'amount_cents' => (int) $s->price_cents ) );
	$hold = OYS_Bookings::hold( $uid, $s, $oid, array(), true, 0, 'online' );
	if ( 'unpaid' === $how ) {
		return $hold;
	}
	OYS_Orders::mark_paid( $oid, array( 'payment_intent' => 'pi_demo_s' . $sid . $uid ) );
	OYS_Bookings::confirm_order( $oid );
	return $hold;
};
if ( ! $booked( $past ) ) {
	foreach ( array( 'lilla' => 'pass', 'dora' => 'pass', 'petra' => 'card', 'zsofi' => 'pass', 'kata' => 'pass', 'balint' => 'card', 'julia' => 'pass' ) as $k => $how ) {
		$book( $k, $past, $how );
	}
}
if ( $next && ! $booked( $next[0] ) ) {
	foreach ( array( 'lilla' => 'pass', 'dora' => 'pass', 'noemi' => 'pass', 'anna' => 'card', 'zsofi' => 'pass', 'kata' => 'pass', 'balint' => 'card', 'julia' => 'pass' ) as $k => $how ) {
		$book( $k, $next[0], $how );
	}
	$book( 'reka', $next[0], 'unpaid' );
}
if ( isset( $next[1] ) && ! $booked( $next[1] ) ) {
	foreach ( array( 'lilla' => 'pass', 'zsofi' => 'pass', 'kata' => 'pass' ) as $k => $how ) {
		$book( $k, $next[1], $how );
	}
}
// the class happened today: booked ahead, then moved to its real time
$wpdb->query( $wpdb->prepare( 'UPDATE ' . OYS_Install::table( 'sessions' ) . ' SET starts_at = %s, ends_at = %s WHERE id = %d', gmdate( 'Y-m-d H:i:s', $past_start ), gmdate( 'Y-m-d H:i:s', $past_start + 5400 ), $past ) );
$sp = OYS_Schedule::get( $past );
OYS_Live::ensure_row( $sp );
$row = OYS_Live::row( $past );
if ( $row && ! OYS_Live::recordings( $row ) && ! empty( $argv[1] ) && is_file( $argv[1] ) ) {
	$rec  = OYS_Live::rec_start( $sp, 'video/mp4' )['id'];
	$data = file_get_contents( $argv[1] );
	foreach ( str_split( $data, 512 * 1024 ) as $seq => $part ) {
		OYS_Live::rec_chunk( $sp, $rec, $seq, $part );
	}
	OYS_Live::rec_stop( $sp, $rec, 5400 );
}
update_option( 'oys_live_ended_' . $past, $past_start + 5400 );
$wpdb->update( OYS_Live::table(), array( 'summary' => "Ma a csípő mozgékonyságára és a légzésre figyeltünk.\n\nAz óra fő része: lassú bemelegítés, egy erősítő sorozat, a végén hosszú nyújtás. Otthonra: esténként 5 perc nyújtás, hosszú kilégzéssel.\n\nJövő szerdán folytatjuk, hozz egy párnát vagy egy vastag könyvet!", 'summary_status' => 'published' ), array( 'session_id' => $past ) );

// class chat of the finished class
$chat = OYS_Live::table( 'live_chat' );
$wpdb->delete( $chat, array( 'session_id' => $past ) ); // written again each run, so its times are always the class's day
{
	$bk   = function ( $key ) use ( $ids, $past ) {
		$b = OYS_Bookings::active_for( $ids[ $key ], $past );
		return $b ? (int) ( is_object( $b ) ? $b->id : $b ) : 0;
	};
	$msgs = array(
		array( 0, 'Szia mindenkinek! Egy perc és kezdünk, készítsétek elő a matracot és egy takarót.', -4, 1 ),
		array( 'zsofi', 'Sziasztok! Itt vagyok 🙂', -3, 0 ),
		array( 'lilla', 'Bocsi, 2 percet késem, mindjárt jövök!', -2, 0 ),
		array( 'kata', 'Köszönöm a mai órát, a deréknak nagyon jó volt a kímélő változat!', 92, 0 ),
		array( 0, 'Köszönöm, hogy itt voltatok! A memót kiírtam fent, jövő szerdán találkozunk. ♥', 94, 1 ),
		array( 'dora', 'Köszi, nagyon jó volt! 🙏', 95, 0 ),
	);
	foreach ( $msgs as $m ) {
		$uid = $m[0] ? $ids[ $m[0] ] : $admin;
		$u   = get_userdata( $uid );
		$wpdb->insert( $chat, array( 'session_id' => $past, 'user_id' => $uid, 'booking_id' => $m[0] ? $bk( $m[0] ) : 0, 'name' => $m[0] ? $u->first_name : 'Olívia', 'body' => $m[1], 'is_teacher' => $m[3], 'created_at' => gmdate( 'Y-m-d H:i:s', $past_start + $m[2] * 60 ) ) );
	}
}

// the Hub: a guest's message, a contact form message, a private class request
if ( ! get_option( 'oys_sales_hub' ) ) {
	$t = OYS_Hub::thread_for( $ids['noemi'] );
	OYS_Hub::add( $t, array( 'body' => 'Szia Olívia! Szerdán lesz az első órám, kell valami eszköz a matracon kívül?', 'from_studio' => false, 'author_id' => $ids['noemi'], 'notify' => false ) );
	$t2 = OYS_Hub::thread_for( $ids['anna'] );
	OYS_Hub::add( $t2, array( 'body' => 'Szia! Jövő héten 5 percet késhetek, az belefér?', 'from_studio' => false, 'author_id' => $ids['anna'], 'notify' => false ) );
	OYS_Hub::add( $t2, array( 'body' => 'Persze, gyere nyugodtan, a bemelegítésnél csatlakozol. 🙂', 'from_studio' => true, 'author_id' => $admin, 'notify' => false ) );
	$kp = get_page_by_path( 'kapcsolat' );
	do_action( 'oys_contact_message', array( 'name' => 'Takács Mira', 'email' => 'mira@example.com', 'phone' => '', 'topic' => 'Egyéni óra', 'message' => 'Szia! A cégünknek keresünk heti egy online jógaórát, kb. 8 főre. Erre van lehetőség?', 'page_id' => $kp ? $kp->ID : 0 ) );
	$topic = '';
	foreach ( OYS_Privates::topics() as $key => $label ) {
		if ( '' === $topic || false !== stripos( $label, 'kismama' ) ) {
			$topic = $key;
		}
	}
	OYS_Privates::create( array( 'user_id' => $ids['eszter'], 'topic' => $topic, 'duration_min' => 60, 'people' => 1, 'location_type' => 'online', 'preferred' => 'Hétköznap délelőtt, 9 és 12 között', 'notes' => 'A 24. hétben vagyok, az első babánkat várom.', 'status' => 'new', 'created_at' => oys_now() ) );
	update_option( 'oys_sales_hub', 1 );
}

// earlier weeks: who came (the roster shows „3. óra”, the reports have a history); Noémi's first class is still ahead
if ( ! get_option( 'oys_sales_history' ) ) {
	$weeks = array(
		21 => array( 'lilla', 'dora', 'zsofi', 'kata', 'petra', 'julia' ),
		14 => array( 'lilla', 'dora', 'zsofi', 'kata', 'anna', 'julia', 'balint' ),
		7  => array( 'lilla', 'zsofi', 'kata', 'petra', 'julia', 'balint', 'anna', 'dora' ),
	);
	foreach ( $weeks as $ago => $keys ) {
		$start = ( new DateTime( 'today 18:30', $tz ) )->modify( "-$ago days" )->getTimestamp();
		$hs    = OYS_Schedule::save( array( 'kind' => 'group', 'class_slug' => 'hatha-flow', 'title' => 'Csoportos flow jóga', 'format' => 'online', 'starts_at' => gmdate( 'Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS ), 'ends_at' => gmdate( 'Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS + 5400 ), 'capacity' => 12, 'status' => 'scheduled', 'price_cents' => $dropin ? (int) $dropin['price_cents'] : 300000, 'credits_allowed' => 1 ) );
		$hss   = OYS_Schedule::get( $hs );
		foreach ( $keys as $k ) {
			OYS_Bookings::book_manual( $ids[ $k ], $hss, 'admin', false, true, 'online' );
			$hb = OYS_Bookings::active_for( $ids[ $k ], $hs );
			if ( $hb ) {
				OYS_Bookings::set_attendance( $hb->id, 'attended' );
			}
		}
		$wpdb->update( OYS_Install::table( 'sessions' ), array( 'starts_at' => gmdate( 'Y-m-d H:i:s', $start ), 'ends_at' => gmdate( 'Y-m-d H:i:s', $start + 5400 ) ), array( 'id' => $hs ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . OYS_Install::table( 'bookings' ) . ' SET created_at = %s WHERE session_id = %d', gmdate( 'Y-m-d H:i:s', $start - 2 * DAY_IN_SECONDS ), $hs ) );
	}
	// today's class: everyone was in the room but Bálint
	$in = array();
	foreach ( OYS_Bookings::for_session( $past, array( 'confirmed', 'attended', 'no_show' ) ) as $pb ) {
		$late = (int) $pb->user_id === $ids['balint'];
		OYS_Bookings::set_attendance( $pb->id, $late ? 'no_show' : 'attended' );
		if ( ! $late ) {
			$in[] = (int) $pb->id;
		}
	}
	update_option( 'oys_live_joined_' . $past, $in, false );
	update_option( 'oys_sales_history', 1 );
}

// notifications: the seeding made many; leave only the last three as new
$max = (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . OYS_Activity::table() );
OYS_Activity::mark_seen( max( 0, $max - 3 ), $admin );

$bpast = OYS_Bookings::active_for( $ids['zsofi'], $past );
echo wp_json_encode( array(
	'past'       => $past,
	'next'       => $next,
	'after'      => OYS_Live::url( $past, $bpast ? (int) ( is_object( $bpast ) ? $bpast->id : $bpast ) : 0 ),
	'after_own'  => OYS_Live::url( $past ),
	'guest'      => 'demo-zsofi',
	'hub'        => OYS_Hub::hub_url(),
	'roster'     => $next ? OYS_Hub::hub_url( 's' . $next[0] ) : '',
	'account'    => function_exists( 'oys_account_url' ) ? oys_account_url() : '',
), JSON_UNESCAPED_SLASHES ) . "\n";
