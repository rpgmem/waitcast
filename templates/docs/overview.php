<?php
/**
 * Documentation topic: overview.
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
<p><?php esc_html_e( 'WaitCast → Overview is where the menu opens. It shows each active location today: whether it is issuing tickets or when it opens next, how many tickets wait and how many of them are priority, the open desks with how many operators are on a pause, and the tickets served and absent so far with the mean wait.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Needs a look lists a location where tickets wait and no desk is open, the devices that report a warning (each line opens Devices filtered to that location and to the devices that need a look), and the setup steps still to do.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The figures are read when the screen opens and are not refreshed on their own. Whoever views the reports sees it; a shortcut or a link appears only for a screen the user can open.', 'waitcast' ); ?></p>
