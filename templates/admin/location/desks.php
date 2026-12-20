<?php
/**
 * WaitCast → Locations → a location → Desks and operators (#46, #564).
 *
 * Included by templates/admin/location.php, which defines `$desks`,
 * `$queues`, `$desk_block` (whether the call order has the Desk's
 * service block, #581), `$operators`, `$queue_notices`, `$waitcast_id`, `$waitcast_icon`,
 * `$errors` and `$old`. One form, saved by the side column's Save changes (#575),
 * holds every desk, the desks added in the list, the desks marked for
 * deletion and who works at the location; who serves each queue is on the
 * Queues and services tab.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\TransferList;
use WaitCast\Console\OperatorLocations;
use WaitCast\Model\Desks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var list<array{id: int, label: string, modes: array<int, string>, first: int, queues: list<int>, held_by: string, pause: array{name: string, label: string, since: int}|null}> $desks
 * @var list<array{id: int, name: string, services: list<array{id: int, name: string}>}> $queues
 * @var bool $desk_block
 * @var list<array{id: int, name: string, here: bool, elsewhere: bool, works: string, queues: list<int>, unlimited: bool}> $operators
 * @var list<string> $queue_notices
 * @var int $waitcast_id
 * @var Closure(string): string $waitcast_icon
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 * @var Closure(string): string $waitcast_term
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
$waitcast_modes   = array(
	Desks::MODE_NONE     => __( 'Not served', 'waitcast' ),
	Desks::MODE_ALL      => __( 'All', 'waitcast' ),
	Desks::MODE_PRIORITY => __( 'Priority only', 'waitcast' ),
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
		<p class="description"><?php esc_html_e( 'Each service of the desk\'s queues is served in full, for priority tickets only, or not at all. First takes one service ahead of the others through the Desk\'s service block of the location\'s call order, never a general ticket ahead of a priority one. A service added later is served in full.', 'waitcast' ); ?></p>
		<div class="wc-desk-list" data-wc-order="desks" data-wc-order-location="<?php echo esc_attr( (string) $waitcast_id ); ?>" data-wc-desk-block="<?php echo $desk_block ? '1' : '0'; ?>">
			<?php foreach ( $desks as $waitcast_desk ) : ?>
				<?php
				$waitcast_did  = $waitcast_desk['id'];
				$waitcast_base = 'desks[' . $waitcast_did . ']';
				$waitcast_key  = 'desk.' . $waitcast_did . '.';
				$waitcast_open = array() === $waitcast_desk['queues'] ? array_column( $queues, 'id' ) : $waitcast_desk['queues'];
				?>
				<article class="wc-desk-card<?php echo in_array( $waitcast_did, $waitcast_marked, true ) ? ' is-removing' : ''; ?>" data-wc-removable data-wc-desk data-wc-order-item="<?php echo esc_attr( (string) $waitcast_did ); ?>">
					<div class="wc-desk-head">
						<input type="text" name="<?php echo esc_attr( $waitcast_base ); ?>[label]" required maxlength="50" value="<?php echo esc_attr( $waitcast_desk['label'] ); ?>" aria-label="<?php esc_attr_e( 'Desk', 'waitcast' ); ?>" <?php echo $waitcast_invalid( $waitcast_key . 'label' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>>
						<p class="wc-desk-today">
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
						</p>
						<div class="wc-structure-move"><?php require dirname( __DIR__ ) . '/partials/move.php'; ?></div>
						<div class="wc-desk-remove">
							<?php
							$waitcast_remove_name    = 'delete_desks[]';
							$waitcast_remove_id      = $waitcast_did;
							$waitcast_remove_label   = __( 'Delete', 'waitcast' );
							$waitcast_remove_cascade = false;
							$waitcast_remove_checked = in_array( $waitcast_did, $waitcast_marked, true );
							require dirname( __DIR__ ) . '/partials/remove.php';
							?>
						</div>
					</div>
					<fieldset class="wc-desk-queues">
						<legend><?php esc_html_e( 'Calls from', 'waitcast' ); ?></legend>
						<?php foreach ( $queues as $waitcast_queue ) : ?>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $waitcast_base ); ?>[queues][]" value="<?php echo esc_attr( (string) $waitcast_queue['id'] ); ?>" data-wc-desk-queue-box <?php checked( in_array( $waitcast_queue['id'], $waitcast_desk['queues'], true ) ); ?>>
								<?php echo esc_html( $waitcast_queue['name'] ); ?>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<div class="wc-structure-scroll">
						<table class="wc-desk-services">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Service', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Not served', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'All', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Priority only', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'First', 'waitcast' ); ?></th>
								</tr>
							</thead>
							<?php foreach ( $queues as $waitcast_queue ) : ?>
								<?php
								if ( array() === $waitcast_queue['services'] ) {
									continue;
								}
								?>
								<tbody data-wc-desk-queue="<?php echo esc_attr( (string) $waitcast_queue['id'] ); ?>"<?php echo in_array( $waitcast_queue['id'], $waitcast_open, true ) ? '' : ' hidden'; ?>>
									<tr class="wc-desk-queue-row"><th scope="rowgroup" colspan="5"><?php echo esc_html( $waitcast_queue['name'] ); ?></th></tr>
									<?php foreach ( $waitcast_queue['services'] as $waitcast_service ) : ?>
										<?php
										$waitcast_sid  = $waitcast_service['id'];
										$waitcast_mode = $waitcast_desk['modes'][ $waitcast_sid ] ?? Desks::MODE_ALL;
										?>
										<tr data-wc-desk-service="<?php echo esc_attr( (string) $waitcast_sid ); ?>">
											<th scope="row"><?php echo esc_html( $waitcast_service['name'] ); ?></th>
											<?php foreach ( $waitcast_modes as $waitcast_value => $waitcast_text ) : ?>
												<td><input type="radio" name="<?php echo esc_attr( $waitcast_base . '[modes][' . $waitcast_sid . ']' ); ?>" value="<?php echo esc_attr( $waitcast_value ); ?>" data-wc-desk-mode <?php checked( $waitcast_mode, $waitcast_value ); ?> aria-label="<?php echo esc_attr( $waitcast_service['name'] . ': ' . $waitcast_text ); ?>"></td>
											<?php endforeach; ?>
											<td><input type="radio" name="<?php echo esc_attr( $waitcast_base ); ?>[first]" value="<?php echo esc_attr( (string) $waitcast_sid ); ?>" data-wc-desk-first <?php checked( $waitcast_desk['first'], $waitcast_sid ); ?> <?php disabled( Desks::MODE_NONE, $waitcast_mode ); ?> aria-label="<?php /* translators: %s: a service's name. */ echo esc_attr( sprintf( __( 'First: %s', 'waitcast' ), $waitcast_service['name'] ) ); ?>"></td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							<?php endforeach; ?>
							<tbody>
								<tr class="wc-desk-no-first">
									<td colspan="4"><?php esc_html_e( 'No first', 'waitcast' ); ?></td>
									<td><input type="radio" name="<?php echo esc_attr( $waitcast_base ); ?>[first]" value="0" data-wc-desk-first <?php checked( 0, $waitcast_desk['first'] ); ?> aria-label="<?php esc_attr_e( 'No first', 'waitcast' ); ?>"></td>
								</tr>
							</tbody>
						</table>
					</div>
					<p class="wc-field-error" data-wc-desk-none hidden><?php esc_html_e( 'The desk must serve at least one service.', 'waitcast' ); ?></p>
					<div class="wc-admin-state is-warning" data-wc-desk-block-warning<?php echo $desk_block || 0 === $waitcast_desk['first'] ? ' hidden' : ''; ?>>
						<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<p>
							<?php esc_html_e( 'The call order of this location has no Desk\'s service block, so First changes nothing.', 'waitcast' ); ?>
							<a href="<?php echo esc_url( LocationsPage::url( $waitcast_id, LocationsPage::TAB_CALL ) ); ?>"><?php esc_html_e( 'Adjust the call order', 'waitcast' ); ?></a>
						</p>
					</div>
					<?php $waitcast_reasons( $waitcast_key ); ?>
				</article>
			<?php endforeach; ?>
			<?php if ( array() === $desks ) : ?>
				<p class="wc-structure-none" data-wc-none-for="waitcast-desk-rows"><?php esc_html_e( 'No desk yet. Add one so an operator can call tickets.', 'waitcast' ); ?></p>
			<?php endif; ?>
		</div>
		<div id="waitcast-desk-rows" class="wc-desk-list">
			<?php
			foreach ( $waitcast_added as $waitcast_nkey => $waitcast_nvalues ) {
				require __DIR__ . '/new-desk.php';
			}
			?>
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
	<p class="description"><?php esc_html_e( 'An operator under Work here chooses only among the desks of the locations they work at. An operator set at no location may choose a desk at any location. Move a name with the arrows, a double click or Enter.', 'waitcast' ); ?></p>
	<p class="description">
		<?php esc_html_e( 'Which queues each operator serves is set on each queue, on the Queues and services tab.', 'waitcast' ); ?>
		<a href="<?php echo esc_url( LocationsPage::url( $waitcast_id, LocationsPage::TAB_QUEUES ) ); ?>"><?php echo esc_html( $waitcast_term( 'open' ) ); ?></a>
	</p>
	<?php if ( array() !== $queue_notices ) : ?>
		<div class="wc-admin-state is-warning" data-wc-queue-notice>
			<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<div>
				<p class="wc-admin-state-title"><?php echo esc_html( $waitcast_term( 'thin' ) ); ?></p>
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
		// Where each operator stands, shown beside the name (#621): a badge that only says where someone works elsewhere shows on the left only.
		$waitcast_items = array();
		foreach ( $operators as $waitcast_operator ) {
			$waitcast_badges = array();
			$waitcast_role   = LocationsPage::roleBadge( $waitcast_operator['id'] );
			if ( '' !== $waitcast_role ) {
				$waitcast_badges[] = array( 'text' => $waitcast_role );
			}
			if ( OperatorLocations::WORKS_ELSEWHERE === $waitcast_operator['works'] ) {
				$waitcast_badges[] = array(
					'text' => __( 'At another location', 'waitcast' ),
					'only' => 'available',
				);
			} elseif ( OperatorLocations::WORKS_ANYWHERE === $waitcast_operator['works'] ) {
				$waitcast_badges[] = array(
					'text' => __( 'No location set', 'waitcast' ),
					'only' => 'available',
				);
			} elseif ( $waitcast_operator['elsewhere'] ) {
				$waitcast_badges[] = array( 'text' => __( 'Also at other locations', 'waitcast' ) );
			}
			$waitcast_items[] = array(
				'id'     => $waitcast_operator['id'],
				'name'   => $waitcast_operator['name'],
				'badges' => $waitcast_badges,
			);
		}
		?>
		<input type="hidden" name="operators_posted" value="1">
		<?php
		$waitcast_transfer = TransferList::html(
			array(
				'name'      => 'operators[]',
				'label'     => __( 'Operators of this location', 'waitcast' ),
				'available' => __( 'Available', 'waitcast' ),
				'selected'  => __( 'Work here', 'waitcast' ),
				'items'     => $waitcast_items,
				'chosen'    => array_values(
					array_map(
						static fn( array $operator ): int => $operator['id'],
						array_filter( $operators, static fn( array $operator ): bool => $operator['here'] )
					)
				),
			)
		);
		echo $waitcast_transfer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- TransferList::html() escapes every value it prints.
		?>
	<?php endif; ?>
	</section>
</form>
