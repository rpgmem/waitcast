<?php
/**
 * WaitCast → Locations → a location → Desks and operators (#46, #564).
 *
 * Included by templates/admin/location.php, which defines `$desks`,
 * `$queues`, `$services`, `$operators`, `$queue_notices`, `$waitcast_id`, `$waitcast_icon`,
 * `$errors` and `$old`. One form, saved by the side column's Save changes (#575),
 * holds every desk, the desks added in the list, the desks marked for
 * deletion and who works at the location; who serves each queue is on the
 * Queues and services tab.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\LocationsPage;
use WaitCast\Console\OperatorLocations;
use WaitCast\Model\Desks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var list<array{id: int, label: string, serves: string, service_id: int, queues: list<int>, held_by: string, pause: array{name: string, label: string, since: int}|null}> $desks
 * @var list<array{id: int, name: string}> $queues
 * @var array<int, string> $services
 * @var list<array{id: int, name: string, here: bool, elsewhere: bool, works: string, queues: list<int>, unlimited: bool}> $operators
 * @var list<string> $queue_notices
 * @var int $waitcast_id
 * @var Closure(string): string $waitcast_icon
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 */
$waitcast_url     = LocationsPage::url( $waitcast_id, LocationsPage::TAB_DESKS );
$waitcast_invalid = static fn( string $key ): string => isset( $errors[ $key ] ) ? 'aria-invalid="true"' : '';
$waitcast_reasons = static function ( string $prefix ) use ( $errors ): void {
	foreach ( $errors as $key => $reason ) {
		if ( str_starts_with( $key, $prefix ) ) {
			echo '<p class="wc-field-error">' . esc_html( $reason ) . '</p>';
		}
	}
};
$waitcast_serves  = array(
	Desks::SERVES_ALL      => __( 'Every ticket', 'waitcast' ),
	Desks::SERVES_PRIORITY => __( 'Priority tickets only', 'waitcast' ),
	Desks::SERVES_SERVICE  => __( 'One service only', 'waitcast' ),
	Desks::SERVES_PREFER   => __( 'Every service, one first', 'waitcast' ),
);
$waitcast_refused = 'save_desks' === ( $old['waitcast_action'] ?? '' );
$waitcast_marked  = $waitcast_refused && is_array( $old['delete_desks'] ?? null ) ? array_map( 'intval', $old['delete_desks'] ) : array();
// What a refused save added: only the desks that were refused come back, the others were created.
$waitcast_added = array();
foreach ( $waitcast_refused && is_array( $old['new_desks'] ?? null ) ? $old['new_desks'] : array() as $waitcast_nkey => $waitcast_nvalues ) {
	if ( is_array( $waitcast_nvalues ) && isset( $errors[ 'new_desk.' . $waitcast_nkey . '.label' ] ) ) {
		$waitcast_added[ (string) $waitcast_nkey ] = $waitcast_nvalues;
	}
}
?>
<p class="wc-order-status" data-wc-order-status role="status" aria-live="polite"></p>
<form id="waitcast-location-desks" class="wc-structure" method="post" action="<?php echo esc_url( $waitcast_url ); ?>">
	<?php wp_nonce_field( LocationsPage::NONCE ); ?>
	<input type="hidden" name="waitcast_action" value="save_desks">
	<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">

	<section class="wc-admin-card" aria-labelledby="waitcast-desks-title">
		<h2 id="waitcast-desks-title">
			<?php echo $waitcast_icon( 'user-call' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Desks', 'waitcast' ); ?></span>
		</h2>
		<p class="description"><?php esc_html_e( 'An operator chooses a desk on the console and holds it until the end of the day. With no queue ticked, a desk calls from every queue of the location.', 'waitcast' ); ?></p>
		<p class="description"><?php esc_html_e( 'Every service, one first: the desk serves every ticket and takes the chosen service first, through the Desk\'s service block of the location\'s call order; the other desks call that service in the normal order.', 'waitcast' ); ?></p>
			<div class="wc-structure-scroll">
				<table class="wc-structure-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Desk', 'waitcast' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Serves', 'waitcast' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Calls from', 'waitcast' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Order', 'waitcast' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Today', 'waitcast' ); ?></th>
							<td></td>
						</tr>
					</thead>
					<tbody data-wc-order="desks" data-wc-order-location="<?php echo esc_attr( (string) $waitcast_id ); ?>">
						<?php foreach ( $desks as $waitcast_desk ) : ?>
							<?php
							$waitcast_did  = $waitcast_desk['id'];
							$waitcast_base = 'desks[' . $waitcast_did . ']';
							$waitcast_key  = 'desk.' . $waitcast_did . '.';
							?>
							<tr data-wc-removable data-wc-order-item="<?php echo esc_attr( (string) $waitcast_did ); ?>"<?php echo in_array( $waitcast_did, $waitcast_marked, true ) ? ' class="is-removing"' : ''; ?>>
								<td><input type="text" name="<?php echo esc_attr( $waitcast_base ); ?>[label]" required maxlength="50" value="<?php echo esc_attr( $waitcast_desk['label'] ); ?>" aria-label="<?php esc_attr_e( 'Desk', 'waitcast' ); ?>" <?php echo $waitcast_invalid( $waitcast_key . 'label' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>></td>
								<td class="wc-desk-serves">
									<select name="<?php echo esc_attr( $waitcast_base ); ?>[serves]" aria-label="<?php esc_attr_e( 'Serves', 'waitcast' ); ?>" <?php echo $waitcast_invalid( $waitcast_key . 'serves' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
										<?php foreach ( $waitcast_serves as $waitcast_value => $waitcast_text ) : ?>
											<option value="<?php echo esc_attr( $waitcast_value ); ?>" <?php selected( $waitcast_desk['serves'], $waitcast_value ); ?>><?php echo esc_html( $waitcast_text ); ?></option>
										<?php endforeach; ?>
									</select>
									<select name="<?php echo esc_attr( $waitcast_base ); ?>[service_id]" aria-label="<?php esc_attr_e( 'The service: the only one, or the one first', 'waitcast' ); ?>" <?php echo $waitcast_invalid( $waitcast_key . 'service_id' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
										<option value=""><?php esc_html_e( '— the service —', 'waitcast' ); ?></option>
										<?php foreach ( $services as $waitcast_sid => $waitcast_sname ) : ?>
											<option value="<?php echo esc_attr( (string) $waitcast_sid ); ?>" <?php selected( $waitcast_desk['service_id'], $waitcast_sid ); ?>><?php echo esc_html( $waitcast_sname ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
								<td>
									<fieldset class="wc-desk-queues">
										<legend class="screen-reader-text"><?php esc_html_e( 'Calls from', 'waitcast' ); ?></legend>
										<?php foreach ( $queues as $waitcast_queue ) : ?>
											<label>
												<input type="checkbox" name="<?php echo esc_attr( $waitcast_base ); ?>[queues][]" value="<?php echo esc_attr( (string) $waitcast_queue['id'] ); ?>" <?php checked( in_array( $waitcast_queue['id'], $waitcast_desk['queues'], true ) ); ?>>
												<?php echo esc_html( $waitcast_queue['name'] ); ?>
											</label>
										<?php endforeach; ?>
									</fieldset>
								</td>
								<td class="wc-structure-move"><?php require dirname( __DIR__ ) . '/partials/move.php'; ?></td>
								<td>
									<?php
									echo esc_html(
										'' === $waitcast_desk['held_by']
											? __( 'Free', 'waitcast' )
											/* translators: %s: the operator's display name. */
											: sprintf( __( 'Held by %s', 'waitcast' ), $waitcast_desk['held_by'] )
									);
									?>
									<?php if ( null !== $waitcast_desk['pause'] ) : ?>
										<br>
										<small>
											<?php
											/* translators: 1: the operator's display name, 2: the pause's reason, 3: a time of day. */
											echo esc_html( sprintf( __( '%1$s on a pause: %2$s, since %3$s', 'waitcast' ), $waitcast_desk['pause']['name'], $waitcast_desk['pause']['label'], wp_date( (string) get_option( 'time_format' ), $waitcast_desk['pause']['since'] ) ) );
											?>
										</small>
									<?php endif; ?>
								</td>
								<td>
									<?php
									$waitcast_remove_name    = 'delete_desks[]';
									$waitcast_remove_id      = $waitcast_did;
									$waitcast_remove_label   = __( 'Delete', 'waitcast' );
									$waitcast_remove_cascade = false;
									$waitcast_remove_checked = in_array( $waitcast_did, $waitcast_marked, true );
									require dirname( __DIR__ ) . '/partials/remove.php';
									?>
								</td>
							</tr>
							<?php if ( array() !== array_filter( array_keys( $errors ), static fn( string $key ): bool => str_starts_with( $key, $waitcast_key ) ) ) : ?>
								<tr class="wc-structure-error"><td colspan="6"><?php $waitcast_reasons( $waitcast_key ); ?></td></tr>
							<?php endif; ?>
						<?php endforeach; ?>
						<?php if ( array() === $desks ) : ?>
							<tr class="wc-structure-none" data-wc-none-for="waitcast-desk-rows"><td colspan="6"><?php esc_html_e( 'No desk yet. Add one so an operator can call tickets.', 'waitcast' ); ?></td></tr>
						<?php endif; ?>
					</tbody>
					<tbody id="waitcast-desk-rows">
						<?php
						foreach ( $waitcast_added as $waitcast_nkey => $waitcast_nvalues ) {
							require __DIR__ . '/new-desk.php';
						}
						?>
					</tbody>
				</table>
			</div>
		<template id="waitcast-new-desk">
			<?php
			$waitcast_nkey    = '__KEY__';
			$waitcast_nvalues = array();
			require __DIR__ . '/new-desk.php';
			?>
		</template>
		<p class="wc-structure-adder">
			<button type="button" class="wc-btn wc-btn-create wc-btn-inline" data-wc-add="waitcast-new-desk" data-wc-into="waitcast-desk-rows">
				<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Add a desk', 'waitcast' ); ?></span>
			</button>
		</p>
	</section>

	<section class="wc-admin-card">
	<h2>
		<?php echo $waitcast_icon( 'users' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Operators of this location', 'waitcast' ); ?></span>
	</h2>
	<p class="description"><?php esc_html_e( 'A ticked operator chooses only among the desks of the locations they are ticked at. An operator ticked at no location may choose a desk at any location.', 'waitcast' ); ?></p>
	<p class="description">
		<?php esc_html_e( 'Which queues each operator serves is set on each queue, on the Queues and services tab.', 'waitcast' ); ?>
		<a href="<?php echo esc_url( LocationsPage::url( $waitcast_id, LocationsPage::TAB_QUEUES ) ); ?>"><?php esc_html_e( 'Open Queues and services', 'waitcast' ); ?></a>
	</p>
	<?php if ( array() !== $queue_notices ) : ?>
		<div class="wc-admin-state is-warning" data-wc-queue-notice>
			<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<div>
				<p class="wc-admin-state-title"><?php esc_html_e( 'Some queues are thinly covered', 'waitcast' ); ?></p>
				<?php foreach ( $queue_notices as $waitcast_notice ) : ?>
					<p><?php echo esc_html( $waitcast_notice ); ?></p>
				<?php endforeach; ?>
			</div>
		</div>
	<?php endif; ?>
	<?php if ( array() === $operators ) : ?>
		<p class="wc-structure-empty"><?php esc_html_e( 'No account may call tickets yet. Give the WaitCast - Operator role to the people who work at the desks.', 'waitcast' ); ?></p>
	<?php else : ?>
		<?php
		$waitcast_works = array(
			OperatorLocations::WORKS_HERE      => __( 'Works here', 'waitcast' ),
			OperatorLocations::WORKS_ELSEWHERE => __( 'Works at another location', 'waitcast' ),
			OperatorLocations::WORKS_ANYWHERE  => __( 'No location set: may serve at any location', 'waitcast' ),
		);
		?>
		<input type="hidden" name="operators_posted" value="1">
		<div class="wc-structure-scroll">
			<table class="wc-structure-table wc-operators">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Operator', 'waitcast' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Where they may serve', 'waitcast' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $operators as $waitcast_operator ) : ?>
						<?php $waitcast_oid = $waitcast_operator['id']; ?>
						<tr data-wc-operator="<?php echo esc_attr( (string) $waitcast_oid ); ?>">
							<td>
								<label>
									<input type="checkbox" name="operators[]" value="<?php echo esc_attr( (string) $waitcast_oid ); ?>" <?php checked( $waitcast_operator['here'] ); ?>>
									<span><?php echo esc_html( $waitcast_operator['name'] ); ?></span>
								</label>
							</td>
							<td data-wc-works="<?php echo esc_attr( $waitcast_operator['works'] ); ?>">
								<?php echo esc_html( $waitcast_works[ $waitcast_operator['works'] ] ?? '' ); ?>
								<?php if ( $waitcast_operator['here'] && $waitcast_operator['elsewhere'] ) : ?>
									<small><?php esc_html_e( 'also at other locations', 'waitcast' ); ?></small>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	<?php endif; ?>
	</section>
</form>
