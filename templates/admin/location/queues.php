<?php
/**
 * WaitCast → Locations → a location → Queues and services (#46).
 *
 * Included by templates/admin/location.php, which defines `$queues`, `$calendars`,
 * `$location`, `$waitcast_id`, `$waitcast_icon`, `$errors` and `$old`. One form saves
 * every queue and service; the delete buttons name forms of their own,
 * printed after it, because a form cannot hold another.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\LocationsPage;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Config;
use WaitCast\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array<string, mixed> $location
 * @var list<array{id: int, name: string, priority_order: string, priority_ratio: string, return_position: string, return_after: string, services: list<array{id: int, name: string, queue_id: int, prefix_general: string, prefix_priority: string, active: bool, booking_calendar: string, wait_target: string, card_color: string}>}> $queues
 * @var array<string, string> $calendars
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
$waitcast_orders  = array(
	Queues::ORDER_ALWAYS => __( 'Priority first, always', 'waitcast' ),
	Queues::ORDER_RATIO  => __( 'One priority after a number of general calls', 'waitcast' ),
);
// Where a returned ticket enters, asked only while the location returns them (#346).
$waitcast_returns = WaitCast\Model\Locations::ABSENT_RETURN === ( $location['absent_mode'] ?? '' );
$waitcast_places  = array(
	Queues::RETURN_NEXT   => __( 'Next', 'waitcast' ),
	Queues::RETURN_SECOND => __( 'Second', 'waitcast' ),
	Queues::RETURN_AFTER  => __( 'After a number of calls', 'waitcast' ),
	Queues::RETURN_END    => __( 'End of the queue', 'waitcast' ),
);
$waitcast_adding  = is_string( $old['waitcast_action'] ?? null ) ? $old['waitcast_action'] : '';
$waitcast_new     = static fn( string $action, string $field, string $fallback = '' ): string => $action === $waitcast_adding && is_scalar( $old[ $field ] ?? null ) ? (string) $old[ $field ] : $fallback;
?>
<p class="wc-order-status" data-wc-order-status role="status" aria-live="polite"></p>
<form id="waitcast-location-queues" class="wc-structure" method="post" action="<?php echo esc_url( $waitcast_url ); ?>" data-wc-order="queues" data-wc-order-location="<?php echo esc_attr( (string) $waitcast_id ); ?>">
	<?php wp_nonce_field( LocationsPage::NONCE ); ?>
	<input type="hidden" name="waitcast_action" value="save_queues">
	<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">

	<?php if ( array() === $queues ) : ?>
		<p class="wc-admin-card"><?php esc_html_e( 'This location has no queue. Add one below; a service waits in a queue.', 'waitcast' ); ?></p>
	<?php endif; ?>
	<?php if ( array() !== $queues ) : ?>
		<p class="description">
			<?php
			/* translators: %d: the global wait target, in minutes. */
			echo esc_html( sprintf( __( 'A service\'s wait target is how many minutes a ticket may wait for its call and count as within target in the reports; 0 follows the target in Settings, now %d minutes.', 'waitcast' ), Settings::waitTarget() ) );
			?>
		</p>
		<?php if ( $waitcast_returns ) : ?>
			<p class="description"><?php esc_html_e( 'Returned ticket enters: Next is called before every other waiting ticket, like a forwarded one; Second, after one call; After a number of calls, after the calls set beside it; End of the queue, behind everyone waiting at that moment. Among returned tickets due at the same point, the first returned is called first.', 'waitcast' ); ?></p>
		<?php endif; ?>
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
					<span><?php esc_html_e( 'Priority tickets', 'waitcast' ); ?></span>
					<select name="<?php echo esc_attr( $waitcast_base ); ?>[priority_order]" <?php echo $waitcast_invalid( $waitcast_key . 'priority_order' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
						<?php foreach ( $waitcast_orders as $waitcast_value => $waitcast_text ) : ?>
							<option value="<?php echo esc_attr( $waitcast_value ); ?>" <?php selected( $waitcast_queue['priority_order'], $waitcast_value ); ?>><?php echo esc_html( $waitcast_text ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<span><?php esc_html_e( 'General calls between priorities', 'waitcast' ); ?></span>
					<input type="number" min="1" max="20" required name="<?php echo esc_attr( $waitcast_base ); ?>[priority_ratio]" value="<?php echo esc_attr( $waitcast_queue['priority_ratio'] ); ?>" <?php echo $waitcast_invalid( $waitcast_key . 'priority_ratio' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
				</label>
				<?php if ( $waitcast_returns ) : ?>
				<label>
					<span><?php esc_html_e( 'Returned ticket enters', 'waitcast' ); ?></span>
					<select name="<?php echo esc_attr( $waitcast_base ); ?>[return_position]" <?php echo $waitcast_invalid( $waitcast_key . 'return_position' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
						<?php foreach ( $waitcast_places as $waitcast_value => $waitcast_text ) : ?>
							<option value="<?php echo esc_attr( $waitcast_value ); ?>" <?php selected( $waitcast_queue['return_position'], $waitcast_value ); ?>><?php echo esc_html( $waitcast_text ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<span><?php esc_html_e( 'Calls before a returned ticket', 'waitcast' ); ?></span>
					<input type="number" min="1" max="20" required name="<?php echo esc_attr( $waitcast_base ); ?>[return_after]" value="<?php echo esc_attr( $waitcast_queue['return_after'] ); ?>" <?php echo $waitcast_invalid( $waitcast_key . 'return_after' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
				</label>
				<?php endif; ?>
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
								<th scope="col"><?php esc_html_e( 'General prefix', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Priority prefix', 'waitcast' ); ?></th>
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
									<td><input class="wc-prefix" type="text" name="<?php echo esc_attr( $waitcast_sb ); ?>[prefix_general]" required maxlength="3" value="<?php echo esc_attr( $waitcast_service['prefix_general'] ); ?>" aria-label="<?php esc_attr_e( 'General prefix', 'waitcast' ); ?>" <?php echo $waitcast_invalid( $waitcast_skey . 'prefix_general' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>></td>
									<td><input class="wc-prefix" type="text" name="<?php echo esc_attr( $waitcast_sb ); ?>[prefix_priority]" required maxlength="3" value="<?php echo esc_attr( $waitcast_service['prefix_priority'] ); ?>" aria-label="<?php esc_attr_e( 'Priority prefix', 'waitcast' ); ?>" <?php echo $waitcast_invalid( $waitcast_skey . 'prefix_priority' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>></td>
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
									<tr class="wc-structure-error"><td colspan="10"><?php $waitcast_reasons( $waitcast_skey ); ?></td></tr>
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
			<p class="description"><?php esc_html_e( 'What a person chooses on the issuer. Its tickets are numbered by prefix: A001 for general, P001 for priority.', 'waitcast' ); ?></p>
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
					<span><?php esc_html_e( 'General prefix', 'waitcast' ); ?></span>
					<input class="wc-prefix" type="text" name="prefix_general" required maxlength="3" value="<?php echo esc_attr( $waitcast_new( 'add_service', 'prefix_general', 'A' ) ); ?>" <?php echo $waitcast_invalid( 'new_service.prefix_general' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
				</label>
				<label>
					<span><?php esc_html_e( 'Priority prefix', 'waitcast' ); ?></span>
					<input class="wc-prefix" type="text" name="prefix_priority" required maxlength="3" value="<?php echo esc_attr( $waitcast_new( 'add_service', 'prefix_priority', 'P' ) ); ?>" <?php echo $waitcast_invalid( 'new_service.prefix_priority' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
				</label>
				<button type="submit" class="wc-btn wc-btn-create">
					<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Add service', 'waitcast' ); ?></span>
				</button>
			</div>
			<?php $waitcast_reasons( 'new_service.' ); ?>
		</form>
	<?php endif; ?>
</div>
