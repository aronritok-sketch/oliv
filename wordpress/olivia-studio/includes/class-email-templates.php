<?php
/**
 * The texts of every automatic email, editable in Studio → Emails.
 *
 * Each email has a subject, a heading, a message (shown before the automatic details such as
 * the class, guests or join link), an optional closing note and the button label. They can
 * use placeholders like {first_name} or {class}; unknown placeholders are left as they are.
 * Every email can be switched off. Saved texts live in the `oys_email_templates` option;
 * anything not saved falls back to the defaults below.
 */

defined( 'ABSPATH' ) || exit;

class OYS_Email_Templates {

	const OPTION = 'oys_email_templates';

	const COMMON = array( 'first_name', 'studio', 'class', 'date', 'date_short', 'day', 'time', 'location' );

	/**
	 * key => [ label, group, to (customer|guest|studio), when, subject, heading, message, closing, button, vars ]
	 * Studio notices only have label/group/to/when (no editable text).
	 */
	public static function registry() {
		$r = array(
			// Bookings
			'booking_confirmed' => array( __( 'Booking confirmation', 'olivia-studio' ), 'bookings', 'customer', __( 'Right after booking or paying; with a calendar file and the join link for online', 'olivia-studio' ),
				'Booked: {class}, {date_short}', "You're booked", "Hi {first_name}, you're booked. See you on the mat!", 'Please arrive 10 minutes early. Bring a mat if you have one, water, and a warm layer for the relaxation.', 'Manage booking' ),
			// Áron, 14 December: the recording of an online class is ready – to everyone who booked it, once
			'replay_ready'      => array( __( 'Recording of the class', 'olivia-studio' ), 'bookings', 'customer', __( 'After an online class, when its recording is ready: to everyone who booked it, once', 'olivia-studio' ),
				'You can watch {class} again', 'The recording is ready', 'Hi {first_name}, the recording of {class} ({date_short}) is ready. Only {teacher} is on it. You can watch it until {until}, as many times as you like.', 'It is also in your account, under Bookings.', 'Watch the class again', array( 'teacher', 'until' ) ),
			'guests_added'      => array( __( 'Guests added', 'olivia-studio' ), 'bookings', 'customer', __( 'When someone adds guests to their booking later', 'olivia-studio' ),
				'Guests added: {class}, {date_short}', 'Guests added', 'Hi {first_name}, your guests are booked in with you.', '', 'Manage booking' ),
			'guest_invite'      => array( __( 'Invitation to a guest', 'olivia-studio' ), 'bookings', 'guest', __( 'To a guest who was given an email address', 'olivia-studio' ),
				'{host} booked you into {class}', "You're coming to yoga", 'Hi {guest_name}, {host} booked you a spot. See you on the mat!', 'New to yoga? Tell Olivia before class about any injuries or health conditions.', 'About the classes', array( 'guest_name', 'host' ) ),
			'booking_cancelled' => array( __( 'Booking cancelled by the customer', 'olivia-studio' ), 'bookings', 'customer', __( 'When someone cancels their booking or removes a guest', 'olivia-studio' ),
				'Cancelled: {class}, {date_short}', 'Booking cancelled', 'Your booking has been cancelled.', '', 'Book another class' ),
			'class_cancelled'   => array( __( 'Class cancelled by the studio', 'olivia-studio' ), 'bookings', 'customer', __( 'When you cancel a class or a booking; the reason you type is added', 'olivia-studio' ),
				'Cancelled: {class}, {date_short}', 'Class cancelled', "I'm sorry, this session has been cancelled. {reason}", '', 'Book another class', array( 'reason' ) ),
			'guest_cancelled'   => array( __( 'Cancellation to a guest', 'olivia-studio' ), 'bookings', 'guest', __( 'To a guest with an email when their spot is cancelled', 'olivia-studio' ),
				'Cancelled: {class}, {date_short}', 'Class cancelled', 'Hi {guest_name}, your spot in this class has been cancelled.', '', '', array( 'guest_name' ) ),
			'class_cancelled_minimum' => array( __( 'Class cancelled: not enough people', 'olivia-studio' ), 'bookings', 'customer', __( 'When a class is cancelled automatically because fewer than the minimum signed up; with other dates to book', 'olivia-studio' ),
				'Cancelled: {class}, {date_short}', 'Class cancelled', "Hi {first_name}, not enough people signed up for {class} on {day}, so it won't go ahead this time. I'm sorry!", 'I hope to see you at another class soon.', 'See the timetable' ),
			'minimum_nudge'     => array( __( 'Bring a friend (class needs more people)', 'olivia-studio' ), 'bookings', 'customer', __( 'Before the decision time, when a class has fewer people than its minimum (hours set under Locations)', 'olivia-studio' ),
				'{class} needs {missing}', 'Bring a friend?', "Hi {first_name}, {class} on {day} at {time} needs {missing} to go ahead. Know someone who'd enjoy it? Bring them along!", "If there still aren't enough people by {deadline}, the class is cancelled and your class goes back on your pass.", 'Book for a friend', array( 'missing', 'deadline' ) ),
			'session_changed'   => array( __( 'Class time or place changed', 'olivia-studio' ), 'bookings', 'customer', __( 'When you move a class in the calendar and tick "email the people booked"', 'olivia-studio' ),
				'Changed: {class}, {day} {date_short}, {time}', 'Your class has changed', "Hi {first_name}, there's a change to your class. Your spot is kept, nothing to do if the new details work for you.", "Can't make the new time? Cancel in your account and your class goes back on your pass (or you get a class credit).", 'My bookings' ),
			'waitlist_promoted' => array( __( 'Moved in from the waitlist', 'olivia-studio' ), 'bookings', 'customer', __( 'When a spot opens and someone with a pass or membership is booked in automatically', 'olivia-studio' ),
				"You're in: {class}, {date_short}", "You're off the waitlist", "Good news: a spot opened up and you're in. {how}", "Can't make it after all? Cancel from your account so the next person can come.", 'Manage booking', array( 'how' ) ),
			'waitlist_spot_open' => array( __( 'A spot opened (waitlist)', 'olivia-studio' ), 'bookings', 'customer', __( 'When a spot opens: to those on the waitlist, and whoever books first gets it', 'olivia-studio' ),
				'A spot opened: {class}, {date_short}', 'A spot is free', "A spot just opened in a class you're waiting for. It goes to whoever books first.", '', 'Book now' ),
			// Reminders
			'reminder'          => array( __( 'Class reminder', 'olivia-studio' ), 'reminders', 'customer', __( 'Before the class, at the times set under Reminders', 'olivia-studio' ),
				'Reminder: {class}, {day} {time}', 'See you soon', 'Hi {first_name}, a quick reminder about your class.', "Can't come? Please cancel in your account so someone on the waitlist can take your spot.", 'My bookings' ),
			'join_reminder'     => array( __( 'Online: link before the class', 'olivia-studio' ), 'reminders', 'customer', __( 'To everyone joining online, shortly before the class starts', 'olivia-studio' ),
				'Starting soon: {class} (live online), {time}', 'Your class starts soon', "Hi {first_name}, the live class starts at {time}. Here's your link to join.", 'Charge your device before you join, set up where the camera sees your mat (or keep it off) and keep your microphone muted.', '' ),
			'pass_expiring'     => array( __( 'Pass about to expire', 'olivia-studio' ), 'reminders', 'customer', __( 'When unused classes on a pass are about to expire (days set under Reminders)', 'olivia-studio' ),
				'Your {pass} expires on {expires}', 'Use your classes', "Hi {first_name}, you still have {classes_left} on your {pass}, valid until {expires}. Book a class so they don't go to waste.", '', 'Book a class', array( 'pass', 'classes_left', 'expires' ) ),
			// Passes, gifts, account
			'welcome'           => array( __( 'Welcome (new account)', 'olivia-studio' ), 'account', 'customer', __( 'When someone creates an account', 'olivia-studio' ),
				'Welcome to {studio}', 'Welcome', 'Hi {first_name}, welcome! Your account is ready.', 'From your account you can book and cancel classes, see your passes and receipts, and request private sessions.', 'Go to my account' ),
			'pass_purchased'    => array( __( 'Pass bought', 'olivia-studio' ), 'account', 'customer', __( 'After buying a class pass', 'olivia-studio' ),
				'Your pass is ready', 'Your pass is ready', 'Thank you! Your pass is ready to use.', '', 'Book a class', array( 'pass' ) ),
			'gift_card'         => array( __( 'Gift card to the recipient', 'olivia-studio' ), 'account', 'guest', __( 'To the person who receives a gift card', 'olivia-studio' ),
				'{from} sent you a yoga gift', 'A gift for you', 'Hi {recipient}, {from} sent you a gift: {gift}.', 'Create a free account (or log in), open "Passes" and enter the code. Then book whenever you like.', 'Redeem my gift', array( 'recipient', 'from', 'gift' ) ),
			'gift_receipt'      => array( __( 'Gift card receipt', 'olivia-studio' ), 'account', 'customer', __( 'To the buyer of a gift card', 'olivia-studio' ),
				'Your gift card was sent', 'Gift sent', 'Thank you! Your gift card was sent to {recipient_email}.', '', '', array( 'recipient_email' ) ),
			// Rewards
			'birthday'          => array( __( 'Birthday gift code', 'olivia-studio' ), 'account', 'customer', __( 'On the birthday of customers who added it to their profile (percentage and days under Coupons & rewards)', 'olivia-studio' ),
				'Happy birthday, {first_name}!', 'Happy birthday', "Happy birthday, {first_name}! Here's a little gift from me: {percent} off a class pass or a drop-in class, until {expires}.", 'Enjoy your day, and see you on the mat!', 'Use my gift', array( 'percent', 'code', 'expires' ) ),
			'raffle_winner'     => array( __( 'Loyalty draw: the winner', 'olivia-studio' ), 'account', 'customer', __( 'To the customer whose ticket was drawn', 'olivia-studio' ),
				'You won: {prize}!', 'You won!', "Congratulations, {first_name}! You came to {tickets} classes in {period}, and your ticket was drawn: {prize} is now in your account. Thank you for practicing with me so faithfully!", '', 'See my passes', array( 'prize', 'tickets', 'period' ) ),
			'raffle_announcement' => array( __( 'Loyalty draw: newsletter to everyone', 'olivia-studio' ), 'account', 'customer', __( 'Sent to the newsletter subscribers after the draw (no names); the heading is the preview line', 'olivia-studio' ),
				'The {period} draw: {prize} has a new home', 'Every class is a ticket', "Hi {first_name},\n\nthe {period} draw is done: {prize} went to one of our most dedicated students ({tickets} tickets from {entrants} of you were in the hat).\n\nA new round has started: every class you come to until {next_draw} is one more ticket.", 'See you on the mat!', 'Book a class', array( 'period', 'prize', 'tickets', 'entrants', 'next_draw' ) ),
			// Áron, 26 November: the signup forms on the studio's sites – the double opt-in email
			'newsletter_confirm' => array( __( 'Newsletter signup confirmation', 'olivia-studio' ), 'account', 'customer', __( 'When someone signs up for the newsletter with their email address (on any of the studio\'s sites); the button confirms it', 'olivia-studio' ),
				'Confirm your newsletter signup', 'One more click', "Thank you for signing up for my newsletter! Tap the button to confirm it, and I'll let you know about new events and workshops.", "If it wasn't you, you don't need to do anything: you won't get any emails from me.", 'Confirm my signup' ),
			// Áron, 26 November: „mi történik, ha a vendégeknél az online foglalhatóvá tétel gombra kattintunk … legyen egy ilyen
			// tesztküldési funkció” – the guest's sessions from Motibro, now bookable online (sent only when the studio asks)
			'held_online'       => array( __( 'Sessions from Motibro bookable online', 'olivia-studio' ), 'account', 'customer', __( 'When you make a guest\'s sessions from Motibro bookable online and tick „email the guest” (or send it later from the same row); „Test to me” sends it to you first', 'olivia-studio' ),
				// Áron, 26 November (the email in his inbox): „közvetlen legyen az a gomb, hogy elfelejtett jelszó … és utána még az
				// e-mailbe írjuk le, hogyha módosította a jelszót, mit kell csináljon, hogy be tudjon lépni” – the button opens the
				// lost password page, the steps after it are in the email
				'Your {sessions} can now be booked online', 'Your sessions are waiting', 'Hi {first_name}, the {sessions} left on your {pass} can now be used for the live online classes, until {until}.', self::HELD_STEPS, 'Set my password', array( 'pass', 'sessions', 'until', 'email', 'account' ) ),
			// Private sessions
			'private_request_received' => array( __( 'Private request received', 'olivia-studio' ), 'private', 'customer', __( 'When someone sends a private session request', 'olivia-studio' ),
				'Your private session request', 'Request received', "Thank you for your request. I'll reply within one working day with a suggested time and price. You can pay and confirm from the email or your account.", '', 'View my requests' ),
			'private_offer'     => array( __( 'Private session offer', 'olivia-studio' ), 'private', 'customer', __( 'When you send an offer with a time and price', 'olivia-studio' ),
				'Your private session: please confirm', 'Your private session', 'Here is your private session. Confirm it by paying below (or with a private session credit if you have one).', '', 'Confirm and pay' ),
			'private_declined'  => array( __( 'Private request declined', 'olivia-studio' ), 'private', 'customer', __( 'When you decline a request; your message is added', 'olivia-studio' ),
				'About your private session request', 'About your request', "Thank you for your request. Unfortunately I can't offer a session for it this time.", '', '' ),
			// Memberships
			'membership_started' => array( __( 'Membership started', 'olivia-studio' ), 'membership', 'customer', __( 'When a membership becomes active', 'olivia-studio' ),
				'Your membership is active', 'Welcome, member', 'Welcome to the membership, {first_name}! You can book group classes straight away: choose "Use my membership" when you book.', 'You can cancel any time in your account; you keep access until the end of the paid period.', 'Book a class' ),
			'membership_cancel_scheduled' => array( __( 'Membership will end', 'olivia-studio' ), 'membership', 'customer', __( 'When a membership is cancelled at the end of the period', 'olivia-studio' ),
				'Your membership will end', 'Membership cancelled', "Your membership won't renew. You can keep booking classes until {ends}.", 'Changed your mind? Resume it in your account before that date.', 'Resume membership', array( 'ends' ) ),
			'membership_ended'  => array( __( 'Membership ended', 'olivia-studio' ), 'membership', 'customer', __( 'When a membership has ended', 'olivia-studio' ),
				'Your membership has ended', 'Membership ended', 'Your membership has ended. Thank you for practicing with me! You can join again or buy a class pass any time.', '', 'See prices' ),
			'membership_payment_failed' => array( __( 'Membership payment failed', 'olivia-studio' ), 'membership', 'customer', __( 'When a monthly payment is declined', 'olivia-studio' ),
				'Action needed: membership payment failed', 'Payment failed', "We couldn't take this month's membership payment. Your card may have expired or been declined. Stripe will try again over the next few days; please update your card so your membership continues.", '', 'Update my card' ),
			// Messages (the Hub): Áron, 16 November
			'message_reply'     => array( __( 'Answer to a message', 'olivia-studio' ), 'account', 'customer', __( 'When you answer someone in the Hub; the answer is in the email and in their account', 'olivia-studio' ),
				'{teacher} answered your message', 'You have an answer', 'Hi {first_name}, {teacher} answered your message:', 'You can answer in your account, under Messages.', 'Open my messages', array( 'teacher' ) ),
			'chat_reply'        => array( __( 'Answer in a class chat', 'olivia-studio' ), 'account', 'customer', __( 'When you write in a class chat from the Hub after the class, to those who wrote there (at most every half hour)', 'olivia-studio' ),
				'New in the chat of {class}', 'New message in the class chat', 'Hi {first_name}, there is a new message in the chat of {class} ({date_short}):', '', 'Open the class chat' ),
			// Studio notifications (on/off only)
			'studio_message'      => array( __( 'New message', 'olivia-studio' ), 'studio', 'studio', __( 'When someone writes to you from their account (at most one email per conversation every 15 minutes, none while the Hub is open)', 'olivia-studio' ) ),
			'studio_class_chat'   => array( __( 'Class chat', 'olivia-studio' ), 'studio', 'studio', __( 'When someone writes in a class chat outside the class (at most one email per class every 15 minutes, none while the Hub is open)', 'olivia-studio' ) ),
			'studio_booking'      => array( __( 'New booking', 'olivia-studio' ), 'studio', 'studio', __( 'Every booking: with a pass, a membership, by card, free, or from the waiting list (not when you add someone yourself)', 'olivia-studio' ) ),
			'studio_payment'      => array( __( 'New payment', 'olivia-studio' ), 'studio', 'studio', __( 'Every payment received', 'olivia-studio' ) ),
			'studio_private'      => array( __( 'New private request', 'olivia-studio' ), 'studio', 'studio', __( 'Every private session request', 'olivia-studio' ) ),
			'studio_cancellation' => array( __( 'Customer cancellations', 'olivia-studio' ), 'studio', 'studio', __( 'When a customer cancels', 'olivia-studio' ) ),
			'studio_membership'   => array( __( 'Memberships', 'olivia-studio' ), 'studio', 'studio', __( 'New, cancelled and failed memberships', 'olivia-studio' ) ),
			'studio_minimum'      => array( __( 'Minimum number of people', 'olivia-studio' ), 'studio', 'studio', __( 'At the decision time: the class is on, or it was cancelled for too few people', 'olivia-studio' ) ),
			'studio_alerts'       => array( __( 'Problems that need you', 'olivia-studio' ), 'studio', 'studio', __( 'A class over capacity, a Zoom meeting that could not be created', 'olivia-studio' ) ),
		);
		$out = array();
		foreach ( $r as $key => $d ) {
			$out[ $key ] = array(
				'label'    => $d[0],
				'group'    => $d[1],
				'to'       => $d[2],
				'when'     => $d[3],
				'editable' => 'studio' !== $d[2],
				'subject'  => $d[4] ?? '',
				'heading'  => $d[5] ?? '',
				'message'  => $d[6] ?? '',
				'closing'  => $d[7] ?? '',
				'button'   => $d[8] ?? '',
				'vars'     => array_merge( self::COMMON, $d[9] ?? array() ),
			);
		}
		return apply_filters( 'oys_email_templates', $out );
	}

	public static function groups() {
		return array(
			'bookings'   => __( 'Bookings', 'olivia-studio' ),
			'reminders'  => __( 'Reminders', 'olivia-studio' ),
			'account'    => __( 'Account, passes and gifts', 'olivia-studio' ),
			'private'    => __( 'Private sessions', 'olivia-studio' ),
			'membership' => __( 'Membership', 'olivia-studio' ),
			'studio'     => __( 'Notifications to the studio', 'olivia-studio' ),
		);
	}

	/**
	 * Is the feature behind this email in use on the site? The Emails page lists only these (Áron, 2026-11-13: on the
	 * online site the membership, birthday, raffle… emails were confusing). Sending does not depend on it: a feature that
	 * is off never triggers its email anyway.
	 */
	public static function in_use( $key ) {
		$f = null;
		if ( null === $f ) { // computed each time: settings can change within a request (tests, saving)
			$products = OYS_Products::all( true );
			$kinds    = array_map( fn( $p ) => (string) $p['kind'], $products );
			$min      = (int) OYS_Settings::get( 'min_people_default' ) > 0;
			foreach ( OYS_Locations::all() as $l ) {
				$min = $min || (int) $l['min_people'] > 0;
			}
			$f = array(
				'guests'     => (int) OYS_Settings::get( 'max_guests' ) > 0,
				'minimum'    => $min,
				'membership' => in_array( 'membership', $kinds, true ),
				'private'    => (bool) array_filter( $kinds, fn( $k ) => str_starts_with( $k, 'private' ) || str_starts_with( $k, 'prenatal' ) ) || ( class_exists( 'OYS_Services' ) && OYS_Services::all() ),
				'passes'     => (bool) array_filter( $kinds, fn( $k ) => in_array( $k, array( 'pack', 'online_pack', 'intro', 'private_pack' ), true ) || str_starts_with( $k, 'prenatal' ) ),
				'gifts'      => (bool) array_filter( $products, fn( $p ) => ! empty( $p['giftable'] ) ),
				'birthday'   => (bool) (int) OYS_Settings::get( 'birthday_on' ),
				'raffle'     => OYS_Rewards::period_months() > 0,
				'waitlist'   => (bool) (int) OYS_Settings::get( 'waitlist_auto' ),
				'live'       => class_exists( 'OYS_Live' ) && OYS_Live::enabled() && 'none' !== (string) OYS_Settings::get( 'live_record' ),
			);
		}
		$needs = array(
			'guests_added' => 'guests', 'guest_invite' => 'guests', 'guest_cancelled' => 'guests',
			'class_cancelled_minimum' => 'minimum', 'minimum_nudge' => 'minimum', 'studio_minimum' => 'minimum',
			'membership_started' => 'membership', 'membership_cancel_scheduled' => 'membership', 'membership_ended' => 'membership',
			'membership_payment_failed' => 'membership', 'studio_membership' => 'membership',
			'private_request_received' => 'private', 'private_offer' => 'private', 'private_declined' => 'private', 'studio_private' => 'private',
			'pass_expiring' => 'passes', 'pass_purchased' => 'passes',
			'gift_card' => 'gifts', 'gift_receipt' => 'gifts',
			'birthday' => 'birthday',
			'raffle_winner' => 'raffle', 'raffle_announcement' => 'raffle',
			'waitlist_promoted' => 'waitlist',
			'replay_ready' => 'live',
		);
		// Áron, 26 November: one class a week and 5-class passes – the expiry reminder is off (0 days) and not listed
		if ( 'pass_expiring' === $key && (int) OYS_Settings::get( 'pass_expiry_days' ) < 1 ) {
			return false;
		}
		if ( 'held_online' === $key ) {
			return class_exists( 'OYS_Held' ) && (bool) OYS_Held::all();
		}
		return ! isset( $needs[ $key ] ) || ! empty( $f[ $needs[ $key ] ] );
	}

	const FIELDS = array( 'subject', 'heading', 'message', 'closing', 'button' );

	/** How a guest from Motibro logs in the first time (the held_online email, under its button). */
	const HELD_STEPS = "How it goes (2 minutes):\n\n1. Tap „Set my password” above and choose a password. You're logged in straight away, nothing else to type.\n\n2. Accept the participation agreement, answer yes or no to the newsletter, and tap „Save”.\n\n3. Pick a class from the timetable and book.\n\nNext time you log in at {account}: the „I have an account” tab, your email address ({email}) and your password.\n\nThe button works for 30 days. If it has run out, tap it anyway: you can ask for a new one with one tap.";

	/**
	 * The email as it will be sent: saved texts over the defaults, plus `enabled`.
	 * Each language has its own texts: the defaults come translated from languages/*.mo and the
	 * studio's edits are kept per language (English at the top level, others under `tr`).
	 */
	public static function get( $key, $lang = null ) {
		$all = self::registry();
		if ( ! isset( $all[ $key ] ) ) {
			return null;
		}
		$lang  = $lang ?? ( class_exists( 'OYS_I18n' ) ? OYS_I18n::current() : 'en' );
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) && isset( $saved[ $key ] ) && is_array( $saved[ $key ] ) ? $saved[ $key ] : array();
		$t     = $all[ $key ];
		if ( 'en' !== $lang && $t['editable'] ) {
			$defaults = array_intersect_key( $t, array_flip( self::FIELDS ) );
			$t        = array_merge( $t, OYS_I18n::with( $lang, fn() => array_map( fn( $v ) => '' === $v ? '' : translate( $v, 'olivia-studio' ), $defaults ) ) ); // phpcs:ignore WordPress.WP.I18n
		}
		$over = 'en' === $lang ? $saved : (array) ( $saved['tr'][ $lang ] ?? array() );
		foreach ( self::FIELDS as $f ) {
			if ( isset( $over[ $f ] ) && ( '' !== trim( $over[ $f ] ) || in_array( $f, array( 'closing', 'button' ), true ) ) ) {
				$t[ $f ] = $over[ $f ];
			}
		}
		$t['lang']       = $lang;
		$t['enabled']    = isset( $saved['enabled'] ) ? (bool) (int) $saved['enabled'] : empty( $t['off'] );
		$t['customized'] = (bool) array_intersect_key( $over, array_flip( self::FIELDS ) );
		return $t;
	}

	public static function enabled( $key ) {
		$t = self::get( $key );
		return $t && $t['enabled'];
	}

	/** Save texts for one language ('en' by default); `enabled` is shared by all languages. */
	public static function save( $key, array $fields, $lang = 'en' ) {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$row   = $saved[ $key ] ?? array();
		if ( isset( $fields['enabled'] ) ) {
			$row['enabled'] = $fields['enabled'];
			unset( $fields['enabled'] );
		}
		if ( 'en' === $lang ) {
			$row = array_merge( $row, $fields );
		} elseif ( $fields ) {
			$row['tr'][ $lang ] = array_merge( $row['tr'][ $lang ] ?? array(), $fields );
		}
		$saved[ $key ] = $row;
		update_option( self::OPTION, $saved, false );
	}

	/** Back to the default texts of one language (keeps on/off and the other languages). */
	public static function reset( $key, $lang = 'en' ) {
		$saved = get_option( self::OPTION, array() );
		if ( ! isset( $saved[ $key ] ) ) {
			return;
		}
		if ( 'en' === $lang ) {
			$saved[ $key ] = array_intersect_key( $saved[ $key ], array( 'enabled' => 1, 'tr' => 1 ) );
		} else {
			unset( $saved[ $key ]['tr'][ $lang ] );
		}
		update_option( self::OPTION, $saved, false );
	}

	/** Placeholder values that most emails share. */
	public static function vars_for( $user_id = 0, $session = null ) {
		$v = array( 'studio' => OYS_Settings::get( 'email_from_name' ) );
		if ( $user_id ) {
			$u               = get_userdata( $user_id );
			$v['first_name'] = $u ? ( $u->first_name ?: $u->display_name ) : '';
		}
		if ( $session ) {
			$v['class']      = oys_session_title( $session );
			$v['date']       = oys_date( $session->starts_at, 'l, F j' );
			$v['date_short'] = oys_date( $session->starts_at, 'M j' );
			$v['day']        = oys_date( $session->starts_at, 'D' );
			$v['time']       = oys_time( $session->starts_at );
			$v['location']   = oys_is_online( $session ) ? __( 'Online', 'olivia-studio' ) : (string) $session->location;
			$v['teacher']    = OYS_Teachers::display_name( $session );
		}
		return $v;
	}

	/** Fill {placeholders}. */
	public static function fill( $text, array $vars ) {
		return trim( oys_hu_suffix( preg_replace_callback( '/\{([a-z_]+)\}/', fn( $m ) => array_key_exists( $m[1], $vars ) ? (string) $vars[ $m[1] ] : $m[0], (string) $text ) ) );
	}

	/** Plain text with blank lines between paragraphs → HTML paragraphs (escaped). */
	public static function paragraphs( $text, array $vars ) {
		$text = self::fill( $text, $vars );
		if ( '' === $text ) {
			return '';
		}
		$out = '';
		foreach ( preg_split( "/\n\s*\n/", str_replace( "\r", '', $text ) ) as $p ) {
			$out .= '<p>' . nl2br( esc_html( trim( $p ) ) ) . '</p>';
		}
		return $out;
	}
}
