<?php
/**
 * Documentation topic: locations, queues and desks.
 *
 * Included by templates/admin/documentation.php.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\DocMarkup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

DocMarkup::lead( __( 'WaitCast → Locations lists every location with its opening hours, services, desks and the closed days ahead.', 'waitcast' ) );

DocMarkup::toc(
	'locations',
	array(
		'basics'         => __( 'A location', 'waitcast' ),
		'turnover'       => __( 'When the day ends', 'waitcast' ),
		'general'        => __( 'The General tab', 'waitcast' ),
		'call-order'     => __( 'The location\'s call order', 'waitcast' ),
		'close'          => __( 'Closing the day', 'waitcast' ),
		'hours'          => __( 'Opening hours and holidays', 'waitcast' ),
		'queues'         => __( 'Queues, services and desks', 'waitcast' ),
		'operators'      => __( 'Operators of a location', 'waitcast' ),
		'bookings'       => __( 'Bookings', 'waitcast' ),
		'manual-tickets' => __( 'Manual tickets', 'waitcast' ),
		'copy'           => __( 'Copying a location to a file', 'waitcast' ),
		'delete'         => __( 'Deleting a location', 'waitcast' ),
	)
);

DocMarkup::heading( 'locations', 'basics', 'building', __( 'A location', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'A new location starts with one queue for every service, as most receptions need.', 'waitcast' ),
		__( 'Its name is shown on the panels, the issuer and the page that follows a ticket.', 'waitcast' ),
		__( 'A location switched off keeps its settings and its figures, but issues no ticket.', 'waitcast' ),
	)
);

DocMarkup::heading( 'locations', 'turnover', 'clock', __( 'When the day ends', 'waitcast' ) );
DocMarkup::para( __( '**Day turnover**, in the **End of the day** card of the **Hours and day** tab, is when the location\'s day ends: from 00:00 to 12:00, in steps of 15 minutes. At 00:00 the day ends at midnight.', 'waitcast' ) );
DocMarkup::para( __( 'A location that serves past midnight sets a later time. With 04:00:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'a ticket issued at 01:30 joins the day before, with its numbering, and the console, the panels and the follow page keep showing it;', 'waitcast' ),
		__( 'at 04:00 the new day starts: the numbering restarts and the operators choose their desks again;', 'waitcast' ),
		__( 'the tickets still waiting leave the queue, to be marked unattended or carried by a run of the daily job five minutes later, as **Close the day** says (see Reports).', 'waitcast' ),
	)
);
DocMarkup::note( __( 'The opening hours and the closed days stay on the calendar date.', 'waitcast' ), 'tip' );

DocMarkup::heading( 'locations', 'general', 'settings', __( 'The General tab', 'waitcast' ) );
DocMarkup::subheading( __( '**Weather**', 'waitcast' ) );
DocMarkup::items(
	array(
		__( '**Search a place** takes a city or neighbourhood and lists what Open-Meteo knows by that name; picking one fills **Place**, **Latitude** and **Longitude**, which you can still change.', 'waitcast' ),
		__( 'Left empty, the location\'s panels show no weather.', 'waitcast' ),
		__( 'Open-Meteo receives the place typed in **Search a place** and the coordinates, and nothing else.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( '**Printed ticket**', 'waitcast' ) );
DocMarkup::para( __( '**Paper header** is the text at the top of each ticket an issuer of this location prints: up to 3 lines of up to 32 characters, which fit both papers. Left empty, it prints the location\'s name. Saved with **Save changes**, like the rest of the tab.', 'waitcast' ) );
DocMarkup::para( __( 'Under the QR code, a ticket prints two lines of up to 64 characters each. **Line about the QR code** prints only when the ticket has a QR code; **Line about the panel** prints on every ticket, so say where the panel is, such as the floor or the room. Left empty, each prints the text the field shows.', 'waitcast' ) );
DocMarkup::heading( 'locations', 'call-order', 'priority', __( 'The location\'s call order', 'waitcast' ) );
DocMarkup::para( __( 'Which ticket a desk calls next is the call order. The **Call order** tab shows the location\'s, with the **Absent and returned** and **Follow page notifications** cards below it; **Save changes** saves them all. **Notify when this many tickets are ahead**, from 1 to 10 and 3 by default, is when a follow page that turned notifications on gets the first one.', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Use the general order: on (default)', 'waitcast' ) => __( 'Follows Settings → Priorities and order (see Priorities and order). The card lists its blocks read only, and a change there reaches the location at once.', 'waitcast' ),
		__( 'Use the general order: off', 'waitcast' ) => __( 'Once saved, the location gets an order of its own, starting as a copy of the general one, edited here with the same block cards: **Move up**, **Move down**, **Remove** and **Add to order**. A change to the general order no longer reaches it.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'Each block, and the priority rule, says where it differs from the general order, such as **General: 3rd**, **General: not in the order** or **Settings differ from the general order**.', 'waitcast' ) );
DocMarkup::subheading( __( '**Absent and returned**', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'On (default)', 'waitcast' ) => __( 'The console has an **Absent** button. A ticket marked absent leaves the queue and is listed among the console\'s absent tickets for the rest of the day.', 'waitcast' ),
		__( 'Off', 'waitcast' )          => __( 'The console has no **Absent** button and lists no absent ticket; the operator finishes the ticket instead.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A console opened before **Operator may mark absent** was turned off cannot mark a ticket absent either.', 'waitcast' ), 'tip' );
DocMarkup::para( __( '**Full names in the console\'s Absent tab**, shown while operators may mark absent and off by default, shows each absent person\'s whole name in the console\'s Absent tab, so the operator can call them out loud. The queue keeps the name abbreviated, the ticket being served always shows it whole, and panels and the follow page are not affected.', 'waitcast' ) );
DocMarkup::para( __( '**Going back to the queue** says, while operators may mark absent, what the call order in force does with an absent ticket: where it goes back, how many times, for how long and from which desk, or that it never does. It is set in that order\'s **Returned** block: the location\'s own, above the card, or the general one.', 'waitcast' ) );

DocMarkup::subheading( __( 'Going back to the general order', 'waitcast' ) );
DocMarkup::steps(
	array(
		__( 'Turn **Use the general order** back on.', 'waitcast' ),
		__( 'Tick that this location\'s own order is deleted.', 'waitcast' ),
		__( 'Press **Back to the general order**.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'Without the tick nothing changes. With it, the location\'s own order is deleted and the location follows the general one again.', 'waitcast' ) );

DocMarkup::heading( 'locations', 'close', 'clock', __( 'Closing the day', 'waitcast' ) );
DocMarkup::para( __( 'A day can end early for one queue or for the whole location. The **End of the day** card, on the **Hours and day** tab, decides whether operators may close a queue\'s day from the console; a manager, administrators included, always may close a queue\'s day or the location\'s, from the console or from the **Now** card in the side column.', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Operators may close a queue\'s day', 'waitcast' ) => __( 'Lets operators close the day of a queue their desk serves, once its closing time has passed; off by default. Operators never close the location\'s day.', 'waitcast' ),
		__( 'An operator closes the day', 'waitcast' ) => __( '**Only from the last open desk** (default), once no other desk serving that queue is open, or **From any desk**.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'Nobody may close a day while a ticket of it is being served.', 'waitcast' ),
		__( 'A location or a queue with no opening hours has no closing time: its day ends at the turnover, and no button closes it.', 'waitcast' ),
		__( 'Issuing and calling stop at once for what was closed. For 15 seconds the closer, or a manager, may undo it, which restores everything as it was.', 'waitcast' ),
		__( 'Once settled, a desk left with no open queue is released. What nobody closed ends at the turnover.', 'waitcast' ),
		__( 'The **Now** card offers **Close the day** for the whole location and, with more than one queue, for each queue, with what becomes of the waiting tickets; after a close it offers **Undo** while the 15 seconds last.', 'waitcast' ),
		__( 'The queue or the location opens again on its next day.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'The tickets still waiting', 'waitcast' ) );
DocMarkup::para( __( 'What happens to them is the **Normal queue** block\'s setting, in the call order the location follows; the **End of the day** card shows it, with a link to that order. It is preselected when closing, and the daily job applies it to a day nobody closed.', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Mark them unattended', 'waitcast' )       => __( 'Ends them. The default.', 'waitcast' ),
		__( 'Carry them to the next day', 'waitcast' ) => __( 'Moves each to the location\'s next day with opening hours that is not closed nor a holiday, within 60 days; with no hours at all, the next day that is not closed nor a holiday. With no such day, they are marked unattended.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'A carried ticket:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'keeps its follow page and its queue, and its code unless the new day already gave that number away: then it takes the next number;', 'waitcast' ),
		__( 'goes ahead of the new tickets of its type in its queue, in the order it was issued, while priority tickets still come first, so a carried general ticket waits for the day\'s priority ones;', 'waitcast' ),
		__( 'is followed by the numbering, which continues after it;', 'waitcast' ),
		__( 'shows on its follow page that it was carried and how many are ahead.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A ticket is carried once: carried again, it is marked unattended. A booking\'s ticket is never carried.', 'waitcast' ) );

DocMarkup::heading( 'locations', 'hours', 'calendar-check', __( 'Opening hours and holidays', 'waitcast' ) );
DocMarkup::para( __( 'Opening hours are set per weekday, on the **Hours and day** tab:', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Opens', 'waitcast' )      => __( 'When the location opens.', 'waitcast' ),
		__( 'Last issue', 'waitcast' ) => __( 'When the last ticket is issued.', 'waitcast' ),
		__( 'Closes', 'waitcast' )     => __( 'When it closes, which leaves time for the queue to empty.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'A location with no hours is always open; once a day has hours, a weekday without them is closed.', 'waitcast' ),
		__( 'A location\'s **Closed days** take a date on which only it issues no ticket.', 'waitcast' ),
		__( '**Holidays**, below the list of locations, close every location at once. Each takes a date, a kind (a holiday or an optional holiday) and an optional name. The list shows the two kinds apart, and both close the queue: the issuer refuses tickets and the panels say the service is closed.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'A queue with hours of its own', 'waitcast' ) );
DocMarkup::para( __( 'Each queue card on the **Queues and services** tab has an **Hours and end of day** section. With **Own hours** on, the queue keeps a week of its own, set like the location\'s; off, it follows the location\'s. Closed days and holidays stay the location\'s.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'A closed queue issues no ticket: the issuer leaves its services off the screen, and a booking\'s code for one of them is refused with the closed message.', 'waitcast' ),
		__( 'A desk whose queues are all closed, with nothing waiting in them, cannot be chosen; an absent ticket returns only while its queue is open.', 'waitcast' ),
		__( 'The location counts as open while any of its queues is: the panel says the service is closed only when every queue it shows is, and the issuer\'s next opening is the earliest of them. The side column\'s **Now** card lists each queue.', 'waitcast' ),
	)
);
DocMarkup::options(
	array(
		__( 'Tickets left at the end of the day', 'waitcast' ) => __( '**Follow the location** uses the leftover setting of the order the location follows; **Mark as unattended** and **Carry to the queue\'s next day** decide it for this queue alone. A carried ticket waits for the queue\'s next open day.', 'waitcast' ),
		__( 'Accept forwarded tickets after closing, for the next day', 'waitcast' ) => __( 'Off by default. On, a ticket forwarded to this queue once its day is over goes to the queue\'s next day, which counts as its one carry; a ticket carried before, or a booking\'s, is refused. Off, the forward is refused.', 'waitcast' ),
	)
);

DocMarkup::note( __( 'When Free Form Certificate is active, its global holidays are WaitCast\'s, so a site keeps one list. The **Holidays** card shows them without the add and remove buttons and says to edit them in Free Form Certificate under Scheduling → Settings → General. WaitCast\'s own list is kept meanwhile and applies again if Free Form Certificate is deactivated.', 'waitcast' ), 'tip' );

DocMarkup::heading( 'locations', 'queues', 'list', __( 'Queues, services and desks', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Queue', 'waitcast' )   => __( 'Groups services whose tickets are called in one line, by the call order. A queue is also a sector: its **Sector code**, 2 to 4 letters unique in the location, is suggested from its name, and **Where it is**, up to 40 characters such as "2nd floor, room 204", tells people where to go: it is shown, never spoken, and the numbering lock leaves it free.', 'waitcast' ),
		__( 'Service', 'waitcast' ) => __( 'What a person comes for; under **Per service**, its letter, one from A to Z and unique in the location, starts the ticket\'s code. **Per sector** asks no letter, and a location may have more than 26 services; it can then go back to Per service only with 26 or fewer.', 'waitcast' ),
		__( 'Desk', 'waitcast' )    => __( 'Calls from the queues it is given, and serves each of their services in its own way.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'On the **Desks and operators** tab, each desk is a card: its name, the queues it **Calls from**, and a table of the services of those queues, grouped by queue. A queue left unticked folds its services away; no queue ticked means every queue.', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'All', 'waitcast' )           => __( 'The default, for every service, a service created later included: the desk calls its general and priority tickets.', 'waitcast' ),
		__( 'Priority only', 'waitcast' ) => __( 'The desk calls only the priority tickets of the service.', 'waitcast' ),
		__( 'Not served', 'waitcast' )    => __( 'The desk never calls the service, nor takes back its absent tickets.', 'waitcast' ),
		__( 'First', 'waitcast' )         => __( 'One service per desk, or **No first**: the desk takes that service ahead of the others through the **Desk\'s service** block of the call order, in the block\'s place. It never passes a priority ticket, a service set to **Not served** cannot be First, and other desks are not affected.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'A desk serves at least one service of the queues it calls from; otherwise the save says **The desk must serve at least one service.**', 'waitcast' ),
		__( 'Where the location\'s call order has no **Desk\'s service** block, a desk with a First shows a warning with a link to the call order, since First changes nothing there.', 'waitcast' ),
		__( 'A service that is the only one some desk serves cannot be deleted until that desk serves another or the service is switched off.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( '**Ticket code**', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Per sector (recommended)', 'waitcast' ) => __( 'The default for a new location. Each queue counts its tickets from 001, with no limit of services. Where more than one queue has a service on, the issuer, the follow page and every panel of several queues show the sector code with the number, as RH 012, as do a desk serving several queues and the staff\'s screens; a panel or a desk of one queue shows 012, unless the ticket was forwarded from another sector. The voice never says the sector code.', 'waitcast' ),
		__( 'Per service', 'waitcast' )              => __( 'One letter per service opens every code on the location\'s count, up to 26 services: A012. Locations made before the choice existed stay on it.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( '**Ticket numbering**', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Single', 'waitcast' )   => __( 'The default. One count for every ticket of the day, the letters telling them apart: A001, PA002, B003.', 'waitcast' ),
		__( 'Separate', 'waitcast' ) => __( 'One count for general tickets and one for every priority level together: A001, PA001, A002.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'Per sector, each queue keeps its own counts: RH001, RHP001, RH002 under **Separate**. The ticket code, the numbering and the sector codes are locked while a desk of the location is open or a ticket is pending there. Under **Per service**, two services sharing a letter, as an update can leave them, are named at the top of the **Queues and services** tab until one changes.', 'waitcast' ) );
DocMarkup::subheading( __( '**What this location calls its queues**', 'waitcast' ) );
DocMarkup::para( __( 'Queue, Sector, Department or Area, below the numbering. It renames the queues on this location\'s screens only: the tabs, the settings of its panels and issuers, the issuer\'s sector step and the console\'s close the day. "Queue" as the waiting line ("back in the queue"), the documentation, the reports and the screens of every location keep Queue. It is never locked.', 'waitcast' ) );
DocMarkup::subheading( __( 'A service\'s settings', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'On', 'waitcast' )                    => __( 'A service switched off is not offered on the issuer and keeps its tickets and figures.', 'waitcast' ),
		__( 'Wait target (minutes)', 'waitcast' ) => __( 'How long a ticket may wait for its call and count as within target in the reports, from 0 to 240; 0 follows the **Wait target** in Settings.', 'waitcast' ),
		__( 'Card colour', 'waitcast' )           => __( 'Paints the service\'s tickets: on the issuer, the ticket a person takes; on the panels, the call while it is lit. **Panel colour (default)**, the dashed ring, keeps each panel\'s own accent; a swatch or **Another colour** gives every panel of the location the same colour for that service.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'On the panels, the next and previous tickets and the resting call keep the panel\'s look, so only the ticket being called stands out.', 'waitcast' ),
		__( 'The text on the card is black or white, whichever reads better; the sample beside the swatches shows it.', 'waitcast' ),
		__( 'A priority ticket keeps its service\'s colour and carries the priority badge.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Adding, order and deletion', 'waitcast' ) );
DocMarkup::para( __( 'Each tab is one form, saved by **Save changes** in the side column: what was typed, added and removed is applied together.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( '**Add a queue**, **Add a service** under each queue and **Add a desk** add a row to the list. It is created on save, at the end of its list; a row left with no name is dropped, and **Remove** takes it out before saving.', 'waitcast' ),
		__( 'A queue added with no sector code takes one suggested from its name, and a service added with no letter takes a free one.', 'waitcast' ),
		__( '**Delete** marks a row: it greys out and is deleted on save, and **Undo** keeps it. Deleting a queue marks its services with it.', 'waitcast' ),
		__( 'When a save refuses a row, the others are saved, and the refused one comes back with what was typed and the reason.', 'waitcast' ),
		__( 'The ↑ and ↓ buttons in **Order** move a queue, a service within its queue or a desk one place, and save at once, leaving anything typed and not yet saved on the tab as it was.', 'waitcast' ),
		__( 'The console lists the desks in that order, and the issuer offers the services in it.', 'waitcast' ),
		__( 'A desk left for a pause reads **Free**, with who is on the pause, why and since when, until someone takes it.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A deletion that would break the day is refused: a queue with services or waiting tickets, a service a desk is narrowed to or whose tickets wait, and a desk an operator holds today.', 'waitcast' ) );

DocMarkup::heading( 'locations', 'operators', 'users', __( 'Operators of a location', 'waitcast' ) );
DocMarkup::para( __( 'The **Desks and operators** tab lists the accounts that may call tickets, under **Operators of this location**, in two columns: **Available** on the left and **Work here** on the right. A click highlights a name, and the arrows between the columns move the highlighted names or all of them; a double click or Enter moves one name. Each column has its own filter.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'An operator under **Work here** at one or more locations chooses only among their desks on the console, so a branch\'s operators never take the head office\'s desks.', 'waitcast' ),
		__( 'An operator set at no location chooses anywhere.', 'waitcast' ),
		__( 'It narrows the console only, not the managers\' screens.', 'waitcast' ),
		__( 'Under **Available**, a name may read **At another location** or **No location set**, where that operator may serve today; under **Work here**, **Also at other locations**. **Administrator** and **Manager** mark who serves every queue.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( '**Who serves this queue**', 'waitcast' ) );
DocMarkup::para( __( 'On each queue of the **Queues and services** tab, the same two columns, **Available** and **Serving**, choose the operators who serve that queue, which narrows an operator to some of this location\'s queues, such as one sector\'s. An operator serving every queue serves the ones added later too, and reads **All queues** (or the location\'s term); one serving none is refused, since they are taken out of the location under **Operators of this location** instead.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'An operator narrowed to some queues chooses only a desk whose queues are all theirs; any other desk is refused with **This desk serves queues that are not yours**.', 'waitcast' ),
		__( 'A desk with no queue calls from every queue, so it is not for them unless they serve every queue.', 'waitcast' ),
		__( 'Forwarding a ticket stays open to any queue of the location.', 'waitcast' ),
		__( 'Managers and administrators serve every queue: they show under **Serving** with a lock and cannot be moved.', 'waitcast' ),
		__( 'The choices are kept while the operator may serve here, and dropped when saving the **Desks and operators** tab leaves them working at other locations only, or when the location is deleted.', 'waitcast' ),
		__( 'A deleted queue drops out, and an operator left with none serves every queue again.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'While some operator is narrowed to queues, a notice above the list names what is thinly covered: a queue an operator serves but no desk they may open calls from, a queue nobody can serve, and a queue only one person can serve, managers included, since they may call too.', 'waitcast' ) );

DocMarkup::heading( 'locations', 'bookings', 'calendar-check', __( 'Bookings', 'waitcast' ) );
DocMarkup::para( __( 'When a plugin offers bookings, such as Free Form Certificate\'s personal calendars, each service shows a **Booking calendar**.', 'waitcast' ) );
DocMarkup::subheading( __( 'Arriving with a booking', 'waitcast' ) );
DocMarkup::steps(
	array(
		__( 'At the issuer, **I have a booking** reads the code from a handheld reader, or from the device\'s camera where Site PWA can use it.', 'waitcast' ),
		__( 'After choosing general or priority service, the person gets a ticket under the booked name for the linked service, with no name to type. With no service linked, or several, the person chooses one.', 'waitcast' ),
		__( 'Finishing that ticket at a desk marks the booking attended. **Absent** records nothing at once, so the person may take a ticket again the same day; once the day has ended, the daily job reports to the plugin a booking none of whose tickets was finished, as a no-show.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( '**Book another day**', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'At an issuer that offers bookings, it lists the services whose calendar it can book, each by its own name, so link each calendar to the service a person would pick.', 'waitcast' ),
		__( 'A calendar that serves a whole sector rather than one service is linked to a generic service, such as Other: the person books the sector through it, and its tickets join that service\'s queue.', 'waitcast' ),
		__( 'When only one service has a calendar, **Book another day** opens that calendar at once. Two services linked to the same calendar are both listed.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A linked calendar the issuers cannot offer is named in a warning at the top of **Queues and services**, with the reason: its source no longer offers it, reads booking codes but does not book, or does not let an issuer book it now (the calendar may be inactive, private or for signed-in people only). The warning also says when a calendar can be booked but no issuer of the location offers bookings, and an issuer set to offer bookings with nothing to book says so on its **Configure** screen.', 'waitcast' ) );

DocMarkup::heading( 'locations', 'manual-tickets', 'print', __( 'Manual tickets', 'waitcast' ) );
DocMarkup::para( __( 'For when the issuer is out, the **Manual tickets** tab of a location prints a sheet of blank tickets for the reception to fill in by pen.', 'waitcast' ) );
DocMarkup::steps(
	array(
		__( '**Download sheet** opens the sheet in a new tab with the print dialog: print it, or choose Save as PDF.', 'waitcast' ),
		__( 'The sheet is one A4 page of 15 tickets, in 3 columns and 5 rows, cut along the dashed lines. Each ticket has a **Sector** line, a **Where it is** line, a **Ticket** box and a **Name** line, all left blank to fill in by pen.', 'waitcast' ),
		__( 'The receptionist writes the code and the person\'s name, and hands the ticket over.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A ticket written on the sheet does not enter the queue: the panels do not call it, so the reception calls it by voice.', 'waitcast' ) );

DocMarkup::heading( 'locations', 'copy', 'copy', __( 'Copying a location to a file', 'waitcast' ) );
DocMarkup::para( __( 'To set up many locations the same way, set one up, press **Export** on its line of the list and import the file on this site or another one.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'The file carries the location\'s settings and call order, its opening hours, its closed days ahead, its queues and services, and its desks with what each serves.', 'waitcast' ),
		__( 'It never carries tickets, figures, devices, operators or anyone\'s access, so it holds no personal data.', 'waitcast' ),
		__( '**Import a location** reads the file and shows what it would create; nothing is written until you press **Create location**, under a name you choose. It always creates a new location; it never changes one that exists.', 'waitcast' ),
		__( 'The new location has no screens: pair its panels and issuers. A booking calendar belongs to the location it came from, so the import leaves it unset and lists the services to link again.', 'waitcast' ),
		__( 'A file this version cannot read, or a value this site refuses, is refused with the reason, and nothing is created.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( '**The panels\' content**', 'waitcast' ) );
DocMarkup::para( __( 'The file carries the content that works on any site: web pages, link cards, online videos, texts, countdowns, today\'s figures, tickers and posts by category, with their schedules and rules. A ticker kept to some items points at their copies.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'Images, videos, PDFs and music are files of this site\'s Media Library, so they are left out; so are a Posts item showing one chosen post and an agenda, which shows this site\'s calendars. The preview names each one.', 'waitcast' ),
		__( 'A card image and subtitles are files too: the item comes without them. An item kept to some panels comes for every panel, since the panels are paired again.', 'waitcast' ),
		__( 'A category is found again by its slug; one this site does not have is dropped from the item, and the preview says so.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'To repeat a location\'s content on this same site, files included, use the **Copy to other locations** card on the Content screen instead.', 'waitcast' ), 'tip' );

DocMarkup::heading( 'locations', 'delete', 'trash', __( 'Deleting a location', 'waitcast' ) );
DocMarkup::para( __( 'The **Delete this location** card, last on the **General** tab, deletes its hours, closed days, queues, services, desks, paired panels and issuers, and the content its panels play. Its tickets of the last 30 days stay until they expire, and its daily figures stay in the reports.', 'waitcast' ) );
DocMarkup::note( __( 'It cannot be undone: tick **I understand that this cannot be undone.**, then press **Delete location**.', 'waitcast' ) );
