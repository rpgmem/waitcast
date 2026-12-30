# WaitCast REST API for external services

An external service (a school system, a scheduling tool, a content pipeline) manages what WaitCast's panels show through the routes below (#326). **WaitCast is the source of truth**: every record lives in WaitCast and every rule is checked there, whoever calls. A service reads and sends commands; it never holds state WaitCast depends on.

## Authentication

- **An Application Password is mandatory.** Create one in Users → Profile → Application Passwords and send it as HTTP Basic auth (`Authorization: Basic base64(login:password)`). A cookie and a REST nonce are the admin screens' way in, not part of this contract.
- **HTTPS only.** WordPress offers Application Passwords only on a site served over HTTPS (or one whose environment type is `local`).
- **One dedicated WordPress account per service**, never a person's account and never an administrator. Name the password after the service; WordPress shows when it was last used, and revoking it cuts that service alone.
- **The role decides what the service may do:**

  | Role | Holds | For |
  | --- | --- | --- |
  | WaitCast - Integration (`waitcast_integration`) | `read`, `upload_files`, `waitcast_manage_content`, `waitcast_manage_devices` | Every service |
  | WaitCast - Integration - Emergencies (`waitcast_integration_emergency`) | The above plus `waitcast_send_emergency` | Only a service that must raise an emergency notice |

  An emergency takes over every panel it reaches, so a password that may send one is kept apart: a leaked password of an ordinary integration can never do it.

## Errors

A refusal is WordPress's REST error shape, `{ "code": "…", "message": "…", "data": { "status": N } }`:

- `401` no account (a missing or wrong password);
- `403` an account without the capability;
- `404` a record that does not exist (or a device that is not a panel);
- `400` a value a rule refused; where the rule names a field, `data.key` holds it.

Every answer carries `Cache-Control: no-store`.

## Stable routes

These are the contract. A stable route keeps its address, its parameters and the fields it answers; a field may be added, never removed or renamed without a deprecation cycle announced in `CHANGELOG.md`. `IntegrationApiTest` holds this list to the routes WaitCast registers. Any other route under `waitcast/v1` serves WaitCast's own screens and devices and may change without notice.

### Locations

| Method | Route | Does |
| --- | --- | --- |
| `GET` | `/waitcast/v1/locations` | Every location: `id`, `name`, `active`. Locations are created and edited on the admin only. |

### Content (what the panels play)

| Method | Route | Does |
| --- | --- | --- |
| `GET` | `/waitcast/v1/content` | `?location_id=` — the location's items in play order, with `bytes`, `limit` and `over_limit` for the panels' cache. |
| `POST` | `/waitcast/v1/content` | `?location_id=` — add an item; it goes last. Answers the item. |
| `PUT` | `/waitcast/v1/content/{id}` | Change an item's fields. Answers the item. |
| `DELETE` | `/waitcast/v1/content/{id}` | Remove an item (`204`). The file stays in the Media Library. |
| `POST` | `/waitcast/v1/content/order` | `location_id`, `ids` — the location's items in the order given. |
| `POST` | `/waitcast/v1/content/play-order` | `location_id`, `play_order` and/or `music_order`: `sequential` or `random`. |
| `POST` | `/waitcast/v1/content/media/{id}/protect` | Move an attachment the account uploaded, or may edit, into the panels-only folder, where only a paired panel playing it can download it. |
| `POST` | `/waitcast/v1/content/media/{id}/release` | Move a panels-only attachment the account uploaded, or may edit, back to the Media Library, into the current month's folder under a name from its title, so it has a public address again. |

An item's fields are the ones the Content screen edits: `kind` (`image`, `video`, `music`, `page`, `link`, `post`, `figures`, `countdown`, `text`, `ticker`, `agenda`), `attachment_id` or `url`, `duration`, `reload`, the schedule (`starts_on`, `ends_on` as `Y-m-d`; `weekdays`; `time_from`, `time_to` as `H:i`, all in the site's timezone), `panels` (a comma list of the location's panel ids, empty for every panel), the post fields (`post_id`, `post_count`, `post_offset`, `post_days`, `post_categories`, `post_show`), the card and caption fields (`card_image`, `card_style`, `card_fallback`, `image_fit`, `caption_title`, `caption_text`, `caption_place`, `caption_ground`, `caption_show`), a video's subtitles (`subtitle_id`, `subtitle_color`, `subtitle_size`, `subtitle_when`), the agenda fields (`agenda_schedules`, `agenda_spaces`, `agenda_audiences`, `agenda_days`, `agenda_count`, `agenda_show`; an agenda needs Free Form Certificate), `play_when`, `waiting_min`, `video_sound`, `countdown_at`, `countdown_show`, `frequency` and `frequency_every`. A refused value answers `400` naming its rule; a file that breaks the format rules (an HEVC video, a file over the size limit) is refused the same way.

**Adding a file** is WordPress's own route: `POST /wp/v2/media` with the file (multipart `file`, or the raw body with `Content-Disposition`), which `upload_files` allows. Then add an item with its `attachment_id`. For a file only the panels should reach, send the multipart field `waitcast_panels_only=1` beside the file, which stores it in the panels-only folder under a random name from the start; or call `/content/media/{id}/protect` afterwards, which moves it (a raw-body upload can only take this second way).

### Devices and panels

| Method | Route | Does |
| --- | --- | --- |
| `GET` | `/waitcast/v1/devices` | `?location_id=` (optional) — each device with `kind`, `label`, `location_id`, `last_seen_at`, `online`, `health` and `warnings`. |
| `POST` | `/waitcast/v1/pairings` | `kind` (`panel` or `issuer`), `location_id`, `label` — a pairing code, valid for 10 minutes and shown in this answer only. |
| `GET` | `/waitcast/v1/devices/{id}/panel` | A panel's configuration, the same values a save answers. |
| `POST` | `/waitcast/v1/devices/{id}/panel` | Change a panel's configuration: the keys given, each checked, over the stored ones. Answers what was saved. |
| `POST` | `/waitcast/v1/devices/{id}/revoke` | Revoke a device; its token stops working at once. |
| `POST` | `/waitcast/v1/devices/{id}/sound-test` | `what` (`voice`, `chime`, `content`, `emergency`), `chime` (50–100), `content` (30–80) — the panel plays that sound once (`202`). |

A panel's configuration keys are `layout`, `orientation`, `accent`, `background`, `next_count`, `repeat`, `highlight`, `names`, `queues` (ids of the location's queues, empty for every one) and the switches `logo`, `clock`, `weather`, `track_title`, `track_artist`, `track_album`, `now_playing`, `dots_media`, `dots_posts`, `dark_closed`, `priority_badge`, `show_service` (off for a new panel) and `show_place`. An accent and a background below 3:1 of contrast are refused together.

### Messages and emergency notices

A message is a title and a short text that panels show over everything but a call, for 1–240 minutes; a new one replaces what a panel shows. An emergency notice takes over the whole screen at a level of the Civil Defence scale, with its own tone. Each is sent, listed and ended with its own capability: a message with `waitcast_manage_content`, a notice only with `waitcast_send_emergency` (the Integration - Emergencies role).

| Method | Route | Does |
| --- | --- | --- |
| `GET` | `/waitcast/v1/messages` | The messages showing now: `id`, `title`, `body`, `until`, `sent_at`, `source` and the `panels` each reached. |
| `POST` | `/waitcast/v1/messages` | `panels` (active panel ids), `title` (up to 80 characters), `body` (optional, up to 280), `minutes` (1–240), `source` (optional, `[a-z0-9_]{1,20}`, default `api`) — `201` with the message as listed. Unknown panels are left out; none left is a `400`. |
| `DELETE` | `/waitcast/v1/messages/{id}` | End a message on every panel it reached (`204`; `404` when none shows with that id). |
| `GET` | `/waitcast/v1/emergencies` | The notices showing now: `id`, `level`, `title`, `body`, `until`, `sent_at`, and where each shows: `everywhere`, `locations`, `panels`. |
| `POST` | `/waitcast/v1/emergencies` | `everywhere` (boolean), or `locations` and/or `panels`; `level` (`green`, `yellow`, `orange`, `red`, `purple`), `title`, `body` (optional), `minutes` (1–240) — `201` with the notice as listed. A panel of a chosen location is covered by the location. |
| `DELETE` | `/waitcast/v1/emergencies/{id}` | End a notice wherever it shows (`204`; `404` when none shows with that id). |

Text is shown plain: markup is removed and runs of blanks become one space.

## Not in this contract

Tickets and calling, locations' hours, queues, services and desks, and reports stay on the admin screens.

There are no webhooks, by decision (#326): a service that needs to know a device stopped answering reads `GET /devices`, whose `online` and `warnings` are what the Devices screen shows, and WaitCast already tells its managers through push notices when Site PWA is active. Webhooks are reconsidered when a service shows a need polling cannot meet.
