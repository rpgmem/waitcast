---
paths:
  - "src/queue/**"
  - "src/console/**"
  - "src/follow/**"
  - "src/push/**"
  - "src/model/desks.php"
  - "src/rest/console-controller.php"
  - "src/rest/follow-controller.php"
  - "templates/console.php"
  - "templates/follow.php"
  - "assets/js/console.js"
  - "assets/js/follow.js"
  - "assets/js/qr.js"
---

# The queue, the console and following a ticket

This file holds the queue, console and follow rules; the class and function docblocks hold the mechanics (#469).

## Rules

- **`Queue\DailyJob` consolidates a past day before it deletes anything** (#78, #76, #209). It runs at 00:15 and, through `Queue\Turnover`, again just after each turnover later than midnight (#522): one single event at the next late turnover, planned again by each run, by a change to the locations and by the 00:15 run, so a day never waits for the next night. Device revocation and purge go only through `Model\Devices` (`revokeIdle()`, `purgeRevoked()`): device authentication reads through the repository's cache, so a direct write leaves a revoked token working where an object cache persists.
- **Closing a location's day early is `Queue\DayClose`** (#349); who may, what it stops and what becomes of the waiting are its docblock. Invariants a change must keep:
  - **Who:** a manager (`waitcast_manage_locations`) always; an operator only with `close_by_operators`, and with `close_desk_rule` `last` only from the last desk open today; **nobody while a desk of the location serves a ticket**.
  - **Two actors never both win:** `Locations::beginClose()` records the close by a conditional update; `settleDue()` clears `closing_at` by a conditional update before moving anything, so an Undo and a settle never both win, and each ticket moves by a conditional update of its own. The backup `waitcast_settle_close` event is one per location and leaves on deactivation and uninstall.
  - **A carried ticket** keeps its code, token and queue, goes ahead of the day's own of its type, **never ahead of a priority ticket** (#361), is carried once, and **a booking's is never carried**. Its number moves on only when the day gave it away, and `Sequences::atLeast()` keeps **codes from repeating in a day**. Reports count it on the serving day, its wait from `carried_at` (`Reports\Consolidation`).
- **A ticket's move is told through `Queue\TicketEvents`** (#487): `waitcast_ticket_changed` fires after the conditional write succeeded, never before and never for a lost one, and never with `TicketEvents::PRIVATE_COLUMNS`. A new way a ticket's status changes fires it in the same PR, and `docs/hooks.md` lists its action.
- **The estimate is `Queue\Estimate`, read live** (#11): with no trusted mean (`Estimate::MIN_SAMPLE`) it is null and the issuer shows nothing rather than guess.
- **An operator's desk is `Console\Shift`** (#20): the desk holds until the end of its location's working day, and **nothing changes desk while a ticket is served there**. Taking a desk is one conditional update (`Desks::take()`), so two operators never both get it. The estimate counts only desks opened today (`Desks::closeStale()`, #209).
- **Limited operators** (#210, #363). `Console\OperatorLocations` narrows the locations and `Console\OperatorQueues` the queues an operator may open a desk for; empty, or only deleted entries, means every one. They narrow the console only, never a manager's screens, and a holder of `waitcast_manage_locations` is never limited. A limited operator opens a desk only when every queue of `Desks::servedQueues()` is theirs, so a desk with no queue is only for one who serves every queue. `State` lists only those desks and `Shift::choose()` refuses the rest with **403** (`waitcast_desk_queues` for queues). Forwarding stays free within the location. Save operators drops an operator who no longer may serve there, `Locations::delete()` forgets the location in every account, and `LocationStructure::queueNotices()` names a queue a limit leaves unreachable or to one person.
- **A desk of a location closed by its hours is refused** (`Shift::closedUntil()`, #245, #248), never the desk an operator already holds; `OpeningHours::inWords()` is shared with the panel.
- **The console's routes are `Rest\ConsoleController`** (#20): every action at the operator's own desk, a ticket action naming its ticket, every answer the whole `Console\State`. With a desk, `State` carries its location's signal and the screen asks the route only when it moves or at `State::SIGNAL_HEARTBEAT`, and during a pause only at the heartbeat (#518). **Only the ticket being served carries a full name**; every other is abbreviated (`Privacy\Names::abbreviate()`, #204), except the Absent tab of a location whose `absent_full_names` is on (#510), so the operator can call the person out loud; the queue, the panel and the follow page never follow it. Call again writes `recalled_at` and never moves `called_at`.
- **Reclassifying is `TicketService::reclassify()`** (#514): the served ticket goes back to `issued` with another kind by one conditional update, keeping its code and `issued_at`; `called_at` is cleared, so the call it leaves counts neither in the ratio nor in the reports' wait. Once per ticket, never a booking's (`reclassifyRefusal()`, which `State` asks so the button and the server agree). **No push**: only a booking's ticket has an account. Reports count it in `reclassified` and by its real outcome.
- **The console's screen is `Console\Shortcode`** (#22) and **`Console\AppScreen`** (#66, #136, contract version 1 only), one markup. The template holds nothing about the operator, so a cached page leaks nothing. Inside the app (`AppScreen::inApp()` or `Session::APP_MARK`) End shift only releases the desk and choosing one leaves the sign-in to the app. An out-of-sight notice (#74) carries code and service, never a name.
- **A console session is `Console\Session`** (#24): it keeps its token, so the REST nonce holds. A new forced-logout plugin joins `Session::FORCED_LOGOUT` with its source cited.
- **A ticket is followed at `/waitcast/follow/#<token>`** (`Follow\Page`, `Follow\View`, `Rest\FollowController`, #38). The token travels only in the fragment and the `X-WaitCast-Ticket` header, **never in an address, a log or a `Referer`**; an unknown, malformed or old token gets the same 404, and the answer never carries a name. `Devices\Page::REWRITE_REVISION` covers the follow rule too: bump it when either rule changes. Between asks the page reads the location's `Panel\Signal` file (`FollowController::HEARTBEAT`, 5 minutes) and **stops asking once the ticket is `done`**, never on `closed`, which an absent ticket can leave (#346, #518).
- **The satisfaction survey is `Follow\Survey`** (#221, #222), off until `Settings::survey()`. One score per finished ticket of today (`INSERT IGNORE` on the unique `ticket_id`), never a name. The comment is encrypted and emptied after `Survey::COMMENT_DAYS`. `Report::scores()` / `comments()` read `waitcast_ratings` directly, gated on the reports capability. `Push\LowScore` never carries the comment.
- **The follow QR is `Follow\Qr` and `assets/js/qr.js`** (#40). The issuer clears the QR when it leaves the ticket screen; the console when a new issue starts and once the operator moves on (a call, a pause, the end of the shift or of the day, #516), only after the site took the action, so **a follow address stays on screen no longer than its ticket**.
- **A ticket tied to an account gets push notices** (`Push\Reinforcement`, #68, #346, #349). They reinforce the panel, never replace it, and **no notice carries a name**: it shows on a locked screen. "Near" is sent once, through `Tickets::markNear()`, which leaves the board version alone.
- **A device that stops answering is told to its managers** (`Push\DeviceAlert`, #162). **A push kind is declared only to its readers and to a request with no account** (cron, the follow page), as `DeviceAlert` and `LowScore` do: Site PWA's Preferences list every declared kind to everyone and sends an undeclared one.
