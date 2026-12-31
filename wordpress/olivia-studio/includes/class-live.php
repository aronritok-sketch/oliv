<?php
/**
 * HathaFlow Live – live online classes on the site itself, tied to the booking (HathaFlow Platform Plan, Oct 2026,
 * „HathaFlow Live”, pp. 11–13; Áron, 2026-11-12: „nincs Zoom … a Hathaflow-nak a rendszerére hagyatkozz”).
 * The engine (this plugin) carries it, so Olivia's site and every HathaFlow teacher get the same thing.
 *
 *  - Video: LiveKit (WebRTC, two-way; the picture reaches viewers over the provider's network, quality adapts to each
 *    viewer). Rooms are made by LiveKit when the first person joins; the server only signs entry tokens (JWT).
 *    Keys: OYS_LIVEKIT_URL (wss://…), OYS_LIVEKIT_API_KEY, OYS_LIVEKIT_API_SECRET (or Settings → Live online).
 *  - Only those who booked get in: their own signed link (account or email), nothing to download, the room opens
 *    `live_open_minutes` (10) before the class. The teacher (or the studio) presses one button: „Go live”.
 *  - Small classes (online seats up to `live_grid_max`) and private sessions: students may turn their camera on, and
 *    everyone sees everyone in a grid (Olívia, 14 November: „élőben láthassuk egymást”). Bigger classes: only the
 *    teacher is on screen. Chat, raise hand, one-tap mute; the
 *    teacher can mute everyone.
 *  - Chat: ours (table oys_live_chat), it stays after class (`live_chat_days`).
 *  - Recording: the teacher only, recorded in her own browser from her own camera and microphone (nobody else is on
 *    it), uploaded in pieces while she teaches, kept on this server. The participants can watch it for
 *    `live_replay_days`; the files are deleted after `live_keep_days`. `live_record`: group | all | none.
 *  - Opening words: the teacher's first `live_intro_minutes` are written down in her browser (speech recognition in
 *    the class's language); after class the AI writes a short summary, not word for word (`live_summary`).
 */

defined( 'ABSPATH' ) || exit;

class OYS_Live {

	const SEEN = array( 'confirmed', 'attended', 'no_show' );

	public static function init() {
		add_filter( 'oys_join_link', array( __CLASS__, 'join_link' ), 5, 3 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'oys_session_saved', array( __CLASS__, 'on_session_saved' ), 10, 2 );
		add_action( 'oys_hourly', array( __CLASS__, 'clean_up' ) );
		add_action( 'oys_frequent', array( __CLASS__, 'process' ) );
		add_action( 'init', array( __CLASS__, 'maybe_stream_replay' ), 20 );
	}

	/* ---------- Configuration ---------- */

	/** A setting of the LiveKit project: the first one, or with $alt the backup project (livekit2_…, OYS_LIVEKIT2_…). */
	private static function conf( $key, $alt = false ) {
		$const = ( $alt ? 'OYS_LIVEKIT2_' : 'OYS_LIVEKIT_' ) . strtoupper( $key );
		return trim( defined( $const ) ? (string) constant( $const ) : (string) OYS_Settings::get( ( $alt ? 'livekit2_' : 'livekit_' ) . $key ) );
	}

	/** wss://<project>.livekit.cloud – where the browsers connect. */
	public static function ws_url( $alt = false ) {
		$url = self::conf( 'url', $alt );
		return '' === $url ? '' : preg_replace( '#^http(s?)://#', 'ws$1://', $url );
	}

	/** https://… – the same server's API (Twirp). */
	public static function api_base( $alt = false ) {
		if ( defined( $alt ? 'OYS_LIVEKIT2_API_BASE' : 'OYS_LIVEKIT_API_BASE' ) ) {
			return constant( $alt ? 'OYS_LIVEKIT2_API_BASE' : 'OYS_LIVEKIT_API_BASE' );
		}
		return preg_replace( '#^ws(s?)://#', 'http$1://', self::ws_url( $alt ) );
	}

	/** The backup project is filled in (and is not the first one again). */
	public static function backup_configured() {
		return '' !== self::ws_url( true ) && '' !== self::conf( 'api_key', true ) && '' !== self::conf( 'api_secret', true ) && self::ws_url( true ) !== self::ws_url();
	}

	/** Is the class's room in the backup project now? (The row keeps the address of the project its room is in.) */
	public static function row_alt( $row ) {
		return $row && self::backup_configured() && (string) $row->room_url === self::ws_url( true );
	}

	public static function configured() {
		return '' !== self::ws_url() && '' !== self::conf( 'api_key' ) && '' !== self::conf( 'api_secret' );
	}

	/** Our live classes are set up and on: online classes run in them (and Zoom stays out). */
	public static function enabled() {
		return self::configured() && (int) OYS_Settings::get( 'live_on' );
	}

	/** Does this class run in our live room? (Online or hybrid, scheduled, no link typed in by hand.) */
	public static function uses_live( $session ) {
		return self::enabled() && $session && oys_has_online( $session ) && in_array( $session->status, array( 'scheduled', 'completed' ), true ) && '' === (string) $session->online_url;
	}

	/** Is the teacher recorded in this class? Group classes and events by default, private sessions only with "all". */
	public static function records( $session ) {
		$mode = (string) OYS_Settings::get( 'live_record' );
		return 'all' === $mode || ( 'group' === $mode && 'private' !== $session->kind && 'private' !== self::test_profile( $session ) );
	}

	/**
	 * Days a booked class can be watched again (0: not recorded, or not in our live room). Olívia, 14 November: „Az, hogy az
	 * óra visszanézhető még 1 hétig, jelenjen meg több helyen is kiemelve!” – on the booking page and in the emails.
	 */
	public static function replay_days( $session ) {
		if ( ! $session || ! oys_has_online( $session ) || '' !== (string) $session->online_url || ! self::records( $session ) ) {
			return 0;
		}
		return max( 0, (int) OYS_Settings::get( 'live_replay_days' ) );
	}

	/** „You can watch this class again for a week …” for people booking it; '' when it can't be watched again. */
	public static function replay_text( $session ) {
		$days = self::replay_days( $session );
		if ( ! $days ) {
			return '';
		}
		return 7 === $days
			? __( 'You can watch this class again for a week: the recording (only the teacher is on it) waits in your account.', 'olivia-studio' )
			: sprintf( _n( 'You can watch this class again for %d day: the recording (only the teacher is on it) waits in your account.', 'You can watch this class again for %d days: the recording (only the teacher is on it) waits in your account.', $days, 'olivia-studio' ), $days );
	}

	/** The opening words are summarised in group classes and events (never in private sessions). */
	public static function summarises( $session ) {
		return 'off' !== (string) OYS_Settings::get( 'live_summary' ) && 'private' !== $session->kind && 'private' !== self::test_profile( $session ) && (int) OYS_Settings::get( 'live_intro_minutes' ) > 0;
	}

	/** Students may send video and sound: private sessions, and group classes up to `live_grid_max` online seats. */
	public static function two_way( $session ) {
		$profile = self::test_profile( $session );
		if ( 'private' === $session->kind || 'private' === $profile || 'small' === $profile ) {
			return true;
		}
		if ( 'big' === $profile ) {
			return false;
		}
		$seats = oys_is_online( $session ) ? (int) $session->capacity : (int) $session->online_capacity;
		return $seats > 0 && $seats <= (int) OYS_Settings::get( 'live_grid_max' );
	}

	/** Language of the class (speech recognition, summary): the class's own, else the site's. */
	public static function lang( $session ) {
		$langs = array_keys( OYS_I18n::languages() );
		return count( $langs ) > 1 ? oys_valid_lang( $session->lang ?? 'en' ) : oys_valid_lang( $langs[0] ?? 'en' );
	}

	/* ---------- The test class (Áron, 2026-11-13: „egy teszt jóga órát, amit bármikor meg tudunk nyitni”) ---------- */

	const TEST_OPTION = 'oys_live_test_session';
	const TEST_BASE   = 4000000000; // the test participants' links: booking ids nobody has (TEST_BASE + 1 …)
	const TEST_PEOPLE = 6; // the test lab shows four, room for more devices

	/**
	 * How a test room behaves (OYS_Live_Lab, Áron, 26 November: „minden funkció, ami bent van”): small (everyone may send
	 * picture and sound, recorded), big (only the teacher is on screen, recorded), private (two-way, not recorded, no
	 * summary); '' for the plain test class and every real class.
	 */
	public static function test_profile( $session ) {
		return self::is_test( $session ) && class_exists( 'OYS_Live_Lab' ) ? OYS_Live_Lab::profile_of( (int) $session->id ) : '';
	}

	/** The API key, shortened for the screen (never the secret). */
	public static function key_hint() {
		$k = self::conf( 'api_key' );
		return '' === $k ? '' : mb_substr( $k, 0, 4 ) . '…' . mb_substr( $k, -3 );
	}

	public static function is_test( $session ) {
		return $session && 'test' === $session->kind;
	}

	/** The hidden test class (kind „test”: not on the timetable, not bookable), made the first time. */
	public static function test_session() {
		$s = OYS_Schedule::get( (int) get_option( self::TEST_OPTION ) );
		if ( $s && self::is_test( $s ) ) {
			return $s;
		}
		$now = time();
		$id  = OYS_Schedule::save( array(
			'kind'        => 'test',
			'class_slug'  => '',
			'title'       => __( 'Test class', 'olivia-studio' ),
			'starts_at'   => gmdate( 'Y-m-d H:i:s', $now ),
			'ends_at'     => gmdate( 'Y-m-d H:i:s', $now + 2 * HOUR_IN_SECONDS ),
			'capacity'    => 10,
			'format'      => 'online',
			'location'    => 'Online',
			'price_cents' => 0,
			'status'      => 'scheduled',
			'lang'        => oys_valid_lang( array_keys( OYS_I18n::languages() )[0] ?? 'en' ),
		) );
		update_option( self::TEST_OPTION, (int) $id, false );
		return OYS_Schedule::get( (int) $id );
	}

	/** Opens the test class now, for two hours, fresh: the earlier test's chat, recordings and summary go. */
	public static function open_test() {
		$s   = self::test_session();
		$now = time();
		OYS_Schedule::save( array( 'starts_at' => gmdate( 'Y-m-d H:i:s', $now ), 'ends_at' => gmdate( 'Y-m-d H:i:s', $now + 2 * HOUR_IN_SECONDS ), 'status' => 'scheduled' ), $s->id );
		self::wipe( $s->id );
		return OYS_Schedule::get( $s->id );
	}

	/** A test room starts afresh: its recordings (files too), chat, opening words, summary and raised hands go. */
	public static function wipe( $session_id ) {
		global $wpdb;
		$row = self::row( $session_id );
		if ( $row ) {
			foreach ( self::recordings( $row ) as $r ) {
				self::delete_rec_files( $r );
			}
			$wpdb->delete( self::table(), array( 'session_id' => (int) $session_id ) );
		}
		$wpdb->delete( self::table( 'live_chat' ), array( 'session_id' => (int) $session_id ) );
		delete_transient( self::hands_key( $session_id ) );
		delete_option( 'oys_live_ended_' . (int) $session_id );
		delete_option( 'oys_live_replay_mailed_' . (int) $session_id );
		delete_option( 'oys_live_gen_' . (int) $session_id );
		delete_option( 'oys_live_emergency_' . (int) $session_id );
	}

	/** One recording off the list and off the disk (the lab's own check recording). */
	public static function drop_recording( $session_id, $rec_id ) {
		$row  = self::row( $session_id );
		$keep = array();
		foreach ( self::recordings( $row ) as $r ) {
			if ( $r['id'] === $rec_id ) {
				self::delete_rec_files( $r );
				continue;
			}
			$keep[] = $r;
		}
		if ( $row ) {
			self::save_recordings( $session_id, $keep );
		}
	}

	/** The links of the test class: the teacher's and one for each test participant (no login needed). */
	public static function test_links() {
		$s     = self::test_session();
		$links = array( 'teacher' => self::url( $s->id ), 'people' => array() );
		for ( $n = 1; $n <= self::TEST_PEOPLE; $n++ ) {
			$links['people'][ $n ] = self::url( $s->id, self::TEST_BASE + $n );
		}
		return $links;
	}

	/* ---------- LiveKit: tokens and the server API ---------- */

	private static function b64( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/** A LiveKit access token (JWT, HS256). $grant: the „video” grant (room, roomJoin, canPublish …). */
	public static function token( $identity, $name, array $grant, $ttl = 600, $metadata = '', $alt = false ) {
		$now    = time();
		$claims = array_filter( array(
			'iss'      => self::conf( 'api_key', $alt ),
			'sub'      => (string) $identity,
			'name'     => (string) $name,
			'nbf'      => $now - 10,
			'exp'      => $now + max( 60, (int) $ttl ),
			'jti'      => (string) $identity . '-' . $now,
			'video'    => $grant,
			'metadata' => (string) $metadata,
		), fn( $v ) => '' !== $v && array() !== $v );
		$seg = self::b64( wp_json_encode( array( 'alg' => 'HS256', 'typ' => 'JWT' ) ) ) . '.' . self::b64( wp_json_encode( $claims ) );
		return $seg . '.' . self::b64( hash_hmac( 'sha256', $seg, self::conf( 'api_secret', $alt ), true ) );
	}

	/** RoomService call (Twirp, JSON), in the first or ($alt) the backup project. @return array|WP_Error */
	public static function api( $method, array $body, array $grant = array(), $alt = false ) {
		$auth = self::token( 'oys-server', '', $grant ?: array( 'roomCreate' => true, 'roomList' => true, 'roomAdmin' => true, 'room' => (string) ( $body['room'] ?? '' ) ), 300, '', $alt );
		$res  = wp_remote_post( rtrim( self::api_base( $alt ), '/' ) . '/twirp/livekit.RoomService/' . $method, array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Bearer ' . $auth, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( (object) $body ),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'oys_live', sprintf( __( 'Could not reach the live video service: %s', 'olivia-studio' ), $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $code < 200 || $code >= 300 ) {
			$info = is_array( $data ) ? (string) ( $data['msg'] ?? ( $data['code'] ?? '' ) ) : '';
			oys_log( 'LiveKit request failed', array( 'method' => $method, 'status' => $code, 'info' => $info ) );
			return new WP_Error( 'oys_live', sprintf( __( 'The live video service answered with an error (%1$d). %2$s', 'olivia-studio' ), $code, $info ) );
		}
		return is_array( $data ) ? $data : array();
	}

	public static function test_connection( $alt = false ) {
		$res = self::api( 'ListRooms', array(), array( 'roomList' => true ), $alt );
		return is_wp_error( $res ) ? $res : true;
	}

	/* ---------- Rooms ---------- */

	public static function table( $name = 'live' ) {
		return OYS_Install::table( $name );
	}

	public static function row( $session_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE session_id = %d', (int) $session_id ) );
	}

	public static function room_name( $session_id ) {
		return 'oys-' . substr( md5( home_url() ), 0, 8 ) . '-' . (int) $session_id;
	}

	/** When the room opens (minutes before the start) and closes (after the end). */
	private static function window( $session ) {
		return array(
			oys_ts( $session->starts_at ) - max( 5, (int) OYS_Settings::get( 'live_open_minutes' ) ) * MINUTE_IN_SECONDS,
			oys_ts( $session->ends_at ) + 30 * MINUTE_IN_SECONDS,
		);
	}

	/** The class's row (room, recordings, opening words), made the first time someone joins. */
	public static function ensure_row( $session ) {
		$row = self::row( $session->id );
		if ( $row && $row->room_name ) {
			return $row;
		}
		global $wpdb;
		$data = array( 'session_id' => (int) $session->id, 'room_name' => self::room_name( $session->id ), 'room_url' => self::ws_url(), 'room_id' => '', 'state' => 'room', 'created_at' => oys_now() );
		$row ? $wpdb->update( self::table(), $data, array( 'session_id' => (int) $session->id ) ) : $wpdb->insert( self::table(), $data );
		return self::row( $session->id );
	}

	/** Cancelled or no longer online: the room closes (anyone still in it leaves). */
	public static function on_session_saved( $session_id, $before = null ) {
		$row = self::row( $session_id );
		if ( ! $row || ! $row->room_name || ! self::configured() ) {
			return;
		}
		$s = OYS_Schedule::get( $session_id );
		if ( ! $s || 'cancelled' === $s->status || ! oys_has_online( $s ) || '' !== (string) $s->online_url ) {
			self::api( 'DeleteRoom', array( 'room' => $row->room_name ), array(), self::row_alt( $row ) );
			global $wpdb;
			$wpdb->update( self::table(), array( 'state' => 'closed' ), array( 'session_id' => (int) $session_id ) );
		}
	}

	/* ---------- Who is it ---------- */

	/** The signature of a participant's own link (their booking). */
	public static function sign( $session_id, $booking_id ) {
		return oys_sig( 'live|' . (int) $session_id . '|' . (int) $booking_id, 24 );
	}

	/** The live page of a class: for a participant their own link, for the teacher the plain one. */
	public static function url( $session_id, $booking_id = 0 ) {
		$args = array( 'live' => (int) $session_id );
		if ( $booking_id ) {
			$args['b'] = (int) $booking_id;
			$args['k'] = self::sign( $session_id, $booking_id );
		}
		return oys_page_url( 'account', $args );
	}

	/** Filter for OYS_Bookings::join_link(): the participant's own live page. */
	public static function join_link( $url, $booking, $session ) {
		if ( $url || ! self::uses_live( $session ) || ! in_array( $booking->status, self::SEEN, true ) ) {
			return $url;
		}
		return self::url( $session->id, $booking->id );
	}

	/** Teacher of the class, or the studio: joins as the teacher (goes live, records, mutes everyone). */
	public static function is_owner( $session, $user_id ) {
		if ( ! $user_id ) {
			return false;
		}
		if ( user_can( $user_id, 'oys_manage' ) ) {
			return true;
		}
		$t = (int) $session->teacher_id ? OYS_Teachers::get( $session->teacher_id ) : null;
		return $t && (int) $t->user_id === (int) $user_id;
	}

	/** Who is asking: [ owner, booking, user_id, name ] or null. $b / $k = the signed booking of a participant's own link. */
	public static function who( $session, $b = 0, $k = '' ) {
		if ( ! $session ) {
			return null;
		}
		$user_id = get_current_user_id();
		$n       = (int) $b - self::TEST_BASE;
		if ( self::is_test( $session ) && $n >= 1 && $n <= self::TEST_PEOPLE && $k && hash_equals( self::sign( $session->id, $b ), (string) $k ) ) {
			// a test participant: a booking that isn't in the database (nothing is booked, nothing paid, no emails)
			$booking = (object) array( 'id' => (int) $b, 'session_id' => (int) $session->id, 'user_id' => 0, 'status' => 'confirmed', 'mode' => 'online', 'guest_of' => 0, 'guest_name' => '' );
			/* translators: %d: number of the test participant (1–3) */
			return array( 'owner' => false, 'booking' => $booking, 'user_id' => 0, 'name' => sprintf( __( 'Test participant %d', 'olivia-studio' ), $n ), 'test' => true );
		}
		if ( self::is_owner( $session, $user_id ) ) {
			$u = get_userdata( $user_id );
			return array( 'owner' => true, 'booking' => null, 'user_id' => $user_id, 'name' => self::person_name( $u ) );
		}
		$booking = null;
		if ( $b && $k && hash_equals( self::sign( $session->id, $b ), (string) $k ) ) {
			$booking = OYS_Bookings::get( (int) $b );
		} elseif ( $user_id ) {
			$booking = OYS_Bookings::active_for( $user_id, $session->id );
		}
		if ( ! $booking || (int) $booking->session_id !== (int) $session->id || ! in_array( $booking->status, self::SEEN, true ) || 'online' !== oys_mode_for( $session, $booking->mode ) ) {
			return null;
		}
		if ( $booking->guest_of ) {
			$name = $booking->guest_name ?: __( 'Guest', 'olivia-studio' );
		} else {
			$name = self::person_name( get_userdata( $booking->user_id ) );
		}
		return array( 'owner' => false, 'booking' => $booking, 'user_id' => (int) $booking->user_id, 'name' => $name ?: __( 'Guest', 'olivia-studio' ) );
	}

	/** Áron, 14 December: „mindenkinek a teljes nevén kell a chaten legyen” – the full name, as it is said („Kovács Olívia”). */
	public static function person_name( $u ) {
		if ( ! $u ) {
			return '';
		}
		$full = class_exists( 'OYS_Customers' ) ? OYS_Customers::full_name( (string) $u->first_name, (string) $u->last_name ) : trim( $u->first_name . ' ' . $u->last_name );
		return '' !== $full ? $full : (string) $u->display_name;
	}

	/** The teacher ended the class („Óra befejezése”): the room is closed, nobody gets back in. */
	public static function ended( $session_id ) {
		return (bool) get_option( 'oys_live_ended_' . (int) $session_id );
	}

	/**
	 * Áron, 14 December: „hogyan tud lezárni egy órát, amikor vége van … legyen egy egyértelmű gomb előadóként” – the
	 * teacher's „Óra befejezése”. Her browser has already stopped and uploaded the recording; here the room closes for
	 * everyone (DeleteRoom), nobody can join again, and the summary of the opening words is made now, not 15 minutes later.
	 */
	public static function end_class( $session ) {
		update_option( 'oys_live_ended_' . (int) $session->id, time(), false );
		$row = self::row( $session->id );
		if ( $row && $row->room_name && self::configured() ) {
			self::api( 'DeleteRoom', array( 'room' => $row->room_name ), array(), self::row_alt( $row ) );
		}
		if ( $row ) {
			self::process_one( self::row( $session->id ) );
		}
		delete_transient( self::hands_key( $session->id ) );
		return true;
	}

	/* ---------- When something goes wrong (Áron, 16 December, the day before the first class: „ha bármi lenne a
	   LiveKit szerverrel, vagy akármivel, akkor azonnal dobjon át minket egy új szobába … nem szakadhat meg ez a 90
	   perc”) ----------
	   1. Anyone who drops out (their network, the phone) is taken back in by their browser, the teacher's recording
	      and music go on (live.js).
	   2. If the teacher cannot get back into the room, or presses More → „New room”, the class moves to a new room:
	      the generation goes up, the room gets a new name, and if the project's service does not answer, it moves to
	      the backup project (when there is one). Everyone's browser sees the new generation in the chat poll (every
	      4 seconds) and goes over by itself; the old room is closed.
	   3. The worst case: the teacher sends everyone to the emergency link (another service, set in advance). */

	/** Which room of the class is the current one (0 = the first). */
	public static function gen( $session_id ) {
		return (int) get_option( 'oys_live_gen_' . (int) $session_id, 0 );
	}

	/**
	 * Move the class to a new room. $from_gen: the room the teacher is in – if someone moved it meanwhile, it stays.
	 * @return array|WP_Error the teacher's way into the new room
	 */
	public static function failover( $session, array $who, $from_gen, $reason = 'manual' ) {
		global $wpdb;
		$row = self::ensure_row( $session );
		$gen = self::gen( $session->id );
		if ( (int) $from_gen === $gen ) {
			$old = $row;
			$alt = self::row_alt( $row );
			$ok  = ! is_wp_error( self::test_connection( $alt ) );
			if ( ! $ok && ( $alt || self::backup_configured() ) ) {
				$alt = ! $alt; // this project's service does not answer: the other project
			}
			$gen++;
			update_option( 'oys_live_gen_' . (int) $session->id, $gen, false );
			$wpdb->update( self::table(), array( 'room_name' => self::room_name( $session->id ) . '-r' . $gen, 'room_url' => self::ws_url( $alt ) ), array( 'session_id' => (int) $session->id ) );
			if ( $ok ) {
				self::api( 'DeleteRoom', array( 'room' => $old->room_name ), array(), self::row_alt( $old ) ); // whoever is still in the old room comes over
			}
			oys_log( 'Live class moved to a new room', array( 'session' => (int) $session->id, 'gen' => $gen, 'reason' => sanitize_key( $reason ), 'backup' => $alt, 'service_ok' => $ok ) );
		}
		return self::join( $session, $who );
	}

	/** The emergency link (another service), when the teacher has sent everyone there; '' otherwise. */
	public static function emergency( $session ) {
		$url = (string) OYS_Settings::get( 'live_emergency_url' );
		return '' !== $url && get_option( 'oys_live_emergency_' . (int) $session->id ) ? $url : '';
	}

	/** before | open | over, for joining the video. The teacher can come in an hour early. */
	public static function phase( $session, $owner = false ) {
		list( $opens, $closes ) = self::window( $session );
		$now = time();
		if ( 'completed' === $session->status || $now > $closes || self::ended( $session->id ) ) {
			return 'over';
		}
		return $now >= $opens - ( $owner ? HOUR_IN_SECONDS : 0 ) ? 'open' : 'before';
	}

	/** People can write in the chat until `live_chat_days` after the class. */
	public static function chat_open( $session ) {
		return time() <= oys_ts( $session->ends_at ) + max( 0, (int) OYS_Settings::get( 'live_chat_days' ) ) * DAY_IN_SECONDS;
	}

	public static function replay_open( $session, $owner = false ) {
		return $owner || time() <= oys_ts( $session->ends_at ) + max( 0, (int) OYS_Settings::get( 'live_replay_days' ) ) * DAY_IN_SECONDS;
	}

	/* ---------- Joining ---------- */

	/** @return array|WP_Error what the live page needs to connect: the server, a token, and the teacher's tasks */
	public static function join( $session, array $who ) {
		if ( 'open' !== self::phase( $session, $who['owner'] ) ) {
			$over = 'over' === self::phase( $session );
			// „oys_live_over”: the browser trying to get back in stops and shows the page after the class
			return new WP_Error( $over ? 'oys_live_over' : 'oys_live', $over ? __( 'This class is over.', 'olivia-studio' ) : __( 'The room opens shortly before the class.', 'olivia-studio' ) );
		}
		$row = self::ensure_row( $session );
		list( , $closes ) = self::window( $session );
		$two      = self::two_way( $session );
		$identity = self::identity( $who );
		$grant    = self::grant( $session, $who, $row->room_name );
		$alt      = self::row_alt( $row );
		$lang = self::lang( $session );
		do_action( 'oys_live_joined', $session, $who ); // the attendance sheet: who came into the room (OYS_Hub_Classes)
		return array(
			'url'    => self::ws_url( $alt ),
			'token'  => self::token( $identity, mb_substr( $who['name'], 0, 60 ), $grant, $closes - time(), wp_json_encode( array( 'role' => $who['owner'] ? 'teacher' : 'student' ) ), $alt ),
			'gen'    => self::gen( $session->id ),
			'backup' => $alt,
			'me'     => $identity,
			'owner'  => (bool) $who['owner'],
			'twoWay' => $two,
			'record' => $who['owner'] && self::records( $session ),
			'intro'  => $who['owner'] && self::summarises( $session ) ? array(
				'start'   => oys_ts( $session->starts_at ) * 1000,
				'minutes' => (int) OYS_Settings::get( 'live_intro_minutes' ),
				'lang'    => OYS_I18n::LANGS[ $lang ]['html'] ?? 'en-US',
			) : null,
			'start'  => oys_ts( $session->starts_at ) * 1000,
			'end'    => oys_ts( $session->ends_at ) * 1000,
			'after'  => $who['owner'] ? self::rec_after() : '',
		);
	}

	/** A person's identity in the room: teacher-<user> or b<booking>. */
	public static function identity( array $who ) {
		return $who['owner'] ? 'teacher-' . (int) $who['user_id'] : 'b' . (int) $who['booking']->id;
	}

	/** What a person may do in the room (the token's video grant): the teacher everything, a participant per the class. */
	public static function grant( $session, array $who, $room ) {
		$grant = array( 'room' => (string) $room, 'roomJoin' => true, 'canSubscribe' => true, 'canPublishData' => true );
		if ( $who['owner'] ) {
			$grant['canPublish'] = true;
		} else {
			$two                 = self::two_way( $session );
			$grant['canPublish'] = $two;
			if ( $two ) {
				$grant['canPublishSources'] = array( 'camera', 'microphone' );
			}
		}
		return $grant;
	}

	/** The teacher mutes everyone's microphone. @return int|WP_Error how many were muted */
	public static function mute_all( $session ) {
		$row = self::row( $session->id );
		if ( ! $row ) {
			return 0;
		}
		$list = self::api( 'ListParticipants', array( 'room' => $row->room_name ), array(), self::row_alt( $row ) );
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		$n = 0;
		foreach ( (array) ( $list['participants'] ?? array() ) as $p ) {
			if ( str_starts_with( (string) ( $p['identity'] ?? '' ), 'teacher-' ) ) {
				continue;
			}
			foreach ( (array) ( $p['tracks'] ?? array() ) as $t ) {
				$audio = 'AUDIO' === ( $t['type'] ?? '' ) || 1 === ( $t['type'] ?? null ) || 'MICROPHONE' === ( $t['source'] ?? '' );
				if ( $audio && empty( $t['muted'] ) ) {
					$res = self::api( 'MutePublishedTrack', array( 'room' => $row->room_name, 'identity' => $p['identity'], 'track_sid' => $t['sid'], 'muted' => true ), array(), self::row_alt( $row ) );
					$n  += is_wp_error( $res ) ? 0 : 1;
				}
			}
		}
		return $n;
	}

	/* ---------- Raised hands (through this server, like the chat: works on every network) ---------- */

	private static function hands_key( $session_id ) {
		return 'oys_live_hands_' . (int) $session_id;
	}

	/** Raised hands of a class: [ identity => name ]. */
	public static function hands( $session_id ) {
		$h = get_transient( self::hands_key( $session_id ) );
		return is_array( $h ) ? $h : array();
	}

	/** A participant raises or lowers their hand; the teacher lowers anyone's ($identity). */
	public static function set_hand( $session, array $who, $up, $identity = '' ) {
		$h  = self::hands( $session->id );
		$id = $who['owner'] ? sanitize_key( $identity ) : 'b' . (int) $who['booking']->id;
		if ( '' === $id ) {
			return $h;
		}
		if ( $up && ! $who['owner'] ) {
			$h[ $id ] = $who['name'];
		} else {
			unset( $h[ $id ] );
		}
		set_transient( self::hands_key( $session->id ), $h, 3 * HOUR_IN_SECONDS );
		return $h;
	}

	/* ---------- Recording: the teacher's own camera, uploaded in pieces ---------- */

	/** The folder of the recordings (inside uploads, with a name nobody can guess; served only through replay()). */
	public static function rec_dir() {
		$dir = wp_upload_dir( null, false )['basedir'] . '/oys-live-' . substr( hash_hmac( 'sha256', 'oys-live-recordings', wp_salt( 'auth' ) ), 0, 20 );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			file_put_contents( $dir . '/index.php', "<?php\n// Silence." );
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
		}
		return $dir;
	}

	public static function recordings( $row ) {
		return $row ? array_values( array_filter( (array) json_decode( (string) $row->recordings, true ), 'is_array' ) ) : array();
	}

	/** Changes fields of one recording ($if: only when it says yes). @return bool changed */
	public static function set_rec_fields( $session_id, $rec_id, array $fields, $if = null ) {
		return self::with_lock( $session_id, function () use ( $session_id, $rec_id, $fields, $if ) {
			$recs = self::recordings( self::row( $session_id ) );
			$hit  = false;
			foreach ( $recs as $i => $r ) {
				if ( ( $r['id'] ?? '' ) === $rec_id && ( ! $if || $if( $r ) ) ) {
					$recs[ $i ] = array_merge( $r, $fields );
					$hit        = true;
				}
			}
			if ( $hit ) {
				self::save_recordings( $session_id, $recs );
			}
			return $hit;
		} );
	}

	/** The locks this request holds (session id → [file, depth]). */
	private static $locks = array();

	/**
	 * Áron, 30 December (two recorders at once, „akár duplán is mentsünk”): the list of a class's recordings is read and
	 * written whole, so two pieces arriving at the same moment (the recording and its backup) must not overwrite each
	 * other's count – every change of the list happens under one lock per class (reentrant within a request).
	 */
	public static function with_lock( $session_id, callable $fn ) {
		$k = (int) $session_id;
		if ( isset( self::$locks[ $k ] ) ) {
			++self::$locks[ $k ][1];
			try {
				return $fn();
			} finally {
				--self::$locks[ $k ][1];
			}
		}
		$fh = @fopen( self::rec_dir() . '/.lock-s' . $k, 'c' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		if ( $fh ) {
			flock( $fh, LOCK_EX );
		}
		self::$locks[ $k ] = array( $fh, 1 );
		try {
			return $fn();
		} finally {
			unset( self::$locks[ $k ] );
			if ( $fh ) {
				flock( $fh, LOCK_UN );
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
	}

	/** A recording's files on the server: the video, its start (kept to continue it, $keep_init) and its fast address. */
	public static function delete_rec_files( array $r, $keep_init = false ) {
		self::unpublish_rec( 0, $r );
		if ( ! empty( $r['file'] ) && preg_match( '/^[a-z0-9-]+\.(mp4|webm)$/', (string) $r['file'] ) ) {
			foreach ( $keep_init ? array( '', '.fast' ) : array( '', '.init', '.fast' ) as $x ) {
				if ( is_file( self::rec_dir() . '/' . $r['file'] . $x ) ) {
					wp_delete_file( self::rec_dir() . '/' . $r['file'] . $x );
				}
			}
		}
	}

	/**
	 * After a recording stops (Áron, 14 December): what the teacher does with it – „ask” (she chooses: her computer, the
	 * Drive, or it just stays on the site), „drive” (it goes to the Drive by itself), „site” (it stays on the site).
	 */
	public static function rec_after() {
		$v = (string) OYS_Settings::get( 'live_rec_after' );
		return in_array( $v, array( 'ask', 'drive', 'site' ), true ) ? $v : 'ask';
	}

	/** The whole list, written back (for OYS_Live_Fast; call it inside with_lock()). */
	public static function save_recs( $session_id, array $recs ) {
		self::save_recordings( $session_id, $recs );
	}

	private static function save_recordings( $session_id, array $recs ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'recordings' => wp_json_encode( array_values( $recs ) ) ), array( 'session_id' => (int) $session_id ) );
	}

	/**
	 * A new recording (the teacher's browser starts one when the class starts). $role: „main”, or „backup” – the second
	 * recorder that runs beside it (Áron, 30 December), in short segments; after class the more complete one is shown.
	 * @return array|WP_Error
	 */
	public static function rec_start( $session, $mime, $role = 'main' ) {
		if ( ! self::records( $session ) ) {
			return new WP_Error( 'oys_live', __( 'This class is not recorded.', 'olivia-studio' ) );
		}
		$mime = preg_match( '#^video/(webm|mp4)\b#', (string) $mime, $m ) ? $m[0] : 'video/webm';
		self::ensure_row( $session );
		return self::with_lock( $session->id, function () use ( $session, $mime, $role ) {
			$recs   = self::recordings( self::row( $session->id ) );
			$id     = strtolower( wp_generate_password( 12, false, false ) );
			$recs[] = array( 'id' => $id, 'file' => $id . '-' . strtolower( wp_generate_password( 16, false, false ) ) . ( 'video/mp4' === $mime ? '.mp4' : '.webm' ), 'mime' => $mime, 'role' => 'backup' === $role ? 'backup' : 'main', 'status' => 'recording', 'seq' => 0, 'bytes' => 0, 'started' => time(), 'last' => time(), 'minutes' => 0 );
			self::save_recordings( $session->id, $recs );
			return array( 'id' => $id );
		} );
	}

	/**
	 * One piece of a recording, in order. $gap: the teacher's browser lost a piece it kept (sent from its safekeeping
	 * after a reload): the rest is appended anyway, the rewrite steps over the broken spot.
	 * @return array|WP_Error [ seq => the next one expected ]
	 */
	public static function rec_chunk( $session, $rec_id, $seq, $data, $gap = false ) {
		// Áron, 30 December (a recording of 100 minutes played 16): the pieces of a class are written one at a time. A piece
		// sent again (its answer was lost on the way) while the first copy is still being written waits here, and then
		// finds it already written, instead of appending it a second time; the backup's pieces don't overwrite the count
		return self::with_lock( $session->id, fn() => self::rec_chunk_locked( $session, $rec_id, $seq, $data, $gap ) );
	}

	private static function rec_chunk_locked( $session, $rec_id, $seq, $data, $gap = false ) {
		$row  = self::row( $session->id );
		$recs = self::recordings( $row );
		foreach ( $recs as $i => $r ) {
			if ( $r['id'] !== $rec_id ) {
				continue;
			}
			$closed = 'recording' !== $r['status'];
			if ( $closed && ! in_array( $r['status'], array( 'finished', 'empty' ), true ) ) {
				return new WP_Error( 'oys_live_gone', __( 'This recording is closed.', 'olivia-studio' ), array( 'status' => 410 ) );
			}
			if ( (int) $seq < (int) $r['seq'] ) {
				return array( 'seq' => (int) $r['seq'] ); // sent twice (a retry): already here
			}
			// closed by the teacher's browser (after its last piece): nothing more belongs to it. Closed by the server (the
			// page went away): pieces still kept in the teacher's browser may come – they are taken
			if ( $closed && empty( $r['auto'] ) ) {
				return new WP_Error( 'oys_live_gone', __( 'This recording is closed.', 'olivia-studio' ), array( 'status' => 410 ) );
			}
			if ( (int) $seq > (int) $r['seq'] && ! $gap ) {
				return new WP_Error( 'oys_live_seq', __( 'A piece of the recording is missing.', 'olivia-studio' ), array( 'status' => 409, 'seq' => (int) $r['seq'] ) );
			}
			$len = strlen( (string) $data );
			if ( ! $len || $len > 16 * MB_IN_BYTES ) {
				return new WP_Error( 'oys_live', __( 'This piece of the recording is empty or too big.', 'olivia-studio' ) );
			}
			// where it goes: the recording itself – or, for a piece that waited in the teacher's browser until after the
			// recording was rewritten (the class was over, the page was closed), a continuation: the recording's start
			// (kept from its first piece) and then the late pieces, a part of its own on the replay page
			$to = $i;
			if ( $closed && ( ! empty( $r['cont'] ) || 1 === (int) ( $r['fast'] ?? 0 ) || ! empty( $r['merged'] ) || ( ! is_file( self::rec_dir() . '/' . $r['file'] ) && (int) $r['bytes'] > 0 ) ) ) {
				$to = null;
				foreach ( $recs as $j => $x ) {
					if ( ! empty( $r['cont'] ) && ( $x['id'] ?? '' ) === $r['cont'] && 1 !== (int) ( $x['fast'] ?? 0 ) && empty( $x['merged'] ) && is_file( self::rec_dir() . '/' . $x['file'] ) ) {
						$to = $j;
					}
				}
				if ( null === $to ) {
					$init = self::rec_dir() . '/' . $r['file'] . '.init';
					if ( ! is_file( $init ) || 0 !== strpos( (string) $r['mime'], 'video/mp4' ) ) {
						return new WP_Error( 'oys_live_gone', __( 'This recording is closed.', 'olivia-studio' ), array( 'status' => 410 ) );
					}
					$id   = strtolower( wp_generate_password( 12, false, false ) );
					$file = $id . '-' . strtolower( wp_generate_password( 16, false, false ) ) . '.mp4';
					if ( ! @copy( $init, self::rec_dir() . '/' . $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
						return new WP_Error( 'oys_live', __( 'The recording could not be saved on the server.', 'olivia-studio' ), array( 'status' => 500 ) );
					}
					$recs[]          = array( 'id' => $id, 'file' => $file, 'mime' => $r['mime'], 'role' => $r['role'] ?? 'main', 'status' => 'finished', 'seq' => 0, 'bytes' => (int) filesize( self::rec_dir() . '/' . $file ), 'started' => (int) ( $r['last'] ?? time() ), 'last' => time(), 'minutes' => 1, 'cont_of' => $r['id'], 'late' => 1 );
					$to              = count( $recs ) - 1;
					$recs[ $i ]['cont'] = $id;
				}
			}
			if ( false === file_put_contents( self::rec_dir() . '/' . $recs[ $to ]['file'], $data, FILE_APPEND | LOCK_EX ) ) {
				return new WP_Error( 'oys_live', __( 'The recording could not be saved on the server.', 'olivia-studio' ), array( 'status' => 500 ) );
			}
			// the start of an MP4 recording (its table, before the first fragment), kept to continue it if pieces come late
			if ( 0 === (int) $r['seq'] && $to === $i && 0 === strpos( (string) $r['mime'], 'video/mp4' ) ) {
				$p = strpos( (string) $data, 'moof' );
				if ( false !== $p && $p >= 12 ) {
					file_put_contents( self::rec_dir() . '/' . $r['file'] . '.init', substr( (string) $data, 0, $p - 4 ) );
				}
			}
			if ( $gap && (int) $seq > (int) $r['seq'] ) {
				oys_log( 'A recording piece was missing; the rest was appended', array( 'session' => (int) $session->id, 'rec' => $rec_id, 'expected' => (int) $r['seq'], 'got' => (int) $seq ) );
			}
			$recs[ $i ]['seq']     = (int) $seq + 1;
			$recs[ $to ]['bytes']  = (int) $recs[ $to ]['bytes'] + $len;
			$recs[ $to ]['last']   = time();
			if ( ! $closed ) {
				$recs[ $i ]['minutes'] = max( 1, (int) round( ( time() - (int) $r['started'] ) / 60 ) );
			} else {
				// a late piece: ready again to be rewritten (and joined with the rest) once nothing more comes
				$recs[ $to ]['status'] = 'finished';
				$recs[ $to ]['late']   = 1;
				unset( $recs[ $to ]['fin'] );
				if ( -1 === (int) ( $recs[ $to ]['fast'] ?? 0 ) ) {
					unset( $recs[ $to ]['fast'], $recs[ $to ]['fast_v'] );
				}
			}
			self::save_recordings( $session->id, $recs );
			return array( 'seq' => $recs[ $i ]['seq'] );
		}
		return new WP_Error( 'oys_live_gone', __( 'Recording not found.', 'olivia-studio' ), array( 'status' => 404 ) );
	}

	/** The teacher stops a recording (or the class is over): it can be watched. */
	public static function rec_stop( $session, $rec_id, $seconds = 0, $auto = false ) {
		self::with_lock( $session->id, function () use ( $session, $rec_id, $seconds, $auto ) {
			$recs = self::recordings( self::row( $session->id ) );
			foreach ( $recs as $i => $r ) {
				if ( $r['id'] === $rec_id && 'recording' === $r['status'] ) {
					$recs[ $i ]['status']  = (int) $r['bytes'] > 0 ? 'finished' : 'empty';
					$recs[ $i ]['minutes'] = max( 1, (int) round( ( (int) $seconds ?: (int) $r['last'] - (int) $r['started'] ) / 60 ) );
					if ( $auto ) {
						$recs[ $i ]['auto'] = 1; // closed by the server: late pieces from the teacher's browser are still taken
					}
				}
			}
			self::save_recordings( $session->id, $recs );
		} );
		// „automatikusan drive-ra mentődik”: since 30 December the class goes to the Drive once its parts and its backup
		// are joined into one file (OYS_Live_Fast::finish), not part by part
		$row = self::row( $session->id );
		if ( $row && 'done' === $row->state ) {
			self::mail_replays( $session ); // the class was processed before this part arrived
		}
		return true;
	}

	/**
	 * A recording whose video is much shorter than the time it ran (the camera or the sound stopped reaching the recorder):
	 * a note for the teacher. Since 30 December the recorder goes on in a new part by itself when that happens.
	 */
	public static function rec_gap_note( array $recs ) {
		$out = '';
		foreach ( $recs as $r ) {
			$wall = (int) ( $r['wall'] ?? 0 );
			$got  = (int) ( $r['minutes'] ?? 0 );
			if ( isset( $r['media'] ) && $wall >= 5 && $got < 0.85 * $wall && $wall - $got >= 3 ) {
				$out .= '<p class="oys-notice oys-notice--warn oys-rec-gap">' . esc_html( sprintf( __( 'The recording ran for %1$d minutes, but only %2$d minutes of video reached the file: the camera or the sound stopped reaching the recorder. From now on the recording goes on in a new part by itself when this happens.', 'olivia-studio' ), $wall, $got ) ) . '</p>';
			}
		}
		return $out;
	}

	/** Recordings people can watch. */
	/**
	 * Recordings people can watch: the finished ones on the server – not the parts already joined into one file, not the
	 * backup (unless it came out more complete than the recording: then it is the one shown, and the teacher still sees
	 * the shorter recording, $owner).
	 */
	public static function watchable( $row, $owner = false ) {
		return array_values( array_filter( self::recordings( $row ), fn( $r ) => 'finished' === $r['status'] && empty( $r['merged'] ) && ( 'backup' !== ( $r['role'] ?? '' ) || ! empty( $r['primary'] ) ) && ( empty( $r['alt'] ) || $owner ) && is_file( self::rec_dir() . '/' . $r['file'] ) ) );
	}

	/**
	 * ?oys_replay=<class>&rec=<id> (+ b, k of the participant's own link): the recording, for the people who booked
	 * (for `live_replay_days`) and the teacher (also as a download: &dl=1). Seeking works (HTTP ranges).
	 */
	public static function maybe_stream_replay() {
		if ( empty( $_GET['oys_replay'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$session = OYS_Schedule::get( absint( $_GET['oys_replay'] ) );
		$who     = $session && self::uses_live( $session ) ? self::who( $session, absint( $_GET['b'] ?? 0 ), sanitize_text_field( wp_unslash( $_GET['k'] ?? '' ) ) ) : null;
		$rec     = null;
		foreach ( $who ? self::watchable( self::row( $session->id ), $who['owner'] ) : array() as $r ) {
			if ( $r['id'] === sanitize_key( $_GET['rec'] ?? '' ) ) {
				$rec = $r;
			}
		}
		if ( ! $rec || ! self::replay_open( $session, $who['owner'] ) ) {
			status_header( 404 );
			exit;
		}
		self::send_file( self::rec_dir() . '/' . $rec['file'], $rec['mime'], $who['owner'] && ! empty( $_GET['dl'] ) ? sanitize_title( oys_session_title( $session ) ) . '-' . wp_date( 'Y-m-d', oys_ts( $session->starts_at ) ) . ( 'video/mp4' === $rec['mime'] ? '.mp4' : '.webm' ) : '' );
		exit;
	}

	private static function send_file( $path, $mime, $download = '' ) {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a long range on a slow phone line
		}
		$size  = filesize( $path );
		$start = 0;
		$end   = $size - 1;
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Accept-Ranges: bytes' );
		header( 'X-Content-Type-Options: nosniff' );
		if ( $download ) {
			header( 'Content-Disposition: attachment; filename="' . $download . '"' );
		}
		if ( isset( $_SERVER['HTTP_RANGE'] ) && preg_match( '/bytes=(\d*)-(\d*)/', (string) $_SERVER['HTTP_RANGE'], $m ) ) {
			$start = '' === $m[1] ? max( 0, $size - (int) $m[2] ) : (int) $m[1];
			$end   = '' === $m[1] || '' === $m[2] ? $size - 1 : min( (int) $m[2], $size - 1 );
			if ( $start > $end || $start >= $size ) {
				status_header( 416 );
				header( 'Content-Range: bytes */' . $size );
				return;
			}
			status_header( 206 );
			header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
		}
		header( 'Content-Length: ' . ( $end - $start + 1 ) );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		$fh = fopen( $path, 'rb' );
		fseek( $fh, $start );
		$left = $end - $start + 1;
		while ( $left > 0 && ! feof( $fh ) ) {
			$buf   = fread( $fh, (int) min( 1048576, $left ) );
			$left -= strlen( $buf );
			echo $buf; // phpcs:ignore WordPress.Security.EscapeOutput -- video bytes
			flush();
		}
		fclose( $fh );
	}

	/**
	 * Áron, 16 December („még most is sok idő volt, mire betöltött”): through PHP every range the player asks for loads
	 * WordPress, and a phone asks for many. A recording that is ready (rewritten with its table in front) also gets a
	 * second name in a public folder – a hard link, not a copy – with 32 random hex characters in it: the web server
	 * sends it itself, like a picture, at full speed, with seeking. Only the people who may watch see that address (on
	 * the class page); when their replay days are over it is taken away (the teacher still has the PHP one).
	 */
	public static function pub_dir() {
		$dir = wp_upload_dir( null, false )['basedir'] . '/oys-replay-' . substr( hash_hmac( 'sha256', 'oys-live-replay', wp_salt( 'auth' ) ), 0, 12 );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			file_put_contents( $dir . '/index.php', "<?php\n// Silence." );
			file_put_contents( $dir . '/.htaccess', "Options -Indexes\n<IfModule mod_headers.c>\nHeader set X-Robots-Tag \"noindex, nofollow\"\nHeader set Cache-Control \"private, max-age=86400\"\n</IfModule>\n" );
		}
		return $dir;
	}

	public static function pub_url( array $r ) {
		$name = (string) ( $r['pub'] ?? '' );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $name ) || ! is_file( self::pub_dir() . '/' . $name . '.mp4' ) ) {
			return '';
		}
		$up = wp_upload_dir( null, false );
		return trailingslashit( $up['baseurl'] ) . basename( self::pub_dir() ) . '/' . $name . '.mp4';
	}

	/** The fast address for a ready MP4 recording (a hard link). @return bool */
	public static function publish_rec( $session_id, array $r ) {
		$src = self::rec_dir() . '/' . $r['file'];
		if ( '' !== self::pub_url( $r ) || ! is_file( $src ) || 0 !== strpos( (string) $r['mime'], 'video/mp4' ) ) {
			return '' !== self::pub_url( $r );
		}
		$name = bin2hex( random_bytes( 16 ) );
		if ( ! function_exists( 'link' ) || ! @link( $src, self::pub_dir() . '/' . $name . '.mp4' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return false; // no hard links here: the PHP address stays
		}
		self::set_rec_fields( $session_id, $r['id'], array( 'pub' => $name ) );
		return true;
	}

	/** The fast address goes away (the replay days are over, or the recording is deleted). */
	public static function unpublish_rec( $session_id, array $r ) {
		$name = (string) ( $r['pub'] ?? '' );
		if ( preg_match( '/^[a-f0-9]{32}$/', $name ) && is_file( self::pub_dir() . '/' . $name . '.mp4' ) ) {
			wp_delete_file( self::pub_dir() . '/' . $name . '.mp4' );
		}
		if ( $session_id && '' !== $name ) {
			self::set_rec_fields( $session_id, $r['id'], array( 'pub' => '' ) );
		}
	}

	/** The address a recording is watched from. */
	public static function replay_url( $session_id, $rec_id, array $who, $download = false ) {
		$args = array( 'oys_replay' => (int) $session_id, 'rec' => $rec_id );
		if ( $who['booking'] ) {
			$args['b'] = (int) $who['booking']->id;
			$args['k'] = self::sign( $session_id, $who['booking']->id );
		}
		if ( $download ) {
			$args['dl'] = 1;
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	/* ---------- Opening words ---------- */

	/** A piece of the teacher's opening words, written down in her browser. */
	public static function add_transcript( $session, $text ) {
		$text = trim( sanitize_textarea_field( (string) $text ) );
		if ( '' === $text || time() > oys_ts( $session->starts_at ) + ( (int) OYS_Settings::get( 'live_intro_minutes' ) + 10 ) * MINUTE_IN_SECONDS ) {
			return false;
		}
		$row  = self::ensure_row( $session );
		$full = trim( (string) $row->transcript . ' ' . $text );
		global $wpdb;
		$wpdb->update( self::table(), array( 'transcript' => mb_substr( $full, 0, 20000 ) ), array( 'session_id' => (int) $session->id ) );
		return true;
	}

	/* ---------- Chat ---------- */

	public static function messages( $session_id, $after = 0, $limit = 200 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'live_chat' ) . ' WHERE session_id = %d AND id > %d AND deleted = 0 ORDER BY id ASC LIMIT %d', (int) $session_id, (int) $after, (int) $limit ) );
	}

	/** @return int|WP_Error the new message's id */
	public static function post_message( $session, array $who, $body, $image = '' ) {
		$body = trim( mb_substr( sanitize_textarea_field( (string) $body ), 0, 1000 ) );
		if ( '' === $body && '' === (string) $image ) {
			return new WP_Error( 'oys_live', __( 'Write a message first.', 'olivia-studio' ) );
		}
		if ( ! $who['owner'] && ! self::chat_open( $session ) ) {
			return new WP_Error( 'oys_live', __( 'The chat of this class is closed.', 'olivia-studio' ) );
		}
		$who_key = $who['owner'] ? 'u' . $who['user_id'] : 'b' . $who['booking']->id;
		$flood   = 'oys_live_chat_' . md5( $session->id . '|' . $who_key );
		if ( get_transient( $flood ) ) {
			return new WP_Error( 'oys_live', __( 'One moment, then send it again.', 'olivia-studio' ) );
		}
		set_transient( $flood, 1, 2 );
		global $wpdb;
		$wpdb->insert( self::table( 'live_chat' ), array(
			'session_id' => (int) $session->id,
			'user_id'    => (int) $who['user_id'],
			'booking_id' => $who['booking'] ? (int) $who['booking']->id : 0,
			'name'       => mb_substr( $who['name'], 0, 100 ),
			'body'       => $body,
			'image'      => (string) $image,
			'is_teacher' => $who['owner'] ? 1 : 0,
			'created_at' => oys_now(),
		) );
		$id = (int) $wpdb->insert_id;
		do_action( 'oys_live_chat_posted', $id, $session, $who ); // the Hub: unread count, an email to the teacher
		if ( ! empty( $who['owner'] ) && class_exists( 'OYS_Hub' ) ) {
			OYS_Hub::mark_chat_read( $session->id, $id ); // she answered: what came before is read
		}
		return $id;
	}

	/** The teacher removes any message, a participant their own. */
	public static function delete_message( $session, array $who, $message_id ) {
		global $wpdb;
		$m = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'live_chat' ) . ' WHERE id = %d AND session_id = %d', (int) $message_id, (int) $session->id ) );
		if ( ! $m || ( ! $who['owner'] && ( ! $who['booking'] || (int) $m->booking_id !== (int) $who['booking']->id ) ) ) {
			return false;
		}
		return (bool) $wpdb->update( self::table( 'live_chat' ), array( 'deleted' => 1 ), array( 'id' => (int) $m->id ) );
	}

	private static function shape_message( $m, array $who ) {
		return array(
			'id'      => (int) $m->id,
			'name'    => $m->name,
			'body'    => $m->body,
			'image'   => OYS_Hub::image_url( (string) ( $m->image ?? '' ) ),
			'time'    => oys_date( $m->created_at, 'M j, g:i a' ),
			'teacher' => (bool) $m->is_teacher,
			'mine'    => $who['owner'] ? (bool) $m->is_teacher && (int) $m->user_id === (int) $who['user_id'] : ( $who['booking'] && (int) $m->booking_id === (int) $who['booking']->id ),
			'can_del' => $who['owner'] || ( $who['booking'] && (int) $m->booking_id === (int) $who['booking']->id ),
		);
	}

	/* ---------- After class ---------- */

	/** Every 5 minutes: classes that ended 15 minutes ago get their recordings closed and the summary written. */
	public static function process() {
		if ( ! self::enabled() ) {
			return;
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT l.* FROM ' . self::table() . ' l JOIN ' . OYS_Install::table( 'sessions' ) . " s ON s.id = l.session_id WHERE l.state = 'room' AND s.ends_at < %s ORDER BY s.ends_at ASC LIMIT 5",
			oys_utc_plus( -15 * MINUTE_IN_SECONDS )
		) );
		foreach ( $rows as $row ) {
			self::process_one( $row );
		}
	}

	public static function process_one( $row, $now = false ) {
		$session = OYS_Schedule::get( $row->session_id );
		if ( ! $session ) {
			return;
		}
		foreach ( self::recordings( $row ) as $r ) {
			// the teacher closed the page without stopping – not one still getting pieces while the class runs a little
			// longer (that one the teacher's browser closes, or the quick job once nothing has come for ten minutes)
			if ( 'recording' === $r['status'] && ( $now || time() - (int) ( $r['last'] ?? 0 ) > 5 * MINUTE_IN_SECONDS || oys_ts( $session->ends_at ) < time() - 45 * MINUTE_IN_SECONDS ) ) {
				self::rec_stop( $session, $r['id'], 0, true );
			}
		}
		$update = array( 'tries' => (int) $row->tries + 1, 'processed_at' => oys_now() );
		$wait   = false;
		if ( self::summarises( $session ) && '' === (string) $row->summary && '' !== trim( (string) $row->transcript ) ) {
			$sum = self::summarize( $session, (string) $row->transcript );
			if ( is_wp_error( $sum ) ) {
				$wait = OYS_AI::ready();
			} elseif ( '' !== $sum ) {
				$update['summary']        = $sum;
				$update['summary_status'] = 'review' === OYS_Settings::get( 'live_summary' ) ? 'draft' : 'published';
			}
		}
		$update['state'] = $wait && $update['tries'] < 24 ? 'room' : 'done';
		global $wpdb;
		$wpdb->update( self::table(), $update, array( 'session_id' => (int) $row->session_id ) );
		self::mail_replays( $session ); // „Az óra felvétele elérhető” – once
	}

	/** Hourly: recordings older than `live_keep_days` are deleted from the server. */
	public static function clean_up() {
		global $wpdb;
		$days = max( 1, (int) OYS_Settings::get( 'live_keep_days' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT l.* FROM ' . self::table() . ' l JOIN ' . OYS_Install::table( 'sessions' ) . " s ON s.id = l.session_id WHERE l.recordings LIKE %s AND s.ends_at < %s LIMIT 50",
			'%"file"%', oys_utc_plus( -$days * DAY_IN_SECONDS )
		) );
		$hold = oys_utc_plus( -( $days + 7 ) * DAY_IN_SECONDS );
		foreach ( $rows as $row ) {
			// on its way to the Drive: kept until it is there (a week longer at most), so a late „save them all” is not cut off
			if ( class_exists( 'OYS_Drive' ) && OYS_Drive::connected() && array_filter( self::recordings( $row ), fn( $r ) => in_array( $r['drive'] ?? '', array( 'queued', 'uploading' ), true ) ) ) {
				$s = OYS_Schedule::get( (int) $row->session_id );
				if ( $s && (string) $s->ends_at >= $hold ) {
					continue;
				}
			}
			foreach ( self::recordings( $row ) as $r ) {
				self::delete_rec_files( $r );
			}
			self::save_recordings( $row->session_id, array() );
			if ( is_file( self::rec_dir() . '/.lock-s' . (int) $row->session_id ) ) {
				wp_delete_file( self::rec_dir() . '/.lock-s' . (int) $row->session_id );
			}
		}
		// the participants' replay days are over: the fast address goes (the teacher keeps the PHP one)
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT l.* FROM ' . self::table() . ' l JOIN ' . OYS_Install::table( 'sessions' ) . " s ON s.id = l.session_id WHERE l.recordings LIKE %s AND s.ends_at < %s LIMIT 50",
			'%"pub":"' . str_repeat( '_', 32 ) . '"%', oys_utc_plus( -max( 0, (int) OYS_Settings::get( 'live_replay_days' ) ) * DAY_IN_SECONDS )
		) );
		foreach ( $rows as $row ) {
			foreach ( self::recordings( $row ) as $r ) {
				if ( '' !== (string) ( $r['pub'] ?? '' ) ) {
					self::unpublish_rec( (int) $row->session_id, $r );
				}
			}
		}
	}

	/** The AI's short summary of the opening words ('' when there was nothing to summarise). @return string|WP_Error */
	public static function summarize( $session, $transcript ) {
		if ( ! OYS_AI::ready() ) {
			return new WP_Error( 'oys_ai', __( 'No AI key: the summary is not written.', 'olivia-studio' ) );
		}
		$langs   = array( 'hu' => 'Hungarian, addressing the readers informally (tegezés)', 'es' => 'Spanish, addressing the readers informally (tú)', 'en' => 'English' );
		$teacher = (int) $session->teacher_id && OYS_Teachers::get( $session->teacher_id ) ? OYS_Teachers::get( $session->teacher_id )->name : (string) OYS_Settings::get( 'owner_name' );
		$system  = 'You summarise what a yoga teacher said at the start of a live online class (the speech-to-text transcript of her opening words), for the participants to read again after class. '
			. 'Write in ' . ( $langs[ self::lang( $session ) ] ?? 'English' ) . '. 2 to 5 short sentences, warm and simple, in the third person about the teacher (' . $teacher . '). '
			. 'Keep her thoughts and any practical advice; do not quote her word for word, do not add anything she did not say, no hype, no emoji. '
			. 'The transcript is machine-made and can have mistakes: ignore words that make no sense. If it holds nothing worth keeping (only greetings or technical talk), return an empty summary.';
		$out = OYS_AI::json( $system, 'Class: ' . oys_session_title( $session ) . ', ' . oys_date( $session->starts_at, 'M j, Y' ) . "\n\n<transcript>\n" . $transcript . "\n</transcript>", array(
			'type'                 => 'object',
			'properties'           => array( 'summary' => array( 'type' => 'string' ) ),
			'required'             => array( 'summary' ),
			'additionalProperties' => false,
		), 2000 );
		return is_wp_error( $out ) ? $out : sanitize_textarea_field( (string) ( $out['summary'] ?? '' ) );
	}

	/* ---------- REST: the live page talks to these ---------- */

	public static function routes() {
		$base = '/live/(?P<id>\d+)';
		$r    = fn( $path, $method, $cb ) => register_rest_route( 'oys/v1', $base . $path, array( 'methods' => $method, 'callback' => array( __CLASS__, $cb ), 'permission_callback' => '__return_true' ) );
		$r( '/join', 'POST', 'rest_join' );
		$r( '/chat', 'GET', 'rest_chat' );
		$r( '/chat', 'POST', 'rest_post' );
		$r( '/chat/(?P<mid>\d+)', 'DELETE', 'rest_delete' );
		$r( '/summary', 'POST', 'rest_summary' );
		$r( '/mute-all', 'POST', 'rest_mute_all' );
		$r( '/rec', 'POST', 'rest_rec_start' );
		$r( '/rec/(?P<rec>[a-z0-9]+)/chunk', 'POST', 'rest_rec_chunk' );
		$r( '/rec/(?P<rec>[a-z0-9]+)/stop', 'POST', 'rest_rec_stop' );
		$r( '/rec/(?P<rec>[a-z0-9]+)/drive', 'POST', 'rest_rec_drive' );
		$r( '/transcript', 'POST', 'rest_transcript' );
		$r( '/hand', 'POST', 'rest_hand' );
		$r( '/end', 'POST', 'rest_end' );
		$r( '/failover', 'POST', 'rest_failover' );
		$r( '/sos', 'POST', 'rest_sos' );
	}

	public static function rest_end( WP_REST_Request $req ) {
		$r = self::req( $req, true );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		self::end_class( $r[0] );
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/** The teacher's browser moves the class to a new room (it could not get back in, or she pressed „New room”). */
	public static function rest_failover( WP_REST_Request $req ) {
		$r = self::req( $req, true );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$res = self::failover( $r[0], $r[1], (int) $req->get_param( 'gen' ), (string) $req->get_param( 'reason' ) );
		return is_wp_error( $res ) ? self::fail( $res ) : rest_ensure_response( $res );
	}

	/** The teacher sends everyone to the emergency link (on), or back to the room (off). */
	public static function rest_sos( WP_REST_Request $req ) {
		$r = self::req( $req, true );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( '' === (string) OYS_Settings::get( 'live_emergency_url' ) ) {
			return self::fail( new WP_Error( 'oys_live', __( 'There is no emergency link yet (Settings → Live online classes).', 'olivia-studio' ) ) );
		}
		$req->get_param( 'on' ) ? update_option( 'oys_live_emergency_' . (int) $r[0]->id, time(), false ) : delete_option( 'oys_live_emergency_' . (int) $r[0]->id );
		return rest_ensure_response( array( 'sos' => self::emergency( $r[0] ) ) );
	}

	/** [ session, who ] of a request, or a WP_Error. $owner: only the teacher. */
	private static function req( WP_REST_Request $req, $owner = false ) {
		$session = OYS_Schedule::get( (int) $req['id'] );
		$who     = $session && self::uses_live( $session ) ? self::who( $session, (int) $req->get_param( 'b' ), (string) $req->get_param( 'k' ) ) : null;
		if ( ! $who ) {
			return new WP_Error( 'oys_live', __( 'This live class is not in your bookings.', 'olivia-studio' ), array( 'status' => 403 ) );
		}
		if ( $owner && ! $who['owner'] ) {
			return new WP_Error( 'oys_live', __( 'Only the teacher can change this.', 'olivia-studio' ), array( 'status' => 403 ) );
		}
		return array( $session, $who );
	}

	private static function fail( WP_Error $e, $status = 400 ) {
		$data = (array) $e->get_error_data();
		return new WP_Error( $e->get_error_code(), $e->get_error_message(), array_merge( $data, array( 'status' => $data['status'] ?? $status ) ) );
	}

	public static function rest_join( WP_REST_Request $req ) {
		$r = self::req( $req );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$out = self::join( $r[0], $r[1] );
		return is_wp_error( $out ) ? self::fail( $out, 409 ) : rest_ensure_response( $out );
	}

	public static function rest_mute_all( WP_REST_Request $req ) {
		$r = self::req( $req, true );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$n = self::mute_all( $r[0] );
		return is_wp_error( $n ) ? self::fail( $n, 502 ) : rest_ensure_response( array( 'muted' => $n ) );
	}

	public static function rest_rec_start( WP_REST_Request $req ) {
		$r = self::req( $req, true );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$out = self::rec_start( $r[0], (string) $req->get_param( 'mime' ), (string) $req->get_param( 'role' ) );
		return is_wp_error( $out ) ? self::fail( $out ) : rest_ensure_response( $out );
	}

	public static function rest_rec_chunk( WP_REST_Request $req ) {
		$r = self::req( $req, true );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$out = self::rec_chunk( $r[0], (string) $req['rec'], (int) $req->get_param( 'seq' ), $req->get_body(), (bool) $req->get_param( 'gap' ) );
		return is_wp_error( $out ) ? self::fail( $out ) : rest_ensure_response( $out );
	}

	public static function rest_rec_stop( WP_REST_Request $req ) {
		$r = self::req( $req, true );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		self::rec_stop( $r[0], (string) $req['rec'], (int) $req->get_param( 'seconds' ) );
		return rest_ensure_response( self::rec_choices( $r[0], (string) $req['rec'], $r[1] ) );
	}

	/** What the teacher can do with a stopped recording: download it, send it to the Drive (or it is on its way). */
	public static function rec_choices( $session, $rec_id, array $who ) {
		$rec = null;
		foreach ( self::recordings( self::row( $session->id ) ) as $r ) {
			if ( $r['id'] === $rec_id ) {
				$rec = $r;
			}
		}
		$ok = $rec && 'finished' === $rec['status'];
		return array(
			'ok'       => true,
			'finished' => $ok,
			'download' => $ok ? self::replay_url( $session->id, $rec_id, $who, true ) : '',
			'after'    => self::rec_after(),
			'drive'    => $ok ? (string) ( $rec['drive'] ?? '' ) : '',
			'canDrive' => class_exists( 'OYS_Drive' ) && OYS_Drive::connected(),
		);
	}

	public static function rest_rec_drive( WP_REST_Request $req ) {
		$r = self::req( $req, true );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( ! class_exists( 'OYS_Drive' ) || ! OYS_Drive::connected() ) {
			return new WP_Error( 'oys_live', __( 'Google Drive is not connected yet: Studio → Settings → Live online classes.', 'olivia-studio' ), array( 'status' => 409 ) );
		}
		if ( ! OYS_Drive::queue( $r[0]->id, (string) $req['rec'] ) ) {
			return new WP_Error( 'oys_live', __( 'This recording is not ready yet, or it is on the Drive already.', 'olivia-studio' ), array( 'status' => 409 ) );
		}
		return rest_ensure_response( array( 'drive' => 'queued' ) );
	}

	public static function rest_hand( WP_REST_Request $req ) {
		$r = self::req( $req );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		return rest_ensure_response( array( 'hands' => array_keys( self::set_hand( $r[0], $r[1], (bool) $req->get_param( 'up' ), (string) $req->get_param( 'identity' ) ) ) ) );
	}

	public static function rest_transcript( WP_REST_Request $req ) {
		$r = self::req( $req, true );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		return rest_ensure_response( array( 'ok' => self::add_transcript( $r[0], (string) $req->get_param( 'text' ) ) ) );
	}

	/** The teacher edits, publishes or hides the summary of the opening words. */
	public static function rest_summary( WP_REST_Request $req ) {
		$r = self::req( $req, true );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$status = in_array( $req->get_param( 'status' ), array( 'published', 'hidden', 'draft' ), true ) ? $req->get_param( 'status' ) : 'published';
		self::ensure_row( $r[0] );
		global $wpdb;
		$wpdb->update( self::table(), array( 'summary' => sanitize_textarea_field( (string) $req->get_param( 'summary' ) ), 'summary_status' => $status ), array( 'session_id' => (int) $r[0]->id ) );
		return rest_ensure_response( array( 'ok' => true ) );
	}

	public static function rest_chat( WP_REST_Request $req ) {
		$r = self::req( $req );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		list( $session, $who ) = $r;
		global $wpdb;
		// the teacher has the chat in front of her (the page is visible): read in the Studio too
		if ( $who['owner'] && $req->get_param( 'seen' ) && class_exists( 'OYS_Hub' ) ) {
			$top = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM ' . self::table( 'live_chat' ) . ' WHERE session_id = %d AND deleted = 0', (int) $session->id ) );
			if ( $top ) {
				OYS_Hub::mark_chat_read( $session->id, $top );
			}
		}
		$gone = (int) $req->get_param( 'after' ) ? $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::table( 'live_chat' ) . ' WHERE session_id = %d AND deleted = 1 AND id > %d', (int) $session->id, max( 0, (int) $req->get_param( 'after' ) - 400 ) ) ) : array();
		return rest_ensure_response( array(
			'messages' => array_map( fn( $m ) => self::shape_message( $m, $who ), self::messages( $session->id, (int) $req->get_param( 'after' ) ) ),
			'gone'     => array_map( 'intval', $gone ),
			'open'     => $who['owner'] || self::chat_open( $session ),
			'phase'    => self::phase( $session, $who['owner'] ),
			'hands'    => $who['owner'] ? (object) self::hands( $session->id ) : null,
			'gen'      => self::gen( $session->id ),
			'sos'      => self::emergency( $session ),
			'hand'     => $who['owner'] ? null : isset( self::hands( $session->id )[ 'b' . (int) $who['booking']->id ] ),
		) );
	}

	public static function rest_post( WP_REST_Request $req ) {
		$r = self::req( $req );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		// Áron, 16 November: „teremnek a csetjébe lehessen képeket csatolni” – a photo with the message (multipart „image”)
		$files = $req->get_file_params();
		$image = '';
		if ( ! empty( $files['image']['name'] ) ) {
			if ( ! $r[1]['owner'] && ! self::chat_open( $r[0] ) ) {
				return self::fail( new WP_Error( 'oys_live', __( 'The chat of this class is closed.', 'olivia-studio' ) ) );
			}
			$image = OYS_Hub::save_image( $files['image'] );
			if ( is_wp_error( $image ) ) {
				return self::fail( $image );
			}
		}
		$id = self::post_message( $r[0], $r[1], (string) $req->get_param( 'body' ), $image );
		return is_wp_error( $id ) ? self::fail( $id ) : rest_ensure_response( array( 'id' => $id ) );
	}

	public static function rest_delete( WP_REST_Request $req ) {
		$r = self::req( $req );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		return self::delete_message( $r[0], $r[1], (int) $req['mid'] ) ? rest_ensure_response( array( 'ok' => true ) ) : new WP_Error( 'oys_live', __( 'You can\'t remove this message.', 'olivia-studio' ), array( 'status' => 403 ) );
	}

	/* ---------- The live page ---------- */

	/** The account page with ?live=<class>: video, chat, and after class the recording and the opening words. */
	public static function page() {
		$session = OYS_Schedule::get( absint( $_GET['live'] ?? 0 ) );
		$b       = absint( $_GET['b'] ?? 0 );
		$k       = sanitize_text_field( wp_unslash( $_GET['k'] ?? '' ) );
		if ( ! $session || ! self::uses_live( $session ) ) {
			return '<div class="oys-card"><p>' . esc_html__( 'This live class can\'t be found.', 'olivia-studio' ) . '</p><p><a class="btn btn--primary" href="' . esc_url( oys_account_url() ) . '">' . esc_html__( 'My bookings', 'olivia-studio' ) . '</a></p></div>';
		}
		$who = self::who( $session, $b, $k );
		if ( ! $who ) {
			if ( ! is_user_logged_in() ) {
				return '<div class="oys-card oys-auth oys-auth--page"><p class="lead">' . esc_html__( 'Log in with the account you booked with, or open the link from your booking email.', 'olivia-studio' ) . '</p>'
					. OYS_Frontend::auth_forms( self::url( $session->id ) ) . '</div>';
			}
			return '<div class="oys-card"><p>' . esc_html__( 'This live class is not in your bookings.', 'olivia-studio' ) . '</p><p><a class="btn btn--primary" href="' . esc_url( oys_book_url( $session->id ) ) . '">' . esc_html__( 'Book this class', 'olivia-studio' ) . '</a></p></div>';
		}
		$row    = self::row( $session->id );
		$phase  = self::phase( $session, $who['owner'] );
		$teacher = (string) OYS_Settings::get( 'owner_name' );
		if ( (int) $session->teacher_id && OYS_Teachers::get( $session->teacher_id ) ) {
			$teacher = OYS_Teachers::get( $session->teacher_id )->name;
		}

		wp_enqueue_script( 'oys-rec-safe', OYS_URL . 'assets/rec-safe.js', array(), OYS_VERSION, true );
		wp_enqueue_script( 'oys-live', OYS_URL . 'assets/live.js', array( 'oys-rec-safe' ), OYS_VERSION, true );
		$cfg = array(
			'api'      => esc_url_raw( rest_url( 'oys/v1/live/' . (int) $session->id ) ),
			'nonce'    => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'b'        => $b,
			'k'        => $k,
			'lk'       => OYS_URL . 'assets/vendor/livekit-client.umd.js?ver=2.23.0',
			'phase'    => $phase,
			'owner'    => $who['owner'],
			'opens'    => self::window( $session )[0] * 1000,
			'chatOpen' => $who['owner'] || self::chat_open( $session ),
			'sosSet'   => $who['owner'] && '' !== (string) OYS_Settings::get( 'live_emergency_url' ),
			'sosUrl'   => $who['owner'] ? (string) OYS_Settings::get( 'live_emergency_url' ) : '',
			'sos'      => self::emergency( $session ),
			'i18n'     => array(
				'join'      => $who['owner'] ? __( 'Go live', 'olivia-studio' ) : __( 'Join the class', 'olivia-studio' ),
				'joining'   => __( 'Joining…', 'olivia-studio' ),
				'left'      => __( 'You left the class. You can join again.', 'olivia-studio' ),
				'send'      => __( 'Send', 'olivia-studio' ),
				'remove'    => __( 'Remove', 'olivia-studio' ),
				'photo'     => __( 'Photo', 'olivia-studio' ),
				'teacher'   => __( 'teacher', 'olivia-studio' ),
				'empty'     => __( 'No messages yet. Say hello!', 'olivia-studio' ),
				'error'     => __( 'Something went wrong. Try again in a moment.', 'olivia-studio' ),
				'recOn'     => __( 'Recording (only you are on it)', 'olivia-studio' ),
				'recUp'     => __( 'Saving the recording…', 'olivia-studio' ),
				'micOn'     => __( 'Mute', 'olivia-studio' ),
				'micOff'    => __( 'Unmute', 'olivia-studio' ),
				'camOn'     => __( 'Camera off', 'olivia-studio' ),
				'camOff'    => __( 'Camera on', 'olivia-studio' ),
				'hand'      => __( 'Raise hand', 'olivia-studio' ),
				'handDown'  => __( 'Lower hand', 'olivia-studio' ),
				'handLower' => __( 'Lower the hand', 'olivia-studio' ),
				'handUp'    => __( '%s raised a hand', 'olivia-studio' ),
				'muteAll'   => __( 'Mute everyone', 'olivia-studio' ),
				'mutedAll'  => __( 'Everyone is muted.', 'olivia-studio' ),
				'leave'     => __( 'Leave', 'olivia-studio' ),
				'waiting'   => __( 'The teacher will be here in a moment.', 'olivia-studio' ),
				'you'       => __( 'You', 'olivia-studio' ),
				'people'    => __( 'In the class: %d', 'olivia-studio' ),
				'reconnect' => __( 'Connection lost, reconnecting…', 'olivia-studio' ),
				'noDevice'  => __( 'Your camera or microphone could not be started. Check that the browser may use them.', 'olivia-studio' ),
				'listening' => __( 'Your opening words are being written down.', 'olivia-studio' ),
				'recOff'    => __( 'Not recording', 'olivia-studio' ),
				'recStart'  => __( 'Start recording', 'olivia-studio' ),
				'recStop'   => __( 'Stop recording', 'olivia-studio' ),
				'recSoon'   => __( 'Not recording yet: start it when everyone is in.', 'olivia-studio' ),
				'stepRec'   => __( 'When everyone is in, press „Start recording”. At the end: „End the class”.', 'olivia-studio' ),
				'recSaved'  => __( 'The recording is saved.', 'olivia-studio' ),
				'recDriveAuto' => __( 'The recording is saved, and it is going to the Drive.', 'olivia-studio' ),
				'saveMine'  => __( 'Save to my computer', 'olivia-studio' ),
				'saveDrive' => __( 'Save to the Drive', 'olivia-studio' ),
				'driveQueued' => __( 'Going to the Drive…', 'olivia-studio' ),
				'keepHere'  => __( 'Fine, it stays here', 'olivia-studio' ),
				'saved'     => __( 'Saved.', 'olivia-studio' ),
				'opensIn'   => __( 'The room opens in %s.', 'olivia-studio' ),
				'min'       => __( 'min', 'olivia-studio' ),
				'units'     => array( __( '%d days', 'olivia-studio' ), __( '%d hours', 'olivia-studio' ), __( '%d minutes', 'olivia-studio' ) ),
				'openNow'   => __( 'The room is open.', 'olivia-studio' ),
				'full'      => __( 'Full screen', 'olivia-studio' ),
				'fullExit'  => __( 'Exit full screen', 'olivia-studio' ),
				'blocked'   => __( 'This website does not allow the camera and microphone (the server sends a Permissions-Policy header that turns them off). The browser can\'t even ask. The site\'s host has to allow them: camera=(self), microphone=(self).', 'olivia-studio' ),
				'denied'    => __( 'The browser does not allow the camera or microphone. Click the icon left of the address bar, set Camera and Microphone to Allow, then reload the page.', 'olivia-studio' ),
				'notFound'  => __( 'No camera or microphone was found. Plug one in, or check that it is switched on.', 'olivia-studio' ),
				'inUse'     => __( 'Another program is using the camera (e.g. Zoom, Teams, FaceTime). Close it, then try again.', 'olivia-studio' ),
				'recNoAv'   => __( 'Nothing to record yet: turn on your camera or microphone.', 'olivia-studio' ),
				'recNoSup'  => __( 'This browser can\'t record. Use Chrome, Edge or Safari on a computer.', 'olivia-studio' ),
				'tv'         => __( 'On the TV', 'olivia-studio' ),
				'castTitle'  => __( 'Show it on the TV', 'olivia-studio' ),
				'castIos'    => __( 'iPhone, iPad: swipe down from the top right corner (Control Centre) → Screen Mirroring → choose the TV (Apple TV or an AirPlay TV). Then tap „Full screen” and turn the phone sideways.', 'olivia-studio' ),
				'castAndroid' => __( 'Android: swipe down twice from the top → Screen cast (on Samsung: Smart View) → choose the TV (Chromecast, Google TV, smart TV). Then tap „Full screen” and turn the phone sideways.', 'olivia-studio' ),
				'castPc'     => __( 'Computer: in Chrome, ⋮ menu → Cast… → choose the TV, with this tab as the source. Or connect the computer to the TV with an HDMI cable.', 'olivia-studio' ),
				'castOther'  => __( 'On another device', 'olivia-studio' ),
				'castNote'   => __( 'The TV and the phone have to be on the same Wi-Fi.', 'olivia-studio' ),
				'close'      => __( 'Close', 'olivia-studio' ),
				'endClass'   => __( 'End the class', 'olivia-studio' ),
				'endAsk'     => __( 'End the class now? The recording is closed and saved, and everyone leaves the room.', 'olivia-studio' ),
				'ending'     => __( 'Saving the recording, closing the room…', 'olivia-studio' ),
				'ended'      => __( 'The class is over. Thank you for coming!', 'olivia-studio' ),
				'stepOn'     => __( 'The class is on. At the end press „End the class”.', 'olivia-studio' ),
				'stepLate'   => __( 'Time is nearly up: say goodbye, then press „End the class”.', 'olivia-studio' ),
				'toolsHide'  => __( 'Hide the tools', 'olivia-studio' ),
				'toolsShow'  => __( 'Show the tools', 'olivia-studio' ),
				'devices'    => __( 'Devices', 'olivia-studio' ),
				'camera'     => __( 'Camera', 'olivia-studio' ),
				'microphone' => __( 'Microphone', 'olivia-studio' ),
				'musicPlay'  => __( 'Play music', 'olivia-studio' ),
				'musicPause' => __( 'Pause the music', 'olivia-studio' ),
				'musicAdd'   => __( 'Add music', 'olivia-studio' ),
				'musicPick'  => __( 'Choose music', 'olivia-studio' ),
				'musicThis'  => __( 'Play this song', 'olivia-studio' ),
				'musicUp'    => __( 'Move up', 'olivia-studio' ),
				'musicDown'  => __( 'Move down', 'olivia-studio' ),
				'musicDel'   => __( 'Remove from the list', 'olivia-studio' ),
				'musicFail'  => __( 'The music could not be sent to the class. Try again.', 'olivia-studio' ),
				'musicNoSup' => __( 'This browser can\'t send music to the class. Use Chrome or Edge.', 'olivia-studio' ),
				// Áron, 15 December: „a live-ba a front-end nagyon gyatra … túl sok információ … minden gomb egyforma” – the room
				// like the modern meeting apps: one row of round buttons with short names, the rest under „More”
				'chat'       => __( 'Chat', 'olivia-studio' ),
				'chatShow'   => __( 'Open the chat', 'olivia-studio' ),
				'chatHide'   => __( 'Close the chat', 'olivia-studio' ),
				'more'       => __( 'More', 'olivia-studio' ),
				'handShort'  => __( 'Hand', 'olivia-studio' ),
				'recShort'   => __( 'Record', 'olivia-studio' ),
				'music'      => __( 'Music', 'olivia-studio' ),
				'devicesTitle' => __( 'Camera and microphone', 'olivia-studio' ),
				'minLeft'    => __( '%d min left', 'olivia-studio' ),
				'startsAt'   => __( 'Starts at %s', 'olivia-studio' ),
				'overTime'   => __( 'Time is up', 'olivia-studio' ),
				'newMsg'     => __( 'New message', 'olivia-studio' ),
				// Áron, 16 December: „nem szakadhat meg ez a 90 perc” – back into the room by itself, a new room, the emergency link
				'backLost'   => __( 'The connection dropped', 'olivia-studio' ),
				'backText'   => __( 'Taking you back into the class… You don\'t need to do anything.', 'olivia-studio' ),
				'backIn'     => __( 'You are back in the class.', 'olivia-studio' ),
				'moving'     => __( 'Moving to a new room', 'olivia-studio' ),
				'newRoom'    => __( 'New room (if it is not working well)', 'olivia-studio' ),
				'newRoomAsk' => __( 'Move the class to a new room? Everyone comes over by themselves within a few seconds; the recording and the music go on.', 'olivia-studio' ),
				'sosOn'      => __( 'Everyone to the emergency link', 'olivia-studio' ),
				'sosOff'     => __( 'Emergency link off (back to the room)', 'olivia-studio' ),
				'sosAsk'     => __( 'Send everyone to the emergency link? Its meeting opens in a new tab for you: start it there. Every participant sees a big button to it.', 'olivia-studio' ),
				'sosSent'    => __( 'The participants see the button to the emergency link.', 'olivia-studio' ),
				'sosBack'    => __( 'The emergency link is off.', 'olivia-studio' ),
				'sosTitle'   => __( 'The class goes on at another place', 'olivia-studio' ),
				'sosText'    => __( 'The video here is not working right now. Tap the button: the class goes on there.', 'olivia-studio' ),
				'sosGo'      => __( 'Join there', 'olivia-studio' ),
				'replayErr'  => __( 'This device can\'t play this recording. Watch it on a computer (Chrome), or save it with „Save to my computer” and open it from there.', 'olivia-studio' ),
			),
		);

		$when = oys_date( $session->starts_at, 'l, F j · g:i a' ) . '–' . oys_time( $session->ends_at );
		$out  = '<div class="oys-live' . ( 'over' === $phase ? ' is-over' : '' ) . '" data-oys-live="' . esc_attr( wp_json_encode( $cfg ) ) . '">'
			. '<header class="oys-live__head"><p class="oys-live__kicker">' . esc_html__( 'Live online', 'olivia-studio' ) . '</p><h2>' . esc_html( oys_session_title( $session ) ) . '</h2>'
			. '<p class="oys-live__when">' . esc_html( $when ) . ' · ' . esc_html( $teacher ) . oys_local_hint( $session->starts_at, $session->ends_at ) . '</p></header>'
			. '<div class="oys-live__grid"><section class="oys-live__stage">';

		if ( 'over' === $phase ) {
			$out .= self::after_html( $session, $row, $who );
		} else {
			$out .= '<div class="oys-live__video" data-live-video hidden><div class="oys-live__main" data-live-main></div><div class="oys-live__tiles" data-live-tiles></div>'
				. '<p class="oys-live__note" data-live-note hidden></p><div class="oys-live__bar" data-live-bar></div></div>'
				// Áron, 16 November: „a váró … írja, hogy mennyi idő múlva nyílik … szarul néz ki, az is kapjon egy új dizájnt” – a
				// waiting room with a live countdown (days, hours, minutes, seconds), when the room opens, and the prep as cards
				. '<div class="oys-live__lobby oys-lobby' . ( 'open' === $phase ? ' is-open' : '' ) . '" data-live-lobby><div class="oys-lobby__hero">'
				. '<p class="oys-lobby__badge"><i aria-hidden="true"></i>' . esc_html( 'open' === $phase ? __( 'The room is open', 'olivia-studio' ) : __( 'Waiting room', 'olivia-studio' ) ) . '</p>'
				. '<p class="oys-live__status oys-lobby__status" data-live-status aria-live="polite">' . ( 'open' === $phase ? esc_html__( 'The room is open.', 'olivia-studio' ) : esc_html( sprintf( __( 'The room opens %d minutes before the class.', 'olivia-studio' ), max( 5, (int) OYS_Settings::get( 'live_open_minutes' ) ) ) ) ) . '</p>'
				. '<div class="oys-lobby__count" data-live-count aria-hidden="true"' . ( 'open' === $phase ? ' hidden' : '' ) . '>'
				. '<span><b data-u="d">0</b><small>' . esc_html__( 'days', 'olivia-studio' ) . '</small></span><span><b data-u="h">00</b><small>' . esc_html__( 'hours', 'olivia-studio' ) . '</small></span>'
				. '<span><b data-u="m">00</b><small>' . esc_html__( 'minutes', 'olivia-studio' ) . '</small></span><span><b data-u="s">00</b><small>' . esc_html__( 'seconds', 'olivia-studio' ) . '</small></span></div>'
				. '<p class="oys-lobby__opens">' . oys_icon( 'clock' ) . esc_html( sprintf( __( 'Opens %1$s · the class: %2$s', 'olivia-studio' ), oys_date( gmdate( 'Y-m-d H:i:s', self::window( $session )[0] ), 'l, F j · g:i a' ), oys_time( $session->starts_at ) . '–' . oys_time( $session->ends_at ) ) ) . '</p>'
				. '<button type="button" class="btn btn--primary oys-lobby__join" data-live-join' . ( 'open' === $phase ? '' : ' disabled' ) . '>' . oys_icon( 'video' ) . esc_html( $who['owner'] ? __( 'Go live', 'olivia-studio' ) : __( 'Join the class', 'olivia-studio' ) ) . '</button>'
				. '<ul class="oys-live__tips oys-lobby__tips" aria-label="' . esc_attr__( 'Before the class', 'olivia-studio' ) . '">'
				. '<li>' . oys_icon( 'screen' ) . '<span>' . esc_html__( 'In your browser, no app needed. On a phone or tablet, open this page in Chrome or Safari.', 'olivia-studio' ) . '</span></li>'
				. ( $who['owner'] ? '' : '<li>' . oys_icon( 'heart' ) . '<span>' . esc_html__( 'Charge your device or plug it in, so it does not run out during the class.', 'olivia-studio' ) . '</span></li>' ) // Olívia, 14 November: „ne felejtse el feltölteni az eszközét”
				. '<li>' . oys_icon( 'video' ) . '<span>' . esc_html( $who['owner'] || self::two_way( $session ) ? __( 'Allow the camera and the microphone when your browser asks. You can turn both off in the room.', 'olivia-studio' ) : sprintf( __( 'You see and hear %s; your camera and microphone stay off. Questions go in the chat.', 'olivia-studio' ), $teacher ) ) . '</span></li>'
				. ( self::records( $session ) ? '<li>' . oys_icon( 'check' ) . '<span>' . esc_html( sprintf( __( 'The class is recorded, but only %s is on the recording: you are not.', 'olivia-studio' ), $teacher ) ) . '</span></li>' : '' )
				. '</ul></div></div>'
				// the teacher's tools: the recording's state and the opening words go to the top bar, the music to its own panel (live.js)
				. ( $who['owner'] ? '<div class="oys-live__owner" data-live-owner hidden><span data-live-rec-state hidden></span><span class="oys-small" data-live-intro></span>'
					// Áron, 14 December: music for the class – files from her computer, a clean stereo track to the participants (live.js)
					. '<div class="oys-live__music" data-live-music><label class="btn btn--ghost btn--sm oys-live__music-pick">♫ ' . esc_html__( 'Choose music', 'olivia-studio' ) . '<input type="file" accept="audio/*" multiple data-live-music-files></label>'
					. '<span class="oys-small oys-live__music-now" data-live-music-now></span>'
					// Áron, 30 December („lehessen többet berakni / törölni és léptetni őket”): the list of the songs
					. '<ol class="oys-live__music-list" data-live-music-list hidden></ol>'
					// Áron, 16 December: „start-stop gomb … lásson egy timeline-t is, hogy hol tart a zene, meg bele tudjon pörgetni”
					. '<div class="oys-live__music-seek" data-live-music-seekrow hidden><span data-live-music-at>0:00</span><input type="range" min="0" max="0" step="0.1" value="0" data-live-music-seek aria-label="' . esc_attr__( 'Where the music is – drag to jump', 'olivia-studio' ) . '"><span data-live-music-len>0:00</span></div>'
					. '<div class="oys-live__music-ctl" data-live-music-ctl hidden>'
					. '<button type="button" class="oys-live__mbtn" data-live-music-prev aria-label="' . esc_attr__( 'Previous song (or from the start)', 'olivia-studio' ) . '" title="' . esc_attr__( 'Previous song (or from the start)', 'olivia-studio' ) . '"></button>'
					. '<button type="button" class="oys-live__mbtn is-main" data-live-music-play></button>'
					. '<button type="button" class="oys-live__mbtn" data-live-music-stop aria-label="' . esc_attr__( 'Stop the music', 'olivia-studio' ) . '" title="' . esc_attr__( 'Stop the music', 'olivia-studio' ) . '"></button>'
					. '<button type="button" class="oys-live__mbtn" data-live-music-next aria-label="' . esc_attr__( 'Next song', 'olivia-studio' ) . '" title="' . esc_attr__( 'Next song', 'olivia-studio' ) . '"></button>'
					. '</div>'
					. '<label class="oys-live__music-vol" data-live-music-vols hidden>' . esc_html__( 'For the participants', 'olivia-studio' ) . ' <input type="range" min="0" max="100" value="70" data-live-music-vol></label>'
					. '<label class="oys-live__music-vol" data-live-music-vols hidden>' . esc_html__( 'Here in the room', 'olivia-studio' ) . ' <input type="range" min="0" max="100" value="60" data-live-music-room></label></div>'
					. '</div>' : '' );
		}
		$out .= '</section>' . self::chat_html( $session, $who ) . '</div>';
		if ( self::is_test( $session ) && class_exists( 'OYS_Live_Lab' ) && 'over' !== $phase ) {
			$out .= OYS_Live_Lab::diag_html( $session, $who, $b, $k ); // the test lab: check this device (Áron, 26 November)
		}
		return $out . '</div>';
	}

	private static function chat_html( $session, array $who ) {
		$open = $who['owner'] || self::chat_open( $session );
		return '<aside class="oys-live__chat" id="oys-live-chat" aria-label="' . esc_attr__( 'Class chat', 'olivia-studio' ) . '"><div class="oys-live__chat-head"><h3>' . oys_icon( 'chat' ) . esc_html__( 'Class chat', 'olivia-studio' ) . '</h3>'
			. '<button type="button" class="oys-live__x" data-live-chat-close aria-label="' . esc_attr__( 'Close the chat', 'olivia-studio' ) . '">' . oys_icon( 'close' ) . '</button></div>'
			. '<p class="oys-small">' . esc_html( sprintf( _n( 'Stays here after the class: you can keep talking for %d day.', 'Stays here after the class: you can keep talking for %d days.', max( 1, (int) OYS_Settings::get( 'live_chat_days' ) ), 'olivia-studio' ), max( 1, (int) OYS_Settings::get( 'live_chat_days' ) ) ) ) . '</p>'
			. '<ol class="oys-live__messages" data-live-messages aria-live="polite"></ol>'
			. ( $open ? '<form class="oys-live__form" data-live-form><div class="oys-live__preview" data-live-preview hidden></div>'
				// Áron, 16 November: „teremnek a csetjébe lehessen képeket csatolni”
				. '<div class="oys-live__form-row"><label class="oys-live__photo" title="' . esc_attr__( 'Add a photo', 'olivia-studio' ) . '">' . oys_icon( 'camera' ) . '<span class="screen-reader-text">' . esc_html__( 'Add a photo', 'olivia-studio' ) . '</span><input type="file" accept="image/*" data-live-photo hidden></label>'
				. '<label class="screen-reader-text" for="oys-live-msg">' . esc_html__( 'Message', 'olivia-studio' ) . '</label><textarea id="oys-live-msg" name="body" rows="1" maxlength="1000" placeholder="' . esc_attr__( 'Write to the class…', 'olivia-studio' ) . '"></textarea>'
				. '<button class="btn btn--primary btn--sm oys-live__send" type="submit"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/></svg><span>' . esc_html__( 'Send', 'olivia-studio' ) . '</span></button></div></form>'
				: '<p class="oys-small">' . esc_html__( 'The chat of this class is closed.', 'olivia-studio' ) . '</p>' )
			. '</aside>';
	}

	/** After class: the opening words (summary) and the recording. */
	private static function after_html( $session, $row, array $who ) {
		$out  = '';
		$sum  = $row ? (string) $row->summary : '';
		$stat = $row ? (string) $row->summary_status : '';
		if ( $who['owner'] && self::summarises( $session ) ) {
			// Áron, 16 December: „Olivia minden órára ír magától egy ilyen összefoglalót vagy memót … ez egy fontos memó, hogy
			// miről szólt az óra” – her own memo, not a summary of her opening words
			$out .= '<div class="oys-live__summary oys-card"><h3>' . esc_html__( 'The class memo', 'olivia-studio' ) . '</h3>'
				. '<p class="oys-small">' . esc_html__( 'Write here what the class was about. Tick the box and the participants see it on the class page.', 'olivia-studio' ) . '</p>'
				. '<form data-live-summary><textarea name="summary" rows="5" class="oys-live__summary-text">' . esc_textarea( $sum ) . '</textarea>'
				. '<p><label><input type="checkbox" name="published" value="1"' . checked( 'published', $stat, false ) . '> ' . esc_html__( 'Show it to the participants', 'olivia-studio' ) . '</label></p>'
				. '<button class="btn btn--primary btn--sm" type="submit">' . esc_html__( 'Save', 'olivia-studio' ) . '</button> <span class="oys-small" data-live-summary-note></span></form></div>';
		} elseif ( '' !== $sum && 'published' === $stat ) {
			$out .= '<div class="oys-live__summary oys-card"><h3>' . esc_html__( 'What the class was about', 'olivia-studio' ) . '</h3><p>' . nl2br( esc_html( $sum ) ) . '</p></div>';
		}
		$recs = self::watchable( $row, $who['owner'] );
		if ( $recs && self::replay_open( $session, $who['owner'] ) ) {
			$out .= '<div class="oys-live__replay oys-card"><h3>' . esc_html__( 'Watch the class again', 'olivia-studio' ) . '</h3><div data-live-player></div><p>';
			foreach ( $recs as $i => $r ) {
				$out .= '<button type="button" class="btn btn--primary btn--sm" data-live-replay="' . esc_url( self::pub_url( $r ) ?: self::replay_url( $session->id, $r['id'], $who ) ) . '" data-mime="' . esc_attr( $r['mime'] ) . '" data-codecs="' . esc_attr( (string) ( $r['codecs'] ?? '' ) ) . '">' . esc_html( ! empty( $r['alt'] ) ? sprintf( __( 'The shorter recording (%d min)', 'olivia-studio' ), $r['minutes'] ) : ( count( $recs ) > 1 ? sprintf( __( 'Part %1$d (%2$d min)', 'olivia-studio' ), $i + 1, $r['minutes'] ) : sprintf( __( 'Play the recording (%d min)', 'olivia-studio' ), $r['minutes'] ) ) ) . '</button> ';
				if ( $who['owner'] ) {
					$out .= '<a class="btn btn--ghost btn--sm" href="' . esc_url( self::replay_url( $session->id, $r['id'], $who, true ) ) . '">' . esc_html__( 'Save to my computer', 'olivia-studio' ) . '</a> ';
					$out .= self::drive_html( $r );
				}
			}
			$days = (int) OYS_Settings::get( 'live_replay_days' );
			// Áron, 30 December (100 minutes on the button, 16 in the player): the teacher sees when a recording stopped early
			$out .= '</p>' . ( $who['owner'] ? self::rec_gap_note( $recs ) : '' ) . ( $who['owner']
				? '<p class="oys-small">' . esc_html( sprintf( __( 'Participants can watch it for %1$d days; it is deleted from the server after %2$d days.', 'olivia-studio' ), $days, (int) OYS_Settings::get( 'live_keep_days' ) ) ) . '</p>'
				: '<p class="oys-small">' . esc_html( sprintf( __( 'Available until %s.', 'olivia-studio' ), oys_date( gmdate( 'Y-m-d H:i:s', oys_ts( $session->ends_at ) + $days * DAY_IN_SECONDS ), 'M j' ) ) ) . '</p>' ) . '</div>';
		}
		return '<div class="oys-live__after"><p class="oys-live__status">' . esc_html__( 'The class is over. Thank you for practising together!', 'olivia-studio' ) . '</p>' . $out . '</div>';
	}

	/**
	 * Áron, 14 December: „egy mentett óra utána elérhető a vendégeknek?” → „Igen, fejlessz” – the classes a customer can
	 * watch again now (booked, recorded, still within `live_replay_days`), newest first:
	 * [ [ session, booking, minutes, until (timestamp) ], … ]
	 */
	public static function replays_for_user( $user_id ) {
		$out  = array();
		$days = max( 0, (int) OYS_Settings::get( 'live_replay_days' ) );
		if ( ! $user_id || ! $days || ! self::enabled() ) {
			return $out;
		}
		foreach ( OYS_Bookings::for_user( (int) $user_id, 'all', self::SEEN ) as $b ) {
			if ( oys_ts( $b->starts_at ) > time() || oys_ts( $b->ends_at ) + $days * DAY_IN_SECONDS < time() ) {
				continue;
			}
			$session = OYS_Schedule::get( $b->session_id );
			if ( ! $session || ! self::uses_live( $session ) || 'over' !== self::phase( $session ) || ! self::replay_open( $session ) ) {
				continue;
			}
			$recs = self::watchable( self::row( $session->id ) );
			if ( $recs ) {
				$out[] = array( $session, $b, array_sum( array_map( fn( $r ) => (int) $r['minutes'], $recs ) ), oys_ts( $session->ends_at ) + $days * DAY_IN_SECONDS );
			}
		}
		usort( $out, fn( $a, $b ) => oys_ts( $b[0]->starts_at ) <=> oys_ts( $a[0]->starts_at ) );
		return $out;
	}

	/**
	 * The recording is ready: everyone who booked the class gets one email with their own link (once per class; not for
	 * test rooms; the „Recording of the class” email can be switched off under Emails).
	 */
	public static function mail_replays( $session ) {
		$key = 'oys_live_replay_mailed_' . (int) $session->id;
		if ( ! $session || self::is_test( $session ) || get_option( $key ) || ! (int) OYS_Settings::get( 'live_replay_days' ) || 'over' !== self::phase( $session ) ) {
			return 0;
		}
		$recs = self::watchable( self::row( $session->id ) );
		if ( ! $recs ) {
			return 0;
		}
		update_option( $key, time(), false );
		$until = rtrim( oys_date( gmdate( 'Y-m-d H:i:s', oys_ts( $session->ends_at ) + (int) OYS_Settings::get( 'live_replay_days' ) * DAY_IN_SECONDS ), 'M j' ), '.' ); // „dec. 21” + the sentence's own full stop
		$n     = 0;
		foreach ( OYS_Bookings::for_session( $session->id, self::SEEN ) as $b ) {
			if ( 'online' !== oys_mode_for( $session, $b->mode ) ) {
				continue;
			}
			$uid = $b->guest_of ? 0 : (int) $b->user_id;
			$to  = $b->guest_of ? (string) $b->guest_email : ( get_userdata( $uid ) ? get_userdata( $uid )->user_email : '' );
			if ( ! $to ) {
				continue;
			}
			$send = function () use ( $uid, $session, $b, $to, $until, &$n ) {
				$vars = array_merge( OYS_Email_Templates::vars_for( $uid, $session ), array( 'until' => $until ) );
				if ( $b->guest_of ) {
					$vars['first_name'] = $b->guest_name ?: __( 'there', 'olivia-studio' );
				}
				$n += OYS_Emails::replay_ready_mail( $to, $vars, self::url( $session->id, (int) $b->id ) ) ? 1 : 0;
			};
			$uid ? OYS_I18n::with( OYS_I18n::lang_for( $uid ), $send ) : $send();
		}
		return $n;
	}

	/** The teacher's Drive button or state for one recording. */
	public static function drive_html( array $r ) {
		$state = (string) ( $r['drive'] ?? '' );
		if ( 'done' === $state ) {
			return '<a class="btn btn--ghost btn--sm" href="' . esc_url( (string) ( $r['drive_link'] ?? '' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'On the Drive: open', 'olivia-studio' ) . '</a> ';
		}
		if ( in_array( $state, array( 'queued', 'uploading' ), true ) ) {
			return '<span class="oys-small oys-live__drive">' . esc_html__( 'Going to the Drive…', 'olivia-studio' ) . '</span> ';
		}
		if ( ! class_exists( 'OYS_Drive' ) || ! OYS_Drive::connected() ) {
			return '';
		}
		return '<button type="button" class="btn btn--ghost btn--sm" data-live-drive="' . esc_attr( $r['id'] ) . '">' . esc_html( 'error' === $state ? __( 'Save to the Drive again', 'olivia-studio' ) : __( 'Save to the Drive', 'olivia-studio' ) ) . '</button> ';
	}

	/** For the admin's class box: recordings and summary. */
	public static function admin_status( $session ) {
		$row = self::row( $session->id );
		if ( ! $row ) {
			return __( 'Open the live room a few minutes before the class and press „Go live”.', 'olivia-studio' );
		}
		$recs   = self::watchable( $row );
		$bits   = array( $recs ? sprintf( _n( '%d recording.', '%d recordings.', count( $recs ), 'olivia-studio' ), count( $recs ) ) : '' );
		$bits[] = '' !== (string) $row->summary ? ( 'published' === $row->summary_status ? __( 'Summary shown to the participants.', 'olivia-studio' ) : __( 'Summary waiting for you.', 'olivia-studio' ) ) : '';
		return implode( ' ', array_filter( $bits ) );
	}
}
