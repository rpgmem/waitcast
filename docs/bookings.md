# Booking sources

A plugin that holds bookings can let a booked person take a WaitCast ticket by scanning the booking's code at the issuer (#56). WaitCast names no such plugin and requires none; Free Form Certificate's personal calendars are the first source.

## Registering

Hook the action. Without WaitCast it never fires, so no `function_exists()` is needed.

```php
add_action(
	'waitcast_register_booking_sources',
	static function ( $sources, int $api ): void {
		if ( 1 !== $api ) {
			return;
		}
		$sources->add(
			'ffc',
			array(
				'label'     => 'Free Form Certificate',
				'calendars' => array( My\Bookings::class, 'calendars' ),
				'resolve'   => array( My\Bookings::class, 'resolve' ),
				'attended'  => array( My\Bookings::class, 'attended' ),
				'absent'    => array( My\Bookings::class, 'absent' ), // Optional.
			)
		);
	},
	10,
	2
);
```

- **The id** matches `[a-z0-9_]{1,20}`. A second source under the same id, an empty label or a callable that cannot be called is ignored.
- **`$api`** is `Sources::API_VERSION`. It is raised only for a change that breaks a source written for the previous one; check it and stay silent on a version you do not know.
- The action runs once per request, the first time WaitCast asks.

## The callables

| Callable | Receives | Returns |
| --- | --- | --- |
| `calendars()` | nothing | calendar id => name, offered as a service's **Booking calendar** |
| `resolve( $scanned, $now )` | the text read from the code, the moment (Unix UTC seconds) | `null` when the text is not yours; a `WP_Error` whose message the issuer shows when it is yours but cannot be used; or the booking |
| `attended( $ref )` | the booking's reference | nothing; called when the ticket born from the booking is finished |
| `absent( $ref )`, optional | the booking's reference | nothing; called once, when the booking's day is closed, if none of its tickets that day was finished (#488) |

A booking is `array{ ref: string, name: string, calendar: string, day: string, user?: int }`:

- `ref` and `calendar` match `[A-Za-z0-9_-]{1,40}`;
- `name` is the booked person's name, as plain text;
- `day` is the booking's date, `Y-m-d`, in the site's timezone;
- `user`, optional, is the booked person's WordPress account, as an integer or a string of digits (#111). An account that does not exist, or any other value, reads as no account and the booking still works.

An answer outside that shape, or a callable that throws, is read as "could not be read now"; it never breaks the issuer or the desk.

## Booking at the issuer (optional)

A source may also let people book a future day on an issuer (#305). It then registers four more callables, all four or none: with any one missing or not callable, the source does not book and WaitCast never shows its calendars on an issuer. `$api` stays 1, since a source without them works as before.

| Callable | Receives | Returns |
| --- | --- | --- |
| `terms( $calendar )` | the calendar id | `array{ consent: string, approval: bool }`, the consent text the person agrees to and whether the booking waits for approval; `null` when that calendar cannot be booked from an issuer (it needs a sign-in, for example) |
| `days( $calendar, $from, $to )` | the calendar id, two `Y-m-d` days | day => free places, for the days in that range that take a booking |
| `slots( $calendar, $day )` | the calendar id, a `Y-m-d` day | a list of `array{ id: string, start: string, end: string, free: int, label?: string }`, `start` and `end` as `H:i` |
| `book( $calendar, $day, $slot, $person )` | the calendar, the day, the slot id, `array{ name, email, document, consent: true }` | `array{ ref: string, status: 'confirmed'\|'pending'\|'waitlist', code: string }`, or a `WP_Error` whose message the issuer shows |

- `consent` is plain text; markup is stripped, and an empty text means the calendar is not offered.
- A day outside the range, a day with no free place and a malformed slot are left out; a slot id matches `[A-Za-z0-9_:.-]{1,40}`.
- `document` is the CPF (11 digits) or the RF (7 digits), digits only. WaitCast passes it to `book()` and nothing else: it is never stored, logged or sent back to the issuer.
- `code` is what the person keeps (the text of the booking's QR, for example), at most 500 characters.
- A `WP_Error` from `book()` keeps its message and is answered as a refusal (400). A callable that throws, or an answer out of shape, reads as "could not be done now" (503).

**WaitCast creates nothing for a booking.** It is a transport layer: the issuer carries what the person types to the source's own booking path, and the source's rules decide the days and times, the approval, the e-mails and the receipt. WaitCast keeps no booking, no calendar and no copy of what was typed, and offers the booking modes on Devices only while some source registers all four calls.

On the screen (#306), Book walks the calendar (when there are several), the day, the time, the name, the e-mail, the CPF or RF on a digits keypad (shown only as dots) and the terms, then shows the receipt with the `code` as a QR for 45 seconds. A refusal naming a field opens that step; a 409 reloads the times. The name, the e-mail and the document live in memory only and leave with the receipt, Back or the idle return.

On the issuer, a calendar is offered when a service of the device's location links it and `terms()` answers. Days run from tomorrow to 60 days ahead. Before `book()`, WaitCast asks `slots()` again, so a time taken in between is refused with 409 and the issuer asks for another. Each issuer may book at most the **Bookings per hour per issuer** of Settings → Devices and issuing, refused attempts included.

The routes, all with the device's token, answer only an issuer whose mode includes bookings:

- `GET waitcast/v1/issuer/book`: the calendars, `{ calendar, name, consent, approval }`;
- `GET waitcast/v1/issuer/book/days?calendar=`, `GET waitcast/v1/issuer/book/slots?calendar=&day=`;
- `POST waitcast/v1/issuer/book` with `calendar`, `day`, `slot`, `name`, `email`, `document`, `consent`: `{ status, code, day, start, end, label, calendar }`. A field the person must fix answers `waitcast_book_invalid` with `data.field` naming it.

## What WaitCast does with it

- **At the issuer** (`POST waitcast/v1/issuer/booking`), the code counts against the device's rate like a typed name. A booking for another day, or one that already has a ticket today (issued, called or finished), is refused. The answer is the name abbreviated, the location's active services, and the service linked to `<source>:<calendar>` when exactly one is; with none or several, the person chooses.
- **Issuing** (`POST waitcast/v1/issuer/booking/ticket`) reads the code again, so the name and the reference are always the source's. The ticket's `source` is `booking`, its `source_ref` is `<source>:<ref>`, and its account is `user`. A booking's priority ticket joins the last priority level (#503). With Site PWA, a ticket with an account gets the near, called and back-in-the-queue notices on that person's app; a walk-in ticket has no account.
- **At the desk**, finishing the ticket calls `attended( $ref )` once. Absent calls nothing at the desk, and the booking can take a ticket again the same day.
- **When the day is closed** (the daily job, for each location past its turnover), a booking whose tickets that day all ended absent or unattended, none finished, calls `absent( $ref )` once (#488). The ticket is marked as told before the call, so a source that throws, has no `absent` or is gone is never asked again. A source without `absent` keeps whatever it decides on its own for an unreported booking.
