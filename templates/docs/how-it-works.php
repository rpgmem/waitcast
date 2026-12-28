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
		__( 'Issuer', 'waitcast' )  => __( 'A tablet or totem paired to the location, where people take a ticket. It can also book a later day, or record who enters the building (see Devices and panels).', 'waitcast' ),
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
		__( 'At a location whose **Ticket code** is **Per sector**, once more than one queue has a service on, the issuer first asks for the sector, in the term the location gives its queues: each card shows its name, where it is, how many services it has and the shortest estimated wait. A sector closed now is greyed, with when it opens again. A sector with one service skips the service step.', 'waitcast' ),
		__( 'Where a booking source is set up, the first step also offers to read the booking\'s QR code, which fills in the person\'s details, unless the issuer\'s **What the person sees** card turns off **Reading a booking\'s QR code**.', 'waitcast' ),
		__( 'Where more than one queue of the location has a service on, the ticket on the issuer and its follow page name its sector and, with a pin, where it is, inside the ticket\'s colour, and the code shows the sector as the panel calls it (RH 012). How many people are ahead goes on its own line below the colour.', 'waitcast' ),
		__( 'The follow link is valid on the ticket\'s day only, or, for a ticket carried to the next service day when its day closed or forwarded after its new queue closed, until that day. Meanwhile the page says **Service tomorrow** or the day, why the ticket moved and from what time it is called, with no estimate, and stops asking the site until the queue opens that day; it asks again then, or as soon as it is opened after that time.', 'waitcast' ),
		__( 'A ticket forwarded to another sector keeps its code and takes the new service\'s colour; below the colour, the page says it was forwarded, from which sector to which, and where the new sector is.', 'waitcast' ),
		__( 'The follow page updates by itself: it asks the site as soon as the location\'s queue moves, and at least every 5 minutes. Once the ticket is finished it stops asking; a ticket marked absent keeps being followed, because it can be returned to the queue.', 'waitcast' ),
		__( 'With Site PWA\'s push open to everyone, a waiting ticket\'s follow page offers **Notify me**: one notification when a few tickets are ahead (three, unless the location\'s Call order tab sets another count) and one when the ticket is called, even with the page closed. The browser asks for permission only on that tap. An iPhone or iPad gets them only once the site is added to the Home Screen (iOS 16.4 or later); in Safari alone the page does not offer them. Where the browser refuses the permission, the page keeps working as before.', 'waitcast' ),
		__( 'When it cannot ask, the page keeps the last figures, greyed with **Information may be out of date.**, and says why at the top: **No connection** when the phone is offline, at once, or **Site unavailable** when the site has not answered three times in a row.', 'waitcast' ),
		__( 'When the ticket is called the phone vibrates; a ticket returned to the queue says so. Once the service is finished the page thanks the person and, with Settings → General → **Satisfaction survey** on, asks for a score from 1 to 5 and an optional comment.', 'waitcast' ),
		__( 'The ticket\'s card takes its service\'s colour, as on the issuer, or the accent set in Settings → General → Follow page; a priority ticket carries its level\'s mark, as on the console.', 'waitcast' ),
	)
);

DocMarkup::heading( 'how-it-works', 'people', 'users', __( 'Devices and people', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'Devices have no WordPress account: each is paired once with a code and keeps a token of its own.', 'waitcast' ),
		__( 'People sign in to WordPress with **WaitCast - Operator**, which calls tickets and registers entries on the console, or **WaitCast - Manager**, which also manages locations, devices, content, alerts, tickets and reports. **WaitCast - Administrator** also reads Access records, and **WaitCast - Auditor** reads them without managing anything. A site administrator can do everything. The two **Integration** roles are for other systems (see Developers).', 'waitcast' ),
	)
);

DocMarkup::heading( 'how-it-works', 'notices', 'bell', __( 'Notices on the phone', 'waitcast' ) );
DocMarkup::para( __( 'A ticket that came from a booking belongs to an account. With Site PWA and push notifications on, that person gets these notices on the phone, each of which they can turn off in the app\'s Preferences:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'their turn is near (two tickets or fewer ahead);', 'waitcast' ),
		__( 'their ticket was called at a desk. It is sent at once, at the moment the operator calls; the panel and its voice stay the official call;', 'waitcast' ),
		__( 'their ticket, marked absent, went back to the queue.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A call still undelivered after 10 minutes, and a near or back-in-the-queue notice after 30, is dropped rather than arriving late. A walk-in ticket gets no notice.', 'waitcast' ), 'tip' );
