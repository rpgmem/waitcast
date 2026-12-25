<?php
/**
 * The form that adds a web page to a location's list, a template the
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
 */
?>
<template data-wc-draft-template="page">
	<li class="wc-content-item is-draft">
		<form class="wc-content-draft" data-wc-draft-form>
			<input type="hidden" name="kind" value="page">
			<p class="wc-content-draft-title">
				<?php echo $waitcast_icon( 'globe' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<strong><?php esc_html_e( 'New web page', 'waitcast' ); ?></strong>
			</p>
			<label>
				<span><?php esc_html_e( 'Web page address', 'waitcast' ); ?></span>
				<input type="url" class="regular-text" name="url" required placeholder="https://" maxlength="500">
			</label>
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
