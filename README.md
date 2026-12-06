# WaitCast

A WordPress plugin for **service tickets and digital signage**. A kiosk issues the ticket, a panel calls it between scheduled media, and an operator's console calls the next one. It serves any reception; [Free Form Certificate](https://github.com/rpgmem/ffcertificate) can feed it tickets from bookings, and [Site PWA](https://github.com/rpgmem/site-pwa) gives the devices fullscreen, an always-on screen and the voice.

**Status:** in development. The design record and the roadmap are in [#1](https://github.com/rpgmem/waitcast/issues/1); nothing is released yet.

**Requires** WordPress 6.8 or later and PHP 8.3 or later · **License** AGPLv3 or later

## What it will do

- **Issuer:** a paired tablet or totem where a person picks the profile and the service, types the name and gets a ticket with a QR to follow it. A booking's QR fills the data in.
- **Panel:** a paired screen, landscape or portrait, that plays images, videos and pages on a schedule, and calls tickets in one of four layouts, with the device's own voice. A panel can also run content only.
- **Operator's console:** a shortcode where a signed-in operator calls the next ticket, finishes, marks absent or forwards it.
- **Reports:** daily figures by location and service, with CSV export. Individual tickets are deleted after 30 days.

## Development

```bash
composer install && npm ci
vendor/bin/phpunit --testsuite unit
vendor/bin/phpstan analyse --no-progress
vendor/bin/phpcs
npm run lint
```

The conventions are in [`CLAUDE.md`](CLAUDE.md).
