<?php
/**
 * A service added in a queue's list on the Queues and services tab (#575),
 * created when the tab is saved. Printed inside the queue's `<template>`
 * with `__KEY__` as its key, which `assets/js/admin-rows.js` replaces, and
 * again for a row the save refused, with what was typed.
 *
 * Included with `$waitcast_nkey`, `$waitcast_nvalues` (what was posted),
 * `$waitcast_nqueue`, `$waitcast_sector` (whether codes open with the
 * sector, so no letter is asked), `$calendars`, `$errors` and `$waitcast_icon`.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var string $waitcast_nkey
 * @var array<mixed> $waitcast_nvalues
 * @var array{id: int, name: string} $waitcast_nqueue
 * @var bool $waitcast_sector
 * @var array<string, string> $calendars
 * @var array<string, string> $errors
 * @var Closure(string): string $waitcast_icon
 */
$waitcast_nbase  = 'new_services[' . $waitcast_nkey . ']';
$waitcast_nerr   = 'new_service.' . $waitcast_nkey . '.';
$waitcast_nvalue = static fn( string $field, string $fallback = '' ): string => is_scalar( $waitcast_nvalues[ $field ] ?? null ) ? (string) $waitcast_nvalues[ $field ] : $fallback;
$waitcast_nbad   = static fn( string $field ): string => isset( $errors[ $waitcast_nerr . $field ] ) ? 'aria-invalid="true"' : '';
$waitcast_nseen  = array() !== $waitcast_nvalues;
?>
<tr class="wc-new-row" data-wc-new-row="<?php echo esc_attr( $waitcast_nkey ); ?>">
	<td><input type="text" name="<?php echo esc_attr( $waitcast_nbase ); ?>[name]" required maxlength="100" value="<?php echo esc_attr( $waitcast_nvalue( 'name' ) ); ?>" placeholder="<?php esc_attr_e( 'New service', 'waitcast' ); ?>" aria-label="<?php esc_attr_e( 'Service', 'waitcast' ); ?>" <?php echo $waitcast_nbad( 'name' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>></td>
	<?php if ( ! $waitcast_sector ) : ?>
		<td><input class="wc-prefix" type="text" name="<?php echo esc_attr( $waitcast_nbase ); ?>[prefix_general]" maxlength="1" pattern="[A-Za-z]" value="<?php echo esc_attr( $waitcast_nvalue( 'prefix_general' ) ); ?>" placeholder="<?php esc_attr_e( 'auto', 'waitcast' ); ?>" aria-label="<?php esc_attr_e( 'Letter (left empty, a free one)', 'waitcast' ); ?>" <?php echo $waitcast_nbad( 'prefix_general' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>></td>
	<?php endif; ?>
	<td>
		<?php echo esc_html( $waitcast_nqueue['name'] ); ?>
		<input type="hidden" name="<?php echo esc_attr( $waitcast_nbase ); ?>[queue_id]" value="<?php echo esc_attr( (string) $waitcast_nqueue['id'] ); ?>">
	</td>
	<?php if ( array() !== $calendars ) : ?>
		<td>
			<select name="<?php echo esc_attr( $waitcast_nbase ); ?>[booking_calendar]" aria-label="<?php esc_attr_e( 'Booking calendar', 'waitcast' ); ?>" <?php echo $waitcast_nbad( 'booking_calendar' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
				<option value=""><?php esc_html_e( 'None', 'waitcast' ); ?></option>
				<?php foreach ( $calendars as $waitcast_link => $waitcast_label ) : ?>
					<option value="<?php echo esc_attr( $waitcast_link ); ?>" <?php selected( $waitcast_nvalue( 'booking_calendar' ), $waitcast_link ); ?>><?php echo esc_html( $waitcast_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</td>
	<?php endif; ?>
	<td><input class="wc-order" type="number" min="0" max="<?php echo esc_attr( (string) Settings::WAIT_TARGET_MAX ); ?>" required name="<?php echo esc_attr( $waitcast_nbase ); ?>[wait_target]" value="<?php echo esc_attr( $waitcast_nvalue( 'wait_target', '0' ) ); ?>" aria-label="<?php esc_attr_e( 'Wait target (minutes)', 'waitcast' ); ?>" <?php echo $waitcast_nbad( 'wait_target' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>></td>
	<td><small><?php esc_html_e( 'Panel colour, until saved', 'waitcast' ); ?></small></td>
	<td></td>
	<td><label class="wc-toggle"><input type="checkbox" name="<?php echo esc_attr( $waitcast_nbase ); ?>[active]" value="1" aria-label="<?php esc_attr_e( 'On', 'waitcast' ); ?>" <?php checked( ! $waitcast_nseen || '' !== $waitcast_nvalue( 'active' ) ); ?>><span class="wc-toggle-track" aria-hidden="true"></span></label></td>
	<td>
		<button type="button" class="wc-btn wc-btn-caution" data-wc-drop>
			<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Remove', 'waitcast' ); ?></span>
		</button>
	</td>
</tr>
<?php if ( array() !== array_filter( array_keys( $errors ), static fn( string $key ): bool => str_starts_with( $key, $waitcast_nerr ) ) ) : ?>
	<tr class="wc-structure-error" data-wc-new-error="<?php echo esc_attr( $waitcast_nkey ); ?>"><td colspan="9">
		<?php foreach ( $errors as $waitcast_ekey => $waitcast_reason ) : ?>
			<?php if ( str_starts_with( $waitcast_ekey, $waitcast_nerr ) ) : ?>
				<p class="wc-field-error"><?php echo esc_html( $waitcast_reason ); ?></p>
			<?php endif; ?>
		<?php endforeach; ?>
	</td></tr>
<?php endif; ?>
