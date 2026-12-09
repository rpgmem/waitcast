<?php
/**
 * The Getting started steps as a list (#288): one markup for the
 * Documentation screen and the Overview, from `$steps`
 * (Admin\Documentation::steps()). A step links to its screen only for a
 * user who may open it.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\Documentation;
use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array<string, array{title: string, help: string, done: bool, screen: string}> $steps
 */
?>
<ol class="wc-docs-steps">
	<?php foreach ( $steps as $waitcast_id => $waitcast_step ) : ?>
		<?php $waitcast_link = Documentation::link( $waitcast_step['screen'] ); ?>
		<li class="<?php echo esc_attr( $waitcast_step['done'] ? 'is-done' : 'is-todo' ); ?>" data-waitcast-step="<?php echo esc_attr( $waitcast_id ); ?>">
			<?php echo Icons::svg( $waitcast_step['done'] ? 'success' : 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<div>
				<strong><?php echo esc_html( $waitcast_step['title'] ); ?></strong>
				<span class="screen-reader-text"><?php echo esc_html( $waitcast_step['done'] ? __( 'Done', 'waitcast' ) : __( 'To do', 'waitcast' ) ); ?></span>
				<p><?php echo esc_html( $waitcast_step['help'] ); ?></p>
				<?php if ( '' !== $waitcast_link ) : ?>
					<a href="<?php echo esc_url( $waitcast_link ); ?>"><?php esc_html_e( 'Open the screen', 'waitcast' ); ?></a>
				<?php endif; ?>
			</div>
		</li>
	<?php endforeach; ?>
</ol>
