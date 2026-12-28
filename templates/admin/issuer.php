<?php
/**
 * WaitCast → Devices → an issuer's configuration (#332).
 *
 * Printed by Admin\DevicesPage::render(), which hands it `$device` (the
 * issuer's row), `$location` (its location's name), `$values` (what the form
 * shows), `$purposes` (what it may be for, purpose => label), `$modes` (what
 * it may offer, mode => label), `$labels` (the
 * switches in words, by screen), `$setup` (a printer setup code made by
 * this post, or null), `$print_test` (the test print's card, #605), `$notice`, `$errors` and `$old`.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Access\CaptureSettings;
use WaitCast\Access\Retention;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\TransferList;
use WaitCast\Issuer\Display;
use WaitCast\Issuer\PrinterProfiles;
use WaitCast\Issuer\Printing;
use WaitCast\Issuer\Purpose;
use WaitCast\Issuer\QueueChoice;
use WaitCast\Model\QueueTerm;
use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array<string, mixed> $device
 * @var string $location
 * @var array{location: int, queues: list<int>, purpose: string, mode: string, camera: string, camera_switch: bool, closed_title: string, switches: array<string, bool>, access_fields: array<string, string>, access_notice: string, access_retention: string, print: bool, print_connection: string, print_width: int, print_codepage: string, print_qr: string, print_qr_size: string, print_columns: int, print_codepage_number: string, print_profile: string} $values
 * @var array{code: string, until: int}|null $setup
 * @var array{active: bool, reason: string, waiting: bool, status: string, message: string, paper: string} $print_test
 * @var array{id: string, label: string, seen: string}|null $suggestion
 * @var array<string, string> $purposes
 * @var array<int, string> $queues
 * @var array<int, string> $locations
 * @var array<string, string> $modes
 * @var string $booking
 * @var list<array{label: string, note: string, issuer: string|null, follow: string|null}> $labels
 * @var string $notice
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 */
$waitcast_icon = static fn( string $name ): string => Icons::svg( $name );
$waitcast_id   = (int) $device['id'];
// What the device's location calls its queues (#583).
$waitcast_term    = static fn( string $key ): string => QueueTerm::text( QueueTerm::ofLocation( (int) $device['location_id'] ), $key );
$waitcast_invalid = static fn( string $key ): string => isset( $errors[ $key ] ) ? 'aria-invalid="true" aria-describedby="waitcast-issuer-' . $key . '-error"' : '';
$waitcast_reason  = static function ( string $key ) use ( $errors ): void {
	if ( isset( $errors[ $key ] ) ) {
		echo '<p id="waitcast-issuer-' . esc_attr( $key ) . '-error" class="wc-field-error">' . esc_html( $errors[ $key ] ) . '</p>';
	}
};
$waitcast_cameras = array(
	'environment' => __( 'The back camera', 'waitcast' ),
	'user'        => __( 'The front camera, for an issuer facing the public', 'waitcast' ),
);
?>
<div class="wc-section wc-devices wc-issuer-settings">
	<h2 class="wc-admin-title wc-section-title">
		<?php echo $waitcast_icon( 'ticket' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span>
			<?php
			/* translators: 1: the issuer's name, 2: its location. */
			echo esc_html( sprintf( __( '%1$s · %2$s', 'waitcast' ), (string) $device['label'], $location ) );
			?>
		</span>
	</h2>
	<p><a href="<?php echo esc_url( DevicesPage::url() ); ?>"><?php esc_html_e( '← All devices', 'waitcast' ); ?></a></p>

	<?php require __DIR__ . '/partials/notices.php'; ?>

	<form id="waitcast-issuer" class="wc-admin-layout" method="post" action="<?php echo esc_url( DevicesPage::url( array( 'issuer' => $waitcast_id ) ) ); ?>">
		<?php wp_nonce_field( DevicesPage::NONCE ); ?>
		<input type="hidden" name="waitcast_action" value="save_issuer">
		<input type="hidden" name="device" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">

		<div class="wc-admin-main">
			<?php
			$waitcast_form = 'issuer';
			require __DIR__ . '/partials/device-location.php';
			?>
			<section class="wc-admin-card" aria-labelledby="waitcast-issuer-mode-title">
				<h2 id="waitcast-issuer-mode-title">
					<?php echo $waitcast_icon( 'ticket' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Offers', 'waitcast' ); ?></span>
				</h2>
				<?php if ( count( $purposes ) > 1 ) : ?>
					<div class="wc-admin-field">
						<label for="waitcast-issuer-purpose"><?php esc_html_e( 'What this issuer is for', 'waitcast' ); ?></label>
						<select id="waitcast-issuer-purpose" name="purpose" <?php echo $waitcast_invalid( 'purpose' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
							<?php foreach ( $purposes as $waitcast_purpose => $waitcast_text ) : ?>
								<option value="<?php echo esc_attr( $waitcast_purpose ); ?>" <?php selected( $values['purpose'], $waitcast_purpose ); ?>><?php echo esc_html( $waitcast_text ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Access records who enters, without a ticket, and leaves the queue and the panels alone. Queue and access gives a ticket and records the entry.', 'waitcast' ); ?></p>
						<?php $waitcast_reason( 'purpose' ); ?>
					</div>
				<?php else : ?>
					<p class="description"><?php echo esc_html( Purpose::unavailable() ); ?></p>
				<?php endif; ?>
				<?php if ( count( $modes ) > 1 ) : ?>
					<div class="wc-admin-field" data-wc-shown-by="waitcast-issuer-purpose" data-wc-shown-for="<?php echo esc_attr( Purpose::QUEUE . ' ' . Purpose::BOTH ); ?>" <?php echo count( $purposes ) < 2 || Purpose::queues( $values['purpose'] ) ? '' : 'hidden'; ?>>
						<label for="waitcast-issuer-mode"><?php esc_html_e( 'What this issuer offers', 'waitcast' ); ?></label>
						<select id="waitcast-issuer-mode" name="mode" <?php echo $waitcast_invalid( 'mode' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
							<?php foreach ( $modes as $waitcast_mode => $waitcast_text ) : ?>
								<option value="<?php echo esc_attr( $waitcast_mode ); ?>" <?php selected( $values['mode'], $waitcast_mode ); ?>><?php echo esc_html( $waitcast_text ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php $waitcast_reason( 'mode' ); ?>
					</div>
				<?php endif; ?>
				<?php if ( '' !== $booking ) : ?>
					<div class="wc-admin-state is-warning" data-wc-booking-notice>
						<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<p>
							<?php echo esc_html( $booking ); ?>
							<a href="<?php echo esc_url( LocationsPage::url( (int) $device['location_id'], LocationsPage::TAB_QUEUES ) ); ?>"><?php echo esc_html( $waitcast_term( 'open' ) ); ?></a>
						</p>
					</div>
				<?php endif; ?>
			</section>

			<?php if ( count( $queues ) > 1 ) : ?>
				<section class="wc-admin-card" aria-labelledby="waitcast-issuer-queues-title" data-wc-shown-by="waitcast-issuer-purpose" data-wc-shown-for="<?php echo esc_attr( Purpose::QUEUE . ' ' . Purpose::BOTH ); ?>" <?php echo count( $purposes ) < 2 || Purpose::queues( $values['purpose'] ) ? '' : 'hidden'; ?>>
					<h2 id="waitcast-issuer-queues-title">
						<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php echo esc_html( $waitcast_term( 'issued' ) ); ?></span>
					</h2>
					<p class="description"><?php echo esc_html( $waitcast_term( 'issuerAll' ) ); ?></p>
					<input type="hidden" name="queues_posted" value="1">
					<fieldset <?php echo $waitcast_invalid( QueueChoice::KEY ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<?php
						$waitcast_items = array();
						foreach ( $queues as $waitcast_queue => $waitcast_name ) {
							$waitcast_items[] = array(
								'id'   => $waitcast_queue,
								'name' => $waitcast_name,
							);
						}
						$waitcast_transfer = TransferList::html(
							array(
								'name'      => QueueChoice::KEY . '[]',
								'label'     => $waitcast_term( 'issued' ),
								'available' => __( 'Available', 'waitcast' ),
								'selected'  => __( 'This issuer', 'waitcast' ),
								'items'     => $waitcast_items,
								'chosen'    => $values['queues'],
							)
						);
						echo $waitcast_transfer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- TransferList::html() escapes every value it prints.
						?>
					</fieldset>
					<?php $waitcast_reason( QueueChoice::KEY ); ?>
				</section>
			<?php endif; ?>

			<?php if ( count( $purposes ) > 1 ) : ?>
				<section class="wc-admin-card" aria-labelledby="waitcast-issuer-access-title" data-wc-shown-by="waitcast-issuer-purpose" data-wc-shown-for="<?php echo esc_attr( Purpose::ACCESS . ' ' . Purpose::BOTH ); ?>" <?php echo Purpose::records( $values['purpose'] ) ? '' : 'hidden'; ?>>
					<h2 id="waitcast-issuer-access-title">
						<?php echo $waitcast_icon( 'id-card' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Access record', 'waitcast' ); ?></span>
					</h2>
					<p class="description"><?php esc_html_e( 'The full name is always asked. A console registering the entry always asks for the CPF or RF.', 'waitcast' ); ?></p>
					<?php foreach ( CaptureSettings::labels() as $waitcast_field => $waitcast_text ) : ?>
						<?php $waitcast_key = CaptureSettings::FIELDS_KEY . '-' . $waitcast_field; ?>
						<div class="wc-admin-field">
							<label for="waitcast-issuer-<?php echo esc_attr( $waitcast_key ); ?>"><?php echo esc_html( $waitcast_text ); ?></label>
							<select id="waitcast-issuer-<?php echo esc_attr( $waitcast_key ); ?>" name="<?php echo esc_attr( CaptureSettings::FIELDS_KEY . '[' . $waitcast_field . ']' ); ?>" <?php echo $waitcast_invalid( $waitcast_key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
								<?php foreach ( CaptureSettings::stateLabels() as $waitcast_state => $waitcast_state_text ) : ?>
									<option value="<?php echo esc_attr( $waitcast_state ); ?>" <?php selected( $values['access_fields'][ $waitcast_field ] ?? '', $waitcast_state ); ?>><?php echo esc_html( $waitcast_state_text ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php $waitcast_reason( $waitcast_key ); ?>
						</div>
					<?php endforeach; ?>
					<div class="wc-admin-field">
						<label for="waitcast-issuer-<?php echo esc_attr( CaptureSettings::NOTICE_KEY ); ?>"><?php esc_html_e( 'Purpose notice', 'waitcast' ); ?></label>
						<textarea id="waitcast-issuer-<?php echo esc_attr( CaptureSettings::NOTICE_KEY ); ?>" name="<?php echo esc_attr( CaptureSettings::NOTICE_KEY ); ?>" rows="3" maxlength="<?php echo esc_attr( (string) CaptureSettings::NOTICE_MAX ); ?>" <?php echo $waitcast_invalid( CaptureSettings::NOTICE_KEY ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>><?php echo esc_textarea( $values['access_notice'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Shown on the last step, before the person confirms: why the data is asked for and how long it is kept. Filling in the form declares the person is 18 or over; the screen says so.', 'waitcast' ); ?></p>
						<?php $waitcast_reason( CaptureSettings::NOTICE_KEY ); ?>
					</div>
					<div class="wc-admin-field">
						<label for="waitcast-issuer-<?php echo esc_attr( Retention::KEY ); ?>"><?php esc_html_e( 'Keep the records for (days)', 'waitcast' ); ?></label>
						<input type="number" id="waitcast-issuer-<?php echo esc_attr( Retention::KEY ); ?>" name="<?php echo esc_attr( Retention::KEY ); ?>" min="<?php echo esc_attr( (string) Retention::MIN ); ?>" max="<?php echo esc_attr( (string) Retention::MAX ); ?>" step="1" required value="<?php echo esc_attr( $values['access_retention'] ); ?>" <?php echo $waitcast_invalid( Retention::KEY ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<p class="description">
							<?php
							/* translators: 1: fewest days, 2: most days, 3: the default. */
							echo esc_html( sprintf( __( 'Between %1$d and %2$d days, %3$d by default. The entries and the photos go the night after; a record never outlives Free Form Certificate\'s activity log, which audits it.', 'waitcast' ), Retention::MIN, Retention::MAX, Retention::DEFAULT ) );
							?>
						</p>
						<?php if ( (int) $values['access_retention'] > Retention::DEFAULT ) : ?>
							<p class="wc-admin-state is-warning"><?php esc_html_e( 'Keeping personal data longer than needed is a risk: keep it only as long as the purpose in the notice requires.', 'waitcast' ); ?></p>
						<?php endif; ?>
						<?php $waitcast_reason( Retention::KEY ); ?>
					</div>
					<?php if ( isset( $errors[ Retention::CONFIRM_KEY ] ) ) : ?>
						<div class="wc-admin-field">
							<label><input type="checkbox" id="waitcast-issuer-access_retention_confirm" name="<?php echo esc_attr( Retention::CONFIRM_KEY ); ?>" value="1"> <?php esc_html_e( 'Delete the older records the next night', 'waitcast' ); ?></label>
							<?php $waitcast_reason( Retention::CONFIRM_KEY ); ?>
						</div>
					<?php endif; ?>
				</section>
			<?php endif; ?>

			<section class="wc-admin-card" aria-labelledby="waitcast-issuer-shows-title">
				<h2 id="waitcast-issuer-shows-title">
					<?php echo $waitcast_icon( 'eye' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'What the person sees', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'On this issuer, and on the follow page its tickets\' QR code opens on a phone. What is turned off is left out of what the site sends, not only hidden on the screen.', 'waitcast' ); ?></p>
				<table class="wc-issuer-display">
					<thead>
						<tr>
							<td></td>
							<th scope="col"><?php esc_html_e( 'On the issuer', 'waitcast' ); ?></th>
							<th scope="col"><?php esc_html_e( 'On the follow page', 'waitcast' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $labels as $waitcast_row ) : ?>
							<tr>
								<th scope="row">
									<?php echo esc_html( $waitcast_row['label'] ); ?>
									<?php if ( '' !== $waitcast_row['note'] ) : ?>
										<span class="description"><?php echo esc_html( $waitcast_row['note'] ); ?></span>
									<?php endif; ?>
								</th>
								<?php
								foreach ( array(
									array( $waitcast_row['issuer'], __( 'On the issuer', 'waitcast' ) ),
									array( $waitcast_row['follow'], __( 'On the follow page', 'waitcast' ) ),
								) as list( $waitcast_key, $waitcast_where ) ) :
									?>
									<td>
										<?php if ( null === $waitcast_key ) : ?>
											<span aria-hidden="true">—</span>
											<span class="screen-reader-text"><?php esc_html_e( 'Not shown there', 'waitcast' ); ?></span>
										<?php else : ?>
											<label class="wc-toggle">
												<input type="checkbox" name="<?php echo esc_attr( $waitcast_key ); ?>" value="1" <?php checked( $values['switches'][ $waitcast_key ] ?? true ); ?>>
												<span class="wc-toggle-track" aria-hidden="true"></span>
												<span class="wc-toggle-label screen-reader-text"><?php echo esc_html( $waitcast_row['label'] . ' — ' . $waitcast_where ); ?></span>
											</label>
										<?php endif; ?>
									</td>
								<?php endforeach; ?>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<div class="wc-admin-field">
					<label for="waitcast-issuer-closed-title"><?php esc_html_e( 'Closed screen title', 'waitcast' ); ?></label>
					<input type="text" id="waitcast-issuer-closed-title" class="regular-text" name="<?php echo esc_attr( Display::CLOSED_TITLE ); ?>" maxlength="<?php echo esc_attr( (string) Display::CLOSED_TITLE_MAX ); ?>" value="<?php echo esc_attr( $values['closed_title'] ); ?>" placeholder="<?php esc_attr_e( 'Ticket issuing is closed', 'waitcast' ); ?>" <?php echo $waitcast_invalid( Display::CLOSED_TITLE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
					<p class="description"><?php esc_html_e( 'The heading shown while this issuer cannot issue. Left empty, it reads "Ticket issuing is closed".', 'waitcast' ); ?></p>
					<?php $waitcast_reason( Display::CLOSED_TITLE ); ?>
				</div>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-issuer-print-title">
				<h2 id="waitcast-issuer-print-title">
					<?php echo $waitcast_icon( 'print' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Printing', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'A receipt printer attached to the tablet prints each ticket it issues. The tablet talks to the printer by itself; nothing about it shows on the issuer until a printer is connected there.', 'waitcast' ); ?></p>
				<label class="wc-toggle">
					<input type="checkbox" id="waitcast-issuer-print" name="<?php echo esc_attr( Printing::PRINT ); ?>" value="1" <?php checked( $values['print'] ); ?>>
					<span class="wc-toggle-track" aria-hidden="true"></span>
					<span class="wc-toggle-label"><?php esc_html_e( 'Print each ticket', 'waitcast' ); ?></span>
				</label>
				<div class="wc-printer-settings" data-wc-shown-by="waitcast-issuer-print" <?php echo $values['print'] ? '' : 'hidden'; ?>>
					<fieldset class="wc-panel-choices" <?php echo $waitcast_invalid( Printing::CONNECTION ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<legend><?php esc_html_e( 'Connection', 'waitcast' ); ?></legend>
						<label>
							<input type="radio" name="<?php echo esc_attr( Printing::CONNECTION ); ?>" value="usb" <?php checked( $values['print_connection'], 'usb' ); ?>>
							<?php esc_html_e( 'USB cable (the tablet needs USB OTG)', 'waitcast' ); ?>
						</label>
						<label>
							<input type="radio" name="<?php echo esc_attr( Printing::CONNECTION ); ?>" value="bluetooth" <?php checked( $values['print_connection'], 'bluetooth' ); ?>>
							<?php esc_html_e( 'Bluetooth', 'waitcast' ); ?>
						</label>
						<label>
							<input type="radio" name="<?php echo esc_attr( Printing::CONNECTION ); ?>" value="bridge" <?php checked( $values['print_connection'], 'bridge' ); ?>>
							<?php esc_html_e( 'Local bridge (a computer with Windows or Linux, the printer installed on it)', 'waitcast' ); ?>
						</label>
					</fieldset>
					<?php $waitcast_reason( Printing::CONNECTION ); ?>
					<fieldset class="wc-panel-choices" <?php echo $waitcast_invalid( Printing::WIDTH ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<legend><?php esc_html_e( 'Paper width', 'waitcast' ); ?></legend>
						<?php foreach ( Printing::WIDTHS as $waitcast_width ) : ?>
							<label>
								<input type="radio" name="<?php echo esc_attr( Printing::WIDTH ); ?>" value="<?php echo esc_attr( (string) $waitcast_width ); ?>" <?php checked( $values['print_width'], $waitcast_width ); ?>>
								<?php
								/* translators: %d: a paper width in millimetres. */
								echo esc_html( sprintf( __( '%d mm', 'waitcast' ), $waitcast_width ) );
								?>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<?php $waitcast_reason( Printing::WIDTH ); ?>
					<fieldset class="wc-panel-choices" <?php echo $waitcast_invalid( Printing::CODEPAGE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<legend><?php esc_html_e( 'Accents table', 'waitcast' ); ?></legend>
						<label>
							<input type="radio" name="<?php echo esc_attr( Printing::CODEPAGE ); ?>" value="cp860" <?php checked( $values['print_codepage'], 'cp860' ); ?>>
							<?php esc_html_e( 'Portuguese (code page 860)', 'waitcast' ); ?>
						</label>
						<label>
							<input type="radio" name="<?php echo esc_attr( Printing::CODEPAGE ); ?>" value="cp850" <?php checked( $values['print_codepage'], 'cp850' ); ?>>
							<?php esc_html_e( 'Latin (code page 850)', 'waitcast' ); ?>
						</label>
					</fieldset>
					<p class="description"><?php esc_html_e( 'If the test print shows wrong letters in place of accents, switch to the other table, then try the table number below.', 'waitcast' ); ?></p>
					<?php $waitcast_reason( Printing::CODEPAGE ); ?>
					<?php
					// The brand fills the three fields below, which stay editable (#610).
					$waitcast_adjusted = PrinterProfiles::adjusted(
						$values['print_profile'],
						array(
							'qr'              => $values['print_qr'],
							'columns'         => $values['print_columns'],
							'codepage_number' => '' === $values['print_codepage_number'] ? null : (int) $values['print_codepage_number'],
						)
					);
					?>
					<div class="wc-admin-field" data-wc-printer-profiles="<?php echo esc_attr( (string) wp_json_encode( PrinterProfiles::forScript() ) ); ?>">
						<label for="waitcast-issuer-profile"><?php esc_html_e( 'Printer brand', 'waitcast' ); ?></label>
						<div class="wc-printer-profile">
							<select id="waitcast-issuer-profile" name="<?php echo esc_attr( Printing::PROFILE ); ?>" <?php echo $waitcast_invalid( Printing::PROFILE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
								<?php foreach ( PrinterProfiles::ids() as $waitcast_profile ) : ?>
									<option value="<?php echo esc_attr( $waitcast_profile ); ?>" <?php selected( $values['print_profile'], $waitcast_profile ); ?>><?php echo esc_html( PrinterProfiles::label( $waitcast_profile ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<span class="wc-admin-note" data-wc-printer-adjusted <?php echo $waitcast_adjusted ? '' : 'hidden'; ?>><?php esc_html_e( 'adjusted', 'waitcast' ); ?></span>
						</div>
						<p class="description"><?php esc_html_e( 'Fills the three fields below with what the brand\'s manual gives. They stay editable, and what is saved is what prints. Generic prints the QR code as an image, which almost every printer takes. A Bematech is switched to ESC/POS for each print and back after it.', 'waitcast' ); ?></p>
						<?php $waitcast_reason( Printing::PROFILE ); ?>
					</div>
					<?php if ( null !== $suggestion ) : ?>
						<div class="wc-printer-suggestion" role="status" data-wc-printer-suggestion>
							<p>
								<?php
								echo esc_html(
									'' === $suggestion['seen']
										/* translators: %s: a printer brand. */
										? sprintf( __( 'The printer on this issuer seems to be made by %s.', 'waitcast' ), $suggestion['label'] )
										/* translators: 1: a printer brand, 2: what the issuer reported of the printer: its name, its USB vendor id. */
										: sprintf( __( 'The printer on this issuer seems to be made by %1$s (%2$s).', 'waitcast' ), $suggestion['label'], $suggestion['seen'] )
								);
								?>
								<?php esc_html_e( 'Use its brand? The fields change here, and nothing is kept until you save.', 'waitcast' ); ?>
							</p>
							<button type="button" class="wc-btn wc-btn-neutral" data-wc-printer-suggest="<?php echo esc_attr( $suggestion['id'] ); ?>">
								<?php echo $waitcast_icon( 'print' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<?php /* translators: %s: a printer brand. */ ?>
								<span><?php echo esc_html( sprintf( __( 'Use %s', 'waitcast' ), $suggestion['label'] ) ); ?></span>
							</button>
						</div>
					<?php endif; ?>
					<div class="wc-admin-field">
						<label for="waitcast-issuer-codepage-number"><?php esc_html_e( 'Table number', 'waitcast' ); ?></label>
						<input id="waitcast-issuer-codepage-number" class="small-text" type="number" name="<?php echo esc_attr( Printing::CODEPAGE_NUMBER ); ?>" value="<?php echo esc_attr( $values['print_codepage_number'] ); ?>" min="0" max="<?php echo esc_attr( (string) Printing::CODEPAGE_NUMBER_MAX ); ?>" step="1" <?php echo $waitcast_invalid( Printing::CODEPAGE_NUMBER ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<p class="description"><?php esc_html_e( 'The number this printer\'s manual gives the table above. Leave it empty for the usual one: 3 for code page 860 and 2 for 850.', 'waitcast' ); ?></p>
						<?php $waitcast_reason( Printing::CODEPAGE_NUMBER ); ?>
					</div>
					<fieldset class="wc-panel-choices" <?php echo $waitcast_invalid( Printing::COLUMNS ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<legend><?php esc_html_e( 'Characters per line', 'waitcast' ); ?></legend>
						<?php foreach ( Printing::COLUMN_COUNTS as $waitcast_columns ) : ?>
							<label>
								<input type="radio" name="<?php echo esc_attr( Printing::COLUMNS ); ?>" value="<?php echo esc_attr( (string) $waitcast_columns ); ?>" <?php checked( $values['print_columns'], $waitcast_columns ); ?>>
								<?php
								echo esc_html(
									0 === $waitcast_columns
										? __( 'The paper\'s (48 on 80 mm, 32 on 58 mm)', 'waitcast' )
										/* translators: %d: how many characters a printed line holds. */
										: sprintf( __( '%d characters', 'waitcast' ), $waitcast_columns )
								);
								?>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<p class="description"><?php esc_html_e( 'Some 80 mm printers hold 42. If the test print\'s lines break early or run past the edge, choose another.', 'waitcast' ); ?></p>
					<?php $waitcast_reason( Printing::COLUMNS ); ?>
					<fieldset class="wc-panel-choices" <?php echo $waitcast_invalid( Printing::QR ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<legend><?php esc_html_e( 'QR code', 'waitcast' ); ?></legend>
						<label>
							<input type="radio" name="<?php echo esc_attr( Printing::QR ); ?>" value="image" <?php checked( $values['print_qr'], 'image' ); ?>>
							<?php esc_html_e( 'Printed as an image (works on almost every printer)', 'waitcast' ); ?>
						</label>
						<label>
							<input type="radio" name="<?php echo esc_attr( Printing::QR ); ?>" value="printer" <?php checked( $values['print_qr'], 'printer' ); ?>>
							<?php esc_html_e( 'Drawn by the printer (faster, if the printer can)', 'waitcast' ); ?>
						</label>
					</fieldset>
					<p class="description"><?php esc_html_e( 'If the test print has no QR code, or a garbled one, print it as an image.', 'waitcast' ); ?></p>
					<?php $waitcast_reason( Printing::QR ); ?>
					<fieldset class="wc-panel-choices" <?php echo $waitcast_invalid( Printing::QR_SIZE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<legend><?php esc_html_e( 'QR code size', 'waitcast' ); ?></legend>
						<?php
						$waitcast_qr_sizes = array(
							'large'  => __( 'Large', 'waitcast' ),
							'medium' => __( 'Medium', 'waitcast' ),
							'small'  => __( 'Small (the least paper)', 'waitcast' ),
						);
						foreach ( Printing::QR_SIZES as $waitcast_qr_size ) :
							?>
							<label>
								<input type="radio" name="<?php echo esc_attr( Printing::QR_SIZE ); ?>" value="<?php echo esc_attr( $waitcast_qr_size ); ?>" <?php checked( $values['print_qr_size'], $waitcast_qr_size ); ?>>
								<?php echo esc_html( $waitcast_qr_sizes[ $waitcast_qr_size ] ); ?>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<p class="description"><?php esc_html_e( 'A smaller code uses less paper. Print the test paper and read its code with a phone before choosing a smaller size.', 'waitcast' ); ?></p>
					<?php $waitcast_reason( Printing::QR_SIZE ); ?>
					<p class="description"><?php esc_html_e( 'The text at the top of the paper is the location\'s Paper header, on its General tab.', 'waitcast' ); ?></p>
					<div class="wc-printer-setup">
						<?php if ( null !== $setup ) : ?>
							<p class="wc-printer-code" role="status">
								<span><?php esc_html_e( 'Setup code', 'waitcast' ); ?></span>
								<strong><?php echo esc_html( $setup['code'] ); ?></strong>
								<small>
									<?php
									/* translators: %s: a time of day. */
									echo esc_html( sprintf( __( 'The issuer asks for it now. Valid until %s, once.', 'waitcast' ), wp_date( (string) get_option( 'time_format' ), $setup['until'] ) ) );
									?>
								</small>
							</p>
						<?php endif; ?>
						<div class="wc-admin-printer-actions">
							<button type="submit" class="wc-btn wc-btn-neutral" form="waitcast-printer-setup">
								<?php echo $waitcast_icon( 'print' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<span><?php esc_html_e( 'Configure printer', 'waitcast' ); ?></span>
							</button>
							<?php
							foreach ( array(
								'ticket' => array( 'file-check', __( 'Print test', 'waitcast' ) ),
								'tables' => array( 'grid', __( 'Test tables', 'waitcast' ) ),
							) as $waitcast_paper => $waitcast_button ) :
								$waitcast_busy = $print_test['waiting'] && $waitcast_paper === $print_test['paper'];
								?>
							<button type="button" class="wc-btn wc-btn-neutral" data-wc-print-test-button="<?php echo esc_attr( $waitcast_paper ); ?>" data-wc-print-test-idle="<?php echo esc_attr( $waitcast_button[1] ); ?>" <?php disabled( ! $print_test['active'] ); ?>>
								<?php echo $waitcast_icon( $waitcast_button[0] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<span data-wc-print-test-label><?php echo esc_html( $waitcast_busy ? __( 'Printing…', 'waitcast' ) : $waitcast_button[1] ); ?></span>
							</button>
							<?php endforeach; ?>
						</div>
						<div
							class="wc-print-test"
							data-wc-print-test="<?php echo esc_attr( (string) $waitcast_id ); ?>"
							data-wc-print-test-waiting="<?php echo $print_test['waiting'] ? '1' : '0'; ?>"
							data-wc-print-test-paper="<?php echo esc_attr( $print_test['paper'] ); ?>"
							data-wc-print-test-busy="<?php esc_attr_e( 'Printing…', 'waitcast' ); ?>"
							data-wc-print-test-dirty="<?php esc_attr_e( 'Save the changes before testing: the test prints with the saved settings.', 'waitcast' ); ?>"
							data-wc-print-test-failed="<?php esc_attr_e( 'The test could not be sent now. Reload the page and try again.', 'waitcast' ); ?>"
						>
							<p class="description" data-wc-print-test-reason <?php echo '' === $print_test['reason'] ? 'hidden' : ''; ?>><?php echo esc_html( $print_test['reason'] ); ?></p>
							<p class="wc-print-test-result<?php echo '' === $print_test['status'] ? '' : esc_attr( ' is-' . $print_test['status'] ); ?>" role="status" data-wc-print-test-result><?php echo esc_html( $print_test['message'] ); ?></p>
						</div>
						<p class="description">
							<?php
							/* translators: %d: how many minutes a setup code is valid. */
							echo esc_html( sprintf( __( 'Opens the printer panel on the issuer and shows a code here to type there, valid for %d minutes and once. The panel also opens by holding the logo on the issuer for five seconds; it asks for a code too.', 'waitcast' ), (int) ( Printing::CODE_TTL / MINUTE_IN_SECONDS ) ) );
							?>
						</p>
						<p class="description"><?php esc_html_e( 'Print test asks the issuer to print the test paper with the saved settings, whatever the connection, and shows here what happened.', 'waitcast' ); ?></p>
					</div>
				</div>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-issuer-camera-title">
				<h2 id="waitcast-issuer-camera-title">
					<?php echo $waitcast_icon( 'scan' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Camera', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'The camera that reads a booking\'s QR code, where the device can read with its camera.', 'waitcast' ); ?></p>
				<fieldset class="wc-panel-choices" <?php echo $waitcast_invalid( 'camera' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
					<legend class="screen-reader-text"><?php esc_html_e( 'Camera', 'waitcast' ); ?></legend>
					<?php foreach ( $waitcast_cameras as $waitcast_camera => $waitcast_text ) : ?>
						<label>
							<input type="radio" name="camera" value="<?php echo esc_attr( $waitcast_camera ); ?>" <?php checked( $values['camera'], $waitcast_camera ); ?>>
							<?php echo esc_html( $waitcast_text ); ?>
						</label>
					<?php endforeach; ?>
				</fieldset>
				<?php $waitcast_reason( 'camera' ); ?>
				<label class="wc-toggle">
					<input type="checkbox" name="<?php echo esc_attr( Display::CAMERA_SWITCH ); ?>" value="1" <?php checked( $values['camera_switch'] ); ?>>
					<span class="wc-toggle-track" aria-hidden="true"></span>
					<span class="wc-toggle-label"><?php esc_html_e( 'Show a button that switches to the device\'s other camera while reading', 'waitcast' ); ?></span>
				</label>
			</section>
		</div>

		<aside class="wc-admin-side">
			<div class="wc-admin-card">
				<button type="submit" class="wc-btn wc-btn-primary">
					<?php echo $waitcast_icon( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Save issuer', 'waitcast' ); ?></span>
				</button>
			</div>
		</aside>
	</form>
	<form id="waitcast-printer-setup" method="post" action="<?php echo esc_url( DevicesPage::url( array( 'issuer' => $waitcast_id ) ) ); ?>">
		<?php wp_nonce_field( DevicesPage::NONCE, '_wpnonce', false ); ?>
		<input type="hidden" name="waitcast_action" value="printer">
		<input type="hidden" name="device" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
	</form>
</div>
