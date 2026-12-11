<?php
/**
 * The ticket's life.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Bookings\Sources;
use WaitCast\Model\Desks;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Sequences;
use WaitCast\Model\Services;
use WaitCast\Privacy\Encryption;
use WaitCast\Push\Reinforcement;
use WP_Error;

/**
 * Issues, calls, finishes, marks absent and forwards tickets. Every source
 * (the issuer, the console, a booking) goes through it, so the rules hold
 * whoever asks.
 *
 * States: issued → called → finished, or absent; forwarding puts a called
 * ticket back to issued in another service, first in line there. Where the
 * location allows it, an absent ticket of today returns to issued in the
 * same queue (#346), and is called once the queue's `return_position` calls
 * have happened since. Every
 * method takes the moment as `$now` (Unix UTC seconds, `time()` when null),
 * and the day a ticket belongs to is its location's working day at that
 * moment ({@see LocationDay}, #348): the date in the site's timezone, or the
 * date before while the location's day has not turned over.
 *
 * @phpstan-import-type Ticket from Tickets
 * @phpstan-type Head array{id: int, issued_at: int, first: bool}
 */
final class TicketService {

	public const TYPE_GENERAL  = 'general';
	public const TYPE_PRIORITY = 'priority';

	public const STATUS_ISSUED     = 'issued';
	public const STATUS_CALLED     = 'called';
	public const STATUS_FINISHED   = 'finished';
	public const STATUS_ABSENT     = 'absent';
	public const STATUS_UNATTENDED = 'unattended';

	public const SOURCE_ISSUER  = 'issuer';
	public const SOURCE_CONSOLE = 'console';
	public const SOURCE_BOOKING = 'booking';

	/**
	 * The longest name kept, in characters.
	 */
	public const NAME_MAX = 100;

	/**
	 * How many candidates a call tries when other desks keep taking them first.
	 */
	private const CALL_ATTEMPTS = 10;

	/**
	 * The fewest seconds between two calls of one ticket, so a double tap
	 * does not make the panel announce it twice.
	 */
	public const RECALL_GAP = 5;

	/**
	 * Issue a ticket.
	 *
	 * @param int                                                                  $service Service id.
	 * @param string                                                               $type    `general` or `priority`.
	 * @param string                                                               $name    The person's full name; required from the issuer.
	 * @param string                                                               $source  `issuer`, `console` or `booking`.
	 * @param array{user_id?: int|null, source_ref?: string, device_id?: int|null} $extra The account the ticket belongs to, the producer's reference, and the issuer that issued it (#332).
	 * @param int|null                                                             $now     The moment.
	 * @return array{ticket: Ticket, token: string}|WP_Error The ticket and its follow token, which is not stored and cannot be read again.
	 */
	public static function issue( int $service, string $type, string $name, string $source, array $extra = array(), ?int $now = null ): array|WP_Error {
		$now = $now ?? time();
		if ( ! in_array( $type, array( self::TYPE_GENERAL, self::TYPE_PRIORITY ), true ) || ! in_array( $source, array( self::SOURCE_ISSUER, self::SOURCE_CONSOLE, self::SOURCE_BOOKING ), true ) ) {
			return new WP_Error( 'waitcast_invalid', __( 'The ticket request is not valid.', 'waitcast' ) );
		}

		$row      = Services::find( $service );
		$location = null === $row ? null : Locations::find( (int) $row['location_id'] );
		if ( null === $row || null === $location || ! $row['active'] || ! $location['active'] ) {
			return self::unavailable();
		}
		if ( LocationDay::closed( (int) $location['id'], $now ) ) {
			return self::dayClosed();
		}
		if ( ! OpeningHours::issuing( (int) $location['id'], $now ) ) {
			return new WP_Error( 'waitcast_closed', __( 'Tickets are not being issued now.', 'waitcast' ) );
		}

		$name = self::cleanName( $name );
		if ( '' === $name && self::SOURCE_ISSUER === $source ) {
			return new WP_Error( 'waitcast_name_required', __( 'Type your full name.', 'waitcast' ) );
		}
		$day  = LocationDay::day( (int) $location['id'], $now );
		$hash = self::nameHash( $name );
		if ( '' !== $hash && Tickets::activeWithName( $service, $day, $hash ) ) {
			return new WP_Error( 'waitcast_duplicate', __( 'There is already a ticket under this name for this service today.', 'waitcast' ) );
		}

		$number = Sequences::next( (int) $location['id'], $day );
		$prefix = self::TYPE_PRIORITY === $type ? $row['prefix_priority'] : $row['prefix_general'];
		$token  = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a URL-safe token, not obfuscation.
		$id     = Tickets::insert(
			array(
				'location_id'    => (int) $location['id'],
				'queue_id'       => (int) $row['queue_id'],
				'service_id'     => $service,
				'day'            => $day,
				'number'         => $number,
				'code'           => $prefix . sprintf( '%03d', $number ),
				'type'           => $type,
				'status'         => self::STATUS_ISSUED,
				'name_encrypted' => '' === $name ? '' : Encryption::encrypt( $name ),
				'name_hash'      => $hash,
				'user_id'        => isset( $extra['user_id'] ) && $extra['user_id'] > 0 ? (int) $extra['user_id'] : null,
				'source'         => $source,
				'source_ref'     => substr( sanitize_text_field( $extra['source_ref'] ?? '' ), 0, 64 ),
				'device_id'      => isset( $extra['device_id'] ) && $extra['device_id'] > 0 ? (int) $extra['device_id'] : null,
				'token_hash'     => hash( 'sha256', $token ),
				'issued_at'      => $now,
			)
		);
		$ticket = 0 === $id ? null : Tickets::find( $id );
		if ( null === $ticket ) {
			return new WP_Error( 'waitcast_db', __( 'The record could not be saved.', 'waitcast' ) );
		}
		return array(
			'ticket' => $ticket,
			'token'  => $token,
		);
	}

	/**
	 * Call the next ticket a desk may serve.
	 *
	 * Each queue the desk serves offers its head: a forwarded ticket first,
	 * then priority or general by the queue's order. The oldest head wins, and
	 * is taken only if it is still waiting; when another desk took it a moment
	 * before, the next head is tried. A desk given no queue serves every queue
	 * of its location.
	 *
	 * @param int      $desk Desk id.
	 * @param int      $user The operator calling.
	 * @param int|null $now  The moment.
	 * @return Ticket|WP_Error|null The ticket called, or null when nothing waits.
	 */
	public static function callNext( int $desk, int $user, ?int $now = null ): array|WP_Error|null {
		$now = $now ?? time();
		$row = Desks::find( $desk );
		if ( null === $row || ! $row['is_open'] ) {
			return new WP_Error( 'waitcast_desk_closed', __( 'Open the desk before calling a ticket.', 'waitcast' ) );
		}
		if ( null !== Tickets::servingAt( $desk ) ) {
			return new WP_Error( 'waitcast_desk_busy', __( 'Finish the current ticket before calling the next one.', 'waitcast' ) );
		}
		if ( LocationDay::closed( (int) $row['location_id'], $now ) ) {
			return self::dayClosed();
		}

		$queues = Desks::servedQueues( $row );
		$day    = LocationDay::day( (int) $row['location_id'], $now );

		for ( $attempt = 0; $attempt < self::CALL_ATTEMPTS; $attempt++ ) {
			$best = self::pick( $row, $queues, $day );
			if ( null === $best ) {
				return null;
			}
			$called = Tickets::claim(
				$best['id'],
				self::STATUS_ISSUED,
				array(
					'status'       => self::STATUS_CALLED,
					'desk_id'      => $desk,
					'called_by'    => $user,
					'called_at'    => $now,
					'forwarded'    => 0,
					'returned_at'  => null,
					'return_calls' => 0,
				)
			);
			if ( $called ) {
				$ticket = Tickets::find( $best['id'] );
				if ( null !== $ticket ) {
					// The app's notices: this ticket was called, and who is now near (#68).
					Reinforcement::afterCall( $ticket );
				}
				return $ticket;
			}
		}
		return new WP_Error( 'waitcast_contended', __( 'Other desks took the waiting tickets first. Try again.', 'waitcast' ) );
	}

	/**
	 * The ticket a desk would call now, without calling it: what the console
	 * shows as next. Another desk may take it first.
	 *
	 * @param array<string, mixed> $desk The desk.
	 * @param string               $day  The day, `Y-m-d`.
	 * @return Ticket|null
	 */
	public static function next( array $desk, string $day ): ?array {
		$best = self::pick( $desk, Desks::servedQueues( $desk ), $day );
		return null === $best ? null : Tickets::find( $best['id'] );
	}

	/**
	 * Finish the ticket a desk is serving. A ticket born from a booking tells
	 * its source the person was served, once: only the call that moves the
	 * ticket out of `called` reaches it.
	 *
	 * @param int      $ticket Ticket id.
	 * @param int      $desk   Desk id.
	 * @param int|null $now    The moment.
	 * @return Ticket|WP_Error
	 */
	public static function finish( int $ticket, int $desk, ?int $now = null ): array|WP_Error {
		$closed = self::close( $ticket, $desk, self::STATUS_FINISHED, $now ?? time() );
		if ( ! $closed instanceof WP_Error && self::SOURCE_BOOKING === $closed['source'] ) {
			Sources::attended( (string) $closed['source_ref'] );
		}
		return $closed;
	}

	/**
	 * Call again the ticket a desk is serving: record the moment, which the
	 * panel reads to repeat the call. `called_at` stays the first call, so
	 * the wait and the service time do not move.
	 *
	 * @param int      $ticket Ticket id.
	 * @param int      $desk   Desk id.
	 * @param int|null $now    The moment.
	 * @return Ticket|WP_Error
	 */
	public static function recall( int $ticket, int $desk, ?int $now = null ): array|WP_Error {
		$now = $now ?? time();
		$row = self::servedBy( $ticket, $desk );
		if ( $row instanceof WP_Error ) {
			return $row;
		}
		if ( $now - (int) ( $row['recalled_at'] ?? $row['called_at'] ) < self::RECALL_GAP ) {
			return new WP_Error( 'waitcast_recall_soon', __( 'The ticket was just called. Wait a few seconds before calling it again.', 'waitcast' ) );
		}
		return Tickets::claim( $ticket, self::STATUS_CALLED, array( 'recalled_at' => $now ) ) ? self::reread( $ticket ) : self::notServed();
	}

	/**
	 * Mark absent the ticket a desk called. The absence is counted, with its
	 * moment and the desk, so the location may let the ticket return to the
	 * queue ({@see self::returnToQueue()}, #346); there is no undo.
	 *
	 * @param int      $ticket Ticket id.
	 * @param int      $desk   Desk id.
	 * @param int|null $now    The moment.
	 * @return Ticket|WP_Error
	 */
	public static function absent( int $ticket, int $desk, ?int $now = null ): array|WP_Error {
		$now = $now ?? time();
		$row = self::servedBy( $ticket, $desk );
		if ( $row instanceof WP_Error ) {
			return $row;
		}
		$marked = Tickets::claim(
			$ticket,
			self::STATUS_CALLED,
			array(
				'status'      => self::STATUS_ABSENT,
				'absences'    => min( 255, $row['absences'] + 1 ),
				'absent_at'   => $now,
				'absent_desk' => $desk,
			)
		);
		return $marked ? self::reread( $ticket ) : self::notServed();
	}

	/**
	 * Return a ticket marked absent today to its queue (#346), from a desk
	 * that may call it. It keeps its code and its queue, and is called once
	 * the queue's `return_position` calls have happened: none for `next`, one
	 * for `second`, `return_after` for `after`, and as many as wait now for
	 * `end`. Each return counts against the location's `absent_returns`.
	 *
	 * @param int      $ticket Ticket id.
	 * @param int      $desk   The desk returning it.
	 * @param int      $user   The operator.
	 * @param int|null $now    The moment.
	 * @return Ticket|WP_Error
	 */
	public static function returnToQueue( int $ticket, int $desk, int $user, ?int $now = null ): array|WP_Error {
		$now = $now ?? time();
		$row = Tickets::find( $ticket );
		if ( null === $row ) {
			return new WP_Error( 'waitcast_not_found', __( 'This ticket no longer exists.', 'waitcast' ), array( 'status' => 404 ) );
		}
		$refused = self::returnRefusal( $row, Desks::find( $desk ), $user, $now );
		if ( null !== $refused ) {
			return $refused;
		}
		$queue = Queues::find( $row['queue_id'] );
		$calls = match ( null === $queue ? Queues::RETURN_SECOND : (string) $queue['return_position'] ) {
			Queues::RETURN_NEXT  => 0,
			Queues::RETURN_AFTER => null === $queue ? 3 : (int) $queue['return_after'],
			Queues::RETURN_END   => Tickets::waitingFor( array( $row['queue_id'] ), $row['day'], array() )['total'],
			default              => 1,
		};
		$back = Tickets::claim(
			$ticket,
			self::STATUS_ABSENT,
			array(
				'status'       => self::STATUS_ISSUED,
				'returns'      => min( 255, $row['returns'] + 1 ),
				'returned_at'  => $now,
				'return_calls' => min( 65535, $calls ),
				'desk_id'      => null,
				'called_by'    => null,
				'called_at'    => null,
				'recalled_at'  => null,
				'near_sent'    => 0,
			)
		);
		if ( ! $back ) {
			return self::notAbsent();
		}
		$returned = self::reread( $ticket );
		if ( ! $returned instanceof WP_Error ) {
			Reinforcement::returned( $returned );
		}
		return $returned;
	}

	/**
	 * Why a ticket cannot be returned to its queue from a desk now, or null
	 * when it can (#346). The console asks it for every ticket it lists, so
	 * the button and the server never disagree.
	 *
	 * @param array<string, mixed>      $ticket The ticket.
	 * @param array<string, mixed>|null $desk   The desk returning it.
	 * @param int                       $user   The operator.
	 * @param int                       $now    The moment.
	 * @phpstan-param Ticket $ticket
	 */
	public static function returnRefusal( array $ticket, ?array $desk, int $user, int $now ): ?WP_Error {
		if ( self::STATUS_ABSENT !== $ticket['status'] || LocationDay::day( $ticket['location_id'], $now ) !== $ticket['day'] ) {
			return self::notAbsent();
		}
		$location = Locations::find( $ticket['location_id'] );
		if ( null === $location || Locations::ABSENT_RETURN !== $location['absent_mode'] ) {
			return new WP_Error( 'waitcast_return_off', __( 'This location does not return absent tickets to the queue.', 'waitcast' ), array( 'status' => 403 ) );
		}
		if ( $ticket['returns'] >= (int) $location['absent_returns'] ) {
			return new WP_Error( 'waitcast_return_limit', __( 'This ticket has no return left.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$window = (int) $location['absent_window'];
		if ( $window > 0 && $now > (int) $ticket['absent_at'] + $window * MINUTE_IN_SECONDS ) {
			return new WP_Error( 'waitcast_return_late', __( 'The time to return this ticket is over.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( LocationDay::closed( $ticket['location_id'], $now ) || OpeningHours::PHASE_CLOSED === OpeningHours::phase( $ticket['location_id'], $now ) ) {
			return new WP_Error( 'waitcast_return_closed', __( 'The location is closed for the day: no ticket returns to the queue.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( null === $desk || ! $desk['is_open'] || (int) $desk['opened_by'] !== $user || (int) $desk['location_id'] !== $ticket['location_id'] ) {
			return new WP_Error( 'waitcast_desk_closed', __( 'Open the desk before calling a ticket.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$filter = Desks::filter( $desk );
		if ( ! in_array( $ticket['queue_id'], Desks::servedQueues( $desk ), true )
			|| ( isset( $filter['type'] ) && $filter['type'] !== $ticket['type'] )
			|| ( isset( $filter['service_id'] ) && $filter['service_id'] !== $ticket['service_id'] ) ) {
			return new WP_Error( 'waitcast_return_desk', __( 'This desk does not serve this ticket.', 'waitcast' ), array( 'status' => 403 ) );
		}
		return null;
	}

	/**
	 * Send the ticket a desk is serving to another service of its location,
	 * where it is the next one called. It keeps its code, so the person keeps
	 * the number they hold; `forwarded_from` names the service it left.
	 *
	 * @param int $ticket  Ticket id.
	 * @param int $desk    Desk id.
	 * @param int $service The service it goes to.
	 * @return Ticket|WP_Error
	 */
	public static function forward( int $ticket, int $desk, int $service ): array|WP_Error {
		$row = self::servedBy( $ticket, $desk );
		if ( $row instanceof WP_Error ) {
			return $row;
		}
		$target = Services::find( $service );
		if ( null === $target || ! $target['active'] || $target['location_id'] !== $row['location_id'] || $service === $row['service_id'] ) {
			return self::unavailable();
		}
		$moved = Tickets::claim(
			$ticket,
			self::STATUS_CALLED,
			array(
				'status'         => self::STATUS_ISSUED,
				'service_id'     => $service,
				'queue_id'       => (int) $target['queue_id'],
				'forwarded'      => 1,
				'forwarded_from' => $row['service_id'],
				'desk_id'        => null,
				'called_by'      => null,
				'called_at'      => null,
			)
		);
		return $moved ? self::reread( $ticket ) : self::notServed();
	}

	/**
	 * The name as it is kept: trimmed, inner spaces collapsed, cut to
	 * {@see NAME_MAX} characters.
	 *
	 * @param string $name The name as typed.
	 */
	public static function cleanName( string $name ): string {
		$name = trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( $name ) ) );
		return mb_substr( $name, 0, self::NAME_MAX );
	}

	/**
	 * The form two names are compared in: no case, no accents.
	 *
	 * @param string $name A cleaned name.
	 */
	private static function nameKey( string $name ): string {
		return mb_strtolower( remove_accents( $name ) );
	}

	/**
	 * The keyed hash a name is stored and looked up by: the name cleaned,
	 * without accents and in lower case, so "José" finds "jose"; empty for
	 * no name.
	 *
	 * @param string $name A name as typed.
	 */
	public static function nameHash( string $name ): string {
		$name = self::cleanName( $name );
		return '' === $name ? '' : Encryption::hash( self::nameKey( $name ), 'name' );
	}

	/**
	 * The ticket a queue offers a desk, by the desk's narrowing and the
	 * queue's order: a forwarded ticket, then a returned one whose calls have
	 * happened (#346), then one carried from an earlier day (#349) in the
	 * order it was issued, then priority or general by the queue's rule. A
	 * returned ticket not due yet is offered only when nothing else of the
	 * queue waits for this desk, so it never waits for calls that will not
	 * come. `first` marks a head that goes before the others' heads.
	 *
	 * @param int                  $queue Queue id.
	 * @param array<string, mixed> $desk  The desk.
	 * @param string               $day   The day, `Y-m-d`.
	 * @return Head|null
	 */
	private static function head( int $queue, array $desk, string $day ): ?array {
		$filter    = Desks::filter( $desk );
		$forwarded = Tickets::firstWaiting( $queue, $day, $filter + array( 'forwarded' => 1 ) );
		if ( null !== $forwarded ) {
			return self::asHead( $forwarded['id'], $forwarded['issued_at'], true );
		}

		$returned = self::returnedFor( $queue, $desk, $day, $filter );
		$since    = array();
		foreach ( $returned as $ticket ) {
			if ( ! isset( $since[ $ticket['returned_at'] ] ) ) {
				$since[ $ticket['returned_at'] ] = Tickets::callsSince( $queue, $day, $ticket['returned_at'] );
			}
			if ( $since[ $ticket['returned_at'] ] >= $ticket['return_calls'] ) {
				return self::asHead( $ticket['id'], $ticket['issued_at'], true );
			}
		}

		// A ticket carried from an earlier day goes before the day's own
		// (#349); its issue, a day earlier, ranks it against other queues.
		$carried = Tickets::firstWaiting( $queue, $day, $filter + array( 'carried' => 1 ) );
		if ( null !== $carried ) {
			return self::asHead( $carried['id'], $carried['issued_at'], false );
		}

		$priority = Tickets::firstWaiting( $queue, $day, array( 'type' => self::TYPE_PRIORITY ) + $filter );
		$general  = isset( $filter['type'] ) ? null : Tickets::firstWaiting( $queue, $day, array( 'type' => self::TYPE_GENERAL ) + $filter );
		if ( null === $priority || null === $general ) {
			$only = $priority ?? $general;
			if ( null !== $only ) {
				return self::asHead( $only['id'], $only['issued_at'], false );
			}
			// Nothing else waits for this desk: the earliest returned ticket
			// is next, ranked by when it came back.
			return array() === $returned ? null : self::asHead( $returned[0]['id'], $returned[0]['returned_at'], false );
		}

		$order = Queues::find( $queue );
		if ( null !== $order && Queues::ORDER_RATIO === $order['priority_order'] && Tickets::generalCallsSincePriority( $queue, $day ) < (int) $order['priority_ratio'] ) {
			return self::asHead( $general['id'], $general['issued_at'], false );
		}
		return self::asHead( $priority['id'], $priority['issued_at'], false );
	}

	/**
	 * The returned tickets of a queue a desk may call, in the order they
	 * were returned. Where the location keeps a returned ticket to the desk
	 * that marked it absent, another desk may call it only while that desk
	 * is not open, so it is never stranded (#346).
	 *
	 * @param int                       $queue  Queue id.
	 * @param array<string, mixed>      $desk   The desk.
	 * @param string                    $day    The day, `Y-m-d`.
	 * @param array<string, int|string> $filter The desk's narrowing.
	 * @return list<array{id: int, issued_at: int, returned_at: int, return_calls: int, absent_desk: int|null}>
	 */
	private static function returnedFor( int $queue, array $desk, string $day, array $filter ): array {
		$returned = Tickets::returnedWaiting( $queue, $day, $filter );
		if ( array() === $returned ) {
			return array();
		}
		$location = Locations::find( (int) $desk['location_id'] );
		if ( null === $location || Locations::CALLER_DESK !== $location['absent_caller'] ) {
			return $returned;
		}
		$id = (int) $desk['id'];
		return array_values(
			array_filter(
				$returned,
				static function ( array $ticket ) use ( $id ): bool {
					if ( null === $ticket['absent_desk'] || $id === $ticket['absent_desk'] ) {
						return true;
					}
					$owner = Desks::find( $ticket['absent_desk'] );
					return null === $owner || ! $owner['is_open'];
				}
			)
		);
	}

	/**
	 * A queue's head.
	 *
	 * @param int  $id        Ticket id.
	 * @param int  $issued_at The moment it ranks by.
	 * @param bool $first     Whether it goes before the plain heads.
	 * @return Head
	 */
	private static function asHead( int $id, int $issued_at, bool $first ): array {
		return array(
			'id'        => $id,
			'issued_at' => $issued_at,
			'first'     => $first,
		);
	}

	/**
	 * The head a desk takes among its queues: the one that goes first.
	 *
	 * @param array<string, mixed> $desk   The desk.
	 * @param int[]                $queues Queue ids.
	 * @param string               $day    The day, `Y-m-d`.
	 * @return Head|null
	 */
	private static function pick( array $desk, array $queues, string $day ): ?array {
		$best = null;
		foreach ( $queues as $queue ) {
			$head = self::head( $queue, $desk, $day );
			if ( null !== $head && ( null === $best || self::before( $head, $best ) ) ) {
				$best = $head;
			}
		}
		return $best;
	}

	/**
	 * Whether one queue's head goes before another's: a forwarded or due
	 * returned head first, then the oldest, then the lowest id.
	 *
	 * @param array{id: int, issued_at: int, first: bool} $a One head.
	 * @param array{id: int, issued_at: int, first: bool} $b The other.
	 */
	private static function before( array $a, array $b ): bool {
		return array( ! $a['first'], $a['issued_at'], $a['id'] ) < array( ! $b['first'], $b['issued_at'], $b['id'] );
	}

	/**
	 * Move the ticket a desk is serving to a final status.
	 *
	 * @param int    $ticket Ticket id.
	 * @param int    $desk   Desk id.
	 * @param string $status `finished`.
	 * @param int    $now    The moment.
	 * @return Ticket|WP_Error
	 */
	private static function close( int $ticket, int $desk, string $status, int $now ): array|WP_Error {
		$row = self::servedBy( $ticket, $desk );
		if ( $row instanceof WP_Error ) {
			return $row;
		}
		$set = array( 'status' => $status );
		if ( self::STATUS_FINISHED === $status ) {
			$set['finished_at'] = $now;
		}
		return Tickets::claim( $ticket, self::STATUS_CALLED, $set ) ? self::reread( $ticket ) : self::notServed();
	}

	/**
	 * A ticket the desk has called and not closed.
	 *
	 * @param int $ticket Ticket id.
	 * @param int $desk   Desk id.
	 * @return Ticket|WP_Error
	 */
	private static function servedBy( int $ticket, int $desk ): array|WP_Error {
		$row = Tickets::find( $ticket );
		if ( null === $row || self::STATUS_CALLED !== $row['status'] || $row['desk_id'] !== $desk ) {
			return self::notServed();
		}
		return $row;
	}

	/**
	 * A ticket read again after a write.
	 *
	 * @param int $ticket Ticket id.
	 * @return Ticket|WP_Error
	 */
	private static function reread( int $ticket ): array|WP_Error {
		return Tickets::find( $ticket ) ?? self::notServed();
	}

	/**
	 * The error for a ticket the desk is not serving.
	 */
	private static function notServed(): WP_Error {
		return new WP_Error( 'waitcast_not_served', __( 'This ticket is not being served at this desk.', 'waitcast' ) );
	}

	/**
	 * The error for a ticket that is not absent today.
	 */
	private static function notAbsent(): WP_Error {
		return new WP_Error( 'waitcast_not_absent', __( 'This ticket is not marked absent today.', 'waitcast' ), array( 'status' => 409 ) );
	}

	/**
	 * The error for a location whose day was closed (#349).
	 */
	private static function dayClosed(): WP_Error {
		return new WP_Error( 'waitcast_day_closed', __( 'The location\'s day is closed. Tickets are issued and called again on its next day.', 'waitcast' ), array( 'status' => 409 ) );
	}

	/**
	 * The error for a service that is missing or switched off.
	 */
	private static function unavailable(): WP_Error {
		return new WP_Error( 'waitcast_unavailable', __( 'This service is not available.', 'waitcast' ) );
	}
}
