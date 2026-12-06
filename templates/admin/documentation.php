<?php
/**
 * WaitCast → Documentation.
 *
 * Printed by Admin\Documentation::render(), which hands it the `$steps` of
 * Getting started and the `$topics`, each printed from its partial under
 * templates/docs/.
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
 * @var array<string, array{title: string, icon: string, screen: string}>            $topics
 */
$waitcast_left = count( array_filter( array_column( $steps, 'done' ), static fn( bool $done ): bool => ! $done ) );
?>
<div class="wc-section wc-docs">
	<h2 class="wc-admin-title wc-section-title">
		<?php echo Icons::svg( 'book' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Documentation', 'waitcast' ); ?></span>
	</h2>

	<div class="wc-admin-layout">
		<div class="wc-admin-main">
			<section class="wc-admin-card" id="waitcast-doc-start">
				<h2>
					<?php echo Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Getting started', 'waitcast' ); ?></span>
				</h2>
				<p class="wc-admin-note">
					<?php
					if ( 0 === $waitcast_left ) {
						esc_html_e( 'Every step is done. The topics below explain each screen.', 'waitcast' );
					} else {
						/* translators: %d: how many setup steps are still to do. */
						echo esc_html( sprintf( _n( '%d step to go. Each is read from the site as it is now.', '%d steps to go. Each is read from the site as it is now.', $waitcast_left, 'waitcast' ), $waitcast_left ) );
					}
					?>
				</p>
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
			</section>

			<?php foreach ( $topics as $waitcast_topic => $waitcast_info ) : ?>
				<section class="wc-admin-card wc-docs-topic" id="waitcast-doc-<?php echo esc_attr( $waitcast_topic ); ?>">
					<h2>
						<?php echo Icons::svg( $waitcast_info['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php echo esc_html( $waitcast_info['title'] ); ?></span>
					</h2>
					<?php
					$waitcast_link = '' === $waitcast_info['screen'] ? '' : Documentation::link( $waitcast_info['screen'] );
					if ( '' !== $waitcast_link ) :
						?>
						<p><a href="<?php echo esc_url( $waitcast_link ); ?>"><?php esc_html_e( 'Open the screen', 'waitcast' ); ?></a></p>
					<?php endif; ?>
					<?php
					$waitcast_file = Documentation::file( $waitcast_topic );
					if ( is_readable( $waitcast_file ) ) {
						include $waitcast_file;
					}
					?>
				</section>
			<?php endforeach; ?>
		</div>

		<nav class="wc-admin-side wc-admin-card" aria-label="<?php esc_attr_e( 'Topics', 'waitcast' ); ?>">
			<h2>
				<?php echo Icons::svg( 'clipboard' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Topics', 'waitcast' ); ?></span>
			</h2>
			<ul class="wc-docs-contents">
				<li><a href="#waitcast-doc-start"><?php esc_html_e( 'Getting started', 'waitcast' ); ?></a></li>
				<?php foreach ( $topics as $waitcast_topic => $waitcast_info ) : ?>
					<li><a href="#waitcast-doc-<?php echo esc_attr( $waitcast_topic ); ?>"><?php echo esc_html( $waitcast_info['title'] ); ?></a></li>
				<?php endforeach; ?>
			</ul>
		</nav>
	</div>
</div>
