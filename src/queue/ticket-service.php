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
use WaitCast\Push\TicketAlerts;
use WaitCast\Settings;
use WP_Error;

/**
 * Issues, calls, finishes, marks absent, forwards and reclassifies tickets. Every source
 * (the issuer, the console, a booking) goes through it, so the rules hold
 * whoever asks.
 *
 * States: issued → called → finished, or absent; reclassifying (#514)
 * puts a called ticket back to issued with another kind, and forwarding
 * puts it back to issued in another service, where the Forwarded block of the
 * call order offers it. Where the location's call order has a Returned
 * block, an absent ticket of today returns to issued in the same queue
 * (#346), behind the tickets the order would have called before its place
 * (#365). Which ticket a desk calls is {@see CallSequence}'s. Every
 * method takes the moment as `$now` (Unix UTC seconds, `time()` when null),
 * and the day a ticket belongs to is its location's working day at that
 * moment ({@see LocationDay}, #348): the date in the site's timezone, or the
 * date before while the location's day has not turned over.
 *
 * @phpstan-import-type Ticket from Tickets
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
	 * How long, in seconds, the issuer refuses a second active ticket under
	 * the same name in the same service (#405). Long enough to stop a double
	 * tap or a retry after a slow answer, short enough to let a homonym who
	 * arrives later through. The console has no such check: the staff see
	 * the person.
	 */
	public const DUPLICATE_WINDOW = 5 * 60;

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
	 * @param int                                                                                 $service Service id.
	 * @param string                                                                              $type    `general` or `priority`.
	 * @param string                                                                              $name    The person's full name; required from the issuer.
	 * @param string                                                                              $source  `issuer`, `console` or `booking`.
	 * @param array{user_id?: int|null, source_ref?: string, device_id?: int|null, tier?: string} $extra The account the ticket belongs to, the producer's reference, the issuer that issued it (#332), and a priority ticket's level (#502; none or an unknown one is the last).
	 * @param int|null                                                                            $now     The moment.
	 * @return array{ticket: Ticket, token: string}|WP_Error The ticket and its follow token, which is not stored and cannot be read again.
	 */
	public static function issue( int $service, string $type, string $name, string $source, array $extra = array(), ?int $now = null ): array|WP_Error {
		$now = $now ?? time();
		if ( ! in_array( $type, array( self::TYPE_GENERAL, self::TYPE_PRIORITY ), true ) || ! in_array( $source, array( self::SOURCE_ISSUER, self::SOURCE_CONSOLE, self::SOURCE_BOOKING ), true ) ) {
			return new WP_Error( 'waitcast_invalid', __( 'The ticket request is not valid.', 'waitcast' ), array( 'status' => 400 ) );
		}

		$row      = Services::find( $service );
		$location = null === $row ? null : Locations::find( (int) $row['location_id'] );
		if ( null === $row || null === $location || ! $row['active'] || ! $location['active'] ) {
			return self::unavailable();
		}
		if ( LocationDay::closed( (int) $location['id'], $now ) ) {
			return self::dayClosed();
		}
		// The service's queue may keep hours of its own (#577): a closed queue
		// refuses as a closed location does, the booking QR included.
		if ( ! OpeningHours::issuing( (int) $location['id'], $now, (int) $row['queue_id'] ) ) {
			return self::outsideHours( (int) $location['id'], $now, (int) $row['queue_id'] );
		}

		$name = self::cleanName( $name );
		if ( '' === $name && self::SOURCE_ISSUER === $source ) {
			return new WP_Error( 'waitcast_name_required', __( 'Type your full name.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$day  = LocationDay::day( (int) $location['id'], $now );
		$hash = self::nameHash( $name );
		if ( self::SOURCE_ISSUER === $source && '' !== $hash && Tickets::activeWithName( $service, $day, $hash, $now - self::DUPLICATE_WINDOW ) ) {
			return new WP_Error( 'waitcast_duplicate', __( 'A ticket under this name was just issued. If it is yours, ask the staff.', 'waitcast' ), array( 'status' => 409 ) );
		}

		$tier = self::TYPE_PRIORITY === $type ? PriorityTiers::resolve( (string) ( $extra['tier'] ?? '' ) ) : null;
		// By sector (#569) the queue's code opens the code and the level's
		// letter follows it (RHP004); by service the level's letter opens it
		// and the service's follows (PA004), as before.
		$queue  = Locations::bySector( $location ) ? Queues::find( (int) $row['queue_id'] ) : null;
		$sector = null === $queue ? '' : $queue['code'];
		$number = Sequences::next( (int) $location['id'], $day, Sequences::kind( $location, $type, $sector ) );
		$letter = null === $tier ? '' : $tier['letter'];
		$prefix = '' === $sector ? $letter . $row['prefix_general'] : $sector . $letter;
		$token  = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a URL-safe token, not obfuscation.
		$id     = Tickets::insert(
			array(
				'location_id'    => (int) $location['id'],
				'queue_id'       => (int) $row['queue_id'],
				'service_id'     => $service,
				'day'            => $day,
				'number'         => $number,
				'code'           => $prefix . sprintf( '%03d', $number ),
				'sector'         => $sector,
				'type'           => $type,
				'tier'           => null === $tier ? '' : $tier['id'],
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
			return new WP_Error( 'waitcast_db', __( 'The record could not be saved.', 'waitcast' ), array( 'status' => 500 ) );
		}
		TicketEvents::fire( $ticket, TicketEvents::ISSUE, '' );
		return array(
			'ticket' => $ticket,
			'token'  => $token,
		);
	}

	/**
	 * Call the next ticket a desk may serve.
	 *
	 * The location's call order picks it among every queue the desk serves
	 * ({@see CallSequence}), and it is taken only if it is still waiting; when
	 * another desk took it a moment before, the order is asked again. A desk
	 * given no queue serves every queue of its location.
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
			return new WP_Error( 'waitcast_desk_closed', __( 'Open the desk before calling a ticket.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( null !== Tickets::servingAt( $desk ) ) {
			return new WP_Error( 'waitcast_desk_busy', __( 'Finish the current ticket before calling the next one.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$day = LocationDay::day( (int) $row['location_id'], $now );
		// The location's day, or the day of every queue the desk serves, was
		// closed early (#349, #579).
		if ( LocationDay::closed( (int) $row['location_id'], $now ) ) {
			return self::dayClosed();
		}
		if ( array() === Desks::openQueues( $row, $day ) ) {
			return new WP_Error( 'waitcast_queues_closed', __( 'The day of every queue this desk serves is closed.', 'waitcast' ), array( 'status' => 409 ) );
		}

		for ( $attempt = 0; $attempt < self::CALL_ATTEMPTS; $attempt++ ) {
			$best = CallSequence::forDesk( $row, $day )->pick();
			if ( null === $best ) {
				return null;
			}
			$called = Tickets::claim(
				$best['ticket']['id'],
				self::STATUS_ISSUED,
				array(
					'status'        => self::STATUS_CALLED,
					'desk_id'       => $desk,
					'called_by'     => $user,
					'called_at'     => $now,
					'forwarded'     => 0,
					'returned_at'   => null,
					'return_behind' => null,
				)
			);
			if ( $called ) {
				$ticket = Tickets::find( $best['ticket']['id'] );
				if ( null !== $ticket ) {
					TicketEvents::fire( $ticket, TicketEvents::CALL, self::STATUS_ISSUED );
					// The app's notices: this ticket was called, and who is now near (#68).
					Reinforcement::afterCall( $ticket );
				}
				return $ticket;
			}
		}
		return new WP_Error( 'waitcast_contended', __( 'Other desks took the waiting tickets first. Try again.', 'waitcast' ), array( 'status' => 409 ) );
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
		$best = CallSequence::forDesk( $desk, $day )->pick();
		return null === $best ? null : Tickets::find( $best['ticket']['id'] );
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
			return new WP_Error( 'waitcast_recall_soon', __( 'The ticket was just called. Wait a few seconds before calling it again.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( ! Tickets::claim( $ticket, self::STATUS_CALLED, array( 'recalled_at' => $now ) ) ) {
			return self::notServed();
		}
		return self::moved( $ticket, TicketEvents::RECALL, self::STATUS_CALLED );
	}

	/**
	 * Mark absent the ticket a desk called. The absence is counted, with its
	 * moment and the desk, so the location may let the ticket return to the
	 * queue ({@see self::returnToQueue()}, #346); there is no undo. A location
	 * whose `absent_marking` is off refuses it (#365), so a console drawn
	 * before the setting changed cannot mark one.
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
		$location = Locations::find( $row['location_id'] );
		if ( null === $location || ! $location['absent_marking'] ) {
			return new WP_Error( 'waitcast_absent_off', __( 'This location does not let operators mark a ticket absent. Finish the ticket instead.', 'waitcast' ), array( 'status' => 409 ) );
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
		return $marked ? self::moved( $ticket, TicketEvents::ABSENT, self::STATUS_CALLED ) : self::notServed();
	}

	/**
	 * Return a ticket marked absent today to its queue (#346), from a desk
	 * that may call it. It keeps its code and its queue, and takes the place
	 * the Returned block names (#365): it waits behind the tickets the call
	 * order would call before that place now, in its queue and for any desk:
	 * none for `first`, the first one for `second`, the first N−1 for `nth`,
	 * all of them for `end`. A ticket that arrives later never passes it
	 * ({@see CallSequence}). Each return counts against the block's
	 * `max_returns`.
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
		$back = Tickets::claim(
			$ticket,
			self::STATUS_ABSENT,
			array(
				'status'        => self::STATUS_ISSUED,
				'returns'       => min( 255, $row['returns'] + 1 ),
				'returned_at'   => $now,
				'return_behind' => implode( ',', self::behind( $row ) ),
				'desk_id'       => null,
				'called_by'     => null,
				'called_at'     => null,
				'recalled_at'   => null,
				'near_sent'     => 0,
			)
		);
		if ( ! $back ) {
			return self::notAbsent();
		}
		$returned = self::moved( $ticket, TicketEvents::RETURN, self::STATUS_ABSENT );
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
		$block = CallOrder::returned( $ticket['location_id'] );
		if ( null === $block ) {
			return new WP_Error( 'waitcast_return_off', __( 'This location does not return absent tickets to the queue.', 'waitcast' ), array( 'status' => 403 ) );
		}
		if ( $ticket['returns'] >= (int) ( $block['max_returns'] ?? 1 ) ) {
			return new WP_Error( 'waitcast_return_limit', __( 'This ticket has no return left.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$window = (int) ( $block['window'] ?? 0 );
		if ( $window > 0 && $now > (int) $ticket['absent_at'] + $window * MINUTE_IN_SECONDS ) {
			return new WP_Error( 'waitcast_return_late', __( 'The time to return this ticket is over.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( LocationDay::closed( $ticket['location_id'], $now ) || OpeningHours::PHASE_CLOSED === OpeningHours::phase( $ticket['location_id'], $now, null, $ticket['queue_id'] ) ) {
			return new WP_Error( 'waitcast_return_closed', __( 'The location is closed for the day: no ticket returns to the queue.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( null === $desk || ! $desk['is_open'] || (int) $desk['opened_by'] !== $user || (int) $desk['location_id'] !== $ticket['location_id'] ) {
			return new WP_Error( 'waitcast_desk_closed', __( 'Open the desk before calling a ticket.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( ! in_array( $ticket['queue_id'], Desks::servedQueues( $desk ), true )
			|| ! Desks::takes( $desk, $ticket['service_id'], $ticket['type'] ) ) {
			return new WP_Error( 'waitcast_return_desk', __( 'This desk does not serve this ticket.', 'waitcast' ), array( 'status' => 403 ) );
		}
		return null;
	}

	/**
	 * Send the ticket a desk is serving to another service of its location,
	 * where it is the next one called. It keeps its code, so the person keeps
	 * the number they hold; `forwarded_from` names the service it left.
	 *
	 * A reason, where given, is one of {@see Settings::forwardReasons()}
	 * (#741), and the ticket keeps its id and its text as they are now, so a
	 * reason renamed later leaves this forward as it was. A ticket forwarded
	 * again keeps only its last reason; none given clears it.
	 *
	 * @param int      $ticket  Ticket id.
	 * @param int      $desk    Desk id.
	 * @param int      $service The service it goes to.
	 * @param int|null $now     The moment.
	 * @param string   $reason  A forward reason's id, or '' for none.
	 * @return Ticket|WP_Error
	 */
	public static function forward( int $ticket, int $desk, int $service, ?int $now = null, string $reason = '' ): array|WP_Error {
		$now   = $now ?? time();
		$label = self::forwardReason( $reason );
		if ( null === $label ) {
			return new WP_Error( 'waitcast_forward_reason', __( 'That forward reason is no longer offered. Choose another.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$row = self::servedBy( $ticket, $desk );
		if ( $row instanceof WP_Error ) {
			return $row;
		}
		$target = Services::find( $service );
		if ( null === $target || ! $target['active'] || $target['location_id'] !== $row['location_id'] || $service === $row['service_id'] ) {
			return self::unavailable();
		}
		// A queue whose day is over takes the ticket only for its next day,
		// where it opts in, and only as the ticket's one carry (#577).
		$late = OpeningHours::dayOver( $row['location_id'], $now, (int) $target['queue_id'] );
		if ( $late ) {
			$refused = self::lateRefusal( $row, (int) $target['queue_id'], $now );
			if ( null !== $refused ) {
				return $refused;
			}
		}
		$moved = Tickets::claim(
			$ticket,
			self::STATUS_CALLED,
			array(
				'status'               => self::STATUS_ISSUED,
				'service_id'           => $service,
				'queue_id'             => (int) $target['queue_id'],
				'forwarded'            => 1,
				'forwarded_from'       => $row['service_id'],
				'forward_reason'       => '' === $label ? '' : $reason,
				'forward_reason_label' => $label,
				'desk_id'              => null,
				'called_by'            => null,
				'called_at'            => null,
			)
		);
		if ( ! $moved ) {
			return self::notServed();
		}
		$answer = self::moved( $ticket, TicketEvents::FORWARD, self::STATUS_CALLED );
		if ( $late ) {
			DayClose::carryForwarded( $ticket, $now );
			$answer = self::reread( $ticket );
		}
		return $answer;
	}

	/**
	 * A forward reason's text as it is named now, '' for none given, or null
	 * for an id the list does not hold.
	 *
	 * @param string $reason The id given.
	 */
	private static function forwardReason( string $reason ): ?string {
		if ( '' === $reason ) {
			return '';
		}
		foreach ( Settings::forwardReasons() as $listed ) {
			if ( $listed['id'] === $reason ) {
				return $listed['label'];
			}
		}
		return null;
	}

	/**
	 * Why a ticket cannot go to a queue whose day is over (#577): the queue
	 * does not take late forwards, the ticket was carried before or is a
	 * booking's, or the queue opens on no day ahead. Null when it may.
	 *
	 * @param array<string, mixed> $ticket The ticket being forwarded.
	 * @param int                  $queue  The queue it would go to.
	 * @param int                  $now    The moment.
	 * @phpstan-param Ticket $ticket
	 */
	private static function lateRefusal( array $ticket, int $queue, int $now ): ?WP_Error {
		$row    = Queues::find( $queue );
		$moving = $ticket;
		// The day it would wait for is its new queue's.
		$moving['queue_id'] = $queue;
		if ( null === $row || ! $row['accept_forwarded_late'] || null === DayClose::carryDay( $moving, $now ) ) {
			return new WP_Error(
				'waitcast_forward_closed',
				__( 'That service has closed for today and takes no more tickets.', 'waitcast' ),
				array( 'status' => 409 )
			);
		}
		return null;
	}

	/**
	 * Give the ticket a desk is serving the kind it should have had (#514):
	 * general, or a priority level. It goes back to waiting in its queue with
	 * its code and issue time, so it takes the place it would have had with
	 * the right kind; a forwarded or returned ticket keeps that condition.
	 * The call it leaves is no longer a call, so it counts neither in the
	 * "one priority after N general" counter nor as service. Once per ticket,
	 * and never a booking's, whose kind the booking gave. No push: only a
	 * booking's ticket has an account to tell, and the follow page says it.
	 *
	 * @param int    $ticket Ticket id.
	 * @param int    $desk   Desk id.
	 * @param string $type   `general` or `priority`.
	 * @param string $tier   The level of a priority ticket.
	 * @return Ticket|WP_Error
	 */
	public static function reclassify( int $ticket, int $desk, string $type, string $tier ): array|WP_Error {
		$row = self::servedBy( $ticket, $desk );
		if ( $row instanceof WP_Error ) {
			return $row;
		}
		$refused = self::reclassifyRefusal( $row );
		if ( null !== $refused ) {
			return $refused;
		}
		if ( ! in_array( $type, array( self::TYPE_GENERAL, self::TYPE_PRIORITY ), true ) ) {
			return new WP_Error( 'waitcast_invalid', __( 'The ticket request is not valid.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$level = self::TYPE_PRIORITY === $type ? PriorityTiers::find( $tier ) : null;
		if ( self::TYPE_PRIORITY === $type && null === $level ) {
			return new WP_Error( 'waitcast_tier_unknown', __( 'This priority level is not available.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$tier = null === $level ? '' : $level['id'];
		if ( $type === $row['type'] && ( self::TYPE_GENERAL === $type || PriorityTiers::resolve( $row['tier'] )['id'] === $tier ) ) {
			return new WP_Error( 'waitcast_reclassify_same', __( 'The ticket already has this kind.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$moved = Tickets::claim(
			$ticket,
			self::STATUS_CALLED,
			array(
				'status'       => self::STATUS_ISSUED,
				'type'         => $type,
				'tier'         => $tier,
				'reclassified' => 1,
				'desk_id'      => null,
				'called_by'    => null,
				'called_at'    => null,
				'recalled_at'  => null,
				'near_sent'    => 0,
			)
		);
		return $moved ? self::moved( $ticket, TicketEvents::RECLASSIFY, self::STATUS_CALLED ) : self::notServed();
	}

	/**
	 * Why a ticket cannot be reclassified, or null when it can (#514). The
	 * console asks it for the ticket it serves, so the button and the
	 * server never disagree.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @phpstan-param Ticket $ticket
	 */
	public static function reclassifyRefusal( array $ticket ): ?WP_Error {
		if ( self::SOURCE_BOOKING === $ticket['source'] ) {
			return new WP_Error( 'waitcast_reclassify_booking', __( 'A booking\'s ticket keeps the kind its booking gave it.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( ! empty( $ticket['reclassified'] ) ) {
			return new WP_Error( 'waitcast_reclassify_again', __( 'This ticket was already reclassified.', 'waitcast' ), array( 'status' => 409 ) );
		}
		return null;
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
	 * The tickets a returned ticket waits behind (#365): the first K−1 the
	 * call order would call in its queue now, for any desk, where K is the
	 * Returned block's place; every one of them for `end`.
	 *
	 * @param array<string, mixed> $ticket The ticket returning.
	 * @phpstan-param Ticket $ticket
	 * @return list<int> Ticket ids.
	 */
	private static function behind( array $ticket ): array {
		$block = CallOrder::returned( $ticket['location_id'] );
		$order = CallSequence::neutral( $ticket['location_id'], $ticket['queue_id'], $ticket['day'] )->order();
		$ahead = match ( (string) ( $block['position'] ?? CallOrder::RETURN_SECOND ) ) {
			CallOrder::RETURN_FIRST => 0,
			CallOrder::RETURN_NTH   => (int) ( $block['nth'] ?? CallOrder::NTH_DEFAULT ) - 1,
			CallOrder::RETURN_END   => count( $order ),
			default                 => 1,
		};
		return array_slice( $order, 0, $ahead );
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
		return Tickets::claim( $ticket, self::STATUS_CALLED, $set ) ? self::moved( $ticket, TicketEvents::FINISH, self::STATUS_CALLED ) : self::notServed();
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
	 * A ticket read again after a write that succeeded, told to whoever
	 * listens ({@see TicketEvents}, #487).
	 *
	 * @param int    $ticket Ticket id.
	 * @param string $action What happened.
	 * @param string $from   The status it left.
	 * @return Ticket|WP_Error
	 */
	private static function moved( int $ticket, string $action, string $from ): array|WP_Error {
		$row = self::reread( $ticket );
		if ( ! $row instanceof WP_Error ) {
			TicketEvents::fire( $row, $action, $from );
		}
		// A finished ticket's follow-page alert has nothing left to say (#746).
		if ( TicketEvents::FINISH === $action ) {
			TicketAlerts::forget( $ticket );
		}
		return $row;
	}

	/**
	 * The error for a ticket the desk is not serving.
	 */
	private static function notServed(): WP_Error {
		return new WP_Error( 'waitcast_not_served', __( 'This ticket is not being served at this desk.', 'waitcast' ), array( 'status' => 409 ) );
	}

	/**
	 * The error for a ticket that is not absent today.
	 */
	private static function notAbsent(): WP_Error {
		return new WP_Error( 'waitcast_not_absent', __( 'This ticket is not marked absent today.', 'waitcast' ), array( 'status' => 409 ) );
	}

	/**
	 * The error for a location outside its issuing hours (#516). It says
	 * why, and when issuing resumes where the hours give a next opening, so
	 * the operator who pressed Issue knows what happened.
	 *
	 * @param int $location Location id.
	 * @param int $now      The moment, Unix UTC seconds.
	 * @param int $queue    The queue whose hours refused it (#577).
	 */
	private static function outsideHours( int $location, int $now, int $queue ): WP_Error {
		$next    = OpeningHours::nextOpening( $location, $now, $queue );
		$message = null === $next
			? __( 'Ticket not issued: the location is outside its issuing hours.', 'waitcast' )
			/* translators: %s: when issuing resumes, such as "at 07:00" or "tomorrow at 07:00". */
			: sprintf( __( 'Ticket not issued: the location is outside its issuing hours. Issuing resumes %s.', 'waitcast' ), OpeningHours::inWords( $next, $now ) );
		return new WP_Error( 'waitcast_closed', $message, array( 'status' => 409 ) );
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
		return new WP_Error( 'waitcast_unavailable', __( 'This service is not available.', 'waitcast' ), array( 'status' => 409 ) );
	}
}
