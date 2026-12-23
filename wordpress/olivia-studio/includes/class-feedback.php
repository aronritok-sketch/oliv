<?php
/**
 * Feedback from the testers, right on the page (kérés a chatből, 2026-12-23: „a véleményeknek, észrevételeknek ez a
 * koncepció így nem jó, hogy instán írogatja. Legyen ott helyben majd az oldalon interaktívan, ahova írogathatja az
 * észrevételeit.” – and before that: „legyen kiemelve, hogy ez kicsit VIP-bb … legyen könnyen hozzáférhető a
 * visszajelzés ezen az oldalon interaktívan”).
 *
 * And: „ez a tesztelés lényege, hogy ő csinálja … Találj ki erre valami rendszert, hogy hol és hogyan történjen a
 * support” – the support starts here too (dev/hathaflow-hu/TAMOGATAS.md): the guides first, then this button, and a call
 * only when they ask for one.
 *
 * While a site is being tested (the Hungarian HathaFlow's testers: filter oys_feedback_on, or OYS_FEEDBACK in
 * wp-config.php – never on Olivia's own sites), the people who run the studio (oys_manage, oys_teach) see a „Help”
 * button on every page of the site, in the admin and in the Studio app (not in the live room, it has its own controls).
 * It opens a small panel:
 *  - what it is: a question (help needed), something wrong, an idea, something they like;
 *  - „I'd like a short call” with a phone number, when writing is not enough;
 *  - what they saw, in their own words, with a screenshot if they like (a file, or pasted with Ctrl+V);
 *  - the page they were on, its title, the screen and the browser are added by themselves;
 *  - „Your notes”: everything they sent, where it stands (New, Seen, Done) and our answer.
 * Each note is a private post (oys_feedback). It goes to the HathaFlow team by email (filter oys_feedback_to; on a network
 * the network's address) and to the phones of the users the platform names (filter oys_feedback_push_users); a platform
 * can collect them too (action oys_feedback_sent). Studio → Feedback lists them for the team (filter oys_feedback_team)
 * with the screenshot, the status and an answer; the tester is told about the answer by email and on the phone.
 */

defined( 'ABSPATH' ) || exit;

class OYS_Feedback {

	const TYPE   = 'oys_feedback';
	const KINDS  = array( 'help', 'bug', 'idea', 'like' );
	const STATES = array( 'new', 'seen', 'done' );
	const SHOT   = 3000000; // bytes of a screenshot (the browser makes it smaller first)
	const HOURLY = 30;      // notes one person can send in an hour

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ), 50 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ), 50 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
		add_action( 'admin_post_oys_feedback_answer', array( __CLASS__, 'answer' ) );
	}

	/** Is the site being tested? */
	public static function on() {
		return (bool) apply_filters( 'oys_feedback_on', defined( 'OYS_FEEDBACK' ) && OYS_FEEDBACK );
	}

	/** Does the button show for this person? The studio's people, not its guests. */
	public static function can() {
		return is_user_logged_in() && ( current_user_can( 'oys_manage' ) || current_user_can( 'oys_teach' ) );
	}

	/** The HathaFlow team: reads every note and answers (the network's admins on a network). */
	public static function team() {
		$team = is_multisite() ? is_super_admin() : current_user_can( 'manage_options' );
		return (bool) apply_filters( 'oys_feedback_team', $team );
	}

	public static function register() {
		register_post_type( self::TYPE, array(
			'public'    => false,
			'show_ui'   => false,
			'rewrite'   => false,
			'query_var' => false,
			'supports'  => array( 'author' ),
			'label'     => 'Feedback',
		) );
	}

	/** The kinds and states, translated. */
	public static function labels() {
		return array(
			'help'     => __( 'Question, I need help', 'olivia-studio' ),
			'bug'      => __( 'Something is wrong', 'olivia-studio' ),
			'idea'     => __( 'Idea', 'olivia-studio' ),
			'like'     => __( 'I like it', 'olivia-studio' ),
			'new'      => __( 'New', 'olivia-studio' ),
			'seen'     => __( 'Seen', 'olivia-studio' ),
			'done'     => __( 'Done', 'olivia-studio' ),
		);
	}

	/* ---------- The button ---------- */

	public static function assets() {
		if ( ! self::on() || ! self::can() || wp_script_is( 'oys-live', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_style( 'oys-feedback', oys_look_css( 'feedback' ), array(), OYS_VERSION );
		wp_enqueue_script( 'oys-feedback', OYS_URL . 'assets/feedback.js', array(), OYS_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		$l = self::labels();
		wp_localize_script( 'oys-feedback', 'OYS_FEEDBACK', array(
			'api'   => esc_url_raw( rest_url( 'oys/v1/feedback' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
			'max'   => self::SHOT,
			'kinds' => array_map( fn( $k ) => array( $k, $l[ $k ] ), self::KINDS ),
			'state' => array( 'new' => $l['new'], 'seen' => $l['seen'], 'done' => $l['done'] ),
			't'     => array(
				'button'  => __( 'Help', 'olivia-studio' ),
				'title'   => __( 'Help and feedback', 'olivia-studio' ),
				'lead'    => __( 'Ask, or tell us what you saw – right from this page.', 'olivia-studio' ),
				'call'    => __( 'I\'d like a short call', 'olivia-studio' ),
				'phone'   => __( 'Your phone number', 'olivia-studio' ),
				'callme'  => __( 'Asked for a call', 'olivia-studio' ),
				'kind'    => __( 'What is it?', 'olivia-studio' ),
				'text'    => __( 'What did you see? In your own words.', 'olivia-studio' ),
				'shot'    => __( 'Add a screenshot', 'olivia-studio' ),
				'paste'   => __( 'or paste one (Ctrl+V)', 'olivia-studio' ),
				'remove'  => __( 'Remove the screenshot', 'olivia-studio' ),
				'auto'    => __( 'We add the page and your device ourselves.', 'olivia-studio' ),
				'send'    => __( 'Send', 'olivia-studio' ),
				'sending' => __( 'Sending…', 'olivia-studio' ),
				'thanks'  => __( 'Thank you! We have it.', 'olivia-studio' ),
				'mine'    => __( 'Your notes', 'olivia-studio' ),
				'none'    => __( 'Nothing yet.', 'olivia-studio' ),
				'answer'  => __( 'Our answer', 'olivia-studio' ),
				'empty'   => __( 'Write a few words first.', 'olivia-studio' ),
				'error'   => __( 'Could not send it. Please try again.', 'olivia-studio' ),
				'big'     => __( 'This picture is too big.', 'olivia-studio' ),
				'close'   => __( 'Close', 'olivia-studio' ),
				'page'    => __( 'Page', 'olivia-studio' ),
			),
		) );
	}

	/* ---------- The API ---------- */

	public static function routes() {
		register_rest_route( 'oys/v1', '/feedback', array(
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_send' ),
				'permission_callback' => fn() => self::on() && self::can(),
			),
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_mine' ),
				'permission_callback' => fn() => self::on() && self::can(),
			),
		) );
	}

	public static function rest_send( WP_REST_Request $req ) {
		$text = trim( sanitize_textarea_field( (string) $req['text'] ) );
		$kind = sanitize_key( (string) $req['kind'] );
		if ( mb_strlen( $text ) < 2 ) {
			return new WP_Error( 'oys_feedback_empty', __( 'Write a few words first.', 'olivia-studio' ), array( 'status' => 400 ) );
		}
		$user = get_current_user_id();
		$last = get_posts( array( 'post_type' => self::TYPE, 'post_status' => 'private', 'author' => $user, 'fields' => 'ids', 'posts_per_page' => self::HOURLY, 'date_query' => array( array( 'after' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ), 'column' => 'post_date_gmt' ) ) ) );
		if ( count( $last ) >= self::HOURLY ) {
			return new WP_Error( 'oys_feedback_many', __( 'Too many notes in an hour – try again a little later.', 'olivia-studio' ), array( 'status' => 429 ) );
		}
		$shot = '';
		if ( '' !== (string) $req['shot'] ) {
			$shot = self::save_shot( (string) $req['shot'] );
			if ( is_wp_error( $shot ) ) {
				return $shot;
			}
		}
		$id = self::add( $user, array(
			'kind'   => in_array( $kind, self::KINDS, true ) ? $kind : 'help',
			'call'   => rest_sanitize_boolean( $req['call'] ) ? mb_substr( sanitize_text_field( (string) $req['phone'] ), 0, 40 ) ?: '-' : '',
			'text'   => mb_substr( $text, 0, 5000 ),
			'url'    => esc_url_raw( (string) $req['url'] ),
			'page'   => mb_substr( sanitize_text_field( (string) $req['page'] ), 0, 200 ),
			'screen' => mb_substr( sanitize_text_field( (string) $req['screen'] ), 0, 40 ),
			'agent'  => mb_substr( sanitize_text_field( (string) ( $req['agent'] ?: ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ) ), 0, 300 ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			'shot'   => $shot,
		) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return rest_ensure_response( array( 'ok' => true, 'id' => $id, 'mine' => self::mine( $user ) ) );
	}

	public static function rest_mine() {
		return rest_ensure_response( array( 'mine' => self::mine( get_current_user_id() ) ) );
	}

	/** A note: saved, then to the team by email and on the phone. @return int|WP_Error */
	public static function add( $user_id, array $d ) {
		$l  = self::labels();
		$id = wp_insert_post( array(
			'post_type'    => self::TYPE,
			'post_status'  => 'private',
			'post_author'  => (int) $user_id,
			'post_title'   => wp_strip_all_tags( $l[ $d['kind'] ] . ': ' . mb_substr( $d['text'], 0, 80 ) ),
			'post_content' => $d['text'],
		), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		foreach ( array( 'kind', 'call', 'url', 'page', 'screen', 'agent', 'shot' ) as $k ) {
			update_post_meta( $id, '_oys_fb_' . $k, (string) ( $d[ $k ] ?? '' ) );
		}
		update_post_meta( $id, '_oys_fb_status', 'new' );
		self::tell_team( $id );
		do_action( 'oys_feedback_sent', $id, $d );
		return (int) $id;
	}

	/** A screenshot from the browser (a data URL): an image, not too big, under an address no one can guess. */
	public static function save_shot( $data ) {
		if ( ! preg_match( '#^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=\s]+)$#', $data, $m ) ) {
			return new WP_Error( 'oys_feedback_shot', __( 'This is not a picture.', 'olivia-studio' ), array( 'status' => 400 ) );
		}
		$bin = base64_decode( preg_replace( '/\s+/', '', $m[2] ), true );
		if ( false === $bin || strlen( $bin ) > self::SHOT ) {
			return new WP_Error( 'oys_feedback_shot', __( 'This picture is too big.', 'olivia-studio' ), array( 'status' => 400 ) );
		}
		$size = @getimagesizefromstring( $bin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $size || ! in_array( $size['mime'] ?? '', array( 'image/png', 'image/jpeg', 'image/webp' ), true ) ) {
			return new WP_Error( 'oys_feedback_shot', __( 'This is not a picture.', 'olivia-studio' ), array( 'status' => 400 ) );
		}
		$up  = wp_upload_dir();
		$dir = trailingslashit( $up['basedir'] ) . 'oys-feedback';
		wp_mkdir_p( $dir );
		if ( ! file_exists( $dir . '/index.html' ) ) {
			file_put_contents( $dir . '/index.html', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		$name = gmdate( 'Ymd' ) . '-' . wp_generate_password( 24, false ) . '.' . ( 'jpeg' === $m[1] ? 'jpg' : $m[1] );
		if ( false === file_put_contents( $dir . '/' . $name, $bin ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return new WP_Error( 'oys_feedback_shot', __( 'Could not send it. Please try again.', 'olivia-studio' ), array( 'status' => 500 ) );
		}
		return 'oys-feedback/' . $name;
	}

	public static function shot_url( $rel ) {
		return '' === (string) $rel ? '' : trailingslashit( wp_upload_dir()['baseurl'] ) . $rel;
	}

	/** A note as the panel and the list show it. */
	public static function item( $p ) {
		$m = fn( $k ) => (string) get_post_meta( $p->ID, '_oys_fb_' . $k, true );
		return array(
			'id'     => (int) $p->ID,
			'kind'   => $m( 'kind' ),
			'call'   => $m( 'call' ),
			'text'   => (string) $p->post_content,
			'date'   => wp_date( 'Y. m. d. H:i', strtotime( $p->post_date_gmt . ' UTC' ) ),
			'url'    => $m( 'url' ),
			'page'   => $m( 'page' ),
			'screen' => $m( 'screen' ),
			'agent'  => $m( 'agent' ),
			'shot'   => self::shot_url( $m( 'shot' ) ),
			'status' => in_array( $m( 'status' ), self::STATES, true ) ? $m( 'status' ) : 'new',
			'answer' => $m( 'answer' ),
			'author' => (int) $p->post_author,
		);
	}

	/** Everything one person sent, the newest first. */
	public static function mine( $user_id ) {
		$posts = get_posts( array( 'post_type' => self::TYPE, 'post_status' => 'private', 'author' => (int) $user_id, 'posts_per_page' => 50, 'orderby' => 'date', 'order' => 'DESC' ) );
		return array_map( function ( $p ) {
			$i = self::item( $p );
			unset( $i['agent'], $i['author'] );
			return $i;
		}, $posts );
	}

	/** The team hears about a new note: an email, and the phones the platform names. */
	public static function tell_team( $id ) {
		$p    = get_post( $id );
		$i    = self::item( $p );
		$l    = self::labels();
		$u    = get_userdata( $i['author'] );
		$who  = $u ? ( trim( $u->display_name ) ?: $u->user_email ) : '';
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$to   = (string) apply_filters( 'oys_feedback_to', is_multisite() ? get_site_option( 'admin_email' ) : get_option( 'admin_email' ) );
		/* translators: 1: what kind of note, 2: the site's name */
		$subject = sprintf( __( 'Tester feedback (%1$s) – %2$s', 'olivia-studio' ), $l[ $i['kind'] ], $site );
		$body    = '<p><b>' . esc_html( $who ) . '</b>' . ( $u ? ' · ' . esc_html( $u->user_email ) : '' ) . '</p>'
			. '<p style="white-space:pre-line">' . esc_html( $i['text'] ) . '</p>'
			. ( '' !== $i['call'] ? '<p><b>' . esc_html__( 'Asked for a call', 'olivia-studio' ) . '</b>' . ( '-' !== $i['call'] ? ': ' . esc_html( $i['call'] ) : '' ) . '</p>' : '' )
			. ( '' !== $i['url'] ? '<p>' . esc_html__( 'Page', 'olivia-studio' ) . ': <a href="' . esc_url( $i['url'] ) . '">' . esc_html( '' !== $i['page'] ? $i['page'] : $i['url'] ) . '</a></p>' : '' )
			. ( '' !== $i['shot'] ? '<p><a href="' . esc_url( $i['shot'] ) . '">' . esc_html__( 'Screenshot', 'olivia-studio' ) . '</a></p>' : '' )
			. '<p style="color:#4D5F5D;font-size:13px">' . esc_html( $i['screen'] . ' · ' . $i['agent'] ) . '</p>';
		if ( is_email( $to ) ) {
			OYS_Emails::send( $to, $subject, $l[ $i['kind'] ], $body, array(), array( __( 'Open the feedback', 'olivia-studio' ), admin_url( 'admin.php?page=oys-feedback' ) ) );
		}
		foreach ( (array) apply_filters( 'oys_feedback_push_users', array() ) as $uid ) {
			if ( (int) $uid !== (int) $i['author'] ) {
				OYS_Studio_App::notify( (int) $uid, $subject, mb_substr( $i['text'], 0, 200 ), admin_url( 'admin.php?page=oys-feedback' ), 'fb' . $id );
			}
		}
	}

	/* ---------- Studio → Feedback (the team) ---------- */

	public static function menu() {
		if ( ! self::on() || ! self::team() ) {
			return;
		}
		$new = count( get_posts( array( 'post_type' => self::TYPE, 'post_status' => 'private', 'fields' => 'ids', 'posts_per_page' => 99, 'meta_key' => '_oys_fb_status', 'meta_value' => 'new' ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		add_submenu_page( 'oys', __( 'Help and feedback', 'olivia-studio' ), __( 'Help and feedback', 'olivia-studio' ) . ( $new ? ' <span class="awaiting-mod">' . $new . '</span>' : '' ), 'read', 'oys-feedback', array( __CLASS__, 'page' ) );
	}

	public static function page() {
		if ( ! self::team() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'olivia-studio' ) );
		}
		$l      = self::labels();
		$filter = sanitize_key( $_GET['status'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$args   = array( 'post_type' => self::TYPE, 'post_status' => 'private', 'posts_per_page' => 200, 'orderby' => 'date', 'order' => 'DESC' );
		if ( in_array( $filter, self::STATES, true ) ) {
			$args['meta_key']   = '_oys_fb_status'; // phpcs:ignore WordPress.DB.SlowDBQuery
			$args['meta_value'] = $filter; // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		$posts = get_posts( $args );
		echo '<div class="wrap oys-wrap oys-fbadmin"><h1>' . esc_html__( 'Help and feedback from the studios', 'olivia-studio' ) . '</h1>';
		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'olivia-studio' ) . '</p></div>';
		}
		echo '<p class="subsubsub">';
		$links = array( '' => __( 'All', 'olivia-studio' ) ) + array( 'new' => $l['new'], 'seen' => $l['seen'], 'done' => $l['done'] );
		$out   = array();
		foreach ( $links as $k => $name ) {
			$out[] = '<a href="' . esc_url( admin_url( 'admin.php?page=oys-feedback' . ( $k ? '&status=' . $k : '' ) ) ) . '"' . ( $k === $filter ? ' class="current"' : '' ) . '>' . esc_html( $name ) . '</a>';
		}
		echo implode( ' | ', $out ) . '</p><div style="clear:both"></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( ! $posts ) {
			echo '<p>' . esc_html__( 'No feedback yet.', 'olivia-studio' ) . '</p></div>';
			return;
		}
		foreach ( $posts as $p ) {
			$i = self::item( $p );
			$u = get_userdata( $i['author'] );
			echo '<div class="oys-fbadmin__item is-' . esc_attr( $i['status'] ) . '" id="fb-' . (int) $i['id'] . '">'
				. '<p class="oys-fbadmin__head"><span class="oys-fbadmin__kind is-' . esc_attr( $i['kind'] ) . '">' . esc_html( $l[ $i['kind'] ] ?? $i['kind'] ) . '</span> <b>' . esc_html( $u ? ( $u->display_name ?: $u->user_email ) : '—' ) . '</b> · ' . esc_html( $i['date'] )
				. ( '' !== $i['url'] ? ' · <a href="' . esc_url( $i['url'] ) . '" target="_blank" rel="noopener">' . esc_html( '' !== $i['page'] ? $i['page'] : $i['url'] ) . '</a>' : '' ) . '</p>'
				. '<p class="oys-fbadmin__text">' . nl2br( esc_html( $i['text'] ) ) . '</p>'
				. ( '' !== $i['call'] ? '<p class="oys-fbadmin__call"><b>' . esc_html__( 'Asked for a call', 'olivia-studio' ) . '</b>' . ( '-' !== $i['call'] ? ': <a href="tel:' . esc_attr( preg_replace( '/[^0-9+]/', '', $i['call'] ) ) . '">' . esc_html( $i['call'] ) . '</a>' : '' ) . '</p>' : '' )
				. ( '' !== $i['shot'] ? '<p><a href="' . esc_url( $i['shot'] ) . '" target="_blank" rel="noopener"><img class="oys-fbadmin__shot" src="' . esc_url( $i['shot'] ) . '" alt="' . esc_attr__( 'Screenshot', 'olivia-studio' ) . '" loading="lazy"></a></p>' : '' )
				. '<p class="description">' . esc_html( $i['screen'] . ' · ' . $i['agent'] ) . '</p>'
				. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="oys-fbadmin__form">'
				. wp_nonce_field( 'oys_feedback_answer_' . $i['id'], '_wpnonce', true, false )
				. '<input type="hidden" name="action" value="oys_feedback_answer"><input type="hidden" name="id" value="' . (int) $i['id'] . '">'
				. '<label>' . esc_html__( 'Our answer', 'olivia-studio' ) . '<textarea name="answer" rows="2">' . esc_textarea( $i['answer'] ) . '</textarea></label>'
				. '<label>' . esc_html__( 'Status', 'olivia-studio' ) . ' <select name="status">';
			foreach ( self::STATES as $s ) {
				echo '<option value="' . esc_attr( $s ) . '"' . selected( $i['status'], $s, false ) . '>' . esc_html( $l[ $s ] ) . '</option>';
			}
			echo '</select></label> <button class="button button-primary">' . esc_html__( 'Save', 'olivia-studio' ) . '</button></form></div>';
		}
		echo '</div>';
	}

	/** The team answers: the status and the answer; a new answer goes to the tester by email and on the phone. */
	public static function answer() {
		$id = absint( $_POST['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'oys_feedback_answer_' . $id );
		$p = get_post( $id );
		if ( ! self::team() || ! $p || self::TYPE !== $p->post_type ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'olivia-studio' ) );
		}
		self::set_answer( $id, sanitize_key( wp_unslash( $_POST['status'] ?? '' ) ), sanitize_textarea_field( wp_unslash( $_POST['answer'] ?? '' ) ) );
		wp_safe_redirect( admin_url( 'admin.php?page=oys-feedback&saved=1#fb-' . $id ) );
		exit;
	}

	/** @return bool whether the tester was told (a new answer) */
	public static function set_answer( $id, $status, $answer ) {
		$old = (string) get_post_meta( $id, '_oys_fb_answer', true );
		update_post_meta( $id, '_oys_fb_status', in_array( $status, self::STATES, true ) ? $status : 'seen' );
		$answer = trim( (string) $answer );
		update_post_meta( $id, '_oys_fb_answer', $answer );
		if ( '' === $answer || $answer === $old ) {
			return false;
		}
		$i = self::item( get_post( $id ) );
		$u = get_userdata( $i['author'] );
		if ( ! $u ) {
			return false;
		}
		$url  = '' !== $i['url'] ? $i['url'] : home_url( '/' );
		$body = '<p style="white-space:pre-line"><i>' . esc_html( mb_substr( $i['text'], 0, 400 ) ) . '</i></p><p style="white-space:pre-line">' . esc_html( $answer ) . '</p>';
		OYS_Emails::send( $u->user_email, __( 'We answered your feedback', 'olivia-studio' ), __( 'We answered your feedback', 'olivia-studio' ), $body, array(), array( __( 'Open the page', 'olivia-studio' ), $url ) );
		OYS_Studio_App::notify( (int) $u->ID, __( 'We answered your feedback', 'olivia-studio' ), mb_substr( $answer, 0, 200 ), $url, 'fba' . $id );
		return true;
	}
}

OYS_Feedback::init();
