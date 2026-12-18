<?php
/**
 * How a ticket's code is shown.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Model\Queues;

/**
 * A ticket numbered by sector (#569) stores its whole code (`RH012`,
 * `RHP004`) and its sector (`RH`), so a code never repeats in a location's
 * day. Who reads it decides how much shows: the sector only where tickets
 * of several sectors meet (a panel or a desk of several queues), on a
 * ticket forwarded from another sector, and on the staff's screens; the
 * short code (`012`, `P004`) everywhere else, and always in the voice. A
 * ticket numbered by service has no sector and always shows its code.
 */
final class Codes {

	/**
	 * The code without its sector: what the person reads on their own
	 * sector's screens, and what the voice spells.
	 *
	 * @param array{code: string, sector: string} $ticket The ticket.
	 */
	public static function short( array $ticket ): string {
		$sector = $ticket['sector'];
		return '' !== $sector && str_starts_with( $ticket['code'], $sector ) ? substr( $ticket['code'], strlen( $sector ) ) : $ticket['code'];
	}

	/**
	 * The code with its sector set apart (`RH 012`), for the staff's
	 * screens; the stored code when the ticket has no sector.
	 *
	 * @param array{code: string, sector: string} $ticket The ticket.
	 */
	public static function full( array $ticket ): string {
		return '' === $ticket['sector'] ? $ticket['code'] : $ticket['sector'] . ' ' . self::short( $ticket );
	}

	/**
	 * The code as a public screen shows it: whole where several sectors
	 * meet or the ticket came from another sector, short otherwise.
	 *
	 * @param array{code: string, sector: string, queue_id: int} $ticket The ticket.
	 * @param bool                                               $sectors  Whether the screen shows tickets of several queues.
	 */
	public static function shown( array $ticket, bool $sectors ): string {
		if ( '' === $ticket['sector'] ) {
			return $ticket['code'];
		}
		return $sectors || self::forwarded( $ticket ) ? self::full( $ticket ) : self::short( $ticket );
	}

	/**
	 * Whether a ticket waits in a queue of another sector than the one it
	 * was numbered in: forwarded there.
	 *
	 * @param array{sector: string, queue_id: int} $ticket The ticket.
	 */
	public static function forwarded( array $ticket ): bool {
		if ( '' === $ticket['sector'] ) {
			return false;
		}
		$queue = Queues::find( $ticket['queue_id'] );
		return null === $queue || $queue['code'] !== $ticket['sector'];
	}
}
