<?php
/**
 * The Delete of a saved row in a location's lists (#575): a checkbox that
 * marks the row, deleted only when the tab is saved, and read as Undo
 * while ticked. It posts the row's id under `$waitcast_remove_name`, so it
 * works with no script; `assets/js/admin-rows.js` greys the row out.
 *
 * Included with `$waitcast_remove_name` (`delete_queues[]`,
 * `delete_services[]` or `delete_desks[]`), `$waitcast_remove_id`,
 * `$waitcast_remove_label`, `$waitcast_remove_cascade` (whether ticking
 * it marks the rows inside, as a queue's services) and
 * `$waitcast_remove_checked` (a refused save marked it).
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
 * @var string $waitcast_remove_name
 * @var int $waitcast_remove_id
 * @var string $waitcast_remove_label
 * @var bool $waitcast_remove_cascade
 * @var bool $waitcast_remove_checked
 */
?>
<label class="wc-btn wc-btn-caution wc-remove">
	<input type="checkbox" name="<?php echo esc_attr( $waitcast_remove_name ); ?>" value="<?php echo esc_attr( (string) $waitcast_remove_id ); ?>" data-wc-remove <?php echo $waitcast_remove_cascade ? 'data-wc-remove-cascade' : ''; ?> <?php checked( $waitcast_remove_checked ); ?>>
	<?php echo Icons::svg( 'trash' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
	<span class="wc-remove-do"><?php echo esc_html( $waitcast_remove_label ); ?></span>
	<span class="wc-remove-undo"><?php esc_html_e( 'Undo', 'waitcast' ); ?></span>
</label>
