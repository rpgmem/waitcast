<?php
/**
 * Previous and next for a list split into pages: one markup for Tickets,
 * Access records and Reports, inside the form that carries the filter.
 * Each button submits that form with `$waitcast_field` set to its page.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var string $waitcast_field The field that carries the page.
 * @var int    $waitcast_page  The page shown, from 1.
 * @var int    $waitcast_pages How many pages there are.
 */
?>
<nav class="wc-admin-actions wc-admin-pages" aria-label="<?php esc_attr_e( 'Pages', 'waitcast' ); ?>">
	<button type="submit" class="wc-btn wc-btn-neutral" name="<?php echo esc_attr( $waitcast_field ); ?>" value="<?php echo esc_attr( (string) ( $waitcast_page - 1 ) ); ?>" <?php disabled( $waitcast_page <= 1 ); ?>>
		<?php echo Icons::svg( 'chevron-left' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Previous', 'waitcast' ); ?></span>
	</button>
	<span class="wc-admin-note">
		<?php
		/* translators: 1: the page shown, 2: how many pages there are. */
		echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'waitcast' ), $waitcast_page, $waitcast_pages ) );
		?>
	</span>
	<button type="submit" class="wc-btn wc-btn-neutral" name="<?php echo esc_attr( $waitcast_field ); ?>" value="<?php echo esc_attr( (string) ( $waitcast_page + 1 ) ); ?>" <?php disabled( $waitcast_page >= $waitcast_pages ); ?>>
		<span><?php esc_html_e( 'Next', 'waitcast' ); ?></span>
		<?php echo Icons::svg( 'chevron-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
	</button>
</nav>
