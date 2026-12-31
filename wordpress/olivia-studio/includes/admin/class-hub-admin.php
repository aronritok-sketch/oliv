<?php
/**
 * The Hub screen in wp-admin (Studio → Hub, the first page; for a teacher Teaching → Hub). One app-like screen for
 * the phone and the desktop: Today (the next classes with who's coming, the room, the numbers), Conversations
 * (messages, class chats, requests in one list, the customer's card beside the conversation), More (every other
 * Studio page as a tile) and the teacher's own settings. The data comes from OYS_Hub's REST routes.
 */

defined( 'ABSPATH' ) || exit;

class OYS_Hub_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'teacher_menu' ), 21 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_footer', array( __CLASS__, 'appbar' ) );
		// on the Hub the WordPress menu folds to icons: the Hub has its own navigation
		add_filter( 'admin_body_class', function ( $c ) {
			return self::is_hub_screen() ? $c . ' oys-hub-screen folded' : $c;
		} );
		// iPhone (the app on the home screen): the page may use the whole screen, the Hub keeps the status bar and the
		// home bar free itself (env(safe-area-inset-*)); without this the bars cover the top and the bottom of the Hub
		add_filter( 'admin_viewport_meta', fn( $m ) => self::is_hub_screen() ? $m . ',viewport-fit=cover' : $m );
	}

	public static function is_hub_screen() {
		$page = sanitize_key( $_GET['page'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		return is_admin() && in_array( $page, array( 'oys', 'oys-hub', 'oys-activity' ), true );
	}

	/** A teacher who isn't the studio gets the Hub first under Teaching. */
	public static function teacher_menu() {
		if ( current_user_can( 'oys_teach' ) && ! current_user_can( 'oys_manage' ) ) {
			add_submenu_page( 'oys-teach', __( 'Hub', 'olivia-studio' ), __( 'Hub', 'olivia-studio' ), 'oys_teach', 'oys-hub', array( __CLASS__, 'page' ), 0 );
		}
	}

	/** Any Studio / Teaching page (not the Hub itself). */
	public static function is_studio_screen() {
		$page = sanitize_key( $_GET['page'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		return is_admin() && str_starts_with( $page, 'oys' ) && ! self::is_hub_screen();
	}

	/**
	 * Áron, 16 November: „Az admint optimalizáld le teljesen telefonra” – on every Studio page a phone gets the Hub's
	 * bottom bar (Hub, messages, calendar, rosters, more) and its tables turn into cards (admin-mobile.js + admin.css).
	 */
	public static function appbar() {
		if ( ! self::is_studio_screen() || ! OYS_Hub::can() ) {
			return;
		}
		$manage = current_user_can( 'oys_manage' );
		$hub    = admin_url( 'admin.php?page=' . ( $manage ? 'oys' : 'oys-hub' ) );
		$page   = sanitize_key( $_GET['page'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$n      = OYS_Hub::counts()['total'];
		$svg    = fn( $d ) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
		$items  = array(
			array( $hub . '#today', __( 'Today', 'olivia-studio' ), '<path d="M4 11 12 4l8 7v8.5a1 1 0 0 1-1 1h-4.5V15h-5v5.5H5a1 1 0 0 1-1-1z"/>', false ),
			array( $hub . '#inbox', __( 'Messages', 'olivia-studio' ), '<path d="M4.5 6.5a2 2 0 0 1 2-2h11a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H11l-4.5 3.5V16.5a2 2 0 0 1-2-2z"/>', false, $n ),
			$manage ? array( admin_url( 'admin.php?page=oys-activity' ), __( 'Notifications', 'olivia-studio' ), '<path d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 2h-15z"/><path d="M10 20.5a2 2 0 0 0 4 0"/>', false, OYS_Activity::unread() ) : null,
			$manage ? array( admin_url( 'admin.php?page=oys-calendar' ), __( 'Calendar', 'olivia-studio' ), '<rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 9.5h17M8 3v4M16 3v4"/>', 'oys-calendar' === $page ) : array( admin_url( 'admin.php?page=oys-teach' ), __( 'My classes', 'olivia-studio' ), '<rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 9.5h17M8 3v4M16 3v4"/>', 'oys-teach' === $page ),
			$manage ? array( admin_url( 'admin.php?page=oys-schedule' ), __( 'Rosters', 'olivia-studio' ), '<path d="M9 6.5h11M9 12h11M9 17.5h11M4.5 6.5h.01M4.5 12h.01M4.5 17.5h.01"/>', 'oys-schedule' === $page ) : null,
			array( $hub . '#more', __( 'More', 'olivia-studio' ), '<rect x="4" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.5"/>', ! in_array( $page, array( 'oys-calendar', 'oys-schedule', 'oys-teach' ), true ) ),
		);
		echo '<nav class="oys-appbar" aria-label="' . esc_attr__( 'Studio', 'olivia-studio' ) . '">';
		foreach ( array_filter( $items ) as $it ) {
			echo '<a href="' . esc_url( $it[0] ) . '"' . ( $it[3] ? ' class="is-on" aria-current="page"' : '' ) . '>' . $svg( $it[2] ) . esc_html( $it[1] ) . ( ! empty( $it[4] ) ? '<i>' . (int) $it[4] . '</i>' : '' ) . '</a>'; // phpcs:ignore
		}
		echo '</nav>';
	}

	public static function enqueue() {
		if ( self::is_studio_screen() ) {
			wp_enqueue_script( 'oys-admin-mobile', OYS_URL . 'assets/admin-mobile.js', array(), OYS_VERSION, true );
		}
		if ( ! self::is_hub_screen() ) {
			return;
		}
		wp_enqueue_style( 'oys-hub', oys_look_css( 'hub' ), array(), OYS_VERSION );
		// a recording's pieces the teacher's browser still keeps (the class page was closed early) go up from the studio too
		wp_enqueue_script( 'oys-rec-safe', OYS_URL . 'assets/rec-safe.js', array(), OYS_VERSION, true );
		wp_enqueue_script( 'oys-hub', OYS_URL . 'assets/hub.js', array( 'oys-rec-safe' ), OYS_VERSION, true );
		wp_localize_script( 'oys-hub', 'OYS_HUB', self::boot() );
	}

	private static function boot() {
		return array_merge( array( 'v' => OYS_VERSION ), self::boot_data() );
	}

	private static function boot_data() {
		$manage = current_user_can( 'oys_manage' );
		$u      = wp_get_current_user();
		$a      = fn( $page, $args = '' ) => admin_url( 'admin.php?page=' . $page . $args );
		$guide  = array( 'book', __( 'Studio guide', 'olivia-studio' ), OYS_Studio_App::guide_url(), __( 'How everything works', 'olivia-studio' ) );
		$links  = $manage ? array(
			$guide,
			array( 'calendar', __( 'Calendar', 'olivia-studio' ), $a( 'oys-calendar' ), __( 'Classes, move, add', 'olivia-studio' ) ),
			array( 'list', __( 'Rosters & list', 'olivia-studio' ), $a( 'oys-schedule' ), __( 'Who is coming, check-in', 'olivia-studio' ) ),
			array( 'star', __( 'Private requests', 'olivia-studio' ), $a( 'oys-private' ), __( 'Offers, one-to-one', 'olivia-studio' ) ),
			array( 'users', __( 'Customers', 'olivia-studio' ), $a( 'oys-customers' ), __( 'Passes, history, notes', 'olivia-studio' ) ),
			array( 'card', __( 'Payments', 'olivia-studio' ), $a( 'oys-orders' ), __( 'Receipts, refunds', 'olivia-studio' ) ),
			array( 'tag', __( 'Prices & passes', 'olivia-studio' ), $a( 'oys-products' ), __( 'What people can buy', 'olivia-studio' ) ),
			array( 'gift', __( 'Gift cards', 'olivia-studio' ), $a( 'oys-gifts' ), '' ),
			array( 'percent', __( 'Coupons & rewards', 'olivia-studio' ), $a( 'oys-rewards' ), '' ),
			array( 'send', __( 'Newsletter', 'olivia-studio' ), $a( 'oys-newsletter' ), '' ),
			array( 'clock', __( 'Notes & reminders', 'olivia-studio' ), $a( 'oys-notes' ), __( 'Reminds you on your phone and by email', 'olivia-studio' ) ),
			array( 'mail', __( 'Emails & reminders', 'olivia-studio' ), $a( 'oys-emails' ), '' ),
			array( 'chart', __( 'Overview', 'olivia-studio' ), $a( 'oys-today' ), __( 'Numbers, next 7 days', 'olivia-studio' ) ),
			array( 'teacher', __( 'Teachers', 'olivia-studio' ), $a( 'oys-teachers' ), '' ),
			array( 'gear', __( 'Settings', 'olivia-studio' ), $a( 'oys-settings' ), '' ),
			array( 'video', __( 'Live class test', 'olivia-studio' ), $a( 'oys-live-lab' ), __( 'Every live class feature, on the real LiveKit', 'olivia-studio' ) ),
			array( 'check', __( 'Test mode', 'olivia-studio' ), $a( 'oys-test' ), class_exists( 'OYS_Testbench' ) && OYS_Testbench::on() ? __( 'On: test guests and classes exist', 'olivia-studio' ) : __( 'Try every process, for real', 'olivia-studio' ) ),
			// the website's content, so that the app needs no WordPress menu (Áron: „appnak tűnjön 100%-ban”)
			array( 'note', __( 'Edit the website', 'olivia-studio' ), home_url( '/?szerkesztes=1' ), __( 'Texts and photos, on the page', 'olivia-studio' ) ),
			array( 'book', __( 'Articles', 'olivia-studio' ), admin_url( 'edit.php' ), '' ),
			array( 'list', __( 'FAQ', 'olivia-studio' ), admin_url( 'edit.php?post_type=oy_faq' ), '' ),
			array( 'star', __( 'Class pages', 'olivia-studio' ), admin_url( 'edit.php?post_type=oy_class' ), '' ),
			array( 'camera', __( 'Photos', 'olivia-studio' ), admin_url( 'upload.php' ), '' ),
			array( 'globe', __( 'Open the website', 'olivia-studio' ), home_url( '/' ), '' ),
		) : array(
			$guide,
			array( 'calendar', __( 'My classes', 'olivia-studio' ), $a( 'oys-teach' ), __( 'Rosters, write to the class', 'olivia-studio' ) ),
			array( 'user', __( 'My profile', 'olivia-studio' ), $a( 'oys-teach-profile' ), __( 'Photos, introduction', 'olivia-studio' ) ),
			array( 'card', __( 'My statement', 'olivia-studio' ), $a( 'oys-teach-statement' ), '' ),
			array( 'globe', __( 'Open the website', 'olivia-studio' ), home_url( '/' ), '' ),
		);
		return array(
			'root'    => esc_url_raw( rest_url( OYS_Hub::NS . '/hub/' ) ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'manage'  => $manage,
			'name'    => $u->first_name ?: $u->display_name,
			'today'   => oys_date( oys_now(), 'l, F j' ),
			'links'   => $links,
			'logout'  => wp_logout_url( home_url( '/' ) ),
			'emails'  => $manage ? $a( 'oys-emails' ) : '',
			'customers' => $manage ? $a( 'oys-customers' ) : '',
			'notes'   => $manage ? $a( 'oys-notes' ) : '',
			'start'   => 'oys-activity' === sanitize_key( $_GET['page'] ?? '' ) ? 'alerts' : '', // phpcs:ignore WordPress.Security.NonceVerification
			'activity' => $manage ? OYS_Activity::unread() : 0,
			'actCats' => $manage ? OYS_Activity::categories() : array(),
			'privUrl' => $a( 'oys-private', '&request=' ),
			'boot'    => array( 'today' => OYS_Hub::today(), 'me' => OYS_Hub::prefs() + array( 'name' => OYS_Hub::chat_name( $u->ID ) ) ),
			'app'     => array(
				'link'  => OYS_Studio_App::url(),
				'guide' => OYS_Studio_App::guide_url(),
				'sw'    => home_url( '/?oys_app=sw' ),
				'scope' => (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ),
			),
			'i18n'    => self::strings(),
		);
	}

	private static function strings() {
		return array(
			'hub'           => __( 'Hub', 'olivia-studio' ),
			'hi'            => __( 'Hi, %s!', 'olivia-studio' ),
			'today'         => __( 'Today', 'olivia-studio' ),
			'inbox'         => __( 'Messages', 'olivia-studio' ),
			'calendar'      => __( 'Calendar', 'olivia-studio' ),
			'more'          => __( 'More', 'olivia-studio' ),
			'settings'      => __( 'My settings', 'olivia-studio' ),
			'all'           => __( 'All', 'olivia-studio' ),
			'unread'        => __( 'Unread', 'olivia-studio' ),
			'messages'      => __( 'Conversations', 'olivia-studio' ),
			'chats'         => __( 'Class chats', 'olivia-studio' ),
			'requests'      => __( 'Requests', 'olivia-studio' ),
			'done'          => __( 'Done', 'olivia-studio' ),
			'search'        => __( 'Search names, messages…', 'olivia-studio' ),
			'empty'         => __( 'Nothing here. When someone writes, it shows up here.', 'olivia-studio' ),
			'pick'          => __( 'Choose a conversation on the left.', 'olivia-studio' ),
			'newMsg'        => __( 'New message', 'olivia-studio' ),
			'to'            => __( 'To whom?', 'olivia-studio' ),
			'findCustomer'  => __( 'Type a name or email', 'olivia-studio' ),
			'write'         => __( 'Write a message…', 'olivia-studio' ),
			'writeNote'     => __( 'A note only you see…', 'olivia-studio' ),
			'send'          => __( 'Send', 'olivia-studio' ),
			'photo'         => __( 'Photo', 'olivia-studio' ),
			'addPhoto'      => __( 'Add a photo', 'olivia-studio' ),
			'removePhoto'   => __( 'Remove the photo', 'olivia-studio' ),
			'quick'         => __( 'Quick answers', 'olivia-studio' ),
			'note'          => __( 'Note', 'olivia-studio' ),
			'noteHint'      => __( 'Internal note: the customer doesn\'t see it', 'olivia-studio' ),
			'markDone'      => __( 'Done', 'olivia-studio' ),
			'reopen'        => __( 'Reopen', 'olivia-studio' ),
			'back'          => __( 'Back', 'olivia-studio' ),
			'info'          => __( 'Details', 'olivia-studio' ),
			'you'           => __( 'You', 'olivia-studio' ),
			'seen'          => __( 'Read', 'olivia-studio' ),
			'sent'          => __( 'Sent', 'olivia-studio' ),
			'website'       => __( 'From the website', 'olivia-studio' ),
			'request'       => __( 'Private request', 'olivia-studio' ),
			'makeOffer'     => __( 'Send an offer', 'olivia-studio' ),
			'openRequest'   => __( 'Open the request', 'olivia-studio' ),
			'internal'      => __( 'Note', 'olivia-studio' ),
			'classChat'     => __( 'Class chat', 'olivia-studio' ),
			'room'          => __( 'Go to the room', 'olivia-studio' ),
			'roomNow'       => __( 'Start the class', 'olivia-studio' ),
			'roster'        => __( 'Roster', 'olivia-studio' ),
			'chat'          => __( 'Chat', 'olivia-studio' ),
			'booked'        => __( '%1$d of %2$d booked', 'olivia-studio' ),
			'waitlist'      => __( '%d on the waitlist', 'olivia-studio' ),
			'nobody'        => __( 'Nobody has booked yet.', 'olivia-studio' ),
			'health'        => __( 'Health note', 'olivia-studio' ),
			'noClasses'     => __( 'No classes in the next days.', 'olivia-studio' ),
			'nextClasses'   => __( 'Next classes', 'olivia-studio' ),
			'needsYou'      => __( 'Waiting for you', 'olivia-studio' ),
			'newMessages'   => __( 'New messages', 'olivia-studio' ),
			'chatUnread'    => __( 'Class chats', 'olivia-studio' ),
			'newRequests'   => __( 'Private requests', 'olivia-studio' ),
			'allClear'      => __( 'All answered. 🌿', 'olivia-studio' ),
			'numbers'       => __( 'Numbers', 'olivia-studio' ),
			'payments'      => __( 'Latest payments', 'olivia-studio' ),
			'customer'      => __( 'Customer', 'olivia-studio' ),
			'passes'        => __( 'Passes', 'olivia-studio' ),
			'noPasses'      => __( 'No valid pass.', 'olivia-studio' ),
			'left'          => __( '%1$d of %2$d left', 'olivia-studio' ),
			'until'         => __( 'until %s', 'olivia-studio' ),
			'upcoming'      => __( 'Booked classes', 'olivia-studio' ),
			'noUpcoming'    => __( 'No upcoming class.', 'olivia-studio' ),
			'privates'      => __( 'Private requests', 'olivia-studio' ),
			'since'         => __( 'Customer since %s', 'olivia-studio' ),
			'visits'        => __( '%d classes so far', 'olivia-studio' ),
			'openCustomer'  => __( 'Open the customer page', 'olivia-studio' ),
			'call'          => __( 'Call', 'olivia-studio' ),
			'email'         => __( 'Email', 'olivia-studio' ),
			'noAccount'     => __( 'No account yet: wrote on the website. Your answer goes by email.', 'olivia-studio' ),
			'people'        => __( 'In this class', 'olivia-studio' ),
			'chatClosed'    => __( 'The chat is closed for the participants; you can still write.', 'olivia-studio' ),
			'deleteMsg'     => __( 'Remove', 'olivia-studio' ),
			'confirmDelete' => __( 'Remove this message from the class chat?', 'olivia-studio' ),
			'error'         => __( 'Something went wrong. Try again.', 'olivia-studio' ),
			'offline'       => __( 'No connection. Retrying…', 'olivia-studio' ),
			'appTitle'        => __( 'The Studio on your phone', 'olivia-studio' ),
			'appHelp'         => __( 'Your own link to the Hub. Put it on your home screen and it opens like an app, with the logo.', 'olivia-studio' ),
			'appInstall'      => __( 'Install the app', 'olivia-studio' ),
			'appInstalled'    => __( 'The app is on this device. You are using it now.', 'olivia-studio' ),
			'appStepsIos'     => array(
				__( 'Open this page in Safari.', 'olivia-studio' ),
				__( 'Tap the Share button (the square with the arrow) at the bottom.', 'olivia-studio' ),
				__( 'Choose „Add to Home Screen”, then „Add”.', 'olivia-studio' ),
				__( 'Open the Studio from the new icon on the home screen and switch on the notifications below.', 'olivia-studio' ),
			),
			'appStepsAndroid' => array(
				__( 'Open this page in Chrome.', 'olivia-studio' ),
				__( 'Tap the menu (⋮) at the top right.', 'olivia-studio' ),
				__( 'Choose „Install app” or „Add to Home screen”.', 'olivia-studio' ),
				__( 'Open the Studio from the new icon and switch on the notifications below.', 'olivia-studio' ),
			),
			'copy'            => __( 'Copy', 'olivia-studio' ),
			'copied'          => __( 'Link copied.', 'olivia-studio' ),
			'pushTitle'       => __( 'Notifications on this device', 'olivia-studio' ),
			'pushHelp'        => __( 'New messages, requests, website messages and class chat messages (not during the class) arrive as a notification, also when the app is closed.', 'olivia-studio' ),
			'pushOn'          => __( 'Turn on notifications', 'olivia-studio' ),
			'pushIsOn'        => __( 'Notifications are on on this device.', 'olivia-studio' ),
			'pushOff'         => __( 'Turn off', 'olivia-studio' ),
			'pushTest'        => __( 'Send a test', 'olivia-studio' ),
			'kitTitle'        => __( 'What people need for the class', 'olivia-studio' ),
			'kitNotYet'       => __( 'Not chosen yet: the class page list goes in the emails. Tick what is needed this time – the reminder email before the class lists it.', 'olivia-studio' ),
			'kitChosen'       => __( 'The reminder email before the class lists what is ticked.', 'olivia-studio' ),
			'kitExtra'        => __( 'Anything else (goes in the email too)', 'olivia-studio' ),
			'kitExtraPh'      => __( 'e.g. a small ball, a free wall', 'olivia-studio' ),
			'kitSave'         => __( 'Save the list', 'olivia-studio' ),
			'kitSaved'        => __( 'Saved – the reminder email will list it.', 'olivia-studio' ),
			'pushLogTitle'    => __( 'The last notifications sent to you (when they left the site):', 'olivia-studio' ),
			/* translators: %d: the push service's HTTP answer */
			'pushLogFail'     => __( 'not taken (%d)', 'olivia-studio' ),
			'pushSent'        => __( 'Sent: it arrives in a few seconds.', 'olivia-studio' ),
			'pushNo'          => __( 'This browser cannot show notifications. Use the app from the home screen, or Chrome / Safari.', 'olivia-studio' ),
			'pushDenied'      => __( 'Notifications are blocked for this site. Allow them in the phone\'s settings, then try again.', 'olivia-studio' ),
			'pushIosFirst'    => __( 'On an iPhone, first put the Studio on the home screen (steps above) and open it from there: then you can switch on the notifications here.', 'olivia-studio' ),
			'guide'           => __( 'Studio guide', 'olivia-studio' ),
			'passesTitle'     => __( 'Passes and sessions', 'olivia-studio' ),
			'afterClass'      => __( 'After class: who came?', 'olivia-studio' ),
			'toMark'          => __( '%d to mark', 'olivia-studio' ),
			'reports'         => __( 'Reports', 'olivia-studio' ),
			'notesTitle'      => __( 'Reminders', 'olivia-studio' ),
			'notesNone'       => __( 'Nothing to remember this week.', 'olivia-studio' ),
			'notesAll'        => __( 'Notes & reminders', 'olivia-studio' ),
			'notesDue'        => __( 'Due', 'olivia-studio' ),
			'reportsSub'      => __( 'Attendance, revenue, regulars', 'olivia-studio' ),
			'prevWeek'        => __( 'Previous week', 'olivia-studio' ),
			'nextWeek'        => __( 'Next week', 'olivia-studio' ),
			'thisWeek'        => __( 'This week', 'olivia-studio' ),
			'editCalendar'    => __( 'New class, move, cancel', 'olivia-studio' ),
			'noClassDay'      => __( 'No class', 'olivia-studio' ),
			'came'            => __( '%1$d of %2$d came', 'olivia-studio' ),
			'loading'         => __( 'Loading…', 'olivia-studio' ),
			'dueHere'         => __( 'to pay here: %s', 'olivia-studio' ),
			'wasInRoom'       => __( 'was in the room', 'olivia-studio' ),
			'notInRoom'       => __( 'did not come into the room', 'olivia-studio' ),
			'here'            => __( 'Here', 'olivia-studio' ),
			'missed'          => __( 'Did not come', 'olivia-studio' ),
			'paidCash'        => __( 'Paid', 'olivia-studio' ),
			'close'           => __( 'Close', 'olivia-studio' ),
			'cameN'           => __( 'came', 'olivia-studio' ),
			'missedN'         => __( 'did not come', 'olivia-studio' ),
			'unmarked'        => __( 'not marked', 'olivia-studio' ),
			'bookedN'         => __( 'booked', 'olivia-studio' ),
			'waitingN'        => __( 'on the waitlist', 'olivia-studio' ),
			'allHere'         => __( 'Everyone came', 'olivia-studio' ),
			'autoLive'        => __( 'If you don\'t mark them, %d hours after the class whoever was in the live room is marked as here, the others as not come.', 'olivia-studio' ),
			'autoPlain'       => __( 'If you don\'t mark them, %d hours after the class everyone booked is marked as here.', 'olivia-studio' ),
			'fullRoster'      => __( 'Full roster', 'olivia-studio' ),
			// the recordings (Áron, 18 December: „a stúdió hubba tedd bele a felvételeket is”)
			'recordings'      => __( 'Recordings', 'olivia-studio' ),
			'recSub'          => __( 'The recorded live classes', 'olivia-studio' ),
			'recNew'          => __( 'New recordings', 'olivia-studio' ),
			'recAll'          => __( 'All recordings', 'olivia-studio' ),
			'recNone'         => __( 'No recordings yet. When you record a live class, it is here.', 'olivia-studio' ),
			/* translators: 1: days the participants can watch it, 2: days it stays on the server */
			'recHelp'         => __( 'The participants can watch a recording for %1$d days after the class; it is deleted from the server after %2$d days (a copy on the Drive stays).', 'olivia-studio' ),
			/* translators: %d: minutes */
			'recMin'          => __( '%d min', 'olivia-studio' ),
			/* translators: %d: people */
			'recBooked'       => __( '%d people booked', 'olivia-studio' ),
			/* translators: %s: date */
			'recOpen'         => __( 'The participants can watch it until %s', 'olivia-studio' ),
			'recClosed'       => __( 'The participants can no longer watch it', 'olivia-studio' ),
			/* translators: %s: date */
			'recGone'         => __( 'deleted from the server on %s', 'olivia-studio' ),
			/* translators: %d: number of the part */
			'recPart'         => __( 'Part %d', 'olivia-studio' ),
			'recPlayClass'    => __( 'Play the recording', 'olivia-studio' ),
			'recPage'         => __( 'The class page and memo', 'olivia-studio' ),
			'recSave'         => __( 'Save to my computer', 'olivia-studio' ),
			'recDrive'        => __( 'Save to the Drive', 'olivia-studio' ),
			'recDriveAgain'   => __( 'Save to the Drive again', 'olivia-studio' ),
			'recDriveOpen'    => __( 'On the Drive: open', 'olivia-studio' ),
			/* translators: %s: the Google account's email address */
			'recDriveWho'     => __( 'Drive account: %s', 'olivia-studio' ),
			'recDriveOn'      => __( 'Google Drive is connected.', 'olivia-studio' ),
			'recDriveFolder'  => __( 'Open the Drive folder', 'olivia-studio' ),
			/* translators: %d: days */
			'recDriveNone'    => __( 'No Google Drive is connected yet: the recordings are only on the server, which deletes them %d days after the class.', 'olivia-studio' ),
			'recDriveGoing'   => __( 'Going to the Drive…', 'olivia-studio' ),
			'recBad'          => __( 'This device can\'t play this recording. Watch it on a computer (Chrome), or save it with „Save to my computer” and open it from there.', 'olivia-studio' ),
			'firstClass'      => __( 'First class', 'olivia-studio' ),
			'heldTitle'       => __( 'From Motibro (not bookable online)', 'olivia-studio' ),
			/* translators: 1: sessions, 2: their value */
			'heldLine'        => __( '%1$s sessions left · worth %2$s', 'olivia-studio' ),
			'heldHow'         => __( 'Redeem or make bookable online', 'olivia-studio' ),
			'wasAway'         => __( 'Back after a long time', 'olivia-studio' ),
			'addPerson'       => __( 'Add someone', 'olivia-studio' ),
			'addHelp'         => __( 'With their pass if they have one (one class is used), else to pay at the studio.', 'olivia-studio' ),
			'cancelBk'        => __( 'Cancel', 'olivia-studio' ),
			/* translators: %s: the person's name */
			'cancelAsk'       => __( 'Cancel %s\'s booking?', 'olivia-studio' ),
			/* translators: %d: hours */
			'cancelOnTime'    => __( 'In time (at least %d hours before the class): the class goes back to them.', 'olivia-studio' ),
			/* translators: %d: hours */
			'cancelLate'      => __( 'Late (less than %d hours before the class): by the rules the class is used up.', 'olivia-studio' ),
			'cancelForgive'   => __( 'Give the class back anyway', 'olivia-studio' ),
			'cancelMail'      => __( 'They get an email about it.', 'olivia-studio' ),
			'cancelGo'        => __( 'Cancel the booking', 'olivia-studio' ),
			'cancelKeep'      => __( 'Keep it', 'olivia-studio' ),
			'cancelled'       => __( 'Cancelled.', 'olivia-studio' ),
			'cancelHelp'      => __( 'Someone wrote or called that they can\'t come? Cancel their booking here. The cancellation rules decide whether the class goes back to them, as if they had cancelled themselves – and you can give it back anyway.', 'olivia-studio' ),
			'added'           => __( 'Added to the class', 'olivia-studio' ),
			'prevMonth'       => __( 'Previous month', 'olivia-studio' ),
			'nextMonth'       => __( 'Next month', 'olivia-studio' ),
			'byClass'         => __( 'By class', 'olivia-studio' ),
			'byClassLine'     => __( '%1$s classes · %2$s booked · %3$s came · %4$s per class', 'olivia-studio' ),
			'birthdays'       => __( 'Birthdays today', 'olivia-studio' ),
			'greet'           => __( 'Greet', 'olivia-studio' ),
			'regulars'        => __( 'Regulars (90 days)', 'olivia-studio' ),
			'writeTo'         => __( 'Message', 'olivia-studio' ),
			'drifting'        => __( 'Drifting away', 'olivia-studio' ),
			'driftingHelp'    => __( 'They came regularly, but not in the last 30 days and have nothing booked. A kind message often brings them back.', 'olivia-studio' ),
			'exportCsv'       => __( 'Download the month (Excel)', 'olivia-studio' ),
			'noneYet'         => __( 'Nobody yet.', 'olivia-studio' ),
			'allCustomers'    => __( 'Every customer\'s passes', 'olivia-studio' ),
			'notifyTitle'   => __( 'New in the Hub', 'olivia-studio' ),
			'emailMe'       => __( 'Email me', 'olivia-studio' ),
			'pushMe'        => __( 'Notifications on the phone', 'olivia-studio' ),
			'pushBookings'  => __( 'New bookings, cancellations, waitlist', 'olivia-studio' ),
			'pushSheet'     => __( 'After class: „who came?” (the attendance sheet)', 'olivia-studio' ),
			'pushDaily'     => __( 'Every morning: the day ahead (around 7:30)', 'olivia-studio' ),
			'pushActivity'  => __( 'Everything else on the website: new accounts, payments, newsletter signups, call-back requests, activated accounts', 'olivia-studio' ),
			'alerts'        => __( 'Notifications', 'olivia-studio' ),
			'alertsHelp'    => __( 'Everything that happens on the website: every form sent, accounts, logins, bookings, payments, the newsletter. Who, what and from where.', 'olivia-studio' ),
			'alertsNone'    => __( 'Nothing yet. When someone sends a form on the website, it shows up here.', 'olivia-studio' ),
			'alertsMore'    => __( 'Earlier', 'olivia-studio' ),
			'alertsNew'     => __( 'New', 'olivia-studio' ),
			'alertsTest'    => __( 'Test', 'olivia-studio' ),
			'alertsOpen'    => __( 'Open it', 'olivia-studio' ),
			'pushNote'      => __( 'Messages and class chats always come. Switch the notifications on for this phone above.', 'olivia-studio' ),
			'emailMessages' => __( 'when someone writes to me', 'olivia-studio' ),
			'emailChat'     => __( 'when someone writes in a class chat (not during the class)', 'olivia-studio' ),
			'emailNote'     => __( 'At most one email per conversation every 15 minutes, and none while the Hub is open.', 'olivia-studio' ),
			'studioEmails'  => __( 'The studio\'s emails are switched on and off under Emails & reminders.', 'olivia-studio' ),
			'chatName'      => __( 'My name in the class chats', 'olivia-studio' ),
			'replies'       => __( 'My quick answers', 'olivia-studio' ),
			'repliesHelp'   => __( 'One per line. In a conversation, tap „Quick answers” and choose one.', 'olivia-studio' ),
			'save'          => __( 'Save', 'olivia-studio' ),
			'saved'         => __( 'Saved.', 'olivia-studio' ),
			'logout'        => __( 'Log out', 'olivia-studio' ),
			'loadMore'      => __( 'Earlier messages', 'olivia-studio' ),
			'justNow'       => __( 'now', 'olivia-studio' ),
		);
	}

	public static function page() {
		echo '<div class="oys-hub-wrap"><div id="oys-hub" class="hub" aria-live="polite"><p class="hub__loading">' . esc_html__( 'Loading…', 'olivia-studio' ) . '</p></div>'
			. '<noscript><p>' . esc_html__( 'The Hub needs JavaScript.', 'olivia-studio' ) . '</p></noscript></div>';
	}
}

OYS_Hub_Admin::init();
