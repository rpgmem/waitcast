<?php
/**
 * Push notices that reinforce the panel's call.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Push;

use WaitCast\Model\Desks;
use WaitCast\Queue\Codes;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\TicketNotices;
use WaitCast\Queue\Tickets;

/**
 * A ticket tied to an account (a booking's) gets notices through the Site
 * PWA app (#68): its turn is near, it was called at a desk, after it was
 * marked absent, it is back in the queue (#346). No notice says a ticket
 * moved to the next service day: only a booking's ticket has an account,
 * and a booking's ticket is never carried (#349, #526). They are a
 * reinforcement, never the call: the panel and its voice stay the official
 * call, and a walk-in ticket with no account gets none.
 *
 * Both go through `site_pwa_push`, which drops them where the app is absent,
 * push is off or the person turned the kind off; without Site PWA the action
 * does nothing. The "near" notice is queued on WP-Cron. The call is marked
 * `urgent` (Site PWA #263): it is sent at the end of the operator's request
 * with the high urgency, because a call that arrives after the cron's next
 * run may arrive after the person was marked absent. Only the call is: it
 * goes to one account, so it never holds the operator's answer for long
 * where the server cannot finish the response first. A Site PWA that
 * predates the key queues it as before. A notice shows on a locked screen,
 * so it carries the ticket's code and the desk, never a name.
 *
 * Each notice carries a `ttl` (Site PWA #296, #344): the call is worth
 * {@see CALLED_TTL}, the "near" notice {@see NEAR_TTL}. A notice held past
 * it, by Site PWA's quiet hours, a late cron or a phone that was off, is
 * dropped instead of arriving after the ticket was served or marked absent.
 *
 * @phpstan-import-type Ticket from Tickets
 */
final class Reinforcement {

	/**
	 * The kind of the "turn is near" notice.
	 */
	public const KIND_NEAR = 'waitcast_near';

	/**
	 * The kind of the "ticket called" notice.
	 */
	public const KIND_CALLED = 'waitcast_called';

	/**
	 * The kind of the "back in the queue" notice (#346).
	 */
	public const KIND_RETURNED = 'waitcast_returned';

	/**
	 * Tickets ahead at or under which a ticket is told its turn is near.
	 */
	public const NEAR = 2;

	/**
	 * How long a call is worth sending, in seconds: a person called more
	 * than this long ago was served or marked absent (#344).
	 */
	public const CALLED_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * How long a "near" notice is worth sending, in seconds (#344).
	 */
	public const NEAR_TTL = 30 * MINUTE_IN_SECONDS;

	/**
	 * How long a "back in the queue" notice is worth sending, in seconds
	 * (#346).
	 */
	public const RETURNED_TTL = 30 * MINUTE_IN_SECONDS;

	/**
	 * Declare the kinds, so each person can turn each off on the app's
	 * Preferences. Default priority: the filter only collects entries.
	 */
	public static function register(): void {
		add_filter( 'site_pwa_push_types', array( self::class, 'types' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's filter, which collects the kinds of notice.
	}

	/**
	 * Add the kinds.
	 *
	 * @param mixed $types The kinds declared so far.
	 * @return array<string, mixed>
	 */
	public static function types( $types ): array {
		$types                        = is_array( $types ) ? $types : array();
		$types[ self::KIND_NEAR ]     = array(
			'label'       => __( 'Your turn is near', 'waitcast' ),
			'description' => __( 'When two tickets or fewer are ahead of yours.', 'waitcast' ),
			'default'     => true,
		);
		$types[ self::KIND_CALLED ]   = array(
			'label'       => __( 'Your ticket was called', 'waitcast' ),
			'description' => __( 'When a desk calls your ticket.', 'waitcast' ),
			'default'     => true,
		);
		$types[ self::KIND_RETURNED ] = array(
			'label'       => __( 'Your ticket is back in the queue', 'waitcast' ),
			'description' => __( 'When a ticket marked absent is returned to the queue.', 'waitcast' ),
			'default'     => true,
		);
		return $types;
	}

	/**
	 * After a ticket is called: tell its account, then tell every ticket of
	 * the queue now near its turn.
	 *
	 * @param array<string, mixed> $ticket The ticket just called.
	 * @phpstan-param Ticket $ticket
	 */
	public static function afterCall( array $ticket ): void {
		self::called( $ticket );
		self::near( $ticket['queue_id'], $ticket['day'] );
		// The follow page's alerts, for a ticket with no account (#746).
		TicketAlerts::called( $ticket );
		TicketAlerts::near( $ticket['queue_id'], $ticket['day'] );
	}

	/**
	 * Tell a called ticket's account where to go.
	 *
	 * @param array<string, mixed> $ticket The ticket just called.
	 * @phpstan-param Ticket $ticket
	 */
	public static function called( array $ticket ): void {
		if ( null === $ticket['user_id'] ) {
			return;
		}
		$text = self::calledText( $ticket );
		self::send( $ticket, self::KIND_CALLED, $text['title'], $text['body'], true );
	}

	/**
	 * What the call notice says: the ticket's code and the desk, never a
	 * name, because a notice shows on a locked screen. The follow page's
	 * alert says the same (#746).
	 *
	 * @param array<string, mixed> $ticket The ticket just called.
	 * @phpstan-param Ticket $ticket
	 * @return array{title: string, body: string}
	 */
	public static function calledText( array $ticket ): array {
		$desk  = null === $ticket['desk_id'] ? null : Desks::find( $ticket['desk_id'] );
		$label = null === $desk ? '' : (string) $desk['label'];
		return array(
			/* translators: %s: the ticket's code. */
			'title' => sprintf( __( 'Ticket %s was called', 'waitcast' ), Codes::shown( $ticket, false ) ),
			'body'  => '' === $label
				? __( 'Go to the service desk.', 'waitcast' )
				/* translators: %s: the desk's name. */
				: sprintf( __( 'Go to %s.', 'waitcast' ), $label ),
		);
	}

	/**
	 * What the "near" notice says, by how many tickets are ahead.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @param int                  $ahead  Tickets ahead of it.
	 * @phpstan-param Ticket $ticket
	 * @return array{title: string, body: string}
	 */
	public static function nearText( array $ticket, int $ahead ): array {
		return array(
			/* translators: %s: the ticket's code. */
			'title' => sprintf( __( 'Ticket %s: your turn is near', 'waitcast' ), Codes::shown( $ticket, false ) ),
			'body'  => 0 === $ahead
				? __( 'Yours is the next ticket. Stay close to the panel.', 'waitcast' )
				/* translators: %d: how many tickets are ahead. */
				: sprintf( _n( '%d ticket is ahead of yours. Stay close to the panel.', '%d tickets are ahead of yours. Stay close to the panel.', $ahead, 'waitcast' ), $ahead ),
		);
	}

	/**
	 * Tell a ticket's account that it went back to the queue after it was
	 * marked absent (#346).
	 *
	 * @param array<string, mixed> $ticket The ticket just returned.
	 * @phpstan-param Ticket $ticket
	 */
	public static function returned( array $ticket ): void {
		self::send(
			$ticket,
			self::KIND_RETURNED,
			/* translators: %s: the ticket's code. */
			sprintf( __( 'Ticket %s is back in the queue', 'waitcast' ), Codes::shown( $ticket, false ) ),
			__( 'Your ticket went back to the queue. Stay close to the panel.', 'waitcast' ),
			false,
			self::RETURNED_TTL
		);
	}

	/**
	 * Tell each ticket of a queue's day, once, that its turn is near.
	 *
	 * @param int    $queue Queue id.
	 * @param string $day   The day, `Y-m-d`.
	 */
	public static function near( int $queue, string $day ): void {
		$places = null;
		foreach ( TicketNotices::awaitingNear( $queue, $day ) as $ticket ) {
			$places ??= Estimate::places( $ticket['location_id'], $queue, $day );
			$ahead    = $places[ $ticket['id'] ] ?? count( $places );
			if ( $ahead > self::NEAR || ! TicketNotices::markNear( $ticket['id'] ) ) {
				continue;
			}
			$text = self::nearText( $ticket, $ahead );
			self::send( $ticket, self::KIND_NEAR, $text['title'], $text['body'] );
		}
	}

	/**
	 * Queue one notice for a ticket's account. The tag is the ticket's, so
	 * the call replaces the "near" notice on the device.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @param string               $kind   The kind.
	 * @param string               $title  The title.
	 * @param string               $body   The body.
	 * @param bool                 $urgent Whether it skips Site PWA's cron queue.
	 * @param int|null             $ttl    How long it is worth sending, when not the call's or the "near" one's.
	 * @phpstan-param Ticket $ticket
	 */
	private static function send( array $ticket, string $kind, string $title, string $body, bool $urgent = false, ?int $ttl = null ): void {
		if ( null === $ticket['user_id'] ) {
			return;
		}
		$message = array(
			'title' => $title,
			'body'  => $body,
			'tag'   => 'waitcast-ticket-' . $ticket['id'],
			'ttl'   => $ttl ?? ( $urgent ? self::CALLED_TTL : self::NEAR_TTL ),
		);
		if ( $urgent ) {
			$message['urgent'] = true;
		}
		do_action(
			'site_pwa_push', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's action, which sends a push notice.
			$ticket['user_id'],
			$message,
			$kind
		);
	}
}
