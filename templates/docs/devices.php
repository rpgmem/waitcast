<?php
/**
 * Documentation topic: devices and panels.
 *
 * Included by templates/admin/documentation.php.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Access\Lookup;
use WaitCast\Admin\DocMarkup;
use WaitCast\Devices\Pairing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$waitcast_sections = array(
	'pair'       => __( 'Pairing a device', 'waitcast' ),
	'list'       => __( 'The device list', 'waitcast' ),
	'health'     => __( 'Storage, files and the clock', 'waitcast' ),
	'notices'    => __( 'Notices and diagnostics', 'waitcast' ),
	'issuer'     => __( 'Configuring an issuer', 'waitcast' ),
	'access'     => __( 'Access records on the issuer', 'waitcast' ),
	'consoles'   => __( 'Consoles in use today', 'waitcast' ),
	'manage'     => __( 'Revoke, pair again and clean-up', 'waitcast' ),
	'panel'      => __( 'Configuring a panel', 'waitcast' ),
	'protection' => __( 'Screen protection', 'waitcast' ),
	'idle'       => __( 'Texts when nobody waits', 'waitcast' ),
	'wake'       => __( 'New-ticket alert', 'waitcast' ),
	'sound'      => __( 'Sound after a restart', 'waitcast' ),
	'defaults'   => __( 'Panel defaults', 'waitcast' ),
	'volumes'    => __( 'Sound', 'waitcast' ),
	'rules'      => __( 'Device rules', 'waitcast' ),
	'sync'       => __( 'Sync groups', 'waitcast' ),
	'updates'    => __( 'Starting, connection and updates', 'waitcast' ),
	'https'      => __( 'HTTPS only', 'waitcast' ),
);

DocMarkup::lead( __( 'Pairs the issuers and panels of each location, shows their state, and configures what each one offers and shows. The **Sync groups** tab makes panels play their screen list together. An administrator also sees two more tabs: **Panel defaults**, what every panel starts from, and **Device rules**.', 'waitcast' ) );
DocMarkup::toc( 'devices', $waitcast_sections );

DocMarkup::heading( 'devices', 'pair', 'link', $waitcast_sections['pair'] );
DocMarkup::steps(
	array(
		__( 'Choose the **Kind**: an issuer (a tablet or totem) or a panel (a screen).', 'waitcast' ),
		__( 'Choose its **Location** and give it a **Name**, up to 50 characters.', 'waitcast' ),
		__( 'Press **Make a pairing code**.', 'waitcast' ),
		__( 'On the device, open the address the screen shows, or scan its QR, and type the code.', 'waitcast' ),
	)
);
DocMarkup::note(
	sprintf(
		/* translators: %d: how many minutes a pairing code lasts. */
		__( 'A code lasts %d minutes and works once.', 'waitcast' ),
		intdiv( Pairing::CODE_TTL, 60 )
	),
	'tip'
);

DocMarkup::heading( 'devices', 'list', 'monitor', $waitcast_sections['list'] );
DocMarkup::para( __( 'Each device shows its state and what needs a look:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'offline: not seen for twice the health interval set in **Device rules**;', 'waitcast' ),
		__( 'an older version, which a reload updates;', 'waitcast' ),
		__( 'not in fullscreen, or no voice to call tickets;', 'waitcast' ),
		__( 'calls the voice did not say, where only the chime played;', 'waitcast' ),
		__( 'online videos that did not play, where the next item showed;', 'waitcast' ),
		__( 'media still downloading, with how many files and since when;', 'waitcast' ),
		__( 'files that do not fit the storage limit;', 'waitcast' ),
		__( 'an unstable connection, or errors of the site.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'Filter the list by location, and tick **Only those that need a look** to keep the active devices that report a warning. WaitCast → Overview links there.', 'waitcast' ) );

DocMarkup::heading( 'devices', 'health', 'database', $waitcast_sections['health'] );
DocMarkup::options(
	array(
		__( 'Storage', 'waitcast' )                  => __( 'What a panel keeps of its media, against the limit it may fill (see Content). A file that does not fit is never downloaded and never plays: the warning says how many files and how much is missing, until media is removed or shortened on the Content screen.', 'waitcast' ),
		__( 'Downloading', 'waitcast' )              => __( 'Information only; it leaves the list on its own once everything is stored.', 'waitcast' ),
		__( 'Unstable connection', 'waitcast' )      => __( 'The times the panel or the issuer got no answer from the site in the last hour, and the time of the last one. It leaves an hour after the last failure.', 'waitcast' ),
		__( 'Errors of the site', 'waitcast' )       => __( 'The times the site answered with an error, as during an update or an outage of the site, which no change on the device fixes. Counted apart from the connection.', 'waitcast' ),
		__( 'Calls not said', 'waitcast' )           => __( 'The calls of the last hour the panel\'s browser took and could not say, even after setting its voice back and trying again: the chime played and the call stayed silent. Restarting the browser on the panel usually brings the voice back. It leaves an hour after the last.', 'waitcast' ),
		__( 'Online videos not played', 'waitcast' ) => __( 'The online videos of the last hour that did not start or reported an error: the panel showed the next item at once. Check the video\'s address, and that the video or stream is still on. It leaves an hour after the last. A panel\'s diagnostic card shows the same counts of the last hour.', 'waitcast' ),
		__( 'Files that do not match', 'waitcast' )  => __( 'A file that failed its check three times in a row is set aside until it changes on the site. Check that media on the Content screen, for example by uploading it again.', 'waitcast' ),
		__( 'Screen items do not show', 'waitcast' ) => __( 'An item that does not reach the screen within 20 seconds (a file that cannot be read, a picture that cannot be drawn) is skipped and the panel goes on with the next one. The warning names the step where the last one stopped, names the item once however often it fails, and leaves when every item shows again.', 'waitcast' ),
		__( 'Clock off', 'waitcast' )                => __( 'Shown when the computer\'s clock is more than two minutes off the site\'s, saying which way and by how much.', 'waitcast' ),
		__( 'Printer', 'waitcast' )                  => __( 'For an issuer set to print, a line under its state says **Printer ready**, with the time of the last print, or **No printer connected**, which is not a warning. Only a printer out of paper, or one that was connected and no longer is, needs a look: the issuer still issues the ticket on its screen. Through the local bridge the line also names the printer and the bridge\'s version, and a bridge not found, out of date or without a printer is its own warning.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'Right after a panel starts or reloads, its storage shows nothing until it has checked what it already keeps; its report then lists the files it holds instead of counting them again as downloading.', 'waitcast' ),
		__( 'Before storing a file, a panel checks its type, and the size of a video or a piece of music, against what the site lists (an image may be served smaller by an optimizer). A file cut short, or an error page sent in its place, is never stored, and the panel tries again at the next update. A file already stored is checked by its saved size and type each time the list changes, without reading it again.', 'waitcast' ),
		__( 'If the panel stops changing items altogether, it starts again on its own within a few minutes.', 'waitcast' ),
		__( 'A panel follows the site\'s clock, not the computer\'s: whether the location is open, which items play today and when, the clock on screen and every countdown read the time the site sends with each answer, kept for a restart without a connection. A wrong date or time on the computer changes nothing on the screen; correct it before something else on that computer depends on it.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'A panel sends all of this with its health report, every few minutes, as counts and sizes only.', 'waitcast' ) );

DocMarkup::heading( 'devices', 'notices', 'bell', $waitcast_sections['notices'] );
DocMarkup::para( __( 'With Site PWA, whoever manages devices receives a notice on the phone when a panel or an issuer stops answering for three times the health interval, and another when it answers again. Each notice names the device and its location and opens this list.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'A device is watched from 30 minutes before its queues open to 30 minutes after they close, so a panel left off overnight is reported before the doors open. A panel follows the queues it shows; an issuer, every queue of its location, whichever it issues for.', 'waitcast' ),
		__( 'A closed day, a holiday and a day closed with Close the day send nothing. A location with no opening hours is watched at any time.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'Each manager can turn the notice off in the app\'s Preferences, under **A panel or issuer stopped answering**.', 'waitcast' ), 'tip' );
DocMarkup::para( __( '**Show diagnostics**, on an active panel\'s **Configure** screen, puts a small card in a corner of that panel for a few minutes (3 by default, from 1 to 10 on **Configure**); **Hide diagnostics** takes it off sooner. Only whoever manages devices can show it. The card says what the panel knows about itself:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'its location and name, its version and page revision, and whether Site PWA is there;', 'waitcast' ),
		__( 'the site\'s time and how far the computer\'s clock is off;', 'waitcast' ),
		__( 'its last answer from the site, the unanswered polls and the site errors of the last hour, and the network;', 'waitcast' ),
		__( 'its storage, and the files downloading, not fitting, set aside or stuck;', 'waitcast' ),
		__( 'what plays now;', 'waitcast' ),
		__( 'whether it has a voice, and the calls it did not say in the last hour, sound without a tap, fullscreen and the screen kept on, with its resolution.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'Opening it sends a health report, so this list shows the same figures. The card reaches the panel at its next request, steps aside during a call, a message and an emergency notice, and never shows a name, a key or an address.', 'waitcast' ) );

DocMarkup::heading( 'devices', 'issuer', 'ticket', $waitcast_sections['issuer'] );
DocMarkup::para( __( 'An active issuer\'s **Configure** opens its own screen. The issuer takes a change at its next request.', 'waitcast' ) );
DocMarkup::para( __( '**Location**, on the **Configure** screen of an issuer or a panel when the site has more than one location, moves the device to another location with no new pairing: it takes effect at the device\'s next request and the device keeps its key. Its queue choice is cleared, because queues belong to a location, and a panel leaves its sync group; every other setting stays. Tickets and access records already issued stay at the location they were issued at.', 'waitcast' ) );
DocMarkup::subheading( __( 'Queues it issues for', 'waitcast' ) );
DocMarkup::para( __( 'Two columns, **Available** and **This issuer**, shown when the location has more than one queue and the issuer gives tickets. With none on the right, the issuer offers every queue of its location, as before. With some, its screen offers only their services, a booking\'s code offers only their services too, and the site refuses a ticket for any other queue. The column\'s heading uses the location\'s word for its queues.', 'waitcast' ) );
DocMarkup::subheading( __( '**Offers**', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Tickets', 'waitcast' )              => __( 'The default: the issuer gives queue tickets.', 'waitcast' ),
		__( 'Bookings', 'waitcast' )             => __( 'A person books a future day of a calendar linked to one of the location\'s services, when the plugin that owns the calendar allows it from an issuer. The person types a name, an e-mail and the CPF or RF, which go to that plugin and are never kept by WaitCast. No ticket is issued.', 'waitcast' ),
		__( 'Tickets and bookings', 'waitcast' ) => __( 'Both.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'The two booking modes are offered only while a plugin that books is active, such as Free Form Certificate with its personal calendars. The issuer only carries what the person types to that plugin, whose own rules decide the days and times, the approval, the e-mails and the receipt; the booking is listed there like any other.', 'waitcast' ) );
DocMarkup::subheading( __( 'What the person sees', 'waitcast' ) );
DocMarkup::para( __( 'One card, one row per thing and one column per screen: **On the issuer** and **On the follow page**. A dash marks what never shows on that screen. Each switch is on until it is turned off. What is turned off is left out of what the site sends, not only hidden on the screen.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'On the issuer: how many people are ahead, on the issued ticket; the estimated wait, on the services and the issued ticket; and reading a booking\'s QR code, the **I have a booking** option of the **Booking** card. With reading off, the issuer also refuses a booking\'s code, so a handheld reader cannot reach what the screen no longer offers.', 'waitcast' ),
		__( 'On the follow page, which the ticket\'s QR code opens on a phone, for the tickets this issuer gives: how many people are ahead, and the estimated wait. A ticket issued from the console follows the page\'s defaults, everything shown.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Other options', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Closed screen title', 'waitcast' ) => __( 'The heading the issuer shows while it cannot issue, up to 80 characters of plain text. Empty, it reads **Ticket issuing is closed**; the line under it, saying when issuing opens again, stays.', 'waitcast' ),
		__( 'Camera', 'waitcast' )              => __( 'Which camera reads a booking\'s QR code where the device reads with its camera: the back one (the default), or the front one, for an issuer facing the public. It needs a Site PWA that honours it; an older one keeps the back camera.', 'waitcast' ),
		__( 'Other camera button', 'waitcast' ) => __( 'A switch below **Camera** shows a button over the camera that turns to the other one for that reading, for a code the chosen camera cannot see. Off by default, shown only on a device with two cameras; the next reading opens the chosen camera again.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Printing', 'waitcast' ) );
DocMarkup::para( __( 'A receipt printer attached to the tablet prints each ticket the issuer gives. The tablet talks to the printer by itself; the site keeps only what it should do. Until a printer is connected on the tablet, the issuer shows nothing about printing.', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Print each ticket', 'waitcast' )   => __( 'Off by default. On, the issuer prints the ticket it shows: the location\'s **Paper header**, the date and time, the code, the sector, where it is, the service, the QR code of the follow page and the location\'s two lines under it. Never the name, and never how many people are ahead.', 'waitcast' ),
		__( 'Connection', 'waitcast' )          => __( 'A USB cable first, which needs a tablet with USB OTG; Bluetooth where it has none; **Local bridge** for an issuer that runs on a computer with Windows or Linux, printing to a printer installed on that computer.', 'waitcast' ),
		__( 'Paper width', 'waitcast' )         => __( '80 mm, the common receipt, or 58 mm.', 'waitcast' ),
		__( 'Printer brand', 'waitcast' )       => __( 'Fills **Table number**, **Characters per line** and **QR code** with what the brand\'s manual gives: Epson and Elgin draw the QR code themselves, Bematech prints it as an image and is switched to ESC/POS for each print and back after it, and **Generic** prints the QR code as an image, which almost every printer takes. The fields stay editable and what is saved is what prints; a brand whose fields were changed reads as **adjusted**. **Custom** names no brand. When the issuer reports a printer the brand fits, by its USB maker or its name, this card says so and **Use** picks the brand here, kept only when the form is saved.', 'waitcast' ),
		__( 'Accents table', 'waitcast' )       => __( 'The character table the printer uses for accents: Portuguese (code page 860), the default, or Latin (code page 850). If the test print shows wrong letters in place of accents, switch to the other table.', 'waitcast' ),
		__( 'Table number', 'waitcast' )        => __( 'The number this printer gives the table above, from its manual. Makers number their tables differently, so a printer that prints wrong letters in both tables may need it. Empty uses the usual number: 3 for code page 860 and 2 for 850.', 'waitcast' ),
		__( 'Characters per line', 'waitcast' ) => __( 'The paper\'s by default: 48 on 80 mm and 32 on 58 mm. Some 80 mm printers hold 42; if the test print\'s lines break early or run past the edge, choose another.', 'waitcast' ),
		__( 'QR code', 'waitcast' )             => __( 'Printed as an image by default, which almost every thermal printer prints. **Drawn by the printer** sends fewer bytes and prints faster, for a printer that has the command; one without it prints no QR code, or a garbled one.', 'waitcast' ),
		__( 'QR code size', 'waitcast' )        => __( '**Large**, **Medium** or **Small**, for the image and the printer\'s own code alike. An issuer never saved prints Large on 80 mm and Medium on 58 mm. Each step down uses less paper on every ticket; print the test paper and read its code with a phone before keeping a smaller size. The test paper\'s code is as large as a real ticket\'s.', 'waitcast' ),
		__( 'Configure printer', 'waitcast' )   => __( 'Shows a six-digit setup code here and opens the printer panel on the issuer, which asks for it. The code is valid for 10 minutes and once, a new one replaces it, and five wrong codes spend it. The panel also opens by holding the issuer\'s logo for five seconds; it asks for a code all the same.', 'waitcast' ),
		__( 'Print test', 'waitcast' )          => __( 'Asks the issuer to print its test paper with the saved settings, whatever the connection, and shows here what happened within a few seconds: printed, out of paper, the printer not connected, or no answer within 10 minutes. It stays off, with the reason beside it, while printing is off, no printer was configured on the issuer yet, the issuer is offline, or this form has changes not saved.', 'waitcast' ),
		__( 'Test tables', 'waitcast' )         => __( 'Asks the issuer to print, under the same conditions, one line for each table number from 0 to 19, each with the same accented letters. The paper names the table number and brand saved now and marks that line, so a line that prints right only needs confirming; otherwise, the line whose letters print right gives the number to type in **Table number**, for a printer whose manual is not at hand.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'On the printer panel, **Connect** beside USB or Bluetooth opens the browser\'s list of printers; a way the tablet does not have says so. Once connected, **Print test** prints a made-up ticket between two banners and issues nothing. The tablet remembers the printer and reopens it by itself after a reload or when the cable is plugged in again; a Bluetooth printer that was turned off is connected again from the panel.', 'waitcast' ) );
DocMarkup::subheading( __( 'Printing from a computer: the local bridge', 'waitcast' ) );
DocMarkup::para( __( 'A browser cannot reach a printer whose driver the computer already owns. The WaitCast Bridge is a small program that carries the ticket from the issuer to that printer. It has no window, listens only on the computer itself, and trusts the first site that uses it.', 'waitcast' ) );
DocMarkup::steps(
	array(
		__( 'Install the printer on the computer with its own driver, and print a page from the system to check it. On Windows, the vendor\'s driver (such as Epson\'s Advanced Printer Driver) reports a printer out of paper; the generic text driver prints but never says so.', 'waitcast' ),
		__( 'On Devices, set the issuer\'s **Connection** to **Local bridge** and save. Then open the issuer on that computer and open its printer panel with **Configure printer**.', 'waitcast' ),
		__( 'The panel says **Bridge not found on this computer** and offers the bridge for Windows and for Linux, from this version\'s release on GitHub, with the SHA-256 of both files. Download the one for the computer and open it with a double click.', 'waitcast' ),
		__( 'Windows may stop an unknown program with **Windows protected your PC**: choose **More info**, then **Run anyway**. The bridge copies itself to the user\'s folder, starts with every sign-in of that user and says once that it is running. Nothing needs an administrator.', 'waitcast' ),
		__( 'Back on the issuer, choose **Search again**. The first time, Chrome may ask to let the site reach devices on the local network: allow it. On a managed computer the policy **LocalNetworkAccessAllowedForUrls** can allow the site beforehand.', 'waitcast' ),
		__( 'Choose the ticket printer from the list, receipt printers first, and print a test. **Show all printers** lists the ones the bridge hides, such as a printer to PDF.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'The bridge starts with the session of the user who installed it. A computer that signs in with another account needs it installed there too.', 'waitcast' ),
		__( 'To move the bridge to another site, open the program again: it forgets the site it trusted, and the next issuer that opens on that computer becomes the trusted one.', 'waitcast' ),
		__( 'On Linux the bridge runs as a service of the user\'s session and prints to a USB printer the system lists, or to a printer of the print system that takes raw jobs.', 'waitcast' ),
		__( 'Devices warns **Bridge not found**, **Bridge without a printer** and **Bridge out of date**. Out of date compares what the bridge speaks with what this version needs, not the version number, so a release that did not change the bridge never raises it.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'How the issuer behaves', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'It starts on a **Loading** screen and offers its queues only once the site says the location is open, so a reload outside the hours never shows them for a moment. It keeps the last closed state it heard, never a name, and shows the closed screen at once on a restart until the next opening.', 'waitcast' ),
		__( 'Its first step shows **General service** and one card per priority level, in calling order, each with the level\'s colour, name, explanation and the icons of its groups (Settings → **Priorities and order** → **Priority tickets**). The estimated wait on the services is the chosen level\'s, and the issued ticket names its level on the badge.', 'waitcast' ),
		__( 'After a booking\'s QR code only the last level\'s card stays, because a booking\'s priority ticket always joins the last level.', 'waitcast' ),
		__( 'It asks for a full name, and refuses a second ticket under the same name for the same service only within 5 minutes of the first, while that one still waits or is being served. That stops a double tap or a retry after a slow answer, and lets a namesake who arrives later through. The person sees **A ticket under this name was just issued. If it is yours, ask the staff.**, never the other ticket\'s code. The console never refuses a name.', 'waitcast' ),
		__( 'When the site does not answer, it asks again after 5 seconds, then 5 seconds later after each failure, up to every 30 seconds, and from 5 seconds again once an answer comes. After 30 seconds without an answer, the start or the queues give way to **No connection. The page keeps trying.**; the closed screen and a person halfway through stay as they are.', 'waitcast' ),
		__( 'Between asks it reads its location\'s change file every 5 seconds, the same small file the panels read, and asks the site only when the file changes, when the file cannot be read, at the moment issuing opens or stops, and at least every 5 minutes. A ticket issued or called, or a change to the location, its services, its desks, its hours, a holiday added or removed, the issuer\'s own settings, the priority levels or the call order, reaches it within those 5 seconds; a booking source or the theme\'s logo, within 5 minutes. Where the site cannot keep the file, it asks every 30 seconds as before.', 'waitcast' ),
		__( 'A day closed early on the console closes the issuer as if its hours had ended, until the next working day.', 'waitcast' ),
		__( 'The issued ticket stays on screen 15 seconds; a step left unfinished returns to the start after 45 seconds.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'The **Booking** card', 'waitcast' ) );
DocMarkup::para( __( 'When the issuer offers both, the card opens a choice between **I have a booking** and **Book another day**, and **Back** from either returns to it; when it offers one, the card carries that one\'s name and opens it at once. **Book another day** goes through:', 'waitcast' ) );
DocMarkup::steps(
	array(
		__( 'the service, when several have a calendar to book, each by its own name (**Back** returns to the list);', 'waitcast' ),
		__( 'the day, on a month that marks with a dot only the days with a free place, from tomorrow on, because today belongs to tickets; its arrows reach only months with a free place;', 'waitcast' ),
		__( 'the time, the name and the e-mail;', 'waitcast' ),
		__( 'the CPF or RF on a keypad, shown only as dots;', 'waitcast' ),
		__( 'the terms, then a receipt with the day, the time and a QR to photograph.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'The screen returns to the start 45 seconds after the receipt. Everything typed leaves the screen with the receipt, with **Back**, or when the person walks away.', 'waitcast' ) );

DocMarkup::heading( 'devices', 'access', 'id-card', $waitcast_sections['access'] );
DocMarkup::para( __( '**What this issuer is for**, at the top of **Offers**:', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Queue', 'waitcast' )            => __( 'The default: tickets only. The mode under **Offers** applies only while the issuer serves the queue.', 'waitcast' ),
		__( 'Access', 'waitcast' )           => __( 'Records who enters the building and gives no ticket: nothing reaches a queue and the panels are left alone.', 'waitcast' ),
		__( 'Queue and access', 'waitcast' ) => __( 'Gives the ticket and records the entry.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'Access control needs Free Form Certificate, active and in a version that offers access records, because the audit of every record and the link to an existing account are kept there. Without it, **Offers** says so and the issuer gives queue tickets only, even one set to **Access** before.', 'waitcast' ) );
DocMarkup::subheading( __( 'The **Access record** card', 'waitcast' ) );
DocMarkup::items(
	array(
		__( '**CPF or RF**, **E-mail** and **Photo** are each **Not asked**, **Optional** or **Required**; the full name is always asked.', 'waitcast' ),
		__( 'The **Purpose notice** shows on the last step, before the person confirms, and each entry keeps the notice the person read. Confirming declares the person is 18 or over, and the screen says so. Nothing is sent before **Confirm entry**.', 'waitcast' ),
		__( 'One record is kept per CPF or RF: a later entry with the same document updates the name and the e-mail and keeps at most two photos (see Access records). A photo more than a year old is asked again, even where **Photo** is **Optional**.', 'waitcast' ),
		__( '**Keep the records for (days)**: from 90 to 366, 90 by default. Each night the entries older than that are deleted, and then each person left with no entry, with their photo.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A record never outlives Free Form Certificate\'s audit of it: the card refuses a number above **Log Retention (days)**, in Free Form Certificate → Settings → Advanced, and refuses to save while that log or its **Entries from other plugins** item is off; if that retention is lowered later, the shorter one applies. Lowering the number asks for a confirmation, because the next night deletes what it no longer covers. Above 90 days the card reminds you that personal data is kept only as long as its purpose needs.', 'waitcast' ) );
DocMarkup::subheading( __( 'On the issuer', 'waitcast' ) );
DocMarkup::steps(
	array(
		__( 'An **Access** issuer\'s start screen, **Register your entry**, shows one card, **Going in?**, whose **Start** begins the entry; on a **Queue and access** issuer the steps follow the name, or the kind after a booking is read.', 'waitcast' ),
		__( 'The CPF or RF first, where it is asked; then the full name, the e-mail and the photo. An optional field may be left empty.', 'waitcast' ),
		__( 'The photo uses the front camera, which is on only while that step shows; **Take again** replaces it.', 'waitcast' ),
		__( 'The confirmation: **Confirm entry**, or **Confirm and issue ticket**, which sends the entry with the ticket, so a refused field issues nothing and opens the step to fix.', 'waitcast' ),
	)
);
DocMarkup::para( __( '**Back** forgets the CPF or RF, and everything typed leaves the screen with the entry or after 45 seconds away.', 'waitcast' ) );
DocMarkup::subheading( __( 'A visitor already recorded', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'The issuer shows **Visitor found** with the first name and the photo on record, and nothing else of the record.', 'waitcast' ),
		__( '**Continue** goes straight to the confirmation, or to a new photo when the one on record is more than a year old.', 'waitcast' ),
		__( '**Not this person: take a new photo** keeps the one on record as the previous one, marked as not matching.', 'waitcast' ),
		sprintf(
			/* translators: %d: how many lookups an issuer may make in an hour. */
			__( 'An issuer may look up %d people an hour; past that, or when the lookup fails, it asks the data as for someone new.', 'waitcast' ),
			Lookup::PER_HOUR
		),
	)
);
DocMarkup::para( __( 'The CPF or RF, the name, the e-mail and the photo are encrypted; the photo is stored in a folder the server is told never to serve. Every entry and every lookup is written to Free Form Certificate\'s activity log, with record numbers only. An operator can also register an entry on the console under their own account, choosing the issuer it counts for; the console always asks the CPF or RF.', 'waitcast' ) );

DocMarkup::heading( 'devices', 'consoles', 'users', $waitcast_sections['consoles'] );
DocMarkup::para( __( '**Consoles in use today**, below the devices and under the same location filter, lists every desk an operator holds or left for a pause today:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'the operator and since when;', 'waitcast' ),
		__( 'what the desk is doing: serving a ticket (shown by its code), free, or on a pause with its reason;', 'waitcast' ),
		__( 'whether its console is online, that is, heard from in the last three minutes. A console in a hidden browser tab stops asking, so it may show offline while its operator is still at the desk; one in the Site PWA app with notifications on keeps asking every 30 seconds.', 'waitcast' ),
	)
);
DocMarkup::para( __( '**Release** frees a desk its operator left held without ending the shift, which would otherwise keep it until the end of the day. It is refused while a ticket is being served there: the operator finishes it or marks it absent first, then chooses a desk again on the console.', 'waitcast' ) );

DocMarkup::heading( 'devices', 'manage', 'key', $waitcast_sections['manage'] );
DocMarkup::options(
	array(
		__( 'Revoke', 'waitcast' )                => __( 'For a device lost or replaced: its token stops working at once, and pairing it again takes a new code.', 'waitcast' ),
		__( 'Pair again', 'waitcast' )            => __( 'Makes a code for that same device, when its browser lost its key, the device was replaced or it was revoked. It keeps its name, location and panel settings and comes back active; once the code is used, its old key stops working. On the device, open the address or scan the QR, which carries the code, even while the page still shows the old pairing.', 'waitcast' ),
		__( 'Revoked automatically', 'waitcast' ) => __( 'A device that has not reached the site for the days set in **Revoke a device not seen for (days)**, under **Device rules** (7 by default, from 1 to 30) is revoked by the daily job. That covers a lost or stolen device that was switched off; one kept on is stopped only by revoking it here.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'Before a long closure, such as a school break, raise that number of days, or pair the devices again afterwards.', 'waitcast' ) );
DocMarkup::para( __( 'A revoked device stays on the list, last, for 30 days, with the date it leaves under its state; then the daily job deletes it with its health report. A device that is not revoked is never deleted.', 'waitcast' ) );

DocMarkup::heading( 'devices', 'panel', 'layout', $waitcast_sections['panel'] );
DocMarkup::para( __( '**Configure**, on an active panel, sets:', 'waitcast' ) );
DocMarkup::table(
	array( __( 'Layout', 'waitcast' ), __( 'What it shows', 'waitcast' ) ),
	array(
		array( __( 'A', 'waitcast' ), __( 'The tickets in a strip beside the content.', 'waitcast' ) ),
		array( __( 'B', 'waitcast' ), __( 'A call takes the content\'s place for a moment; the previous and next tickets stay in view.', 'waitcast' ) ),
		array( __( 'C', 'waitcast' ), __( 'A call shows over the content.', 'waitcast' ) ),
		array( __( 'D', 'waitcast' ), __( 'Content only.', 'waitcast' ) ),
	)
);
DocMarkup::items(
	array(
		__( '**Theme**: the panel\'s look, its fonts, corners and spacing. **Standard** is the plugin\'s own; another plugin can add more. The accent and the background always win over the theme;', 'waitcast' ),
		__( 'the orientation and the colours; the accent must contrast with the background, so a ticket reads from afar. A service with a **Card colour**, set on its location\'s **Queues and services** tab, shows its calls in that colour instead;', 'waitcast' ),
		__( 'how many next tickets show, how often a call is repeated, and whether names show: **Names on the call** follows Devices → **Panel defaults** unless it says otherwise, and that option says what the default decides now;', 'waitcast' ),
		__( 'whether the logo shows: the one chosen in Settings → **General**;', 'waitcast' ),
		__( 'which queues it calls, in two columns, **Available** and **This panel**, as an issuer\'s; none on the right means every queue;', 'waitcast' ),
		__( 'its **Location**, as an issuer\'s: moving it clears the queues it calls and takes it out of its sync group;', 'waitcast' ),
		__( 'which of the playing track\'s name, artist and album show (name and artist by default), and **"Now playing" before the track**, beside its note (off by default);', 'waitcast' ),
		__( 'the position dots, on images, videos and web pages and on posts. They count everything that plays now, media and posts together; turning one off hides them only while that kind shows;', 'waitcast' ),
		__( '**Priority badge**, on by default: one mark on a priority call and beside a priority ticket in the next and previous lists, white on the level\'s colour: **80+** for the level of people aged 80 or over alone, the priority icon for the others. A screen reader says the level\'s name.', 'waitcast' ),
		__( '**Service name**: the service on the call and in the next tickets. A new panel starts without it, and a panel that existed before the option keeps it on. The call keeps its service\'s colour, and the general or priority kind always shows;', 'waitcast' ),
		__( '**Where it is**, on by default: on a panel that shows several queues, the call says where the ticket\'s queue is, as written in the queue\'s **Where it is** (Locations → **Queues and services**), beside a pin. It is never spoken, and a panel of one queue never shows it.', 'waitcast' ),
	)
);
DocMarkup::para( __( '**Apply to other panels**, at the end of **Configure**, copies the saved configuration to the panels ticked there, grouped by location: layout, orientation, what shows on the screen, colours, tickets and screen protection. Names, locations and pairing are never copied, and the queues shown reach only panels of the same location. The screen then names the panels updated and any left as they were.', 'waitcast' ) );
DocMarkup::note( __( 'Save first: **Apply to other panels** copies what is saved, not what is being edited.', 'waitcast' ) );
DocMarkup::subheading( __( 'What a panel shows on its own', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'The weather of its location beside the clock: an icon, the temperature and today\'s highest and lowest, in degrees Celsius. Layout A puts the logo on a line of its own and the weather with the clock on the next. It needs the location\'s coordinates (Locations → General → **Weather**); **The weather, where the location has its coordinates**, in **Configure**, turns it off on one panel, and **Keep the weather for (minutes)**, in **Panel defaults**, says how often the site asks for a forecast.', 'waitcast' ),
		__( 'The kind of each call (priority or general), with its service where **Service name** is on. Between calls, the call\'s place says how many wait.', 'waitcast' ),
		__( 'The next tickets in the order the location\'s call order will call them across the queues the panel shows, priority rule included. The list shows as many as fit its space, up to the panel\'s number, and ends in an ellipsis when more wait. Where desks serve priority only or prefer a service, which desk calls next is not known, so the list is the best guess of the next calls, not a promise.', 'waitcast' ),
		__( 'When no desk is serving a ticket of its queues, the ticket moves to **Previous** and the call\'s place asks people to wait to be called, or, when nobody waits, to take a ticket at the issuer. The next call brings it back.', 'waitcast' ),
		__( 'Calls made close together, even within the same second, are announced one after another in the order they were made: each stays on screen until two seconds after its voice ends, and **Previous** shows the call before it. A ticket called again while it still waits there is announced once.', 'waitcast' ),
		__( 'It follows the opening hours by the issuer\'s rule. Outside them, a panel with nobody waiting says **Service closed** and when it reopens; while people still wait, it keeps asking them to wait to be called. A location with no hours set is always open.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'Right of the clock, small dim signs show the panel\'s own state, for whoever looks after it, and nothing while all is well. They step aside during a call, a message and an emergency, and carry no number or name:', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Weak wifi', 'waitcast' )     => __( 'Alternating with a crossed-out one, from the first time the panel gets no answer from the site until the next answer; never for an error of the site. After a few failures in a row the **No connection** notice covers the screen.', 'waitcast' ),
		__( 'Download ring', 'waitcast' ) => __( 'An arrow in a ring that fills while media downloads, gone once everything is stored.', 'waitcast' ),
		__( 'Storage', 'waitcast' )       => __( 'A cylinder with an exclamation mark while a file does not fit the storage limit, shown only once the downloads end, so the two never appear together.', 'waitcast' ),
	)
);

DocMarkup::heading( 'devices', 'protection', 'shield', $waitcast_sections['protection'] );
DocMarkup::para( __( 'A screen left on the same image for hours can keep a shadow of it: for a while on LCD, for good on OLED and plasma. So a panel never sits still, on every layout, and this cannot be turned off.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'The layout stands inside a margin of 2% of the screen\'s short side on each side, which also helps a TV that crops its edges. The background fills the screen and does not move.', 'waitcast' ),
		__( 'It moves within that margin by a pixel or two when the content changes, once the last step is at least 15 seconds old, and otherwise every 30 seconds; never while a call is highlighted.', 'waitcast' ),
		__( 'Each side sweeps the whole margin and back in 20 to 40 minutes, and a restart carries on where it stopped, so no edge of the logo, the clock or the frames stays on the same pixels.', 'waitcast' ),
		__( 'The call\'s solid block shows the ticket while the voice calls it and for **Seconds a call stays highlighted** after (20 by default, from 10 to 120, in **Configure** → **Tickets**). It then turns into a dark outline reading **Wait for your call**, and the ticket stays readable under **Last call**. The logo, the labels and the frames are slightly dimmed all the time.', 'waitcast' ),
	)
);
DocMarkup::para( __( '**Turn off outside opening hours**, in **Configure** → **Screen protection**, is on for every panel:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'while the location is closed (after the hour after closing, and on closed days), only items marked **Outside opening hours** play, never those marked **Always**;', 'waitcast' ),
		__( 'with none to play, the screen turns black with a small, dim clock that moves every few minutes, and lights again an hour before opening;', 'waitcast' ),
		__( 'a message, an emergency notice and a call light it while they last;', 'waitcast' ),
		__( 'turned off, the panel plays **Always** at night: fine for a content-only panel, but a panel with tickets then keeps its layout on all night.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'The page keeps the screen awake so the panel is ready at opening; a browser cannot switch a TV off. For a real power-off, use the TV\'s own timer or a smart plug. On an OLED TV, also turn on its own protections, often called pixel shift and logo luminance.', 'waitcast' ), 'tip' );

DocMarkup::heading( 'devices', 'idle', 'text', $waitcast_sections['idle'] );
DocMarkup::para( __( 'While the location is open and no ticket waits, the call block shows a ticket, **Take a ticket** and **at the issuer nearby to be served**. **Texts when nobody waits**, in **Configure**, changes them for this panel, such as when the issuer is in another room:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( '**Title**, up to 40 characters, and **Where to go**, up to 80; plain text, on one line.', 'waitcast' ),
		__( 'A field left empty keeps the standard text, in the site\'s language.', 'waitcast' ),
		__( '**Apply to other panels** copies them with the rest of the configuration.', 'waitcast' ),
	)
);

DocMarkup::heading( 'devices', 'wake', 'bell', $waitcast_sections['wake'] );
DocMarkup::para( __( 'When a panel\'s queues have been still for a while, the desks may stop looking at the screen. **New-ticket alert**, in **Configure**, draws their attention to the next ticket that arrives:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( '**Alert when a ticket arrives after the queues were idle**, on by default. Idle means nobody waiting or being served in the queues the panel shows, and no ticket moving in them for **Minutes without movement** (10 by default, from 10 to 120, in steps of 5).', 'waitcast' ),
		__( 'Issuing, returning, forwarding, calling, finishing and marking absent are movement. Only a ticket from the issuer, a booking or a forward from a queue the panel does not show raises the alert; a ticket an operator creates in the console counts as movement and raises nothing.', 'waitcast' ),
		__( '**Alert the day\'s first ticket too**, off by default: the first ticket of the day in the panel\'s queues alerts as well.', 'waitcast' ),
		__( 'Never outside the issuing hours, during an emergency notice, on a content-only panel or for a ticket carried from the day before. Two tickets close together alert once, and an alert a panel has not shown within a minute is dropped.', 'waitcast' ),
		__( 'The text is the same on every panel: **New-ticket alert** in Devices → **Panel defaults**.', 'waitcast' ),
		__( 'On the panel the alert takes the call\'s place: an outline with a bell, **Attention** and the text, never a ticket. Two soft rising notes play, the voice reads the text once and the notes play again; the card leaves 2 seconds after the sound, and the music and videos behave as for a call.', 'waitcast' ),
		__( 'A call takes the card\'s place at once, and one that arrives before the card shows drops it; a message on screen makes it wait.', 'waitcast' ),
		__( 'The consoles of the desks that serve the ticket\'s queue can show the alert too, when **Show the new-ticket alert on consoles** is on in **Operator console**.', 'waitcast' ),
	)
);

DocMarkup::heading( 'devices', 'sound', 'music', $waitcast_sections['sound'] );
DocMarkup::para( __( 'A browser blocks sound on a page nobody has touched, so after a reload, or when the computer starts, a panel in a browser tab shows the sound button and stays silent until someone taps it. In Chrome:', 'waitcast' ) );
DocMarkup::steps(
	array(
		__( 'In Chrome or Edge 158 or later on a computer, the pairing screen shows **Install the app**: click it before pairing, and the device page opens as the WaitCast app. Otherwise follow the next step.', 'waitcast' ),
		__( 'On the panel, click Install in the address bar. The panel opens in a window of its own as the WaitCast app, keeping its pairing, since the app and the browser share the site\'s storage. An installed app may play sound without a tap.', 'waitcast' ),
		__( 'Open `chrome://apps`, right-click WaitCast and choose to start the app when you sign in, so the panel comes back by itself when the computer restarts.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'The app covers the device page only, nothing else of the site.', 'waitcast' ) );
DocMarkup::note( __( 'Firefox shows no **Install the app** button and does not install the panel as an app. Use Chrome, Edge or Opera for a panel, or let the site play sound in Firefox: click the permissions icon in the address bar and set Autoplay to Allow Audio and Video.', 'waitcast' ) );
DocMarkup::note( __( 'Where Chrome is managed and installing apps is blocked, ask whoever manages it for the AutoplayAllowlist policy with the site\'s address, which allows the sound without installing anything.', 'waitcast' ), 'tip' );

DocMarkup::heading( 'devices', 'defaults', 'layout', $waitcast_sections['defaults'] );
DocMarkup::para( __( 'For every panel, under Devices → **Panel defaults**, which only an administrator opens; a panel\'s **Configure** can say otherwise where it has the same option.', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Show names on panels', 'waitcast' )           => __( 'Whether panels show names. A name is shown as the first name and the initials of the surnames, and each panel can say otherwise.', 'waitcast' ),
		__( 'Keep the weather for (minutes)', 'waitcast' ) => __( 'From 10 to 180, 30 by default: how long the site keeps a location\'s forecast before asking Open-Meteo again, in the background, so a panel never waits for it. A forecast twice as old, and at least three hours old, is no longer shown.', 'waitcast' ),
	)
);

DocMarkup::heading( 'devices', 'volumes', 'music', $waitcast_sections['volumes'] );
DocMarkup::para( __( 'The volumes of every panel, on Devices → **Panel defaults** → **Sound**, in the screen\'s order. The content pauses during each call and goes on after it. A panel takes a change on its next request, within a few seconds, without reloading.', 'waitcast' ) );
DocMarkup::table(
	array( __( 'Sound', 'waitcast' ), __( 'Volume', 'waitcast' ) ),
	array(
		array( __( 'Emergency tones', 'waitcast' ), __( 'Always 100%.', 'waitcast' ) ),
		array( __( 'Voice', 'waitcast' ), __( 'Always 100%: it is the device\'s own and can only be lowered. It is the reference, so set the panel\'s TV or speaker by ear on it.', 'waitcast' ) ),
		array( __( '**Chime volume**', 'waitcast' ), __( 'From 50% to 100%, 90% by default.', 'waitcast' ) ),
		array( __( '**Content volume (music and videos with sound)**', 'waitcast' ), __( 'From 30% to 80%, 70% by default, and never above the chime volume minus 20 points: lowering the chime lowers the content with it, and the screen says so.', 'waitcast' ) ),
		array( __( '**Streams and embedded videos volume (YouTube, Vimeo, HLS)**', 'waitcast' ), __( 'From 15% to 80%, 45% by default, and never above the chime volume minus 20 points. A stream plays its own audio, which the site cannot measure or even out, and YouTube plays louder than the site\'s files, so it has a volume of its own; it has no test button, since there is no stream to test it with.', 'waitcast' ) ),
	)
);
DocMarkup::para( __( 'A panel can have volumes of its own, in the **Volumes** card of its screen in Devices, for a smaller room or a louder hall. The card is drawn as the Sound card, with a toggle beside each slider: off, the volume follows the Sound card, whose value the slider shows; on, the panel plays at its own. The same bounds apply, the content and the streams stay at least 20 points below the chime the panel plays, and **Test** plays the chime or the content on that panel. A change reaches the panel within a few seconds.', 'waitcast' ) );
DocMarkup::subheading( __( 'Testing the sound', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'Each row has a **Test** button that plays its sound once at the level the row shows now, saved or not: the red emergency tone, the test phrase, the chime, or ten seconds from the middle of a music track.', 'waitcast' ),
		__( '**Play the tests on** chooses where: this computer, or an active panel, which plays the test at its next request, within two minutes. Set the TV or speaker by the voice first, then the chime and the content by their sliders.', 'waitcast' ),
		__( 'The content is tested on a panel only, from a track it has downloaded, at its measured gain; a panel with no music plays a reference tone.', 'waitcast' ),
		__( 'A panel that may not play sound without a tap shows its sound button, and one tap plays the test.', 'waitcast' ),
		__( 'Only whoever manages devices sees the panels; the voice needs Site PWA.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Phrases and chime', 'waitcast' ) );
DocMarkup::para(
	sprintf(
		/* translators: 1: the ticket token, 2: the desk token, 3: the service token, 4: the sector token. */
		__( 'The phrase a panel speaks for a call with a desk and for one without, where %1$s is the ticket, %2$s the desk, %3$s the service and %4$s the sector\'s name; empty uses the built-in phrase. A phrase without %1$s is refused and the stored one kept.', 'waitcast' ),
		'`{{ticket}}`',
		'`{{counter}}`',
		'`{{service}}`',
		'`{{sector}}`'
	)
);
DocMarkup::items(
	array(
		__( 'The ticket is spoken one character at a time (S A 0 0 1), so a priority level\'s letter and the service\'s are never read as a word.', 'waitcast' ),
		__( 'The sector is spoken by its name, never by its code: on a panel of several queues, and for a ticket forwarded from another sector on a panel of one queue. A phrase without the sector\'s token says the name first ("Human Resources, ticket 1 2, desk 3"); a phrase with it says the name where the token is.', 'waitcast' ),
		__( 'The chime is an MP3 or OGG on this site, such as one uploaded to the Media Library; empty plays the built-in chime. A panel reads the phrases and the chime when it loads, so reload it after a change.', 'waitcast' ),
		__( 'A chime file is brought to the same loudness as the music and videos before the call volume applies, so a file recorded loud or quiet plays at the same level, also on an iPhone or iPad.', 'waitcast' ),
		__( 'The voice is the device\'s own and cannot be measured: it follows the call volume over the volume of the device\'s voice.', 'waitcast' ),
		__( '**New-ticket alert** is what a panel shows and says when a ticket reaches queues that were idle, on the panels that alert (Devices → Configure); empty uses the built-in text, and it is cut at 160 characters.', 'waitcast' ),
	)
);

DocMarkup::heading( 'devices', 'rules', 'gauge', $waitcast_sections['rules'] );
DocMarkup::para( __( 'Under Devices → **Device rules**, which only an administrator opens.', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Device health interval (seconds)', 'waitcast' ) => __( 'From 60 to 3600, 60 by default: how often a device\'s visit is recorded; a device is offline after twice that.', 'waitcast' ),
		__( 'Tickets per minute per issuer', 'waitcast' ) => __( 'From 1 to 60, 6 by default: how many tickets an issuer may issue a minute, refused attempts included, so a device cannot try names faster than it could issue.', 'waitcast' ),
		__( 'Bookings per hour per issuer', 'waitcast' )  => __( 'How many bookings an issuer may make an hour, refused attempts included; 10 by default.', 'waitcast' ),
		__( 'Revoke a device not seen for (days)', 'waitcast' ) => __( 'From 1 to 30, 7 by default: after how many days without a visit the daily job revokes a device. A revoked device is paired again with a new code.', 'waitcast' ),
	)
);

DocMarkup::heading( 'devices', 'sync', 'sync', $waitcast_sections['sync'] );
DocMarkup::para( __( 'Under Devices → **Sync groups**. Panels of one location in a group work out what to show from the site\'s clock instead of each one\'s own timer, so they keep together however far apart they were switched on.', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Same item', 'waitcast' ) => __( 'Every panel of the group shows the same item at the same moment, a video at the same second. Only the first panel plays a video\'s sound, so two screens never echo; the music and the voice stay each panel\'s.', 'waitcast' ),
		__( 'Spread', 'waitcast' )    => __( 'The panels show the same list an equal share of the round apart, so a corridor of screens shows different items. Each plays its own sound.', 'waitcast' ),
	)
);
DocMarkup::steps(
	array(
		__( 'Give the group a **Name** and choose its **Location** and **Mode**.', 'waitcast' ),
		__( 'Tick the **Panels of this location** that join it, and press **Save group**.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'A panel is in one group only: a panel already in another group shows its group\'s name and cannot be ticked.', 'waitcast' ),
		__( 'The panels count their place in the order they were paired; the Devices list shows each one\'s place under its name.', 'waitcast' ),
		__( 'A group plays only the screen items every member plays. An item kept to some panels (Content → the item\'s rules) plays on none of the group\'s panels unless it names all of them, and the Content screen says so under the item.', 'waitcast' ),
		__( 'A panel whose file has not finished downloading shows the next item it has, and joins the group again at the next item.', 'waitcast' ),
		__( 'With fewer than two panels, a group does not sync: a revoked panel, or one moved to another location, leaves it without anything to do.', 'waitcast' ),
		__( 'Deleting a group lets its panels play alone at their next request.', 'waitcast' ),
	)
);

DocMarkup::heading( 'devices', 'updates', 'sync', $waitcast_sections['updates'] );
DocMarkup::subheading( __( 'Starting', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'A panel starts on a loading screen with WaitCast\'s mark, or the site\'s logo where Settings asks for it, and nothing of its layout. It stays at least two and a half seconds so it does not flash, but leaves at once for a call, a message or an emergency notice; a closed location goes straight to black.', 'waitcast' ),
		__( 'After five seconds it says **Connecting**; after twenty without an answer it shows the last board it kept today and goes on as offline.', 'waitcast' ),
		__( 'Started without a connection, it shows what it kept at once and asks the site again after 10, 20, 40, 80 and 160 seconds, then every 160 seconds, until an answer. The board it keeps leaves out messages, emergency notices and the diagnostic card.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'How a panel learns of a change', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'A small file under uploads, in the `waitcast-signal` folder, one per location, named by a code made from the site\'s encryption key and holding only the moment of the last change. The web server hands it out without running WordPress, so the panel reads it every 2 seconds at almost no cost, and asks for the board when it changes and every 30 seconds whatever it says. A call shows as quickly as before; a message or emergency notice that runs out, and the opening hours, take up to 30 seconds.', 'waitcast' ),
		__( 'The content has a file of its own in the same folder, read every minute. The panel asks for the content when an item is added, changed, moved or removed, when a post is published, edited or taken down, or when a file is replaced; and every 15 minutes whatever the file says, and at once when the day turns, so an item that starts or ends on a date never waits.', 'waitcast' ),
		__( 'Where the folder cannot be written, or the uploads are served from another address, the panel asks the site every 2 seconds, as it always did.', 'waitcast' ),
		__( 'A device waits up to 25 seconds for each answer. Past that it counts the request as unanswered, so a connection that hangs never holds a panel or an issuer still.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Updates', 'waitcast' ) );
DocMarkup::para( __( 'Every answer names the version of the device page; once it differs from the one the device runs, the device reloads at a moment nobody would notice, at most once in four hours for the same version:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'a panel waits for no message and no emergency notice on screen, no call lit and nobody waiting in its queues, and then either the next change on the stage or the location closed;', 'waitcast' ),
		__( 'an issuer waits for its first screen, or for the location closed;', 'waitcast' ),
		__( 'a panel reloads only where its last start played sound without a tap, such as the installed app, so a reload never leaves it silent; elsewhere it keeps the warning, and a reload by hand updates it.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'While a device runs an older version, its warning names both versions and why it has not updated:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'what it waits for (people waiting, a call, a message or emergency notice on screen, the next item or the closing, someone taking a ticket), which clears on its own;', 'waitcast' ),
		__( 'its sound needed a tap at the last start: reload it and tap **Sound**, or let it play sound without a tap as above;', 'waitcast' ),
		__( 'it already reloaded for this version and still runs the old page: a cache is serving it, so clear the site\'s cache;', 'waitcast' ),
		__( 'the browser keeps no storage for the site.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'A device running a version older than this check only says when it would update.', 'waitcast' ) );

DocMarkup::heading( 'devices', 'https', 'lock', $waitcast_sections['https'] );
DocMarkup::para( __( 'Devices talk to the site over HTTPS only. A device has no account: its key is its whole identity, and a panel shows on a public screen whatever the site answers. Over plain HTTP, anyone on the same network could copy that key, or change an answer on its way and put a forged emergency notice on a panel.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'On a site without HTTPS, pairing and every device are refused, and Devices and Overview say so.', 'waitcast' ),
		__( 'Once HTTPS is on, the devices connect again by themselves, without being paired again.', 'waitcast' ),
		__( 'A site behind a proxy that ends HTTPS counts as secure when its **Site Address (URL)**, in WordPress\'s Settings → General, starts with https.', 'waitcast' ),
	)
);
