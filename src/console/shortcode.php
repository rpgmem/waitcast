<?php
/**
 * The `[waitcast_console]` shortcode.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Console;

use WaitCast\Access\Identity;
use WaitCast\Access\Roles;
use WaitCast\Document;
use WaitCast\Follow\Qr;
use WaitCast\Format;
use WaitCast\Panel\Signal;
use WaitCast\Plugin;
use WaitCast\Rest\DevicesController;

/**
 * Places the operator's console on any page (#22).
 *
 * A visitor gets a sign-in link back to the page, a signed-in user without
 * {@see Roles::CALL} a sentence that the console is not theirs, and an
 * operator the console, whose script and styles are enqueued only then. The
 * page holds no state: the script asks the console's routes, with the REST
 * nonce printed here.
 */
final class Shortcode {

	public const TAG = 'waitcast_console';

	public const HANDLE = 'waitcast-console';

	/**
	 * The entry form's script handle (#377).
	 */
	public const ACCESS_HANDLE = 'waitcast-console-access';

	/**
	 * The day close's script handle (#761), which the console's depends on.
	 */
	public const CLOSE_HANDLE = 'waitcast-console-close';

	/**
	 * How long Close the day's last button is held before the day closes
	 * (#349), in milliseconds. The fill of its bar in `console.css` lasts as
	 * long.
	 */
	public const HOLD_MS = 4000;

	/**
	 * Register the shortcode on `init`, where WordPress expects shortcodes;
	 * default priority.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'add' ) );
	}

	/**
	 * Add the shortcode.
	 */
	public static function add(): void {
		add_shortcode( self::TAG, array( self::class, 'render' ) );
	}

	/**
	 * The shortcode's markup.
	 */
	public static function render(): string {
		return self::markup( (string) get_permalink() );
	}

	/**
	 * The console for a page at the given address: the shortcode's page, or
	 * the app screen (#66).
	 *
	 * @param string $here Where sign-in and End shift return.
	 * @param bool   $app  Whether it is drawn inside the installed app.
	 */
	public static function markup( string $here, bool $app = false ): string {
		if ( ! is_user_logged_in() ) {
			return self::message( __( 'Sign in to open the console.', 'waitcast' ), wp_login_url( $here ), __( 'Sign in', 'waitcast' ) );
		}
		if ( ! current_user_can( Roles::CALL ) ) {
			return self::message( __( 'Your account cannot use the console. Ask a manager for the operator role.', 'waitcast' ) );
		}
		self::enqueue( $here, $app );
		ob_start();
		require Plugin::dir() . 'templates/console.php';
		return (string) ob_get_clean();
	}

	/**
	 * The console's stylesheet and script, and what the script needs.
	 *
	 * Inside the installed app, or with a session the app opened, End shift
	 * only releases the desk and choosing one leaves the sign-in alone: the
	 * app's own rule keeps the session, because the app holds more than the
	 * console.
	 *
	 * @param string $here The page's address, where End shift returns.
	 * @param bool   $app  Whether it is drawn inside the installed app.
	 */
	public static function enqueue( string $here, bool $app = false ): void {
		$app = $app || Session::fromApp() || AppScreen::inApp();
		wp_enqueue_style( self::HANDLE, Plugin::asset( 'css/console.css' ), array(), Plugin::assetVersion( 'css/console.css' ) );
		// The follow QR (#40) of a ticket issued here, and the change signal (#518).
		Qr::register();
		Signal::registerScript();
		Format::registerScript();
		// The day close (#349, #761) loads ahead of the console that drives it.
		wp_register_script( self::CLOSE_HANDLE, Plugin::asset( 'js/console-close.js' ), array( Format::SCRIPT ), Plugin::assetVersion( 'js/console-close.js' ), true );
		wp_enqueue_script( self::HANDLE, Plugin::asset( 'js/console.js' ), array( Qr::HANDLE, Signal::SCRIPT, Format::SCRIPT, self::CLOSE_HANDLE ), Plugin::assetVersion( 'js/console.js' ), true );
		// The entry form (#377), for an operator who may register access while Free Form Certificate offers it.
		$access = current_user_can( Roles::REGISTER_ACCESS ) && Identity::available();
		if ( $access ) {
			Document::registerScript();
			wp_enqueue_script( self::ACCESS_HANDLE, Plugin::asset( 'js/console-access.js' ), array( self::HANDLE, Document::SCRIPT ), Plugin::assetVersion( 'js/console-access.js' ), true );
		}
		wp_localize_script(
			self::HANDLE,
			'waitcastConsole',
			array(
				'root'     => esc_url_raw( rest_url( DevicesController::NAMESPACE . '/console' ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'logout'   => $app ? '' : wp_logout_url( $here ),
				'app'      => $app,
				'locale'   => str_replace( '_', '-', get_locale() ),
				'timezone' => wp_timezone_string(),
				'poll'     => 10,
				'hold'     => self::HOLD_MS,
				'access'   => $access,
				'strings'  => self::strings(),
			)
		);

		/*
		 * Site PWA's device library (#74), for the notification a console out
		 * of sight shows. Inside the app's frame the library is already there
		 * and the action does nothing; without Site PWA nobody listens.
		 */
		do_action( 'site_pwa_device' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's action, which loads its device library on this page.
	}

	/**
	 * The words the script writes.
	 *
	 * @return array<string, string>
	 */
	public static function strings(): array {
		return array(
			/* translators: %s: a time of day. */
			'calledAt'           => __( 'Called at %s', 'waitcast' ),
			/* translators: %s: a duration. */
			'serving'            => __( '%s in service', 'waitcast' ),
			/* translators: 1: a time of day, 2: a duration. */
			'issuedAt'           => __( 'issued at %1$s (waited %2$s)', 'waitcast' ),
			/* translators: %s: a duration. */
			'waitingFor'         => __( 'waiting %s', 'waitcast' ),
			/* translators: 1: a ticket's code, 2: a time of day. */
			'lastFinished'       => __( 'Last: %1$s finished at %2$s', 'waitcast' ),
			/* translators: 1: a ticket's code, 2: a time of day. */
			'lastAbsent'         => __( 'Last: %1$s absent at %2$s', 'waitcast' ),
			/* translators: %d: general tickets waiting. */
			'countsGeneral'      => __( '%d general', 'waitcast' ),
			/* translators: 1: tickets waiting at a priority level, 2: the level's name. */
			'countsLevel'        => __( '%1$d %2$s', 'waitcast' ),
			/* translators: %d: how many desks are open. */
			'openDesks'          => __( 'Open desks: %d', 'waitcast' ),
			'ruleAlways'         => __( 'Rule: priority first', 'waitcast' ),
			/* translators: %d: how many general tickets are called between two priority ones. */
			'ruleRatio'          => __( 'Rule: one priority after every %d general', 'waitcast' ),
			'ruleMixed'          => __( 'Rule: set per queue', 'waitcast' ),
			/* translators: %d: minutes. */
			'minutes'            => __( '%d min', 'waitcast' ),
			/* translators: 1: hours, 2: minutes. */
			'hours'              => __( '%1$d h %2$02d', 'waitcast' ),
			'lessMinute'         => __( 'under 1 min', 'waitcast' ),
			'none'               => __( '—', 'waitcast' ),
			'priority'           => __( 'Priority', 'waitcast' ),
			'forwarded'          => __( 'Forwarded', 'waitcast' ),
			/* translators: %s: the reason the ticket was forwarded, such as Missing document. */
			'forwardedFor'       => __( 'Forwarded: %s', 'waitcast' ),
			'noReason'           => __( 'No reason', 'waitcast' ),
			/* translators: 1: a ticket's code, 2: the sector or service it was forwarded to. */
			'forwardedTo'        => __( '%1$s forwarded to %2$s.', 'waitcast' ),
			'kindGeneral'        => __( 'General service', 'waitcast' ),
			/* translators: %s: a ticket's kind, such as "Priority 80+". */
			'kindCurrent'        => __( '%s (current kind)', 'waitcast' ),
			/* translators: %s: the time the ticket was issued. */
			'reclassifyHint'     => __( 'The ticket goes back to the queue with the kind chosen, in its place from %s. Its code stays.', 'waitcast' ),
			/* translators: 1: a ticket's code, 2: its new kind, 3: the time it was issued. */
			'reclassified'       => __( '%1$s went back to the queue as %2$s, in its place from %3$s.', 'waitcast' ),
			'taken'              => __( 'In use', 'waitcast' ),
			'closed'             => __( 'Closed now', 'waitcast' ),
			/* translators: %s: when the location opens again, such as "tomorrow at 07:00". */
			'closedUntil'        => __( 'Closed now · reopens %s', 'waitcast' ),
			/* translators: %s: a time of day. */
			'sessionUntil'       => __( 'Session until %s', 'waitcast' ),
			/* translators: %s: a ticket's code. */
			'issued'             => __( 'Ticket %s issued.', 'waitcast' ),
			'failed'             => __( 'The site did not answer. Check the connection and try again.', 'waitcast' ),
			'signedOut'          => __( 'Your session has ended. Sign in again to go on.', 'waitcast' ),
			/* translators: %s: a ticket's code. */
			'notifyTitle'        => __( 'Ticket %s is waiting', 'waitcast' ),
			'paused'             => __( 'Paused', 'waitcast' ),
			/* translators: 1: a time of day, 2: a duration. */
			'pausedSince'        => __( 'Since %1$s (%2$s)', 'waitcast' ),
			/* translators: %s: a desk's name. */
			'pausedDesk'         => __( 'Left %s free', 'waitcast' ),
			/* translators: %s: a time of day. */
			'absentAt'           => __( 'Absent at %s', 'waitcast' ),
			'returnedMax'        => __( 'Already returned the maximum allowed', 'waitcast' ),
			'oneReturn'          => __( '1 return left', 'waitcast' ),
			/* translators: %d: how many times the ticket can still be returned to the queue. */
			'returnsLeft'        => __( '%d returns left', 'waitcast' ),
			'backNext'           => __( 'Back in the queue: next', 'waitcast' ),
			'backOne'            => __( 'Back in the queue: 1 ticket ahead', 'waitcast' ),
			/* translators: %d: how many tickets are still ahead of the returned ticket. */
			'backAfter'          => __( 'Back in the queue: %d tickets ahead', 'waitcast' ),
			'returnLate'         => __( 'The time to return this ticket is over.', 'waitcast' ),
			/* translators: 1: the first ticket shown, 2: the last ticket shown, 3: how many the list holds, as in "11–20 of 37". */
			'pageRange'          => __( '%1$d–%2$d of %3$d', 'waitcast' ),
			/* translators: %s: the place the ticket took in the queue when it came back, such as "2nd". */
			'returnedBack'       => __( 'returned · back %s', 'waitcast' ),
			// The place a returned ticket took (#367), by the locale's ordinal category.
			/* translators: %d: a place in the queue whose ordinal ends like "1st" (21st, 31st…); write the ordinal as your language does. */
			'ordinalOne'         => _x( '%dst', 'ordinal', 'waitcast' ),
			/* translators: %d: a place in the queue whose ordinal ends like "2nd" (22nd…); write the ordinal as your language does. */
			'ordinalTwo'         => _x( '%dnd', 'ordinal', 'waitcast' ),
			/* translators: %d: a place in the queue whose ordinal ends like "3rd" (23rd…); write the ordinal as your language does. */
			'ordinalFew'         => _x( '%drd', 'ordinal', 'waitcast' ),
			/* translators: %d: any other place in the queue, such as "4th"; write the ordinal as your language does. */
			'ordinalOther'       => _x( '%dth', 'ordinal', 'waitcast' ),
			// Closing a day (#349, #579); why one is refused comes from the server.
			'closeDone'          => __( 'The day is already closed', 'waitcast' ),
			'closeQueueTitle'    => __( 'Close the queue\'s day', 'waitcast' ),
			'closeLocationTitle' => __( 'Close the location\'s day', 'waitcast' ),
			'dayClosed'          => __( 'Location\'s day closed', 'waitcast' ),
			/* translators: %s: the queue's name. */
			'queueClosed'        => __( 'Day of the queue %s closed', 'waitcast' ),
			/* translators: %s: the names of the queues, separated by commas. */
			'queuesClosed'       => __( 'The day of the queue %s is closed', 'waitcast' ),
			/* translators: %s: the names of the queues, separated by commas. */
			'queuesOpen'         => __( 'This desk still calls %s.', 'waitcast' ),
			'queuesNoneOpen'     => __( 'Every queue of this desk is closed for the day.', 'waitcast' ),
			// Registering an entry (#377), read by console-access.js.
			'accessRecorded'     => __( 'Entry recorded.', 'waitcast' ),
			'accessPhotoFailed'  => __( 'This photo could not be read. Take it again.', 'waitcast' ),
			'accessDocument'     => __( 'This CPF or RF is not valid. Check the digits.', 'waitcast' ),
			'waitingNone'        => __( 'No ticket waiting', 'waitcast' ),
			'waitingOne'         => __( '1 ticket waiting', 'waitcast' ),
			/* translators: %d: how many tickets are waiting, two or more. */
			'waitingMany'        => __( '%d tickets waiting', 'waitcast' ),
			'desksNone'          => __( 'No other desk open', 'waitcast' ),
			'desksOne'           => __( '1 desk still open', 'waitcast' ),
			/* translators: %d: how many other desks are open, two or more. */
			'desksMany'          => __( '%d desks still open', 'waitcast' ),
			/* translators: %d: seconds left to undo closing the day. */
			'undoLeft'           => __( '%d s left to undo', 'waitcast' ),
		);
	}

	/**
	 * A sentence in place of the console, with a link when there is one.
	 *
	 * @param string $text  The sentence.
	 * @param string $url   The link's address.
	 * @param string $label The link's words.
	 */
	private static function message( string $text, string $url = '', string $label = '' ): string {
		$html = '<div class="waitcast-console-message"><p>' . esc_html( $text ) . '</p>';
		if ( '' !== $url ) {
			$html .= '<p><a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></p>';
		}
		return $html . '</div>';
	}
}
