# Ticket events

Another plugin can react when a ticket moves (#487): issued, called, called again, marked absent, returned to the queue, forwarded, reclassified, finished, carried to the next day or left unattended. WaitCast fires one action after the write succeeded, once per move. A move that was refused, or that another desk won first, fires nothing.

This is an in-process WordPress action, not a webhook. A service outside WordPress still uses the routes in `docs/api.md`.

## The action

```php
add_action(
	'waitcast_ticket_changed',
	static function ( array $ticket, string $action, string $from ): void {
		if ( 'call' === $action ) {
			// $ticket['code'] was called at desk $ticket['desk_id'].
		}
	},
	10,
	3
);
```

- **`$ticket`** is the ticket as it stands after the move: `id`, `location_id`, `queue_id`, `service_id`, `day`, `code` (the whole code, `RH012` for a ticket numbered by sector), `sector` (its sector code, #569; '' when the location numbers by service), `type`, `tier` (a priority ticket's level id, #503; '' for a general one), `status`, `source`, `source_ref`, `desk_id`, for a forward `forwarded_from` with `forward_reason` and `forward_reason_label` (#741; empty when no reason was given, never free text), the instants (`issued_at`, `called_at`, `finished_at`, …) and the counters. It only gains fields.
- **`$action`** is one of `issue`, `call`, `recall`, `finish`, `absent`, `return`, `forward`, `reclassified`, `carry` or `unattended`.
- **`$from`** is the status the ticket left: `issued`, `called` or `absent`, and empty for `issue`. `recall` leaves `called` and stays there. `reclassified` (#514) leaves `called` for `issued` with a new `type` and `tier`, the same `code` and `issued_at`, and `reclassified` set.

## What a listener never gets

The person's name, its hash and the follow token's hash are taken out of the row: a ticket's name is personal data that lives 30 days, and the token opens the ticket's page. A listener that needs to know who was served asks the plugin that issued the ticket, through `source_ref`.

## When it fires

- At the desk and the issuer, right after the conditional write that moved the ticket.
- When a location's day is closed: each waiting ticket is either carried (`carry`, with the new `day`) or left `unattended`.
- At night, when the daily job leaves a past day's waiting or called tickets `unattended`, it fires once for each. The job reads those tickets first only while something listens, so an install with no listener pays nothing.

Listeners run inside the request that moved the ticket, the operator's included: keep them short, and queue anything slow with WP-Cron.
