<?php
/**
 * The equipment of one class (Olívia, 31 December: „küldj egy értesítést nekem az órák előtt 1 nappal és jelölhessem be
 * milyen eszköz kell majd, a vendégeknek óra előtt 1 órával pedig úgy küldd az emlékeztető emailt, hogy ezek az eszközök
 * legyenek benne”).
 *
 * A day before each class the teacher gets a push: „Tomorrow: what will people need?” – it opens the class in the
 * Studio, where she ticks the things (the class page's list first, then the usual ones) and may add a line of her own.
 * The reminder email before the class (and the booking email from then on) lists what she ticked; until she ticks
 * anything, the class page's „Mire lesz szükséged?” list goes, as before.
 */

defined( 'ABSPATH' ) || exit;

class OYS_Kit {

	const ASKED = 'oys_kit_asked'; // session id => when the teacher was asked

	public static function init() {
		add_action( 'oys_frequent', array( __CLASS__, 'ask' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'init', array( __CLASS__, 'migrate' ) );
	}

	/** Once: the reminder with the join link goes an hour before the class („óra előtt 1 órával”), if it was still the old 30 minutes. */
	public static function migrate() {
		if ( get_option( 'oys_kit_m1' ) ) {
			return;
		}
		update_option( 'oys_kit_m1', 1 );
		if ( 30 === (int) OYS_Settings::get( 'join_reminder_minutes' ) ) {
			OYS_Settings::update( array( 'join_reminder_minutes' => 60 ) );
		}
	}

	/** The usual things, beside the class page's own list. */
	public static function standard() {
		return array(
			array( __( 'Yoga mat', 'olivia-studio' ), __( 'or a non-slip blanket', 'olivia-studio' ) ),
			array( __( 'Yoga block', 'olivia-studio' ), __( 'or two thick books', 'olivia-studio' ) ),
			array( __( 'Yoga strap', 'olivia-studio' ), __( 'or a belt or a scarf', 'olivia-studio' ) ),
			array( __( 'Blanket and cushion', 'olivia-studio' ), __( 'for the relaxation', 'olivia-studio' ) ),
			array( __( 'Bolster', 'olivia-studio' ), __( 'or a rolled-up blanket', 'olivia-studio' ) ),
			array( __( 'Chair', 'olivia-studio' ), __( 'a steady one', 'olivia-studio' ) ),
			array( __( 'Towel', 'olivia-studio' ), '' ),
			array( __( 'Water', 'olivia-studio' ), '' ),
			array( __( 'Comfortable clothes', 'olivia-studio' ), '' ),
		);
	}

	private static function norm( $s ) {
		return strtolower( remove_accents( trim( (string) $s ) ) );
	}

	/** The class page's „Mire lesz szükséged?” list: [ 'items' => [ [ name, note ], … ], 'note' => '' ]. */
	public static function page_kit( $session ) {
		$kit = (array) apply_filters( 'oys_session_kit', array(), $session );
		return array(
			'items' => array_values( array_filter( (array) ( $kit['items'] ?? array() ), fn( $i ) => '' !== trim( (string) ( $i[0] ?? '' ) ) ) ),
			'note'  => trim( (string) ( $kit['note'] ?? '' ) ),
		);
	}

	/** Everything she can tick: the class page's things first, then the usual ones not on it. [ [ name, note, onPage ], … ] */
	public static function catalog( $session ) {
		$out  = array();
		$seen = array();
		foreach ( self::page_kit( $session )['items'] as $i ) {
			$out[]                          = array( (string) $i[0], (string) ( $i[1] ?? '' ), true );
			$seen[ self::norm( $i[0] ) ] = 1;
		}
		foreach ( self::standard() as $i ) {
			if ( ! isset( $seen[ self::norm( $i[0] ) ] ) ) {
				$out[]                          = array( $i[0], $i[1], false );
				$seen[ self::norm( $i[0] ) ] = 1;
			}
		}
		return $out;
	}

	/** What she ticked for this class (null: not yet). [ 'items' => [ names ], 'extra' => '', 'at' => time ] */
	public static function chosen( $session_id ) {
		$v = get_option( 'oys_kit_' . (int) $session_id );
		return is_array( $v ) ? $v : null;
	}

	public static function save( $session_id, array $names, $extra = '' ) {
		$names = array_values( array_unique( array_filter( array_map( fn( $n ) => mb_substr( sanitize_text_field( (string) $n ), 0, 80 ), $names ), 'strlen' ) ) );
		update_option( 'oys_kit_' . (int) $session_id, array( 'items' => array_slice( $names, 0, 20 ), 'extra' => mb_substr( sanitize_textarea_field( (string) $extra ), 0, 300 ), 'at' => time(), 'by' => get_current_user_id() ), false );
	}

	/** For the emails: what she ticked (with the notes the list has for them), or – until then – the class page's list. */
	public static function for_email( $session ) {
		$c = self::chosen( $session->id );
		if ( null === $c ) {
			return self::page_kit( $session );
		}
		$notes = array();
		foreach ( self::catalog( $session ) as $i ) {
			$notes[ self::norm( $i[0] ) ] = $i[1];
		}
		$items = array_map( fn( $n ) => array( $n, $notes[ self::norm( $n ) ] ?? '' ), (array) $c['items'] );
		return array( 'items' => $items, 'note' => (string) ( $c['extra'] ?? '' ) );
	}

	/** For the class's card in the Studio. */
	public static function sheet( $session ) {
		$c = self::chosen( $session->id );
		return array(
			'catalog' => array_map( fn( $i ) => array( 'name' => $i[0], 'note' => $i[1], 'page' => $i[2] ), self::catalog( $session ) ),
			'chosen'  => null === $c ? null : array_values( (array) $c['items'] ),
			'extra'   => null === $c ? '' : (string) ( $c['extra'] ?? '' ),
			'asked'   => isset( ( (array) get_option( self::ASKED, array() ) )[ (int) $session->id ] ),
		);
	}

	/**
	 * Every 5 minutes: a class starting within a day (and more than two hours away) whose teacher was not asked yet – a
	 * push to the ones who teach it („Holnap: milyen eszköz kell?”), opening the class in the Studio.
	 */
	public static function ask() {
		if ( ! class_exists( 'OYS_Studio_App' ) ) {
			return 0;
		}
		$asked = (array) get_option( self::ASKED, array() );
		$asked = array_filter( $asked, fn( $t ) => (int) $t > time() - 3 * DAY_IN_SECONDS );
		$list  = OYS_Schedule::query( array( 'from' => oys_utc_plus( 2 * HOUR_IN_SECONDS ), 'to' => oys_utc_plus( DAY_IN_SECONDS ), 'status' => 'scheduled' ) );
		$n     = 0;
		foreach ( $list as $s ) {
			if ( isset( $asked[ (int) $s->id ] ) || ( class_exists( 'OYS_Live' ) && OYS_Live::is_test( $s ) ) ) {
				continue;
			}
			$asked[ (int) $s->id ] = time();
			$when                  = oys_session_title( $s ) . ' · ' . oys_date( $s->starts_at, 'l' ) . ' ' . oys_time( $s->starts_at );
			foreach ( OYS_Studio_App::subscribers() as $uid ) {
				if ( OYS_Hub::can( $uid ) && OYS_Hub::can_session( $s, $uid ) && ! empty( OYS_Hub::prefs( $uid )['push_daily'] ) ) {
					$n += OYS_Studio_App::notify( $uid, __( 'Tomorrow: what will people need?', 'olivia-studio' ), $when . ' – ' . __( 'tick it, and the reminder email before the class tells everyone.', 'olivia-studio' ), OYS_Studio_App::url( 's' . (int) $s->id ), 'kit' . (int) $s->id ) ? 1 : 0;
				}
			}
		}
		update_option( self::ASKED, $asked, false );
		return $n;
	}

	public static function routes() {
		register_rest_route( OYS_Hub::NS, '/hub/class/(?P<id>\d+)/kit', array(
			'methods'             => 'POST',
			'permission_callback' => fn() => OYS_Hub::can(),
			'callback'            => function ( WP_REST_Request $r ) {
				$s = OYS_Schedule::get( (int) $r['id'] );
				if ( ! $s || ! OYS_Hub::can_session( $s ) ) {
					return new WP_Error( 'oys_hub', __( 'Class not found.', 'olivia-studio' ), array( 'status' => 404 ) );
				}
				self::save( $s->id, (array) $r->get_param( 'items' ), (string) $r->get_param( 'extra' ) );
				return OYS_Hub_Classes::sheet( OYS_Schedule::get( $s->id ) );
			},
		) );
	}
}

OYS_Kit::init();
