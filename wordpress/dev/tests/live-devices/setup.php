<?php
// Local device-test data (local test site only): live on with dummy keys, an open test room, a past recorded class booked by the test customer.
require $argv[1] . '/wp-load.php';
OYS_Settings::update( array( 'live_on' => 1, 'livekit_url' => 'wss://local-test.invalid', 'livekit_api_key' => 'devkey', 'livekit_api_secret' => 'devsecret-devsecret-devsecret-123', 'live_record' => 'group', 'live_replay_days' => 7, 'live_emergency_url' => 'https://meet.example.test/oliviajoga-tartalek' ) );
if ( ! get_user_by( 'login', 'hubteszt' ) ) {
	wp_insert_user( array( 'user_login' => 'hubteszt', 'user_pass' => 'hub-teszt-123', 'user_email' => 'hubteszt@example.test', 'role' => 'administrator', 'first_name' => 'Olívia', 'last_name' => 'Kovács' ) );
}
OYS_Live::open_test();
$tid   = (int) get_option( 'oys_live_test_session' );
$links = OYS_Live::test_links( $tid );
$cust  = get_user_by( 'login', 'fiokteszt' );
$start = time() + 5 * HOUR_IN_SECONDS;
$sid   = OYS_Schedule::save( array( 'kind' => 'group', 'class_slug' => 'hatha-flow', 'title' => 'Csoportos flow jóga', 'format' => 'online', 'starts_at' => gmdate( 'Y-m-d H:i:s', $start ), 'ends_at' => gmdate( 'Y-m-d H:i:s', $start + 5400 ), 'capacity' => 12, 'status' => 'scheduled', 'price_cents' => 300000 ) );
$s     = OYS_Schedule::get( $sid );
$bid   = OYS_Bookings::book_manual( $cust->ID, $s, 'comp', false );
$s     = OYS_Schedule::get( OYS_Schedule::save( array( 'starts_at' => gmdate( 'Y-m-d H:i:s', time() - 3 * HOUR_IN_SECONDS ), 'ends_at' => gmdate( 'Y-m-d H:i:s', time() - 90 * MINUTE_IN_SECONDS ) ), $sid ) );
$rec   = OYS_Live::rec_start( $s, 'video/mp4' )['id'];
OYS_Live::rec_chunk( $s, $rec, 0, str_repeat( 'v', 4096 ) );
OYS_Live::rec_stop( $s, $rec, 5400 );
echo wp_json_encode( array( 'teacher' => $links['teacher'], 'guest' => $links['people'][1], 'guest2' => $links['people'][2], 'test' => $tid, 'after' => OYS_Live::url( $sid, (int) $bid ), 'past' => $sid ) );
