<?php
/**
 * A screen's message after a redirect, and the reason a form was refused
 * when it concerns the whole form. Included by a screen template that has
 * `$notice` and `$errors`.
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
 * @var string $notice
 * @var array<string, string> $errors
 */
?>
<?php if ( '' !== $notice ) : ?>
	<div class="wc-admin-state is-success wc-admin-notice" role="status">
		<?php echo Icons::svg( 'success' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<p><?php echo esc_html( $notice ); ?></p>
	</div>
<?php endif; ?>
<?php if ( array() !== $errors ) : ?>
	<div class="wc-admin-state is-warning wc-admin-notice" role="alert">
		<?php echo Icons::svg( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<p><?php echo esc_html( $errors['form'] ?? __( 'Nothing was saved where a field is marked below. Check it and save again.', 'waitcast' ) ); ?></p>
	</div>
<?php endif; ?>
