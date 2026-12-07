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

## The three callables

| Callable | Receives | Returns |
| --- | --- | --- |
| `calendars()` | nothing | calendar id => name, offered as a service's **Booking calendar** |
| `resolve( $scanned, $now )` | the text read from the code, the moment (Unix UTC seconds) | `null` when the text is not yours; a `WP_Error` whose message the issuer shows when it is yours but cannot be used; or the booking |
| `attended( $ref )` | the booking's reference | nothing; called when the ticket born from the booking is finished |

A booking is `array{ ref: string, name: string, calendar: string, day: string, user?: int }`:

- `ref` and `calendar` match `[A-Za-z0-9_-]{1,40}`;
- `name` is the booked person's name, as plain text;
- `day` is the booking's date, `Y-m-d`, in the site's timezone;
- `user`, optional, is the booked person's WordPress account, as an integer or a string of digits (#111). An account that does not exist, or any other value, reads as no account and the booking still works.

An answer outside that shape, or a callable that throws, is read as "could not be read now"; it never breaks the issuer or the desk.

## What WaitCast does with it

- **At the issuer** (`POST waitcast/v1/issuer/booking`), the code counts against the device's rate like a typed name. A booking for another day, or one that already has a ticket today (issued, called or finished), is refused. The answer is the name abbreviated, the location's active services, and the service linked to `<source>:<calendar>` when exactly one is; with none or several, the person chooses.
- **Issuing** (`POST waitcast/v1/issuer/booking/ticket`) reads the code again, so the name and the reference are always the source's. The ticket's `source` is `booking`, its `source_ref` is `<source>:<ref>`, and its account is `user`. With Site PWA, a ticket with an account gets the near and called notices on that person's app; a walk-in ticket has no account.
- **At the desk**, finishing the ticket calls `attended( $ref )` once. Absent calls nothing, and the booking can take a ticket again the same day.
