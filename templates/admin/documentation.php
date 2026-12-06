<?php
/**
 * WaitCast → Documentation.
 *
 * Printed by Admin\Documentation::render(), which hands it the `$steps` of
 * Getting started, the `$topics`, each printed from its partial under
 * templates/docs/, the quick navigation's `$tree` and the `$credits` the
 * opening card names, read from the plugin header.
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
 * @var list<array{group: string, title: string, topics: list<string>}>             $tree
 * @var array{author: string, author_uri: string, plugin_uri: string}               $credits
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
			<section class="wc-admin-card" id="waitcast-doc-about">
				<h2>
					<?php echo Icons::svg( 'book' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Complete Plugin Documentation', 'waitcast' ); ?></span>
				</h2>
				<p><?php esc_html_e( 'WaitCast runs a reception\'s service tickets and its screens from WordPress: an issuer gives the ticket, a panel calls it between scheduled content, and an operator calls the next one from the console.', 'waitcast' ); ?></p>
				<p class="wc-docs-credits">
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: plugin author's name, linked to the author's page */
							__( 'Developed by %s.', 'waitcast' ),
							'<a href="' . esc_url( $credits['author_uri'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $credits['author'] ) . '</a>'
						)
					);
					echo ' ';
					echo wp_kses_post(
						sprintf(
							/* translators: %s: link to the plugin's source repository */
							__( 'Source code and issue tracker: %s', 'waitcast' ),
							'<a href="' . esc_url( $credits['plugin_uri'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( (string) preg_replace( '#^https?://#', '', $credits['plugin_uri'] ) ) . '</a>'
						)
					);
					?>
				</p>
				<p class="wc-docs-credits"><?php esc_html_e( 'Free software under the AGPLv3 or later, made in Brazil: free of charge forever, with no paid edition, locked feature or subscription.', 'waitcast' ); ?></p>
			</section>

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

		<nav class="wc-admin-side wc-admin-card wc-docs-nav" aria-labelledby="waitcast-docs-nav">
			<h2 id="waitcast-docs-nav">
				<?php echo Icons::svg( 'search' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Quick navigation', 'waitcast' ); ?></span>
			</h2>
			<input type="search" class="wc-docs-search" data-wc-docs-search placeholder="<?php esc_attr_e( 'Search documentation…', 'waitcast' ); ?>" aria-label="<?php esc_attr_e( 'Search documentation', 'waitcast' ); ?>">
			<ul class="wc-docs-tree">
				<li>
					<a href="#waitcast-doc-start">
						<?php echo Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Getting started', 'waitcast' ); ?></span>
					</a>
				</li>
				<?php foreach ( $tree as $waitcast_node ) : ?>
					<?php if ( '' === $waitcast_node['group'] ) : ?>
						<?php $waitcast_topic = $waitcast_node['topics'][0]; ?>
						<li>
							<a href="#waitcast-doc-<?php echo esc_attr( $waitcast_topic ); ?>">
								<?php echo Icons::svg( $topics[ $waitcast_topic ]['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<span><?php echo esc_html( $topics[ $waitcast_topic ]['title'] ); ?></span>
							</a>
						</li>
					<?php else : ?>
						<li class="wc-docs-branch">
							<details>
								<summary>
									<?php echo Icons::svg( 'chevron-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
									<span><?php echo esc_html( $waitcast_node['title'] ); ?></span>
								</summary>
								<ul class="wc-docs-sublist">
									<?php foreach ( $waitcast_node['topics'] as $waitcast_topic ) : ?>
										<li>
											<a href="#waitcast-doc-<?php echo esc_attr( $waitcast_topic ); ?>">
												<?php echo Icons::svg( $topics[ $waitcast_topic ]['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
												<span><?php echo esc_html( $topics[ $waitcast_topic ]['title'] ); ?></span>
											</a>
										</li>
									<?php endforeach; ?>
								</ul>
							</details>
						</li>
					<?php endif; ?>
				<?php endforeach; ?>
			</ul>
			<p class="wc-docs-none" data-wc-docs-none hidden><?php esc_html_e( 'Nothing matches.', 'waitcast' ); ?></p>
		</nav>
	</div>
</div>
