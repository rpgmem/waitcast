<?php
/**
 * WaitCast → Devices → Sync groups (#651).
 *
 * Printed by Admin\SyncGroupsPage::render(), which hands it `$groups` (the
 * table's rows), `$panels` (every active panel with its group), `$locations`
 * (id => name), `$values` (the side card's form), `$modes` (value => label),
 * `$notice` and `$errors`.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\Menu;
use WaitCast\Admin\SyncGroupsPage;
use WaitCast\Icons;
use WaitCast\Model\SyncGroups;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var list<array{id: int, label: string, location: string, location_id: int, mode: string, members: list<string>}> $groups
 * @var list<array{id: int, label: string, location_id: int, group: int, group_label: string}> $panels
 * @var array<int, string> $locations
 * @var array{id: int, label: string, location: int, mode: string, panels: list<int>} $values
 * @var array<string, string> $modes
 * @var string $notice
 * @var array<string, string> $errors
 */
$waitcast_icon    = static fn( string $name ): string => Icons::svg( $name );
$waitcast_invalid = static fn( string $key ): string => isset( $errors[ $key ] ) ? 'aria-invalid="true" aria-describedby="waitcast-sync-' . $key . '-error"' : '';
$waitcast_reason  = static function ( string $key ) use ( $errors ): void {
	if ( isset( $errors[ $key ] ) ) {
		echo '<p id="waitcast-sync-' . esc_attr( $key ) . '-error" class="wc-field-error">' . esc_html( $errors[ $key ] ) . '</p>';
	}
};
?>
<div class="wc-section wc-sync-groups">
	<h2 class="wc-admin-title wc-section-title">
		<?php echo $waitcast_icon( 'monitor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Devices', 'waitcast' ); ?></span>
	</h2>
	<?php
	$waitcast_tab_of = Menu::SYNC_GROUPS;
	require __DIR__ . '/partials/section-tabs.php';
	?>

	<?php require __DIR__ . '/partials/notices.php'; ?>

	<div class="wc-admin-layout">
		<div class="wc-admin-main">
			<section class="wc-admin-card" aria-labelledby="waitcast-sync-title">
				<h2 id="waitcast-sync-title">
					<?php echo $waitcast_icon( 'sync' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Sync groups', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'Panels of one location that play their screen list together. Same item: every panel shows the same item at the same moment, and only the first plays a video\'s sound. Spread: each panel shows a different part of the same list.', 'waitcast' ); ?></p>
				<?php if ( array() === $groups ) : ?>
					<p><?php esc_html_e( 'No sync group yet. Every panel plays its own list on its own timer.', 'waitcast' ); ?></p>
				<?php else : ?>
					<div class="wc-structure-scroll">
						<table class="widefat striped wc-sync-table">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Group', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Location', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Mode', 'waitcast' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Panels', 'waitcast' ); ?></th>
									<td></td>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $groups as $waitcast_group ) : ?>
									<tr>
										<td><strong><?php echo esc_html( $waitcast_group['label'] ); ?></strong></td>
										<td><?php echo esc_html( $waitcast_group['location'] ); ?></td>
										<td><span class="wc-sync-pill"><?php echo esc_html( $modes[ $waitcast_group['mode'] ] ?? $waitcast_group['mode'] ); ?></span></td>
										<td>
											<?php if ( array() === $waitcast_group['members'] ) : ?>
												—
											<?php else : ?>
												<ol class="wc-sync-members">
													<?php foreach ( $waitcast_group['members'] as $waitcast_index => $waitcast_member ) : ?>
														<li>
															<?php echo esc_html( $waitcast_member ); ?>
															<?php if ( 0 === $waitcast_index && SyncGroups::MODE_SYNC === $waitcast_group['mode'] && count( $waitcast_group['members'] ) > 1 ) : ?>
																<small><?php esc_html_e( '(sound)', 'waitcast' ); ?></small>
															<?php endif; ?>
														</li>
													<?php endforeach; ?>
												</ol>
											<?php endif; ?>
											<?php if ( count( $waitcast_group['members'] ) < 2 ) : ?>
												<p class="wc-sync-alone"><?php esc_html_e( 'With fewer than two panels the group does not sync: each panel plays alone.', 'waitcast' ); ?></p>
											<?php endif; ?>
										</td>
										<td><div class="wc-device-actions">
											<a class="wc-btn wc-btn-neutral" href="<?php echo esc_url( SyncGroupsPage::url( array( 'group' => $waitcast_group['id'] ) ) ); ?>">
												<?php echo $waitcast_icon( 'edit' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
												<span><?php esc_html_e( 'Edit', 'waitcast' ); ?></span>
											</a>
											<form method="post" action="<?php echo esc_url( SyncGroupsPage::url() ); ?>">
												<?php wp_nonce_field( SyncGroupsPage::NONCE, '_wpnonce', false ); ?>
												<input type="hidden" name="waitcast_action" value="delete">
												<input type="hidden" name="group" value="<?php echo esc_attr( (string) $waitcast_group['id'] ); ?>">
												<button type="submit" class="wc-btn wc-btn-danger">
													<?php echo $waitcast_icon( 'trash' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
													<span><?php esc_html_e( 'Delete', 'waitcast' ); ?></span>
												</button>
											</form>
										</div></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</section>
		</div>

		<aside class="wc-admin-side">
			<form class="wc-admin-card" method="post" action="<?php echo esc_url( SyncGroupsPage::url( $values['id'] > 0 ? array( 'group' => $values['id'] ) : array() ) ); ?>" data-wc-sync-form>
				<?php wp_nonce_field( SyncGroupsPage::NONCE ); ?>
				<input type="hidden" name="waitcast_action" value="save">
				<input type="hidden" name="group" value="<?php echo esc_attr( (string) $values['id'] ); ?>">
				<h2>
					<?php echo $waitcast_icon( $values['id'] > 0 ? 'edit' : 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php echo esc_html( $values['id'] > 0 ? __( 'Edit group', 'waitcast' ) : __( 'New group', 'waitcast' ) ); ?></span>
				</h2>
				<?php if ( array() === $locations ) : ?>
					<p><?php esc_html_e( 'Add a location first: a group belongs to one.', 'waitcast' ); ?></p>
				<?php else : ?>
					<div class="wc-admin-field">
						<label for="waitcast-sync-label"><?php esc_html_e( 'Name', 'waitcast' ); ?></label>
						<input id="waitcast-sync-label" class="regular-text" type="text" name="label" required maxlength="50" placeholder="<?php esc_attr_e( 'Hall', 'waitcast' ); ?>" value="<?php echo esc_attr( $values['label'] ); ?>" <?php echo $waitcast_invalid( 'label' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<?php $waitcast_reason( 'label' ); ?>
					</div>
					<div class="wc-admin-field">
						<label for="waitcast-sync-location"><?php esc_html_e( 'Location', 'waitcast' ); ?></label>
						<select id="waitcast-sync-location" name="location" required data-wc-sync-location <?php echo $waitcast_invalid( 'location' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
							<?php foreach ( $locations as $waitcast_id => $waitcast_name ) : ?>
								<option value="<?php echo esc_attr( (string) $waitcast_id ); ?>" <?php selected( $values['location'], $waitcast_id ); ?>><?php echo esc_html( $waitcast_name ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php $waitcast_reason( 'location' ); ?>
					</div>
					<fieldset class="wc-admin-field">
						<legend><?php esc_html_e( 'Mode', 'waitcast' ); ?></legend>
						<div class="wc-segmented">
							<?php foreach ( $modes as $waitcast_value => $waitcast_label ) : ?>
								<label class="wc-segmented-option">
									<input type="radio" name="mode" value="<?php echo esc_attr( $waitcast_value ); ?>" <?php checked( $values['mode'], $waitcast_value ); ?>>
									<span class="wc-segmented-label"><?php echo esc_html( $waitcast_label ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
						<?php $waitcast_reason( 'mode' ); ?>
					</fieldset>
					<fieldset class="wc-admin-field">
						<legend><?php esc_html_e( 'Panels of this location', 'waitcast' ); ?></legend>
						<ul class="wc-sync-panels">
							<?php foreach ( $panels as $waitcast_panel ) : ?>
								<?php $waitcast_taken = $waitcast_panel['group'] > 0 && $waitcast_panel['group'] !== $values['id']; ?>
								<li data-wc-sync-panel="<?php echo esc_attr( (string) $waitcast_panel['location_id'] ); ?>" <?php echo $waitcast_panel['location_id'] !== $values['location'] ? 'hidden' : ''; ?>>
									<label>
										<input type="checkbox" name="panels[]" value="<?php echo esc_attr( (string) $waitcast_panel['id'] ); ?>" <?php checked( in_array( $waitcast_panel['id'], $values['panels'], true ) ); ?> <?php disabled( $waitcast_taken ); ?>>
										<span><?php echo esc_html( $waitcast_panel['label'] ); ?></span>
										<?php if ( $waitcast_taken ) : ?>
											<small>
												<?php
												/* translators: %s: a sync group's name. */
												echo esc_html( sprintf( __( '— in group %s', 'waitcast' ), $waitcast_panel['group_label'] ) );
												?>
											</small>
										<?php endif; ?>
									</label>
								</li>
							<?php endforeach; ?>
						</ul>
						<p class="wc-sync-none" data-wc-sync-none hidden><?php esc_html_e( 'This location has no active panel.', 'waitcast' ); ?></p>
						<?php $waitcast_reason( 'panels' ); ?>
						<p class="description"><?php esc_html_e( 'A panel is in one group only. The panels count their place in the order they were paired; in Same item the first plays the sound.', 'waitcast' ); ?></p>
					</fieldset>
					<div class="wc-admin-actions">
						<?php if ( $values['id'] > 0 ) : ?>
							<a class="wc-btn wc-btn-neutral" href="<?php echo esc_url( SyncGroupsPage::url() ); ?>">
								<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span>
							</a>
						<?php endif; ?>
						<button type="submit" class="wc-btn wc-btn-primary">
							<?php echo $waitcast_icon( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Save group', 'waitcast' ); ?></span>
						</button>
					</div>
				<?php endif; ?>
			</form>
		</aside>
	</div>
</div>
