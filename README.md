# WaitCast

A WordPress plugin for **service tickets and digital signage**. An issuer hands out the ticket, a panel calls it between scheduled media, and an operator's console calls the next one. It serves any reception, on the tablets and TVs it already has.

![A panel calling a ticket beside the content it plays](docs/screenshots/1-panel.png)

**Requires** WordPress 6.8 or later and PHP 8.3 or later · **License** AGPLv3 or later

## What it does

- **Issuer:** a paired tablet or totem where a person picks general or priority service and the service, types the name and takes a ticket with a QR code to follow it on the phone. A booking's QR code fills the details in.
- **Panel:** a paired TV, landscape or portrait, that calls tickets in one of four layouts with the device's own voice and a chime. Between calls it plays images, videos, music, web pages and posts on a schedule, kept on the device so a lost connection does not stop it. A panel can also run content only.
- **Console:** a shortcode (and a Site PWA screen) where a signed-in operator takes a desk for the shift and calls, calls again, finishes, marks absent or forwards a ticket.
- **Estimates:** the people ahead and an approximate wait, on the issuer and on the follow page.
- **Reports:** daily figures per location and service, with a CSV export. A ticket's name is encrypted and deleted after 30 days; the reports never keep one.

Devices pair with an 8-character code and need no account. [Site PWA](https://github.com/rpgmem/site-pwa), when active, gives them fullscreen, a screen that stays on, the voice and push notices; [Free Form Certificate](https://github.com/rpgmem/ffcertificate) can feed tickets from its bookings. Neither is required.

| Issuer | Console |
| --- | --- |
| ![The issuer's first step](docs/screenshots/2-issuer.png) | ![The operator's console at a desk](docs/screenshots/3-console.png) |

| Overview | Content |
| --- | --- |
| ![The admin overview](docs/screenshots/4-overview.png) | ![The content a location's panels play](docs/screenshots/5-content.png) |

![Reports: daily figures for a period](docs/screenshots/6-reports.png)

The screenshots show invented data.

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
