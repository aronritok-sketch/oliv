<?php
/**
 * Brochure screenshots, local site only: put a class "on now" for the live room pictures, and back.
 *   php …/dev/sales/state.php live <session_id>      → JSON with the teacher's and a guest's room address
 *   php …/dev/sales/state.php restore <session_id>
 */
require getcwd() . '/wp-load.php';
if ( false === strpos( home_url(), '127.0.0.1' ) ) {
	exit( 1 );
}
global $wpdb;
$cmd = $argv[1] ?? '';
$sid = (int) ( $argv[2] ?? 0 );
$t   = OYS_Install::table( 'sessions' );
$s   = OYS_Schedule::get( $sid );
if ( ! $s ) {
	exit( 1 );
}
$key = 'oys_sales_orig_' . $sid;
if ( 'live' === $cmd ) {
	if ( ! get_option( $key ) ) {
		update_option( $key, array( $s->starts_at, $s->ends_at ) );
	}
	$wpdb->update( $t, array( 'starts_at' => gmdate( 'Y-m-d H:i:s', time() - 8 * MINUTE_IN_SECONDS ), 'ends_at' => gmdate( 'Y-m-d H:i:s', time() + 82 * MINUTE_IN_SECONDS ) ), array( 'id' => $sid ) );
	delete_option( 'oys_live_ended_' . $sid );
	$u = get_user_by( 'login', 'demo-zsofi' );
	$b = OYS_Bookings::active_for( $u->ID, $sid );
	echo wp_json_encode( array( 'teacher' => OYS_Live::url( $sid ), 'guest' => OYS_Live::url( $sid, $b ? (int) $b->id : 0 ) ), JSON_UNESCAPED_SLASHES ) . "\n";
} elseif ( 'restore' === $cmd ) {
	$orig = get_option( $key );
	if ( $orig ) {
		$wpdb->update( $t, array( 'starts_at' => $orig[0], 'ends_at' => $orig[1] ), array( 'id' => $sid ) );
		delete_option( $key );
	}
	delete_option( 'oys_live_ended_' . $sid );
	delete_option( 'oys_live_joined_' . $sid );
	$wpdb->delete( OYS_Live::table( 'live_chat' ), array( 'session_id' => $sid ) );
	echo "restored\n";
}
