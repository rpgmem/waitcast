<?php
/**
 * Documentation topic: the operator's console.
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
use WaitCast\Console\Shortcode;
use WaitCast\Queue\DayClose;

$waitcast_sections = array(
	'place'   => __( 'Where the console lives', 'waitcast' ),
	'desk'    => __( 'Choosing a desk', 'waitcast' ),
	'actions' => __( 'Calling tickets', 'waitcast' ),
	'absent'  => __( 'Absent tickets', 'waitcast' ),
	'pause'   => __( 'Pause', 'waitcast' ),
	'wake'    => __( 'New-ticket alert', 'waitcast' ),
	'close'   => __( 'Ending the shift and the day', 'waitcast' ),
	'entry'   => __( 'Register entry', 'waitcast' ),
	'shift'   => __( 'Shift and sign-in', 'waitcast' ),
	'app'     => __( 'In the Site PWA app', 'waitcast' ),
	'notices' => __( 'Notifications', 'waitcast' ),
);

DocMarkup::lead( __( 'The screen an operator calls tickets from: a desk, the queue it serves, and the actions on the ticket being served.', 'waitcast' ) );
DocMarkup::toc( 'console', $waitcast_sections );

DocMarkup::heading( 'console', 'place', 'layout', $waitcast_sections['place'] );
DocMarkup::para(
	sprintf(
		/* translators: %s: the console's shortcode. */
		__( 'Place the console on a page with the shortcode %s. Someone signed out is asked to sign in, and an account without the operator role is told so, so the page can be public.', 'waitcast' ),
		'`[' . Shortcode::TAG . ']`'
	)
);
DocMarkup::para( __( '**Operator console**, in the Service group of the WaitCast menu, lists where operators open it:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'the Site PWA app screen, where that plugin is active;', 'waitcast' ),
		__( 'every published page that holds the shortcode, each with **Copy** and a QR code to open on the desk\'s device;', 'waitcast' ),
		__( 'the shortcode to copy, and the steps to set an operator up.', 'waitcast' ),
	)
);

DocMarkup::heading( 'console', 'desk', 'grid', $waitcast_sections['desk'] );
DocMarkup::para( __( 'The operator chooses a desk, which is theirs until the end of the location\'s day or until they end the shift.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'A desk another operator holds reads **In use**; none can be chosen once the location\'s day was closed.', 'waitcast' ),
		__( 'A desk cannot be chosen while its location is closed by its opening hours: the console shows it disabled, reading **Closed now** and when the location reopens.', 'waitcast' ),
		__( 'The hour before opening, and the time from the last issue until an hour after closing, stay open, so operators can sit down before the first ticket and finish the queue; so does any time a ticket of the location is still waiting today.', 'waitcast' ),
		__( 'A location with no opening hours is never closed, and an operator already at a desk keeps it.', 'waitcast' ),
	)
);

DocMarkup::heading( 'console', 'actions', 'ticket', $waitcast_sections['actions'] );
DocMarkup::options(
	array(
		__( 'Call next', 'waitcast' )   => __( 'Takes the next ticket the desk may call. With nobody waiting it turns grey and reads No ticket waiting; it still calls, in case a ticket arrived since the screen last updated.', 'waitcast' ),
		__( 'Call again', 'waitcast' )  => __( 'Repeats the call on the panel.', 'waitcast' ),
		__( 'Finish', 'waitcast' )      => __( 'Closes it as served.', 'waitcast' ),
		__( 'Absent', 'waitcast' )      => __( 'Shown only where the location lets operators mark absent. Closes the ticket, so the person issues a new one, unless the location\'s call order has a **Returned** block (below). When the ticket has no return left, the console asks before marking it.', 'waitcast' ),
		__( 'Reclassify…', 'waitcast' ) => __( 'Puts it back in the queue as general service or another priority level, held until its bar fills.', 'waitcast' ),
		__( 'Forward…', 'waitcast' )    => __( 'Makes it the next ticket of another service. Where several queues serve, the services are grouped by sector, each with where it is, and the desk then says where the ticket went and where that is, so the operator can tell the person. Where **Forward reasons** are listed, the operator may also pick one, and the next desk sees it with the ticket.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'The buttons of the ticket being served keep **Finish** apart from the rest, so a slip does not end the wrong ticket: upright, **Call again** and **Absent** side by side, **Reclassify** and **Forward** under them and **Finish** alone across the width; sideways, one row with **Finish** last, wider and set apart.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( '**Reclassify** is for a ticket issued with the wrong kind: a priority ticket whose holder is not in a priority group, or a general one who is. Choose **General service** or a level, then hold **Hold to reclassify** until its bar fills, with the pointer or with Space or Enter. The current kind is listed but cannot be chosen.', 'waitcast' ),
		__( 'The ticket keeps its code and the time it was issued, so it goes back to the place that time gives it among the tickets of its new kind, and the call it leaves does not count in "one priority after every so many general". The queue marks it as reclassified, and its follow page says it was moved.', 'waitcast' ),
		__( 'A ticket is reclassified once, and never a booking\'s ticket, which keeps the kind its booking gave it. The panel shows it under its new kind, with no voice or chime.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'With a desk, the console updates as soon as its location\'s queue moves, and at least every 30 seconds; during a pause, only every 30 seconds. Without a desk, or where the site cannot keep the small change file in its uploads folder, it asks every few seconds as before.', 'waitcast' ),
		__( 'The **Served today**, **Absent**, **Mean wait** and **Mean service** figures count the whole location\'s day, not the desk alone.', 'waitcast' ),
		__( 'Under the queue, the console says the priority rule of the location\'s call order (priority first, or one priority after every so many general tickets) and how many desks are open.', 'waitcast' ),
		__( 'It counts the waiting tickets as general and then per priority level, in calling order, and each priority ticket carries one mark on its level\'s colour: **80+** for the level of people aged 80 or over alone, the priority icon for the others. Hold or point at the mark to read the level\'s name.', 'waitcast' ),
		__( 'The queue lists the tickets in the order this desk will call them: the call order\'s blocks, its priority rule and the desk\'s own narrowing, so the first ticket is the one **Call next** takes. A ticket issued meanwhile, or called by another desk, changes it.', 'waitcast' ),
		__( 'The console also issues a ticket for someone at the desk, with the QR to follow it. It asks for the person\'s full name, a first and a last name at least, as the issuer does, and offers **General** or one choice per priority level.', 'waitcast' ),
		__( 'The issued notice and its QR stay until the operator moves on: calling a ticket, pausing, ending the shift or closing a day clears them, and issuing another ticket replaces them.', 'waitcast' ),
		__( 'When a ticket cannot be issued, the reason shows inside the form, just above Issue, and the form stays open: outside the location\'s issuing hours it says so and when issuing resumes.', 'waitcast' ),
		__( 'The queue is the **Next** tab, with the number of waiting tickets; where the location lets operators mark absent, the **Absent** tab beside it holds the absent tickets, with their number. Calling the next ticket goes back to **Next**.', 'waitcast' ),
		__( 'The ticket being served shows the full name, so the operator can confirm whom they called; the next ticket and the queue show it abbreviated, and so does the Absent tab unless the location shows whole names there.', 'waitcast' ),
		__( 'Each tab lists 10 tickets a page. Past 10, **Previous** and **Next** under the list turn the page, and the range between them says which tickets show, such as "11–20 of 37". The page stays as the list updates and after each action; when the list shrinks below it, the last page shows.', 'waitcast' ),
	)
);

DocMarkup::heading( 'console', 'absent', 'user-clock', $waitcast_sections['absent'] );
DocMarkup::para( __( 'Where the location lets operators mark absent, the console\'s **Absent** tab lists the day\'s absent tickets the desk could serve: the code, the name, the service, when it was marked absent and the returns left. The name is shortened unless the location turns on **Full names in the console\'s Absent tab**, so the operator can call the person out loud.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'Where the call order has a **Returned** block, **Hold to return to queue** puts a ticket back in its queue when held until its bar fills, with the pointer or with Space or Enter; a tap does nothing. The tab stays on Absent and shows the ticket waiting with how many tickets are still ahead of it (**Back in the queue: 1 ticket ahead**), and the queue shows it as returned · back 2nd, the place it went back to.', 'waitcast' ),
		__( 'Without a Returned block there is no Return to queue.', 'waitcast' ),
		__( 'Once the block\'s minutes since the absence have passed, the button is disabled with the reason, **The time to return this ticket is over.**; a ticket with no return left has none and says **Already returned the maximum allowed**.', 'waitcast' ),
		__( 'The panel shows a returned ticket among the next ones like any other; its follow page shows the wait again, and a ticket tied to an account gets a notice that it is back in the queue.', 'waitcast' ),
	)
);

DocMarkup::heading( 'console', 'pause', 'clock', $waitcast_sections['pause'] );
DocMarkup::para( __( '**Pause** takes the operator off the desk without ending the shift: they pick a reason from the list set under **Console settings** → **Pause reasons**, in **Operator console**, and the desk is left free, so another operator may take it meanwhile.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'The console shows the reason and how long the pause has lasted, with **Resume** and **End my shift**.', 'waitcast' ),
		__( '**Resume** takes the desk back when it is still free, or offers the desks to choose from when someone took it.', 'waitcast' ),
		__( 'Choosing another desk or ending the shift also ends the pause, and one left open ends with the day.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A ticket being served is finished, forwarded, reclassified or marked absent before a pause.', 'waitcast' ), 'tip' );
DocMarkup::subheading( __( 'Pause reasons', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'One per line, in the order the console shows them: at most 12, of up to 40 characters each. Only an administrator changes the list; a Manager reads it.', 'waitcast' ),
		__( 'A pause keeps the reason as it was named when taken, so renaming a line leaves the earlier pauses under the old name.', 'waitcast' ),
		__( 'An empty list is refused and the previous one kept.', 'waitcast' ),
	)
);

DocMarkup::subheading( __( 'Forward reasons', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'One per line, such as Missing document or Signature: at most 12, of up to 40 characters each. Empty, the default, Forward asks for none.', 'waitcast' ),
		__( 'A reason is optional on each forward. The next desk reads "Forwarded: Missing document" with the ticket; a ticket forwarded again keeps only its last reason.', 'waitcast' ),
		__( 'A forward keeps the reason as it was named when given, so renaming a line leaves the earlier forwards under the old name. There is no free text, so no personal detail is written with a forward.', 'waitcast' ),
		__( 'Reports → **Forwards by reason** counts them by the service left, the service reached and the reason.', 'waitcast' ),
	)
);

DocMarkup::heading( 'console', 'wake', 'bell', $waitcast_sections['wake'] );
DocMarkup::para( __( 'When a panel shows its new-ticket alert, the console of each desk that serves the ticket\'s queue can show it too, as the panel does: an outline with a bell, **Attention** and the alert\'s text in place of the desk\'s status, with **Call next** under it, and the panel\'s two notes.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'It is off until an administrator turns on **Show the new-ticket alert on consoles**, in **Operator console** → **Console settings**.', 'waitcast' ),
		__( 'Only consoles at the panel\'s location whose desk serves the ticket\'s queue show it; the operator who forwarded the ticket is not told.', 'waitcast' ),
		__( 'The alert leaves when a ticket is called, or after 10 seconds. An alert already raised when the console opens is not shown.', 'waitcast' ),
		__( 'While the desk is serving a ticket, only the notes play, so no button leaves the screen in the middle of a service.', 'waitcast' ),
		__( 'A browser plays sound only after the page has been touched, so the notes play once the operator has clicked or typed on the console.', 'waitcast' ),
	)
);

DocMarkup::heading( 'console', 'close', 'flag', $waitcast_sections['close'] );
DocMarkup::para( __( 'The bar beside the desk holds three ways to end: **End my shift** only releases the desk, at any time; **Close the queue\'s day** ends one queue\'s day early; **Close the location\'s day** ends the whole location\'s day, for a manager only.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'An operator sees **Close the queue\'s day** only where the location lets operators close it (see Locations, queues and desks), for the queues of the desk, and only once the queue\'s closing time has passed; before that it is disabled with the time it closes.', 'waitcast' ),
		__( 'Where the location asks for the last open desk, an operator closes a queue\'s day only when no other desk serving that queue is open.', 'waitcast' ),
		__( 'Managers and administrators may close any queue\'s day and the location\'s at any time.', 'waitcast' ),
		__( 'Nobody may close a day while a ticket of it is being served, and a day with no closing time (a location or a queue with no opening hours) offers no button: it ends at the turnover by itself.', 'waitcast' ),
		__( 'When one may not be used now it is shown disabled with the reason.', 'waitcast' ),
	)
);
DocMarkup::steps(
	array(
		__( 'It opens a window that says how many tickets are waiting and how many other desks are still open. A desk serving more than one queue chooses which queue there; a queue that may not close yet says why.', 'waitcast' ),
		__( 'Choose what becomes of the waiting tickets: **Discard** marks them unattended; **Carry to the next open day** moves them to the next open day, where they keep their code and go ahead of that day\'s tickets of their type, priority tickets still first. The queue\'s own choice, else the location\'s call order (its Normal queue block), comes chosen.', 'waitcast' ),
		sprintf(
			/* translators: %d: seconds the button is held. */
			__( 'Hold **Hold to close the day** for %d seconds, with the pointer or with the Space or Enter key, while the bar along it fills. A tap does nothing, and letting go early starts again.', 'waitcast' ),
			(int) ( Shortcode::HOLD_MS / 1000 )
		),
	)
);
DocMarkup::items(
	array(
		__( 'Issuing and calling stop at once for that queue, or for the whole location.', 'waitcast' ),
		sprintf(
			/* translators: %d: seconds the close can be undone. */
			__( 'For %d seconds the console shows the close with **Undo**, which the operator who closed it, or a manager, uses to restore everything as it was; nothing moves until then.', 'waitcast' ),
			(int) DayClose::UNDO_SECONDS
		),
		__( 'Afterwards the waiting tickets are marked unattended or carried. A desk that still serves an open queue goes on calling it and says which queues closed; a desk left with nothing to call is released, and its operator sees why on the list of desks.', 'waitcast' ),
		__( 'Once the location\'s day is closed, the console reads **The day is closed at this location** in place of Call next until the location\'s next day.', 'waitcast' ),
	)
);

DocMarkup::heading( 'console', 'entry', 'id-card', $waitcast_sections['entry'] );
DocMarkup::para( __( '**Register entry**, below the console, records a visitor\'s entry under the operator\'s own account, where Free Form Certificate is active and the operator holds the Operator or Manager role.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'It lists the issuers that record access at the locations the operator may use (see Devices and panels), and is not shown when there is none; with more than one, **Entrance** chooses which one the entry counts for.', 'waitcast' ),
		__( 'It always asks the full name and the CPF or RF, and the e-mail and the photo as that issuer asks them; the photo is taken with the device\'s camera.', 'waitcast' ),
		__( 'The issuer\'s **Purpose notice** is shown above **Confirm entry**, and confirming declares the person is 18 or over.', 'waitcast' ),
		__( 'A refused field says why beside it and nothing is recorded; once recorded, the form forgets what was typed and the photo.', 'waitcast' ),
	)
);

DocMarkup::heading( 'console', 'shift', 'login', $waitcast_sections['shift'] );
DocMarkup::items(
	array(
		__( 'A shift nobody ended lapses when the location\'s day ends, at midnight or at its **Day turnover**: the next day the operator chooses a desk again, the daily job closes the desk, and the wait estimate stops counting it.', 'waitcast' ),
		__( 'While a desk is held, the sign-in lasts until the end of the location\'s day, so a security plugin\'s forced sign-out does not interrupt the shift, and **End my shift** signs out.', 'waitcast' ),
	)
);

DocMarkup::heading( 'console', 'app', 'phone', $waitcast_sections['app'] );
DocMarkup::para( __( 'With the Site PWA plugin, the console is also a screen of the installed app, named **WaitCast console** under More → Operator, shown only to operators.', 'waitcast' ) );
DocMarkup::note( __( 'That is the recommended way: the app has its own window, so a tab is not closed by mistake, it can lock with the device\'s screen lock, and its sessions are kept past a security plugin\'s forced sign-out.', 'waitcast' ), 'tip' );
DocMarkup::items(
	array(
		__( 'Inside the app the sign-in follows the app\'s own rule, because the app holds more than the console: choosing a desk does not change when it ends, and **End my shift** only releases the desk and offers the desks again.', 'waitcast' ),
		__( 'The console takes the app\'s look: its accent colour, its corners and its light or dark scheme.', 'waitcast' ),
		__( 'On a screen held upright, in the app or on a page, Pause, the closing buttons and End my shift sit at the end of the page, after the queue; held sideways they stay at the top, beside the desk.', 'waitcast' ),
	)
);

DocMarkup::heading( 'console', 'notices', 'bell', $waitcast_sections['notices'] );
DocMarkup::items(
	array(
		__( 'With Site PWA, a console out of sight at a desk keeps checking every 30 seconds and shows a notification when a ticket arrives while the desk\'s queue was empty.', 'waitcast' ),
		__( 'It carries the ticket and the service, never a name.', 'waitcast' ),
		__( 'The browser asks for permission the first time, and the operator can turn these off under More → Preferences → Notifications from screens.', 'waitcast' ),
	)
);
