<?php
/**
 * Documentation topic: call order.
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

$waitcast_sections = array(
	'how'       => __( 'How the next ticket is chosen', 'waitcast' ),
	'priority'  => __( 'Priority tickets', 'waitcast' ),
	'blocks'    => __( 'The blocks', 'waitcast' ),
	'returned'  => __( 'Returned tickets', 'waitcast' ),
	'warnings'  => __( 'Warnings and values out of range', 'waitcast' ),
	'simulate'  => __( 'Simulate now', 'waitcast' ),
	'locations' => __( 'Locations with their own order', 'waitcast' ),
);

DocMarkup::lead( __( 'Settings → **Priorities and order** holds the general call order, which every location without an order of its own follows at once. Whoever manages locations opens it, and the line under the title says the whole order in one sentence.', 'waitcast' ) );
DocMarkup::toc( 'call-order', $waitcast_sections );

DocMarkup::heading( 'call-order', 'how', 'priority', $waitcast_sections['how'] );
DocMarkup::para( __( 'Which ticket a desk calls next is the call order: one priority rule and a list of blocks.', 'waitcast' ) );
DocMarkup::steps(
	array(
		__( 'The rule decides first whether the call is for a priority or a general ticket.', 'waitcast' ),
		__( 'The blocks then decide which ticket of that type, walked in turn across every queue the desk serves. Within a block the oldest ticket wins.', 'waitcast' ),
		__( 'With no ticket of that type waiting for the desk in any block, it calls one of the other type the same way.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'So under priority always first, a general ticket in an earlier block, a forwarded one included, never passes a waiting priority ticket.', 'waitcast' ),
		__( 'Across several queues each queue picks its candidate by its own count, and the oldest candidate wins.', 'waitcast' ),
		__( 'A desk keeps to how it serves each service in every block: a service set to **Not served** is never called there, one set to **Priority only** only for its priority tickets.', 'waitcast' ),
	)
);

DocMarkup::heading( 'call-order', 'priority', 'user-check', $waitcast_sections['priority'] );
DocMarkup::para( __( 'The **Priority tickets** card sets the rule for the whole order:', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Always first', 'waitcast' )      => __( 'The default. A waiting priority ticket is always called before a general one.', 'waitcast' ),
		__( '1 every N general', 'waitcast' ) => __( 'One priority ticket after N general calls, with N from 1 to 20 in **General calls between two priority ones (N)**, 2 by default.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'The count is kept per queue and per day, over every call of the queue, whatever block it came from.', 'waitcast' ),
		__( 'Under **1 every N general** a queue starts its day with N general calls, then one priority, because the count starts at zero.', 'waitcast' ),
		__( '**Looks like** draws the next calls of a queue where both kinds wait, P for priority and G for general.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( '**Priority levels**', 'waitcast' ) );
DocMarkup::para( __( 'Inside the same card, the priority tickets are split into levels, up to five. The rule above counts every level together; between levels the order is strict: the highest level waiting is always called first.', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Name', 'waitcast' )                      => __( 'What the issuer prints on the level\'s button, up to 60 characters.', 'waitcast' ),
		__( 'Letter', 'waitcast' )                    => __( 'Opens the level\'s ticket codes before the service\'s letter: SA001 is the S level of service A.', 'waitcast' ),
		__( 'Colour on the issuer', 'waitcast' )      => __( 'Paints the level\'s button on the issuer and its badge, picked from swatches of the colours themselves. The ticket keeps its service\'s colour.', 'waitcast' ),
		__( 'Groups', 'waitcast' )                    => __( 'Who the level is for, each group in one level only.', 'waitcast' ),
		__( 'Explanation on the issuer', 'waitcast' ) => __( 'The text under the level\'s button, up to 300 characters.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'A new install starts with two levels: aged 80 or over (S) and every other priority group (P).', 'waitcast' ),
		__( '**Add level** adds one at the end, **Remove level** takes one out, and **Move up** and **Move down** change its place in the calling order.', 'waitcast' ),
		__( 'A ticket issued, booked or sent through the API without a level joins the last one.', 'waitcast' ),
		__( 'A level\'s letter, its place and its removal are locked while any desk is open or any ticket is pending (waiting, called or carried to the next day); the card says how many. Names, colours, groups and texts stay editable.', 'waitcast' ),
		__( 'A location with its own order shares the levels: they are edited here only.', 'waitcast' ),
	)
);

DocMarkup::heading( 'call-order', 'blocks', 'list', $waitcast_sections['blocks'] );
DocMarkup::options(
	array(
		_x( 'Forwarded', 'call order block', 'waitcast' ) => __( 'The tickets forwarded from another service.', 'waitcast' ),
		_x( 'Returned', 'call order block', 'waitcast' )  => __( 'The absent tickets returned to the queue whose place has come.', 'waitcast' ),
		_x( 'Desk\'s service', 'call order block', 'waitcast' ) => __( 'The service a desk takes first (**First**, on the location\'s **Desks and operators** tab).', 'waitcast' ),
		_x( 'Normal queue', 'call order block', 'waitcast' ) => __( 'Every ticket. Always in the order, and always last.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Arranging the blocks', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'Each block is a numbered card with its settings in short, as chips. **Settings** opens the block\'s own fields, where it has any.', 'waitcast' ),
		__( '**Move up** and **Move down** change its place, and **Remove** takes it out of the order. Each saves the call order at once, together with whatever was typed on the screen.', 'waitcast' ),
		__( 'Normal queue has none of these buttons.', 'waitcast' ),
		__( 'A removed block is listed under **Available blocks** and keeps its settings: **Add to order** puts it back just before Normal queue with them.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'Normal queue\'s **Settings** hold **Tickets left at the end of the day**: **Mark them unattended** or **Carry them to the next day**, as Locations, queues and desks explains under Close the day.', 'waitcast' ) );

DocMarkup::heading( 'call-order', 'returned', 'restore', $waitcast_sections['returned'] );
DocMarkup::para( __( 'The Returned block decides whether an absent ticket may go back to its queue, where, how often and who calls it. Its **Settings**:', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'When the operator returns the ticket, it goes', 'waitcast' ) => __( '**1st**, **2nd** (the default), **Another position…** (from 2 to 30, 3 by default) or **To the end of the queue**. It is a position in the queue, not a number of calls.', 'waitcast' ),
		__( 'May be returned up to (times)', 'waitcast' ) => __( 'From 1 to 5, 1 by default. Marked absent again, a ticket counts against them, and the last absence is final, so the console asks before it.', 'waitcast' ),
		__( 'Within (minutes)', 'waitcast' )              => __( 'How long after the absence it may return, from 0 to 480; 0, the default, is until the end of the day.', 'waitcast' ),
		__( 'Who calls', 'waitcast' )                     => __( '**Any desk serving the queue** (the default), or **Only the desk that marked it absent**: any desk once that one is not open.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'A returned ticket waits behind the tickets that would be called before that place at the moment of the return, and is called once none of them is still waiting; a ticket that arrives later never passes it.', 'waitcast' ),
		__( 'When nothing else is left for a desk, it calls a returned ticket before its place has come.', 'waitcast' ),
		__( 'No ticket returns while the location is closed, nor on another day.', 'waitcast' ),
	)
);

DocMarkup::heading( 'call-order', 'warnings', 'warning', $waitcast_sections['warnings'] );
DocMarkup::para( __( 'A block that can never offer a ticket says so on its card:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'Returned warns while no location that follows this order lets operators mark absent (**Operator may mark absent**, on the location\'s **Call order** tab).', 'waitcast' ),
		__( 'Desk\'s service warns while no desk of a location that follows this order takes a service first.', 'waitcast' ),
		__( 'A location\'s own order warns the same way, for that location alone.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'A removed or switched-off block keeps its settings, and the tickets it held are called by the Normal queue block by their issue, so none is stranded.', 'waitcast' ),
		__( 'A value out of its range is not saved: the field keeps its saved setting, and the screen says so.', 'waitcast' ),
	)
);

DocMarkup::heading( 'call-order', 'simulate', 'sync', $waitcast_sections['simulate'] );
DocMarkup::para( __( '**Simulate now**, in the side column, picks a location and a desk in **Location and desk** and lists the next 5 tickets that desk would call now, by its location\'s order, if nobody else called and nothing new arrived: the ticket\'s code and the block it comes from, never a name.', 'waitcast' ) );
DocMarkup::note( __( 'It only reads: no ticket is called, no count moves and nothing is saved.', 'waitcast' ), 'tip' );

DocMarkup::heading( 'call-order', 'locations', 'map-pin', $waitcast_sections['locations'] );
DocMarkup::items(
	array(
		__( '**Locations with their own order**, in the side column, lists the locations that keep an order of their own, each linking to the Call order card of its location, where its own order is edited or given back to the general one (see Locations, queues and desks). This screen does not change them.', 'waitcast' ),
		__( 'The general order was built from the settings the queues and locations had before: the combination most queues used, their priority rule included, became the general order, and a location that differed got its own.', 'waitcast' ),
		__( '**Check these locations** lists those whose queues disagreed; each took its first queue\'s settings.', 'waitcast' ),
	)
);
