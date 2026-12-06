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
?>
<?php
use WaitCast\Console\Shortcode;
?>
<p>
	<?php
	printf(
		/* translators: %s: the console's shortcode. */
		esc_html__( 'Place the console on a page with the shortcode %s. Someone signed out is asked to sign in, and an account without the operator role is told so, so the page can be public.', 'waitcast' ),
		'<code>[' . esc_html( Shortcode::TAG ) . ']</code>'
	);
	?>
</p>
<p><?php esc_html_e( 'The operator chooses a desk, which is theirs until the end of the day or until they end the shift. Call next takes the next ticket the desk may call. Call again repeats the call on the panel, Finish closes it as served, Absent closes it so the person issues a new one, and Forward makes it the next ticket of another service.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The console also issues a ticket for someone at the desk, with the QR to follow it.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'While a desk is held, the sign-in lasts until the end of the day, so a security plugin\'s forced sign-out does not interrupt the shift.', 'waitcast' ); ?></p>
