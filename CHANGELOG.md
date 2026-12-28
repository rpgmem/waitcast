# Changelog

All notable changes to **WaitCast** are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Added

- **A volume of its own for the streams and embedded videos** (#1015). YouTube, Vimeo and HLS play at the new **Streams and embedded videos volume** on the Sound card (15–80%, 45% by default, under the same chime cap as the content): their audio escapes the site's loudness gain, and YouTube plays about 4 dB above the site's files.
- **Each panel can have volumes of its own** (#1019). A Volumes card on the panel's screen sets its chime, content and streams volumes in percent; an empty field follows the Sound card, the same bounds and the 20-point gap below the chime apply, and a change reaches the panel within seconds.
- **A panel's volumes are drawn as the Sound card** (#1021). Each is a slider with its value, the cap that follows the chime and a toggle to follow the site; Test plays the chime or the content on that panel.

### Changed

- **The issuer's step bookkeeping is tested** (#802). What a step clears (the choice, the sector, the countdown, the receipt's code, the error lines), what the chip names, the level cards, a ticket's colour without its ink and the camera on an older device library are each seen to fail under a mutation.
- **The issuer's booking reads and booking steps are tested** (#802). A read refused off its screen or while another is out, a booking read after the person left, every answer the site can give, the booking's header, lists and what it forgets are each seen to fail under a mutation.
- **The issuer's month grid, keypads and lookup are tested** (#802). The earliest month whatever the order, the week's heads, each open day's label, today off the browser clock, the e-mail and CPF or RF keys and their limits, one lookup at a time and a queue issuer that keeps an access setting are each seen to fail under a mutation.
- **The issuer's entry lookup and photo step are tested** (#802). The CPF or RF lookup and its late or refused answers, the found visitor's photo, an empty optional field, a camera that opens late or without a picture, the 2D canvas and what each step answers are each seen to fail under a mutation.
- **The issuer's sends, receipt and state are tested** (#802). One entry or booking at a time, a refusal that names a field, a late answer, the countdowns, the receipt's wording, the services and sectors lists, what a new state closes or keeps, the kept closed state and the site's errors are each seen to fail under a mutation.
- **The issuer's ticket screen, keys and start are tested** (#802). The reload check while nobody is busy, the dead keys, the issued ticket and its event, a ticket with an entry, the physical keyboard, the booking field's focus, a second start and the page starting on its own are each seen to fail under a mutation.
- **The panel's content kinds, downloads and audio routing are tested** (#802). What each kind takes, sizes and plays live, the type and length checks, the limit, the cache names, what the cache keeps, the makeup gain, the dots and silence of each kind on the stage, and the route of a video's sound are each seen to fail under a mutation.
- **The panel's sequence steps and the turns of more-often items are tested** (#802). The step a stopped sequence names, what a play counts, the addresses revoked, the media state said once, a browser without events, a panels-only countdown, a more-often item's dot and its posts in turn are each seen to fail under a mutation.
- **The panel's screen key, a whole video's room, subtitles, captions and the board's numbers are tested** (#802). What keeps an item on screen or draws it again, the room above or beside a video and the blurred copy past BLUR_MATCH, the subtitles' end and box, a middle caption and the figures the board sends are each seen to fail under a mutation.
- **How the panel starts a video is tested** (#802). A sync member joining before, during or after an opening card, the card's timer, a voiced video held by a call, the drawn frame's canvas and every refused or promise-less play are each seen to fail under a mutation.
- **The panel's sound test, a call's release, a message's pause and the page's events are tested** (#802). The reference tone's level and wiring, the sampled track, a release with no call, a second call, the stage's size, a PDF of two pages, starting and stopping, and every page event before and after the player are each seen to fail under a mutation.
- **The panel's sync group, a video drawn and drawn again, and its online videos' turns are tested** (#802). Items outside their hours, a group with nothing ready, the card's time in a slot, a lone video coming again, a new video's attributes and a playlist's turns are each seen to fail under a mutation.
- **The panel's controller is tested where mutation found it unchecked** (#802). The call queue and its rest, alerts held behind a message, the loading screen, answers the site gives, the notice screen and the page's events before the panel starts are each seen to fail under a mutation.
- **The operator's console is tested where mutation found it unchecked** (#802). The requests and their pages, the alert's notes, the work screen drawn from each answer, the Return and reclassify holds, the tabs, every action's route and the page's own start are each seen to fail under a mutation.
- **The content screen is tested where mutation found it unchecked** (#802). The helpers and lists, an item's rules form, the pickers, captures, adds and moves, the posts, drafts and menu, the copy to other locations, the play orders and the start.
- **The panel's voice is tested where mutation found it unchecked** (#802). The chime and wake tones as drawn, the chime file's fetch, decoding and fallbacks, the tap, a call cut mid-sentence, the emergency's intervals and the sound tests.
- **The follow page is tested where mutation found it unchecked** (#802). The survey and the alert as a phone taps them, their headers and locked buttons, the token's edges, the tiers, the vibration, the page going gone or stale, and one timer at a time.
- **The device page is tested where mutation found it unchecked** (#802). Its browser boot, the stored key names, the site clock's sampling, the request's defaults, pairing and its messages, the boot's retry reasons, Site PWA's voice and kiosk, and the reload guard at its edge.
- **The issuer's printer panel is tested where mutation found it unchecked** (#802). Its browser boot, the paper's empty fields, the code and printer steps, the idle minute each action re-arms, the hold, setup codes at the clock's edge, the connect buttons, the bridge's list and search, and a test answered without a device.
- **The loudness measurement is tested where mutation found it unchecked** (#802). The K-weighting against BS.1770's published coefficients, both gates, the block step, the true peak against brute-force oversampling, the stored-value ranges, the makeup rendered through the compressor, and the browser boot.
- **The panel's stream player is tested where mutation found it unchecked** (#802). The http origin, a turn only on a playlist, the first video and the playlist's size before aiming, each video's time across moves, early ends, play and restart, the kicks of a stopped player, the timers it drops, the HLS element and play promise, and the browser boot.
- **The panel's music is tested where mutation found it unchecked** (#802). Loading the next track ahead, the crossfade and what it lets go, a loaded track dropped from the list, late or stale files, the shuffle's round across both orders, whether a volume can be set, the touch asked again, and the browser boot.
- The panel's queue fits its screen whatever waits (#1030): between calls the block says how many people wait, Previous and Next sit side by side in layout A, the next tickets show as many as fit and end in "…", every code shrinks to its box, and the call keeps the block's size in every layout.

### Fixed

- **A volume change reaches a running panel, and a YouTube or Vimeo video follows its volume** (#1015). The board carries the chime, content and streams volumes, so a panel applies a change within seconds, without reloading; an embedded player was unmuted at its maximum whatever the setting.
- **The private media modal's test no longer depends on the order the suite runs in** (#1028). It starts from an empty asset queue, so a test that enqueued the modal for an administrator before it no longer makes it pass for the wrong reason or fail.


## [1.12.0] (2026-12-28) — `56770f9`

### Added

- **The median and the p90 wait in the reports** (#740). Each day now keeps its waits in fixed bands, which add up across days and services, so a period of any length shows the wait half and nine in ten people stayed within. Days counted before the bands show the mean alone.
- **A reason when forwarding a ticket** (#741). A closed list under **Console settings** → **Forward reasons**, empty by default; the operator may pick one on Forward, the next desk sees it with the ticket, and Reports → **Forwards by reason** counts them. No free text, so no personal data.
- **Copy a location through a file** (#742). **Export** on the locations list writes a location's settings, hours, closed days ahead, queues, services and desks to a JSON file; **Import a location** previews it and creates a new location from it. No tickets, devices or personal data travel; booking calendars are linked again by hand. The panels' content travels too, as far as it works on another site: items made of a Media Library file, a chosen post or an agenda are named in the preview and left out.
- **Overview marks a queue near or past its wait target** (#745). Under **Now at**, a queue's longest wait turns amber once a ticket waited 80% of its service's target (or the general one) and red past it, saying how many in words; **Needs a look** lists the queues past it.
- **Notifications from the follow page** (#746). Where Site PWA's push is open to everyone, a waiting ticket's page offers **Notify me**: one notification when a few tickets are ahead (3 by default, set on the location's Call order tab) and one when it is called, each once, with the code and the desk, never a name. The subscription is deleted with the ticket. Needs Site PWA's `site_pwa_push_subscriber` (site-pwa#375).
- **Panel themes, and a layout's own look and parts** (#777). **Theme**, on a panel's **Configure**, picks a set of fonts, corners and spacing; another plugin adds themes through `waitcast_panel_themes`, and the accent and background still win. A layout may bring its own stylesheet and its own partials and cards beside its file.
- **Install the device app from the pairing screen** (#792). In Chrome or Edge 158 or later on a computer, **Install the app** installs the device page as the WaitCast app, which plays sound without a tap, through `navigator.install()`. Elsewhere nothing changes.
- **The CPF or RF is shaped and checked on the screen** (#795). The console's entry form and the Access records search write it as `000.000.000-00` or `000.000-0` while it is typed; the console and the issuer refuse a CPF whose check digits do not match before sending, by the site's own rule, which still checks it again.
- **Move a device, and choose an issuer's queues** (#799, #801). An issuer's or a panel's **Configure** gains **Location**: the device moves at its next request, keeping its key, with its queue choice cleared and a panel out of its sync group. An issuer chooses its queues in two columns; none means every queue, and the site refuses the others. A panel's queues use the same two columns.

### Changed

- **An RF must carry a matching check digit** (#797). The site, the console and the issuer refuse an RF whose seventh digit is not the one its first six imply, Free Form Certificate's rule, as a CPF's check digits already were. A visitor recorded under a mistyped RF is found again only by the corrected one.
- **The vendored libraries are listed in the main plugin file, and hls.js is 1.7.5** (#805, #806). `waitcast.php` declares each bundle's version, upstream and licence, as Free Form Certificate does; the panel's HLS player moves from hls.js 1.7.4 to 1.7.5.
- **The QR encoder ships minified** (#804). qrcodegen publishes TypeScript only, so `libs/js/qrcodegen-1.8.0.min.js` is the compiled file run through terser: 12 KB instead of 45 KB, the same bytes as Free Form Certificate's copy.
- **The hls.js light build is named for what it is** (#810): `libs/js/hls-light-1.7.5.min.js`, the same bytes, since it is npm's minified build.
- **A panel's logo, weather, clock and state share one line** (#816). The logo, or the site's name (in up to two lines), keeps a share of the row and the rest takes what is left; the clock shows the time alone, on the 24-hour clock, the high and low sit beside the temperature, and whichever side needs more than it has shrinks to fit rather than wrap or run off the screen.

### Fixed

- **A ticket code past three digits fits its box** (#759). A day's number goes on past 999, so a code with its sector (`RH 1000`) or a service prefix (`PC1006`) overflowed the call on a portrait panel in layout B, the next tickets of layout A, and wrapped on the follow page. A code now shrinks to its box only when it would not fit, and keeps its size everywhere else.
- **The weekly Infection run reaches its report again** (#802). Ghostscript's complaint about a deliberately damaged PDF reached STDERR, where Infection stops its initial run; the mutation workflow now sends the tests' child processes' STDERR to a file of the report.
- **An accented capture notice saves within its length** (#918). Device settings store an accent as itself instead of a `\u00e9` escape, through one `Devices::encodeSettings()`, so a 400-character notice in Portuguese no longer runs past the settings' 2000-character limit and fails as "The value of settings is not valid".

## [1.11.0] (2026-12-24) — `d8c1df9`

### Added

- **An issuer chooses how large its printed QR code is** (#719). **QR code size** on the issuer's Printing section prints Large, Medium or Small (6, 5 or 4 dots a module), as an image or through the printer's own code; an issuer never saved prints as before.

- **A printed ticket says how to follow it and where the panel is** (#721). Two lines under the QR code, each set per location on its General tab: one about the QR code, printed only under one, and one about the panel. Left empty, each prints its default; they replace the fixed advice line.

- **An online video's YouTube address is checked as it is pasted, and YouTube playlists play** (#728, #734). The editor asks YouTube's player, as a panel does, whether it plays, a playlist's size, or why not; a playlist ends with its last video, a player that stops on its own is told to play again, and a Mix is refused.

- **A YouTube playlist plays whole or one video a turn** (#732). **Each turn plays** picks every video to the last or the one after the video the panel played last, kept per panel; the item's seconds now count for each video, and the playlist starts again from the first after the last.

### Changed

- **Contributors find the conventions and two more guards hold them** (#723). `CONTRIBUTING.md` and a Code of Conduct, a dependency review on every pull request, and two guards from Free Form Certificate: no Portuguese comment or source string, and every credential literal in tests and CI starts with `fake-`.

- **Agent sessions follow the PR workflow from skills** (#725). The `ship`, `steward` and `i18n-string` skills and the `code-search`, `mechanical-edit` and `pre-push-check` agents, adapted from Free Form Certificate; `CLAUDE.md` names each, and a guard holds them to their declared names and models.

### Fixed

- **The test paper's QR code is as large as a real ticket's** (#719). Its filler text was all capitals, which the encoder packs denser than a follow address, so the test printed a smaller code than the tickets would.

- **A headlines ticker stays on screen under a post's card or a link card** (#730). It stepped aside for them mid-pass, even set to **Every item**; it now runs under them like under any other item, and **Some kinds** offers posts and link cards.

## [1.10.0] (2026-12-21) — `8a0dae9`

### Added

- **A fresh install is activated, compared and uninstalled against a real database** (#625). A new Fresh install job activates WaitCast into an empty MariaDB, replays its tables through `dbDelta()`, seeds the site, deletes the plugin and fails on any table, option, transient, role, meta row, event or folder left behind.
- **The browser smoke checks accessibility** (#627). axe-core runs on every screen the smoke stops at, and a serious or critical finding fails it unless a listed exception gives its reason. The issuer's prompts and ticket line and the follow page's Your ticket became headings, drawn as before.
- **The contract with Free Form Certificate is checked with both plugins running** (rpgmem/ffcertificate#3290). `ffc-integration.yml` runs Free Form Certificate's `develop` beside this plugin through that repository's check script, and checks the icon copy against its registry.
- **The headlines ticker reads up to five RSS or Atom feeds, alone or beside the site's posts** (#648). The site reads them every 30 to 240 minutes and keeps the headlines, so a panel never reaches the feeds; each headline can show its source and how long ago it was published, and a failing feed keeps its headlines and shows in Needs a look.
- **The site keeps what each panel showed, per day** (#649). A panel's health report may carry the day's running totals per item, post, message or notice; `Reports\Plays` keeps them by the greater value, takes a late day for 7 days and deletes it with the other figures after 366 days.
- **Panels count what they show** (#649). `panel-plays.js` keeps the day's plays and screen time per item, post, track and ticker, and the first and last time of each message and notice, in the browser until the site takes them with the health report; each kind's way of counting comes from the manifest.
- **Reports show what the panels showed** (#649). Reports gains Plays by content and Plays by content and panel, with their CSV: each item, post, message and emergency notice with its panels, plays, time on screen and first and last time, over closed days only; the screen shows 15 rows a page, under one shared pager with Tickets and Access records.
- **A PDF in the Media Library becomes its pages, played in a row** (#650). Saving a PDF item draws each page, 20 at most, as a 1920 px JPEG kept as a hidden image of the PDF; a changed file is drawn again in the background, and the pages go panels only and are deleted with their PDF. It needs Imagick with Ghostscript allowed to read PDF.
- **A panel plays a PDF's pages in a row, under one dot** (#650). Each page shows for the item's seconds, a corner says "2 / 4", and the run counts as one play; a shuffled or more-often list never splits it.
- **The content screen adds a PDF and shows its pages** (#650). **Images, videos or PDFs** takes a PDF; its rules show each page numbered, its fit and how long the whole PDF stays, the list shows that total, and a server that cannot convert says so under the list.
- **Panels can join a sync group** (#651). A group's members share one screen list, the items every member plays, and read the status of all their queues together, so their rules decide alike; in sync only the first member plays a video's sound. Each member finds its slot from the site's clock, so one that starts late or ends a call joins the others, and a video is kept within half a second. Groups are made under Devices → Sync groups; the Devices list shows each panel's place, and Content warns about an item marked on only part of a group.
- **The site knows online videos: YouTube, Vimeo and HLS streams** (#652). A new content kind takes a video's or a live stream's address and says whether it ends with the video or after its seconds; a panel gets the provider's muted player, never its script. An HLS address is asked for once on save, and a stream on the school's network is saved without it; Web page now refuses a video's address.
- **Panels play online videos** (#652). A YouTube or Vimeo player is driven over `postMessage` alone and an HLS stream plays natively or through hls.js 1.7.4, shipped in `libs/js/` and loaded only when needed. It takes the item's sound once it plays, ends with the video or at the item's time, and one that will not play is skipped and reported on Devices.
- **The content screen adds online videos** (#652). **Add → Online video** takes a YouTube, Vimeo or HLS address; its rules set the address, whether it ends with the video or after its seconds, and its sound, and a web page saved earlier with a video's address says to add it again as an online video.
- **The browser smoke plays an online video** (#652). The workflow makes a short HLS stream under the test site, and a panel must play it natively and, on a browser without native HLS, through hls.js loaded from the site.
- **A headlines ticker can be kept to some kinds or items, alternate with other tickers and order its sources** (#675). The site stores and checks where a ticker runs, how many passes it stays visible and out, and whether its titles go by date, alternate between sources or one source at a time; deleting an item takes it off its tickers, and one left with none shows in Needs a look.
- **Panels run each ticker where it is kept and take turns between tickers** (#675). The strip runs only the tickers kept to the item, or the kind of item, on the stage; one that alternates stays for its passes visible and waits its passes out while the next one runs, and the strip changes ticker or headlines only when a pass ends.
- **The content screen sets where a ticker runs, whether it takes turns and how it orders its sources** (#675). A ticker's form offers Shows under (every item, some kinds, some items), Take turns with other tickers with its passes, and Order of the headlines; the documentation explains each.

### Changed

- **A location's operators and who serves each queue are chosen in two columns** (#621). Available on the left, chosen on the right, with arrows, a double click or Enter and a filter per column; managers and administrators show fixed and locked on every queue. What is stored is unchanged.
- **The functional tests hold at any day and hour** (#624). Eleven tests that read the real clock failed in the first two minutes or the last seconds of a day; they now move the site's offset to about noon (`SiteClockAtNoon`), and a probe of the whole suite under a faked clock at each day, turnover and DST boundary found no other.
- **Mutation testing runs weekly as an alarm** (#626). `mutation.yml` runs Infection over the functional suite and Stryker over `assets/js` on Saturday mornings and on demand, never on a pull request, and opens an issue with each score and the files with the most surviving mutants; no threshold fails it.
- **The testes deploy checks the Free Form Certificate contract** (#642). After the smoke, that plugin's `waitcast-integration-check.php` runs `--read-only` on the testes site; it writes nothing, says SKIPPED without Free Form Certificate, and a timeout only warns.
- **The readme presents WaitCast as digital signage first** (#646). Both readmes and the README open with what a panel plays, when, its limits and what it does not do, with service tickets as an addition; new pictures and animations come from `signage.php` and `capture.mjs` on invented data.
- **Each kind of content item is declared once** (#655). `Content\Kinds` says where a kind's content comes from, which list of the panel's day it joins and what it accepts; the model, the schedule and the routes ask it instead of comparing names, and a guard refuses a new comparison. Nothing a manager or a panel sees changed.
- **The panel's player asks each kind what it is** (#655). A `KINDS` map in `panel-content.js` says which file a kind downloads, whether its sound plays, whether it shows live or as a card, and the guard refuses a new comparison on a kind's name there too. Nothing a panel shows changed.
- **The content screen asks each kind what it takes** (#655). `ContentPage::kinds()` hands the script each kind's list and shared fields from the same registry, the form marks a shared field with `data-wc-can`, and a kind's own fields sit in one table; the guard covers this script too.
- **Report figures and survey scores are kept for 366 days** (#656). The daily job deletes, in batches, the days of the five figure and score tables older than the report screen can read; `Report::MAX_DAYS` reads the same constant, so the two cannot drift.
- **The panel, content player, issuer, console and follow page read the change signal through one loop** (#687). The server answers through `Signal::respond()` and the scripts share `WaitCast.signal`, so each heartbeat is one constant, counted from the last ask, and a read that cannot be aborted still gives up.
- **A device's failure counters of the last hour are one table** (#688). `DeviceHealth::counters()` feeds the report, the warnings, Devices' text and the panel's diagnostic card, and `WaitCast.lastHour()` keeps each count on the device, sending 0 after a quiet hour.
- **A refusal's status says what refused it** (#691). Every error the plugin builds names its status: a record that no longer exists answers 404, a conflict with the queue's state 409, a failed write 500, where a controller used to give its own default. One `Rest\Errors::withStatus()` replaces two copies, and a guard refuses an error without a status.
- **A colour is checked and inked in one place** (#693). `WaitCast\Color` and `WaitCast.color` replace four copies of the hex check on each side and the admin preview's copy of the ink rule, and a test holds the two to the same answers. A short `#rgb` reads as its `#rrggbb`, so an agenda audience's colour reaches the panel in the same shape as every other.

### Fixed

- **Deleting the plugin takes its roles off their members** (#625). `remove_role()` left each operator's account naming a role that no longer existed; the uninstaller now removes the membership first.
- **The functional tests hold in any order** (#634). The survey test resets the shared script registry before it reads the follow page's data, and the queue-card test looks for the manager only in the field that posts operators, where a queue or desk id equal to the manager's matched by chance.
- **The settings screen test holds after the panel's voice test** (#643). It starts from an empty script registry, because WordPress keeps the first registration of a handle and the panel registers `waitcast-panel-voice` with the panel as a dependency.
- **The admin's texts from the REST routes follow the administrator's language** (#654). Every admin script asks `waitcast/v1` with `_locale=user` and a JSON `Accept`, so an item's title or a feed's status no longer reads in the site's language beside a translated screen.
- **A panel no longer names a paused track while a video or an online video plays its own sound** (#677). The "Now playing" region hides while an item takes the sound and comes back with the music; a call, which only holds the music for the voice, keeps it.
- **A revoked panel's configuration can no longer be read or saved** (#681). The Panel settings save and `GET` / `PUT devices/{id}/panel` checked only the kind; every check of an active device of a kind now goes through `Devices::active()`.
- **"Tomorrow" in a location's next opening is the next calendar date** (#682). It was the date a day of seconds later, so near midnight on the days the clocks change it named tomorrow by its weekday.
- **↑ / ↓ on the content screen can no longer undo a move** (#683). The row moves at once and keeps focus, the list is busy until the site answers, and a refused move is put back, as the locations' lists already did.
- **An issuer that cannot reach the site now warns on Devices** (#688). It counted its failed asks without reporting them; it now sends them and the site's errors like a panel, and a panel's diagnostic card shows its online videos that did not play.
- **A translation that reorders its placeholders reads right on every screen** (#689). Six scripts filled `%s` and `%d` their own way, some only the first or only `%s`; all go through `WaitCast.format()` now, with PHP's `sprintf()` rules, and a guard refuses a placeholder filled by hand.
- **Every admin screen shows the site's reason when it refuses a request** (#690). Moving a location's list, testing a panel's sound and searching for a weather place showed only a generic failure; all nine admin requests go through one `WaitCast.adminRest`, and a guard refuses a script that calls `fetch()` itself.
- **The issuer's clock, a carried ticket's follow page and the panel's diagnostic card follow the site's clock** (#707). They read the tablet's or the phone's, so a device off by minutes showed the wrong time or asked again at the wrong moment; a guard refuses a script that reads the time of day from the device.
- **A booking's no-show is told to its source once, even when two daily runs overlap** (#709). Marking it reported is now the claim that decides who tells the source; a guard holds every once-mark (`near_sent`, `noshow_sent`) to that shape.
- **A device alert reaches the managers once, even when two checks overlap** (#710). Only one run of the device check works in a four-minute window, counted in one statement like the attempt limits.

### Security

- **An attempt limit can no longer be passed by sending requests at once** (#703). The issue, booking, visitor-lookup and pairing limits read a count, added one and wrote it back, so parallel requests passed together; `Security\RateWindow` now counts in one statement, and a guard refuses a transient that counts.

## [1.9.0] (2026-12-19) — `ce4211b`

### Added

- **Each panel says where to take a ticket** (#560). Texts when nobody waits, in a panel's Configure, replaces Take a ticket and at the issuer nearby to be served on that panel; an empty field keeps the standard text, and Apply to other panels copies them.
- **Each sector numbers its tickets under its own code** (#569). A queue has a sector code (RH, FIN), suggested from its name; under Ticket code Per sector, the default for a new location, each queue counts from 001 and the code shows only where sectors meet or once forwarded. The voice never says it.
- **A WaitCast Administrator role manages and audits** (#571). WaitCast - Administrator holds every Manager capability plus reading Access records and creating accounts from them; site administrators now receive both too, through the same filter, so nothing is written onto WordPress's roles.
- **WaitCast → Tickets downloads a day and shows its durations** (#573). Wait and service time join the list; Download CSV takes the whole filtered day with names, for whoever may audit, and each download is written to Free Form Certificate's activity log without the name.
- **A queue may keep hours of its own** (#577). Each queue card gains Hours and end of day: own weekly hours, what becomes of its leftovers, and whether it takes tickets forwarded after closing, for its next day. A location is open while any queue is; the issuer hides a closed queue's services.
- **A queue's day can close on its own** (#579). Close the queue's day ends one queue's issuing and calling early, with Undo for 15 seconds; managers also close it, and the location's day, from the location's Now card. A desk left with no open queue is released, and its operator is told why.
- **A location may call its queues Sector, Department or Area** (#583). What this location calls its queues, on the Queues and services tab, renames that location's tabs, its panels' and issuers' settings and the console's close the day; the waiting line, reports and shared screens keep Queue.
- **The issuer asks for the sector first** (#585). A location coded per sector with more than one queue offering services starts at its sectors, each with where it is, its services and the shortest wait; a closed one is greyed with its next opening, and a one-service sector skips the service step. Queues gain **Where it is**.
- **A panel of several queues says where each sector is, and the voice names it** (#589). The call shows the queue's Where it is beside a pin (Where it is, on by default), never spoken; the voice says the sector's name first, or where `{{sector}}` stands. Service name is a new switch: off for a new panel, kept on for the panels that existed.
- **An issuer can be set to print its tickets** (#599). Devices → an issuer → Printing turns it on, with the connection and the paper width, and makes a one-time code that opens the printer panel on the tablet; a location's General tab sets the paper header. Devices names the printer, and warns only when it is out of paper or lost. On the tablet, holding the logo for five seconds or a new code opens the printer panel, which takes the code on its own keypad.
- **The issuer connects its printer and prints each ticket** (#599). The printer panel connects a USB or Bluetooth receipt printer from the tablet, prints a test paper, then prints every ticket issued and reopens the printer by itself; an Accents table setting picks code page 860 or 850.
- **Print test from Devices** (#605). Beside Configure printer, it has the issuer print its test paper with the saved settings and shows the outcome; it stays off, saying why, while printing is off, no printer was configured, the issuer is offline or changes are unsaved.
- **A local bridge carries receipts to a computer's printer** (#605). `waitcast-bridge`, attached to each release for Windows and Linux, takes the issuer's ticket to a USB printer the browser cannot reach; it trusts the first site that uses it and offers only real printers.
- **An issuer on a computer prints through the local bridge** (#605). Devices offers **Local bridge** as the issuer's connection; the printer panel finds the bridge, lists its printers and offers this release's bridge when none answers. Devices warns when the bridge is not found, has no printer or is out of date.
- **The issuer's paper fits more printers** (#610). Devices → an issuer → Printing adds QR code (printed as an image by default, or drawn by the printer), Characters per line (the paper's, 48, 42 or 32) and Table number, the code page number a maker gives; the test print uses them all.
- **The issuer's printer brand fills its paper's fields** (#610). Printer brand (Generic, Epson, Elgin, Bematech or Custom) sets the QR code, characters and table number from each maker's manual, and a Bematech is switched to ESC/POS for each print; Devices suggests the brand of the printer the issuer reports.
- **Test tables finds a printer's table number** (#610). Beside Print test, it has the issuer print one line per table number from 0 to 19 with the same accented letters; the paper names the table and brand saved now and marks that line, so a right line only needs confirming.

### Changed

- **Panel defaults and Device rules are tabs of Devices** (#562). The two settings screens leave the Settings group and open beside the device list, for administrators; their addresses and values stay. Call order is now Priorities and order, and every path in the screens and the documentation follows.
- **A location's end of day and absent tickets each have one place** (#564). Hours and day gains an End of the day card (Day turnover, Close the day, and the leftovers of the order in force); a new Call order tab holds the order with Absent and returned. Desks is now Desks and operators.
- **Console settings, the issuer's display and the default post image sit where they act** (#566). Pause reasons join New-ticket alert under Operator console → Console settings; the issuer's two display cards are one grid, What the person sees; the default post image is on Content; diagnostics leave the device list.
- **A location's Queues and Desks tabs are one form each** (#575). Add a queue, a service or a desk in its list and delete with undo; all of it applies with the side column's Save. Who serves a queue is ticked on that queue, and a priority level's colour is picked from swatches.
- **⚠ Operators close a queue's day, never the location's** (#579). Under Operators may close a queue's day, an operator closes only a queue their desk serves, and only after its closing time; Close the location's day is for managers. End shift reads End my shift, and a day with no closing time offers no button.
- **⚠ A desk serves each service in its own way** (#581). On Desks and operators each desk is a card with its services: All, Priority only or Not served, and one First. A service added later is served in full, and existing desks are converted on update; a desk must serve at least one service.
- **The ticket names its sector and where it is** (#591). Where several queues serve, the issuer and the follow page show the sector code, the sector and a pin with its place; a forwarded ticket says from which sector to which, and a carried one why, from what time, and pauses its page until then. Forward lists services by sector; the manual sheet has Sector and Where it is lines.
- **Per sector, a service has no letter** (#593). The Queues and services tab no longer asks for one, the letter is not held unique, so a location may have more than 26 services, and Per service is refused while it has more. A carried ticket's sector count is now tested.
- **Free Form Certificate's presence is read in one place** (#595). `Plugin::ffcActive()` answers it, through the new `waitcast_ffc_active` filter, for the admin's dark mode and the holidays; the tests check both cases in one process, so none runs in a process of its own.
- **A device is watched from 30 minutes before opening to 30 minutes after closing** (#615). The not-answering notice used to stop at the last ticket and start only at opening; a panel now follows the queues it shows, an issuer its location, and a closed day, a holiday or a day closed by hand sends nothing.

### Fixed

- **The priority level cards line up** (#556). On Call order, a level's Letter and Colour sat lower than its Name, the letter field was as wide as the name, and each group's icon sat above its checkbox and text in bold.
- **The copy card asks before Replace, and only then** (#558). On Content, Copy to other locations showed its replace warning all the time and Cancel did nothing; an element the admin hides now stays hidden. The card's controls sit one per row, and Copy steps aside while the question is open.
- **A list inside a sentence reads in the site's language** (#566). The call order's summary and the letter-clash notice joined their names with WordPress's "and", which stays English on a site without WordPress's own language pack; WaitCast now joins them with its own translated words.
- **The console's action bar fits an upright phone** (#597). Its buttons sit two by two instead of four in a row, so a label no longer wraps onto three lines or runs past its button, and every button in a row has the same height; an upright tablet keeps one row.
- **A panel whose voice falls silent says so** (#602). A call the browser took and could not say, with only the chime heard, used to pass unseen; the panel now counts them, Devices warns for an hour with how many and when, and the diagnostic card shows Calls not said, last hour.
- **The admin's dark theme keeps each text's own colour** (#607). Notes, menu group labels, empty lists and error lines were repainted in the body ink, because the rule that recolours core's text outweighed every class of ours; it now weighs none.

## [1.8.0] (2026-12-16) — `c404741`

### Added

- **A video shaped unlike the screen plays over a blurred copy of itself** (#494). A video's rules choose Show it whole or Fill the screen; its text and subtitles stay on the picture. Saved videos move to the blur on update.
- **A lighter blurred background for a weak panel** (#496). Shown whole, a video's Blurred background is Off, Light or In motion (the default); Light draws a small blurred still of the video about once a second, so the panel decodes it once.
- **A sheet of blank tickets to fill in by pen** (#498). A location's Manual tickets tab downloads one A4 page of 21 tickets, in 3 columns and 7 rows, each with only a Ticket box and a Name line, for when the issuer is out; it opens with the print dialog.
- **Copy a location's content to other locations** (#500). The Content screen's Copy to other locations card adds the items to, or replaces, what the ticked locations play, with their rules and schedules and optionally the play orders; files are shared, and a narrowing to some panels does not travel.
- **Priority levels, one letter per service and numbering per location** (#502). Settings → Call order splits priority tickets into levels (80+ and the other groups to start), the highest waiting called first; codes become A001 and SA001, and a location counts tickets as one or two sequences. Waiting priority tickets join the last level on update.
- **One issuer card per priority level** (#503). The issuer shows each level in its colour, with its name, explanation and group icons, sends the level chosen and names it on the ticket's badge; the issuer and console routes take an optional `tier`, an unknown one refused. A booking's priority ticket joins the last level.
- **The console and the panel name the priority level** (#504). The console issues a ticket at a chosen level, counts the waiting per level and marks each priority ticket with its level's name and colour; the panel's badge shows the level in its colour. The voice now spells a code one character at a time (`S A 0 0 1`).
- **The console's buttons and lists are laid out against slips** (#510). Finish sits apart, alone across the width upright and last in the row sideways; Next and Absent become two tabs with counts; Return to queue is held 4 s; a location can show whole names in the Absent tab.
- **One priority mark per ticket on the console and the panel** (#512). A priority ticket wears one mark in its level's colour: "80+" for the level that holds people aged 80 or over alone, the priority icon for the others; the level's name is its accessible name. The issuer keeps the name written. The next tickets on a panel sit in boxes of one size.
- **Reclassify the ticket being served** (#514). A ticket issued with the wrong kind goes back to the queue as general or another level, held 4 s, keeping its code and issue time; once per ticket, never a booking's. The queue and the follow page say so, and the reports count Reclassified.
- **The follow page and the console ask the site only when the queue moves** (#518). Both read the location's change signal; the follow page asks at least every 5 minutes, stops once the ticket is finished, says whether the phone or the site is offline, and takes the service's colour or a new follow accent.
- **The console's Next and Absent lists turn in pages of 10** (#534). Past 10 tickets, Previous and Next under the list turn the page and say which show ("11–20 of 37"); the page stays through polls and actions. The site sends only the page asked for, so it decrypts only those names, and Absent's count covers the whole day. Next counts only what the desk may call, leaving out a returned ticket kept for another desk (#536).
- **A panel can alert the first ticket after its queues were idle** (#545). Per panel, on by default after 10 minutes without movement (10 to 120), optionally for the day's first ticket; never for a console or carried ticket, outside the issuing hours or during an emergency. The text is set in Settings → Panels.
- **The panel shows and plays the new-ticket alert** (#546). The card takes the call's place as an outline with "Attention" and the text, plays two soft rising notes before and after the voice reads it once, and leaves 2 s after the sound; a call takes its place at once, a message makes it wait.
- **The console can show the panel's new-ticket alert** (#547, #551). Off by default, turned on in Operator console: a free desk serving the ticket's queue shows the panel's card in place of its status, Call next under it, with the panel's two notes, for 10 seconds or until a call; a desk serving a ticket hears only the notes. The forwarder is not told.

### Changed

- **The console steps out of the way between tickets** (#516). With nobody waiting, Call next turns grey and reads "No ticket waiting", still calling; upright, Pause and End shift close the page instead of floating; the issued notice and QR clear once the operator calls, pauses or ends the shift or the day; a refused issue says why beside Issue.
- **The issuer asks the site only when its location changes** (#520). It reads the location's change signal every 5 s, asks at the moment issuing opens or stops and at least every 5 minutes, instead of every 30 s; its own settings, a move or revocation, and the priority levels now mark the signal.
- **The Documentation topics match the plugin again** (#524). Every admin topic was checked against the code: limits, defaults, labels, roles and the call order; locations gain a Deleting a location section, and the panel's priority badge help, the issuer's purpose notice and the privacy policy guide say what they do now.
- **The developer documents and the readmes follow the code** (#528). The REST API lists the text, ticker and agenda kinds and their fields; the booking and panel-message contracts say how priority levels and the change file reach them; the readmes and the issuer screenshot show the current screens.
- **The screenshots are retaken by a committed script** (#530). `.github/scripts/screenshots/seed.php` fills a throwaway site with invented people and a day of tickets, and `capture.mjs` takes the six pictures; the panel, console, overview, content and reports shots show the current screens.
- **The devices and the console are checked in a real browser** (#538). A new Browser smoke job seeds a throwaway site and runs Chromium through the panel, an issued ticket, its follow page, the console's pages and a call reaching the panel; any page error or failed WaitCast request fails it.
- **Every test is held to verifying something, and the suite runs in a random order** (#540). `AssertionCoverageTest` fails on a test method with no real assertion or expectation, and `suite-order.yml` runs both suites in a random order on `develop` and daily, an alarm that prints its seed.
- **The panel's, follow page's and admin scripts' failure paths are tested** (#539). A video that will not play, a cache that will not read, storage that is full and late images are each seen to fail under a mutation; the manual sheet gets its first test, and the JS floor rises to 92.8%.

### Fixed

- **The console and the panel list the tickets in the order they will be called** (#508). The console's queue follows its desk's call order, so it opens with the ticket Call next takes; a panel's next tickets follow the location's order over its queues, priority rule and levels included, instead of issue order.
- **A location that turns over after midnight has its day closed right after the turnover** (#522). The daily job ran only at 00:15, so such a day closed a night late and carried its leftovers onto a day already ending; a single event now runs it five minutes after the next late turnover.
- **A holiday added or removed reaches the panels at once, and the dead carried notice is gone** (#526). A change to the holidays, WaitCast's own or Free Form Certificate's, now moves every location's change signal instead of waiting for the panel's slow refresh; the notice for a carried ticket could never be sent, since only a booking's ticket has an account and it is never carried.
- **Saving the call order reaches panels and issuers at once** (#532). The general call order was read by both but did not move the change signal, so the next tickets kept the old order until something else did. A functional guard now records every option the device routes read and fails on one the signal does not watch.
- **Calls made within one poll are each announced, in order, and none is cut** (#543). A panel announced only the newest call of a poll and a new call cut the voice of the last; the board now lists the last minute's calls and the panel shows them one after another, each until two seconds after its voice ends. A call again of a ticket still waiting there is ignored.

## [1.7.0] (2026-12-15) — `9e01bab`

### Added

- **A card can lay its text over its picture** (#472). A post, a link card and a page's card choose, per item, to draw the title, the text and the QR code on a dark gradient over the picture, and what to do without a picture of their own; an image's text can lie on a gradient instead of the band.
- **A video can carry a title and a text** (#473). They show at the bottom for its first 8 seconds or the whole video, on the band or a gradient, or as a 5-second opening card over its still first frame before it plays.
- **A video can show subtitles** (#474). An .srt or .vtt of the Media Library, kept as UTF-8 WebVTT, chosen by itself when named as the video; white or yellow, normal or large, always or only without sound, drawn by the panel and kept offline.
- **A text-only item** (#475). Content → Add → Text only shows a title and an optional short text on the panel's colours, with no picture to make outside WordPress; it plays offline, and a wide strip keeps the title alone.
- **A headlines ticker** (#476). Content → Headlines ticker runs the latest posts' titles along the bottom of the panel, by count, age and category, through a call and whatever plays, stepping aside while a post plays; the first ticker that can play shows.
- **An agenda of Free Form Certificate's events** (#477). Content → Add → Agenda lists the coming events of chosen public calendars, spaces and audiences by day, with a Now badge, hiding each once over; a wide strip shows three side by side. Read at most hourly, and at once when a booking changes.
- **Another plugin hears when a ticket moves** (#487). `waitcast_ticket_changed` fires after each issue, call, recall, absence, return, forward, finish, carry and end-of-day unattended, with the ticket minus its name and follow token, what happened and the status it left; `docs/hooks.md` is the contract.

### Changed

- **The stylesheets are held to Free Form Certificate's guards** (#460). Every selector names something of the plugin's, every inline style is listed with its reason, and buttons and badges keep an edge in Windows' high-contrast mode; the colour guard is split into the two tests Free Form Certificate names.
- **A template nothing loads fails the build** (#465). `TemplateLoaderTest`, Free Form Certificate's guard, holds every file under `templates/` to a loader, so a template whose last caller left no longer ships unnoticed.
- **Each module's agent rules load only where they are needed** (#467). The module and release sections of `CLAUDE.md` moved verbatim into six path-scoped files under `.claude/rules/`, and `ClaudeRulesReferenceTest`, Free Form Certificate's guard, holds their globs, pointers and references.
- **The agent rules state what must hold, not how the code does it** (#469). `panel.md` and `access.md` keep the invariants, the decisions and the class to read; what the docblocks already say left, and the few facts they lacked moved into them.
- **The documentation reads as steps, options, tables and notes instead of run-on prose** (#483). Every topic opens with a lead and links to its sections, and the screen's labels are marked as the screen prints them.

### Fixed

- **The release zip carries only the plugin** (#463). `SECURITY.md` no longer ships, as in Free Form Certificate, and `DistributionRootTest` holds the zip's root to a list, so a file committed at the root fails until it is listed or excluded.
- **A booking nobody came for is reported to its source** (#488). When a day closes, a booking whose tickets ended absent or unattended, none finished, calls the source's optional `absent( $ref )` once, so Free Form Certificate no longer presumes the person attended.

## [1.6.5] (2026-12-13) — `3d9f236`

### Changed

- **A panel reads a small file between its polls** (#450). Each location's panels read a static file the web server answers without WordPress, every 2 seconds, and ask the site only when it changes and every 30 seconds; a call shows as fast as before, with far fewer requests per panel. Without the file a panel polls as before.
- **A panel reads another small file before asking for its content** (#452). The content manifest has a file of its own per location; a panel reads it at its one-minute check and asks the site only when it moves, every 15 minutes, or when the day turns, so an unchanged schedule costs the site almost nothing.

## [1.6.4] (2026-12-13) — `3b10369`

### Changed

- **Book another day asks the service, not the calendar** (#444). The issuer lists one choice per service whose calendar it can book, by the service's name, and the chip, the summary and the receipt name it; two services on one calendar are both offered.
- **The documentation says how to book a whole sector** (#444). Locations, Queues and services, explains that Book another day lists services by name and that a calendar for a whole sector is linked to a generic service such as Other.

## [1.6.3] (2026-12-13) — `ba8f2a6`

### Changed

- **A service's card colour now shows on the issued ticket and only on the panel's call** (#428). The next and previous tickets stay neutral, so only the ticket being called stands out; a priority call keeps its service's colour and carries a priority badge, which a panel's new Priority badge setting (on by default) can turn off.
- **The issuer's priority note reads more simply** (#434). It names disability and reduced mobility together and says "people" once ("People aged 60 or over, with a disability and/or reduced mobility, …"), and the icons follow its order.
- **The admin says why a linked calendar does not show on the issuers** (#436). Queues and services names each linked calendar the issuers cannot book and why (no longer offered, a source that does not book, or one that refuses it now), and says when no issuer of the location offers bookings; an issuer set to book with nothing to book says so too.
- **The issuer's booking day is a month** (#439). Only a day with a free place is a button, marked with a dot, and never today, which belongs to tickets; the arrows reach only months with a free place.

### Fixed

- **The issuer no longer scrolls slightly on a device with safe-area insets** (#426). Its screen now fills the device page's padded area instead of the viewport less a fixed 48px, which overflowed where the device reserves more room at the top or bottom; the boot screen keeps the dynamic viewport height.
- **The issuer's first step fits a portrait 8-inch tablet** (#430). One Booking card beside the two kinds opens a choice between "I have a booking" and "Book another day", or the one offered at once; with tighter spacing and smaller notes, step 1 no longer scrolls at 600×960 or 534×854.
- **The device page is as tall as the visible screen** (#432). It takes its height from `window.innerHeight`, measured again on resize, rotation and fullscreen, before `100dvh`, so a browser that ignores `dvh` no longer sizes it by `100vh` and scrolls by its bars' height.

## [1.6.2] (2026-12-13) — `1dabfbe`

### Changed

- **Devices says why an outdated device has not updated itself** (#416). Its warning names both versions and what holds it: people waiting, a call or alert on screen, the next item or the closing, or what stops it for good, such as sound that needed a tap or a cache serving the old page.
- **Content waits for a location to be chosen** (#418). With several locations, the screen opens with none chosen and the picker at the top, and shows, reads and saves nothing until one is picked, so edits no longer land on the first location by default.
- **Alerts asks where before what** (#419). The level, text, duration and Send show only once a location or panel is ticked; until then a prompt asks for one, and what was typed is kept.
- **Recent alerts can be deleted and last 15 days** (#421). Each row of the Alerts section's Recent card has Delete, and an alert leaves the list 15 days after it was last sent, so an old text is not sent again by mistake.

## [1.6.1] (2026-12-13) — `7fae98e`

### Changed

- **Two people with the same name can both take a ticket** (#405). The issuer refuses a second active ticket under the same name for the same service only within 5 minutes of the first, which still stops a double tap or a retry, and the console no longer checks the name.

### Fixed

- **A closed issuer no longer shows its queues for a moment on a reload** (#399). It starts on a Loading screen, shows a closed state it kept at once, and says it has no connection after 30 s without an answer, asking again from 5 s up to every 30 s.
- **A device no longer waits forever on a connection that hangs** (#403). Every request to the site fails after 25 s without an answer, so a panel, which asks again only after an answer, reaches its no-connection notice instead of stopping.

## [1.6.0] (2026-12-13) — `6e7dc24`

### Added

- **An issuer can be for access control** (#376, epic #375). Its Configure screen chooses Queue, Access or Queue and access; Access gives no ticket and leaves the queue and the panels alone. Access is offered only while Free Form Certificate answers its identity contract, and an issuer set to it falls back to the queue without it.
- **An access issuer records who enters** (#377, epic #375). The issuer's Configure screen chooses whether the CPF or RF, the e-mail and a photo are asked, and the notice shown before typing; one record per document, encrypted, the photo in a protected folder. An operator may register an entry on the console, and each entry reaches Free Form Certificate's log by id.
- **The issuer walks a visitor through an entry** (#377, epic #375). An Access issuer offers Register your entry; the name, each field asked and a photo from the front camera lead to a confirmation with the notice and the age declaration. A Queue and access issuer asks the same after the name and sends them with the ticket.
- **An operator registers an entry on the console** (#377, epic #375). Register entry lists the stations that record access at the operator's locations, always asks the CPF or RF, takes the photo with the device's camera and records the entry under the operator's account.
- **Access records are kept for a set time** (#378, epic #375). Each access issuer keeps its entries 90 to 366 days, 90 by default, never past Free Form Certificate's audit; lowering it asks for a confirmation. The daily job deletes older entries, then visitors left with none, photo first.
- **An Auditor reads access records, masked** (#378, epic #375). Only the WaitCast - Auditor role sees WaitCast → Access records, not administrators; Reveal shows one record in full after Free Form Certificate logs it. An entry links to an account by CPF or RF, then e-mail.
- **An Auditor creates an account from a record** (#378, epic #375). Create user makes a subscriber with the record's name and e-mail, and WordPress mails the person to set a password; an e-mail already in use offers Link to that account. Both are logged in Free Form Certificate. The Auditor has no `create_users`.
- **A recurring visitor is found by the CPF or RF, and keeps at most two photos** (#379, epic #375). An issuer's lookup answers only the first name and the photo, is logged in Free Form Certificate and limited per hour. A new photo keeps the previous one for 7 days, fixed, then deletes it.
- **The issuer asks the CPF or RF first and shows a recurring visitor** (#379, epic #375). Visitor found shows the first name and the photo, with Continue and "Not this person", which takes a new photo; Reveal lists both photos with date, author, reason and deletion date.
- **Access records join WordPress's privacy export and erasure** (#380, epic #375). A request finds records by the e-mail's keyed hash, even with no account, and by the linked account; erasure deletes the record, its entries and photos, logged to FFC. The policy guide describes access control.
- **Access records get a report of entries per station and day** (#380, epic #375). It counts entries and people and names nobody; its CSV is `;`-separated, neutralises formula cells and is written to Free Form Certificate's activity log. The documentation's Access records topic now covers access control end to end.

### Changed

- **Icons follow Free Form Certificate's redrawn set** (rpgmem/ffcertificate#3252). The wrench, QR corners, modules, pattern, `replicate-down`, `promote` and `cookie` are redrawn, and the priority groups (`elderly`, `autism`, `pregnant`, `lap-child`, `obese`, `blood-donor`) join the registry.
- **The priority button shows the groups it serves** (#393). Beside the wheelchair, the issuer draws icons for the elderly, autism, pregnancy, a child in arms, obesity and blood donors, and the note names every group of Lei 10.048/2000, reduced mobility and blood donors included.

## [1.5.0] (2026-12-12) — `28ab4e2`

### Added

- **Each issuer chooses what it shows** (#332). Its Configure screen on Devices turns off the people ahead and the estimated wait, apart on the issuer and on the follow page of its tickets, hides the "Have a booking?" card, and picks the camera that reads a booking's code; the server leaves out what is off.
- **An issuer can offer a camera switch while reading** (#334). A switch on its Configure screen, off by default, shows a button in the camera dialog that turns to the device's other camera for that reading; the next one opens the camera chosen again.
- **Devices lists the consoles in use today** (#336). Each desk held or paused today shows its operator, what it is doing and whether its console is online, which the console's own requests stamp at most once a minute; Release frees a desk left held, refused while it serves a ticket.
- **Each issuer can set its closed screen title** (#342). A field on its Configure screen replaces "Ticket issuing is closed" with the reception's own words; left empty, the issuer keeps the default.
- **Each service can colour its tickets on the panels** (#345). A Card colour on the Services tab, a swatch or any colour, paints the lit call and the next tickets with black or white text, whichever reads better; Panel colour, the default, keeps each panel's accent.
- **The console can list and return absent tickets** (#346). A location chooses Off, See or See and return; a returned ticket goes back to its queue where the queue says, with a returns limit, a time window and an optional desk-only call. Reports add Returned.
- **A location's day can end after midnight** (#348). Day turnover, on its General tab (00:00 to 12:00), keeps a ticket issued at 01:30 with a 04:00 turnover in the day before, with its numbering, on the console, panels and follow page; the daily job closes and counts that day a night later.
- **A location's day can be closed early from the console** (#349, #361). A manager, or an operator where the location allows it, closes the day from their desk with a 15-second Undo; the waiting tickets are marked unattended or carried to the next open day, ahead of its tickets of their type, keeping code and follow page. Reports add Carried.
- **The console closes the day with a held button** (#349, #355). Close the day, beside End shift, shows only to whoever may close there (a manager or administrator always), says why it is refused, shows the tickets waiting and the desks still open, preselects Discard or Carry, and closes after a 4-second hold, with Undo while it lasts. A carried ticket's follow page names its day.
- **Settings → Call order edits the general call order** (#366). The priority rule with a P/G preview, the blocks with their settings, move, remove and add back, a warning on a block that can offer nothing, a read-only simulation of a desk's next five codes, and the locations with an order of their own.
- **A location can keep its own call order** (#367). Its General tab's Call order card follows the general order or edits a copy, marking where each block differs, and goes back to it. A desk can take every service with one first, and the console disables or hides Return as the order says.
- **An operator can be limited to some queues of a location** (#363). Queues served, per operator on the Desks tab, lets them open only a desk whose queues are all theirs; none ticked serves every queue. Each row says where they may serve, and a notice names queues left thinly covered.

### Changed

- **An issuer's mode moved to its Configure screen** (#332), beside its other settings, instead of a select on the device's row.
- **Queues, services and desks move with ↑ and ↓, as Content does** (#340). A move saves at once and leaves what was typed on the tab alone; the Order number fields are gone, so Save no longer changes the order. Services move within their queue.
- **On/off settings are toggle switches** (#356). Every setting that turns something on or off on the admin screens is Free Form Certificate's switch instead of a checkbox, still saved with its form; list picks stay checkboxes. Which desk closes the day hides while operators may not close it.
- **The console follows the app's look, and its actions dock at the bottom upright** (#359). Inside Site PWA it takes the app's accent, corners and light or dark scheme; on a screen held upright Pause, Close the day and End shift sit at the bottom, above the app's navigation.
- **The call order is a list of blocks, and a returned ticket goes back by position** (#365). One priority rule for the whole order picks the type, then Forwarded, Returned, Desk's service and Normal queue pick the ticket; the settings moved into one general order, a location's own where it differed. A returned ticket waits behind the tickets ahead of it then. With marking absent off the console has no Absent button and the server refuses it.

### Fixed

- **"After closing" lasts until an hour after the location closes** (#338). It ended an hour after the last issue, so with a 16:30 last issue and a 17:00 close, a panel's after-closing content and its lit screen gave way to the dark clock at 17:30 instead of 18:00.
- **A ticket's push notice no longer arrives late** (#344). The call is worth 10 minutes and the near notice 30: one held longer, by Site PWA's quiet hours, a late cron or a phone that was off, is dropped instead of reaching a person already served or marked absent.

## [1.4.0] (2026-12-09) — `e29210a`

### Added

- **The device page installs as an app** (#279). Chrome offers to install it as WaitCast, scoped to the device page alone; an installed app may play sound without a tap, so a panel on a PC keeps its voice after a reload. Devices documentation gives the steps.
- **A device loads a newer version by itself** (#278). Every device answer names the page's revision; a panel reloads when nothing is on screen or waiting, after a stage change or while closed, and only where its sound starts without a tap; an issuer at its first screen. Once per version in four hours.
- **Music, videos with sound and the chime play at an even loudness** (#284, #318, #324). A panel measures each file once as it caches it, per ITU-R BS.1770 at −18 LUFS under a −1 dBTP ceiling, and plays it through a gentle compressor brought back to that target; a file it cannot decode plays unchanged.
- **A panel shows its diagnostics on demand** (#292). Show diagnostics, on a panel's row or its Configure screen, puts a card in a corner for 1–10 minutes: clock, connection, storage, media and sound, never a name or the key. It steps aside for calls, messages and emergencies, and sends a health report when it opens.
- **An emergency notice can reach chosen panels** (#286). Beside a location and every location, a notice may go to single panels, of any location, and reaches those panels only; it is one notice with one id, ended everywhere at once. The screen that sends it comes with the Alerts section.
- **A panel's configuration applies to other panels** (#287). Configure ends with Apply to other panels: the saved configuration reaches the ticked panels through the same checks as a save, queues only within the same location, and the screen names the panels updated and any left as they were.
- **The Overview opens with Getting started while a step is left** (#288). The setup steps the documentation lists, read from the site on each view and each refresh, each linking to its screen for whoever may open it; the card leaves once every step is done, and Needs a look no longer counts them.
- **An issuer can book a future day** (#305, #306). A booking source may add four calls (terms, days, slots, book); Devices sets each issuer to tickets, bookings or both, and the issuer walks calendar, day, time, name, e-mail, CPF or RF and terms, then shows a receipt QR. The CPF or RF goes to the source and is never kept.
- **A panel starts behind a loading screen** (#307). WaitCast's mark, or the site's logo by a setting, covers the layout for at least 2.5 s and until the first board; it says Connecting from 5 s, and at 20 s, or at once without a network, shows today's last board and retries at 10–160 s.
- **Each sound of the Sound card has a Test button** (#321). It plays the red tone, the voice, the chime or ten seconds from the middle of a music track at the level the row shows, on this computer or, for a manager of devices, on a chosen panel at its next request.
- **External services manage content, panels and alerts with an Application Password** (#326). Two roles, WaitCast - Integration and Integration - Emergencies, hold only what the stable routes of `docs/api.md` need, messages and emergency notices included; an upload may be panels-only from the start.

### Changed

- **Today's figures are drawn as tiles** (#274). Each number sits in a tile of the same width, headed by its icon and label, with "about" on its own line above the wait, so the two numbers align at one size; one tile alone stays centred.
- **The panel's burn-in step rides the change of content** (#276). The layout steps when another item reaches the stage, at least 15 s after the last step, and otherwise every 30 s, never during a call; the move hides in the change and comes more often. The count survives a reload.
- **A site error is no longer a connection warning** (#281). A panel lights its connection glyph only for a poll with no answer; a 5xx or maintenance answer is counted apart, and Devices warns of it as an error of the site, not of the device. Both still lead to the offline screen.
- **A panel video may last up to four minutes** (#285). The length limit rises from 60 to 240 seconds; the 50 MB size limit stays, so it remains what usually bounds a video.
- **The panels' volumes are set on one Sound card, with the voice as reference** (#283, #301, #320). Emergency tones and the call's voice always play at 100%, the chime at 50–100% and the content at 30–80%, 20 points below the chime; the level rides the audio route, so iOS keeps music under the calls.
- **Messages and emergency notices are one Alerts section** (#286). What is on the air comes first, with End now and a count in the menu; one form picks the kind, where (every location, a location or single panels), the level, a preset duration, shows a preview and asks before an emergency goes. The old addresses open it.
- **The encryption key sits in Settings → General, under Privacy** (#289). The card, its status and the key made in the browser are unchanged and still show only to an administrator; the Encryption key section leaves the menu, and its old address opens General at the card.
- **Posts items in separate time windows may play the same post** (#303). Two items on one panel skip each other's posts only when their windows overlap, so a morning and an afternoon item both show the newest posts; an item without a window still overlaps every other.
- **Every colour the stylesheets paint is a token, and its contrast is measured** (#312). The admin, the panel and the media modal read their colours from `--wc-*` properties, including the emergency levels; a unit test refuses a literal, an undeclared token and a text pair below 4.5:1 in each theme.

### Fixed

- **A closed, dark panel goes dark without playing an item first** (#313). The panel tells the content player where the location stands before it hands over the stage, so the first pick after a load already knows the location is closed and dark, and an item marked Always no longer plays once before the dark clock.
- **Devices no longer shows a reloaded panel's cache as empty** (#316). A panel leaves its storage figures out until it has listed what it keeps, then sends one report, instead of reporting every stored file as downloading for five minutes.


## [1.3.1] (2026-12-08) — `dabfba6`

### Changed

- **Calls are heard over the music** (#268). Music plays at 80% and the call chime and the emergency tones at full scale; they had played at 35% and 50% under music at full volume.

### Fixed

- **A panel follows the site's clock, not the computer's** (#266). Every device answer carries the site's time; the panel's item windows, clock and countdowns read it, and keep it for a restart offline. Devices warns when a panel's computer clock is more than two minutes off.
- **Image posts and countdown backgrounds show on panels again** (#256). Their cards were cloned from the template into a document with no window, where an image never loads, so each stalled until it was skipped and the screen stayed on what came before. They are now imported into the page.

## [1.3.0] (2026-12-08) — `ddffc39`

### Added

- **Panels-only files** (#255). A file uploaded for panels only lives in `uploads/waitcast-private` under a random name, is hidden from the Media Library for anyone who cannot manage content, and reaches a panel only through an authenticated route; the Overview warns when the server ignores the folder's deny rule.
- **Choosing panels only** (#255). The Media Library window filters All, Public or Panels only, uploads where that filter points and locks a panels-only file; the content list marks each file and moves a public one with Make panels only, after a warning that its old address stops working.

### Changed

- **Each emergency level has its own alert tone** (#253). A notice no longer plays the call chime: one soft tone (green), two rising tones (yellow), quick beeps (orange), a high-low tone (red) or a rising sweep (purple), drawn offline; from orange up the level and title are spoken, and purple repeats every 30 s. Listen on the form plays each one.
- **A panel's content player says where its screen sequence stopped** (#256). `WaitCast.content.state()`, typed in the panel's console, gives the last step reached (shown, file read, image decoding, placed, idle or why it did not start), the item and its time, and how many items the last pick found playable.
- **A post plays once per panel** (#261). When two posts items of a panel would show the same post, such as one filed under both their categories, the first item in the list keeps it and the later one takes its next post; a post chosen by hand always keeps its own.

### Fixed

- **A screen item that does not show no longer stops the panel's screen** (#256). An item that does not reach the screen in 20 seconds is skipped, and a sequence that stopped moving starts again on its own; Devices names the items that do not show, once each, until they show again.

## [1.2.0] (2026-12-08) — `80ac43e`

### Added

- **A panel shows its own state beside the clock** (#238). Small, dim signs for whoever looks after it: a weak wifi from the first failed request, a download ring while media downloads, a full storage with "!" while a file does not fit. Devices adds the storage used and limit and says each case apart, with counts and times.
- **A panel shifts its layout to protect the screen** (#239). The layout sits 2% of the short side inside the screen and moves a whole pixel every 45 s within that margin, never during a call, sweeping it in about an hour, on every layout.
- **A call's block rests between calls** (#239). After "Seconds a call stays highlighted" (10–120, default 20), counted from the end of the voice, the amber block becomes a dark outline reading "Wait for your call", and the ticket with its desk stays readable as "Last call". Logo, labels and frames are slightly dimmed.
- **A panel checks each download before storing it** (#243). A file whose type, or for a video or music whose size, does not match the site's list, such as a cut download or an error page, is never stored; after three tries it is set aside until it changes, and Devices warns that files do not match the site.
- **An operator cannot sit at a desk of a closed location** (#245, #248). Outside the hour around its opening hours, with no ticket of it waiting, the console shows its desks disabled, reading "Closed now · reopens …", and the site refuses them; an operator already at a desk keeps it.

### Changed

- **Music changes tracks without a pause** (#234, #236). The panel reads the next track before the one playing ends and fades it in over its last seconds (a share of the track, 1–4 s); where the volume cannot be set (iOS) the change is still gapless.
- ⚠ **A panel goes dark while its location is closed** (#239). "Turn off outside opening hours", on by default, plays only "Outside opening hours" items then, never "Always", and blacks the screen out with a small moving clock when none plays. Turn it off on a content-only panel to keep the old behaviour.

### Fixed

- **Panel media no longer blinks between turns** (#232). The same image, video or page on the next turn stays on screen (a video starts again), and a new image, video or card with an image replaces what shows only once it can be drawn, so a change never passes through an empty frame.

## [1.1.0] (2026-12-07) — `3b80ecf`

### Added

- **A latest-posts item can skip the newest posts** (#174). Skip the newest, 0 to 30, makes the item start further down its categories, so two latest-posts items in one list follow on from each other instead of repeating the same news.
- **An image can carry text and fill the screen** (#176). Its rules add a title and a text laid over the picture, at the top, centre or bottom, so one background serves several messages, and Fit chooses the whole image or filling the screen, cropped.
- **A latest-posts item can leave out old posts** (#178). Only the last days, 0 to 365, plays only posts published in that window, so a site that publishes little does not keep old news on the panels; with none that recent the item plays nothing and the panel moves on.
- **A link card shows a QR code for any address** (#180). A new item on the screen list: a title, a short text and the QR of a survey, a form or any other address, with an optional picture, drawn like a post's card.
- **A panel can show today's figures** (#186). A new item on the screen list shows the tickets served today and the average wait, live from the panel's own board, never a name; it is skipped until the first ticket is served.
- **An item plays by the opening hours and the queue** (#189). Play when keeps an item, music included, to the hours, to an empty or a long queue, to the hour before opening or after closing, or to the closed time, where the most specific rule replaces the general one.
- **A video can play its sound** (#188). A video item may play its sound: the music pauses while it plays and goes on after it, and a call pauses both; a muted video keeps playing under the music and through a call.
- **A location's screen list can play shuffled** (#192). Play order, on the content screen, keeps the list in order or draws it anew each round, playing every item once before any repeats and never opening a round with the one that closed the last.
- **The music list can play shuffled too** (#194). The music card has a Play order of its own, In order or Shuffled, drawing the tracks anew each round under the same rule as the screen list.
- **A panel can count down to a date** (#196). A countdown item on the screen list shows its title, the time left in days, hours, minutes or seconds as chosen, and an optional line under it, over an optional background image; under a day it counts hours, minutes and seconds, and it leaves the list once its moment has passed.
- **An item can play more or less often than its turn** (#198). Frequency, in an item's rules, brings it back every N other items (2–20) or plays it in one round out of N (2–10), in order and shuffled, never twice in a row; the music keeps its own order. Recommended from four items on.
- **Holidays close every location at once** (#200). WaitCast → Locations keeps holidays and optional holidays, named apart, and both close the queue beside each location's own closed days. With Free Form Certificate active, its global holidays are the list, shown read-only with where to edit them.
- **An operator can pause without ending the shift** (#202). Pause on the console asks for a reason from a list set in Settings → General and leaves the desk free for another operator; Resume takes it back while free. Each pause is kept 30 days with its reason and length, for the operator reports.
- **The daily job keeps the figures the operator reports need** (#206). Each closed day is now counted per hour of issue, per operator and desk, and pauses per reason. A wait target, global or per service, says how many tickets were called in time; none of it holds a ticket's name.
- **Reports group by hour, operator, desk and pause reason** (#206). WaitCast → Reports adds those groupings, and every table shows the share of tickets called within the wait target and the absent rate; a deleted operator keeps their figures under their account number.
- **Operators can be limited to their locations** (#210). A location's Desks tab lists the accounts that may call tickets; an operator ticked there chooses only among the desks of their locations on the console, and the server refuses any other. Ticked nowhere means every location, as before.
- **The Overview shows each queue and desk live** (#213). Under each location, every queue's waiting tickets and longest wait, and every desk's operator, pause or the ticket it serves and for how long; Today and Needs a look refresh themselves every 30 seconds while the screen is in view.
- **An emergency notice takes every panel of a location** (#215). WaitCast → Emergency notice sends a title and text, for 1–240 minutes, to every panel of a location or of every location; it covers the whole screen in red, chimes every minute and keeps calls quiet. A new capability, held by the Manager role, sends it.
- **Emergency notices follow the Civil Defence colour scale** (#217). The sender picks green, yellow, orange, red or purple, each explained on the form; the panel shows its colour and name. Green and yellow chime once, orange every minute, and red and purple also keep calls quiet.
- **A satisfaction survey on the follow page** (#221). Off by default; when on, a finished ticket's page asks once, on its day, for a score from 1 to 5 and an optional comment. No name is kept: the comment is encrypted and cleared after 90 days, the score stays.
- **Satisfaction scores in the reports, on the Overview and as a notice** (#222). Reports group the scores by service, desk and operator and list the kept comments, in the CSV too; the Overview shows today's mean and low scores; a score of 2 or less sends one push to whoever views reports, never with the comment.
- **The weather on the panels** (#225). Beside the clock, a panel shows an icon, the temperature and today's range from Open-Meteo, for coordinates a location finds by searching a place. The site keeps the forecast 10–180 minutes (30 by default) and refreshes it in the background; each panel can turn it off.

### Changed

- **Every panel card says Open on your phone** (#182). The line beside the QR code read "Read on your phone", which fits a post but not a link card that opens a form or a survey.
- **A panel follows the opening hours** (#184). With nobody waiting outside the hours or on a closed day, the call's place reads "Service closed" and when the location reopens, instead of asking for a ticket the issuer refuses.
- **The console shows whom it called and asks for a name** (#204). The ticket being served shows the person's full name, the rest staying abbreviated, and a ticket issued from the console needs a full name, as at the issuer.

### Fixed

- **A desk left open overnight no longer shortens the wait estimate** (#209). A shift nobody ended already lapsed at midnight, but its desk stayed open and the estimate counted it; the daily job now closes it and the estimate counts only desks opened today.

### Security

- **Devices talk to the site over HTTPS only** (#219). ⚠ On a site without HTTPS, pairing and every panel and issuer are refused, so nobody on the network can copy a device's key or put a forged notice on a panel; Devices and Overview warn. Devices reconnect by themselves once HTTPS is on.

## [1.0.0] (2026-12-07) — `8cbfaaf`

### Added

#### Tickets and queues

- **Locations, queues, services and desks** (#4, #44, #46). A location has weekly hours (opening, last issue, closing) and closed days; its queues order their services' prefixes and priority, and each desk serves all or some queues. Every value is checked before it is written, and a deletion that would strand today's tickets is refused, saying why.
- **One service issues and calls every ticket** (#4). Tickets are numbered per location and day, inside the opening hours, with the name encrypted by `WAITCAST_ENCRYPTION_KEY` or else the `secure_auth` salt. A desk calls, calls again, finishes, marks absent or forwards, and two desks never take the same ticket.
- **The daily job** (#4, #76, #78). After midnight a day's leftovers become unattended, each past day is consolidated per location and service with no names, and tickets older than 30 days are deleted. A device unseen for a set number of days (1 to 30, default 7) is revoked, and a revoked one leaves the list 30 days later.
- **Estimates** (#11). The people ahead and an approximate wait, from the day's service times or the last day that had enough of them; with neither, nothing is shown rather than a guess.
- **Bookings as a source of tickets** (#56, #60, #111). Another plugin registers through `waitcast_register_booking_sources`. The issuer reads a booking's QR code from a handheld reader or, with Site PWA, the camera, and issues under the booked name and account. Finishing the ticket marks the booking attended.

#### Devices

- **Pairing** (#8, #13, #113). A manager makes an 8-character code, valid 10 minutes and once; the device claims it at `/waitcast/device/` and keeps a token that rotates daily. Wrong codes lock the address out for an hour, and nothing is stored in clear. Pair again gives a listed device a new key and keeps its name and settings.
- **Device health and alerts** (#8, #162). A device's last contact is written once per interval (60 s to an hour), with its version, voice, fullscreen and media cache, and the list warns of what a manager can fix. With Site PWA, managers are told when a device goes silent during opening hours, and again when it answers.

#### Issuer and follow page

- **The issuer** (#11, #16, #82). It asks how the person will be served, then the service with its estimated wait, then the full name on an on-screen keyboard with accents, and shows the ticket. It issues at most a set number a minute (1 to 60, default 6), and a closed location shows its next opening.
- **Following a ticket** (#38, #40). The ticket carries an address, also shown as a QR code, where any browser sees the people ahead, the estimate, the desk once called and what each queue is calling. The phone vibrates on the call, and the address works that day only and never shows a name.

#### Panels

- **The panel's screen** (#26, #28, #80, #96, #144, #165). It shows the call, the previous ticket, the next ones and how many wait, in four layouts, landscape or portrait, asking every 2 s and answered with a 304 while nothing changed. When nobody is being served it says to wait or to take a ticket, and it says when the site stops answering. Other plugins add layouts through `waitcast_panel_layouts`.
- **Each panel's settings** (#26, #50, #119, #121, #133, #155). Each panel sets its layout, orientation, colours (refused below 3:1 contrast), next count, repeats, names (off by default and abbreviated), logo, clock, queues, the track details and "Now playing", and the position dots.
- **Voice and chime** (#30, #52). A call plays a chime and is spoken by the device's own voice through Site PWA, repeated where the panel says so. The phrases and the chime can be changed in the settings. Sound blocked after a restart shows "Tap to turn on the sound".
- **The content a location plays** (#32, #34, #69, #98). Images, videos and music from the Media Library, and web pages, in order, narrowed by date, weekday, time and panel; a file that breaks the format rules is refused, saying why. Panels cache today's files within 1 GB and keep playing offline, picking the image version that fits their screen, and music pauses for each call.
- **Posts and web pages as cards** (#94, #100, #102, #106, #138, #140, #150, #154, #160). A card shows one post or page, or the latest ones of chosen categories, with its image, excerpt and a QR code. A web page that refuses framing plays its embeddable version or a card. A page of this site plays even when the site refuses framing. A card's picture can be uploaded or captured in the manager's browser.
- **A message on panels** (#88). A title and a short text take chosen panels' content area for 1 to 240 minutes, pausing media and music. Another plugin sends one through two filters (`docs/panel-messages.md`).

#### Console

- **The operator's console** (#20, #22, #142). `[waitcast_console]` puts it on any page. An operator chooses a desk, switches it on or off, and calls, calls again, finishes, forwards, marks absent and issues, beside the queue and the day's figures. Names show abbreviated, and the background refresh does not blink.
- **A desk for the shift** (#24, #158). On a computer, choosing a desk keeps the session until 23:59, even with All-In-One Security's forced logout, and End shift signs out. Inside the Site PWA app, the app's own sign-in rule holds and End shift only releases the desk.
- **The console in the Site PWA app** (#66, #74, #134, #136). The same console is a screen under More → Operator and fits the app on a desktop. Out of sight, it notifies the operator when a ticket reaches an empty queue, with the code and the service, never the name.
- **Push notices for a ticket tied to an account** (#68, #86). With Site PWA, the person is told once when their turn is near and again when called, with the desk and never a name. The call notice is sent at once rather than through WP-Cron.

#### Administration

- **One WaitCast page in Free Form Certificate's look** (#92, #125, #129, #148). Every screen is a section of one page, grouped Operation, Service, Screens and Settings, and listed only to whoever may open it. It takes FFC's cards, menu and buttons, with its own dark mode that FFC's decides while active.
- **Overview, Tickets and Reports** (#42, #84, #109). Overview shows each location's day and what needs a look. Tickets finds who was served on one of the last 30 days, by exact name. Reports shows the closed days per day and service, with weighted means and a CSV export.
- **Locations, Devices and Content screens** (#36, #44, #46, #48, #115, #117, #121, #123, #146). They edit a location's hours, closed days, queues, services and desks, and list devices with their state, pairing and revoking them. They order a location's screen items and music, add items through one Add menu, edit track details and fold each item's rules under it.
- **Settings** (#15, #52, #62, #64, #92, #106, #152). Tabs cover devices and issuing, panels (phrases, chime, the posts' default image) and the logo. An encryption key card shows whether the plugin's key is configured, suggests one made in the browser and lists the rotation steps.
- **Roles and the operator console section** (#20, #127, #131). "WaitCast - Operator" calls tickets, and "WaitCast - Manager" also configures. Administrators hold every capability without a role. The Operator console section lists where operators open it, with Copy and a QR code, and how to set one up.
- **Documentation** (#54, #131). WaitCast → Documentation opens with the setup steps, each read from the site and linked to its screen, and explains every screen, the console, privacy and the hooks.
- **Privacy** (#104). WaitCast suggests its paragraphs for the privacy policy. Export and Erase Personal Data reach the tickets tied to an account: erasing removes the name and the link and keeps the day's totals.

#### Foundation

- **Skeleton, guard tests and CI** (#2, #90). An inline autoloader and the sibling plugins' guards (version, floors, licence, autoloader, suppressions, uninstall, translations). Gates: PHPUnit on PHP 8.3 and 8.4, on the WordPress floor and in reverse order, plus PHPStan, PHPCS, ESLint, Stylelint, Vitest and CodeQL.
- **Updates from GitHub Releases** (#2). A tag builds the zip and publishes the release. WordPress offers it, checks its SHA-256 before installing, and "View details" shows its readme, in pt_BR where the administrator reads it.
- **Deploy to testes** (#58). Every merge into `develop` reaches the testes site over SSH, leaving out what the release zip leaves out. A smoke check on the host then verifies the version, the device route and the schema.
