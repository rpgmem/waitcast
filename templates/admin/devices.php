<?php
/**
 * WaitCast → Devices (#48).
 *
 * Printed by Admin\DevicesPage::render(), which hands it `$devices` (the
 * table's rows), `$locations` (id => name), `$filter` (the location shown, 0
 * for all), `$code` (the code a pairing made in this request, or null),
 * `$attention` (whether only the devices that need a look are shown),
 * `$consoles` (the desks in use today, #336),
 * `$notice`, `$errors` and `$old`.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\Consoles;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\Menu;
use WaitCast\Devices\Pairing;
use WaitCast\Icons;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Panel\Diagnostics;
use WaitCast\Queue\DailyJob;
use WaitCast\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var list<array{id: int, label: string, kind: string, location: string, revoked: bool, revoked_auto: bool, revoked_until: int|null, online: bool, last_seen_at: int|null, version: string, storage: string, warnings: list<string>, diagnostic: int|null, mode: string, notes: list<string>}> $devices
 * @var array<int, string> $locations
 * @var int $filter
 * @var bool $attention
 * @var list<array{id: int, location: string, desk: string, operator: string, state: string, since: int|null, reason: string, serving: string, online: bool, seen_at: int|null}> $consoles
 * @var array{code: string, expires_at: int, url: string, kind: string, label: string, again: bool}|null $code
 * @var string $notice
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 */
$waitcast_icon     = static fn( string $name ): string => Icons::svg( $name );
$waitcast_old      = static fn( string $key ): string => is_scalar( $old[ $key ] ?? null ) ? (string) $old[ $key ] : '';
$waitcast_invalid  = static fn( string $key ): string => isset( $errors[ $key ] ) ? 'aria-invalid="true" aria-describedby="waitcast-pair-' . $key . '-error"' : '';
$waitcast_reason   = static function ( string $key ) use ( $errors ): void {
	if ( isset( $errors[ $key ] ) ) {
		echo '<p id="waitcast-pair-' . esc_attr( $key ) . '-error" class="wc-field-error">' . esc_html( $errors[ $key ] ) . '</p>';
	}
};
$waitcast_now      = time();
$waitcast_location = '' !== $waitcast_old( 'location' ) ? (int) $waitcast_old( 'location' ) : $filter;
?>
<div class="wc-section wc-devices">
	<h2 class="wc-admin-title wc-section-title">
		<?php echo $waitcast_icon( 'monitor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Devices', 'waitcast' ); ?></span>
	</h2>
	<?php
	$waitcast_tab_of = Menu::DEVICES;
	require __DIR__ . '/partials/section-tabs.php';
	?>

	<?php require __DIR__ . '/partials/insecure.php'; ?>
	<?php require __DIR__ . '/partials/notices.php'; ?>

	<div class="wc-admin-layout">
		<div class="wc-admin-main">
			<?php if ( null !== $code ) : ?>
				<section class="wc-admin-card wc-pair-code" aria-labelledby="waitcast-code-title" data-wc-pair data-wc-pair-url="<?php echo esc_attr( $code['url'] ); ?>">
					<h2 id="waitcast-code-title">
						<?php echo $waitcast_icon( 'key' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span>
							<?php
							echo esc_html(
								$code['again']
									/* translators: %s: the name given to the device. */
									? sprintf( __( 'Code to pair %s again', 'waitcast' ), $code['label'] )
									/* translators: %s: the name given to the device. */
									: sprintf( __( 'Pairing code for %s', 'waitcast' ), $code['label'] )
							);
							?>
						</span>
					</h2>
					<div class="wc-pair-code-body">
						<div>
							<p class="wc-pair-code-value"><code><?php echo esc_html( $code['code'] ); ?></code></p>
							<p>
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: a time of day. */
										__( 'Valid once, until %s. It is shown only now: write it down or open the address on the device.', 'waitcast' ),
										(string) wp_date( (string) get_option( 'time_format' ), $code['expires_at'] )
									)
								);
								?>
							</p>
							<?php if ( $code['again'] ) : ?>
								<p><?php esc_html_e( 'The device keeps its name, location and settings. Once the code is used, the key it had stops working.', 'waitcast' ); ?></p>
							<?php endif; ?>
							<p><?php esc_html_e( 'On the device, open:', 'waitcast' ); ?></p>
							<p class="wc-pair-code-url"><code><?php echo esc_html( $code['url'] ); ?></code></p>
						</div>
						<div class="wc-pair-qr" data-wc-pair-qr aria-label="<?php esc_attr_e( 'QR code of the address', 'waitcast' ); ?>" role="img"></div>
					</div>
				</section>
			<?php endif; ?>

			<section class="wc-admin-card" aria-labelledby="waitcast-devices-title">
				<h2 id="waitcast-devices-title">
					<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Paired devices', 'waitcast' ); ?></span>
				</h2>
				<form class="wc-devices-filter" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="<?php echo esc_attr( Menu::SLUG ); ?>">
					<input type="hidden" name="section" value="<?php echo esc_attr( Menu::DEVICES ); ?>">
					<?php if ( count( $locations ) > 1 ) : ?>
						<label for="waitcast-devices-filter"><?php esc_html_e( 'Location', 'waitcast' ); ?></label>
						<select id="waitcast-devices-filter" name="location">
							<option value=""><?php esc_html_e( 'Every location', 'waitcast' ); ?></option>
							<?php foreach ( $locations as $waitcast_id => $waitcast_name ) : ?>
								<option value="<?php echo esc_attr( (string) $waitcast_id ); ?>" <?php selected( $filter, $waitcast_id ); ?>><?php echo esc_html( $waitcast_name ); ?></option>
							<?php endforeach; ?>
						</select>
					<?php endif; ?>
					<label class="wc-devices-attention">
						<input type="checkbox" name="attention" value="1" <?php checked( $attention ); ?>>
						<span><?php esc_html_e( 'Only those that need a look', 'waitcast' ); ?></span>
					</label>
					<button type="submit" class="wc-btn wc-btn-neutral">
						<?php echo $waitcast_icon( 'filter' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Filter', 'waitcast' ); ?></span>
					</button>
				</form>
				<?php if ( array() === $devices && $attention ) : ?>
					<p><?php esc_html_e( 'No device needs a look.', 'waitcast' ); ?></p>
				<?php elseif ( array() === $devices ) : ?>
					<p><?php esc_html_e( 'No device is paired yet. Make a pairing code beside this list and open it on the tablet or the screen.', 'waitcast' ); ?></p>
				<?php else : ?>
					<div class="wc-structure-scroll">
						<table class="widefat striped wc-devices-table">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Device', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Kind', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Location', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'State', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Version', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Storage', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Needs a look', 'waitcast' ); ?></th>
									<td></td>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $devices as $waitcast_device ) : ?>
									<tr class="<?php echo $waitcast_device['revoked'] ? 'is-revoked' : ''; ?>">
										<td><strong><?php echo esc_html( $waitcast_device['label'] ); ?></strong></td>
										<td><?php echo esc_html( DevicesPage::kind( $waitcast_device['kind'] ) ); ?></td>
										<td><?php echo esc_html( $waitcast_device['location'] ); ?></td>
										<td>
											<?php if ( $waitcast_device['revoked'] ) : ?>
												<span class="wc-device-state is-revoked"><?php echo esc_html( $waitcast_device['revoked_auto'] ? __( 'Revoked automatically', 'waitcast' ) : __( 'Revoked', 'waitcast' ) ); ?></span>
												<?php if ( null !== $waitcast_device['revoked_until'] ) : ?>
													<br>
													<small>
														<?php
														/* translators: %s: a date. */
														echo esc_html( sprintf( __( 'Leaves this list on %s', 'waitcast' ), wp_date( (string) get_option( 'date_format' ), $waitcast_device['revoked_until'] ) ) );
														?>
													</small>
												<?php endif; ?>
											<?php else : ?>
												<span class="wc-device-state <?php echo $waitcast_device['online'] ? 'is-online' : 'is-offline'; ?>"><?php echo esc_html( $waitcast_device['online'] ? __( 'Online', 'waitcast' ) : __( 'Offline', 'waitcast' ) ); ?></span>
												<br>
												<small>
													<?php
													echo esc_html(
														null === $waitcast_device['last_seen_at']
															? __( 'Never seen', 'waitcast' )
															/* translators: %s: a time span, such as "5 mins". */
															: sprintf( __( 'Seen %s ago', 'waitcast' ), human_time_diff( $waitcast_device['last_seen_at'], $waitcast_now ) )
													);
													?>
												</small>
											<?php endif; ?>
										</td>
										<td><?php echo esc_html( '' === $waitcast_device['version'] ? '—' : $waitcast_device['version'] ); ?></td>
										<td><?php echo esc_html( '' === $waitcast_device['storage'] ? '—' : $waitcast_device['storage'] ); ?></td>
										<td>
											<?php if ( array() === $waitcast_device['warnings'] ) : ?>
												—
											<?php else : ?>
												<ul class="wc-device-warnings">
													<?php foreach ( $waitcast_device['notes'] as $waitcast_note ) : ?>
														<li><?php echo esc_html( $waitcast_note ); ?></li>
													<?php endforeach; ?>
												</ul>
											<?php endif; ?>
										</td>
										<td><div class="wc-device-actions">
											<?php if ( ! $waitcast_device['revoked'] ) : ?>
												<a class="wc-btn wc-btn-neutral" href="<?php echo esc_url( DevicesPage::url( array( ( Devices::KIND_PANEL === $waitcast_device['kind'] ? 'panel' : 'issuer' ) => $waitcast_device['id'] ) ) ); ?>">
													<?php echo $waitcast_icon( 'settings' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
													<span><?php esc_html_e( 'Configure', 'waitcast' ); ?></span>
												</a>
											<?php endif; ?>
											<?php if ( ! $waitcast_device['revoked'] && Devices::KIND_PANEL === $waitcast_device['kind'] ) : ?>
												<form method="post" action="<?php echo esc_url( DevicesPage::url() ); ?>">
													<?php wp_nonce_field( DevicesPage::NONCE, '_wpnonce', false ); ?>
													<input type="hidden" name="waitcast_action" value="diagnostic">
													<input type="hidden" name="device" value="<?php echo esc_attr( (string) $waitcast_device['id'] ); ?>">
													<?php if ( null !== $waitcast_device['diagnostic'] ) : ?>
														<input type="hidden" name="hide" value="1">
														<button type="submit" class="wc-btn wc-btn-caution">
															<?php echo $waitcast_icon( 'eye-off' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
															<span><?php esc_html_e( 'Hide diagnostics', 'waitcast' ); ?></span>
														</button>
													<?php else : ?>
														<input type="hidden" name="minutes" value="<?php echo esc_attr( (string) Diagnostics::MINUTES_DEFAULT ); ?>">
														<button type="submit" class="wc-btn wc-btn-neutral">
															<?php echo $waitcast_icon( 'gauge' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
															<span><?php esc_html_e( 'Show diagnostics', 'waitcast' ); ?></span>
														</button>
													<?php endif; ?>
												</form>
											<?php endif; ?>
											<form method="post" action="<?php echo esc_url( DevicesPage::url() ); ?>">
												<?php wp_nonce_field( DevicesPage::NONCE, '_wpnonce', false ); ?>
												<input type="hidden" name="waitcast_action" value="repair">
												<input type="hidden" name="device" value="<?php echo esc_attr( (string) $waitcast_device['id'] ); ?>">
												<button type="submit" class="wc-btn wc-btn-neutral">
													<?php echo $waitcast_icon( 'link' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
													<span><?php esc_html_e( 'Pair again', 'waitcast' ); ?></span>
												</button>
											</form>
											<?php if ( ! $waitcast_device['revoked'] ) : ?>
												<form method="post" action="<?php echo esc_url( DevicesPage::url() ); ?>">
													<?php wp_nonce_field( DevicesPage::NONCE, '_wpnonce', false ); ?>
													<input type="hidden" name="waitcast_action" value="revoke">
													<input type="hidden" name="device" value="<?php echo esc_attr( (string) $waitcast_device['id'] ); ?>">
													<input type="hidden" name="filter" value="<?php echo esc_attr( (string) $filter ); ?>">
													<?php if ( $attention ) : ?>
														<input type="hidden" name="attention" value="1">
													<?php endif; ?>
													<button type="submit" class="wc-btn wc-btn-danger">
														<?php echo $waitcast_icon( 'unlink' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
														<span><?php esc_html_e( 'Revoke', 'waitcast' ); ?></span>
													</button>
												</form>
											<?php endif; ?>
										</div></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
					<p class="description wc-devices-note">
						<?php
						/* translators: %d: a number of days. */
						echo esc_html( sprintf( _n( 'A revoked device is deleted %d day after it was revoked, with its health report.', 'A revoked device is deleted %d days after it was revoked, with its health report.', DailyJob::REVOKED_DAYS, 'waitcast' ), DailyJob::REVOKED_DAYS ) );
						echo ' ';
						/* translators: %d: a number of days. */
						echo esc_html( sprintf( _n( 'A device not seen for %d day is revoked automatically (Devices → Device rules).', 'A device not seen for %d days is revoked automatically (Devices → Device rules).', Settings::revokeIdle(), 'waitcast' ), Settings::revokeIdle() ) );
						?>
					</p>
				<?php endif; ?>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-consoles-title">
				<h2 id="waitcast-consoles-title">
					<?php echo $waitcast_icon( 'user' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Consoles in use today', 'waitcast' ); ?></span>
				</h2>
				<?php if ( array() === $consoles ) : ?>
					<p><?php esc_html_e( 'No operator holds a desk today.', 'waitcast' ); ?></p>
				<?php else : ?>
					<div class="wc-structure-scroll">
						<table class="widefat striped wc-devices-table wc-consoles-table">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Desk', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Location', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Operator', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Now', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'State', 'waitcast' ); ?></th>
									<td></td>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $consoles as $waitcast_console ) : ?>
									<tr>
										<td><strong><?php echo esc_html( $waitcast_console['desk'] ); ?></strong></td>
										<td><?php echo esc_html( $waitcast_console['location'] ); ?></td>
										<td>
											<?php echo esc_html( '' === $waitcast_console['operator'] ? '—' : $waitcast_console['operator'] ); ?>
											<?php if ( null !== $waitcast_console['since'] && Consoles::PAUSED !== $waitcast_console['state'] ) : ?>
												<br>
												<small>
													<?php
													/* translators: %s: a time of day. */
													echo esc_html( sprintf( __( 'Since %s', 'waitcast' ), wp_date( (string) get_option( 'time_format' ), $waitcast_console['since'] ) ) );
													?>
												</small>
											<?php endif; ?>
										</td>
										<td>
											<?php
											if ( Consoles::SERVING === $waitcast_console['state'] ) {
												/* translators: %s: a ticket's code, such as A012. */
												echo esc_html( sprintf( __( 'Serving %s', 'waitcast' ), $waitcast_console['serving'] ) );
											} elseif ( Consoles::PAUSED === $waitcast_console['state'] ) {
												echo esc_html( '' === $waitcast_console['reason'] ? __( 'On a pause', 'waitcast' ) : sprintf( /* translators: %s: why the operator paused. */ __( 'On a pause: %s', 'waitcast' ), $waitcast_console['reason'] ) );
												if ( null !== $waitcast_console['since'] ) {
													echo '<br><small>';
													/* translators: %s: a time of day. */
													echo esc_html( sprintf( __( 'Since %s', 'waitcast' ), wp_date( (string) get_option( 'time_format' ), $waitcast_console['since'] ) ) );
													echo '</small>';
												}
											} else {
												esc_html_e( 'Free, waiting for the next call', 'waitcast' );
											}
											?>
										</td>
										<td>
											<span class="wc-device-state <?php echo $waitcast_console['online'] ? 'is-online' : 'is-offline'; ?>"><?php echo esc_html( $waitcast_console['online'] ? __( 'Online', 'waitcast' ) : __( 'Offline', 'waitcast' ) ); ?></span>
											<br>
											<small>
												<?php
												echo esc_html(
													null === $waitcast_console['seen_at']
														? __( 'Never seen', 'waitcast' )
														/* translators: %s: a time span, such as "5 mins". */
														: sprintf( __( 'Seen %s ago', 'waitcast' ), human_time_diff( $waitcast_console['seen_at'], $waitcast_now ) )
												);
												?>
											</small>
										</td>
										<td><div class="wc-device-actions">
											<?php if ( Consoles::PAUSED !== $waitcast_console['state'] ) : ?>
												<form method="post" action="<?php echo esc_url( DevicesPage::url() ); ?>">
													<?php wp_nonce_field( DevicesPage::NONCE, '_wpnonce', false ); ?>
													<input type="hidden" name="waitcast_action" value="release">
													<input type="hidden" name="desk" value="<?php echo esc_attr( (string) $waitcast_console['id'] ); ?>">
													<input type="hidden" name="filter" value="<?php echo esc_attr( (string) $filter ); ?>">
													<button type="submit" class="wc-btn wc-btn-caution" <?php disabled( Consoles::SERVING === $waitcast_console['state'] ); ?> <?php echo Consoles::SERVING === $waitcast_console['state'] ? 'title="' . esc_attr__( 'Finish the ticket at this desk first.', 'waitcast' ) . '"' : ''; ?>>
														<?php echo $waitcast_icon( 'logout' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
														<span><?php esc_html_e( 'Release', 'waitcast' ); ?></span>
													</button>
												</form>
											<?php endif; ?>
										</div></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
					<p class="description wc-devices-note">
						<?php
						/* translators: %d: a number of minutes. */
						echo esc_html( sprintf( _n( 'A console is online while it was heard from in the last %d minute. A console in a hidden tab stops asking, so it may show offline while its operator is still at the desk.', 'A console is online while it was heard from in the last %d minutes. A console in a hidden tab stops asking, so it may show offline while its operator is still at the desk.', intdiv( Desks::ONLINE_WITHIN, 60 ), 'waitcast' ), intdiv( Desks::ONLINE_WITHIN, 60 ) ) );
						?>
					</p>
				<?php endif; ?>
			</section>
		</div>

		<aside class="wc-admin-side">
			<form class="wc-admin-card" method="post" action="<?php echo esc_url( DevicesPage::url() ); ?>">
				<?php wp_nonce_field( DevicesPage::NONCE ); ?>
				<input type="hidden" name="waitcast_action" value="pair">
				<h2>
					<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Pair a device', 'waitcast' ); ?></span>
				</h2>
				<?php if ( array() === $locations ) : ?>
					<p><?php esc_html_e( 'Add a location first: a device belongs to one.', 'waitcast' ); ?></p>
				<?php else : ?>
					<div class="wc-admin-field">
						<label for="waitcast-pair-kind"><?php esc_html_e( 'Kind', 'waitcast' ); ?></label>
						<select id="waitcast-pair-kind" name="kind" required <?php echo $waitcast_invalid( 'kind' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
							<option value="<?php echo esc_attr( Devices::KIND_ISSUER ); ?>" <?php selected( $waitcast_old( 'kind' ), Devices::KIND_ISSUER ); ?>><?php esc_html_e( 'Issuer (tablet or totem)', 'waitcast' ); ?></option>
							<option value="<?php echo esc_attr( Devices::KIND_PANEL ); ?>" <?php selected( $waitcast_old( 'kind' ), Devices::KIND_PANEL ); ?>><?php esc_html_e( 'Panel (screen)', 'waitcast' ); ?></option>
						</select>
						<?php $waitcast_reason( 'kind' ); ?>
					</div>
					<div class="wc-admin-field">
						<label for="waitcast-pair-location"><?php esc_html_e( 'Location', 'waitcast' ); ?></label>
						<select id="waitcast-pair-location" name="location" required <?php echo $waitcast_invalid( 'location' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
							<?php foreach ( $locations as $waitcast_id => $waitcast_name ) : ?>
								<option value="<?php echo esc_attr( (string) $waitcast_id ); ?>" <?php selected( $waitcast_location, $waitcast_id ); ?>><?php echo esc_html( $waitcast_name ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php $waitcast_reason( 'location' ); ?>
					</div>
					<div class="wc-admin-field">
						<label for="waitcast-pair-label"><?php esc_html_e( 'Name', 'waitcast' ); ?></label>
						<input id="waitcast-pair-label" class="regular-text" type="text" name="label" required maxlength="50" placeholder="<?php esc_attr_e( 'Reception totem', 'waitcast' ); ?>" value="<?php echo esc_attr( $waitcast_old( 'label' ) ); ?>" <?php echo $waitcast_invalid( 'label' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<?php $waitcast_reason( 'label' ); ?>
					</div>
					<p class="description">
						<?php
						/* translators: %d: how many minutes a pairing code lasts. */
						echo esc_html( sprintf( __( 'The code works once, for %d minutes. The device keeps its own key afterwards; revoke it here when it is lost or replaced.', 'waitcast' ), intdiv( Pairing::CODE_TTL, 60 ) ) );
						?>
					</p>
					<div class="wc-admin-actions">
						<button type="submit" class="wc-btn wc-btn-create">
							<?php echo $waitcast_icon( 'key' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Make a pairing code', 'waitcast' ); ?></span>
						</button>
					</div>
				<?php endif; ?>
			</form>
		</aside>
	</div>
</div>
