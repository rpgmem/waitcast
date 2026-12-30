<?php
/**
 * Documentation topic: content.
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
use WaitCast\Content\Media;
use WaitCast\Content\PdfPages;
use WaitCast\Content\Schedule;
use WaitCast\Content\Subtitles;
use WaitCast\Model\ContentItems;

$waitcast_sections = array(
	'add'    => __( 'Adding content', 'waitcast' ),
	'images' => __( 'Images', 'waitcast' ),
	'pdf'    => __( 'PDFs', 'waitcast' ),
	'pages'  => __( 'Web pages', 'waitcast' ),
	'online' => __( 'Online videos', 'waitcast' ),
	'posts'  => __( 'Posts', 'waitcast' ),
	'cards'  => __( 'Cards of your own', 'waitcast' ),
	'ticker' => __( 'Headlines ticker', 'waitcast' ),
	'agenda' => __( 'Agenda', 'waitcast' ),
	'videos' => __( 'Videos and subtitles', 'waitcast' ),
	'music'  => __( 'Music and sound', 'waitcast' ),
	'when'   => __( 'When an item plays', 'waitcast' ),
	'order'  => __( 'Play order', 'waitcast' ),
	'files'  => __( 'Panels-only files and storage', 'waitcast' ),
	'copy'   => __( 'Copying to other locations', 'waitcast' ),
);

DocMarkup::lead( __( 'Sets what a location\'s panels play: a **screen list** of images, videos, PDFs, web pages, online videos, posts and cards of your own, a **music list**, each in its own order, and a headlines ticker.', 'waitcast' ) );
DocMarkup::toc( 'content', $waitcast_sections );

DocMarkup::heading( 'content', 'add', 'plus', $waitcast_sections['add'] );
DocMarkup::steps(
	array(
		__( 'Pick the location in **Location**, at the top. With a single location, its lists show at once.', 'waitcast' ),
		__( 'Under the screen list, open **Add** and pick **Images, videos or PDFs** (the Media Library opens), **Web page**, **Online video**, **The latest posts**, **One post or page**, **Link card**, **Today\'s figures**, **Countdown**, **Text only** or **Agenda**. Music has its own **Add music** button, and the ticker **Add a ticker**.', 'waitcast' ),
		__( 'The new item shows at the end of the list with only its own fields: its **Add** saves it and **Cancel** drops it.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'With more than one location nothing is read or saved before one is picked, so content never lands on a location nobody chose.', 'waitcast' ), 'tip' );
DocMarkup::para( __( 'The accepted file types are listed under **Accepted formats**.', 'waitcast' ) );
DocMarkup::items(
	array(
		sprintf(
			/* translators: 1: the largest video file, such as "50 MB", 2: its longest duration in seconds, 3: its largest side in pixels. */
			__( 'A video is an MP4 in H.264, up to %1$s, %2$d seconds and %3$d pixels on its longer side; any other codec is refused when added.', 'waitcast' ),
			size_format( Media::VIDEO_BYTES ),
			Media::VIDEO_SECONDS,
			Media::VIDEO_SIDE
		),
		sprintf(
			/* translators: %s: the largest music file, such as "20 MB". */
			__( 'A piece of music is an MP3 or M4A, up to %s.', 'waitcast' ),
			size_format( Media::MUSIC_BYTES )
		),
		sprintf(
			/* translators: 1: an image's or a PDF page's seconds on screen, 2: a web page's, 3: every other item's, 4: the most seconds. */
			__( '**Seconds on screen** starts at %1$d for an image or a PDF\'s page, %2$d for a web page and %3$d for the rest, and takes from 1 to %4$d.', 'waitcast' ),
			Media::IMAGE_SECONDS,
			Media::PAGE_SECONDS,
			Media::POST_SECONDS,
			ContentItems::DURATION_MAX
		),
	)
);

DocMarkup::heading( 'content', 'images', 'image-plus', $waitcast_sections['images'] );
DocMarkup::items(
	array(
		sprintf(
			/* translators: %s: the largest image file, such as "15 MB". */
			__( 'An image can be up to %s as uploaded.', 'waitcast' ),
			size_format( Media::IMAGE_UPLOAD_BYTES )
		),
		sprintf(
			/* translators: %s: the largest version a panel downloads, such as "2 MB". */
			__( 'WordPress makes smaller versions of it, and each panel downloads only the one that fits its screen: the narrowest as wide as the picture shows, or else the widest. A panel takes only versions of %s or less, so an image with none is refused when added: save it at a lower quality.', 'waitcast' ),
			size_format( Media::IMAGE_BYTES )
		),
		__( 'A panel that changes layout downloads the version for its new area.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( '**On screen**, in the image\'s rules', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Fit', 'waitcast' )                  => __( '**Whole image** (the default) keeps all of it, with bars where its shape differs from the screen; **Fill the screen** crops it.', 'waitcast' ),
		__( 'Title over the image', 'waitcast' ) => __( 'Plain text, up to 80 characters.', 'waitcast' ),
		__( 'Text over the image', 'waitcast' )  => __( 'Plain text, up to 240 characters.', 'waitcast' ),
		__( 'Text position', 'waitcast' )        => __( '**Top**, **Centre** or **Bottom**.', 'waitcast' ),
		__( 'Text background', 'waitcast' )      => __( '**Band**, in the panel\'s colours, or **Gradient**, white text on a dark gradient from the edge of the picture.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'One background picture can be added several times, each with a different message. The list names such an image by its title after the file\'s name.', 'waitcast' ), 'tip' );

DocMarkup::heading( 'content', 'pdf', 'file', $waitcast_sections['pdf'] );
DocMarkup::para( __( 'A PDF plays as pictures of its pages, one after another, in the screen list\'s place of one item: a menu, a notice of several pages, a timetable.', 'waitcast' ) );
DocMarkup::items(
	array(
		sprintf(
			/* translators: 1: the most pages, 2: the largest PDF file, such as "20 MB", 3: the longer side of a page's picture in pixels. */
			__( 'A PDF can have up to %1$d pages and %2$s. When it is added, each page is drawn as a picture of %3$d pixels on its longer side, kept in the Media Library under the PDF and hidden from its lists.', 'waitcast' ),
			PdfPages::MAX_PAGES,
			size_format( Media::PDF_BYTES ),
			PdfPages::SIDE
		),
		__( 'The item\'s rules show the pictures, numbered. A PDF replaced in the Media Library is drawn again in the background, and its old pages play until then.', 'waitcast' ),
		__( '**Seconds on screen** is each page\'s; the rules say how long the whole PDF stays, and the list shows that total.', 'waitcast' ),
		__( 'On a panel the pages always play in a row under one dot, in order, even in a shuffled list or one played more often, with a "2 / 4" in a corner. A panel offline plays them as it plays an image.', 'waitcast' ),
		__( 'Reports count one play for each time the whole PDF plays.', 'waitcast' ),
		__( 'Making the PDF panels only makes its pages panels only too, and removing the PDF from the Media Library deletes them.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( '**Pages**, in the PDF\'s rules', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Fit', 'waitcast' ) => __( '**Whole page** (the default) shows all of it, with bars at its sides; **Fill the screen** crops it.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'When a PDF is refused', 'waitcast' ) );
DocMarkup::items(
	array(
		PdfPages::unavailable() . ' ' . __( 'The content screen says so under the screen list. A host can enable it: Ghostscript installed, and ImageMagick\'s policy allowing it to read PDF.', 'waitcast' ),
		__( 'A PDF over the page or size limit is refused and names the limit: split it, or save it smaller.', 'waitcast' ),
		__( 'A PDF protected by a password, or damaged, is refused: save it again without the password.', 'waitcast' ),
	)
);

DocMarkup::heading( 'content', 'pages', 'globe', $waitcast_sections['pages'] );
DocMarkup::para( __( 'Many sites do not let other sites show them inside a frame. WaitCast asks each web page when it is saved and again every night, and the list says how it plays:', 'waitcast' ) );
DocMarkup::table(
	array( __( 'The list says', 'waitcast' ), __( 'What panels show', 'waitcast' ) ),
	array(
		array( __( '(nothing)', 'waitcast' ), __( 'The page itself.', 'waitcast' ) ),
		array( __( '**Shown embedded**', 'waitcast' ), __( 'The version the site offers for sharing (oEmbed), such as a video\'s player, when that site lets this one show it. A video starts muted, because a panel plays without a touch.', 'waitcast' ) ),
		array( __( '**Shown as a card**', 'waitcast' ), __( 'The page\'s card: the title, picture and description it declares for sharing, its site\'s name and a QR code to open it on a phone, as a post shows.', 'waitcast' ) ),
	)
);
DocMarkup::items(
	array(
		__( 'A card\'s picture is copied to this site, so a panel keeps it offline. A page that declares none shows the **Default post image**, at the end of this screen.', 'waitcast' ),
		__( 'When the page cannot be reached, the last answer stands; a page never reached plays as a page.', 'waitcast' ),
		__( 'For an embedded page only the address of that one frame is kept, never the site\'s own code; a page whose embed also refuses keeps its card.', 'waitcast' ),
		__( '**Reload every** reloads a page that stays long on screen; 0 never reloads it.', 'waitcast' ),
		__( 'A panel offline skips a page shown as itself, which needs the connection, and keeps playing a page\'s card.', 'waitcast' ),
		__( 'The address of a YouTube or Vimeo video, or of an HLS stream (ending in `.m3u8`), is refused here: it is an **Online video**, which ends with the video instead of after the item\'s seconds.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'A page of this site', 'waitcast' ) );
DocMarkup::para( __( 'It shows even when a security setting refuses framing: the panel asks for it with a signature of the day, and the plugin then allows framing by this site only. A page of this site runs apart from the panel, so it cannot read what the panel keeps.', 'waitcast' ) );
DocMarkup::note( __( 'A refusal sent by the web server or a CDN is out of the plugin\'s reach. **Save** then warns, and panels show the page\'s card until framing by this site (`SAMEORIGIN`) is allowed there.', 'waitcast' ) );
DocMarkup::subheading( __( 'The card\'s picture', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Choose an image', 'waitcast' )         => __( 'Takes one from the Media Library.', 'waitcast' ),
		__( 'Capture the page', 'waitcast' )        => __( 'Open the page in another tab, press this button and pick that tab when the browser asks what to share. One frame is kept in the Media Library; nothing outside this site draws it. Most phones do not offer it, and then only **Choose an image** shows.', 'waitcast' ),
		__( 'Use the page\'s picture', 'waitcast' ) => __( 'Goes back to the picture the page declares.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'The picture is used once the rules are saved. A capture is deleted from the Media Library once nothing shows it: captured again before saving, saved with another picture or none, or its item or location removed. A chosen image is never deleted, and a capture still used elsewhere (the logo, the posts\' picture) is kept.', 'waitcast' ) );

DocMarkup::heading( 'content', 'online', 'monitor', $waitcast_sections['online'] );
DocMarkup::para( __( 'An online video plays from where it is published, without a copy on this site: a YouTube or Vimeo video, a live broadcast, or an HLS stream (an address ending in `.m3u8`), such as a camera\'s through a gateway.', 'waitcast' ) );
DocMarkup::steps(
	array(
		__( 'Open **Add**, pick **Online video** and paste the address as the browser shows it: a video\'s page, a short `youtu.be` link, a Shorts or live address, a YouTube playlist, or the stream\'s playlist.', 'waitcast' ),
		__( 'A YouTube address is checked as soon as it is pasted: the editor opens YouTube\'s player as a panel does and says whether the video plays, how many videos a playlist has, or why it will not play (the owner does not allow it outside YouTube, or it was deleted or is private). The check runs in this browser, on this network; a panel on another network can still be blocked.', 'waitcast' ),
		__( '**Add** checks the address. A YouTube or Vimeo address is read as it is; an HLS stream is asked for once, as a panel would, and refused with the reason when it would not play.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'In the video\'s rules', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Video address', 'waitcast' )           => __( 'Another address of the same kinds. A new HLS address is checked again.', 'waitcast' ),
		__( 'Ends', 'waitcast' )                    => __( '**With the video** (the default) shows the next item when the video ends, and at its seconds at most. **After its seconds** plays it again until they pass. A live stream always plays for its seconds.', 'waitcast' ),
		__( 'Each turn plays', 'waitcast' )         => __( 'For a YouTube playlist only: **The whole playlist** (the default) or **One video** each time the item comes round.', 'waitcast' ),
		__( 'Seconds on screen', 'waitcast' )       => sprintf(
			/* translators: %d: the seconds an online video starts with. */
			__( 'Starts at %d.', 'waitcast' ),
			Media::STREAM_SECONDS
		),
		__( 'Play the video\'s sound', 'waitcast' ) => __( 'Off, it plays muted under the music. On, it starts muted and takes its sound once it plays, while the music pauses; a call mutes it and a message pauses it.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'A panel opens the provider\'s own player, muted and without its controls, and YouTube\'s from `youtube-nocookie.com`. The provider then receives the panel\'s address, as it would from any visitor.', 'waitcast' ),
		__( 'An online video is never kept offline. A panel without a connection skips it; a video that must play offline goes to the Media Library and plays as a video.', 'waitcast' ),
		__( 'A video that has not started in 20 seconds, or that its player reports as failing, gives way to the next item at once, and **Devices** says so for an hour.', 'waitcast' ),
		__( 'In a sync group every panel plays it for its seconds, and only the first plays its sound.', 'waitcast' ),
		__( 'In a YouTube playlist the seconds count for each video: **With the video** plays each until it ends, at its seconds at most, and **After its seconds** plays each for its seconds. **Each turn plays** picks **The whole playlist** (every video to the last, then the next item) or **One video** (the one after the video the panel played last, then the next item). After the last video the playlist starts again from the first, and each panel keeps its own place. In a sync group a playlist plays for the group\'s slot. A Mix (an address with `list=RD`) is refused: YouTube makes it for each viewer and it never ends.', 'waitcast' ),
		__( 'Reports count one play each time it starts.', 'waitcast' ),
		__( 'A web page saved earlier with a video\'s address still plays as a page, and its rules say so: add it again as an online video and remove the page.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'An HLS stream and a camera', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'The stream\'s server must let other sites play it: it sends the header `Access-Control-Allow-Origin` with `*` or this site\'s address. **Add** names the header when it is missing.', 'waitcast' ),
		__( 'A site over HTTPS needs the stream over HTTPS too, because the browser blocks the rest.', 'waitcast' ),
		__( 'A stream on the school\'s network, at a local IP address (such as 192.168.0.10), is saved without the check, because the site cannot reach it; the panels on that network can.', 'waitcast' ),
		__( 'A browser cannot play a camera\'s RTSP: a gateway such as MediaMTX, on the local network, receives it and publishes it as HLS.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A camera that shows people is personal data under the LGPD: show only what the place has a reason to show, say so where it is filmed, and keep it off panels in public view where it would expose someone.', 'waitcast' ) );

DocMarkup::heading( 'content', 'posts', 'news', $waitcast_sections['posts'] );
DocMarkup::para( __( 'A post of this site plays as a card: the featured image, the title and a QR code of its short link, which a person reads with a phone to take the post along.', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'The latest posts', 'waitcast' )   => __( 'Set **How many** (up to 10) and the **Categories** (none ticked is every category).', 'waitcast' ),
		__( 'Skip the newest', 'waitcast' )    => __( 'From 0 to 30. Starts further down: with 2 the item plays from the third post, so a second latest-posts item later in the list follows on from the first instead of repeating it.', 'waitcast' ),
		__( 'Only the last days', 'waitcast' ) => __( 'Up to 365. With 30, only posts of the last 30 days play; when none is that recent the item plays nothing and the panel moves on. 0 is any age.', 'waitcast' ),
		__( 'One post or page', 'waitcast' )   => __( 'Found with **Search posts and pages**.', 'waitcast' ),
		__( 'The card shows', 'waitcast' )     => __( 'The excerpt is on by default; the date and the category are off.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'A post without a featured image shows the **Default post image**, at the end of this screen: **Choose an image** picks a JPG, PNG or WebP from the Media Library, and **Use the built-in image** goes back to the plugin\'s own. Only an administrator changes it, and the change reaches the panels when it is saved. An image deleted from the Media Library is replaced by the built-in one.', 'waitcast' ),
		__( 'Only a published post without a password plays; one taken back or deleted leaves the panels at their next poll.', 'waitcast' ),
		__( 'Each post plays for 15 seconds unless its rules say otherwise. A posts item\'s rules also change what its card shows and, for the latest posts, how many, how many to skip, how recent and which categories.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Card style', 'waitcast' ) );
DocMarkup::para( __( 'A post, a **Link card** and a page\'s card have a **Card style** in their rules:', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Beside the image', 'waitcast' ) => __( 'The default: the picture beside the text, or above it on a screen standing up.', 'waitcast' ),
		__( 'Over the image', 'waitcast' )   => __( 'The picture fills the card, with the title, the text and the QR code on a dark gradient at its foot.', 'waitcast' ),
	)
);
DocMarkup::para( __( '**Without an image of its own**, a card keeps its **Plain card** look, or lies over the **Default image**, the default post image chosen in Settings. On a short strip, such as layout C lying down, every card keeps only the title, the QR code and the address; over the image, the gradient then runs from the side.', 'waitcast' ) );
DocMarkup::subheading( __( 'A post plays once', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'A post that two latest-posts items would both show (two categories, say) plays from the first of them in the list; the later one skips it and takes its next post, so it still shows its count while there are enough.', 'waitcast' ),
		__( 'A post chosen with **One post or page** always plays from its own item, and latest-posts items skip it wherever it sits.', 'waitcast' ),
		__( 'Items kept to different panels never skip each other\'s posts, and neither do items whose time windows do not overlap (an item without one plays all day, so it overlaps every other).', 'waitcast' ),
		__( '**Skip the newest** counts each item\'s own posts, before any is skipped.', 'waitcast' ),
	)
);

DocMarkup::heading( 'content', 'cards', 'layout', $waitcast_sections['cards'] );
DocMarkup::options(
	array(
		__( 'Link card', 'waitcast' )        => __( 'Points people to any address (a survey, a form, the Wi-Fi page): an **Address for the QR code**, a **Title** and an optional short **Text**, drawn like a post\'s card. Its rules add a **Card picture**; without one it shows the text and the QR code alone.', 'waitcast' ),
		__( 'Today\'s figures', 'waitcast' ) => __( 'The tickets served today at the panel\'s location and the average wait, from issue to call, as "about N min". Live with the calls, never a name. The average shows once three tickets were called; the item is skipped until the first is served, or while the panel is offline. Its **Title** defaults to "Today at this reception".', 'waitcast' ),
		__( 'Countdown', 'waitcast' )        => __( 'Its **Title**, the time left until **Count down to** (on the site\'s clock) and an optional **Text under the count**, over a **Background image** veiled in the panel\'s colour when one is chosen.', 'waitcast' ),
		__( 'Text only', 'waitcast' )        => __( 'A **Title** and an optional **Text** on the panel\'s colours, centred and sized to the screen. No file to download, so it plays offline too. On a wide strip only the title shows.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'A link card and today\'s figures play for 15 seconds unless their rules say otherwise.', 'waitcast' ) );
DocMarkup::subheading( __( 'The countdown\'s **Show**', 'waitcast' ) );
DocMarkup::items(
	array(
		__( '**Days**, **Days and hours**, **Days, hours and minutes** or **Days, hours, minutes and seconds**: each switches to hours, minutes and seconds once less than a day is left.', 'waitcast' ),
		__( '**Hours, minutes and seconds** turns the days into hours.', 'waitcast' ),
		__( 'The panel counts on its own, offline included, moves on when the count reaches zero and leaves the item out once its moment has passed.', 'waitcast' ),
	)
);

DocMarkup::heading( 'content', 'ticker', 'news', $waitcast_sections['ticker'] );
DocMarkup::para( __( 'Runs the latest headlines along the bottom of the panel, under the label **Latest**, whatever plays, during a call too: the titles of this site\'s posts, of up to five outside feeds, or both. It has its own card under **On screen**.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( '**Headlines from** picks **This site\'s posts**, **Feeds** or **Both**. **How many** (up to 10), **Skip the newest** and **Only the last days** count per source: for the posts as for the latest posts, and for each feed on its own titles. The **Categories** narrow the posts only.', 'waitcast' ),
		__( 'A feed is an RSS or Atom address with an optional **Name (optional)**; without one it goes by the feed\'s own title. **Add a feed** takes up to five.', 'waitcast' ),
		__( 'The site reads the feeds every **Read the feeds every** minutes (30 to 240) and keeps their headlines, so a panel never reaches an outside site: it gets them with the rest of its content, and only when they change. Below each feed the rules show when it was last read, or since when it fails.', 'waitcast' ),
		__( 'A feed that cannot be read keeps its last headlines on the panels, is tried again after 10 minutes, and shows in **Needs a look** on the Overview to whoever manages content. An address of the local network is never read.', 'waitcast' ),
		__( '**Name for this site\'s posts** is what the posts go by; empty, the site\'s name. **Each headline shows** adds **Where it comes from** and **How long ago it was published**, which the panel counts on its own clock and says in its own language.', 'waitcast' ),
		__( 'Its rules narrow it by date, weekday, time, **Play when** and panel like any item. It has no seconds on screen and no **Frequency**, because it runs beside the list.', 'waitcast' ),
		__( 'It runs under a post\'s card and a link card too, and stays off when no post matches.', 'waitcast' ),
		__( '**Order of the headlines** matters only with more than one source (the site\'s posts and each feed): **By date** mixes them newest first, **Taking turns between sources** shows one headline of each in turn, and **One source at a time** shows all of a source\'s headlines before the next.', 'waitcast' ),
		__( '**Shows under** picks where the ticker runs: under **Every item** of the screen list, under **Some kinds** (images, videos, posts, link cards, web pages and the others) or under **Some items** of this location. An item deleted later leaves the list; a ticker left with none never shows and appears in **Needs a look**.', 'waitcast' ),
		__( 'When several tickers can play under the same item, the first in their list shows: order them with ↑ and ↓. With **Take turns with other tickers** on, a ticker shows for **Shown for (passes)** passes, then stays out for **Then out for (passes)** passes and leaves the strip to the next one. A pass is one full run of the headlines; the switch waits for the pass to end, also when the item on screen changes.', 'waitcast' ),
		__( 'On layout C it runs above the band, and the content above it leaves it room.', 'waitcast' ),
	)
);

DocMarkup::heading( 'content', 'agenda', 'calendar-check', $waitcast_sections['agenda'] );
DocMarkup::para( __( 'Shows the coming events of Free Form Certificate\'s public audience calendars, by day. **Agenda** appears in **Add** only while Free Form Certificate is active and answers its audience contract.', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Title', 'waitcast' )                      => __( 'The heading on the panel, such as "This week\'s agenda".', 'waitcast' ),
		__( 'Days ahead, today included', 'waitcast' ) => __( 'From 1 to 14 days, starting today.', 'waitcast' ),
		__( 'Events at most', 'waitcast' )             => __( 'Up to 10 events on screen; the ones that do not fit are left out whole, never cut.', 'waitcast' ),
		__( 'Calendars', 'waitcast' )                  => __( 'At least one public calendar.', 'waitcast' ),
		__( 'Spaces', 'waitcast' )                     => __( 'Only the spaces of the ticked calendars are offered. None ticked: every space.', 'waitcast' ),
		__( 'Audiences', 'waitcast' )                  => __( 'An audience includes the ones under it. None ticked: every audience.', 'waitcast' ),
		__( 'Each event shows', 'waitcast' )           => __( 'Its **Space** and its **Audiences**. An event for several audiences shows how many, such as "3 audiences".', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'An event on now carries the **Now** badge; one that is over leaves the screen by the panel\'s own clock, offline too.', 'waitcast' ),
		__( 'An event over several days shows once, on its first day in the range, with the day it ends.', 'waitcast' ),
		__( 'On a wide strip, such as layout C lying down, up to three events show side by side, each under the line that says when it is.', 'waitcast' ),
		__( 'The events are read again at most once an hour, and at once when a booking is made, changed or cancelled in Free Form Certificate.', 'waitcast' ),
		__( 'With no event left to show, the agenda steps aside and the list goes on.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'Without Free Form Certificate an agenda already in the list stays, keeps its filters and plays nothing until the plugin is back.', 'waitcast' ) );

DocMarkup::heading( 'content', 'videos', 'frame', $waitcast_sections['videos'] );
DocMarkup::subheading( __( 'Sound', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'A video plays muted under the music unless **Play the video\'s sound** is on in its rules.', 'waitcast' ),
		__( 'With its sound on, the music pauses where it is and goes on from the same point when the video ends, is skipped or fails.', 'waitcast' ),
		__( 'A call pauses that video and the music for the voice, and both go on after it; a muted video keeps playing through a call.', 'waitcast' ),
		__( 'Where the browser has not been allowed to play sound yet, the video plays muted and the music goes on.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Fit', 'waitcast' ) );
DocMarkup::para( __( 'A video shaped unlike the screen, such as one recorded upright on a phone, plays as **Fit** says, under **On screen**: **Show it whole** keeps all of it, and **Fill the screen** fills the screen and crops its edges.', 'waitcast' ) );
DocMarkup::para( __( 'Shown whole, the room the video leaves takes the **Blurred background** chosen for that video:', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'In motion', 'waitcast' ) => __( 'The default. A blurred and darkened copy of the video fills the screen and plays in step with it, never heard. The panel decodes the video twice.', 'waitcast' ),
		__( 'Light', 'waitcast' )     => __( 'A blurred still of the video fills the screen and is renewed about once a second. The panel decodes the video once: choose it for a weak panel, or where In motion stutters.', 'waitcast' ),
		__( 'Off', 'waitcast' )       => __( 'Bars in the panel\'s background colour.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'A video shaped like the screen fills it either way, and the panel then leaves the blurred background out.', 'waitcast' ),
		__( 'Shown whole, the video keeps its title, text and subtitles on its own picture; filling the screen, on the screen\'s edges.', 'waitcast' ),
		__( 'Where the device asks for less motion, or shows forced colours, a blurred background is left out and the bars show instead.', 'waitcast' ),
		__( 'The videos saved before the blurred background existed moved to **In motion** on the update; set it **Off** where the bars were wanted.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Title and text', 'waitcast' ) );
DocMarkup::para( __( 'A video can carry a title and a text under **On screen**, both empty for none. **Show the text** says when:', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'First seconds', 'waitcast' ) => __( 'At the bottom for the first 8 seconds, then they fade.', 'waitcast' ),
		__( 'Whole video', 'waitcast' )   => __( 'At the bottom to the end.', 'waitcast' ),
		__( 'Opening card', 'waitcast' )  => __( 'For 5 seconds over the video\'s first frame, still and darkened, and then the video plays, so those seconds add to its time.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'For the first two, **Text background** chooses the band in the panel\'s colours or a dark gradient.', 'waitcast' ) );
DocMarkup::subheading( __( 'Subtitles', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'From an `.srt` or `.vtt` file uploaded to the Media Library; an `.srt`, or a file saved in Latin-1, is kept as UTF-8 WebVTT.', 'waitcast' ),
		__( 'When a video is added, the subtitle file named as it is (`class.srt` for `class.mp4`) is chosen by itself, and its rules say it was found by the name. **Choose a subtitle file** and **Remove the subtitles** change it by hand.', 'waitcast' ),
		__( 'A panels-only video has a random name, so its subtitles are chosen by hand.', 'waitcast' ),
		sprintf(
			/* translators: %s: the largest subtitle file, such as "512 KB". */
			__( 'A subtitle file can be up to %s.', 'waitcast' ),
			size_format( Subtitles::MAX_BYTES )
		),
		__( 'A cue shows at most two lines, at the bottom, or at the top while the video\'s title and text are on screen. The panel keeps them for when it is offline.', 'waitcast' ),
	)
);
DocMarkup::options(
	array(
		__( 'Colour', 'waitcast' )    => __( 'White or yellow.', 'waitcast' ),
		__( 'Size', 'waitcast' )      => __( '**Normal** or **Large**, both sized to the screen.', 'waitcast' ),
		__( 'Show them', 'waitcast' ) => __( '**Always**, or **Only without sound**, which hides them while the video plays its sound.', 'waitcast' ),
	)
);

DocMarkup::heading( 'content', 'music', 'music', $waitcast_sections['music'] );
DocMarkup::items(
	array(
		__( 'The music list plays one track after another with no pause: the panel reads the next track ahead and fades it in over the last seconds of the one playing, for about a twentieth of the track, between 1 and 4 seconds. A track shorter than 20 seconds changes without the fade.', 'waitcast' ),
		__( 'A call, a message or an emergency notice during a fade ends it at once, so only the new track waits and goes on afterwards.', 'waitcast' ),
		__( 'A track the device cannot play is skipped, and its name is not shown.', 'waitcast' ),
		__( '**Details and rules**, on a piece of music, corrects its name, artist and album. They are saved in the Media Library, so the file shows them wherever it is used, which needs the right to edit that file there. Each panel picks which of the three it shows, in Devices → **Configure**.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A browser plays sound only after someone touches the screen. When it blocks the music, the panel shows **Tap to turn on the sound**; one tap starts the music and the voice.', 'waitcast' ) );
DocMarkup::subheading( __( 'Volume', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'The music and the videos with sound play at the **Content volume (music and videos with sound)** set in Devices → Panel defaults → Sound, always at least 20 points below the chime, and the emergency tones at full volume, so a call is heard over the content. Set the device\'s own volume for the room.', 'waitcast' ),
		__( 'A YouTube or Vimeo video and an HLS stream play at the **Streams and embedded videos volume (YouTube, Vimeo, HLS)**, on the same screen, also at least 20 points below the chime.', 'waitcast' ),
		__( 'iPhones and iPads do not let a page change the volume: there the content plays at the device\'s volume and tracks change without the fade, still without a pause.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Even loudness', 'waitcast' ) );
DocMarkup::para( __( 'Tracks and videos come recorded at different loudness, so the panel evens them out when a file enters its cache: it measures the file once, keeps one gain with it that brings it to -18 LUFS, and softens the loudest passages with a gentle compressor, so a soft verse and a loud chorus stay even over a reception\'s noise.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'The measurement follows broadcasters (ITU-R BS.1770, leaving the silences out); the true peak never passes -1 dBTP, so a quiet track that would pass it stays a little lower.', 'waitcast' ),
		__( 'The compressed sound is measured once more and brought back to -18 LUFS, so the compressor never makes the music louder against the chime.', 'waitcast' ),
		__( 'A file is measured again when it is replaced or the panel\'s way of measuring changes; a video whose sound is turned on later is measured from the copy the panel already holds.', 'waitcast' ),
		__( 'A file the panel cannot read, a browser without the audio tools, or a panel whose sound has not started yet plays the file unchanged and uncompressed.', 'waitcast' ),
	)
);

DocMarkup::heading( 'content', 'when', 'clock', $waitcast_sections['when'] );
DocMarkup::para( __( 'With no rule, an item plays every day on every panel of its location. Its rules narrow it to a range of dates, a time of day, some weekdays or some panels; the list marks such an item **With rules**.', 'waitcast' ) );
DocMarkup::para( __( 'A time window plays from **From the time** up to, not including, **Until the time**, and never crosses midnight: for an evening and a morning, add the item twice.', 'waitcast' ) );
DocMarkup::note( __( 'An item kept to some panels shows a bar at its side and **Only on**, followed by their names. An item with no panel ticked carries no mark, because it plays on all of them.', 'waitcast' ), 'tip' );
DocMarkup::subheading( __( '**Play when**, which ties an item, music included, to the opening hours', 'waitcast' ) );
DocMarkup::table(
	array( __( 'Choice', 'waitcast' ), __( 'Plays', 'waitcast' ) ),
	array(
		array( __( '**Always**', 'waitcast' ), __( 'At any time (the default).', 'waitcast' ) ),
		array( __( '**During opening hours**', 'waitcast' ), __( 'While the location issues tickets. Two choices narrow it by the queue: nobody waiting, or at least N waiting (N from 1 to 99).', 'waitcast' ) ),
		array( __( '**Before opening (the hour before)**', 'waitcast' ), __( 'In the hour before the location opens.', 'waitcast' ) ),
		array( __( '**After closing**', 'waitcast' ), __( 'From its last ticket until an hour after it closes.', 'waitcast' ) ),
		array( __( '**Outside opening hours**', 'waitcast' ), __( 'Whenever it issues no tickets.', 'waitcast' ) ),
	)
);
DocMarkup::items(
	array(
		__( 'During opening hours the choices add up: Always, During opening hours and the queue choices that hold all play together.', 'waitcast' ),
		__( 'Outside them the most specific choice replaces the general one. In the hour before opening, items marked Before opening play alone; without any, those marked Outside opening hours; without those, the ones marked Always. The hour after closing works the same way with After closing, and the rest of the closed time with Outside opening hours, then Always.', 'waitcast' ),
		__( 'With nothing to play, the panel shows the location\'s name.', 'waitcast' ),
		__( 'The choice is read when the next item or track starts, never in the middle of one. Offline, the panel keeps the last state it knew and skips the queue choices.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A location with no opening hours is always open, so the three outside choices never play there.', 'waitcast' ) );
DocMarkup::subheading( __( '**Frequency**, how often a screen item comes round', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Once a round (normal)', 'waitcast' )     => __( 'The default.', 'waitcast' ),
		__( 'More often, every N items', 'waitcast' ) => __( 'Brings the item back after every N other items (N from 2 to 20), outside the round\'s order and never twice in a row.', 'waitcast' ),
		__( 'Less often, once every N rounds', 'waitcast' ) => __( 'Plays it in one round out of N (N from 2 to 10), each item starting from its own round so they do not all land together.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'It works in order and shuffled; the music always plays in its own order. With fewer than four items every item already comes round about as often, so the rule is worth it only from four items on; when nothing else can play, the items play as normal ones.', 'waitcast' ) );
DocMarkup::subheading( __( '**Pause** and **Resume**', 'waitcast' ) );
DocMarkup::para( __( 'The pause button beside **Rules** stops an item on every panel without removing it, and the play button in its place brings it back. Only the state changes: its rules, schedule and place in the list stay as they are.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'A paused item says **Paused** and is dimmed in the list. A panel skips it in the screen list, the music and the tickers, and one playing it moves on at once.', 'waitcast' ),
		__( 'Panels keep its file, so it plays again as soon as it is resumed, and it still counts toward the storage a panel keeps.', 'waitcast' ),
		__( 'A post an item chosen by hand plays is free for the latest posts while that item is paused.', 'waitcast' ),
	)
);

DocMarkup::subheading( __( 'What holds an item today', 'waitcast' ) );
DocMarkup::para( __( 'Each row says, first in its details, why the item does not play today, read on the site\'s clock, so the rules need not be opened to find out.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( '**Scheduled: starts on** a date, when its start date has not come; **Ended on** a date, when its end date has passed; **Not today: only** some weekdays, when today is not one of them. The row is dimmed, with a coloured edge.', 'waitcast' ),
		__( '**Today from** one time **to** another, when it plays today within a time window. It only informs: the item plays today and the row is not dimmed.', 'waitcast' ),
		__( 'A paused item shows only **Paused**, whatever its dates; resumed, the badge of its dates comes back.', 'waitcast' ),
	)
);

DocMarkup::heading( 'content', 'order', 'list', $waitcast_sections['order'] );
DocMarkup::options(
	array(
		__( 'In order', 'waitcast' ) => __( 'Plays the list as arranged. An item\'s ↑ and ↓ move it one place and save at once, as on a location\'s **Queues and services** and **Desks and operators** tabs.', 'waitcast' ),
		__( 'Shuffled', 'waitcast' ) => __( 'Draws the list anew each round: nothing plays twice before every item that can play has played once, and a new round never opens with the item that closed the last one.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'Each post of a posts item counts as an item of its own, and the dots count the items played in the round.', 'waitcast' ),
		__( 'The music list has a **Play order** of its own, which shuffles its tracks the same way.', 'waitcast' ),
	)
);

DocMarkup::heading( 'content', 'files', 'lock', $waitcast_sections['files'] );
DocMarkup::para( __( 'A file is **Public**, like any file of the Media Library, or **Panels only**, kept off the internet.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'The Media Library window adds a third filter beside the type and the date: **All files**, **Public** and **Panels only**. An upload goes where it points, and the line above the drop zone says so (**Uploading to: Public library** or **Uploading to: Panels only, off the internet**).', 'waitcast' ),
		__( 'A panels-only file carries a lock in the grid and says so in its details. In the content list the first button of an item with a file of its own is its lock: open and grey while the file is public, closed and purple while it is for panels only.', 'waitcast' ),
		__( 'While the Overview reports the folder reachable from the internet, **Panels only** cannot be chosen.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( '**Make panels only** and **Make public**', 'waitcast' ) );
DocMarkup::para( __( 'The open lock moves a public file, and the versions WordPress made of it, into the protected folder, after a warning. The closed lock moves it back to the Media Library, into the current month\'s folder under a name taken from its title, after a warning of its own. Either needs the right to edit that file in the Media Library.', 'waitcast' ) );
DocMarkup::note( __( 'Each move changes the file\'s address, so its old one stops working everywhere it was used, posts and pages included: move only a file used for the panels. A file inserted into a post while it is panels only shows to nobody. A PDF\'s pages move with it either way.', 'waitcast' ) );
DocMarkup::subheading( __( 'How it is protected', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'The file lives in its own uploads folder, `waitcast-private`, under a name nobody can guess, has no attachment page and is left out of the Media Library for anyone who cannot manage content.', 'waitcast' ),
		__( 'A panel downloads it with its own key, and only while the file is on that panel\'s list for today, so its address opens nothing in a browser.', 'waitcast' ),
		__( 'The folder carries a deny rule Apache reads. Nginx and other servers ignore it, and the Overview then warns: add a rule that refuses `/wp-content/uploads/waitcast-private/` to the server (on Nginx, `location ^~ /wp-content/uploads/waitcast-private/ { deny all; }`).', 'waitcast' ),
		__( 'Removing the plugin keeps the files and their rule, so they stay private.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Storage on the panel', 'waitcast' ) );
DocMarkup::items(
	array(
		sprintf(
			/* translators: %s: the most a panel keeps, such as "1 GB". */
			__( 'A panel downloads the files and keeps them, so it goes on playing without a connection: today\'s items, paused ones, and those whose start date has not come or whose weekdays leave today out, so they are there when their day comes. An ended item is not kept. The screen shows how much a panel would keep against its limit of %s.', 'waitcast' ),
			size_format( Schedule::LIMIT_BYTES )
		),
		__( 'Videos and music are downloaded as they are, because WordPress makes no smaller versions of them.', 'waitcast' ),
	)
);

DocMarkup::heading( 'content', 'copy', 'copy', $waitcast_sections['copy'] );
DocMarkup::para( __( 'With several locations, the **Copy to other locations** card beside the lists repeats the chosen location\'s content in others, so a reception set up once is set up everywhere.', 'waitcast' ) );
DocMarkup::steps(
	array(
		__( 'Tick the locations under **Copy to**.', 'waitcast' ),
		__( 'Choose **Add to what they have**, which puts the copies after their own items, or **Replace what they have**, which removes their items first and asks you to confirm.', 'waitcast' ),
		__( 'Turn on **Also copy how the lists play** to give them this location\'s **Play order** for the screen and the music.', 'waitcast' ),
		__( 'Press **Copy**. A location with no content has nothing to copy, and the copy is refused.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'Every item goes with its rules, its schedule and its place in the list. The files are the same in the Media Library, so nothing is uploaded again and a panels-only file stays panels only.', 'waitcast' ),
		__( 'An item narrowed to some panels plays on every panel of the other location, because those panels belong to this one. Narrow it again there if needed.', 'waitcast' ),
		__( 'A copy is independent: changing or removing it later does not touch the original, and the other way round.', 'waitcast' ),
	)
);
