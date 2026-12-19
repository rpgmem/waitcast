<?php
/**
 * A desk added at the end of the Desks and operators tab (#575), created
 * when the tab is saved, serving everything from every queue. Printed inside
 * the tab's `<template>` with `__KEY__` as its key, which
 * `assets/js/admin-rows.js` replaces, and again for a desk the save
 * refused, with what was typed and the reasons inside the card.
 *
 * Included with `$waitcast_nkey`, `$waitcast_nvalues`, `$errors` and
 * `$waitcast_icon`.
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
 * @var array<string, string> $errors
 * @var Closure(string): string $waitcast_icon
 */
$waitcast_nerr   = 'new_desk.' . $waitcast_nkey . '.';
$waitcast_nlabel = is_scalar( $waitcast_nvalues['label'] ?? null ) ? (string) $waitcast_nvalues['label'] : '';
?>
<article class="wc-desk-card wc-new-row" data-wc-new-row="<?php echo esc_attr( $waitcast_nkey ); ?>">
	<div class="wc-desk-head">
		<input type="text" name="new_desks[<?php echo esc_attr( $waitcast_nkey ); ?>][label]" required maxlength="50" value="<?php echo esc_attr( $waitcast_nlabel ); ?>" placeholder="<?php esc_attr_e( 'Desk 1', 'waitcast' ); ?>" aria-label="<?php esc_attr_e( 'Desk', 'waitcast' ); ?>" <?php echo isset( $errors[ $waitcast_nerr . 'label' ] ) ? 'aria-invalid="true"' : ''; ?>>
		<p class="wc-desk-today"><small><?php esc_html_e( 'Serves every service of every queue until saved; then choose what it serves.', 'waitcast' ); ?></small></p>
		<div class="wc-desk-remove">
			<button type="button" class="wc-btn wc-btn-caution" data-wc-drop>
				<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Remove', 'waitcast' ); ?></span>
			</button>
		</div>
	</div>
	<?php foreach ( $errors as $waitcast_ekey => $waitcast_reason ) : ?>
		<?php if ( str_starts_with( $waitcast_ekey, $waitcast_nerr ) ) : ?>
			<p class="wc-field-error"><?php echo esc_html( $waitcast_reason ); ?></p>
		<?php endif; ?>
	<?php endforeach; ?>
</article>
