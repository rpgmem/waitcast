<?php
/**
 * Push alerts a follow page turns on for its ticket.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Push;

use WaitCast\Database\Schema;
use WaitCast\Model\Locations;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_Error;

/**
 * A ticket without an account can still be told its turn is near and that
 * it was called (#746): the follow page subscribes the browser through Site
 * PWA's anonymous channel (`site_pwa_push_subscriber`, Site PWA #375) and
 * hands the subscription here, where it is kept with the ticket. Each alert
 * goes once per ticket, through `site_pwa_push_to`, and says what the
 * account notices say ({@see Reinforcement}): the code and where to go,
 * never a name, because a notice shows on a locked screen.
 *
 * The subscription lives no longer than its ticket: it goes when the ticket
 * is finished, when Site PWA reports it gone, when the page turns it off,
 * and in any case with the daily job, which deletes every one whose ticket
 * no longer waits nor is being called.
 *
 * @phpstan-import-type Ticket from Tickets
 * @phpstan-type Subscription array{endpoint: string, p256dh: string, auth: string}
 */
final class TicketAlerts {

	/**
	 * How many tickets ahead the "near" alert fires where the location
	 * leaves it unset, and the most a location may set.
	 */
	public const AHEAD_DEFAULT = 3;
	public const AHEAD_MAX     = 10;

	/**
	 * Site PWA's actions: the one that sends, and the one that reports a
	 * subscription the push service dropped.
	 */
	public const SEND = 'site_pwa_push_to';
	public const GONE = 'site_pwa_push_gone';

	/**
	 * Site PWA's subscribing script, enqueued by `site_pwa_push_subscriber`
	 * only while its channel is open.
	 */
	public const SCRIPT = 'site-pwa-push-to';

	/**
	 * The longest endpoint kept, the column's width.
	 */
	public const ENDPOINT_MAX = 500;

	/**
	 * Hook Site PWA's report of a dropped subscription; default priority,
	 * nothing else listens for WaitCast.
	 */
	public static function register(): void {
		add_action( self::GONE, array( self::class, 'gone' ) );
	}

	/**
	 * Whether Site PWA's channel is there to send through.
	 */
	public static function channel(): bool {
		return false !== has_action( self::SEND );
	}

	/**
	 * How many tickets ahead a location's "near" alert fires.
	 *
	 * @param int $location Location id.
	 */
	public static function ahead( int $location ): int {
		$value = (int) ( Locations::find( $location )['follow_alert_ahead'] ?? self::AHEAD_DEFAULT );
		return max( 1, min( self::AHEAD_MAX, $value ) );
	}

	/**
	 * Keep a subscription for a waiting ticket. A ticket already within its
	 * location's count is not told it is near: the page it subscribed on
	 * says so.
	 *
	 * @param array<string, mixed> $ticket       The ticket.
	 * @param mixed                $subscription What the page sent: `endpoint`, `p256dh`, `auth`.
	 * @param int                  $now          The moment.
	 * @phpstan-param Ticket $ticket
	 */
	public static function subscribe( array $ticket, $subscription, int $now ): true|WP_Error {
		if ( TicketService::STATUS_ISSUED !== $ticket['status'] ) {
			return new WP_Error( 'waitcast_alert_closed', __( 'Alerts are only for a ticket that is still waiting.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( ! self::channel() ) {
			return new WP_Error( 'waitcast_alert_unavailable', __( 'This site cannot send notifications right now.', 'waitcast' ), array( 'status' => 503 ) );
		}
		$subscription = self::valid( $subscription );
		if ( null === $subscription ) {
			return new WP_Error( 'waitcast_alert_invalid', __( 'The notification could not be turned on.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$places = Estimate::places( $ticket['location_id'], $ticket['queue_id'], $ticket['day'] );
		$near   = isset( $places[ $ticket['id'] ] ) && $places[ $ticket['id'] ] <= self::ahead( $ticket['location_id'] );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write; replace() prepares the values.
		$done = $wpdb->replace(
			self::table(),
			array(
				'ticket_id'     => $ticket['id'],
				'endpoint'      => $subscription['endpoint'],
				'endpoint_hash' => hash( 'sha256', $subscription['endpoint'] ),
				'p256dh'        => $subscription['p256dh'],
				'auth'          => $subscription['auth'],
				'created_at'    => $now,
				'near_sent'     => $near ? 1 : 0,
				'called_sent'   => 0,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%d' )
		);
		if ( false === $done ) {
			return new WP_Error( 'waitcast_alert_failed', __( 'The notification could not be turned on.', 'waitcast' ), array( 'status' => 500 ) );
		}
		return true;
	}

	/**
	 * Whether a ticket has its alert on.
	 *
	 * @param int $ticket Ticket id.
	 */
	public static function on( int $ticket ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, by its primary key; never cached, so a turned-off alert never shows on.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT ticket_id FROM %i WHERE ticket_id = %d', self::table(), $ticket ) );
	}

	/**
	 * Delete a ticket's subscription.
	 *
	 * @param int $ticket Ticket id.
	 */
	public static function forget( int $ticket ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a delete.
		$wpdb->delete( self::table(), array( 'ticket_id' => $ticket ), array( '%d' ) );
	}

	/**
	 * Delete every subscription to an endpoint Site PWA reports gone.
	 *
	 * @param mixed $endpoint The endpoint.
	 */
	public static function gone( $endpoint ): void {
		if ( ! is_string( $endpoint ) || '' === $endpoint ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a delete.
		$wpdb->delete( self::table(), array( 'endpoint_hash' => hash( 'sha256', $endpoint ) ), array( '%s' ) );
	}

	/**
	 * Delete the subscriptions whose ticket is gone or no longer waits nor is
	 * being called: finished, absent, unattended. Run by the daily job.
	 *
	 * @return int How many went.
	 */
	public static function sweep(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, a delete in bulk.
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE a FROM %i a LEFT JOIN %i t ON t.id = a.ticket_id WHERE t.id IS NULL OR t.status NOT IN (%s, %s)', self::table(), Schema::table( Schema::TICKETS ), TicketService::STATUS_ISSUED, TicketService::STATUS_CALLED ) );
	}

	/**
	 * Tell a called ticket's page, once, where to go.
	 *
	 * @param array<string, mixed> $ticket The ticket just called.
	 * @phpstan-param Ticket $ticket
	 */
	public static function called( array $ticket ): void {
		$subscription = self::markCalled( $ticket['id'] ) ? self::stored( $ticket['id'] ) : null;
		if ( null === $subscription ) {
			return;
		}
		$text = Reinforcement::calledText( $ticket );
		self::send( $subscription, $ticket, $text, true );
	}

	/**
	 * Tell each subscribed ticket of a queue's day, once, that its turn is
	 * near: within its location's count of tickets ahead.
	 *
	 * @param int    $queue Queue id.
	 * @param string $day   The day, `Y-m-d`.
	 */
	public static function near( int $queue, string $day ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, read on each call; never cached, so an alert is never sent twice.
		$ids    = $wpdb->get_col( $wpdb->prepare( 'SELECT t.id FROM %i a JOIN %i t ON t.id = a.ticket_id WHERE t.queue_id = %d AND t.day = %s AND t.status = %s AND a.near_sent = 0 ORDER BY t.id', self::table(), Schema::table( Schema::TICKETS ), $queue, $day, TicketService::STATUS_ISSUED ) );
		$places = null;
		$count  = null;
		foreach ( $ids as $id ) {
			$ticket = Tickets::find( (int) $id );
			if ( null === $ticket ) {
				continue;
			}
			$places ??= Estimate::places( $ticket['location_id'], $queue, $day );
			$count  ??= self::ahead( $ticket['location_id'] );
			$ahead    = $places[ $ticket['id'] ] ?? count( $places );
			if ( $ahead > $count ) {
				continue;
			}
			$subscription = self::markNear( $ticket['id'] ) ? self::stored( $ticket['id'] ) : null;
			if ( null === $subscription ) {
				continue;
			}
			self::send( $subscription, $ticket, Reinforcement::nearText( $ticket, $ahead ), false );
		}
	}

	/**
	 * Mark a ticket's "near" alert sent, once: only the request whose write
	 * flips the flag gets true, so two desks calling at once send one alert.
	 *
	 * @param int $ticket Ticket id.
	 */
	private static function markNear( int $ticket ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; update() prepares the values.
		return 1 === $wpdb->update(
			self::table(),
			array( 'near_sent' => 1 ),
			array(
				'ticket_id' => $ticket,
				'near_sent' => 0,
			),
			array( '%d' ),
			array( '%d', '%d' )
		);
	}

	/**
	 * Mark a ticket's call alert sent, once, as {@see self::markNear()}.
	 *
	 * @param int $ticket Ticket id.
	 */
	private static function markCalled( int $ticket ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; update() prepares the values.
		return 1 === $wpdb->update(
			self::table(),
			array( 'called_sent' => 1 ),
			array(
				'ticket_id'   => $ticket,
				'called_sent' => 0,
			),
			array( '%d' ),
			array( '%d', '%d' )
		);
	}

	/**
	 * A ticket's kept subscription.
	 *
	 * @param int $ticket Ticket id.
	 * @return Subscription|null
	 */
	private static function stored( int $ticket ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, by its primary key, right after the claim.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT endpoint, p256dh, auth FROM %i WHERE ticket_id = %d', self::table(), $ticket ), ARRAY_A );
		return is_array( $row ) ? self::valid( $row ) : null;
	}

	/**
	 * Hand one alert to Site PWA. The tag is the ticket's, the one the
	 * account notices use, so the call replaces the "near" alert.
	 *
	 * @param array<string, string> $subscription The subscription.
	 * @param array<string, mixed>  $ticket       The ticket.
	 * @param array<string, string> $text         The title and the body.
	 * @param bool                  $urgent       Whether it is the call.
	 * @phpstan-param Subscription $subscription
	 * @phpstan-param Ticket $ticket
	 * @phpstan-param array{title: string, body: string} $text
	 */
	private static function send( array $subscription, array $ticket, array $text, bool $urgent ): void {
		$message = array(
			'title' => $text['title'],
			'body'  => $text['body'],
			'tag'   => 'waitcast-ticket-' . $ticket['id'],
			'ttl'   => $urgent ? Reinforcement::CALLED_TTL : Reinforcement::NEAR_TTL,
		);
		if ( $urgent ) {
			$message['urgent'] = true;
		}
		do_action(
			'site_pwa_push_to', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's action, which sends to one subscription.
			$subscription,
			$message
		);
	}

	/**
	 * A subscription in the shape Site PWA takes, or null: an https
	 * endpoint and the two keys in base64url. Site PWA checks the keys'
	 * lengths and the push service's host again before it sends.
	 *
	 * @param mixed $subscription What was given.
	 * @return Subscription|null
	 */
	private static function valid( $subscription ): ?array {
		if ( ! is_array( $subscription ) ) {
			return null;
		}
		$endpoint = $subscription['endpoint'] ?? null;
		$p256dh   = $subscription['p256dh'] ?? null;
		$auth     = $subscription['auth'] ?? null;
		if ( ! is_string( $endpoint ) || ! is_string( $p256dh ) || ! is_string( $auth ) ) {
			return null;
		}
		if ( strlen( $endpoint ) > self::ENDPOINT_MAX || 'https' !== wp_parse_url( $endpoint, PHP_URL_SCHEME ) || false === filter_var( $endpoint, FILTER_VALIDATE_URL ) ) {
			return null;
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{80,100}={0,2}$/', $p256dh ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{16,30}={0,2}$/', $auth ) ) {
			return null;
		}
		return array(
			'endpoint' => $endpoint,
			'p256dh'   => $p256dh,
			'auth'     => $auth,
		);
	}

	/**
	 * The subscriptions' table.
	 */
	private static function table(): string {
		return Schema::table( Schema::ALERTS );
	}
}
