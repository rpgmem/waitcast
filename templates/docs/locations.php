<?php
/**
 * Documentation topic: locations, queues and desks.
 *
 * Included by templates/admin/documentation.php.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<p><?php esc_html_e( 'WaitCast → Locations lists every location with its opening hours, services, desks and the closed days ahead. A new location starts with one queue for every service, as most receptions need.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A location\'s name is shown on the panels, the issuer and the page that follows a ticket. A location switched off keeps its settings and its figures but issues no ticket.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The Weather card on the General tab sets where the weather on the panels comes from. Search a place types a city or neighbourhood and lists what Open-Meteo knows by that name; picking one fills Place, Latitude and Longitude, which you can still change. Left empty, the location\'s panels show no weather. Open-Meteo receives the coordinates and nothing else.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Opening hours are set per weekday: when the location opens, when the last ticket is issued and when it closes, which leaves time for the queue to empty. A location with no hours is always open; once a day has hours, a weekday without them is closed. A location\'s closed days take a date on which only it issues no ticket.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Holidays, below the list of locations, close every location at once. Each takes a date, a kind and an optional name: a holiday or an optional holiday. The list shows the two kinds apart, and both close the queue: the issuer refuses tickets and the panels say the service is closed.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'When Free Form Certificate is active, its global holidays are WaitCast\'s holidays, so a site keeps one list: the Holidays card shows them without the add and remove buttons, and says to edit them in Free Form Certificate under Scheduling → Settings → General. WaitCast\'s own list is kept meanwhile and applies again if Free Form Certificate is deactivated.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A queue groups services and decides how priority tickets are ordered against general ones: always first, or one after a number of general tickets. A service is what a person comes for, and its prefix starts the ticket\'s code. A desk serves the queues it is given: all their tickets, priority ones only, or one service.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The ↑ and ↓ buttons in Order move a queue, a service within its queue or a desk one place, and save the new order at once, leaving anything typed and not yet saved on the tab as it was. The console lists the desks in that order, and the issuer offers the services in it.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A service\'s Wait target (minutes) is how long a ticket may wait for its call and count as within target in the reports; 0 follows the Wait target in Settings.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A service\'s Card colour paints its tickets on the panels: the call while it is lit and each of the next tickets. Panel colour (default), the dashed ring, keeps each panel\'s own accent; a swatch or Another colour, picked in the colour field, gives every panel of the location the same colour for that service. The text on the card is black or white, whichever reads better, and the sample beside the swatches shows it. The previous ticket and the resting call keep the panel\'s look.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The Desks tab also lists the accounts that may call tickets, under Operators of this location. An operator ticked at one or more locations chooses only among their desks on the console, so a branch\'s operators never take the head office\'s desks; an operator ticked at no location chooses anywhere. It narrows the console only, not the managers\' screens.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A deletion that would break the day is refused: a queue with services or waiting tickets, a service a desk is narrowed to or whose tickets wait, and a desk an operator holds today. A desk left for a pause reads Free, with who is on the pause, why and since when, until someone takes it.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'When a plugin offers bookings, such as Free Form Certificate\'s personal calendars, each service shows a Booking calendar. At the issuer, I have a booking reads the code from a handheld reader, or from the device\'s camera where Site PWA can use it; after choosing general or priority service, the person gets a ticket under the booked name for the linked service, with no name to type; with no service linked, or several, the person chooses one. Finishing that ticket at a desk marks the booking attended; Absent records nothing.', 'waitcast' ); ?></p>
