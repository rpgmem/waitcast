---
paths:
  - "src/devices/**"
  - "src/issuer/**"
  - "src/bookings/**"
  - "src/rest/devices-controller.php"
  - "src/rest/issuer-controller.php"
  - "templates/device.php"
  - "templates/issuer.php"
  - "assets/js/device.js"
  - "assets/js/issuer.js"
  - "docs/bookings.md"
---

# Devices and the issuer

This file holds the devices and issuer rules; the class and function docblocks hold the mechanics (#469).

## Rules

- **A device (issuer or panel) has no account; its token is its identity** (`Devices\Pairing`, `Devices\DeviceAuth`, #8). Every device route reads it through `DevicesController::device()` and answers through `withNext()`. A replaced token is accepted for `DeviceAuth::GRACE` and only refused afterwards, never a reason to revoke. A token change is a conditional update (`Devices::offer()`, `promote()`). No per-request signature, by decision: reconsider it if a device ever records Free Form Certificate attendance.
- **A device follows the site's clock** (#266, `X-WaitCast-Time`). A time of day, a date or a countdown on a device reads `WaitCast.device.now()`, never `Date.now()`, which stays only for elapsed times. A panel off by more than `DeviceHealth::CLOCK_TOLERANCE` raises `clock_off` on Devices.
- **A device's health is written by interval, never per request** (`Devices\DeviceHealth`, `Devices::seen()`, `Settings::seenInterval()`, #8). A new requirement of a device gets a field typed by `DeviceHealth::clean()` and a warning. No address or user agent is stored.
- **The issuer's rules live in `Issuer\Issuer`, not in `TicketService`** (#11). Its rate counts refused attempts too. `Rest\IssuerController` answers only a device of the issuer kind.
- **The device page is `/waitcast/device/`, a document of its own** (`Devices\Page`, `templates/device.php`, `assets/js/device.js`, #13): no `wp_head()`, never cached, holds no data (the token lives in the browser). Bump `Page::REWRITE_REVISION` when the rule changes: an update from GitHub runs no activation hook. Site PWA is optional (`Page::SITE_PWA_API`).
- **The device page is an installable app of its own** (#279): `Page::manifest()` is linked from this page only and scoped to it, because Chrome lets an installed desktop app play sound without a tap and Site PWA's scope does not reach this address.
- **A device reloads into a newer page only at the app's quiet moments** (#278, `Page::revision()`, `X-WaitCast-Revision`, `device.js` `update()`). When is the app's: `panel.js` `renew()`; `issuer.js` at its start (the sector or type step, with nothing chosen) or closed step.
- **An issuer's purpose is `Issuer\Purpose`, above `Issuer\Mode`** (#376). Every queue route checks `Purpose::refusesQueue()` (403, never 401) before its mode. A row that depends on a select names it in `data-wc-shown-by` and its values in `data-wc-shown-for` (`assets/js/admin-toggle.js`).
- **The issuer reads its location's `Panel\Signal`** (#520): the state carries the signal and `changes_at`, the moment issuing turns on or off (`OpeningHours::issuingUntil()`, `nextOpening()`), which no write marks; the screen asks the route when the file moves, at `Issuer::SIGNAL_HEARTBEAT` or at `changes_at`. **What the issuer state reads must mark the signal**: a device's settings, location and revocation mark in `Devices::update()` (`Devices::SIGNALLED`), never its health, contact or token, which a device writes every few minutes; a new option the state reads joins `Signal::EVERY_LOCATION` or marks on its own.
- **The issuer app is `assets/js/issuer.js`** (`templates/issuer.php`, #16, #60). The name is checked against `Issuer::NAME_PATTERN` before it is posted and leaves the screen the moment the ticket is out; a booking's code and booked name live in memory only and leave with the ticket, Back or the idle return. A camera scan goes through `SitePwa.scan()` only where `supports( 'scan' )` holds.
- **Bookings are a source of tickets through an action** (`Bookings\Sources`, #56, `docs/bookings.md`). WaitCast names no producer; a source that throws or answers out of shape reads as "could not be read now" and never breaks the issuer or the desk. A service's `booking_calendar` is saved only from what a source lists or the link already stored. The issuer reads the code again before issuing, so the name and `source_ref` are the source's; a booking with a ticket issued, called or finished today is used, an absent one is not. `TicketService::finish()` tells the source once; the daily job tells its optional `absent` once per booking and day none of whose tickets was finished (`Tickets::unreportedNoShows()`, `noshow_sent`, #488).
- **A source may also book** (#305, `Bookings\Booker`, `Issuer\Booking` behind `Issuer\Mode`): all four calls or none (`Sources::bookingCalls()`), and a throw or malformed answer is `Booker::failed()`. The CPF or RF passes to `book()` as digits and is never stored, logged or answered.
- **The issuer's sector step is decided by the server** (`Issuer::sectors()`, #585): `sectors` is null unless the location is coded per sector and more than one queue has an active service; a closed queue stays in it, greyed. In `issuer.js` the start is `sector` when the state has sectors, `go( 'type' )` still means "the start", and a step that keeps the sector passes `keepSector`.
- **An issuer prints through the tablet, never through the site** (`Issuer\Printing`, #599). The site keeps only `print`, `print_connection` and `print_width` in the device's settings, off by default, and the location's `paper_header` (`Issuer\PaperHeader`, 3 lines × 32 characters, empty prints the name). The printer panel opens only with a setup code made on Devices: six digits, a keyed hash in the settings, spent once, `CODE_TTL`, `MAX_TRIES`; every change to it is a compare-and-swap (`Devices::swapSettings()`, byte for byte), and making it marks the signal so the issuer asks for it. A printer is a warning only out of paper or `disconnected`, which the issuer reports only after one was connected there. The panel is `assets/js/issuer-printer.js`, fed by the `waitcast:issuer-state` event `issuer.js` dispatches; the paper is `assets/js/escpos.js`, a pure byte builder (CP860, or CP850 by the device's `print_codepage`) that Vitest checks byte for byte, so no test needs a printer. The connection is `assets/js/printer-link.js`: WebUSB (printer class, bulk OUT) or Web Bluetooth (the known printer services, 20-byte writes), one printer at a time, reopened without a tap from `getDevices()` by the kind kept in `localStorage`, and the paper asked with DLE EOT 4; a write that fails loses the printer. No site route carries the bytes.
