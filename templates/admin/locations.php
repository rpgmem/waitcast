<?php
/**
 * WaitCast → Locations: the list.
 *
 * Printed by Admin\LocationsPage::render(), which hands it `$locations` (the
 * summaries), `$holidays` (the holidays ahead and their source), `$notice`
 * (a redirect's message), `$errors` (field => reason of a refused form) and
 * `$old` (what that form posted) and `$preview` (what an imported file would
 * create, #742, or null).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\LocationHours;
use WaitCast\Admin\LocationTransfer;
use WaitCast\Admin\ReportsPage;
use WaitCast\Model\Holidays;
use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var list<array{id: int, name: string, active: bool, days: int, services: int, desks: int, closures: int}> $locations
 * @var array{list: list<array{day: string, kind: string, label: string}>, ffc: bool, ffc_url: string} $holidays
 * @var string $notice
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 * @var array{token: string, name: string, counts: array{queues: int, services: int, desks: int, hours: int, closures: int, content: int}, calendars: array<string, string>, notes: list<string>}|null $preview
 */
$waitcast_icon = static fn( string $name ): string => Icons::svg( $name );
$waitcast_name = 'add_location' === ( $old['waitcast_action'] ?? '' ) && is_string( $old['name'] ?? null ) ? $old['name'] : '';
$waitcast_hold = 'add_holiday' === ( $old['waitcast_action'] ?? '' );
$waitcast_hday = $waitcast_hold && is_string( $old['day'] ?? null ) ? $old['day'] : '';
$waitcast_hkey = $waitcast_hold && is_string( $old['kind'] ?? null ) ? $old['kind'] : Holidays::KIND_HOLIDAY;
$waitcast_hlab = $waitcast_hold && is_string( $old['label'] ?? null ) ? $old['label'] : '';
$waitcast_herr = static function ( string $key, string $id ) use ( $errors ): void {
	if ( isset( $errors[ 'holiday.' . $key ] ) ) {
		printf( '<p id="%1$s" class="wc-field-error">%2$s</p>', esc_attr( $id ), esc_html( $errors[ 'holiday.' . $key ] ) );
	}
};
$waitcast_hinv = static function ( string $key, string $id ) use ( $errors ): string {
	return isset( $errors[ 'holiday.' . $key ] ) ? 'aria-invalid="true" aria-describedby="' . esc_attr( $id ) . '"' : '';
};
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
								<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Export', 'waitcast' ); ?></span></th>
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
									<td>
										<form method="post" action="<?php echo esc_url( LocationsPage::url() ); ?>">
											<?php wp_nonce_field( LocationsPage::NONCE ); ?>
											<input type="hidden" name="waitcast_action" value="<?php echo esc_attr( LocationTransfer::EXPORT ); ?>">
											<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_row['id'] ); ?>">
											<button type="submit" class="wc-btn wc-btn-neutral wc-btn-inline">
												<?php echo $waitcast_icon( 'download' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
												<span>
													<?php
													/* translators: %s: the location's name, read by screen readers only. */
													echo esc_html__( 'Export', 'waitcast' ) . '<span class="screen-reader-text"> ' . esc_html( sprintf( __( '%s as a file', 'waitcast' ), $waitcast_row['name'] ) ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both parts escaped here.
													?>
												</span>
											</button>
										</form>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-holidays-title">
				<h2 id="waitcast-holidays-title">
					<?php echo $waitcast_icon( 'flag' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Holidays', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'Days every location is closed, beside each location\'s own closed days. A holiday and an optional holiday both close the queue; the kind only names the day.', 'waitcast' ); ?></p>
				<?php if ( $holidays['ffc'] ) : ?>
					<div class="wc-admin-state is-info wc-holidays-ffc">
						<?php echo $waitcast_icon( 'info' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<div>
							<p class="wc-admin-state-title"><?php esc_html_e( 'Kept in Free Form Certificate', 'waitcast' ); ?></p>
							<p><?php esc_html_e( 'Free Form Certificate is active and already keeps a list of global holidays for its calendars, so WaitCast follows that list instead of keeping a second one. Edit it in Free Form Certificate under Scheduling → Settings → General. WaitCast\'s own list is kept and applies again if Free Form Certificate is deactivated.', 'waitcast' ); ?></p>
							<p><a href="<?php echo esc_url( $holidays['ffc_url'] ); ?>"><?php esc_html_e( 'Open the holidays in Free Form Certificate', 'waitcast' ); ?></a></p>
						</div>
					</div>
				<?php endif; ?>
				<?php if ( array() === $holidays['list'] ) : ?>
					<p class="wc-closures-empty"><?php esc_html_e( 'No holiday ahead.', 'waitcast' ); ?></p>
				<?php else : ?>
					<ul class="wc-closures wc-holidays">
						<?php foreach ( $holidays['list'] as $waitcast_holiday ) : ?>
							<li>
								<span class="wc-closures-day"><?php echo esc_html( ReportsPage::day( $waitcast_holiday['day'] ) ); ?></span>
								<span class="wc-holiday-kind is-<?php echo esc_attr( $waitcast_holiday['kind'] ); ?>"><?php echo esc_html( LocationHours::holidayKind( $waitcast_holiday['kind'] ) ); ?></span>
								<span class="wc-closures-label"><?php echo esc_html( $waitcast_holiday['label'] ); ?></span>
								<?php if ( ! $holidays['ffc'] ) : ?>
									<form method="post" action="<?php echo esc_url( LocationsPage::url() ); ?>">
										<?php wp_nonce_field( LocationsPage::NONCE ); ?>
										<input type="hidden" name="waitcast_action" value="delete_holiday">
										<input type="hidden" name="day" value="<?php echo esc_attr( $waitcast_holiday['day'] ); ?>">
										<button type="submit" class="wc-btn wc-btn-caution">
											<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
											<span><?php esc_html_e( 'Remove', 'waitcast' ); ?></span>
										</button>
									</form>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( ! $holidays['ffc'] ) : ?>
					<form class="wc-closures-add" method="post" action="<?php echo esc_url( LocationsPage::url() ); ?>">
						<?php wp_nonce_field( LocationsPage::NONCE ); ?>
						<input type="hidden" name="waitcast_action" value="add_holiday">
						<label>
							<span><?php esc_html_e( 'Date', 'waitcast' ); ?></span>
							<input type="date" name="day" required value="<?php echo esc_attr( $waitcast_hday ); ?>" <?php echo $waitcast_hinv( 'day', 'waitcast-holiday-day-error' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributes escaped where built. ?>>
						</label>
						<label>
							<span><?php esc_html_e( 'Kind', 'waitcast' ); ?></span>
							<select name="kind" <?php echo $waitcast_hinv( 'kind', 'waitcast-holiday-kind-error' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributes escaped where built. ?>>
								<?php foreach ( Holidays::KINDS as $waitcast_kind ) : ?>
									<option value="<?php echo esc_attr( $waitcast_kind ); ?>" <?php selected( $waitcast_hkey, $waitcast_kind ); ?>><?php echo esc_html( LocationHours::holidayKind( $waitcast_kind ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label>
							<span><?php esc_html_e( 'Name (optional)', 'waitcast' ); ?></span>
							<input type="text" name="label" maxlength="100" value="<?php echo esc_attr( $waitcast_hlab ); ?>" <?php echo $waitcast_hinv( 'label', 'waitcast-holiday-label-error' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributes escaped where built. ?>>
						</label>
						<button type="submit" class="wc-btn wc-btn-create">
							<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Add holiday', 'waitcast' ); ?></span>
						</button>
					</form>
					<?php $waitcast_herr( 'day', 'waitcast-holiday-day-error' ); ?>
					<?php $waitcast_herr( 'kind', 'waitcast-holiday-kind-error' ); ?>
					<?php $waitcast_herr( 'label', 'waitcast-holiday-label-error' ); ?>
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

			<?php if ( null !== $preview ) : ?>
				<form class="wc-admin-card" method="post" action="<?php echo esc_url( LocationsPage::url() ); ?>">
					<?php wp_nonce_field( LocationsPage::NONCE ); ?>
					<input type="hidden" name="waitcast_action" value="<?php echo esc_attr( LocationTransfer::CREATE ); ?>">
					<input type="hidden" name="token" value="<?php echo esc_attr( $preview['token'] ); ?>">
					<h2>
						<?php echo $waitcast_icon( 'file-check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Create from the file', 'waitcast' ); ?></span>
					</h2>
					<?php if ( isset( $errors['import'] ) ) : ?>
						<p class="wc-field-error" role="alert"><?php echo esc_html( $errors['import'] ); ?></p>
					<?php endif; ?>
					<p><?php esc_html_e( 'Creates one location with:', 'waitcast' ); ?></p>
					<ul class="wc-import-counts">
						<?php
						$waitcast_counts = array(
							__( 'Queues', 'waitcast' )   => $preview['counts']['queues'],
							__( 'Services', 'waitcast' ) => $preview['counts']['services'],
							__( 'Desks', 'waitcast' )    => $preview['counts']['desks'],
							__( 'Opening-hour lines', 'waitcast' ) => $preview['counts']['hours'],
							__( 'Closed days ahead', 'waitcast' ) => $preview['counts']['closures'],
							__( 'Panel content items', 'waitcast' ) => $preview['counts']['content'],
						);
						foreach ( $waitcast_counts as $waitcast_label => $waitcast_count ) :
							?>
							<li><?php echo esc_html( $waitcast_label . ': ' . number_format_i18n( $waitcast_count ) ); ?></li>
						<?php endforeach; ?>
					</ul>
					<p class="description"><?php esc_html_e( 'It starts with no devices. Nothing is written until you create it.', 'waitcast' ); ?></p>
					<?php if ( array() !== $preview['calendars'] ) : ?>
						<p><?php esc_html_e( 'These services were linked to a booking calendar. The link is left unset; choose the calendar again under Queues:', 'waitcast' ); ?></p>
						<ul class="wc-import-calendars">
							<?php foreach ( $preview['calendars'] as $waitcast_service => $waitcast_calendar ) : ?>
								<li><?php echo esc_html( $waitcast_service . ' — ' . $waitcast_calendar ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<?php if ( array() !== $preview['notes'] ) : ?>
						<p><?php esc_html_e( 'Panel content that will not come as it was:', 'waitcast' ); ?></p>
						<ul class="wc-import-notes">
							<?php foreach ( $preview['notes'] as $waitcast_note ) : ?>
								<li><?php echo esc_html( $waitcast_note ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<div class="wc-admin-field">
						<label for="waitcast-import-name"><?php esc_html_e( 'Name of the new location', 'waitcast' ); ?></label>
						<input id="waitcast-import-name" class="regular-text" type="text" name="name" required maxlength="100" value="<?php echo esc_attr( $preview['name'] ); ?>">
					</div>
					<div class="wc-admin-actions">
						<button type="submit" class="wc-btn wc-btn-create">
							<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Create location', 'waitcast' ); ?></span>
						</button>
						<a class="wc-btn wc-btn-neutral" href="<?php echo esc_url( LocationsPage::url() ); ?>">
							<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span>
						</a>
					</div>
				</form>
			<?php else : ?>
				<form class="wc-admin-card" method="post" enctype="multipart/form-data" action="<?php echo esc_url( LocationsPage::url() ); ?>">
					<?php wp_nonce_field( LocationsPage::NONCE ); ?>
					<input type="hidden" name="waitcast_action" value="<?php echo esc_attr( LocationTransfer::PREVIEW ); ?>">
					<h2>
						<?php echo $waitcast_icon( 'upload' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Import a location', 'waitcast' ); ?></span>
					</h2>
					<div class="wc-admin-field">
						<label for="waitcast-import-file"><?php esc_html_e( 'Location file', 'waitcast' ); ?></label>
						<input id="waitcast-import-file" type="file" name="<?php echo esc_attr( LocationTransfer::FIELD ); ?>" accept=".json,application/json" required <?php echo isset( $errors['import'] ) ? 'aria-invalid="true" aria-describedby="waitcast-import-error"' : ''; ?>>
						<?php if ( isset( $errors['import'] ) ) : ?>
							<p id="waitcast-import-error" class="wc-field-error"><?php echo esc_html( $errors['import'] ); ?></p>
						<?php endif; ?>
					</div>
					<p class="description"><?php esc_html_e( 'A file exported from this list, here or on another site. It always creates a new location, shown to you before anything is written.', 'waitcast' ); ?></p>
					<div class="wc-admin-actions">
						<button type="submit" class="wc-btn wc-btn-neutral">
							<?php echo $waitcast_icon( 'upload' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Read the file', 'waitcast' ); ?></span>
						</button>
					</div>
				</form>
			<?php endif; ?>
		</aside>
	</div>
</div>
