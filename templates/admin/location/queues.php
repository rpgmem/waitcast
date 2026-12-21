<?php
/**
 * WaitCast → Locations → a location → Queues and services (#46).
 *
 * Included by templates/admin/location.php, which defines `$queues`, `$calendars`, `$calendar_notices`,
 * `$location`, `$queue_operators`, `$queue_notices`, `$waitcast_id`, `$waitcast_icon`, `$errors`
 * and `$old`. One form, saved by the side column's Save changes (#575),
 * holds every queue and service, the rows added in the list, the rows
 * marked for deletion, who serves each queue, and the ticket code and
 * numbering.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\TransferList;
use WaitCast\Model\Services;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\QueueTerm;
use WaitCast\Panel\Config;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array<string, mixed> $location
 * @var list<array{id: int, name: string, code: string, services: list<array{id: int, name: string, queue_id: int, prefix_general: string, active: bool, booking_calendar: string, wait_target: string, card_color: string}>}> $queues
 * @var array<string, string> $calendars
 * @var list<string> $calendar_notices
 * @var array<int, array{name: string, queues: list<int>}> $queue_operators
 * @var array<int, array{name: string, role: string}> $queue_fixed
 * @var list<string> $queue_notices
 * @var int $waitcast_id
 * @var Closure(string): string $waitcast_icon
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 * @var Closure(string): string $waitcast_term
 */
$waitcast_url     = LocationsPage::url( $waitcast_id, LocationsPage::TAB_QUEUES );
$waitcast_invalid = static fn( string $key ): string => isset( $errors[ $key ] ) ? 'aria-invalid="true"' : '';
$waitcast_reasons = static function ( string $prefix ) use ( $errors ): void {
	foreach ( $errors as $key => $reason ) {
		if ( str_starts_with( $key, $prefix ) ) {
			echo '<p class="wc-field-error">' . esc_html( $reason ) . '</p>';
		}
	}
};
$waitcast_refused = 'save_queues' === ( $old['waitcast_action'] ?? '' );
// What a refused save added: only the rows that were refused come back, the others were created.
$waitcast_added  = static function ( string $kind ) use ( $old, $errors, $waitcast_refused ): array {
	$rows = array();
	foreach ( $waitcast_refused && is_array( $old[ 'new_' . $kind . 's' ] ?? null ) ? $old[ 'new_' . $kind . 's' ] : array() as $key => $values ) {
		$prefix = 'new_' . $kind . '.' . $key . '.';
		if ( is_array( $values ) && array() !== array_filter( array_keys( $errors ), static fn( string $error ): bool => str_starts_with( $error, $prefix ) ) ) {
			$rows[ (string) $key ] = $values;
		}
	}
	return $rows;
};
$waitcast_marked = static fn( string $name ): array => $waitcast_refused && is_array( $old[ $name ] ?? null ) ? array_map( 'intval', $old[ $name ] ) : array();
// Who serves each queue: what a refused save posted, else what is stored, where none stored means every queue.
$waitcast_serves  = static function ( int $user, int $queue ) use ( $old, $waitcast_refused, $queue_operators ): bool {
	if ( $waitcast_refused && ! empty( $old['queue_operators_posted'] ) ) {
		$posted = is_array( $old['queue_operators'][ $queue ] ?? null ) ? array_map( 'intval', $old['queue_operators'][ $queue ] ) : array();
		return in_array( $user, $posted, true );
	}
	$mine = $queue_operators[ $user ]['queues'] ?? array();
	return array() === $mine || in_array( $queue, $mine, true );
};
$waitcast_lock    = PriorityTiers::lock( $waitcast_id );
$waitcast_level   = PriorityTiers::last()['letter'];
$waitcast_clashes = Services::letterClashes( $waitcast_id );
$waitcast_sector  = Locations::bySector( $location );
$waitcast_frozen  = PriorityTiers::locked( $waitcast_lock );
?>
<div class="wc-admin-state is-info wc-admin-notice">
	<?php echo $waitcast_icon( 'priority' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
	<p>
		<?php if ( null !== CallOrder::own( $waitcast_id ) ) : ?>
			<?php esc_html_e( 'Which ticket a desk calls first (the priority rule, forwarded and returned tickets) follows this location\'s own call order, on its Call order tab.', 'waitcast' ); ?>
			<a href="<?php echo esc_url( LocationsPage::url( $waitcast_id, LocationsPage::TAB_CALL ) ); ?>"><?php esc_html_e( 'Open the call order', 'waitcast' ); ?></a>
		<?php else : ?>
			<?php esc_html_e( 'Which ticket a desk calls first (the priority rule, forwarded and returned tickets) follows the general order in Settings → Priorities and order. This location can have its own on its Call order tab.', 'waitcast' ); ?>
			<a href="<?php echo esc_url( WaitCast\Admin\Menu::url( WaitCast\Admin\Menu::CALL_ORDER ) ); ?>"><?php esc_html_e( 'Open the call order', 'waitcast' ); ?></a>
		<?php endif; ?>
	</p>
</div>
<?php if ( array() !== $calendar_notices ) : ?>
	<div class="wc-admin-state is-warning wc-admin-notice" data-wc-calendar-notice>
		<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<div>
			<p class="wc-admin-state-title"><?php esc_html_e( 'Some booking calendars do not show on the issuers', 'waitcast' ); ?></p>
			<?php foreach ( $calendar_notices as $waitcast_notice ) : ?>
				<p><?php echo esc_html( $waitcast_notice ); ?></p>
			<?php endforeach; ?>
		</div>
	</div>
<?php endif; ?>
<?php if ( ! $waitcast_sector && array() !== $waitcast_clashes ) : ?>
	<div class="wc-admin-state is-warning wc-admin-notice" data-wc-letter-clash>
		<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<div>
			<p class="wc-admin-state-title"><?php esc_html_e( 'Services share a letter', 'waitcast' ); ?></p>
			<?php foreach ( $waitcast_clashes as $waitcast_clash ) : ?>
				<p>
					<?php
					/* translators: 1: a letter, 2: the services that use it, as a list. */
					echo esc_html( sprintf( __( 'The letter %1$s is used by %2$s. Give each service its own letter, or their tickets cannot be told apart.', 'waitcast' ), $waitcast_clash['letter'], WaitCast\Admin\CallOrderPage::listOf( $waitcast_clash['names'] ) ) );
					?>
				</p>
			<?php endforeach; ?>
		</div>
	</div>
<?php endif; ?>
<p class="wc-order-status" data-wc-order-status role="status" aria-live="polite"></p>
<form id="waitcast-location-queues" class="wc-structure" method="post" action="<?php echo esc_url( $waitcast_url ); ?>">
	<?php wp_nonce_field( LocationsPage::NONCE ); ?>
	<input type="hidden" name="waitcast_action" value="save_queues">
	<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
	<?php if ( array() !== $queues && array() !== $queue_operators ) : ?>
		<input type="hidden" name="queue_operators_posted" value="1">
	<?php endif; ?>
	<?php $waitcast_reasons( 'operator.' ); ?>
	<?php if ( array() !== $queue_notices ) : ?>
		<div class="wc-admin-state is-warning wc-admin-notice" data-wc-queue-notice>
			<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<div>
				<p class="wc-admin-state-title"><?php echo esc_html( $waitcast_term( 'thin' ) ); ?></p>
				<?php foreach ( $queue_notices as $waitcast_notice ) : ?>
					<p><?php echo esc_html( $waitcast_notice ); ?></p>
				<?php endforeach; ?>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( array() === $queues ) : ?>
		<p class="wc-admin-card" data-wc-none-for="waitcast-new-queues"><?php echo esc_html( $waitcast_term( 'none' ) ); ?></p>
	<?php endif; ?>
	<?php if ( array() !== $queues ) : ?>
		<p class="description" id="waitcast-sector-code-help">
			<?php
			if ( $waitcast_frozen ) {
				esc_html_e( 'A sector code has 2 to 4 letters, unique in this location. It cannot change while a desk is open or a ticket is pending here.', 'waitcast' );
			} elseif ( $waitcast_sector ) {
				esc_html_e( 'A sector code has 2 to 4 letters, unique in this location. It opens the code of the queue\'s tickets, and shows only where tickets of several sectors meet and on a ticket forwarded from another sector.', 'waitcast' );
			} else {
				esc_html_e( 'A sector code has 2 to 4 letters, unique in this location. It is used once Ticket code is set to Per sector, below.', 'waitcast' );
			}
			?>
		</p>
		<p class="description">
			<?php
			/* translators: %d: the global wait target, in minutes. */
			echo esc_html( sprintf( __( 'A service\'s wait target is how many minutes a ticket may wait for its call and count as within target in the reports; 0 follows the target in Settings, now %d minutes.', 'waitcast' ), Settings::waitTarget() ) );
			?>
		</p>
		<?php if ( $waitcast_sector ) : ?>
			<p class="description"><?php esc_html_e( 'A service is what a person chooses on the issuer. Per sector, its queue\'s code opens its tickets\' codes, so a service needs no letter and a location may have as many as it needs.', 'waitcast' ); ?></p>
		<?php else : ?>
			<p class="description">
				<?php
				/* translators: 1: a general code, 2: a priority code, 3: where the levels' letters are set. */
				echo esc_html( sprintf( __( 'A service is what a person chooses on the issuer. Its letter, one from A to Z, opens its tickets\' codes: %1$s general, %2$s priority, the priority level\'s letter first. The levels are in %3$s. A service added with no letter takes a free one.', 'waitcast' ), 'A001', $waitcast_level . 'A001', __( 'Settings → Priorities and order', 'waitcast' ) ) );
				?>
			</p>
		<?php endif; ?>
		<?php if ( array() !== $queue_operators ) : ?>
			<p class="description"><?php esc_html_e( 'Who serves this queue: the operators who may work at this location, moved under Serving on the queues they serve. Serving on every queue, an operator also serves the queues added later. A limited operator opens only a desk whose queues are all theirs; forwarding a ticket stays open to any queue. Managers and administrators serve every queue: they are listed under Serving with a lock and cannot be moved.', 'waitcast' ); ?></p>
		<?php endif; ?>
	<?php endif; ?>

	<div data-wc-order="queues" data-wc-order-location="<?php echo esc_attr( (string) $waitcast_id ); ?>">
	<?php foreach ( $queues as $waitcast_queue ) : ?>
		<?php
		$waitcast_qid  = $waitcast_queue['id'];
		$waitcast_base = 'queues[' . $waitcast_qid . ']';
		$waitcast_key  = 'queue.' . $waitcast_qid . '.';
		?>
		<section class="wc-admin-card wc-queue<?php echo in_array( $waitcast_qid, $waitcast_marked( 'delete_queues' ), true ) ? ' is-removing' : ''; ?>" data-wc-removable data-wc-order-item="<?php echo esc_attr( (string) $waitcast_qid ); ?>" aria-labelledby="waitcast-queue-<?php echo esc_attr( (string) $waitcast_qid ); ?>">
			<h2 id="waitcast-queue-<?php echo esc_attr( (string) $waitcast_qid ); ?>">
				<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span>
					<?php
					echo esc_html( sprintf( $waitcast_term( 'heading' ), $waitcast_queue['name'] ) );
					?>
				</span>
			</h2>
			<div class="wc-structure-fields">
				<label>
					<span><?php esc_html_e( 'Name', 'waitcast' ); ?></span>
					<input type="text" name="<?php echo esc_attr( $waitcast_base ); ?>[name]" required maxlength="100" value="<?php echo esc_attr( $waitcast_queue['name'] ); ?>" <?php echo $waitcast_invalid( $waitcast_key . 'name' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
				</label>
				<label>
					<span><?php esc_html_e( 'Sector code', 'waitcast' ); ?></span>
					<input class="wc-sector-code" type="text" name="<?php echo esc_attr( $waitcast_base ); ?>[code]" required minlength="2" maxlength="4" pattern="[A-Za-z]{2,4}" value="<?php echo esc_attr( $waitcast_queue['code'] ); ?>" aria-describedby="waitcast-sector-code-help" <?php disabled( $waitcast_frozen ); ?> <?php echo $waitcast_invalid( $waitcast_key . 'code' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
				</label>
				<label>
					<span><?php esc_html_e( 'Where it is', 'waitcast' ); ?></span>
					<input type="text" name="<?php echo esc_attr( $waitcast_base ); ?>[place]" maxlength="40" value="<?php echo esc_attr( $waitcast_queue['place'] ); ?>" placeholder="<?php esc_attr_e( '2nd floor, room 204', 'waitcast' ); ?>" <?php echo $waitcast_invalid( $waitcast_key . 'place' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
				</label>
				<span class="wc-structure-move" role="group" aria-label="<?php esc_attr_e( 'Order', 'waitcast' ); ?>">
					<?php require dirname( __DIR__ ) . '/partials/move.php'; ?>
				</span>
				<?php
				$waitcast_remove_name    = 'delete_queues[]';
				$waitcast_remove_id      = $waitcast_qid;
				$waitcast_remove_label   = $waitcast_term( 'delete' );
				$waitcast_remove_cascade = true;
				$waitcast_remove_checked = in_array( $waitcast_qid, $waitcast_marked( 'delete_queues' ), true );
				require dirname( __DIR__ ) . '/partials/remove.php';
				?>
			</div>
			<?php $waitcast_reasons( $waitcast_key ); ?>

				<div class="wc-structure-scroll">
					<table class="wc-structure-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Service', 'waitcast' ); ?></th>
								<?php if ( ! $waitcast_sector ) : ?>
									<th scope="col"><?php esc_html_e( 'Letter', 'waitcast' ); ?></th>
								<?php endif; ?>
								<th scope="col"><?php echo esc_html( $waitcast_term( 'name' ) ); ?></th>
								<?php if ( array() !== $calendars ) : ?>
									<th scope="col"><?php esc_html_e( 'Booking calendar', 'waitcast' ); ?></th>
								<?php endif; ?>
								<th scope="col"><?php esc_html_e( 'Wait target (minutes)', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Card colour', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Order', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'On', 'waitcast' ); ?></th>
								<td></td>
							</tr>
						</thead>
						<tbody data-wc-order="services" data-wc-order-location="<?php echo esc_attr( (string) $waitcast_id ); ?>" data-wc-order-queue="<?php echo esc_attr( (string) $waitcast_qid ); ?>">
							<?php foreach ( $waitcast_queue['services'] as $waitcast_service ) : ?>
								<?php
								$waitcast_sid  = $waitcast_service['id'];
								$waitcast_sb   = 'services[' . $waitcast_sid . ']';
								$waitcast_skey = 'service.' . $waitcast_sid . '.';
								?>
								<tr data-wc-removable data-wc-order-item="<?php echo esc_attr( (string) $waitcast_sid ); ?>"<?php echo in_array( $waitcast_sid, $waitcast_marked( 'delete_services' ), true ) ? ' class="is-removing"' : ''; ?>>
									<td><input type="text" name="<?php echo esc_attr( $waitcast_sb ); ?>[name]" required maxlength="100" value="<?php echo esc_attr( $waitcast_service['name'] ); ?>" aria-label="<?php esc_attr_e( 'Service', 'waitcast' ); ?>" <?php echo $waitcast_invalid( $waitcast_skey . 'name' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>></td>
									<?php if ( ! $waitcast_sector ) : ?>
										<td><input class="wc-prefix" type="text" name="<?php echo esc_attr( $waitcast_sb ); ?>[prefix_general]" required maxlength="1" pattern="[A-Za-z]" value="<?php echo esc_attr( $waitcast_service['prefix_general'] ); ?>" aria-label="<?php esc_attr_e( 'Letter', 'waitcast' ); ?>" <?php echo $waitcast_invalid( $waitcast_skey . 'prefix_general' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>></td>
									<?php endif; ?>
									<td>
										<select name="<?php echo esc_attr( $waitcast_sb ); ?>[queue_id]" aria-label="<?php echo esc_attr( $waitcast_term( 'name' ) ); ?>" <?php echo $waitcast_invalid( $waitcast_skey . 'queue_id' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
											<?php foreach ( $queues as $waitcast_target ) : ?>
												<option value="<?php echo esc_attr( (string) $waitcast_target['id'] ); ?>" <?php selected( $waitcast_service['queue_id'], $waitcast_target['id'] ); ?>><?php echo esc_html( $waitcast_target['name'] ); ?></option>
											<?php endforeach; ?>
										</select>
									</td>
									<?php if ( array() !== $calendars ) : ?>
										<td>
											<select name="<?php echo esc_attr( $waitcast_sb ); ?>[booking_calendar]" aria-label="<?php esc_attr_e( 'Booking calendar', 'waitcast' ); ?>" <?php echo $waitcast_invalid( $waitcast_skey . 'booking_calendar' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
												<option value=""><?php esc_html_e( 'None', 'waitcast' ); ?></option>
												<?php foreach ( $calendars as $waitcast_link => $waitcast_label ) : ?>
													<option value="<?php echo esc_attr( $waitcast_link ); ?>" <?php selected( $waitcast_service['booking_calendar'], $waitcast_link ); ?>><?php echo esc_html( $waitcast_label ); ?></option>
												<?php endforeach; ?>
											</select>
										</td>
									<?php endif; ?>
									<td><input class="wc-order" type="number" min="0" max="<?php echo esc_attr( (string) Settings::WAIT_TARGET_MAX ); ?>" required name="<?php echo esc_attr( $waitcast_sb ); ?>[wait_target]" value="<?php echo esc_attr( $waitcast_service['wait_target'] ); ?>" aria-label="<?php esc_attr_e( 'Wait target (minutes)', 'waitcast' ); ?>" <?php echo $waitcast_invalid( $waitcast_skey . 'wait_target' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>></td>
									<td>
										<?php
										$waitcast_color  = $waitcast_service['card_color'];
										$waitcast_custom = '' !== $waitcast_color && ! in_array( $waitcast_color, Services::CARD_COLORS, true );
										?>
										<fieldset class="wc-card-color" data-wc-card-color <?php echo $waitcast_invalid( $waitcast_skey . 'card_color' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
											<legend class="screen-reader-text">
												<?php
												/* translators: %s: the service's name. */
												echo esc_html( sprintf( __( 'Card colour of %s', 'waitcast' ), $waitcast_service['name'] ) );
												?>
											</legend>
											<label class="wc-card-swatch is-card-default" title="<?php esc_attr_e( 'Panel colour (default)', 'waitcast' ); ?>">
												<input type="radio" name="<?php echo esc_attr( $waitcast_sb ); ?>[card_color]" value="" <?php checked( '', $waitcast_color ); ?>>
												<span class="wc-card-dot" aria-hidden="true"></span>
												<span class="screen-reader-text"><?php esc_html_e( 'Panel colour (default)', 'waitcast' ); ?></span>
											</label>
											<?php foreach ( Services::CARD_COLORS as $waitcast_slug => $waitcast_hex ) : ?>
												<label class="wc-card-swatch is-card-<?php echo esc_attr( $waitcast_slug ); ?>" title="<?php echo esc_attr( Services::cardColorName( $waitcast_slug ) ); ?>">
													<input type="radio" name="<?php echo esc_attr( $waitcast_sb ); ?>[card_color]" value="<?php echo esc_attr( $waitcast_hex ); ?>" <?php checked( $waitcast_hex, $waitcast_color ); ?>>
													<span class="wc-card-dot" aria-hidden="true"></span>
													<span class="screen-reader-text"><?php echo esc_html( Services::cardColorName( $waitcast_slug ) ); ?></span>
												</label>
											<?php endforeach; ?>
											<label class="wc-card-swatch is-card-custom" title="<?php esc_attr_e( 'Another colour', 'waitcast' ); ?>">
												<input type="radio" name="<?php echo esc_attr( $waitcast_sb ); ?>[card_color]" value="custom" <?php checked( $waitcast_custom ); ?>>
												<span class="screen-reader-text"><?php esc_html_e( 'Another colour', 'waitcast' ); ?></span>
												<input type="color" name="<?php echo esc_attr( $waitcast_sb ); ?>[card_color_custom]" value="<?php echo esc_attr( $waitcast_custom ? $waitcast_color : Config::ACCENT_DEFAULT ); ?>" aria-label="<?php esc_attr_e( 'Another colour', 'waitcast' ); ?>">
											</label>
											<span class="wc-card-preview" data-wc-card-preview hidden><?php echo esc_html( $waitcast_service['prefix_general'] . '001' ); ?></span>
										</fieldset>
									</td>
									<td class="wc-structure-move"><?php require dirname( __DIR__ ) . '/partials/move.php'; ?></td>
									<td><label class="wc-toggle"><input type="checkbox" name="<?php echo esc_attr( $waitcast_sb ); ?>[active]" value="1" aria-label="<?php esc_attr_e( 'On', 'waitcast' ); ?>" <?php checked( $waitcast_service['active'] ); ?>><span class="wc-toggle-track" aria-hidden="true"></span></label></td>
									<td>
										<?php
										$waitcast_remove_name    = 'delete_services[]';
										$waitcast_remove_id      = $waitcast_sid;
										$waitcast_remove_label   = __( 'Delete', 'waitcast' );
										$waitcast_remove_cascade = false;
										$waitcast_remove_checked = in_array( $waitcast_sid, $waitcast_marked( 'delete_services' ), true );
										require dirname( __DIR__ ) . '/partials/remove.php';
										?>
									</td>
								</tr>
								<?php if ( array() !== array_filter( array_keys( $errors ), static fn( string $key ): bool => str_starts_with( $key, $waitcast_skey ) ) ) : ?>
									<tr class="wc-structure-error"><td colspan="9"><?php $waitcast_reasons( $waitcast_skey ); ?></td></tr>
								<?php endif; ?>
							<?php endforeach; ?>
							<?php if ( array() === $waitcast_queue['services'] ) : ?>
								<tr class="wc-structure-none" data-wc-none-for="waitcast-services-<?php echo esc_attr( (string) $waitcast_qid ); ?>"><td colspan="9"><?php echo esc_html( $waitcast_term( 'empty' ) ); ?></td></tr>
							<?php endif; ?>
						</tbody>
						<tbody id="waitcast-services-<?php echo esc_attr( (string) $waitcast_qid ); ?>">
							<?php
							$waitcast_nqueue = array(
								'id'   => $waitcast_qid,
								'name' => $waitcast_queue['name'],
							);
							foreach ( $waitcast_added( 'service' ) as $waitcast_nkey => $waitcast_nvalues ) {
								if ( (int) ( $waitcast_nvalues['queue_id'] ?? 0 ) === $waitcast_qid ) {
									require __DIR__ . '/new-service.php';
								}
							}
							?>
						</tbody>
					</table>
				</div>
				<template id="waitcast-new-service-<?php echo esc_attr( (string) $waitcast_qid ); ?>">
					<?php
					$waitcast_nkey    = '__KEY__';
					$waitcast_nvalues = array();
					require __DIR__ . '/new-service.php';
					?>
				</template>
				<p class="wc-structure-adder">
					<button type="button" class="wc-btn wc-btn-create wc-btn-inline" data-wc-add="waitcast-new-service-<?php echo esc_attr( (string) $waitcast_qid ); ?>" data-wc-into="waitcast-services-<?php echo esc_attr( (string) $waitcast_qid ); ?>">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add a service', 'waitcast' ); ?></span>
					</button>
				</p>

				<?php if ( array() !== $queue_operators || array() !== $queue_fixed ) : ?>
					<fieldset class="wc-admin-field wc-queue-operators">
						<legend><?php echo esc_html( $waitcast_term( 'whoServes' ) ); ?></legend>
						<?php
						// Managers and administrators serve every queue: fixed on the right, never posted (#621).
						$waitcast_items  = array();
						$waitcast_chosen = array();
						foreach ( $queue_fixed as $waitcast_oid => $waitcast_operator ) {
							$waitcast_items[] = array(
								'id'     => $waitcast_oid,
								'name'   => $waitcast_operator['name'],
								'fixed'  => true,
								'badges' => array( array( 'text' => $waitcast_operator['role'] ) ),
							);
						}
						foreach ( $queue_operators as $waitcast_oid => $waitcast_operator ) {
							$waitcast_items[] = array(
								'id'     => $waitcast_oid,
								'name'   => $waitcast_operator['name'],
								'badges' => array() === $waitcast_operator['queues'] ? array(
									array(
										'text' => $waitcast_term( 'every' ),
										'only' => 'selected',
									),
								) : array(),
							);
							if ( $waitcast_serves( $waitcast_oid, $waitcast_qid ) ) {
								$waitcast_chosen[] = $waitcast_oid;
							}
						}
						$waitcast_transfer = TransferList::html(
							array(
								'name'      => 'queue_operators[' . $waitcast_qid . '][]',
								'label'     => $waitcast_term( 'whoServes' ),
								'available' => __( 'Available', 'waitcast' ),
								'selected'  => __( 'Serving', 'waitcast' ),
								'items'     => $waitcast_items,
								'chosen'    => $waitcast_chosen,
							)
						);
						echo $waitcast_transfer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- TransferList::html() escapes every value it prints.
						?>
					</fieldset>
				<?php endif; ?>

				<?php
				// Its hours and end of day (#577).
				$waitcast_qhid  = 'waitcast-queue-hours-' . $waitcast_qid;
				$waitcast_qleft = array(
					Queues::LEFTOVER_LOCATION   => sprintf(
						/* translators: %s: what the location does with leftovers, as "Marked unattended". */
						__( 'Follow the location (%s)', 'waitcast' ),
						Locations::LEFTOVER_CARRY === CallOrder::leftover( $waitcast_id ) ? __( 'Carried to the next day', 'waitcast' ) : __( 'Marked unattended', 'waitcast' )
					),
					Locations::LEFTOVER_DISCARD => __( 'Mark as unattended', 'waitcast' ),
					Locations::LEFTOVER_CARRY   => __( "Carry to the queue's next day", 'waitcast' ),
				);
				?>
				<fieldset class="wc-admin-field wc-queue-day">
					<legend><?php esc_html_e( 'Hours and end of day', 'waitcast' ); ?></legend>
					<input type="hidden" name="<?php echo esc_attr( $waitcast_base ); ?>[day_posted]" value="1">
					<label class="wc-toggle">
						<input type="checkbox" id="<?php echo esc_attr( $waitcast_qhid ); ?>" name="<?php echo esc_attr( $waitcast_base ); ?>[own_hours]" value="1" <?php checked( $waitcast_queue['own_hours'] ); ?>>
						<span class="wc-toggle-track" aria-hidden="true"></span>
						<span class="wc-toggle-label"><?php esc_html_e( 'Own hours', 'waitcast' ); ?></span>
					</label>
					<p class="description"><?php esc_html_e( "Turn it off to follow the location's hours.", 'waitcast' ); ?></p>
					<div data-wc-shown-by="<?php echo esc_attr( $waitcast_qhid ); ?>">
						<table class="wc-hours-table">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Day', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Opens', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Last issue', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Closes', 'waitcast' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $weekdays as $waitcast_day_number => $waitcast_day_name ) : ?>
									<?php
									$waitcast_hrow  = $waitcast_queue['hours'][ $waitcast_day_number ];
									$waitcast_hbase = 'queue_hours[' . $waitcast_qid . '][' . $waitcast_day_number . ']';
									$waitcast_hkey  = 'queue_hours.' . $waitcast_qid . '.' . $waitcast_day_number;
									$waitcast_herr  = $waitcast_qhid . '-' . $waitcast_day_number . '-error';
									?>
									<tr class="<?php echo isset( $errors[ $waitcast_hkey ] ) ? 'has-error' : ''; ?>">
										<th scope="row">
											<label class="wc-toggle">
												<input type="checkbox" name="<?php echo esc_attr( $waitcast_hbase ); ?>[open]" value="1" <?php checked( $waitcast_hrow['open'] ); ?>>
												<span class="wc-toggle-track" aria-hidden="true"></span>
												<span class="wc-toggle-label"><?php echo esc_html( $waitcast_day_name ); ?></span>
											</label>
										</th>
										<?php foreach ( array( 'opens', 'last_issue', 'closes' ) as $waitcast_field ) : ?>
											<td>
												<input type="time" name="<?php echo esc_attr( $waitcast_hbase . '[' . $waitcast_field . ']' ); ?>" value="<?php echo esc_attr( $waitcast_hrow[ $waitcast_field ] ); ?>" aria-label="<?php echo esc_attr( $waitcast_day_name ); ?>" <?php echo isset( $errors[ $waitcast_hkey ] ) ? 'aria-invalid="true" aria-describedby="' . esc_attr( $waitcast_herr ) . '"' : ''; ?>>
											</td>
										<?php endforeach; ?>
									</tr>
									<?php if ( isset( $errors[ $waitcast_hkey ] ) ) : ?>
										<tr class="wc-hours-error"><td colspan="4"><?php $waitcast_error( $waitcast_hkey, $waitcast_herr ); ?></td></tr>
									<?php endif; ?>
								<?php endforeach; ?>
							</tbody>
						</table>
						<p class="description"><?php esc_html_e( "Closed days and holidays stay the location's.", 'waitcast' ); ?></p>
					</div>
					<label class="wc-admin-field">
						<span><?php esc_html_e( 'Tickets left at the end of the day', 'waitcast' ); ?></span>
						<select name="<?php echo esc_attr( $waitcast_base ); ?>[leftover]" <?php echo $waitcast_invalid( $waitcast_key . 'leftover' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
							<?php foreach ( $waitcast_qleft as $waitcast_value => $waitcast_label ) : ?>
								<option value="<?php echo esc_attr( $waitcast_value ); ?>" <?php selected( $waitcast_queue['leftover'], $waitcast_value ); ?>><?php echo esc_html( $waitcast_label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label class="wc-toggle">
						<input type="checkbox" name="<?php echo esc_attr( $waitcast_base ); ?>[accept_forwarded_late]" value="1" <?php checked( $waitcast_queue['accept_forwarded_late'] ); ?>>
						<span class="wc-toggle-track" aria-hidden="true"></span>
						<span class="wc-toggle-label"><?php esc_html_e( 'Accept forwarded tickets after closing, for the next day', 'waitcast' ); ?></span>
					</label>
					<p class="description"><?php esc_html_e( "A ticket forwarded to this queue after it closed goes to the queue's next day, keeping its code and its follow page. That is the one time a ticket is carried: a ticket carried before cannot be forwarded here after closing.", 'waitcast' ); ?></p>
				</fieldset>
		</section>
	<?php endforeach; ?>
	</div>

	<div data-wc-new-queues id="waitcast-new-queues">
		<?php
		foreach ( $waitcast_added( 'queue' ) as $waitcast_nkey => $waitcast_nvalues ) {
			require __DIR__ . '/new-queue.php';
		}
		?>
	</div>
	<template id="waitcast-new-queue">
		<?php
		$waitcast_nkey    = '__KEY__';
		$waitcast_nvalues = array();
		require __DIR__ . '/new-queue.php';
		?>
	</template>
	<p class="wc-structure-adder">
		<button type="button" class="wc-btn wc-btn-create wc-btn-inline" data-wc-add="waitcast-new-queue" data-wc-into="waitcast-new-queues">
			<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php echo esc_html( $waitcast_term( 'add' ) ); ?></span>
		</button>
	</p>

	<?php
	$waitcast_numbering = (string) ( $location['numbering'] ?? Locations::NUMBERING_SINGLE );
	$waitcast_locked    = $waitcast_frozen;
	$waitcast_mode      = $waitcast_sector ? Locations::CODE_SECTOR : Locations::CODE_SERVICE;
	$waitcast_unit      = array() === $queues || '' === $queues[0]['code'] ? 'RH' : $queues[0]['code'];
	$waitcast_sample    = array() === $queues || array() === $queues[0]['services'] ? 'A' : $queues[0]['services'][0]['prefix_general'];
	?>
	<section id="waitcast-numbering" class="wc-admin-card">
		<h2>
			<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Ticket code and numbering', 'waitcast' ); ?></span>
		</h2>
		<?php if ( $waitcast_locked ) : ?>
			<div class="wc-admin-state is-warning" data-wc-numbering-lock>
				<?php echo $waitcast_icon( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<p><?php echo esc_html( PriorityTiers::lockReason( $waitcast_lock ) ); ?></p>
			</div>
		<?php endif; ?>
		<fieldset class="wc-admin-field" <?php disabled( $waitcast_locked ); ?>>
			<legend><?php esc_html_e( 'Ticket code', 'waitcast' ); ?></legend>
			<div class="wc-segmented">
				<label class="wc-segmented-option">
					<input type="radio" name="code_mode" value="<?php echo esc_attr( Locations::CODE_SECTOR ); ?>" <?php checked( $waitcast_mode, Locations::CODE_SECTOR ); ?>>
					<span class="wc-segmented-label"><?php esc_html_e( 'Per sector (recommended)', 'waitcast' ); ?></span>
				</label>
				<label class="wc-segmented-option">
					<input type="radio" name="code_mode" value="<?php echo esc_attr( Locations::CODE_SERVICE ); ?>" <?php checked( $waitcast_mode, Locations::CODE_SERVICE ); ?>>
					<span class="wc-segmented-label"><?php esc_html_e( 'Per service', 'waitcast' ); ?></span>
				</label>
			</div>
		</fieldset>
		<p class="description">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: a ticket's code as its own sector shows it, 2: the same code where several sectors meet, 3 and 4: codes of two services. */
					__( 'Per sector: each queue counts its tickets from 001 and its sector code tells them apart where several sectors meet (%1$s on its own sector\'s screens, %2$s on a reception panel or once forwarded), with no limit of letters. Per service: one letter per service opens every code (%3$s, %4$s), up to 26 services.', 'waitcast' ),
					'012',
					$waitcast_unit . ' 012',
					'A012',
					'B003'
				)
			);
			?>
		</p>
		<fieldset class="wc-admin-field" <?php disabled( $waitcast_locked ); ?>>
			<legend><?php esc_html_e( 'Ticket numbering', 'waitcast' ); ?></legend>
			<div class="wc-segmented">
				<label class="wc-segmented-option">
					<input type="radio" name="numbering" value="<?php echo esc_attr( Locations::NUMBERING_SINGLE ); ?>" <?php checked( $waitcast_numbering, Locations::NUMBERING_SINGLE ); ?>>
					<span class="wc-segmented-label"><?php esc_html_e( 'Single', 'waitcast' ); ?></span>
				</label>
				<label class="wc-segmented-option">
					<input type="radio" name="numbering" value="<?php echo esc_attr( Locations::NUMBERING_SEPARATE ); ?>" <?php checked( $waitcast_numbering, Locations::NUMBERING_SEPARATE ); ?>>
					<span class="wc-segmented-label"><?php esc_html_e( 'Separate', 'waitcast' ); ?></span>
				</label>
			</div>
		</fieldset>
		<p class="description">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1-3: codes under single numbering, 4-6: the same tickets under separate numbering. */
					__( 'Single: one count for every ticket of the day, the letters telling them apart (%1$s, %2$s, %3$s). Separate: one count for general tickets and one for priority ones (%4$s, %5$s, %6$s). Per sector, each queue keeps its own counts. Locked while a desk is open or a ticket is pending here.', 'waitcast' ),
					$waitcast_sample . '001',
					$waitcast_level . $waitcast_sample . '002',
					$waitcast_sample . '003',
					$waitcast_sample . '001',
					$waitcast_level . $waitcast_sample . '001',
					$waitcast_sample . '002'
				)
			);
			?>
		</p>
		<?php $waitcast_reasons( 'numbering' ); ?>
		<?php // Apart from the lock above: the term only renames this location's screens (#583). ?>
		<div class="wc-admin-field">
			<label for="waitcast-queue-term"><?php esc_html_e( 'What this location calls its queues', 'waitcast' ); ?></label>
			<select id="waitcast-queue-term" name="queue_term" <?php echo $waitcast_invalid( 'queue_term' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
				<?php $waitcast_term_now = QueueTerm::of( $waitcast_refused && is_string( $old['queue_term'] ?? null ) ? array( 'queue_term' => $old['queue_term'] ) : $location ); ?>
				<?php foreach ( QueueTerm::VALUES as $waitcast_term_value ) : ?>
					<option value="<?php echo esc_attr( $waitcast_term_value ); ?>" <?php selected( $waitcast_term_now, $waitcast_term_value ); ?>><?php echo esc_html( QueueTerm::text( $waitcast_term_value, 'name' ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<p class="description"><?php esc_html_e( 'Renames the queues on this location\'s screens: these tabs, its panels\' settings, its issuers and the console. Reports and the screens of every location keep Queue.', 'waitcast' ); ?></p>
			<?php $waitcast_reasons( 'queue_term' ); ?>
		</div>
	</section>
</form>
