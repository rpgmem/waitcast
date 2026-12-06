=== WaitCast ===
Contributors: rpgmem
Tags: queue, tickets, digital signage, kiosk, reception
Requires at least: 6.8
Tested up to: 7.1.5
Stable tag: 0.1.0
Requires PHP: 8.3
License: AGPLv3 or later
License URI: https://www.gnu.org/licenses/agpl-3.0.html

Service tickets and digital signage: a kiosk issues the ticket, a panel calls it between scheduled media, and an operator's console calls the next one.

== Description ==

WaitCast runs a reception's queue and its screens from WordPress. A paired kiosk issues tickets, a paired panel calls them with the device's own voice while it plays scheduled images, videos and pages, and a signed-in operator calls the next ticket from a console placed with a shortcode. A panel can also run content only, where there is no service desk.

The plugin is in development and has no release yet. WaitCast → Documentation, the last entry of its menu, opens with the setup steps, each marked done or to do from the site as it is, and explains every screen.

== Installation ==

1. Download `waitcast-X.Y.Z.zip` from the latest GitHub release.
2. In WordPress, go to Plugins → Add New → Upload Plugin, choose the zip and activate it.
3. Go to WaitCast → Encryption key and copy the suggested `WAITCAST_ENCRYPTION_KEY` line into `wp-config.php`. Until then, names are encrypted with WordPress's `secure_auth` salt, which works but makes the names of the last 30 days unreadable if the salts change. Adopting the key later loses nothing, and the card there lists the steps to rotate it.
4. Put `[waitcast_console]` on a page for the operators, and give each one the "WaitCast - Operator" role. They choose a desk there at the start of the shift, and their session then lasts until 23:59, even with All-In-One Security's forced logout on.

== Changelog ==

See `CHANGELOG.md` in the plugin's repository.

== Upgrade Notice ==

= 0.1.0 =
In development: the plugin installs and updates itself from GitHub, and does nothing else yet. See CHANGELOG.md.
