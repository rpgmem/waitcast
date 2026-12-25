<?php
/**
 * The form that adds a countdown to a location's list, a template the
 * script clones (`templates/admin/content.php`, #751).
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
 * @var callable(string): string $waitcast_icon An icon's markup, from the registry.
 * @var callable(string): void $waitcast_countdown_fields A countdown's fields.
 */
?>
<template data-wc-draft-template="countdown">
	<li class="wc-content-item is-draft">
		<form class="wc-content-draft" data-wc-draft-form>
			<input type="hidden" name="kind" value="countdown">
			<p class="wc-content-draft-title">
				<?php echo $waitcast_icon( 'clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<strong><?php esc_html_e( 'New countdown', 'waitcast' ); ?></strong>
			</p>
			<div class="wc-content-grid">
				<?php $waitcast_countdown_fields( '' ); ?>
			</div>
			<div class="wc-admin-actions">
				<button type="submit" class="wc-btn wc-btn-create wc-btn-inline">
					<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Add', 'waitcast' ); ?></span>
				</button>
				<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-draft-cancel>
					<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span>
				</button>
			</div>
		</form>
	</li>
</template>
