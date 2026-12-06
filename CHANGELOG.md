# Changelog

All notable changes to **WaitCast** are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Added

- **The plugin's skeleton, tooling and CI** (#2). The main file with its inline autoloader, the guard tests the sibling plugins run (version, floors, licence, autoloader, suppressions, uninstall, translations) and the gates: PHPUnit on PHP 8.3 and 8.4 and on the WordPress floor, PHPStan, PHPCS, ESLint, Stylelint, Vitest and CodeQL.
- **Updates from GitHub Releases** (#2). Tagging a version builds the zip and publishes the release; WordPress offers it on Dashboard → Updates, checks its SHA-256 before installing, and "View details" shows the offered release's readme, in pt_BR where the administrator reads it.
- **The tables and the configuration's repositories** (#4). Locations with their opening hours and closures, queues, services and desks, every value checked before it is written and every read cached; the tables are created on activation, caught up after an update and dropped on uninstall.
- **Issuing and calling tickets** (#4). One service issues every ticket (inside the opening hours, numbered per location and day, the name encrypted with `WAITCAST_ENCRYPTION_KEY`) and calls, finishes, marks absent and forwards it; two desks never take the same ticket.
- **The daily job** (#4). After midnight, a past day's leftover tickets become unattended, each past day is consolidated per location and service (counts, wait and service seconds, no names), and tickets older than 30 days are deleted.
- **Pairing the issuer and the panel** (#8). A manager creates an 8-character code, valid 10 minutes and once; the device claims it and receives a token that rotates daily and stops working when the device is revoked. Wrong codes lock the address out for an hour; no code or token is stored in clear.
- **Device health** (#8). A device's "last seen" time is written once per interval (a setting from 60 seconds to an hour), and the device list shows it online while seen within twice that. A device reports its version, voice, fullscreen and media cache, and the list warns of what a manager can fix. No address or user agent is kept.
- **The issuer's API** (#11). A paired issuer reads its location, whether it issues now and its next opening, and each active service with the people ahead and the estimated wait; it issues a ticket under a full name, at most a set number per minute (1 to 60, default 6).
- **The device page** (#13). An issuer or a panel opens `/waitcast/device/`, pairs with a code typed on its own keyboard or carried in the address, and keeps its token; with Site PWA it also keeps the screen on and goes fullscreen.
- **The issuer kiosk** (#16). A paired issuer asks how the person will be served, the service with its estimated wait, and the full name on an on-screen keyboard with accents and Ç, then shows the ticket and returns to the start; a closed location shows its next opening.
- **Settings → WaitCast** (#15). The device health interval and the issue rate get a screen, and an encryption key card says whether the plugin's own key or the salt is in use, suggests a key made in the browser and lists the rotation steps; names kept under the salt still open after an own key is defined.
- **Operator and Manager roles** (#20). "WaitCast - Operator" calls tickets and nothing else; "WaitCast - Manager" also pairs devices. Administrators hold every WaitCast capability without either role; uninstall removes both.
- **The console's API** (#20). A signed-in operator chooses a desk for the rest of the day, pauses and resumes it, and calls, calls again, finishes, marks absent, forwards and issues tickets at that desk only; the ticket shows priority and the name abbreviated ("Maria S. O.").
- **The operator's console** (#22). `[waitcast_console]` puts it on any page: choose the desk, switch it on or off, call the next ticket, call again, finish, forward, mark absent and issue, beside the queue with its waits and the day's figures. A visitor is sent to sign in; it refreshes every 10 seconds.
- **A console session lasts the shift** (#24). Choosing a desk makes the operator's session end at 23:59 in the site's timezone, shown in the console's header, and All-In-One Security's forced logout skips it until then; End shift still signs out.
- **What a panel is told** (#26). A paired panel polls `waitcast/v1/panel` for the call, the previous ticket, the next ones and how many more wait, and gets a 304 while nothing changed. Each panel keeps its layout, orientation, contrast-checked colours, next count and name setting; names are off unless Settings → WaitCast or the panel turns them on.
- **The panel's screen** (#28). A paired panel draws the call, the previous ticket and the next ones in one of four layouts, landscape or portrait, asking every 2 s and showing "No connection — tell the operator" when the site stops answering. Layout B gives a new call the whole screen; more layouts join as template files through `waitcast_panel_layouts`.
- **The panel's voice** (#30). A new call plays a chime, then is spoken by the device's own voice through Site PWA ("Ticket A023, Desk 2"), repeated up to twice where the panel says so; a device with no voice still chimes, and its health warns. Sound blocked after a restart shows "Tap to turn on the sound".
