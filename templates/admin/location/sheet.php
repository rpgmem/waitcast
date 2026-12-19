<?php
/**
 * WaitCast → Locations → a location → Manual tickets (#498).
 *
 * Included by templates/admin/location.php, which defines `$waitcast_id` and
 * `$waitcast_icon`. One link opens the sheet of blank tickets, printed by
 * Admin\ManualSheet.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\ManualSheet;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var int                     $waitcast_id
 * @var callable(string):string $waitcast_icon
 */

?>
<div class="wc-admin-card">
	<h2>
		<?php echo $waitcast_icon( 'print' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Sheet to print', 'waitcast' ); ?></span>
	</h2>
	<p class="description">
		<?php
		/* translators: 1: tickets per sheet, 2: columns, 3: rows. */
		echo esc_html( sprintf( __( 'For when the issuer is out: one A4 sheet of %1$d blank tickets, in %2$d columns and %3$d rows, with cut lines. Each has a Sector line, a Where it is line, a Ticket box and a Name line, all filled in by pen. A ticket written on it does not enter the queue: the reception calls it.', 'waitcast' ), ManualSheet::COLUMNS * ManualSheet::ROWS, ManualSheet::COLUMNS, ManualSheet::ROWS ) );
		?>
	</p>
	<p>
		<a class="wc-btn wc-btn-primary" href="<?php echo esc_url( ManualSheet::url( $waitcast_id ) ); ?>" target="_blank" rel="noopener">
			<?php echo $waitcast_icon( 'download' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Download sheet', 'waitcast' ); ?></span>
		</a>
	</p>
	<p class="description"><?php esc_html_e( 'The sheet opens in a new tab with the print dialog: print it, or choose Save as PDF.', 'waitcast' ); ?></p>
</div>
