<?php
/**
 * WaitCast → Locations → a location → Queues and services (#46).
 *
 * Included by templates/admin/location.php, which defines `$queues`, `$calendars`, `$calendar_notices`,
 * `$location`, `$waitcast_id`, `$waitcast_icon`, `$errors` and `$old`. One form saves
 * every queue and service; the delete buttons name forms of their own,
 * printed after it, because a form cannot hold another.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\LocationsPage;
use WaitCast\Model\Services;
use WaitCast\Model\Locations;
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
 * @var int $waitcast_id
 * @var Closure(string): string $waitcast_icon
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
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
$waitcast_adding  = is_string( $old['waitcast_action'] ?? null ) ? $old['waitcast_action'] : '';
$waitcast_new     = static fn( string $action, string $field, string $fallback = '' ): string => $action === $waitcast_adding && is_scalar( $old[ $field ] ?? null ) ? (string) $old[ $field ] : $fallback;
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
<form id="waitcast-location-queues" class="wc-structure" method="post" action="<?php echo esc_url( $waitcast_url ); ?>" data-wc-order="queues" data-wc-order-location="<?php echo esc_attr( (string) $waitcast_id ); ?>">
	<?php wp_nonce_field( LocationsPage::NONCE ); ?>
	<input type="hidden" name="waitcast_action" value="save_queues">
	<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">

	<?php if ( array() === $queues ) : ?>
		<p class="wc-admin-card"><?php esc_html_e( 'This location has no queue. Add one below; a service waits in a queue.', 'waitcast' ); ?></p>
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
	<?php endif; ?>

	<?php foreach ( $queues as $waitcast_queue ) : ?>
		<?php
		$waitcast_qid  = $waitcast_queue['id'];
		$waitcast_base = 'queues[' . $waitcast_qid . ']';
		$waitcast_key  = 'queue.' . $waitcast_qid . '.';
		?>
		<section class="wc-admin-card wc-queue" data-wc-order-item="<?php echo esc_attr( (string) $waitcast_qid ); ?>" aria-labelledby="waitcast-queue-<?php echo esc_attr( (string) $waitcast_qid ); ?>">
			<h2 id="waitcast-queue-<?php echo esc_attr( (string) $waitcast_qid ); ?>">
				<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span>
					<?php
					/* translators: %s: the queue's name. */
					echo esc_html( sprintf( __( 'Queue: %s', 'waitcast' ), $waitcast_queue['name'] ) );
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
				<span class="wc-structure-move" role="group" aria-label="<?php esc_attr_e( 'Order', 'waitcast' ); ?>">
					<?php require dirname( __DIR__ ) . '/partials/move.php'; ?>
				</span>
				<button type="submit" class="wc-btn wc-btn-danger" form="waitcast-delete-queue-<?php echo esc_attr( (string) $waitcast_qid ); ?>">
					<?php echo $waitcast_icon( 'trash' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Delete queue', 'waitcast' ); ?></span>
				</button>
			</div>
			<?php $waitcast_reasons( $waitcast_key ); ?>

			<?php if ( array() === $waitcast_queue['services'] ) : ?>
				<p class="wc-structure-empty"><?php esc_html_e( 'No service waits in this queue yet.', 'waitcast' ); ?></p>
			<?php else : ?>
				<div class="wc-structure-scroll">
					<table class="wc-structure-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Service', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Letter', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Queue', 'waitcast' ); ?></th>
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
								<tr data-wc-order-item="<?php echo esc_attr( (string) $waitcast_sid ); ?>">
									<td><input type="text" name="<?php echo esc_attr( $waitcast_sb ); ?>[name]" required maxlength="100" value="<?php echo esc_attr( $waitcast_service['name'] ); ?>" aria-label="<?php esc_attr_e( 'Service', 'waitcast' ); ?>" <?php echo $waitcast_invalid( $waitcast_skey . 'name' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>></td>
									<td><input class="wc-prefix" type="text" name="<?php echo esc_attr( $waitcast_sb ); ?>[prefix_general]" required maxlength="1" pattern="[A-Za-z]" value="<?php echo esc_attr( $waitcast_service['prefix_general'] ); ?>" aria-label="<?php esc_attr_e( 'Letter', 'waitcast' ); ?>" <?php echo $waitcast_invalid( $waitcast_skey . 'prefix_general' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>></td>
									<td>
										<select name="<?php echo esc_attr( $waitcast_sb ); ?>[queue_id]" aria-label="<?php esc_attr_e( 'Queue', 'waitcast' ); ?>" <?php echo $waitcast_invalid( $waitcast_skey . 'queue_id' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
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
										<button type="submit" class="wc-btn wc-btn-caution" form="waitcast-delete-service-<?php echo esc_attr( (string) $waitcast_sid ); ?>">
											<?php echo $waitcast_icon( 'trash' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
											<span><?php esc_html_e( 'Delete', 'waitcast' ); ?></span>
										</button>
									</td>
								</tr>
								<?php if ( array() !== array_filter( array_keys( $errors ), static fn( string $key ): bool => str_starts_with( $key, $waitcast_skey ) ) ) : ?>
									<tr class="wc-structure-error"><td colspan="9"><?php $waitcast_reasons( $waitcast_skey ); ?></td></tr>
								<?php endif; ?>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
	<?php endforeach; ?>
</form>

<?php foreach ( $queues as $waitcast_queue ) : ?>
	<form id="waitcast-delete-queue-<?php echo esc_attr( (string) $waitcast_queue['id'] ); ?>" class="wc-hidden-form" method="post" action="<?php echo esc_url( $waitcast_url ); ?>">
		<?php wp_nonce_field( LocationsPage::NONCE, '_wpnonce', false ); ?>
		<input type="hidden" name="waitcast_action" value="delete_queue">
		<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
		<input type="hidden" name="queue" value="<?php echo esc_attr( (string) $waitcast_queue['id'] ); ?>">
	</form>
	<?php foreach ( $waitcast_queue['services'] as $waitcast_service ) : ?>
		<form id="waitcast-delete-service-<?php echo esc_attr( (string) $waitcast_service['id'] ); ?>" class="wc-hidden-form" method="post" action="<?php echo esc_url( $waitcast_url ); ?>">
			<?php wp_nonce_field( LocationsPage::NONCE, '_wpnonce', false ); ?>
			<input type="hidden" name="waitcast_action" value="delete_service">
			<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
			<input type="hidden" name="service" value="<?php echo esc_attr( (string) $waitcast_service['id'] ); ?>">
		</form>
	<?php endforeach; ?>
<?php endforeach; ?>

<div class="wc-structure-add">
	<form class="wc-admin-card" method="post" action="<?php echo esc_url( $waitcast_url ); ?>">
		<?php wp_nonce_field( LocationsPage::NONCE, '_wpnonce', false ); ?>
		<input type="hidden" name="waitcast_action" value="add_queue">
		<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
		<h2>
			<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Add a queue', 'waitcast' ); ?></span>
		</h2>
		<p class="description"><?php esc_html_e( 'A queue is a line of its own: a desk calls from the queues it serves. Most receptions need one.', 'waitcast' ); ?></p>
		<div class="wc-structure-fields">
			<label>
				<span><?php esc_html_e( 'Name', 'waitcast' ); ?></span>
				<input type="text" name="name" required maxlength="100" value="<?php echo esc_attr( $waitcast_new( 'add_queue', 'name' ) ); ?>" <?php echo $waitcast_invalid( 'new_queue.name' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
			</label>
			<button type="submit" class="wc-btn wc-btn-create">
				<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Add queue', 'waitcast' ); ?></span>
			</button>
		</div>
		<?php $waitcast_reasons( 'new_queue.' ); ?>
	</form>

	<?php if ( array() !== $queues ) : ?>
		<form class="wc-admin-card" method="post" action="<?php echo esc_url( $waitcast_url ); ?>">
			<?php wp_nonce_field( LocationsPage::NONCE, '_wpnonce', false ); ?>
			<input type="hidden" name="waitcast_action" value="add_service">
			<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
			<h2>
				<?php echo $waitcast_icon( 'tag' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Add a service', 'waitcast' ); ?></span>
			</h2>
			<p class="description">
				<?php
				/* translators: 1: a general code, 2: a priority code, 3: where the levels' letters are set. */
				echo esc_html( sprintf( __( 'What a person chooses on the issuer. Its letter, one from A to Z, opens its tickets\' codes: %1$s general, %2$s priority, the priority level\'s letter first. The levels are in %3$s.', 'waitcast' ), 'A001', $waitcast_level . 'A001', __( 'Settings → Priorities and order', 'waitcast' ) ) );
				?>
			</p>
			<div class="wc-structure-fields">
				<label>
					<span><?php esc_html_e( 'Name', 'waitcast' ); ?></span>
					<input type="text" name="name" required maxlength="100" value="<?php echo esc_attr( $waitcast_new( 'add_service', 'name' ) ); ?>" <?php echo $waitcast_invalid( 'new_service.name' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
				</label>
				<label>
					<span><?php esc_html_e( 'Queue', 'waitcast' ); ?></span>
					<select name="queue_id" <?php echo $waitcast_invalid( 'new_service.queue_id' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
						<?php foreach ( $queues as $waitcast_target ) : ?>
							<option value="<?php echo esc_attr( (string) $waitcast_target['id'] ); ?>" <?php selected( $waitcast_new( 'add_service', 'queue_id' ), (string) $waitcast_target['id'] ); ?>><?php echo esc_html( $waitcast_target['name'] ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<span><?php esc_html_e( 'Letter', 'waitcast' ); ?></span>
					<input class="wc-prefix" type="text" name="prefix_general" required maxlength="1" pattern="[A-Za-z]" value="<?php echo esc_attr( $waitcast_new( 'add_service', 'prefix_general', Services::freeLetter( $waitcast_id ) ) ); ?>" <?php echo $waitcast_invalid( 'new_service.prefix_general' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
				</label>
				<button type="submit" class="wc-btn wc-btn-create">
					<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Add service', 'waitcast' ); ?></span>
				</button>
			</div>
			<?php $waitcast_reasons( 'new_service.' ); ?>
		</form>
	<?php endif; ?>

	<?php
	$waitcast_numbering = (string) ( $location['numbering'] ?? Locations::NUMBERING_SINGLE );
	$waitcast_locked    = $waitcast_frozen;
	$waitcast_mode      = $waitcast_sector ? Locations::CODE_SECTOR : Locations::CODE_SERVICE;
	$waitcast_unit      = array() === $queues || '' === $queues[0]['code'] ? 'RH' : $queues[0]['code'];
	$waitcast_sample    = array() === $queues || array() === $queues[0]['services'] ? 'A' : $queues[0]['services'][0]['prefix_general'];
	?>
	<form id="waitcast-numbering" class="wc-admin-card" method="post" action="<?php echo esc_url( $waitcast_url ); ?>">
		<?php wp_nonce_field( LocationsPage::NONCE, '_wpnonce', false ); ?>
		<input type="hidden" name="waitcast_action" value="save_numbering">
		<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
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
		<div class="wc-admin-actions">
			<button type="submit" class="wc-btn wc-btn-primary" <?php disabled( $waitcast_locked ); ?>>
				<?php echo $waitcast_icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Save code and numbering', 'waitcast' ); ?></span>
			</button>
		</div>
	</form>
</div>
