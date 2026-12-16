# Panel messages

Another plugin can put a short announcement on WaitCast's panels (#88): a title and an optional text that take a panel's content area for a set number of minutes. The media and the music pause, the chime plays once (nothing is spoken), and the message leaves on its own. A new message replaces the one a panel shows. WaitCast names no consumer and requires none; Free Form Certificate's date messages are the first.

The contract is two filters. Without WaitCast they return what they were given, so a consumer passes `null` and reads `null` as "WaitCast is not here"; no `function_exists()` is needed.

## Listing the panels

```php
$answer = apply_filters( 'waitcast_panel_message_panels', null );
if ( ! is_array( $answer ) || 1 !== ( $answer['api'] ?? 0 ) ) {
	return; // WaitCast is not active, or speaks a version you do not know.
}
foreach ( $answer['panels'] as $panel ) {
	// $panel = array{ id: int, label: string, location: string, location_id: int }
}
```

- **`api`** is `Messages::API_VERSION`. It is raised only for a change that breaks a consumer of the previous one; check it and stay silent on a version you do not know.
- **`panels`** are the active panels of active locations, by location and label. The list is empty when the current user may not manage WaitCast's content (`waitcast_manage_content`), so a consumer hides its choice.

## Sending

```php
$sent = apply_filters(
	'waitcast_send_panel_message',
	null,
	array(
		'panels'  => array( 3, 7 ),
		'title'   => 'The system is down',
		'body'    => 'Please wait; we will call you as soon as it is back.',
		'minutes' => 15,
		'source'  => 'ffc',
	)
);
if ( is_wp_error( $sent ) ) {
	// $sent->get_error_message() is translated and can be shown as is.
} elseif ( is_array( $sent ) ) {
	// The panel ids it went to.
}
```

- **The capability is checked inside**: without `waitcast_manage_content` the answer is a `WP_Error` (`waitcast_message_forbidden`). The consumer still checks its own capability and nonce for its own screen.
- **`title`** is required, **`body`** optional; both are reduced to plain text on one line, at most 80 and 280 characters. A panel is a public screen: send no personal data.
- **`minutes`** is 1 to 240.
- **`panels`** keeps only the ids `waitcast_panel_message_panels` would list; none left is a `WP_Error` (`waitcast_message_panels`).
- **`source`** matches `[a-z0-9_]{1,20}` and is kept with the message; anything else is stored as `waitcast`.

Send-now only: a consumer that wants a message at a later time schedules its own event and sends then.

## What a panel does

The panel's board carries the message with the seconds it has left. Sending or ending one moves that panel's change file, which the panel reads every 2 seconds, so it shows the message within those seconds and takes it off on its own clock. In layout B a call takes the content area for its seconds and the message returns after it.
