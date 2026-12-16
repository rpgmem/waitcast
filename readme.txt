=== WaitCast ===
Contributors: rpgmem
Tags: queue, tickets, digital signage, kiosk, reception
Requires at least: 6.8
Tested up to: 7.2
Stable tag: 1.7.0
Requires PHP: 8.3
License: AGPLv3 or later
License URI: https://www.gnu.org/licenses/agpl-3.0.html

Service tickets and digital signage: a kiosk issues the ticket, a panel calls it between scheduled media, and an operator's console calls the next one.

== Description ==

WaitCast runs a reception's queue and its screens from WordPress, on the tablets and TVs the reception already has. Devices pair with an 8-character code and need no account.

* **Issuer:** a tablet or totem where a person picks general service or a priority level (aged 80 or over, the other priority groups) and the service, types the name, and takes a ticket with a QR code that follows it on the phone. A booking's QR code fills the details in.
* **Panel:** a TV, landscape or portrait, that calls tickets in one of four layouts with the device's own voice and a chime. Between calls it plays images, videos with titles and subtitles, music, web pages, links, posts, text, figures, countdowns, a headlines ticker and an agenda of Free Form Certificate's events on a schedule, kept on the device so a lost connection does not stop it. A panel can also run content only.
* **Console:** a page where a signed-in operator takes a desk for the shift and calls, calls again, finishes, marks absent, returns to the queue, reclassifies or forwards a ticket, and, where the location allows, closes the day early. With Site PWA it is also a screen of the app.
* **Estimates:** the issuer and the follow page show the people ahead and an approximate wait, from the day's service times.
* **Reports:** daily figures per location and service, with a CSV export. A ticket's name is encrypted and deleted after 30 days; the reports never keep one.
* **Access control:** an issuer, or an operator on the console, records who enters: the name, the CPF or RF, the e-mail and a photo, as each issuer asks. The records are encrypted, kept 90 to 366 days and read masked by the Auditor role alone, and a recurring visitor is found by the CPF or RF. Needs Free Form Certificate, which keeps the audit.

Site PWA, when active, gives the devices fullscreen, a screen that stays on, the voice and push notices: to a signed-in person when their ticket is near, called or back in the queue, and to managers when a device stops answering. Free Form Certificate can feed it tickets from its bookings. Neither is required.

Another system can manage the content and the panels through the REST API, signing in with an Application Password of an account kept for it, with the WaitCast - Integration role. WaitCast keeps every record and applies every rule; the other system only reads and sends commands.

WaitCast → Documentation, the last entry of its menu, opens with the setup steps, each marked done or to do from the site as it is, and explains every screen.

== Installation ==

1. Download `waitcast-X.Y.Z.zip` from the latest GitHub release.
2. In WordPress, go to Plugins → Add New → Upload Plugin, choose the zip and activate it.
3. Go to WaitCast → Encryption key and copy the suggested `WAITCAST_ENCRYPTION_KEY` line into `wp-config.php`. Until then, names are encrypted with WordPress's `secure_auth` salt, which works but makes the names of the last 30 days unreadable if the salts change. Adopting the key later loses nothing, and the card there lists the steps to rotate it.
4. Put `[waitcast_console]` on a page for the operators, and give each one the "WaitCast - Operator" role. They choose a desk there at the start of the shift, and their session then lasts until 23:59, even with All-In-One Security's forced logout on.

== Screenshots ==

1. A panel in layout A: the content on the left, and the call, the previous ticket and the next ones on the right.
2. The issuer's first step: general service, each priority level, or a booking's QR code.
3. The operator's console at a desk, serving a ticket.
4. The admin overview: today's figures per location and what needs a look.
5. The content a location's panels play, in order, with each item's rules.
6. Reports: daily figures for a period, with a CSV export.

== Changelog ==

See `CHANGELOG.md` in the plugin's repository.

== Upgrade Notice ==

= 1.7.0 =
New panel content: text only, a headlines ticker and an agenda of Free Form Certificate's events (needs FFC 7.6.0). Cards can lay text over the picture; videos take a title and subtitles. A booking nobody came for is reported to its source. Details in CHANGELOG.md.
