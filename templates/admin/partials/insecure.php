<?php
/**
 * The warning a screen prints while the site does not use HTTPS (#219).
 * Included by the Devices and Overview screens.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Devices\Transport;
use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( Transport::secure() ) {
	return;
}
?>
<div class="wc-admin-state is-warning wc-admin-notice" role="alert">
	<?php echo Icons::svg( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
	<p>
		<?php if ( Transport::required() ) : ?>
			<?php esc_html_e( 'This site does not use HTTPS, so panels and issuers are refused: without it, anyone on the network could read a device\'s key or change what a panel shows. Turn HTTPS on and the devices connect again by themselves.', 'waitcast' ); ?>
		<?php else : ?>
			<?php esc_html_e( 'This site does not use HTTPS and the requirement is turned off: anyone on the network could read a device\'s key or change what a panel shows, an emergency notice included. Use it only on a test site.', 'waitcast' ); ?>
		<?php endif; ?>
	</p>
</div>
