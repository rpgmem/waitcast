<?php
/**
 * A queue added at the end of the Queues and services tab (#575), created
 * when the tab is saved. Printed inside the tab's `<template>` with
 * `__KEY__` as its key, which `assets/js/admin-rows.js` replaces, and again
 * for a queue the save refused, with what was typed. Its services and who
 * serves it are set once it is saved.
 *
 * Included with `$waitcast_nkey`, `$waitcast_nvalues`, `$waitcast_frozen`,
 * `$errors`, `$waitcast_icon` and `$waitcast_term`.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var string $waitcast_nkey
 * @var array<mixed> $waitcast_nvalues
 * @var bool $waitcast_frozen
 * @var array<string, string> $errors
 * @var Closure(string): string $waitcast_icon
 * @var Closure(string): string $waitcast_term
 */
$waitcast_nbase  = 'new_queues[' . $waitcast_nkey . ']';
$waitcast_nerr   = 'new_queue.' . $waitcast_nkey . '.';
$waitcast_nvalue = static fn( string $field ): string => is_scalar( $waitcast_nvalues[ $field ] ?? null ) ? (string) $waitcast_nvalues[ $field ] : '';
$waitcast_nbad   = static fn( string $field ): string => isset( $errors[ $waitcast_nerr . $field ] ) ? 'aria-invalid="true"' : '';
?>
<section class="wc-admin-card wc-queue wc-new-row" data-wc-new-row="<?php echo esc_attr( $waitcast_nkey ); ?>">
	<h2>
		<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php echo esc_html( $waitcast_term( 'new' ) ); ?></span>
	</h2>
	<div class="wc-structure-fields">
		<label>
			<span><?php esc_html_e( 'Name', 'waitcast' ); ?></span>
			<input type="text" name="<?php echo esc_attr( $waitcast_nbase ); ?>[name]" required maxlength="100" value="<?php echo esc_attr( $waitcast_nvalue( 'name' ) ); ?>" <?php echo $waitcast_nbad( 'name' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
		</label>
		<?php if ( ! $waitcast_frozen ) : ?>
			<label>
				<span><?php esc_html_e( 'Sector code', 'waitcast' ); ?></span>
				<input class="wc-sector-code" type="text" name="<?php echo esc_attr( $waitcast_nbase ); ?>[code]" minlength="2" maxlength="4" pattern="[A-Za-z]{2,4}" value="<?php echo esc_attr( $waitcast_nvalue( 'code' ) ); ?>" placeholder="<?php esc_attr_e( 'auto', 'waitcast' ); ?>" aria-describedby="waitcast-sector-code-help" <?php echo $waitcast_nbad( 'code' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
			</label>
		<?php endif; ?>
		<label>
			<span><?php esc_html_e( 'Where it is', 'waitcast' ); ?></span>
			<input type="text" name="<?php echo esc_attr( $waitcast_nbase ); ?>[place]" maxlength="40" value="<?php echo esc_attr( $waitcast_nvalue( 'place' ) ); ?>" placeholder="<?php esc_attr_e( '2nd floor, room 204', 'waitcast' ); ?>" <?php echo $waitcast_nbad( 'place' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
		</label>
		<button type="button" class="wc-btn wc-btn-caution" data-wc-drop>
			<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Remove', 'waitcast' ); ?></span>
		</button>
	</div>
	<?php foreach ( $errors as $waitcast_ekey => $waitcast_reason ) : ?>
		<?php if ( str_starts_with( $waitcast_ekey, $waitcast_nerr ) ) : ?>
			<p class="wc-field-error"><?php echo esc_html( $waitcast_reason ); ?></p>
		<?php endif; ?>
	<?php endforeach; ?>
	<p class="description"><?php esc_html_e( 'Save changes to create it; then add its services and choose who serves it.', 'waitcast' ); ?></p>
</section>
