<?php
/**
 * The hook that tells another plugin a ticket moved.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

/**
 * Fires `waitcast_ticket_changed` after a ticket's write succeeded (#487):
 * once per transition, never for a refused or lost one, and never with the
 * name or the follow token. The contract is `docs/hooks.md`; the row only
 * gains fields.
 *
 * @phpstan-import-type Ticket from Tickets
 */
final class TicketEvents {

	/**
	 * The action's name, written as a literal where it fires so the
	 * prefix check reads it.
	 */
	public const ACTION = 'waitcast_ticket_changed';

	public const ISSUE      = 'issue';
	public const CALL       = 'call';
	public const RECALL     = 'recall';
	public const FINISH     = 'finish';
	public const ABSENT     = 'absent';
	public const RETURN     = 'return';
	public const FORWARD    = 'forward';
	public const CARRY      = 'carry';
	public const UNATTENDED = 'unattended';
	public const RECLASSIFY = 'reclassified';

	/**
	 * The columns a listener never sees: the encrypted name, its hash and
	 * the follow token's hash are the ticket's personal data and its key.
	 */
	public const PRIVATE_COLUMNS = array( 'name_encrypted', 'name_hash', 'token_hash' );

	/**
	 * Whether anything listens, so a caller can skip reading what only the
	 * action would need.
	 */
	public static function heard(): bool {
		return false !== has_action( self::ACTION );
	}

	/**
	 * Fire the action for a ticket that has just moved.
	 *
	 * @param array<string, mixed>|int $ticket The ticket as it is now, or its id to read it.
	 * @param string                   $action What happened, one of the constants.
	 * @param string                   $from   The status it left; empty for `issue`.
	 * @phpstan-param Ticket|int $ticket
	 */
	public static function fire( array|int $ticket, string $action, string $from ): void {
		if ( ! self::heard() ) {
			return;
		}
		$row = is_int( $ticket ) ? Tickets::find( $ticket ) : $ticket;
		if ( null === $row ) {
			return;
		}
		do_action( 'waitcast_ticket_changed', array_diff_key( $row, array_flip( self::PRIVATE_COLUMNS ) ), $action, $from );
	}
}
