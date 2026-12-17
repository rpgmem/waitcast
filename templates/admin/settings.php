<?php
/**
 * WaitCast → the settings' sections: General, and Panel defaults and Device
 * rules, which are tabs of Devices (#562).
 * General ends with Privacy and the Encryption key card (#289), outside the
 * settings form: the card posts nothing, and only `manage_options` sees it.
 *
 * Printed by Admin\SettingsPage::render(), which hands it `$tab` (the open
 * tab), `$settings` (the stored settings) and `$status` (where the encryption
 * secret comes from). Each is a section of the WaitCast page (#92, #125); a form
 * section posts only its own fields, and the sanitizer keeps the others.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\Menu;
use WaitCast\Admin\SettingsPage;
use WaitCast\Admin\Theme;
use WaitCast\Content\Posts;
use WaitCast\Devices\Page as DevicePage;
use WaitCast\Follow\Survey;
use WaitCast\Icons;
use WaitCast\Panel\Voice;
use WaitCast\Privacy\Encryption;
use WaitCast\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var string $tab
 * @var array{seen_interval: int, issue_rate: int, book_rate: int, revoke_idle: int, panel_names: bool, call_desk: string, call_alone: string, wake_text: string, chime: string, post_image: int, dark_mode: string, logo: int, logo_source: string, pause_reasons: list<array{id: string, label: string}>, wait_target: int, survey: bool, weather_minutes: int, call_volume: int, content_volume: int, loading_logo: bool, follow_accent: string} $settings
 * @var array{own: bool, previous: bool, ignored: list<string>}     $status
 * @var list<array{location: string, panels: array<int, string>}> $panels
 */
$waitcast_state = SettingsPage::keyState( $status );
$waitcast_name  = Settings::OPTION;
$waitcast_voice = Voice::phrases();
$waitcast_form  = SettingsPage::tabs()[ $tab ];
?>
<div class="wc-section">
	<?php
	// Panel defaults and Device rules are tabs of Devices (#562): the
	// title is their parent's.
	$waitcast_title = Menu::sections()[ Menu::lit( $tab ) ];
	?>
	<h2 class="wc-admin-title wc-section-title">
		<?php echo Icons::svg( $waitcast_title['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php echo esc_html( $waitcast_title['label'] ); ?></span>
	</h2>
	<?php
	$waitcast_tab_of = $tab;
	require __DIR__ . '/partials/section-tabs.php';
	?>
	<?php
	// Outside WordPress's Settings menu, the Settings API's notices ("Settings
	// saved." and the refusals of SettingsPage::sanitize()) are the screen's
	// to print (#64).
	settings_errors();
	?>

	<div class="wc-admin-layout">
		<div class="wc-admin-main">
			<?php if ( $waitcast_form ) : ?>
			<form id="waitcast-settings" class="wc-admin-stack" method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( SettingsPage::GROUP ); ?>
			<?php endif; ?>
			<?php if ( SettingsPage::TAB_GENERAL === $tab ) : ?>
				<?php
				$waitcast_ffc   = Theme::ffcControls();
				$waitcast_mode  = Theme::mode();
				$waitcast_modes = array(
					'off'  => __( 'Off', 'waitcast' ),
					'on'   => __( 'On', 'waitcast' ),
					'auto' => __( 'Auto', 'waitcast' ),
				);
				?>
			<section class="wc-admin-card">
				<h2>
					<?php echo Icons::svg( 'settings' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Appearance', 'waitcast' ); ?></span>
				</h2>
				<fieldset class="wc-admin-field">
					<legend><?php esc_html_e( 'Dark Mode', 'waitcast' ); ?></legend>
					<div class="wc-segmented">
						<?php foreach ( $waitcast_modes as $waitcast_value => $waitcast_label ) : ?>
						<label class="wc-segmented-option">
							<input type="radio" name="<?php echo esc_attr( $waitcast_name ); ?>[dark_mode]" value="<?php echo esc_attr( $waitcast_value ); ?>" <?php checked( $waitcast_mode, $waitcast_value ); ?> <?php disabled( $waitcast_ffc ); ?>>
							<span class="wc-segmented-label"><?php echo esc_html( $waitcast_label ); ?></span>
						</label>
						<?php endforeach; ?>
					</div>
					<p class="description">
						<?php
						echo esc_html(
							$waitcast_ffc
								? __( 'Controlled by Free Form Certificate: WaitCast follows its Dark Mode, in FFC Settings → General.', 'waitcast' )
								: __( 'The WaitCast screens of the WordPress admin. Auto follows the device\'s preference.', 'waitcast' )
						);
						?>
					</p>
				</fieldset>
			</section>
				<?php
				$waitcast_site_logo = DevicePage::siteLogo();
				$waitcast_custom    = Settings::LOGO_CUSTOM === $settings['logo_source'];
				$waitcast_logo      = $settings['logo'] > 0 ? wp_get_attachment_image_url( $settings['logo'], 'medium' ) : false;
				$waitcast_logo_src  = is_string( $waitcast_logo ) ? $waitcast_logo : '';
				$waitcast_sources   = array(
					Settings::LOGO_SITE   => __( 'The site\'s logo', 'waitcast' ),
					Settings::LOGO_CUSTOM => __( 'Custom', 'waitcast' ),
				);
				?>
			<section class="wc-admin-card" data-wc-panes>
				<h2>
					<?php echo Icons::svg( 'logo' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Logo', 'waitcast' ); ?></span>
				</h2>
				<fieldset class="wc-admin-field">
					<legend><?php esc_html_e( 'The logo panels and issuers show', 'waitcast' ); ?></legend>
					<div class="wc-segmented">
						<?php foreach ( $waitcast_sources as $waitcast_value => $waitcast_label ) : ?>
						<label class="wc-segmented-option">
							<input type="radio" name="<?php echo esc_attr( $waitcast_name ); ?>[logo_source]" value="<?php echo esc_attr( $waitcast_value ); ?>" <?php checked( $settings['logo_source'], $waitcast_value ); ?> data-wc-pane-switch>
							<span class="wc-segmented-label"><?php echo esc_html( $waitcast_label ); ?></span>
						</label>
						<?php endforeach; ?>
					</div>
					<p class="description"><?php esc_html_e( 'Switching keeps the custom image, so you can go back to it without choosing it again.', 'waitcast' ); ?></p>
				</fieldset>
				<div data-wc-pane="<?php echo esc_attr( Settings::LOGO_SITE ); ?>" <?php echo $waitcast_custom ? 'hidden' : ''; ?>>
					<figure class="wc-admin-image is-logo">
						<?php if ( '' !== $waitcast_site_logo ) : ?>
						<img src="<?php echo esc_url( $waitcast_site_logo ); ?>" alt="">
						<?php endif; ?>
						<figcaption><?php echo esc_html( '' === $waitcast_site_logo ? __( 'The site has no logo or icon: panels and issuers show none.', 'waitcast' ) : __( 'The theme\'s logo, or else the site icon.', 'waitcast' ) ); ?></figcaption>
					</figure>
				</div>
				<div data-wc-pane="<?php echo esc_attr( Settings::LOGO_CUSTOM ); ?>" data-wc-image-field="logo" <?php echo $waitcast_custom ? '' : 'hidden'; ?>>
					<figure class="wc-admin-image is-logo">
						<img src="<?php echo esc_url( $waitcast_logo_src ); ?>" alt="" data-wc-image-preview <?php echo '' === $waitcast_logo_src ? 'hidden' : ''; ?>>
						<figcaption>
							<span data-wc-image-label="fallback" <?php echo $settings['logo'] > 0 ? 'hidden' : ''; ?>><?php esc_html_e( 'No image chosen yet: panels and issuers keep the site\'s logo.', 'waitcast' ); ?></span>
							<span data-wc-image-label="chosen" <?php echo $settings['logo'] > 0 ? '' : 'hidden'; ?>><?php esc_html_e( 'An image from the Media Library', 'waitcast' ); ?></span>
						</figcaption>
					</figure>
					<input type="hidden" name="<?php echo esc_attr( $waitcast_name ); ?>[logo]" value="<?php echo esc_attr( (string) $settings['logo'] ); ?>" data-wc-image-input>
					<div class="wc-admin-actions">
						<button type="button" class="wc-btn wc-btn-neutral" data-wc-image-choose data-wc-frame-title="<?php esc_attr_e( 'Logo', 'waitcast' ); ?>" data-wc-frame-button="<?php esc_attr_e( 'Use this image', 'waitcast' ); ?>">
							<?php echo Icons::svg( 'image-plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Choose an image', 'waitcast' ); ?></span>
						</button>
					</div>
					<p class="description"><?php esc_html_e( 'A JPG, PNG or WebP. Panels and issuers read it when they load their page.', 'waitcast' ); ?></p>
				</div>
				<div class="wc-admin-field">
					<input type="hidden" name="<?php echo esc_attr( $waitcast_name ); ?>[loading_logo]" value="0">
					<label class="wc-toggle" for="waitcast-loading-logo">
						<input id="waitcast-loading-logo" type="checkbox" name="<?php echo esc_attr( $waitcast_name ); ?>[loading_logo]" value="1" <?php checked( $settings['loading_logo'] ); ?>>
						<span class="wc-toggle-track" aria-hidden="true"></span>
						<span class="wc-toggle-label"><?php esc_html_e( 'Show this logo on a panel\'s loading screen', 'waitcast' ); ?></span>
					</label>
					<p class="description"><?php esc_html_e( 'Off, a panel shows WaitCast\'s mark while it loads.', 'waitcast' ); ?></p>
				</div>
			</section>
			<section class="wc-admin-card">
				<h2>
					<?php echo Icons::svg( 'user-clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Pause reasons', 'waitcast' ); ?></span>
				</h2>
				<div class="wc-admin-field">
					<label for="waitcast-pause-reasons"><?php esc_html_e( 'Reasons an operator picks on Pause', 'waitcast' ); ?></label>
					<textarea id="waitcast-pause-reasons" class="large-text" rows="6" required name="<?php echo esc_attr( $waitcast_name ); ?>[pause_reasons]"><?php echo esc_textarea( implode( "\n", array_column( $settings['pause_reasons'], 'label' ) ) ); ?></textarea>
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: how many reasons at most, 2: how many characters at most. */
								__( 'One per line, in the order the console shows them; at most %1$d, of up to %2$d characters each. Each pause keeps the reason as it was named, so renaming a line leaves earlier pauses under the old name.', 'waitcast' ),
								Settings::PAUSE_REASONS_MAX,
								Settings::PAUSE_REASON_MAX
							)
						);
						?>
					</p>
				</div>
			</section>
			<section class="wc-admin-card">
				<h2>
					<?php echo Icons::svg( 'chart' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Wait target', 'waitcast' ); ?></span>
				</h2>
				<div class="wc-admin-field">
					<label for="waitcast-wait-target"><?php esc_html_e( 'Wait target (minutes)', 'waitcast' ); ?></label>
					<input id="waitcast-wait-target" class="small-text" type="number" required name="<?php echo esc_attr( $waitcast_name ); ?>[wait_target]" value="<?php echo esc_attr( (string) $settings['wait_target'] ); ?>" min="<?php echo esc_attr( (string) Settings::WAIT_TARGET_MIN ); ?>" max="<?php echo esc_attr( (string) Settings::WAIT_TARGET_MAX ); ?>" step="1">
					<p class="description">
						<?php
						/* translators: 1: lowest value, 2: highest value. */
						echo esc_html( sprintf( __( 'A ticket called within this time from its issue counts as within target in the reports. A service can set its own on its location\'s Queues and services tab. A day is counted with the target in force when the daily job closes it. From %1$d to %2$d.', 'waitcast' ), Settings::WAIT_TARGET_MIN, Settings::WAIT_TARGET_MAX ) );
						?>
					</p>
				</div>
			</section>
			<section class="wc-admin-card">
				<h2>
					<?php echo Icons::svg( 'ticket' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Follow page', 'waitcast' ); ?></span>
				</h2>
				<div class="wc-admin-field">
					<label for="waitcast-follow-accent"><?php esc_html_e( 'Accent colour', 'waitcast' ); ?></label>
					<input id="waitcast-follow-accent" type="color" name="<?php echo esc_attr( $waitcast_name ); ?>[follow_accent]" value="<?php echo esc_attr( $settings['follow_accent'] ); ?>">
					<p class="description"><?php esc_html_e( 'The colour of a ticket whose service has no colour of its own, and of the card shown when a link can no longer be followed. The text on it turns white or black, whichever reads better.', 'waitcast' ); ?></p>
				</div>
			</section>
			<section class="wc-admin-card">
				<h2>
					<?php echo Icons::svg( 'award' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Satisfaction survey', 'waitcast' ); ?></span>
				</h2>
				<div class="wc-admin-field">
					<input type="hidden" name="<?php echo esc_attr( $waitcast_name ); ?>[survey]" value="0">
					<label class="wc-toggle" for="waitcast-survey">
						<input id="waitcast-survey" type="checkbox" name="<?php echo esc_attr( $waitcast_name ); ?>[survey]" value="1" <?php checked( $settings['survey'] ); ?>>
						<span class="wc-toggle-track" aria-hidden="true"></span>
						<span class="wc-toggle-label"><?php esc_html_e( 'Ask for a score on the follow page once the service is finished', 'waitcast' ); ?></span>
					</label>
					<p class="description">
						<?php
						/* translators: %d: days a comment is kept. */
						echo esc_html( sprintf( __( 'A score from 1 (very bad) to 5 (very good), with an optional comment, given once per ticket on the day it was issued. It carries no name; it is tied to the service, the desk and the operator who called the ticket. Comments are kept for %d days, scores for good.', 'waitcast' ), Survey::COMMENT_DAYS ) );
						?>
					</p>
				</div>
			</section>
			<?php elseif ( SettingsPage::TAB_DEVICES === $tab ) : ?>
			<section class="wc-admin-card">
				<h2>
					<?php echo Icons::svg( 'gauge' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Device rules', 'waitcast' ); ?></span>
				</h2>
				<div class="wc-admin-field">
					<label for="waitcast-seen-interval"><?php esc_html_e( 'Device health interval (seconds)', 'waitcast' ); ?></label>
					<input id="waitcast-seen-interval" class="small-text" type="number" required name="<?php echo esc_attr( $waitcast_name ); ?>[seen_interval]" value="<?php echo esc_attr( (string) $settings['seen_interval'] ); ?>" min="<?php echo esc_attr( (string) Settings::SEEN_INTERVAL_MIN ); ?>" max="<?php echo esc_attr( (string) Settings::SEEN_INTERVAL_MAX ); ?>" step="1">
					<p class="description">
						<?php
						/* translators: 1: lowest value, 2: highest value. */
						echo esc_html( sprintf( __( 'How often a device\'s "last seen" time is written. A device counts as online while it was seen within twice this time. From %1$d to %2$d.', 'waitcast' ), Settings::SEEN_INTERVAL_MIN, Settings::SEEN_INTERVAL_MAX ) );
						?>
					</p>
				</div>
				<div class="wc-admin-field">
					<label for="waitcast-issue-rate"><?php esc_html_e( 'Tickets per minute per issuer', 'waitcast' ); ?></label>
					<input id="waitcast-issue-rate" class="small-text" type="number" required name="<?php echo esc_attr( $waitcast_name ); ?>[issue_rate]" value="<?php echo esc_attr( (string) $settings['issue_rate'] ); ?>" min="<?php echo esc_attr( (string) Settings::ISSUE_RATE_MIN ); ?>" max="<?php echo esc_attr( (string) Settings::ISSUE_RATE_MAX ); ?>" step="1">
					<p class="description">
						<?php
						/* translators: 1: lowest value, 2: highest value. */
						echo esc_html( sprintf( __( 'The most attempts one issuer may make in a minute; a refused attempt counts too. From %1$d to %2$d.', 'waitcast' ), Settings::ISSUE_RATE_MIN, Settings::ISSUE_RATE_MAX ) );
						?>
					</p>
				</div>
				<div class="wc-admin-field">
					<label for="waitcast-book-rate"><?php esc_html_e( 'Bookings per hour per issuer', 'waitcast' ); ?></label>
					<input id="waitcast-book-rate" class="small-text" type="number" required name="<?php echo esc_attr( $waitcast_name ); ?>[book_rate]" value="<?php echo esc_attr( (string) $settings['book_rate'] ); ?>" min="<?php echo esc_attr( (string) Settings::BOOK_RATE_MIN ); ?>" max="<?php echo esc_attr( (string) Settings::BOOK_RATE_MAX ); ?>" step="1">
					<p class="description">
						<?php
						/* translators: 1: lowest value, 2: highest value. */
						echo esc_html( sprintf( __( 'The most booking attempts one issuer that books may make in an hour; a refused attempt counts too. The calendar keeps its own limit per person. From %1$d to %2$d.', 'waitcast' ), Settings::BOOK_RATE_MIN, Settings::BOOK_RATE_MAX ) );
						?>
					</p>
				</div>
				<div class="wc-admin-field">
					<label for="waitcast-revoke-idle"><?php esc_html_e( 'Revoke a device not seen for (days)', 'waitcast' ); ?></label>
					<input id="waitcast-revoke-idle" class="small-text" type="number" required name="<?php echo esc_attr( $waitcast_name ); ?>[revoke_idle]" value="<?php echo esc_attr( (string) $settings['revoke_idle'] ); ?>" min="<?php echo esc_attr( (string) Settings::REVOKE_IDLE_MIN ); ?>" max="<?php echo esc_attr( (string) Settings::REVOKE_IDLE_MAX ); ?>" step="1">
					<p class="description">
						<?php
						/* translators: 1: lowest value, 2: highest value. */
						echo esc_html( sprintf( __( 'The daily job revokes an issuer or a panel that has not reached the site for this many days, as if a manager had revoked it: a lost or stolen device that was switched off stops working without anyone remembering it. Pairing it again takes a new code. Raise it before a long closure, such as a school break. From %1$d to %2$d.', 'waitcast' ), Settings::REVOKE_IDLE_MIN, Settings::REVOKE_IDLE_MAX ) );
						?>
					</p>
				</div>
			</section>
			<?php elseif ( SettingsPage::TAB_PANELS === $tab ) : ?>
			<section class="wc-admin-card">
				<h2>
					<?php echo Icons::svg( 'layout' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Panel defaults', 'waitcast' ); ?></span>
				</h2>
				<div class="wc-admin-field">
					<input type="hidden" name="<?php echo esc_attr( $waitcast_name ); ?>[panel_names]" value="0">
					<label class="wc-toggle" for="waitcast-panel-names">
						<input id="waitcast-panel-names" type="checkbox" name="<?php echo esc_attr( $waitcast_name ); ?>[panel_names]" value="1" <?php checked( $settings['panel_names'] ); ?>>
						<span class="wc-toggle-track" aria-hidden="true"></span>
						<span class="wc-toggle-label"><?php esc_html_e( 'Show names on panels', 'waitcast' ); ?></span>
					</label>
					<p class="description"><?php esc_html_e( 'Panels show the ticket only. On, they also show the first name and the initials of the surnames ("Maria S. O."). Each panel can say otherwise.', 'waitcast' ); ?></p>
				</div>
				<div class="wc-admin-field">
					<label for="waitcast-weather-minutes"><?php esc_html_e( 'Keep the weather for (minutes)', 'waitcast' ); ?></label>
					<input id="waitcast-weather-minutes" class="small-text" type="number" required name="<?php echo esc_attr( $waitcast_name ); ?>[weather_minutes]" value="<?php echo esc_attr( (string) $settings['weather_minutes'] ); ?>" min="<?php echo esc_attr( (string) Settings::WEATHER_MINUTES_MIN ); ?>" max="<?php echo esc_attr( (string) Settings::WEATHER_MINUTES_MAX ); ?>" step="1">
					<p class="description">
						<?php
						/* translators: 1: lowest value, 2: highest value. */
						echo esc_html( sprintf( __( 'Panels show the weather of their location\'s coordinates (Locations → General → Weather), and each panel can turn it off. The site keeps the forecast this long before asking Open-Meteo again, in the background; a forecast twice as old, and at least three hours old, is no longer shown. From %1$d to %2$d.', 'waitcast' ), Settings::WEATHER_MINUTES_MIN, Settings::WEATHER_MINUTES_MAX ) );
						?>
					</p>
				</div>
			</section>
			<section class="wc-admin-card" data-wc-sound data-wc-sound-gap="<?php echo esc_attr( (string) Settings::CONTENT_GAP ); ?>" data-wc-sound-code="<?php echo esc_attr_x( 'A012', 'the ticket of a test call', 'waitcast' ); ?>">
				<h2>
					<?php echo Icons::svg( 'megaphone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Sound', 'waitcast' ); ?></span>
				</h2>
				<p class="description">
					<?php
					/* translators: %d: how many points the content stays below the chime. */
					echo esc_html( sprintf( __( 'For every panel. The voice is the reference: set the panel\'s TV or speaker by ear on the voice, then the chime and the content follow it, the content at least %d points below the chime. Emergency tones always play at 100%%. The content pauses during each call and resumes after it. A panel reads these when it loads its page.', 'waitcast' ), Settings::CONTENT_GAP ) );
					?>
				</p>
				<div class="wc-admin-field" data-wc-sound-where>
					<label for="waitcast-sound-target"><?php esc_html_e( 'Play the tests on', 'waitcast' ); ?></label>
					<select id="waitcast-sound-target" data-wc-sound-target>
						<option value=""><?php esc_html_e( 'This computer', 'waitcast' ); ?></option>
						<?php foreach ( $panels as $waitcast_group ) : ?>
							<optgroup label="<?php echo esc_attr( $waitcast_group['location'] ); ?>">
								<?php foreach ( $waitcast_group['panels'] as $waitcast_panel_id => $waitcast_panel_label ) : ?>
									<option value="<?php echo esc_attr( (string) $waitcast_panel_id ); ?>"><?php echo esc_html( $waitcast_panel_label ); ?></option>
								<?php endforeach; ?>
							</optgroup>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Each Test plays one sound at the level its row shows now, saved or not. On a panel it plays at the panel\'s next request, within seconds; stand by the TV or speaker and set the device by the voice first. The content is tested on a panel only, with ten seconds from the middle of a music track it has downloaded.', 'waitcast' ); ?></p>
					<p class="wc-sound-status" data-wc-sound-status role="status" aria-live="polite" hidden
						data-sent="<?php esc_attr_e( 'Sent. The panel plays it at its next request; if it shows its sound button, tap the screen once.', 'waitcast' ); ?>"
						data-failed="<?php esc_attr_e( 'The test could not be sent. Reload the page and try again.', 'waitcast' ); ?>"
						data-local="<?php esc_attr_e( 'The content can only be tested on a panel.', 'waitcast' ); ?>"></p>
				</div>
				<div class="wc-admin-field">
					<span class="wc-sound-label"><?php esc_html_e( 'Emergency tones', 'waitcast' ); ?></span>
					<strong class="wc-sound-value">100%</strong>
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline wc-sound-test" data-wc-sound-test="emergency">
						<?php echo Icons::svg( 'bell' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Test', 'waitcast' ); ?></span>
					</button>
					<p class="description"><?php esc_html_e( 'Fixed: an emergency is always the loudest sound of a panel.', 'waitcast' ); ?></p>
				</div>
				<div class="wc-admin-field">
					<span class="wc-sound-label"><?php esc_html_e( 'Voice', 'waitcast' ); ?></span>
					<strong class="wc-sound-value">100%</strong>
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline wc-sound-test" data-wc-sound-test="voice">
						<?php echo Icons::svg( 'bell' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Test', 'waitcast' ); ?></span>
					</button>
					<p class="description"><?php esc_html_e( 'Fixed: the voice is the device\'s own and can only be lowered, so it plays at full volume and the panel\'s TV or speaker is set by it.', 'waitcast' ); ?></p>
				</div>
				<div class="wc-admin-field">
					<label for="waitcast-chime-volume"><?php esc_html_e( 'Chime volume', 'waitcast' ); ?></label>
					<input id="waitcast-chime-volume" class="wc-sound-range" type="range" data-wc-sound-chime name="<?php echo esc_attr( $waitcast_name ); ?>[call_volume]" value="<?php echo esc_attr( (string) $settings['call_volume'] ); ?>" min="<?php echo esc_attr( (string) Settings::CHIME_VOLUME_MIN ); ?>" max="<?php echo esc_attr( (string) Settings::CHIME_VOLUME_MAX ); ?>" step="1">
					<output class="wc-sound-value" for="waitcast-chime-volume" data-wc-sound-show="chime"><?php echo esc_html( $settings['call_volume'] . '%' ); ?></output>
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline wc-sound-test" data-wc-sound-test="chime">
						<?php echo Icons::svg( 'bell' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Test', 'waitcast' ); ?></span>
					</button>
					<p class="description">
						<?php
						/* translators: 1: lowest value, 2: highest value, both in percent. */
						echo esc_html( sprintf( __( 'From %1$d%% to %2$d%%.', 'waitcast' ), Settings::CHIME_VOLUME_MIN, Settings::CHIME_VOLUME_MAX ) );
						?>
					</p>
				</div>
				<div class="wc-admin-field">
					<label for="waitcast-content-volume"><?php esc_html_e( 'Content volume (music and videos with sound)', 'waitcast' ); ?></label>
					<input id="waitcast-content-volume" class="wc-sound-range" type="range" data-wc-sound-content name="<?php echo esc_attr( $waitcast_name ); ?>[content_volume]" value="<?php echo esc_attr( (string) $settings['content_volume'] ); ?>" min="<?php echo esc_attr( (string) Settings::CONTENT_VOLUME_MIN ); ?>" max="<?php echo esc_attr( (string) Settings::CONTENT_VOLUME_MAX ); ?>" step="1">
					<output class="wc-sound-value" for="waitcast-content-volume" data-wc-sound-show="content"><?php echo esc_html( $settings['content_volume'] . '%' ); ?></output>
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline wc-sound-test" data-wc-sound-test="content">
						<?php echo Icons::svg( 'bell' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Test', 'waitcast' ); ?></span>
					</button>
					<p class="description">
						<?php
						/* translators: 1: lowest value in percent, 2: the highest value the chime volume allows now, in percent, 3: the points between the chime and the content. */
						$waitcast_cap = __( 'From %1$d%% up to %2$s%% now: the chime volume minus %3$d.', 'waitcast' );
						echo wp_kses(
							sprintf( esc_html( $waitcast_cap ), Settings::CONTENT_VOLUME_MIN, '<span data-wc-sound-show="cap">' . esc_html( (string) Settings::contentCap( $settings['call_volume'] ) ) . '</span>', Settings::CONTENT_GAP ),
							array( 'span' => array( 'data-wc-sound-show' => true ) )
						);
						?>
					</p>
					<p class="wc-sound-notice" data-wc-sound-lowered hidden>
						<?php
						/* translators: 1: the content volume, in percent, 2: the points between the chime and the content. */
						$waitcast_lowered = __( 'The content was lowered to %1$s%% to stay %2$d points below the chime.', 'waitcast' );
						echo wp_kses(
							sprintf( esc_html( $waitcast_lowered ), '<span data-wc-sound-show="content-plain"></span>', Settings::CONTENT_GAP ),
							array( 'span' => array( 'data-wc-sound-show' => true ) )
						);
						?>
					</p>
				</div>
				<h3><?php esc_html_e( 'Phrases and chime', 'waitcast' ); ?></h3>
				<p class="description">
					<?php
					/* translators: 1: the ticket token, 2: the desk token, 3: the service token. */
					echo esc_html( sprintf( __( 'What a panel says when it calls a ticket. %1$s is the ticket\'s code and must stay; %2$s is the desk and %3$s the service. Leave a field empty for the default. A panel reads these when it loads its page.', 'waitcast' ), '{{ticket}}', '{{counter}}', '{{service}}' ) );
					?>
				</p>
				<div class="wc-admin-field">
					<label for="waitcast-call-desk"><?php esc_html_e( 'A call with a desk', 'waitcast' ); ?></label>
					<input id="waitcast-call-desk" class="regular-text" type="text" maxlength="<?php echo esc_attr( (string) Voice::PHRASE_MAX ); ?>" name="<?php echo esc_attr( $waitcast_name ); ?>[call_desk]" value="<?php echo esc_attr( $settings['call_desk'] ); ?>" placeholder="<?php echo esc_attr( $waitcast_voice['desk'] ); ?>">
				</div>
				<div class="wc-admin-field">
					<label for="waitcast-call-alone"><?php esc_html_e( 'A call without a desk', 'waitcast' ); ?></label>
					<input id="waitcast-call-alone" class="regular-text" type="text" maxlength="<?php echo esc_attr( (string) Voice::PHRASE_MAX ); ?>" name="<?php echo esc_attr( $waitcast_name ); ?>[call_alone]" value="<?php echo esc_attr( $settings['call_alone'] ); ?>" placeholder="<?php echo esc_attr( $waitcast_voice['alone'] ); ?>">
				</div>
				<div class="wc-admin-field">
					<label for="waitcast-wake-text"><?php esc_html_e( 'New-ticket alert', 'waitcast' ); ?></label>
					<input id="waitcast-wake-text" class="regular-text" type="text" maxlength="<?php echo esc_attr( (string) Voice::PHRASE_MAX ); ?>" name="<?php echo esc_attr( $waitcast_name ); ?>[wake_text]" value="<?php echo esc_attr( $settings['wake_text'] ); ?>" placeholder="<?php echo esc_attr( Voice::wakeDefault() ); ?>" aria-describedby="waitcast-wake-text-help">
					<p id="waitcast-wake-text-help" class="description"><?php esc_html_e( 'What the card shows and the voice reads when a panel\'s idle queues receive a ticket. Empty uses the default.', 'waitcast' ); ?></p>
				</div>
				<div class="wc-admin-field">
					<label for="waitcast-chime"><?php esc_html_e( 'Chime (address of an audio file)', 'waitcast' ); ?></label>
					<input id="waitcast-chime" class="regular-text" type="url" name="<?php echo esc_attr( $waitcast_name ); ?>[chime]" value="<?php echo esc_attr( $settings['chime'] ); ?>" placeholder="<?php echo esc_attr( home_url( '/wp-content/uploads/chime.mp3' ) ); ?>">
					<p class="description"><?php esc_html_e( 'An MP3 or OGG on this site, such as one uploaded to the Media Library. Empty plays the built-in chime.', 'waitcast' ); ?></p>
				</div>
			</section>
				<?php
				$waitcast_builtin = Posts::builtInUrl();
				$waitcast_chosen  = $settings['post_image'] > 0 ? wp_get_attachment_image_url( $settings['post_image'], 'medium' ) : false;
				?>
			<section class="wc-admin-card" data-wc-image-field="post_image">
				<h2>
					<?php echo Icons::svg( 'news' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Default post image', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'A post without a featured image shows this image on a panel. Choose one from the Media Library, or keep the built-in image.', 'waitcast' ); ?></p>
				<figure class="wc-admin-image">
					<img src="<?php echo esc_url( is_string( $waitcast_chosen ) ? $waitcast_chosen : $waitcast_builtin ); ?>" alt="" data-wc-image-preview>
					<figcaption data-wc-image-caption>
						<span data-wc-image-label="fallback" <?php echo $settings['post_image'] > 0 ? 'hidden' : ''; ?>><?php esc_html_e( 'The built-in image', 'waitcast' ); ?></span>
						<span data-wc-image-label="chosen" <?php echo $settings['post_image'] > 0 ? '' : 'hidden'; ?>><?php esc_html_e( 'An image from the Media Library', 'waitcast' ); ?></span>
					</figcaption>
				</figure>
				<input type="hidden" name="<?php echo esc_attr( $waitcast_name ); ?>[post_image]" value="<?php echo esc_attr( (string) $settings['post_image'] ); ?>" data-wc-image-input>
				<div class="wc-admin-actions">
					<button type="button" class="wc-btn wc-btn-neutral" data-wc-image-choose data-wc-frame-title="<?php esc_attr_e( 'Default post image', 'waitcast' ); ?>" data-wc-frame-button="<?php esc_attr_e( 'Use this image', 'waitcast' ); ?>">
						<?php echo Icons::svg( 'image-plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Choose an image', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-caution" data-wc-image-reset <?php echo $settings['post_image'] > 0 ? '' : 'hidden'; ?>>
						<?php echo Icons::svg( 'restore' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Use the built-in image', 'waitcast' ); ?></span>
					</button>
				</div>
				<p class="description"><?php esc_html_e( 'A JPG, PNG or WebP. The change reaches the panels when you save.', 'waitcast' ); ?></p>
			</section>
			<?php endif; ?>
			<?php if ( $waitcast_form ) : ?>
			</form>
			<?php endif; ?>
			<?php if ( SettingsPage::TAB_GENERAL === $tab && current_user_can( 'manage_options' ) ) : ?>
			<h2 class="wc-settings-group" id="waitcast-privacy">
				<?php echo Icons::svg( 'shield' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Privacy', 'waitcast' ); ?></span>
			</h2>
			<section class="wc-admin-card" id="waitcast-key" aria-labelledby="waitcast-key-title">
				<h2 id="waitcast-key-title">
					<?php echo Icons::svg( 'encryption' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Encryption key', 'waitcast' ); ?></span>
					<span class="wc-admin-badge <?php echo esc_attr( $waitcast_state['configured'] ? 'is-success' : 'is-warning' ); ?>" data-wc-key-badge><?php echo esc_html( $waitcast_state['badge'] ); ?></span>
				</h2>
				<div class="wc-admin-state is-<?php echo esc_attr( $waitcast_state['level'] ); ?>" data-wc-key-state>
					<?php echo Icons::svg( 'success' === $waitcast_state['level'] ? 'success' : 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<div>
						<p class="wc-admin-state-title"><?php echo esc_html( $waitcast_state['title'] ); ?></p>
						<?php foreach ( $waitcast_state['lines'] as $waitcast_line ) : ?>
							<p><?php echo esc_html( $waitcast_line ); ?></p>
						<?php endforeach; ?>
					</div>
				</div>

				<h3><?php esc_html_e( 'A new key', 'waitcast' ); ?></h3>
				<p><?php esc_html_e( 'This line is made in your browser and never sent to the site. Copy it into wp-config.php, above the line that says "That\'s all, stop editing!".', 'waitcast' ); ?></p>
				<label class="screen-reader-text" for="waitcast-key-line"><?php esc_html_e( 'A line to paste into wp-config.php', 'waitcast' ); ?></label>
				<textarea id="waitcast-key-line" class="wc-admin-code" rows="2" readonly spellcheck="false" data-wc-key-line></textarea>
				<div class="wc-admin-actions">
					<button type="button" class="wc-btn wc-btn-neutral" data-wc-key-copy>
						<?php echo Icons::svg( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Copy', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-neutral" data-wc-key-generate>
						<?php echo Icons::svg( 'sync' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Generate another', 'waitcast' ); ?></span>
					</button>
					<span class="wc-admin-note" data-wc-key-note role="status"></span>
				</div>

				<h3><?php esc_html_e( 'Rotating the key', 'waitcast' ); ?></h3>
				<ol class="wc-admin-steps">
					<li>
						<?php
						/* translators: 1: the key's constant, 2: the previous key's constant. */
						echo esc_html( sprintf( __( 'In wp-config.php, rename %1$s to %2$s, keeping its value.', 'waitcast' ), Encryption::KEY_CONSTANT, Encryption::PREVIOUS_CONSTANT ) );
						?>
					</li>
					<li>
						<?php
						/* translators: %s: the key's constant. */
						echo esc_html( sprintf( __( 'Add a new %s with the line above.', 'waitcast' ), Encryption::KEY_CONSTANT ) );
						?>
					</li>
					<li>
						<?php
						/* translators: %s: the previous key's constant. */
						echo esc_html( sprintf( __( 'After 30 days, when the last ticket written with the old key is gone, remove %s.', 'waitcast' ), Encryption::PREVIOUS_CONSTANT ) );
						?>
					</li>
				</ol>
				<p class="description"><?php esc_html_e( 'No migration is needed: a ticket lives 30 days, and names are read with the current key, then the previous one, then the salt. Moving from the salt to an own key needs only step 2. Keep the key somewhere safe: without it, the names of the last 30 days cannot be read.', 'waitcast' ); ?></p>
			</section>
			<?php endif; ?>
		</div>

		<aside class="wc-admin-side">
			<?php if ( $waitcast_form ) : ?>
				<div class="wc-admin-card">
					<button type="submit" form="waitcast-settings" class="wc-btn wc-btn-primary">
						<?php echo Icons::svg( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Save settings', 'waitcast' ); ?></span>
					</button>
				</div>
			<?php endif; ?>
		</aside>
	</div>
</div>
