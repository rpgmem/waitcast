<?php
/**
 * Documentation topic: alerts.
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
	'air'       => __( 'On the air now', 'waitcast' ),
	'send'      => __( 'Sending an alert', 'waitcast' ),
	'message'   => __( 'A message', 'waitcast' ),
	'emergency' => __( 'An emergency notice', 'waitcast' ),
	'levels'    => __( 'Levels and tones', 'waitcast' ),
);

DocMarkup::lead( __( 'Puts something on the panels over the calls and the content: a message for a passing announcement, an emergency notice only for a real risk.', 'waitcast' ) );
DocMarkup::note( __( 'Use alerts sparingly: an alert that shows every day stops being read.', 'waitcast' ), 'tip' );
DocMarkup::toc( 'alerts', $waitcast_sections );

DocMarkup::heading( 'alerts', 'air', 'megaphone', $waitcast_sections['air'] );
DocMarkup::items(
	array(
		__( '**On the air now**, at the top, lists every message and emergency notice showing, with where it shows and until when.', 'waitcast' ),
		__( '**End now** takes one off every panel it reached; it shows only on the kinds you may send.', 'waitcast' ),
		__( 'While anything is on the air, the menu shows how many beside Alerts.', 'waitcast' ),
	)
);

DocMarkup::heading( 'alerts', 'send', 'send', $waitcast_sections['send'] );
DocMarkup::steps(
	array(
		__( 'Choose the **Kind**: **Message** or **Emergency**.', 'waitcast' ),
		__( 'Choose **Where**: **Every location** (emergency only), a location\'s every panel, or single panels.', 'waitcast' ),
		__( 'Write a **Title**, up to 80 characters, and an optional **Text**, up to 280. It is a public screen: write no names.', 'waitcast' ),
		__( 'Pick a **Duration** (a message offers 5, 15, 30 or 60 minutes, 5 by default; an emergency 15, 30, 60 or 120, 15 by default), or **Other…** for 1 to 240 minutes, and send.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'The rest of the form shows once at least one location or panel is ticked (or every location, for an emergency); until then the screen asks for one. Unticking every target hides it again and keeps what was typed.', 'waitcast' ),
		__( 'The preview shows how the panel will look.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( '**Recent**', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'Keeps the last five alerts sent; **Use again** fills the form with one.', 'waitcast' ),
		__( 'An alert stays there for 15 days after it was last sent; sending it again starts its 15 days again.', 'waitcast' ),
		__( '**Delete** takes one off the list at once; it does not touch an alert on the air.', 'waitcast' ),
	)
);

DocMarkup::heading( 'alerts', 'message', 'inbox', $waitcast_sections['message'] );
DocMarkup::items(
	array(
		__( 'It takes the content area: the media and the music pause, the chime plays once and nothing is spoken.', 'waitcast' ),
		__( 'When its time is up it leaves and the content goes on with the next item.', 'waitcast' ),
		__( 'It reaches the panels paired when it is sent; a panel paired later does not show it.', 'waitcast' ),
		__( 'A new message replaces the one a panel shows, and a call still takes its turn.', 'waitcast' ),
		__( 'Sending one needs the permission to manage content.', 'waitcast' ),
	)
);

DocMarkup::heading( 'alerts', 'emergency', 'warning', $waitcast_sections['emergency'] );
DocMarkup::items(
	array(
		__( 'It takes the whole screen, in the colour of its level, and asks you to confirm before it goes.', 'waitcast' ),
		__( 'Sent to a location or to every location, it reaches the panels paired while it lasts too; sent to single panels, it reaches those only.', 'waitcast' ),
		__( 'A new notice replaces the one of the same place; when a panel has more than one, it shows the newer.', 'waitcast' ),
		__( 'At every level the media and the music pause while it shows.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'Only an account with the WaitCast - Manager, WaitCast - Administrator or WaitCast - Integration - Emergencies role, or a site administrator, may send or end an emergency notice. Managing content is not enough, and without that permission the **Emergency** kind does not show.', 'waitcast' ) );

DocMarkup::heading( 'alerts', 'levels', 'bell', $waitcast_sections['levels'] );
DocMarkup::para( __( 'Every notice has a **Level** from the Civil Defence colour scale, and the form explains each one. It shows in the colour of its level, with the level\'s name above the title, whatever the panel\'s colours and layout.', 'waitcast' ) );
DocMarkup::table(
	array( __( 'Level', 'waitcast' ), __( 'Tone', 'waitcast' ), __( 'Repeats', 'waitcast' ), __( 'Calls on the panel', 'waitcast' ) ),
	array(
		array( __( 'Green (Observation)', 'waitcast' ), __( 'One soft tone', 'waitcast' ), __( 'Once', 'waitcast' ), __( 'Go on', 'waitcast' ) ),
		array( __( 'Yellow (Attention)', 'waitcast' ), __( 'Two rising tones', 'waitcast' ), __( 'Once', 'waitcast' ), __( 'Go on', 'waitcast' ) ),
		array( __( 'Orange (Alert)', 'waitcast' ), __( 'Quick beeps in threes', 'waitcast' ), __( 'Every minute', 'waitcast' ), __( 'Go on', 'waitcast' ) ),
		array( __( 'Red (Emergency)', 'waitcast' ), __( 'A high-low tone', 'waitcast' ), __( 'Every minute', 'waitcast' ), __( 'Go quiet', 'waitcast' ) ),
		array( __( 'Purple (Extreme risk)', 'waitcast' ), __( 'A rising sweep', 'waitcast' ), __( 'Every 30 seconds', 'waitcast' ), __( 'Go quiet', 'waitcast' ) ),
	)
);
DocMarkup::items(
	array(
		__( 'Each level\'s tone tells it apart by ear from a call and from the other levels.', 'waitcast' ),
		__( 'When calls go quiet, operators keep calling and the console works as usual, but the panel neither chimes nor speaks a call.', 'waitcast' ),
		__( 'From orange up, the panel speaks the level and the title after the tone, where its device has a voice in the site\'s language.', 'waitcast' ),
		__( 'The tones are drawn by the panel itself, so they play offline, and the chime chosen in the settings stays the sound of calls.', 'waitcast' ),
		__( '**Listen**, beside each level on the form, plays its tone in your browser.', 'waitcast' ),
	)
);
