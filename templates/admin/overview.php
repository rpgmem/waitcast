<?php
/**
 * WaitCast → Overview (#84).
 *
 * Printed by Admin\OverviewPage::render(), which hands it today's
 * `$locations`, the `$attention` lines, how many setup `$steps` are left and
 * the `$links` to the other screens.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\Documentation;
use WaitCast\Admin\Menu;
use WaitCast\Admin\ReportsPage;
use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var list<array{id: int, name: string, issuing: bool, next: int|null, waiting: int, priority: int, desks: int, paused: int, finished: int, absent: int, wait_mean: int|null, devices: int}> $locations
 * @var list<array{text: string, url: string}> $attention
 * @var int $steps
 * @var list<array{title: string, icon: string, url: string}> $links
 */
$waitcast_icon = static fn( string $name ): string => Icons::svg( $name );
$waitcast_docs = Documentation::link( Menu::DOCS );
?>
<div class="wc-section wc-overview">
	<h2 class="wc-admin-title wc-section-title">
		<?php echo $waitcast_icon( 'home' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Overview', 'waitcast' ); ?></span>
	</h2>

	<div class="wc-admin-layout">
		<div class="wc-admin-main">
			<section class="wc-admin-card" aria-labelledby="waitcast-today-title">
				<h2 id="waitcast-today-title">
					<?php echo $waitcast_icon( 'clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Today', 'waitcast' ); ?></span>
				</h2>
				<?php if ( array() === $locations ) : ?>
					<p><?php esc_html_e( 'No active location yet. Add one on WaitCast → Locations.', 'waitcast' ); ?></p>
				<?php else : ?>
					<div class="wc-structure-scroll">
						<table class="widefat striped wc-overview-table">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Location', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Issuing', 'waitcast' ); ?></th>
									<th scope="col" class="wc-reports-number"><?php esc_html_e( 'Waiting', 'waitcast' ); ?></th>
									<th scope="col" class="wc-reports-number"><?php esc_html_e( 'Open desks', 'waitcast' ); ?></th>
									<th scope="col" class="wc-reports-number"><?php esc_html_e( 'Served', 'waitcast' ); ?></th>
									<th scope="col" class="wc-reports-number"><?php esc_html_e( 'Absent', 'waitcast' ); ?></th>
									<th scope="col" class="wc-reports-number"><?php esc_html_e( 'Mean wait', 'waitcast' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $locations as $waitcast_location ) : ?>
									<tr data-waitcast-location="<?php echo esc_attr( (string) $waitcast_location['id'] ); ?>">
										<th scope="row"><?php echo esc_html( $waitcast_location['name'] ); ?></th>
										<td>
											<?php if ( $waitcast_location['issuing'] ) : ?>
												<span class="wc-device-state is-online"><?php esc_html_e( 'Open', 'waitcast' ); ?></span>
											<?php else : ?>
												<span class="wc-device-state is-offline"><?php esc_html_e( 'Closed', 'waitcast' ); ?></span>
												<?php if ( null !== $waitcast_location['next'] ) : ?>
													<br>
													<small>
														<?php
														/* translators: %s: a date and time. */
														echo esc_html( sprintf( __( 'Opens %s', 'waitcast' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $waitcast_location['next'] ) ) );
														?>
													</small>
												<?php endif; ?>
											<?php endif; ?>
										</td>
										<td class="wc-reports-number">
											<?php echo esc_html( number_format_i18n( $waitcast_location['waiting'] ) ); ?>
											<?php if ( $waitcast_location['priority'] > 0 ) : ?>
												<br>
												<small>
													<?php
													/* translators: %s: how many priority tickets wait. */
													echo esc_html( sprintf( __( '%s priority', 'waitcast' ), number_format_i18n( $waitcast_location['priority'] ) ) );
													?>
												</small>
											<?php endif; ?>
										</td>
										<td class="wc-reports-number">
											<?php echo esc_html( number_format_i18n( $waitcast_location['desks'] ) ); ?>
											<?php if ( $waitcast_location['paused'] > 0 ) : ?>
												<br>
												<small>
													<?php
													/* translators: %s: how many operators are on a pause. */
													echo esc_html( sprintf( _n( '%s operator on a pause', '%s operators on a pause', $waitcast_location['paused'], 'waitcast' ), number_format_i18n( $waitcast_location['paused'] ) ) );
													?>
												</small>
											<?php endif; ?>
										</td>
										<td class="wc-reports-number"><?php echo esc_html( number_format_i18n( $waitcast_location['finished'] ) ); ?></td>
										<td class="wc-reports-number"><?php echo esc_html( number_format_i18n( $waitcast_location['absent'] ) ); ?></td>
										<td class="wc-reports-number"><?php echo esc_html( ReportsPage::duration( $waitcast_location['wait_mean'] ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
					<p class="wc-admin-note"><?php esc_html_e( 'The day so far, read when this screen was opened. Reload it to see it again; the reports hold the closed days.', 'waitcast' ); ?></p>
				<?php endif; ?>
			</section>
		</div>

		<aside class="wc-admin-side">
			<section class="wc-admin-card" aria-labelledby="waitcast-attention-title">
				<h2 id="waitcast-attention-title">
					<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Needs a look', 'waitcast' ); ?></span>
				</h2>
				<?php if ( array() === $attention && 0 === $steps ) : ?>
					<p><?php esc_html_e( 'Nothing right now.', 'waitcast' ); ?></p>
				<?php else : ?>
					<ul class="wc-overview-attention">
						<?php foreach ( $attention as $waitcast_line ) : ?>
							<li>
								<?php if ( '' === $waitcast_line['url'] ) : ?>
									<?php echo esc_html( $waitcast_line['text'] ); ?>
								<?php else : ?>
									<a href="<?php echo esc_url( $waitcast_line['url'] ); ?>"><?php echo esc_html( $waitcast_line['text'] ); ?></a>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
						<?php if ( $steps > 0 ) : ?>
							<li data-waitcast-setup>
								<?php
								/* translators: %d: how many setup steps are still to do. */
								$waitcast_text = sprintf( _n( 'Setup: %d step to go.', 'Setup: %d steps to go.', $steps, 'waitcast' ), $steps );
								if ( '' === $waitcast_docs ) {
									echo esc_html( $waitcast_text );
								} else {
									echo '<a href="' . esc_url( $waitcast_docs . '#waitcast-doc-start' ) . '">' . esc_html( $waitcast_text ) . '</a>';
								}
								?>
							</li>
						<?php endif; ?>
					</ul>
				<?php endif; ?>
			</section>

			<?php if ( array() !== $links ) : ?>
				<nav class="wc-admin-card" aria-labelledby="waitcast-links-title">
					<h2 id="waitcast-links-title">
						<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Go to', 'waitcast' ); ?></span>
					</h2>
					<ul class="wc-overview-links">
						<?php foreach ( $links as $waitcast_link ) : ?>
							<li>
								<a class="wc-btn wc-btn-neutral" href="<?php echo esc_url( $waitcast_link['url'] ); ?>">
									<?php echo $waitcast_icon( $waitcast_link['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
									<span><?php echo esc_html( $waitcast_link['title'] ); ?></span>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				</nav>
			<?php endif; ?>
		</aside>
	</div>
</div>
