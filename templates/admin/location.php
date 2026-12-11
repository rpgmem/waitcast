<?php
/**
 * WaitCast → Locations: one location, its parts as tabs at the top (#125).
 *
 * Printed by Admin\LocationsPage::render(), which hands it `$location`, the
 * open `$tab`, `$weekdays` (in the site's week order), `$hours` (each
 * weekday as the form shows it), `$closures` (from today on), `$now`
 * (issuing, next opening), `$queues` (each with its services), `$desks`,
 * `$services` (id => name), `$calendars` (the booking calendars a service may link to), `$notice`, `$errors` and `$old`. The queues and
 * desks tabs are partials under `location/`.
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
 * @var list<array{id: int, name: string, here: bool, elsewhere: bool}> $operators
 * @var array<int, string> $services
 * @var array<string, string> $calendars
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
// The absent tickets' settings (#346), what was typed when a save was refused.
$waitcast_absent = array();
foreach ( array( 'absent_mode', 'absent_returns', 'absent_window', 'absent_caller' ) as $waitcast_key ) {
	$waitcast_absent[ $waitcast_key ] = 'save_general' === $waitcast_action && is_string( $old[ $waitcast_key ] ?? null ) ? $old[ $waitcast_key ] : (string) ( $location[ $waitcast_key ] ?? '' );
}
$waitcast_absent_modes   = array(
	WaitCast\Model\Locations::ABSENT_OFF    => __( 'Off', 'waitcast' ),
	WaitCast\Model\Locations::ABSENT_SEE    => __( 'See', 'waitcast' ),
	WaitCast\Model\Locations::ABSENT_RETURN => __( 'See and return', 'waitcast' ),
);
$waitcast_absent_callers = array(
	WaitCast\Model\Locations::CALLER_ANY  => __( 'Any desk serving the queue', 'waitcast' ),
	WaitCast\Model\Locations::CALLER_DESK => __( 'Only the desk that marked it absent', 'waitcast' ),
);
// Closing the day from the console (#349), what was posted when a save was refused.
$waitcast_close = array();
foreach ( array( 'close_by_operators', 'close_desk_rule', 'leftover_mode' ) as $waitcast_key ) {
	$waitcast_close[ $waitcast_key ] = 'save_general' === $waitcast_action && is_string( $old[ $waitcast_key ] ?? null ) ? $old[ $waitcast_key ] : (string) ( $location[ $waitcast_key ] ?? '' );
}
$waitcast_close_rules    = array(
	WaitCast\Model\Locations::CLOSE_LAST => __( 'Only from the last open desk', 'waitcast' ),
	WaitCast\Model\Locations::CLOSE_ANY  => __( 'From any desk', 'waitcast' ),
);
$waitcast_leftover_modes = array(
	WaitCast\Model\Locations::LEFTOVER_DISCARD => __( 'Mark them unattended', 'waitcast' ),
	WaitCast\Model\Locations::LEFTOVER_CARRY   => __( 'Carry them to the next day', 'waitcast' ),
);
$waitcast_day            = 'add_closure' === $waitcast_action && is_string( $old['day'] ?? null ) ? $old['day'] : '';
$waitcast_label          = 'add_closure' === $waitcast_action && is_string( $old['label'] ?? null ) ? $old['label'] : '';
$waitcast_tabs           = array(
	LocationsPage::TAB_GENERAL => array( 'settings', __( 'General', 'waitcast' ) ),
	LocationsPage::TAB_HOURS   => array( 'clock', __( 'Hours and holidays', 'waitcast' ) ),
	LocationsPage::TAB_QUEUES  => array( 'list', __( 'Queues and services', 'waitcast' ) ),
	LocationsPage::TAB_DESKS   => array( 'user-call', __( 'Desks', 'waitcast' ) ),
);
$waitcast_form           = 'waitcast-location-' . $tab;
$waitcast_error          = static function ( string $key, string $id ) use ( $errors ): void {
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
					<fieldset class="wc-admin-field">
						<legend><?php esc_html_e( 'Absent tickets on the console', 'waitcast' ); ?></legend>
						<div class="wc-segmented">
							<?php foreach ( $waitcast_absent_modes as $waitcast_value => $waitcast_label ) : ?>
							<label class="wc-segmented-option">
								<input type="radio" name="absent_mode" value="<?php echo esc_attr( $waitcast_value ); ?>" form="waitcast-location-general" <?php checked( $waitcast_absent['absent_mode'], $waitcast_value ); ?>>
								<span class="wc-segmented-label"><?php echo esc_html( $waitcast_label ); ?></span>
							</label>
							<?php endforeach; ?>
						</div>
						<?php $waitcast_error( 'absent_mode', 'waitcast-location-absent-mode-error' ); ?>
						<p class="description"><?php esc_html_e( 'Off, an absent ticket is closed and the person issues a new one. See lists the day\'s absent tickets on the console. See and return also lets an operator put one back in the queue the same day.', 'waitcast' ); ?></p>
					</fieldset>
					<div class="wc-admin-field">
						<label for="waitcast-location-absent-returns"><?php esc_html_e( 'Returns per ticket', 'waitcast' ); ?></label>
						<input id="waitcast-location-absent-returns" class="small-text" type="number" name="absent_returns" min="1" max="<?php echo esc_attr( (string) WaitCast\Model\Locations::RETURNS_MAX ); ?>" required form="waitcast-location-general" value="<?php echo esc_attr( $waitcast_absent['absent_returns'] ); ?>" <?php echo isset( $errors['absent_returns'] ) ? 'aria-invalid="true" aria-describedby="waitcast-location-absent-returns-error"' : ''; ?>>
						<?php $waitcast_error( 'absent_returns', 'waitcast-location-absent-returns-error' ); ?>
						<p class="description"><?php esc_html_e( 'How many times one ticket can be returned to the queue. Marked absent again, it counts against them, and the last absence is final.', 'waitcast' ); ?></p>
					</div>
					<div class="wc-admin-field">
						<label for="waitcast-location-absent-window"><?php esc_html_e( 'Return within (minutes)', 'waitcast' ); ?></label>
						<input id="waitcast-location-absent-window" class="small-text" type="number" name="absent_window" min="0" max="<?php echo esc_attr( (string) WaitCast\Model\Locations::WINDOW_MAX ); ?>" required form="waitcast-location-general" value="<?php echo esc_attr( $waitcast_absent['absent_window'] ); ?>" <?php echo isset( $errors['absent_window'] ) ? 'aria-invalid="true" aria-describedby="waitcast-location-absent-window-error"' : ''; ?>>
						<?php $waitcast_error( 'absent_window', 'waitcast-location-absent-window-error' ); ?>
						<p class="description"><?php esc_html_e( 'Counted from the moment the ticket was marked absent. 0 allows the return until the end of the day.', 'waitcast' ); ?></p>
					</div>
					<fieldset class="wc-admin-field">
						<legend><?php esc_html_e( 'Who calls a returned ticket', 'waitcast' ); ?></legend>
						<div class="wc-segmented">
							<?php foreach ( $waitcast_absent_callers as $waitcast_value => $waitcast_label ) : ?>
							<label class="wc-segmented-option">
								<input type="radio" name="absent_caller" value="<?php echo esc_attr( $waitcast_value ); ?>" form="waitcast-location-general" <?php checked( $waitcast_absent['absent_caller'], $waitcast_value ); ?>>
								<span class="wc-segmented-label"><?php echo esc_html( $waitcast_label ); ?></span>
							</label>
							<?php endforeach; ?>
						</div>
						<?php $waitcast_error( 'absent_caller', 'waitcast-location-absent-caller-error' ); ?>
						<p class="description"><?php esc_html_e( 'Only the desk that marked it absent can delay the returned ticket, which waits for that desk. When that desk is not open, any desk serving the queue may call it.', 'waitcast' ); ?></p>
					</fieldset>
					<p class="description"><?php esc_html_e( 'Where a returned ticket enters its queue is set per queue, on the Queues tab, once See and return is on. No ticket is returned while the location is closed, nor on another day.', 'waitcast' ); ?></p>
				</section>

				<section class="wc-admin-card">
					<h2>
						<?php echo $waitcast_icon( 'calendar-check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Closing the day', 'waitcast' ); ?></span>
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
					<fieldset class="wc-admin-field">
						<legend><?php esc_html_e( 'Tickets still waiting', 'waitcast' ); ?></legend>
						<div class="wc-segmented">
							<?php foreach ( $waitcast_leftover_modes as $waitcast_value => $waitcast_label ) : ?>
							<label class="wc-segmented-option">
								<input type="radio" name="leftover_mode" value="<?php echo esc_attr( $waitcast_value ); ?>" form="waitcast-location-general" <?php checked( $waitcast_close['leftover_mode'], $waitcast_value ); ?>>
								<span class="wc-segmented-label"><?php echo esc_html( $waitcast_label ); ?></span>
							</label>
							<?php endforeach; ?>
						</div>
						<?php $waitcast_error( 'leftover_mode', 'waitcast-location-leftover-error' ); ?>
						<p class="description"><?php esc_html_e( 'What closing the day does with the tickets still waiting, preselected on the console, and what happens to them at the end of a day nobody closed. A carried ticket keeps its code and goes ahead of the next open day\'s new tickets; a booking\'s ticket, or one carried before, is marked unattended.', 'waitcast' ); ?></p>
					</fieldset>
				</section>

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
			<?php endif; ?>
		</div>

		<aside class="wc-admin-side">
			<div class="wc-admin-card">
				<button type="submit" form="<?php echo esc_attr( $waitcast_form ); ?>" class="wc-btn wc-btn-primary">
					<?php echo $waitcast_icon( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Save changes', 'waitcast' ); ?></span>
				</button>
			</div>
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
