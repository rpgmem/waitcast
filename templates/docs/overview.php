<?php
/**
 * Documentation topic: overview.
 *
 * Included by templates/admin/documentation.php.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Push\LowScore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<p><?php esc_html_e( 'WaitCast → Overview is where the menu opens. It shows each active location today: whether it is issuing tickets or when it opens next, how many tickets wait and how many of them are priority, the open desks with how many operators are on a pause, and the tickets served and absent so far with the mean wait.', 'waitcast' ); ?></p>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: %d: the highest score counted as low. */
			__( 'While the satisfaction survey is on, Mean score shows today\'s mean at each location, how many answered and how many gave %d or less. With Site PWA, whoever views the reports also receives a notice on the phone for each low score, naming the location, the service, the desk and the score, never the comment; it opens the day\'s comments. Each reader can turn it off in the app\'s Preferences, under "A low satisfaction score".', 'waitcast' ),
			LowScore::LOW_MAX
		)
	);
	?>
</p>
<p><?php esc_html_e( 'While a setup step is left, the Overview opens with Getting started: the same steps as at the top of this documentation, each read from the site as it is now, with a link to its screen for whoever may open it. The card refreshes with the others and leaves on its own once every step is done.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Needs a look lists a location where tickets wait and no desk is open, and the devices that report a warning (each line opens Devices filtered to that location and to the devices that need a look).', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Under the table, Now at each location lists every queue with the tickets waiting and how long the oldest has waited, and every desk: open with its operator and the ticket being served and for how long, on a pause with who, why and for how long, or closed. A ticket shows by its code, never by a name.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Today and Needs a look refresh themselves every 30 seconds while the screen is open and in view, and at once when you come back to it. Whoever views the reports sees it; a shortcut or a link appears only for a screen the user can open.', 'waitcast' ); ?></p>
