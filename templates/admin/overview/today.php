<?php
/**
 * WaitCast → Overview → the Today card's content (#84, #213).
 *
 * Printed by Admin\OverviewPage::today(), when the screen opens and on each
 * refresh, with today's `$locations` and the moment `$now`. A ticket shows
 * by its code, never by a name.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\OverviewPage;
use WaitCast\Admin\ReportsPage;
use WaitCast\Push\LowScore;
use WaitCast\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var list<array{id: int, name: string, issuing: bool, next: int|null, waiting: int, priority: int, desks: int, paused: int, finished: int, absent: int, wait_mean: int|null, devices: int, survey: array{count: int, mean: float|null, low: int}, queues: list<array{name: string, waiting: int, priority: int, longest: int|null, over: int, near: int}>, desk_list: list<array{label: string, state: string, operator: string, reason: string, since: int|null, serving: string, serving_since: int|null}>}> $locations
 * @var int $now
 */
$waitcast_survey = Settings::survey();
?>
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
					<?php if ( $waitcast_survey ) : ?>
						<th scope="col" class="wc-reports-number"><?php esc_html_e( 'Mean score', 'waitcast' ); ?></th>
					<?php endif; ?>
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
						<?php if ( $waitcast_survey ) : ?>
							<td class="wc-reports-number">
								<?php echo esc_html( null === $waitcast_location['survey']['mean'] ? '—' : number_format_i18n( $waitcast_location['survey']['mean'], 1 ) ); ?>
								<?php if ( $waitcast_location['survey']['count'] > 0 ) : ?>
									<br>
									<small>
										<?php
										/* translators: %s: how many people answered the satisfaction survey today. */
										echo esc_html( sprintf( _n( '%s answer', '%s answers', $waitcast_location['survey']['count'], 'waitcast' ), number_format_i18n( $waitcast_location['survey']['count'] ) ) );
										?>
									</small>
								<?php endif; ?>
								<?php if ( $waitcast_location['survey']['low'] > 0 ) : ?>
									<br>
									<small class="wc-overview-low">
										<?php
										/* translators: 1: how many low scores today, 2: the highest score counted as low. */
										echo esc_html( sprintf( _n( '%1$s score of %2$d or less', '%1$s scores of %2$d or less', $waitcast_location['survey']['low'], 'waitcast' ), number_format_i18n( $waitcast_location['survey']['low'] ), LowScore::LOW_MAX ) );
										?>
									</small>
								<?php endif; ?>
							</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php foreach ( $locations as $waitcast_location ) : ?>
		<section class="wc-overview-now" aria-labelledby="waitcast-now-<?php echo esc_attr( (string) $waitcast_location['id'] ); ?>">
			<h3 id="waitcast-now-<?php echo esc_attr( (string) $waitcast_location['id'] ); ?>">
					<?php
					/* translators: %s: a location's name. */
					echo esc_html( sprintf( __( 'Now at %s', 'waitcast' ), $waitcast_location['name'] ) );
					?>
			</h3>
			<div class="wc-overview-now-grid">
				<div class="wc-structure-scroll">
					<table class="widefat striped wc-overview-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Queue', 'waitcast' ); ?></th>
								<th scope="col" class="wc-reports-number"><?php esc_html_e( 'Waiting', 'waitcast' ); ?></th>
								<th scope="col" class="wc-reports-number"><?php esc_html_e( 'Longest wait', 'waitcast' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $waitcast_location['queues'] as $waitcast_queue ) : ?>
								<tr>
									<th scope="row"><?php echo esc_html( $waitcast_queue['name'] ); ?></th>
									<td class="wc-reports-number">
										<?php echo esc_html( number_format_i18n( $waitcast_queue['waiting'] ) ); ?>
										<?php if ( $waitcast_queue['priority'] > 0 ) : ?>
											<br>
											<small>
												<?php
												/* translators: %s: how many priority tickets wait. */
												echo esc_html( sprintf( __( '%s priority', 'waitcast' ), number_format_i18n( $waitcast_queue['priority'] ) ) );
												?>
											</small>
										<?php endif; ?>
									</td>
									<?php
									$waitcast_mark = '';
									if ( $waitcast_queue['over'] > 0 ) {
										$waitcast_mark = 'is-over';
									} elseif ( $waitcast_queue['near'] > 0 ) {
										$waitcast_mark = 'is-near';
									}
									?>
									<td class="wc-reports-number<?php echo '' === $waitcast_mark ? '' : ' wc-overview-target ' . esc_attr( $waitcast_mark ); ?>">
										<?php echo esc_html( ReportsPage::duration( $waitcast_queue['longest'] ) ); ?>
										<?php if ( $waitcast_queue['over'] > 0 ) : ?>
											<br>
											<small>
												<?php
												/* translators: %s: how many tickets waited past their target. */
												echo esc_html( sprintf( __( '%s past the target', 'waitcast' ), number_format_i18n( $waitcast_queue['over'] ) ) );
												?>
											</small>
										<?php endif; ?>
										<?php if ( $waitcast_queue['near'] > 0 ) : ?>
											<br>
											<small>
												<?php
												/* translators: %s: how many tickets are near their wait target. */
												echo esc_html( sprintf( __( '%s near the target', 'waitcast' ), number_format_i18n( $waitcast_queue['near'] ) ) );
												?>
											</small>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
					<?php if ( array() === $waitcast_location['desk_list'] ) : ?>
					<p><?php esc_html_e( 'No desk yet.', 'waitcast' ); ?></p>
				<?php else : ?>
					<div class="wc-structure-scroll">
						<table class="widefat striped wc-overview-table">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Desk', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'State', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Serving', 'waitcast' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $waitcast_location['desk_list'] as $waitcast_desk ) : ?>
									<tr>
										<th scope="row"><?php echo esc_html( $waitcast_desk['label'] ); ?></th>
										<td>
											<?php if ( OverviewPage::DESK_OPEN === $waitcast_desk['state'] ) : ?>
												<span class="wc-device-state is-online"><?php esc_html_e( 'Open', 'waitcast' ); ?></span>
												<br><small><?php echo esc_html( $waitcast_desk['operator'] ); ?></small>
											<?php elseif ( OverviewPage::DESK_PAUSED === $waitcast_desk['state'] ) : ?>
												<span class="wc-device-state is-paused"><?php esc_html_e( 'On a pause', 'waitcast' ); ?></span>
												<br>
												<small>
													<?php
													/* translators: 1: an operator's name, 2: the reason of the pause, 3: how long it has lasted. */
													echo esc_html( sprintf( __( '%1$s: %2$s, for %3$s', 'waitcast' ), $waitcast_desk['operator'], $waitcast_desk['reason'], ReportsPage::duration( null === $waitcast_desk['since'] ? null : max( 0, $now - $waitcast_desk['since'] ) ) ) );
													?>
												</small>
											<?php else : ?>
												<span class="wc-device-state is-closed"><?php esc_html_e( 'Closed', 'waitcast' ); ?></span>
											<?php endif; ?>
										</td>
										<td>
											<?php if ( '' === $waitcast_desk['serving'] ) : ?>
												—
											<?php else : ?>
												<strong><?php echo esc_html( $waitcast_desk['serving'] ); ?></strong>
												<br>
												<small>
													<?php
													/* translators: %s: how long the ticket has been at the desk. */
													echo esc_html( sprintf( __( 'for %s', 'waitcast' ), ReportsPage::duration( null === $waitcast_desk['serving_since'] ? null : max( 0, $now - $waitcast_desk['serving_since'] ) ) ) );
													?>
												</small>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</div>
		</section>
		<?php endforeach; ?>
	<p class="wc-admin-note">
		<?php
		/* translators: 1: how often the card refreshes, in seconds, 2: a time. */
		echo esc_html( sprintf( __( 'The day so far, refreshed every %1$d seconds while this screen is open; last read at %2$s. The reports hold the closed days.', 'waitcast' ), OverviewPage::REFRESH_SECONDS, wp_date( (string) get_option( 'time_format' ), $now ) ) );
		?>
	</p>
<?php endif; ?>
