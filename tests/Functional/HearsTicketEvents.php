<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Queue\TicketEvents;

/**
 * Listen for `waitcast_ticket_changed` (#487) from a test.
 */
trait HearsTicketEvents {

	/**
	 * What the action fired with, in order.
	 *
	 * @var list<array{ticket: array<string, mixed>, action: string, from: string}>
	 */
	private array $heard = array();

	/**
	 * Start listening, forgetting what an earlier test heard.
	 */
	private function listen(): void {
		$this->heard = array();
		remove_all_actions( TicketEvents::ACTION );
		add_action(
			TicketEvents::ACTION,
			function ( array $ticket, string $action, string $from ): void {
				$this->heard[] = array(
					'ticket' => $ticket,
					'action' => $action,
					'from'   => $from,
				);
			},
			10,
			3
		);
	}

	/**
	 * What was heard, as `<code> <action> <from>` lines.
	 *
	 * @return list<string>
	 */
	private function heardLines(): array {
		return array_map( static fn ( array $event ): string => trim( $event['ticket']['code'] . ' ' . $event['action'] . ' ' . $event['from'] ), $this->heard );
	}
}
