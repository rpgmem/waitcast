<?php
/**
 * Documentation topic: how WaitCast works.
 *
 * Included by templates/admin/documentation.php.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WaitCast\Admin\DocMarkup;

DocMarkup::lead( __( 'A location is one reception, with its own opening hours, queues, services, desks and screens.', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Issuer', 'waitcast' )  => __( 'A tablet or totem paired to the location, where people take a ticket.', 'waitcast' ),
		__( 'Panel', 'waitcast' )   => __( 'A screen paired to the same location, which calls the ticket aloud. With layout D it runs content only, where there is no service desk.', 'waitcast' ),
		__( 'Console', 'waitcast' ) => __( 'Where an operator at a desk calls the next ticket.', 'waitcast' ),
	)
);

DocMarkup::heading( 'how-it-works', 'ticket', 'ticket', __( 'A ticket\'s path', 'waitcast' ) );
DocMarkup::steps(
	array(
		__( 'The issuer asks for general service or a priority level, the service and the person\'s full name.', 'waitcast' ),
		__( 'It shows the ticket with a QR code. Scanning it opens a page on the person\'s phone that follows the ticket: where it stands in the queue, and the desk once it is called.', 'waitcast' ),
		__( 'The panel calls the ticket aloud and the operator serves it at the desk.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'The issuer shows the logo set in Settings → General (the site\'s logo unless another is chosen) beside the location.', 'waitcast' ),
		__( 'Where a booking source is set up, the first step also offers to read the booking\'s QR code, which fills in the person\'s details.', 'waitcast' ),
		__( 'The follow link is valid on the ticket\'s day only.', 'waitcast' ),
		__( 'The follow page updates by itself: it asks the site as soon as the location\'s queue moves, and at least every 5 minutes. Once the ticket is finished it stops asking; a ticket marked absent keeps being followed, because it can be returned to the queue.', 'waitcast' ),
		__( 'When it cannot ask, the page keeps the last figures, greyed with **Information may be out of date.**, and says why at the top: **No connection** when the phone is offline, at once, or **Site unavailable** when the site has not answered three times in a row.', 'waitcast' ),
		__( 'The ticket\'s card takes its service\'s colour, as on the issuer, or the accent set in Settings → General → Follow page; a priority ticket carries its level\'s mark, as on the console.', 'waitcast' ),
	)
);

DocMarkup::heading( 'how-it-works', 'people', 'users', __( 'Devices and people', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'Devices have no WordPress account: each is paired once with a code and keeps a token of its own.', 'waitcast' ),
		__( 'People sign in to WordPress with the **WaitCast - Operator** role, which calls tickets, or **WaitCast - Manager**, which also manages the screens below. An administrator can do everything.', 'waitcast' ),
	)
);

DocMarkup::heading( 'how-it-works', 'notices', 'bell', __( 'Notices on the phone', 'waitcast' ) );
DocMarkup::para( __( 'A ticket that came from a booking belongs to an account. With Site PWA and push notifications on, that person gets two notices on the phone, each of which they can turn off in the app:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'their turn is near (two tickets or fewer ahead);', 'waitcast' ),
		__( 'their ticket was called at a desk. It is sent at once, at the moment the operator calls; the panel and its voice stay the official call.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A call still undelivered after 10 minutes, and a near notice after 30, is dropped rather than arriving late. A walk-in ticket gets no notice.', 'waitcast' ), 'tip' );
