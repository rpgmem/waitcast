---
paths:
  - "src/panel/**"
  - "src/content/**"
  - "src/model/content-items.php"
  - "src/rest/panel-controller.php"
  - "src/rest/content-controller.php"
  - "src/rest/alerts-controller.php"
  - "src/rest/weather-controller.php"
  - "src/rest/file-response.php"
  - "src/admin/alerts-page.php"
  - "src/admin/media-modal.php"
  - "templates/panel/**"
  - "templates/admin/alerts.php"
  - "assets/js/panel*.js"
  - "assets/js/loudness.js"
  - "assets/js/alert-tones.js"
  - "assets/js/admin-alerts.js"
  - "assets/js/admin-sound.js"
  - "assets/js/admin-media-private.js"
  - "docs/panel-messages.md"
---

# The panel and its content

This file holds the panel's rules; the class and function docblocks hold the mechanics (#469).

## Rules

- **A panel's poll is `Rest\PanelController`, and between polls it reads `Panel\Signal`** (#26, #450, #452). Every ticket write goes through `Tickets::insert()` / `claim()`, which stamp `changed_at`; a write that bypasses them leaves panels stale. A new input of the panel's ETag (`PanelController::etag()`) or of the content manifest that does not change with the clock marks its signal channel (`Signal::BOARD` / `Signal::CONTENT`), or panels see it only at the heartbeat (`Signal::HEARTBEAT`, `CONTENT_HEARTBEAT`). Device health never marks: it writes every minute. `Panel\Config` reads leniently and saves strictly; a name reaches the board only through `Config::showsName()`, abbreviated.
- **The panel's screen is `assets/js/panel.js` over `templates/panel/`** (#28). A layout is a file listed by `Panel\Layouts` (`waitcast_panel_layouts`); `d` always stays as the fallback. A value is filled into text nodes, never as markup, and the strings live in the templates, so the script holds none.
- **The panel's voice is `assets/js/panel-voice.js`** (#30). It speaks only through Site PWA's `SitePwa.speak()`, never `speechSynthesis` directly. No audio file ships: the chime is drawn, and a chime file plays only from this site (`Voice::chime()`, `Voice::local()`); a phrase is kept only with `{{ticket}}` (`Voice::phrase()`). A sector is spoken by its name, never its code (#568, #589): the board's `sector` is set only where the code shows the sector (`Codes::shown()`), and a phrase without `{{sector}}` says it first. "Where it is" (`place`) is shown, never spoken. A refused value on the settings screen keeps the stored one and says why (`add_settings_error`). A call Site PWA took and could not say (`failed` or a throw, never `denied`, `cancelled` or `unsupported`) is counted for the health report as `voice_failures`, and raises `voice_failed` on Devices for an hour (#602).
- **The volumes are global, on Devices → Panel defaults → Sound** (#283, #320, #562). The voice and the emergency tones play at full scale: speech synthesis can only be lowered, so the voice is the reference the device is set by. `call_volume` is a stored key that now holds the chime alone. The content volume never exceeds `Settings::contentCap()`, enforced by `Settings::sanitize()` and live by `assets/js/admin-sound.js`.
- **A location's content is `Model\ContentItems`** (#32). An item is a Media Library file or a URL, never both; its date range and time window are wall-clock. `Content\Media::check()` refuses anything but H.264, an unread codec included, each refusal naming its rule; `Media::codec()` reads the file again because WordPress 6.8's getID3 names no MP4 codec. The fixtures under `tests/fixtures/media` are real files, so the codec strings are WordPress's, not a test's. `Content\Schedule::manifest()` builds a panel's day and plays a post once per panel (#261, #303). `waitcast/v1/content` is behind `waitcast_manage_content`.
- **A panels-only file is `Content\PrivateMedia`** (#255). It reaches a panel only through `GET panel/media/<item>`, which answers a paired panel whose manifest today holds the item, and only that attachment's own files (`Rest\FileResponse`, `no-store`). The `.htaccess` deny is measured, never assumed (`PrivateMedia::refresh()`), and an exposed folder disables Panels only and raises a line in Needs a look. A manager previews through `content/media` with the REST nonce in the address, because an `<img>` sends no header. `PrivateMedia::move()` puts back what it moved when a step fails. Uninstall keeps the files and their rule. The modal's side is `Admin\MediaModal` and `assets/js/admin-media-private.js`, which decide nothing about who may see a file: `PrivateMedia` hides it from everyone else in the modal, the REST attachment list and the attachment page.
- **The panel's content player is `assets/js/panel-content.js`** (#34). Without Cache Storage (no HTTPS) it plays from the site, nothing offline, and leaves panels-only files out. A health field is added through `device.report()`; every time in the health report becomes an instant on the server (`DeviceHealth::report()`), so none comes from the device's clock (#238, #281). Only an unanswered poll lights the `net` glyph; a site error does not.
- **A download is checked by size and type, never by a hash** (#243, `matches()`): an image by type only, because an optimizer or CDN may serve it smaller. A stuck item is skipped, never left to empty the screen (`STALL_AFTER`, `revive()`, #256).
- **Every sound file is normalised through `assets/js/loudness.js`** (#284, #318, #324), the one measurement for the content and a chime file, so the target and the caps are one. The gain, the makeup and the measurement's `METHOD` travel with the cached file as headers; a change to the measurement bumps `METHOD`, and a stale file is measured again from the cache (`remeasure()`), never downloaded again. A routed element stays at full volume and its level goes on the last node (`amplify()`, `setLevel()`), which is what makes the level work on iOS (#301).
- **A card is made with `doc.importNode()`, never `content.cloneNode()`** (#256): a clone stays in the template's windowless document, where an image never loads.
- **A panel protects its screen** (#239, #276). The layout orbits within its margin on every layout, with no setting, and never while a call is lit (`orbit()`). With `dark_closed` the closed phase blacks the screen out; the wake lock stays, because a browser cannot switch a TV off. The call block rests after `highlightFor()`, counted from the end of the voice.
- **Calls queue on the panel** (#543). The board's `calls` are the calls of the last `Board::RECENT_CALLS` seconds, oldest first; `panel.js` queues the keys it had not seen and shows one at a time, each until `AFTER_SOUND` past `waitcast:speaking` false (`SHOW_CAP` at most), so the voice never has to cut one; a call again of a ticket still queued is ignored. Anything else the panel announces, such as a new-ticket alert, joins that queue after the calls.
- **A new-ticket alert is `Panel\Wake`** (#545). It listens to `waitcast_ticket_changed` and raises an alert per panel whose queues were idle (`Wake::idle()`, from the ticket rows' `changed_at`, never a table of its own); the board carries it for `Wake::FRESH` seconds. A console ticket or a carried one never alerts, and a forward never alerts a panel that shows the queue it left. The text is global (`Settings::wakeText()`), the switches and the idle minutes per panel (`Config`). On the panel it is an entry of the call queue (`advance()`): a call drops it, a message holds it, `WAKE_STALE` ends it; its sound is `WAKE_NOTES`, drawn, never the chime or a chime file. A console shows the same alert only with `Settings::consoleWake()` on, at a desk serving the ticket's queue and never to the operator who moved it (`Wake::forConsole()`, #547), with the same notes: in the free card's status's place with Call next kept, and only the notes while the desk serves (#551).
- **A panel message is `Panel\Messages`** (#88): plain, short, never a name, under `waitcast_manage_content` checked inside `send()` whoever calls. It plays the chime once, never the voice. Another plugin uses `docs/panel-messages.md` (`Messages::API_VERSION`). Send-now only, by decision.
- **A panel's diagnostic card is `Panel\Diagnostics`** (#292), under `waitcast_manage_devices` checked inside `show()` / `hide()`; `assets/js/panel-diagnostic.js` never shows the token. Command only, by decision.
- **A sound test is `Panel\SoundTest`** (#321): `send()` checks the capability, the panel, the kind and the levels (the content at most `Settings::contentCap()`) whoever calls. Content is tested on a panel only.
- **Alerts is one section, `Admin\AlertsPage`** (#286): either capability opens it (`Menu::held()`), each kind is sent and ended only with its own, checked again inside `Messages::send()` and `Emergency::sendTo()`. The old `section=messages` and `emergency` addresses open it (`Menu::ALIASES`). `assets/js/admin-alerts.js` is optional: without it every field shows and works.
- **An emergency notice is `Panel\Emergency`** (#215), beside the message and not a mode of it. Sending needs `waitcast_send_emergency`, never implied by managing content, checked inside `send()`. A level's slug (#217, `Emergency::levels()`) is stored and names the colour class and the tone, so it never renames; a notice without one reads as `DEFAULT_LEVEL`. The tones are `assets/js/alert-tones.js` (#253): never the call's chime, the site's chime file or the fire-alarm evacuation pattern.
- **The weather is `Panel\Weather`** (#225): a panel's poll never waits on the network, and Open-Meteo receives the coordinates and nothing else.
