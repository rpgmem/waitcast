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
?>
<p><?php esc_html_e( 'A location is one reception, with its own opening hours, queues, services, desks and screens. People take a ticket on an issuer, a tablet or totem paired to the location. A panel, a screen paired to the same location, calls the ticket aloud, and an operator calls the next one from the console at a desk.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The issuer asks for the service, general or priority, and the person\'s full name, then shows the ticket with a QR code. Scanning it opens a page on the person\'s phone that follows the ticket: where it stands in the queue, and the desk once it is called.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The issuer shows the logo set in Settings → General (the site\'s logo unless another is chosen) beside the location. Where a booking source is set up, the first step also offers to read the booking\'s QR code, which fills in the person\'s details. The follow link is valid on the ticket\'s day only.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Devices have no WordPress account: each is paired once with a code and keeps a token of its own. People sign in to WordPress with the WaitCast - Operator role, which calls tickets, or WaitCast - Manager, which also manages the screens below. An administrator can do everything.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A panel can also run content only, with layout D, where there is no service desk.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A ticket that came from a booking belongs to an account. With Site PWA and push notifications on, that person gets two notices on the phone, each of which they can turn off in the app: their turn is near (two tickets or fewer ahead), and their ticket was called at a desk. The call is sent at once, at the moment the operator calls; the panel and its voice stay the official call. A call still undelivered after 10 minutes, and a near notice after 30, is dropped rather than arriving late. A walk-in ticket gets no notice.', 'waitcast' ); ?></p>
