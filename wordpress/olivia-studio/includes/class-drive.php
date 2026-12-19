<?php
/**
 * Áron, 14 December: „a leállítása után tudja kiválasztani, hogy lementi a gépére, vagy automatikusan drive-ra mentődik,
 * vagy ahogy be van állítva alapból” – the live class recordings to the studio's own Google Drive.
 *
 * - One Google account connects (the studio's), with the drive.file permission: the site sees only the files and the
 *   folder it made itself („<site> – felvételek”), nothing else on the Drive.
 * - The Google Cloud OAuth client: OYS_GOOGLE_CLIENT_ID / OYS_GOOGLE_CLIENT_SECRET in wp-config.php, or Studio → Settings
 *   → Live online classes (the constant wins). Redirect URI: admin-post.php?action=oys_drive_callback.
 * - A recording is copied in the background (resumable upload, 8 MB pieces, a few pieces a run), so a 1 GB class goes
 *   up without timing out; it stays on the site too (the participants' replay). Each recording keeps its Drive state:
 *   drive = queued | uploading | done | error, drive_link.
 */

defined( 'ABSPATH' ) || exit;

class OYS_Drive {

	const SCOPE    = 'https://www.googleapis.com/auth/drive.file';
	const API      = 'https://www.googleapis.com/drive/v3/';
	const UPLOAD   = 'https://www.googleapis.com/upload/drive/v3/files';
	const TOKENS   = 'oys_drive_tokens';
	const FOLDER   = 'oys_drive_folder';
	const HOOK     = 'oys_drive_upload';
	const RUN_SECS = 40;

	public static function init() {
		add_action( 'admin_post_oys_drive_connect', array( __CLASS__, 'connect' ) );
		add_action( 'admin_post_oys_drive_callback', array( __CLASS__, 'callback' ) );
		add_action( 'admin_post_oys_drive_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_post_oys_drive_all', array( __CLASS__, 'send_all' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'oys_frequent', array( __CLASS__, 'run' ) ); // a lost single event: the 5-minute job picks it up
	}

	/* ---------- The connection ---------- */

	public static function client_id() {
		return defined( 'OYS_GOOGLE_CLIENT_ID' ) ? (string) OYS_GOOGLE_CLIENT_ID : trim( (string) OYS_Settings::get( 'google_client_id' ) );
	}

	private static function client_secret() {
		return defined( 'OYS_GOOGLE_CLIENT_SECRET' ) ? (string) OYS_GOOGLE_CLIENT_SECRET : trim( (string) OYS_Settings::get( 'google_client_secret' ) );
	}

	public static function configured() {
		return '' !== self::client_id() && '' !== self::client_secret();
	}

	public static function tokens() {
		$t = get_option( self::TOKENS, array() );
		return is_array( $t ) ? $t : array();
	}

	public static function connected() {
		return self::configured() && '' !== (string) ( self::tokens()['refresh_token'] ?? '' );
	}

	public static function redirect_uri() {
		return admin_url( 'admin-post.php?action=oys_drive_callback' );
	}

	/** Settings → „Connect Google Drive”: off to Google's consent screen. */
	public static function connect() {
		if ( ! current_user_can( 'oys_manage' ) || ! self::configured() ) {
			wp_die( esc_html__( 'Not allowed, or the Google client ID and secret are missing.', 'olivia-studio' ) );
		}
		check_admin_referer( 'oys_drive_connect' );
		$state = wp_generate_password( 24, false );
		set_transient( 'oys_drive_state_' . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS );
		wp_redirect( self::auth_url( $state ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Google
		exit;
	}

	public static function auth_url( $state ) {
		return add_query_arg( array(
			'client_id'              => rawurlencode( self::client_id() ),
			'redirect_uri'           => rawurlencode( self::redirect_uri() ),
			'response_type'          => 'code',
			'scope'                  => rawurlencode( self::SCOPE ),
			'access_type'            => 'offline',
			'prompt'                 => 'consent',
			'include_granted_scopes' => 'true',
			'state'                  => rawurlencode( $state ),
		), 'https://accounts.google.com/o/oauth2/v2/auth' );
	}

	public static function callback() {
		$back = admin_url( 'admin.php?page=oys-settings' ) . '#live';
		if ( ! current_user_can( 'oys_manage' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'olivia-studio' ) );
		}
		$state = (string) get_transient( 'oys_drive_state_' . get_current_user_id() );
		delete_transient( 'oys_drive_state_' . get_current_user_id() );
		$code = sanitize_text_field( wp_unslash( $_GET['code'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification -- the state is the check
		if ( '' === $state || ! hash_equals( $state, sanitize_text_field( wp_unslash( $_GET['state'] ?? '' ) ) ) || '' === $code ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( add_query_arg( 'oys_drive', 'fail', $back ) );
			exit;
		}
		$res = self::exchange( $code );
		wp_safe_redirect( add_query_arg( 'oys_drive', is_wp_error( $res ) ? 'fail' : 'ok', $back ) );
		exit;
	}

	/** The code from Google's consent screen → the tokens (the refresh token stays). @return true|WP_Error */
	public static function exchange( $code ) {
		$data = self::token_request( array( 'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::redirect_uri() ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['refresh_token'] ) ) {
			return new WP_Error( 'oys_drive', __( 'Google did not give a lasting permission. Disconnect the site in your Google account\'s third-party access, then connect again.', 'olivia-studio' ) );
		}
		if ( false === strpos( (string) ( $data['scope'] ?? self::SCOPE ), 'drive.file' ) ) {
			return new WP_Error( 'oys_drive', __( 'The Drive permission was not given.', 'olivia-studio' ) );
		}
		update_option( self::TOKENS, array(
			'access_token'  => (string) $data['access_token'],
			'refresh_token' => (string) $data['refresh_token'],
			'expires_at'    => time() + (int) ( $data['expires_in'] ?? 3600 ),
			'connected_at'  => time(),
		), false );
		delete_option( self::FOLDER );
		self::account();
		return true;
	}

	/**
	 * Áron, 19 December: „melyik e-mail címmel van ez a drive?” – the connected Google account, asked from Google once
	 * (Drive about → user; the drive.file permission is enough) and kept with the tokens. A failed ask is tried again
	 * an hour later at the earliest. @return array{email:string,name:string} (empty strings when not known)
	 */
	public static function account() {
		$none = array( 'email' => '', 'name' => '' );
		if ( ! self::connected() ) {
			return $none;
		}
		$t = self::tokens();
		if ( ! empty( $t['email'] ) ) {
			return array( 'email' => (string) $t['email'], 'name' => (string) ( $t['name'] ?? '' ) );
		}
		if ( (int) ( $t['account_asked'] ?? 0 ) > time() - HOUR_IN_SECONDS ) {
			return $none;
		}
		$token = self::access_token();
		$data  = array();
		if ( ! is_wp_error( $token ) ) {
			$res  = wp_remote_get( self::API . 'about?fields=' . rawurlencode( 'user(displayName,emailAddress)' ), array(
				'timeout' => 10,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			) );
			$data = is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ? array() : (array) json_decode( (string) wp_remote_retrieve_body( $res ), true );
		}
		$t     = self::tokens(); // the token may have been refreshed meanwhile
		$email = sanitize_email( (string) ( $data['user']['emailAddress'] ?? '' ) );
		if ( '' !== $email ) {
			$t['email'] = $email;
			$t['name']  = sanitize_text_field( (string) ( $data['user']['displayName'] ?? '' ) );
			unset( $t['account_asked'] );
		} else {
			$t['account_asked'] = time();
		}
		update_option( self::TOKENS, $t, false );
		return '' !== $email ? array( 'email' => $email, 'name' => $t['name'] ) : $none;
	}

	/** The name the recordings' folder gets on the Drive („<site> – felvételek”). */
	public static function folder_name() {
		/* translators: %s: the site's name */
		return sprintf( __( '%s – recordings', 'olivia-studio' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
	}

	/** The recordings' folder on drive.google.com, once the first recording made it ('' before that). */
	public static function folder_url() {
		$id = self::connected() ? (string) get_option( self::FOLDER, '' ) : '';
		return '' === $id ? '' : 'https://drive.google.com/drive/folders/' . rawurlencode( $id );
	}

	public static function disconnect() {
		if ( ! current_user_can( 'oys_manage' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'olivia-studio' ) );
		}
		check_admin_referer( 'oys_drive_disconnect' );
		$t = self::tokens();
		if ( ! empty( $t['refresh_token'] ) ) {
			wp_remote_post( 'https://oauth2.googleapis.com/revoke', array( 'timeout' => 10, 'body' => array( 'token' => $t['refresh_token'] ) ) );
		}
		delete_option( self::TOKENS );
		delete_option( self::FOLDER );
		wp_safe_redirect( admin_url( 'admin.php?page=oys-settings' ) . '#live' );
		exit;
	}

	private static function token_request( array $body ) {
		$res = wp_remote_post( 'https://oauth2.googleapis.com/token', array(
			'timeout' => 20,
			'body'    => $body + array( 'client_id' => self::client_id(), 'client_secret' => self::client_secret() ),
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) || empty( $data['access_token'] ) ) {
			return new WP_Error( 'oys_drive', sprintf( __( 'Google said no (%s).', 'olivia-studio' ), (string) ( $data['error_description'] ?? $data['error'] ?? wp_remote_retrieve_response_code( $res ) ) ) );
		}
		return $data;
	}

	/** A valid access token (refreshed when it is about to run out). @return string|WP_Error */
	public static function access_token() {
		$t = self::tokens();
		if ( empty( $t['refresh_token'] ) ) {
			return new WP_Error( 'oys_drive', __( 'Google Drive is not connected.', 'olivia-studio' ) );
		}
		if ( ! empty( $t['access_token'] ) && (int) ( $t['expires_at'] ?? 0 ) > time() + 120 ) {
			return (string) $t['access_token'];
		}
		$data = self::token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'] ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$t['access_token'] = (string) $data['access_token'];
		$t['expires_at']   = time() + (int) ( $data['expires_in'] ?? 3600 );
		update_option( self::TOKENS, $t, false );
		return $t['access_token'];
	}

	/** The site's own folder on the Drive (made once). @return string|WP_Error its id */
	public static function folder() {
		$id = (string) get_option( self::FOLDER, '' );
		if ( '' !== $id ) {
			return $id;
		}
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$name = self::folder_name();
		$res  = wp_remote_post( self::API . 'files?fields=id', array(
			'timeout' => 20,
			'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'name' => $name, 'mimeType' => 'application/vnd.google-apps.folder' ) ),
		) );
		$data = is_wp_error( $res ) ? array() : json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( empty( $data['id'] ) ) {
			return new WP_Error( 'oys_drive', __( 'The folder could not be made on the Drive.', 'olivia-studio' ) );
		}
		update_option( self::FOLDER, (string) $data['id'], false );
		return (string) $data['id'];
	}

	/* ---------- The recordings ---------- */

	/** A finished recording waits for the Drive; the upload starts in the background (a new try starts its count again). */
	public static function queue( $session_id, $rec_id ) {
		$ok = OYS_Live::set_rec_fields( $session_id, $rec_id, array( 'drive' => 'queued', 'drive_error' => '', 'drive_tries' => 0 ), fn( $r ) => 'finished' === $r['status'] && 'done' !== ( $r['drive'] ?? '' ) );
		if ( $ok && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
		return $ok;
	}

	/**
	 * 19 December: „a szerverről 1 hónap múlva törlődik az összes felvétel és legyenek oda mentve” – the recordings that
	 * are only on the server (finished, the file there, not on the Drive and not on their way; a test room's never).
	 * @param int $limit stop after this many (0: all). @return array [ [ session_id, recording id ], … ]
	 */
	public static function server_only( $limit = 0 ) {
		global $wpdb;
		$out = array();
		if ( ! class_exists( 'OYS_Live' ) ) {
			return $out;
		}
		foreach ( (array) $wpdb->get_results( 'SELECT * FROM ' . OYS_Live::table() . " WHERE recordings LIKE '%finished%' ORDER BY session_id ASC" ) as $row ) { // phpcs:ignore
			$s = OYS_Schedule::get( (int) $row->session_id );
			if ( ! $s || OYS_Live::is_test( $s ) ) {
				continue;
			}
			foreach ( OYS_Live::watchable( $row ) as $r ) {
				if ( ! in_array( $r['drive'] ?? '', array( 'done', 'queued', 'uploading' ), true ) ) {
					$out[] = array( (int) $row->session_id, (string) $r['id'] );
					if ( $limit && count( $out ) >= $limit ) {
						return $out;
					}
				}
			}
		}
		return $out;
	}

	/** Every recording still only on the server goes to the Drive (oldest first). @return int how many set off */
	public static function queue_all() {
		$n = 0;
		if ( self::connected() ) {
			foreach ( self::server_only() as $x ) {
				$n += self::queue( $x[0], $x[1] ) ? 1 : 0;
			}
		}
		return $n;
	}

	/** Settings → „Save the earlier recordings to the Drive”. */
	public static function send_all() {
		if ( ! current_user_can( 'oys_manage' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'olivia-studio' ) );
		}
		check_admin_referer( 'oys_drive_all' );
		$n = self::queue_all();
		wp_safe_redirect( add_query_arg( array( 'oys_drive' => 'all', 'n' => $n ), admin_url( 'admin.php?page=oys-settings' ) ) . '#live' );
		exit;
	}

	/** What waits for the Drive, oldest first: [ session_id, recording ]. */
	private static function waiting() {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT session_id, recordings FROM ' . OYS_Live::table() . " WHERE recordings LIKE '%\"drive\":\"queued\"%' OR recordings LIKE '%\"drive\":\"uploading\"%' ORDER BY session_id ASC LIMIT 20" ) as $row ) { // phpcs:ignore
			foreach ( (array) json_decode( (string) $row->recordings, true ) as $r ) {
				if ( is_array( $r ) && in_array( $r['drive'] ?? '', array( 'queued', 'uploading' ), true ) ) {
					$out[] = array( (int) $row->session_id, $r );
				}
			}
		}
		return $out;
	}

	/** The background job: a few pieces of the waiting recordings, then again in a moment if there is more. */
	public static function run() {
		if ( ! self::connected() || get_transient( 'oys_drive_lock' ) ) {
			return;
		}
		set_transient( 'oys_drive_lock', 1, self::RUN_SECS + 30 );
		$until = microtime( true ) + (float) apply_filters( 'oys_drive_run_seconds', self::RUN_SECS );
		$more  = false;
		foreach ( self::waiting() as $w ) {
			if ( microtime( true ) >= $until ) {
				$more = true;
				break;
			}
			$done = self::upload( $w[0], $w[1], $until );
			$more = $more || ! $done;
		}
		delete_transient( 'oys_drive_lock' );
		if ( $more && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::HOOK );
		}
	}

	/** Uploads (the rest of) one recording, until $until. @return bool finished (done or given up) */
	public static function upload( $session_id, array $r, $until ) {
		$file = OYS_Live::rec_dir() . '/' . (string) ( $r['file'] ?? '' );
		if ( empty( $r['file'] ) || ! is_file( $file ) ) {
			OYS_Live::set_rec_fields( $session_id, $r['id'], array( 'drive' => 'error', 'drive_error' => 'missing file' ) );
			return true;
		}
		$token = self::access_token();
		$size  = (int) filesize( $file );
		$up    = (string) ( $r['drive_session'] ?? '' );
		$off   = (int) ( $r['drive_offset'] ?? 0 );
		if ( is_wp_error( $token ) ) {
			return self::failed( $session_id, $r, $token->get_error_message() );
		}
		if ( '' === $up ) {
			$folder = self::folder();
			if ( is_wp_error( $folder ) ) {
				return self::failed( $session_id, $r, $folder->get_error_message() );
			}
			$res = wp_remote_post( self::UPLOAD . '?uploadType=resumable&fields=id,webViewLink', array(
				'timeout' => 20,
				'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json; charset=UTF-8', 'X-Upload-Content-Type' => (string) ( $r['mime'] ?? 'video/webm' ), 'X-Upload-Content-Length' => (string) $size ),
				'body'    => wp_json_encode( array( 'name' => self::file_name( $session_id, $r ), 'parents' => array( $folder ) ) ),
			) );
			$up = is_wp_error( $res ) ? '' : (string) wp_remote_retrieve_header( $res, 'location' );
			if ( '' === $up ) {
				return self::failed( $session_id, $r, is_wp_error( $res ) ? $res->get_error_message() : 'no upload session (' . wp_remote_retrieve_response_code( $res ) . ')' );
			}
			$off = 0;
			OYS_Live::set_rec_fields( $session_id, $r['id'], array( 'drive' => 'uploading', 'drive_session' => $up, 'drive_offset' => 0 ) );
		}
		$chunk = max( 262144, (int) apply_filters( 'oys_drive_chunk', 8 * MB_IN_BYTES ) );
		$fh    = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		while ( $off < $size && microtime( true ) < $until ) {
			fseek( $fh, $off );
			$body = (string) fread( $fh, $chunk ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$last = $off + strlen( $body ) - 1;
			$res  = wp_remote_request( $up, array(
				'method'  => 'PUT',
				'timeout' => 60,
				'headers' => array( 'Content-Length' => (string) strlen( $body ), 'Content-Range' => 'bytes ' . $off . '-' . $last . '/' . $size ),
				'body'    => $body,
			) );
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			if ( 308 === $code ) {
				$range = (string) wp_remote_retrieve_header( $res, 'range' );
				$off   = preg_match( '/bytes=0-(\d+)/', $range, $m ) ? (int) $m[1] + 1 : $last + 1;
				OYS_Live::set_rec_fields( $session_id, $r['id'], array( 'drive_offset' => $off ) );
				continue;
			}
			if ( 200 === $code || 201 === $code ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
				OYS_Live::set_rec_fields( $session_id, $r['id'], array( 'drive' => 'done', 'drive_id' => (string) ( $data['id'] ?? '' ), 'drive_link' => (string) ( $data['webViewLink'] ?? ( empty( $data['id'] ) ? '' : 'https://drive.google.com/file/d/' . $data['id'] . '/view' ) ), 'drive_session' => '', 'drive_offset' => $size, 'drive_error' => '' ) );
				return true;
			}
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( 404 === $code || 410 === $code ) { // the upload session ran out: start again
				OYS_Live::set_rec_fields( $session_id, $r['id'], array( 'drive_session' => '', 'drive_offset' => 0 ) );
				return false;
			}
			return self::failed( $session_id, $r, is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . $code );
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return false;
	}

	/** A failed try: up to 20 tries (the next run tries again), then „error”. */
	private static function failed( $session_id, array $r, $msg ) {
		$tries = (int) ( $r['drive_tries'] ?? 0 ) + 1;
		OYS_Live::set_rec_fields( $session_id, $r['id'], array( 'drive_tries' => $tries, 'drive_error' => mb_substr( (string) $msg, 0, 200 ), 'drive' => $tries >= 20 ? 'error' : ( $r['drive'] ?? 'queued' ) ) );
		return $tries >= 20;
	}

	/** „2026-12-16 18:30 Csoportos flow jóga (2. rész).mp4” */
	public static function file_name( $session_id, array $r ) {
		$s     = OYS_Schedule::get( $session_id );
		$parts = array_values( array_filter( OYS_Live::recordings( OYS_Live::row( $session_id ) ), fn( $x ) => 'finished' === ( $x['status'] ?? '' ) ) );
		$n     = 0;
		foreach ( $parts as $i => $x ) {
			if ( $x['id'] === $r['id'] ) {
				$n = $i + 1;
			}
		}
		$name = ( $s ? wp_date( 'Y-m-d H.i', oys_ts( $s->starts_at ) ) . ' ' . oys_session_title( $s ) : 'Recording' );
		/* translators: %d: the part's number */
		$name .= count( $parts ) > 1 ? ' (' . sprintf( __( 'part %d', 'olivia-studio' ), $n ) . ')' : '';
		$ext   = str_contains( (string) ( $r['mime'] ?? '' ), 'mp4' ) ? 'mp4' : 'webm';
		return sanitize_file_name( $name ) === '' ? 'recording.' . $ext : str_replace( array( '/', '\\' ), '-', $name ) . '.' . $ext;
	}
}
