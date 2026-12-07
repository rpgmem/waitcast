<?php
/**
 * WaitCast → Locations: the list.
 *
 * Printed by Admin\LocationsPage::render(), which hands it `$locations` (the
 * summaries), `$notice` (a redirect's message), `$errors` (field => reason of
 * a refused form) and `$old` (what that form posted).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\LocationsPage;
use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var list<array{id: int, name: string, active: bool, days: int, services: int, desks: int, closures: int}> $locations
 * @var string $notice
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 */
$waitcast_icon = static fn( string $name ): string => Icons::svg( $name );
$waitcast_name = 'add_location' === ( $old['waitcast_action'] ?? '' ) && is_string( $old['name'] ?? null ) ? $old['name'] : '';
?>
<div class="wc-section wc-locations">
	<h2 class="wc-admin-title wc-section-title">
		<?php echo $waitcast_icon( 'building' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Locations', 'waitcast' ); ?></span>
	</h2>

	<?php require __DIR__ . '/partials/notices.php'; ?>

	<div class="wc-admin-layout">
		<div class="wc-admin-main">
			<section class="wc-admin-card" aria-labelledby="waitcast-locations-title">
				<h2 id="waitcast-locations-title">
					<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'All locations', 'waitcast' ); ?></span>
				</h2>
				<?php if ( array() === $locations ) : ?>
					<p><?php esc_html_e( 'There is no location yet. A location has its own hours, queues, services, desks and screens; add the first one beside this list.', 'waitcast' ); ?></p>
				<?php else : ?>
					<table class="widefat striped wc-locations-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Location', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'State', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Opening hours', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Services', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Desks', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Closed days ahead', 'waitcast' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $locations as $waitcast_row ) : ?>
								<tr>
									<td><a class="row-title" href="<?php echo esc_url( LocationsPage::url( $waitcast_row['id'] ) ); ?>"><?php echo esc_html( $waitcast_row['name'] ); ?></a></td>
									<td><?php echo esc_html( $waitcast_row['active'] ? __( 'Active', 'waitcast' ) : __( 'Off', 'waitcast' ) ); ?></td>
									<td>
										<?php
										echo esc_html(
											0 === $waitcast_row['days']
												? __( 'No hours set: issues at any time', 'waitcast' )
												/* translators: %d: how many weekdays the location opens. */
												: sprintf( _n( 'Open %d day a week', 'Open %d days a week', $waitcast_row['days'], 'waitcast' ), $waitcast_row['days'] )
										);
										?>
									</td>
									<td><?php echo esc_html( number_format_i18n( $waitcast_row['services'] ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $waitcast_row['desks'] ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $waitcast_row['closures'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>
		</div>

		<aside class="wc-admin-side">
			<form class="wc-admin-card" method="post" action="<?php echo esc_url( LocationsPage::url() ); ?>">
				<?php wp_nonce_field( LocationsPage::NONCE ); ?>
				<input type="hidden" name="waitcast_action" value="add_location">
				<h2>
					<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Add a location', 'waitcast' ); ?></span>
				</h2>
				<div class="wc-admin-field">
					<label for="waitcast-location-new"><?php esc_html_e( 'Name', 'waitcast' ); ?></label>
					<input id="waitcast-location-new" class="regular-text" type="text" name="name" required maxlength="100" value="<?php echo esc_attr( $waitcast_name ); ?>" <?php echo isset( $errors['name'] ) ? 'aria-invalid="true" aria-describedby="waitcast-location-new-error"' : ''; ?>>
					<?php if ( isset( $errors['name'] ) ) : ?>
						<p id="waitcast-location-new-error" class="wc-field-error"><?php echo esc_html( $errors['name'] ); ?></p>
					<?php endif; ?>
				</div>
				<p class="description"><?php esc_html_e( 'It starts with one queue for every service, as most receptions need.', 'waitcast' ); ?></p>
				<div class="wc-admin-actions">
					<button type="submit" class="wc-btn wc-btn-create">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add location', 'waitcast' ); ?></span>
					</button>
				</div>
			</form>
		</aside>
	</div>
</div>
