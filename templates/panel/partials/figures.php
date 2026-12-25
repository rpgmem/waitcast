<?php
/**
 * Today's figures (#186), printed once beside the layouts. The content
 * player clones it and sets the numbers the panel's board brought last: the
 * tickets served and the mean wait, never a name. The item's title replaces
 * the heading; the wait leaves while the day has too few calls to tell.
 * Each figure is a tile: its icon and label head it, its value below.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<article class="wc-figures">
	<h2 class="wc-figures-title" data-wc-figures="title"><?php esc_html_e( 'Today at this reception', 'waitcast' ); ?></h2>
	<div class="wc-figures-grid">
		<div class="wc-figures-figure">
			<?php echo WaitCast\Icons::svg( 'user-check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span class="wc-figures-label"><?php esc_html_e( 'tickets served', 'waitcast' ); ?></span>
			<div class="wc-figures-value">
				<small class="wc-figures-prefix" aria-hidden="true"></small>
				<strong class="wc-figures-number" data-wc-figures="served"></strong>
			</div>
		</div>
		<div class="wc-figures-figure" data-wc-figures="wait-block">
			<?php echo WaitCast\Icons::svg( 'clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span class="wc-figures-label"><?php esc_html_e( 'average wait', 'waitcast' ); ?></span>
			<div class="wc-figures-value">
				<small class="wc-figures-prefix"><?php echo esc_html_x( 'about', 'before the mean wait in minutes', 'waitcast' ); ?></small>
				<span class="wc-figures-number">
					<strong data-wc-figures="wait"></strong>
					<small><?php echo esc_html_x( 'min', 'minutes, after the mean wait', 'waitcast' ); ?></small>
				</span>
			</div>
		</div>
	</div>
</article>
