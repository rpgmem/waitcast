<?php
/**
 * WaitCast → Locations: one location, its parts as tabs at the top (#125).
 *
 * Printed by Admin\LocationsPage::render(), which hands it `$location`, the
 * open `$tab`, `$weekdays` (in the site's week order), `$hours` (each
 * weekday as the form shows it), `$closures` (from today on), `$now`
 * (issuing, next opening), `$queues` (each with its services), `$desks`,
 * `$services` (id => name), `$calendars` (the booking calendars a service
 * may link to), `$call_order` (on the General tab, the location's call order
 * as {@see WaitCast\Admin\CallOrderPage::locationView()} gives it, #367),
 * `$notice`, `$errors` and `$old`. The queues and desks tabs are partials
 * under `location/`, and the call order's editor is the one Settings → Call
 * order prints.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\ReportsPage;
use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array<string, mixed> $location
 * @var string $tab
 * @var array<int, string> $weekdays
 * @var array<int, array{open: bool, opens: string, last_issue: string, closes: string}> $hours
 * @var list<array{id: int, day: string, label: string}> $closures
 * @var array{issuing: bool, next: int|null} $now
 * @var list<array<string, mixed>> $queues
 * @var list<array<string, mixed>> $desks
 * @var list<array{id: int, name: string, here: bool, elsewhere: bool, works: string, queues: list<int>, unlimited: bool}> $operators
 * @var list<string> $queue_notices
 * @var array<int, string> $services
 * @var array<string, string> $calendars
 * @var list<string> $calendar_notices
 * @var array{inherit: bool, own: bool, order: array{priority: string, ratio: int, blocks: list<array{id: string, enabled: bool, position?: string, nth?: int, max_returns?: int, window?: int, caller?: string, leftover?: string}>}, general: array{priority: string, ratio: int, blocks: list<array{id: string, enabled: bool}>}, warnings: array<string, string>, notes: array<string, list<string>>, rule_note: string, summary: string, strip: list<string>}|null $call_order
 * @var string $notice
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 */
$waitcast_icon   = static fn( string $name ): string => Icons::svg( $name );
$waitcast_id     = (int) $location['id'];
$waitcast_action = is_string( $old['waitcast_action'] ?? null ) ? $old['waitcast_action'] : '';
$waitcast_name   = 'save_general' === $waitcast_action && is_string( $old['name'] ?? null ) ? $old['name'] : (string) $location['name'];
$waitcast_active = 'save_general' === $waitcast_action ? ! empty( $old['active'] ) : (bool) $location['active'];
// The day turnover (#348), shown as `H:i`.
$waitcast_turnover = 'save_general' === $waitcast_action && is_string( $old['day_turnover'] ?? null ) ? $old['day_turnover'] : substr( (string) ( $location['day_turnover'] ?? WaitCast\Model\LocationDay::MIDNIGHT ), 0, 5 );
$waitcast_geo      = array();
foreach ( array( 'place', 'latitude', 'longitude' ) as $waitcast_key ) {
	$waitcast_geo[ $waitcast_key ] = 'save_general' === $waitcast_action && is_string( $old[ $waitcast_key ] ?? null ) ? $old[ $waitcast_key ] : (string) ( $location[ $waitcast_key ] ?? '' );
}
// Whether operators may mark absent (#346, #365), what was posted when a save was refused.
$waitcast_marking = 'save_general' === $waitcast_action && is_string( $old['absent_marking'] ?? null ) ? '1' === $old['absent_marking'] : ! empty( $location['absent_marking'] );
// Whole names in the console's Absent tab (#510), what was posted when a save was refused.
$waitcast_full_names = 'save_general' === $waitcast_action && is_string( $old['absent_full_names'] ?? null ) ? '1' === $old['absent_full_names'] : ! empty( $location['absent_full_names'] );
// Closing the day from the console (#349), what was posted when a save was refused.
$waitcast_close = array();
foreach ( array( 'close_by_operators', 'close_desk_rule' ) as $waitcast_key ) {
	$waitcast_close[ $waitcast_key ] = 'save_general' === $waitcast_action && is_string( $old[ $waitcast_key ] ?? null ) ? $old[ $waitcast_key ] : (string) ( $location[ $waitcast_key ] ?? '' );
}
$waitcast_close_rules = array(
	WaitCast\Model\Locations::CLOSE_LAST => __( 'Only from the last open desk', 'waitcast' ),
	WaitCast\Model\Locations::CLOSE_ANY  => __( 'From any desk', 'waitcast' ),
);
$waitcast_day         = 'add_closure' === $waitcast_action && is_string( $old['day'] ?? null ) ? $old['day'] : '';
$waitcast_label       = 'add_closure' === $waitcast_action && is_string( $old['label'] ?? null ) ? $old['label'] : '';
$waitcast_tabs        = array(
	LocationsPage::TAB_GENERAL => array( 'settings', __( 'General', 'waitcast' ) ),
	LocationsPage::TAB_HOURS   => array( 'clock', __( 'Hours and holidays', 'waitcast' ) ),
	LocationsPage::TAB_QUEUES  => array( 'list', __( 'Queues and services', 'waitcast' ) ),
	LocationsPage::TAB_DESKS   => array( 'user-call', __( 'Desks', 'waitcast' ) ),
	LocationsPage::TAB_SHEET   => array( 'print', __( 'Manual tickets', 'waitcast' ) ),
);
$waitcast_form        = 'waitcast-location-' . $tab;
$waitcast_error       = static function ( string $key, string $id ) use ( $errors ): void {
	if ( isset( $errors[ $key ] ) ) {
		echo '<p id="' . esc_attr( $id ) . '" class="wc-field-error">' . esc_html( $errors[ $key ] ) . '</p>';
	}
};
?>
<div class="wc-section wc-location">
	<div class="wc-admin-heading">
		<h2 class="wc-admin-title wc-section-title">
			<?php echo $waitcast_icon( 'building' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span>
				<?php
				/* translators: %s: the location's name. */
				echo esc_html( sprintf( __( 'Edit location: %s', 'waitcast' ), (string) $location['name'] ) );
				?>
			</span>
		</h2>
		<a class="wc-btn wc-btn-neutral" href="<?php echo esc_url( LocationsPage::url() ); ?>">
			<?php echo $waitcast_icon( 'chevron-left' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'All locations', 'waitcast' ); ?></span>
		</a>
	</div>

	<?php require __DIR__ . '/partials/notices.php'; ?>

	<nav class="wc-admin-subtabs" aria-label="<?php esc_attr_e( 'Location sections', 'waitcast' ); ?>">
		<?php foreach ( $waitcast_tabs as $waitcast_key => $waitcast_entry ) : ?>
			<a href="<?php echo esc_url( LocationsPage::url( $waitcast_id, $waitcast_key ) ); ?>" class="<?php echo $tab === $waitcast_key ? 'is-current' : ''; ?>" <?php echo $tab === $waitcast_key ? 'aria-current="page"' : ''; ?>>
				<?php echo $waitcast_icon( $waitcast_entry[0] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php echo esc_html( $waitcast_entry[1] ); ?></span>
			</a>
		<?php endforeach; ?>
	</nav>

	<div class="wc-admin-layout">
		<div class="wc-admin-main">
			<?php if ( LocationsPage::TAB_GENERAL === $tab ) : ?>
				<form id="waitcast-location-general" class="wc-admin-card" method="post" action="<?php echo esc_url( LocationsPage::url( $waitcast_id, LocationsPage::TAB_GENERAL ) ); ?>">
					<?php wp_nonce_field( LocationsPage::NONCE ); ?>
					<input type="hidden" name="waitcast_action" value="save_general">
					<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
					<h2>
						<?php echo $waitcast_icon( 'settings' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'General', 'waitcast' ); ?></span>
					</h2>
					<div class="wc-admin-field">
						<label for="waitcast-location-name"><?php esc_html_e( 'Name', 'waitcast' ); ?></label>
						<input id="waitcast-location-name" class="regular-text" type="text" name="name" required maxlength="100" value="<?php echo esc_attr( $waitcast_name ); ?>" <?php echo isset( $errors['name'] ) ? 'aria-invalid="true" aria-describedby="waitcast-location-name-error"' : ''; ?>>
						<?php $waitcast_error( 'name', 'waitcast-location-name-error' ); ?>
						<p class="description"><?php esc_html_e( 'Shown on the panels, the issuer and the page that follows a ticket.', 'waitcast' ); ?></p>
					</div>
					<div class="wc-admin-field">
						<label class="wc-toggle" for="waitcast-location-active">
							<input id="waitcast-location-active" type="checkbox" name="active" value="1" <?php checked( $waitcast_active ); ?>>
							<span class="wc-toggle-track" aria-hidden="true"></span>
							<span class="wc-toggle-label"><?php esc_html_e( 'Active', 'waitcast' ); ?></span>
						</label>
						<p class="description"><?php esc_html_e( 'Off, the location keeps its settings and its figures but issues no ticket.', 'waitcast' ); ?></p>
					</div>
					<div class="wc-admin-field">
						<label for="waitcast-location-turnover"><?php esc_html_e( 'Day turnover', 'waitcast' ); ?></label>
						<input id="waitcast-location-turnover" type="time" name="day_turnover" min="00:00" max="12:00" step="900" required value="<?php echo esc_attr( $waitcast_turnover ); ?>" <?php echo isset( $errors['day_turnover'] ) ? 'aria-invalid="true" aria-describedby="waitcast-location-turnover-error"' : ''; ?>>
						<?php $waitcast_error( 'day_turnover', 'waitcast-location-turnover-error' ); ?>
						<p class="description"><?php esc_html_e( 'When the location\'s day ends: from 00:00 to 12:00, in steps of 15 minutes. With 04:00, a ticket issued at 01:30 joins the day before, with its numbering, and the waiting tickets stay in the queue until 04:00. At 00:00 the day ends at midnight.', 'waitcast' ); ?></p>
					</div>
				</form>

				<section class="wc-admin-card wc-weather-card" data-wc-weather="<?php echo esc_url( rest_url( WaitCast\Rest\WeatherController::NAMESPACE . WaitCast\Rest\WeatherController::ROUTE ) ); ?>" data-wc-weather-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>">
					<h2>
						<?php echo $waitcast_icon( 'partly-cloudy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Weather', 'waitcast' ); ?></span>
					</h2>
					<p class="description"><?php esc_html_e( 'Panels show the weather at these coordinates beside the clock. Search the city or neighbourhood and pick it: the latitude and longitude fill in, and you can still change them. Left empty, the panels show no weather.', 'waitcast' ); ?></p>
					<div class="wc-admin-field">
						<label for="waitcast-weather-search"><?php esc_html_e( 'Search a place', 'waitcast' ); ?></label>
						<div class="wc-weather-search">
							<input id="waitcast-weather-search" class="regular-text" type="search" maxlength="100" autocomplete="off" data-wc-weather-query>
							<button type="button" class="wc-btn wc-btn-neutral" data-wc-weather-find>
								<?php echo $waitcast_icon( 'search' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<span><?php esc_html_e( 'Search', 'waitcast' ); ?></span>
							</button>
						</div>
						<p class="description" role="status" data-wc-weather-status
							data-searching="<?php esc_attr_e( 'Searching…', 'waitcast' ); ?>"
							data-none="<?php esc_attr_e( 'No place by that name. Try the city alone, or type the coordinates below.', 'waitcast' ); ?>"
							data-failed="<?php esc_attr_e( 'The search did not answer. Try again in a moment, or type the coordinates below.', 'waitcast' ); ?>"
							data-picked="<?php esc_attr_e( 'Filled in. Save changes to keep it.', 'waitcast' ); ?>"></p>
						<ul class="wc-weather-results" data-wc-weather-results hidden></ul>
					</div>
					<div class="wc-admin-field">
						<label for="waitcast-location-place"><?php esc_html_e( 'Place', 'waitcast' ); ?></label>
						<input id="waitcast-location-place" class="regular-text" type="text" name="place" maxlength="150" form="waitcast-location-general" value="<?php echo esc_attr( $waitcast_geo['place'] ); ?>" data-wc-weather-field="label" <?php echo isset( $errors['place'] ) ? 'aria-invalid="true" aria-describedby="waitcast-location-place-error"' : ''; ?>>
						<?php $waitcast_error( 'place', 'waitcast-location-place-error' ); ?>
						<p class="description"><?php esc_html_e( 'Only to remind you which place these coordinates are.', 'waitcast' ); ?></p>
					</div>
					<div class="wc-weather-coordinates">
						<div class="wc-admin-field">
							<label for="waitcast-location-latitude"><?php esc_html_e( 'Latitude', 'waitcast' ); ?></label>
							<input id="waitcast-location-latitude" type="text" inputmode="decimal" name="latitude" maxlength="12" pattern="-?\d{1,2}(\.\d{1,6})?" form="waitcast-location-general" value="<?php echo esc_attr( $waitcast_geo['latitude'] ); ?>" data-wc-weather-field="latitude" <?php echo isset( $errors['latitude'] ) ? 'aria-invalid="true" aria-describedby="waitcast-location-latitude-error"' : ''; ?>>
							<?php $waitcast_error( 'latitude', 'waitcast-location-latitude-error' ); ?>
						</div>
						<div class="wc-admin-field">
							<label for="waitcast-location-longitude"><?php esc_html_e( 'Longitude', 'waitcast' ); ?></label>
							<input id="waitcast-location-longitude" type="text" inputmode="decimal" name="longitude" maxlength="12" pattern="-?\d{1,3}(\.\d{1,6})?" form="waitcast-location-general" value="<?php echo esc_attr( $waitcast_geo['longitude'] ); ?>" data-wc-weather-field="longitude" <?php echo isset( $errors['longitude'] ) ? 'aria-invalid="true" aria-describedby="waitcast-location-longitude-error"' : ''; ?>>
							<?php $waitcast_error( 'longitude', 'waitcast-location-longitude-error' ); ?>
						</div>
					</div>
					<p class="description"><?php esc_html_e( 'The forecast comes from Open-Meteo, which receives these coordinates and nothing else.', 'waitcast' ); ?></p>
				</section>

				<section class="wc-admin-card">
					<h2>
						<?php echo $waitcast_icon( 'restore' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Absent tickets', 'waitcast' ); ?></span>
					</h2>
					<div class="wc-admin-field">
						<input type="hidden" name="absent_marking" value="0" form="waitcast-location-general">
						<label class="wc-toggle" for="waitcast-location-absent-marking">
							<input id="waitcast-location-absent-marking" type="checkbox" name="absent_marking" value="1" form="waitcast-location-general" <?php checked( $waitcast_marking ); ?>>
							<span class="wc-toggle-track" aria-hidden="true"></span>
							<span class="wc-toggle-label"><?php esc_html_e( 'Operator may mark absent', 'waitcast' ); ?></span>
						</label>
						<p class="description"><?php esc_html_e( 'On, the console has an Absent button; marked absent, the ticket leaves the queue and is listed among the console\'s absent tickets for the rest of the day. Off, the console has no Absent button. Whether it may return to the queue, where, how many times, for how long and from which desk is the Returned block of the location\'s call order, below.', 'waitcast' ); ?></p>
					</div>
					<div class="wc-admin-field" data-wc-shown-by="waitcast-location-absent-marking" <?php echo $waitcast_marking ? '' : 'hidden'; ?>>
						<input type="hidden" name="absent_full_names" value="0" form="waitcast-location-general">
						<label class="wc-toggle" for="waitcast-location-absent-full-names">
							<input id="waitcast-location-absent-full-names" type="checkbox" name="absent_full_names" value="1" form="waitcast-location-general" <?php checked( $waitcast_full_names ); ?>>
							<span class="wc-toggle-track" aria-hidden="true"></span>
							<span class="wc-toggle-label"><?php esc_html_e( 'Full names in the console\'s Absent tab', 'waitcast' ); ?></span>
						</label>
						<p class="description"><?php esc_html_e( 'On, the operator sees each absent person\'s whole name, to call them out loud. Off, the name is abbreviated, as in the queue. The ticket being served always shows the whole name; panels and the follow page are not affected.', 'waitcast' ); ?></p>
					</div>
				</section>

				<section class="wc-admin-card">
					<h2>
						<?php echo $waitcast_icon( 'calendar-check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Close the day', 'waitcast' ); ?></span>
					</h2>
					<div class="wc-admin-field">
						<input type="hidden" name="close_by_operators" value="0" form="waitcast-location-general">
						<label class="wc-toggle" for="waitcast-location-close-operators">
							<input id="waitcast-location-close-operators" type="checkbox" name="close_by_operators" value="1" form="waitcast-location-general" <?php checked( '1' === $waitcast_close['close_by_operators'] ); ?>>
							<span class="wc-toggle-track" aria-hidden="true"></span>
							<span class="wc-toggle-label"><?php esc_html_e( 'Operators may close the day', 'waitcast' ); ?></span>
						</label>
						<p class="description"><?php esc_html_e( 'Closing the day on the console stops issuing and calling at this location until its next day. Managers and administrators may always close it; off, operators do not see Close the day.', 'waitcast' ); ?></p>
					</div>
					<fieldset class="wc-admin-field" data-wc-shown-by="waitcast-location-close-operators" <?php echo '1' === $waitcast_close['close_by_operators'] ? '' : 'hidden'; ?>>
						<legend><?php esc_html_e( 'An operator closes the day', 'waitcast' ); ?></legend>
						<div class="wc-segmented">
							<?php foreach ( $waitcast_close_rules as $waitcast_value => $waitcast_label ) : ?>
							<label class="wc-segmented-option">
								<input type="radio" name="close_desk_rule" value="<?php echo esc_attr( $waitcast_value ); ?>" form="waitcast-location-general" <?php checked( $waitcast_close['close_desk_rule'], $waitcast_value ); ?>>
								<span class="wc-segmented-label"><?php echo esc_html( $waitcast_label ); ?></span>
							</label>
							<?php endforeach; ?>
						</div>
						<?php $waitcast_error( 'close_desk_rule', 'waitcast-location-close-rule-error' ); ?>
						<p class="description"><?php esc_html_e( 'Only from the last open desk waits until every other desk of the location has closed. Nobody may close the day while a ticket is being served.', 'waitcast' ); ?></p>
					</fieldset>
					<p class="description"><?php esc_html_e( 'What closing the day does with the tickets still waiting by default, and what happens to them at the end of a day nobody closed, is the Normal queue block of the location\'s call order, below.', 'waitcast' ); ?></p>
				</section>

				<?php if ( null !== $call_order ) : ?>
					<?php require __DIR__ . '/location/call-order.php'; ?>
				<?php endif; ?>

				<form class="wc-admin-card wc-danger-zone" method="post" action="<?php echo esc_url( LocationsPage::url( $waitcast_id, LocationsPage::TAB_GENERAL ) ); ?>">
					<?php wp_nonce_field( LocationsPage::NONCE ); ?>
					<input type="hidden" name="waitcast_action" value="delete_location">
					<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
					<h2>
						<?php echo $waitcast_icon( 'trash' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Delete this location', 'waitcast' ); ?></span>
					</h2>
					<details>
						<summary><?php esc_html_e( 'What goes with it', 'waitcast' ); ?></summary>
						<p><?php esc_html_e( 'Its hours, closed days, queues, services, desks, paired panels and issuers, and the content its panels play. Its tickets of the last 30 days stay until they expire, and its daily figures stay in the reports. This cannot be undone.', 'waitcast' ); ?></p>
						<label for="waitcast-location-confirm">
							<input id="waitcast-location-confirm" type="checkbox" required>
							<?php esc_html_e( 'I understand that this cannot be undone.', 'waitcast' ); ?>
						</label>
						<div class="wc-admin-actions">
							<button type="submit" class="wc-btn wc-btn-danger">
								<?php echo $waitcast_icon( 'trash' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<span><?php esc_html_e( 'Delete location', 'waitcast' ); ?></span>
							</button>
						</div>
					</details>
				</form>
			<?php elseif ( LocationsPage::TAB_HOURS === $tab ) : ?>
				<form id="waitcast-location-hours" class="wc-admin-card" method="post" action="<?php echo esc_url( LocationsPage::url( $waitcast_id, LocationsPage::TAB_HOURS ) ); ?>">
					<?php wp_nonce_field( LocationsPage::NONCE ); ?>
					<input type="hidden" name="waitcast_action" value="save_hours">
					<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
					<h2>
						<?php echo $waitcast_icon( 'clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Opening hours', 'waitcast' ); ?></span>
					</h2>
					<p class="description"><?php esc_html_e( 'Tickets are issued from opening until the last issue; the time up to closing lets the queue empty. With no day open, the location issues at any time.', 'waitcast' ); ?></p>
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
								$waitcast_row  = $hours[ $waitcast_day_number ];
								$waitcast_base = 'hours[' . $waitcast_day_number . ']';
								$waitcast_key  = 'hours.' . $waitcast_day_number;
								$waitcast_err  = 'waitcast-hours-' . $waitcast_day_number . '-error';
								?>
								<tr class="<?php echo isset( $errors[ $waitcast_key ] ) ? 'has-error' : ''; ?>">
									<th scope="row">
										<label class="wc-toggle">
											<input type="checkbox" name="<?php echo esc_attr( $waitcast_base ); ?>[open]" value="1" <?php checked( $waitcast_row['open'] ); ?>>
											<span class="wc-toggle-track" aria-hidden="true"></span>
											<span class="wc-toggle-label"><?php echo esc_html( $waitcast_day_name ); ?></span>
										</label>
									</th>
									<?php foreach ( array( 'opens', 'last_issue', 'closes' ) as $waitcast_field ) : ?>
										<td>
											<input type="time" name="<?php echo esc_attr( $waitcast_base . '[' . $waitcast_field . ']' ); ?>" value="<?php echo esc_attr( $waitcast_row[ $waitcast_field ] ); ?>" aria-label="<?php echo esc_attr( $waitcast_day_name ); ?>" <?php echo isset( $errors[ $waitcast_key ] ) ? 'aria-invalid="true" aria-describedby="' . esc_attr( $waitcast_err ) . '"' : ''; ?>>
										</td>
									<?php endforeach; ?>
								</tr>
								<?php if ( isset( $errors[ $waitcast_key ] ) ) : ?>
									<tr class="wc-hours-error"><td colspan="4"><?php $waitcast_error( $waitcast_key, $waitcast_err ); ?></td></tr>
								<?php endif; ?>
							<?php endforeach; ?>
						</tbody>
					</table>
				</form>

				<section class="wc-admin-card" aria-labelledby="waitcast-closures-title">
					<h2 id="waitcast-closures-title">
						<?php echo $waitcast_icon( 'calendar-check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Closed days', 'waitcast' ); ?></span>
					</h2>
					<p class="description"><?php esc_html_e( 'Any other day this location issues no ticket, whatever its hours say. The holidays close every location and are kept on the list of locations.', 'waitcast' ); ?> <a href="<?php echo esc_url( LocationsPage::url() . '#waitcast-holidays-title' ); ?>"><?php esc_html_e( 'See the holidays', 'waitcast' ); ?></a></p>
					<?php if ( array() === $closures ) : ?>
						<p class="wc-closures-empty"><?php esc_html_e( 'No closed day ahead.', 'waitcast' ); ?></p>
					<?php else : ?>
						<ul class="wc-closures">
							<?php foreach ( $closures as $waitcast_closure ) : ?>
								<li>
									<span class="wc-closures-day"><?php echo esc_html( ReportsPage::day( $waitcast_closure['day'] ) ); ?></span>
									<span class="wc-closures-label"><?php echo esc_html( $waitcast_closure['label'] ); ?></span>
									<form method="post" action="<?php echo esc_url( LocationsPage::url( $waitcast_id, LocationsPage::TAB_HOURS ) ); ?>">
										<?php wp_nonce_field( LocationsPage::NONCE ); ?>
										<input type="hidden" name="waitcast_action" value="delete_closure">
										<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
										<input type="hidden" name="closure" value="<?php echo esc_attr( (string) $waitcast_closure['id'] ); ?>">
										<button type="submit" class="wc-btn wc-btn-caution">
											<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
											<span><?php esc_html_e( 'Remove', 'waitcast' ); ?></span>
										</button>
									</form>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<form class="wc-closures-add" method="post" action="<?php echo esc_url( LocationsPage::url( $waitcast_id, LocationsPage::TAB_HOURS ) ); ?>">
						<?php wp_nonce_field( LocationsPage::NONCE ); ?>
						<input type="hidden" name="waitcast_action" value="add_closure">
						<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
						<label>
							<span><?php esc_html_e( 'Date', 'waitcast' ); ?></span>
							<input type="date" name="day" required value="<?php echo esc_attr( $waitcast_day ); ?>" <?php echo isset( $errors['day'] ) ? 'aria-invalid="true" aria-describedby="waitcast-closure-day-error"' : ''; ?>>
						</label>
						<label>
							<span><?php esc_html_e( 'Reason (optional)', 'waitcast' ); ?></span>
							<input type="text" name="label" maxlength="100" value="<?php echo esc_attr( $waitcast_label ); ?>" <?php echo isset( $errors['label'] ) ? 'aria-invalid="true" aria-describedby="waitcast-closure-label-error"' : ''; ?>>
						</label>
						<button type="submit" class="wc-btn wc-btn-create">
							<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Add closed day', 'waitcast' ); ?></span>
						</button>
					</form>
					<?php $waitcast_error( 'day', 'waitcast-closure-day-error' ); ?>
					<?php $waitcast_error( 'label', 'waitcast-closure-label-error' ); ?>
				</section>
			<?php elseif ( LocationsPage::TAB_QUEUES === $tab ) : ?>
				<?php require __DIR__ . '/location/queues.php'; ?>
			<?php elseif ( LocationsPage::TAB_DESKS === $tab ) : ?>
				<?php require __DIR__ . '/location/desks.php'; ?>
			<?php elseif ( LocationsPage::TAB_SHEET === $tab ) : ?>
				<?php require __DIR__ . '/location/sheet.php'; ?>
			<?php endif; ?>
		</div>

		<aside class="wc-admin-side">
			<?php if ( LocationsPage::TAB_SHEET !== $tab ) : ?>
				<div class="wc-admin-card">
					<button type="submit" form="<?php echo esc_attr( $waitcast_form ); ?>" class="wc-btn wc-btn-primary">
						<?php echo $waitcast_icon( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Save changes', 'waitcast' ); ?></span>
					</button>
				</div>
			<?php endif; ?>
			<div class="wc-admin-card">
				<h2>
					<?php echo $waitcast_icon( 'gauge' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Now', 'waitcast' ); ?></span>
				</h2>
				<?php if ( ! (bool) $location['active'] ) : ?>
					<p><?php esc_html_e( 'Off: issuing no ticket.', 'waitcast' ); ?></p>
				<?php elseif ( $now['issuing'] ) : ?>
					<p><?php esc_html_e( 'Issuing tickets.', 'waitcast' ); ?></p>
				<?php elseif ( null !== $now['next'] ) : ?>
					<p>
						<?php
						/* translators: %s: the date and time the location next opens. */
						echo esc_html( sprintf( __( 'Closed. Opens %s.', 'waitcast' ), (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $now['next'] ) ) );
						?>
					</p>
				<?php else : ?>
					<p><?php esc_html_e( 'Closed, and no opening in the next two weeks.', 'waitcast' ); ?></p>
				<?php endif; ?>
			</div>
		</aside>
	</div>
</div>
