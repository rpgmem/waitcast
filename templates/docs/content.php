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
?>
<?php
use WaitCast\Content\Media;
use WaitCast\Content\Schedule;
?>
<p><?php esc_html_e( 'WaitCast → Content sets what a location\'s panels play: a screen list of images, videos, web pages and posts, and a music list, each in order. Add, under the screen list, offers Images or videos, which opens the Media Library, and Web page, The latest posts and One post or page, which put a new item at the end of the list with only its own fields: it is saved by its Add and dropped by Cancel. Music has its own Add music button. The accepted formats are under Accepted formats.', 'waitcast' ); ?></p>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: 1: the largest image file, such as "15 MB", 2: the largest version a panel downloads, such as "2 MB". */
			__( 'An image can be up to %1$s as uploaded. WordPress makes smaller versions of it in the Media Library, and each panel downloads only the one that fits its screen: the narrowest that is as wide as the picture shows, or the widest there is. A panel takes only versions of %2$s or less, so an image with none is refused when it is added; save it at a lower quality. A panel that changes layout downloads the version for its new area. Videos and music are downloaded as they are, because WordPress makes no smaller versions of them.', 'waitcast' ),
			size_format( Media::IMAGE_UPLOAD_BYTES ),
			size_format( Media::IMAGE_BYTES )
		)
	);
	?>
</p>
<p><?php esc_html_e( 'An image\'s rules hold On screen. Fit is Whole image, the default, which keeps all of it with bars where its shape differs from the screen, or Fill the screen, which crops it. Title over the image and Text over the image are plain text, up to 80 and 240 characters, laid on a band in the panel\'s colours at the Text position chosen (Top, Centre or Bottom), so one background picture can be added several times with a different message each time. The list names such an image with its title after the file\'s name.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A page of this site shows on the panel even when a security setting refuses framing, because the panel asks for it with a signature of the day and the plugin then allows framing by this site only; other sites stay refused. A refusal sent by the web server or a CDN is out of the plugin\'s reach: Save then warns, and panels show the page\'s card until framing by this site (SAMEORIGIN) is allowed there. A page of this site runs apart from the panel, so it cannot read what the panel keeps.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Many sites do not let other sites show them inside a frame. WaitCast asks a web page whether it does when it is saved and again every night; a page that refuses is marked Shown as a card in the list, and panels show its card instead: the title, picture and description the page declares for sharing, its site\'s name and a code to open it on a phone, the way a post shows. The picture is copied to this site, so a panel keeps it offline; a page that declares none shows the Default post image of Settings. When the page cannot be reached, the last answer stands, and a page never reached plays as a page.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A page\'s rules hold its Card picture, which replaces the picture the page declares. Choose an image takes one from the Media Library. Capture the page takes it from the page itself, in this browser: open the page in another tab, press Capture the page, and pick that tab when the browser asks what to share; one frame is kept in the Media Library and nothing outside this site draws it. The browser may not offer the capture, as on most phones, and then only Choose an image shows. The picture is used once the rules are saved, and Use the page\'s picture goes back to the page\'s own.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A capture is deleted from the Media Library once nothing shows it: when you capture again before saving, when the rules are saved with another picture or none, and when the item or its location is removed. An image chosen from the Media Library is never deleted, and a capture still used elsewhere, as the logo or the posts\' picture, is kept.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Before the card, a refusing page is asked for its embeddable version, the one a site offers for sharing (oEmbed), such as a video\'s player on a video site. When there is one and its site lets this site show it, the list marks the page Shown embedded and panels play that version in the page\'s place; a video starts muted, because a panel plays without a touch. Only the address of that one frame is kept, never the site\'s own code, and a page without one, or whose embed also refuses, keeps its card.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Posts of this site play as a card: the featured image, the title and a QR code of the post\'s short link, which a person reads with a phone to take the post along. With The latest posts, set how many, up to 10, and the categories (none ticked is every category), and Skip the newest to start further down: with 2 the item plays from the third post, so a second latest-posts item placed later in the list can follow on from the first instead of repeating it; and Only the last days to leave out older posts: with 30, only posts published in the last 30 days play, and when none is that recent the item plays nothing and the panel moves on (0 is any age); with One post or page, find it by Search posts and pages; and tick what The card shows: the excerpt is on by default, the date and the category are off. A post without a featured image shows the default post image, chosen in WaitCast → Panels, under Settings. Only a published post without a password plays, and one taken back or deleted leaves the panels at their next poll. Each post plays for 15 seconds unless its rules say otherwise; a posts item\'s rules also change what its card shows and, for the latest posts, how many, how many to skip, how recent and which categories.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A Link card points people to any address, such as a survey, a form or the Wi-Fi page: give it the Address for the QR code, a Title and, if you like, a short Text, and panels draw it like a post\'s card, with a QR code a person reads with a phone. Its rules add a Card picture from the Media Library; without one the card shows the text and the QR code alone. It plays for 15 seconds unless its rules say otherwise.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Today\'s figures show the tickets served today at the panel\'s location and the average wait, from issue to call, as "about N min". The numbers come live with the calls, never a name; the average appears once three tickets were called, and the item is skipped until the first ticket is served, or while the panel is offline. Its rules set the Title (empty for "Today at this reception") and the seconds on screen, 15 unless they say otherwise.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A countdown shows its Title, the time left until the date and time in Count down to, read on the site\'s clock, and the Text under the count when there is one, over the Background image when one is chosen, veiled in the panel\'s colour so the count stays legible. Show picks the units: Days, Days and hours, Days, hours and minutes, or Days, hours, minutes and seconds, each switching to hours, minutes and seconds once less than a day is left; Hours, minutes and seconds turns the days into hours. The panel counts on its own, offline included, moves on when the count reaches zero and leaves the item out once its moment has passed.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A video plays muted under the music unless its rules tick Play the video\'s sound. Then the music pauses where it is while the video plays, and goes on from the same point when the video ends, is skipped or fails. A call pauses that video and the music for the voice, and both go on after it; a muted video keeps playing through a call. Where the browser has not been allowed to play sound yet, the video plays muted and the music goes on.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A browser plays sound only after someone touches the screen. When it blocks the music, the panel shows "Tap to turn on the sound"; one tap starts the music and the voice. A track the device cannot play is skipped, and its name is not shown.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Details and rules, on a piece of music, corrects its name, artist and album. They are saved in the Media Library, so the file shows them wherever it is used, and saving them needs the right to edit that file there. Each panel chooses which of the three it shows, in Devices → Configure.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'With no rule, an item plays every day on every panel of its location. Its advanced rules narrow it to a range of dates, a time of day, some weekdays or some panels. An item kept to some panels is marked in the list with a bar at its side and Only on, followed by their names; an item with no panel ticked carries no mark, because it plays on all of them.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Play when ties an item, music included, to the location\'s opening hours. Always is the default. During opening hours plays while the location issues tickets, and two choices narrow it by the queue: nobody waiting, or at least N waiting (N from 1 to 99). Before opening plays in the hour before the location opens, After closing in the hour after its last ticket is issued, and Outside opening hours whenever it issues none. A location with no opening hours is always open, so the three outside choices never play there.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'During opening hours the choices add up: Always, During opening hours and the queue choices that hold play together. Outside them the most specific choice replaces the general one: in the hour before opening, items marked Before opening play alone; without any, those marked Outside opening hours; without those, the ones marked Always. The hour after closing works the same way with After closing, and the rest of the closed time with Outside opening hours, then Always. With nothing to play, the panel shows the location\'s name. The choice is read when the next item or track starts, never in the middle of one; while the panel is offline it keeps the last state it knew and skips the queue choices.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Play order, above the screen list, says how a location\'s panels go through it. In order plays the list as it is arranged. Shuffled draws it anew each round: nothing plays twice before every item that can play at that moment has played once, and a new round never opens with the item that closed the last one. Each post of a posts item counts as its own item, and the dots count the items played in the round. The music list has a Play order of its own, which shuffles its tracks the same way.', 'waitcast' ); ?></p>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: %s: the most a panel keeps, such as "1 GB". */
			__( 'A panel downloads the files and keeps them, so it goes on playing without a connection. The screen shows how much a panel would keep against its limit of %s.', 'waitcast' ),
			size_format( Schedule::LIMIT_BYTES )
		)
	);
	?>
</p>
