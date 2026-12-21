# WaitCast

**Digital signage for any room, corridor or lift, on the screens you already have.** Add service tickets when a reception needs them.

WaitCast turns any TV or monitor with a browser into a screen you run from WordPress: a waiting room, a corridor, a lift, a canteen, a lobby. Pair the screen with an 8-character code, pick what it plays and when, and it keeps playing even when the connection drops. When a reception also needs to call people, the same screens call service tickets.

![A lobby panel playing an image, a video with subtitles, a post with its QR code, a page of the site and a countdown, with the headlines ticker, the weather and the clock](docs/screenshots/1-signage.gif)

**Requires** WordPress 6.8 or later and PHP 8.3 or later · **License** AGPLv3 or later

## What a panel plays

* **Images**: up to 15 MB as uploaded. Each panel downloads the version that fits its screen. Shown whole or filling the screen, with an optional title and text over them, on a band or a gradient.
* **Videos**:
  * format: MP4 (H.264), up to 50 MB, 4 minutes and 1920 px;
  * text: a title and text over the video, for the first seconds, the whole video or as an opening card;
  * subtitles: from `.srt` or `.vtt`, found by the file's name;
  * vertical video: a phone video shot upright fills the screen with a blurred copy of itself;
  * sound: plays muted under the music, or with its own sound.
* **Music**: MP3 or M4A, up to 20 MB, in its own list.
  * tracks fade into one another, and loudness is evened to −18 LUFS, so no track jumps out;
  * the name, artist and album can show on screen.
* **Web pages**: shown live. When a site refuses to be shown inside another, the panel uses the player the site offers (a YouTube video, say), or a card with the page's picture and a QR code. A page of your own site always shows.
* **Posts**: the latest posts of chosen categories, or a single post or page, as a card with the featured image and a QR code to read it on the phone.
* **Cards of your own**:
  * a link card with a QR code (a survey, a form, the Wi-Fi);
  * text only;
  * a countdown to a date.
* **A headlines ticker** of the latest posts, along the bottom.
* **An agenda** of upcoming events, with Free Form Certificate.
* **Around the content**: the clock, the local weather and your logo.

![A portrait panel in a lift: an upright image, a phone video on a blurred backdrop, a text card and a Wi-Fi link card](docs/screenshots/2-portrait.gif)

## When each item plays

* **Schedule**: every item can be limited to some dates, weekdays, a time of day or some panels.
* **Opening hours**: an item can play only during opening hours, only before opening, only after closing, or only while people are waiting.
* **Timing and order**: each item stays 1 second to 1 hour on screen, and the lists are ordered with arrows.
* **Several locations**: content can be copied to other locations.

| Content | Rules |
| --- | --- |
| ![The content a location's panels play, in order](docs/screenshots/7-content.png) | ![One item's rules: seconds, dates, times, when it plays and how often](docs/screenshots/8-rules.png) |

## Messages and emergencies

* **A message** takes the content area for 5 to 60 minutes: a passing announcement.
* **An emergency notice**:
  * takes the whole screen of one panel, one location or every location;
  * shows in its Civil Defence level's colour (green to purple), with a tone of its own;
  * from orange up, the panel also reads it aloud.

![A message over the content, then emergency notices at the yellow and red levels](docs/screenshots/3-alerts.gif)

## Made for screens nobody watches

* **Offline**: the media is kept on the device, so a lost connection does not stop the panel. It follows the site's clock, not the device's.
* **Screen care**: the layout drifts slowly, so nothing burns into the screen. Outside opening hours the screen goes dark, with a dim clock, and lights an hour before opening.
* **Monitoring**:
  * Devices shows which panels are offline, short of storage or failing a file;
  * with Site PWA, managers get a phone notice when a panel stops answering;
  * a diagnostics card can be shown on any panel.
* **Shape**: landscape or portrait. Four layouts, one of them content only.

![Devices: each paired panel and issuer, its state, storage and what needs a look](docs/screenshots/9-devices.png)

## What it does not do

* **No layout designer.** You choose one of four layouts; you do not draw zones.
* **It cannot switch a TV on or off.** Use the TV's own timer or a smart plug; WaitCast darkens the screen outside opening hours.
* **No TV channels.** A live stream plays only through the embeddable player of a site that allows it, and only while online.
* **No video conversion.** A video in another format is refused when added; convert it to MP4 (H.264) first.
* **Live web pages need the connection.** Offline, the panel skips them and keeps playing their card.
* **Sound needs one tap after the screen restarts**, because browsers block sound until someone touches the page. A Chrome setting can allow it ahead.
* **Panels show; they are not touched.** Interaction happens on the phone, through the QR codes.
* **iPhone and iPad as panels**: the page cannot set the volume; set it on the device.
* **HTTPS is required.**

## Service tickets, when you need them

The same screens can call people.

* **Issuer**: a tablet or totem issues the ticket, general or priority, with a QR code that follows it on the phone.
* **Panel**: calls the ticket aloud, with a chime, between the content.
* **Console**: the operator calls the next ticket from a browser.
* **Optional extras**:
  * estimated waits;
  * tickets from bookings;
  * printed tickets;
  * daily reports;
  * access control at the door.

A ticket's name is encrypted and deleted after 30 days.

![The issuer gives a ticket, the phone follows it, the operator calls it from the console and the panel calls it](docs/screenshots/4-tickets.gif)

| Issuer | Console |
| --- | --- |
| ![The issuer's first step](docs/screenshots/5-issuer.png) | ![The operator's console at a desk](docs/screenshots/6-console.png) |

![Reports: daily figures for a period](docs/screenshots/10-reports.png)

## Works with, never requires

* **Site PWA**: fullscreen, a screen that stays on, the voice and phone notices.
* **Free Form Certificate**: the events agenda, tickets from bookings and access control.
* **The REST API**: lets another system manage the content and the panels.

[Site PWA](https://github.com/rpgmem/site-pwa) and [Free Form Certificate](https://github.com/rpgmem/ffcertificate) are optional. The pictures show invented data, taken by `.github/scripts/screenshots/` from a throwaway site.

## Install

1. Download `waitcast-X.Y.Z.zip` from the [latest release](https://github.com/rpgmem/waitcast/releases/latest).
2. In WordPress, go to Plugins → Add New → Upload Plugin, choose the zip and activate it. Updates then arrive through WordPress's own update screen.
3. Open WaitCast → Documentation: its Getting started steps walk through the encryption key, a location, its services and desks, and pairing a panel and an issuer.

The design record and the roadmap are in [#1](https://github.com/rpgmem/waitcast/issues/1) and [#164](https://github.com/rpgmem/waitcast/issues/164); the changes are in [`CHANGELOG.md`](CHANGELOG.md).

## Development

```bash
composer install && npm ci
vendor/bin/phpunit --testsuite unit
vendor/bin/phpstan analyse --no-progress
vendor/bin/phpcs
npm run lint
npm run test:coverage
npm run build   # after editing assets/css or assets/js
```

The functional suite needs MySQL; the conventions, the quality gates and the release steps are in [`CLAUDE.md`](CLAUDE.md).
