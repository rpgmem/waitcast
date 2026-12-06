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
<p><?php esc_html_e( 'Opening hours are set per weekday: when the location opens, when the last ticket is issued and when it closes, which leaves time for the queue to empty. A location with no hours is always open; once a day has hours, a weekday without them is closed. Closed days take a date, such as a holiday.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A queue groups services and decides how priority tickets are ordered against general ones: always first, or one after a number of general tickets. A service is what a person comes for, and its prefix starts the ticket\'s code. A desk serves the queues it is given: all their tickets, priority ones only, or one service.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A deletion that would break the day is refused: a queue with services or waiting tickets, a service a desk is narrowed to or whose tickets wait, and a desk an operator holds today.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'When a plugin offers bookings, such as Free Form Certificate\'s personal calendars, each service shows a Booking calendar. At the issuer, I have a booking reads the code from a handheld reader, or from the device\'s camera where Site PWA can use it; after choosing general or priority service, the person gets a ticket under the booked name for the linked service, with no name to type; with no service linked, or several, the person chooses one. Finishing that ticket at a desk marks the booking attended; Absent records nothing.', 'waitcast' ); ?></p>
