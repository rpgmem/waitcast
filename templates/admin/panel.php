<?php
/**
 * WaitCast → Devices → a panel's configuration (#50).
 *
 * Printed by Admin\DevicesPage::render(), which hands it `$device` (the
 * panel's row), `$location` (its location's name), `$values` (what the form
 * shows), `$layouts` (id => description), `$themes` (id => name), `$queues` (the location's queues,
 * id => name), `$card` (the diagnostic card it shows, #292), `$notice`,
 * `$others` (the other active panels by location, #287), `$errors` and
 * `$old`.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\TransferList;
use WaitCast\Model\QueueTerm;
use WaitCast\Panel\Config;
use WaitCast\Panel\Diagnostics;
use WaitCast\Settings;
use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array<string, mixed> $device
 * @var string $location
 * @var array{layout: string, theme: string, orientation: string, accent: string, background: string, next_count: string, repeat: string, highlight: string, names: string, logo: bool, clock: bool, weather: bool, track_title: bool, track_artist: bool, track_album: bool, now_playing: bool, dots_media: bool, dots_posts: bool, dark_closed: bool, priority_badge: bool, show_service: bool, show_place: bool, wake: bool, wake_first: bool, wake_idle: string, chime_volume: string, content_volume: string, stream_volume: string, queues: list<int>, location: int} $values
 * @var array<int, string> $locations
 * @var array<string, string> $layouts
 * @var array<string, string> $themes
 * @var array<int, string> $queues
 * @var array{id: string, seconds: int}|null $card
 * @var list<array{location: string, same: bool, panels: array<int, string>}> $others
 * @var string $notice
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 */
$waitcast_icon = static fn( string $name ): string => Icons::svg( $name );
$waitcast_id   = (int) $device['id'];
// What the device's location calls its queues (#583).
$waitcast_term    = static fn( string $key ): string => QueueTerm::text( QueueTerm::ofLocation( (int) $device['location_id'] ), $key );
$waitcast_chime   = '' !== $values['chime_volume'] ? (int) $values['chime_volume'] : Settings::chimeVolume();
$waitcast_top     = Settings::contentCap( $waitcast_chime );
$waitcast_volumes = array(
	'chime_volume'   => array(
		'label' => __( 'Chime volume', 'waitcast' ),
		'site'  => Settings::chimeVolume(),
		'shown' => Settings::chimeVolume(),
		'hook'  => 'data-wc-sound-chime',
		'show'  => 'chime',
		'test'  => 'chime',
	),
	'content_volume' => array(
		'label' => __( 'Content volume (music and videos with sound)', 'waitcast' ),
		'site'  => Settings::contentVolume(),
		'shown' => min( $waitcast_top, Settings::contentVolume() ),
		'hook'  => 'data-wc-sound-content',
		'show'  => 'content',
		'test'  => 'content',
	),
	'stream_volume'  => array(
		'label' => __( 'Streams and embedded videos volume (YouTube, Vimeo, HLS)', 'waitcast' ),
		'site'  => Settings::streamVolume(),
		'shown' => min( $waitcast_top, Settings::streamVolume() ),
		'hook'  => 'data-wc-sound-stream',
		'show'  => 'stream',
		'test'  => '',
	),
);
$waitcast_invalid = static fn( string $key ): string => isset( $errors[ $key ] ) ? 'aria-invalid="true" aria-describedby="waitcast-panel-' . $key . '-error"' : '';
$waitcast_reason  = static function ( string $key ) use ( $errors ): void {
	if ( isset( $errors[ $key ] ) ) {
		echo '<p id="waitcast-panel-' . esc_attr( $key ) . '-error" class="wc-field-error">' . esc_html( $errors[ $key ] ) . '</p>';
	}
};
$waitcast_names   = array(
	'inherit' => Settings::all()['panel_names']
		? __( 'Default (now always, abbreviated)', 'waitcast' )
		: __( 'Default (now never)', 'waitcast' ),
	'show'    => __( 'Always, abbreviated', 'waitcast' ),
	'hide'    => __( 'Never', 'waitcast' ),
);
$waitcast_shows   = array(
	'logo'         => __( 'The logo (Settings → General)', 'waitcast' ),
	'clock'        => __( 'The clock', 'waitcast' ),
	'weather'      => __( 'The weather, where the location has its coordinates', 'waitcast' ),
	'track_title'  => __( 'The playing track\'s name', 'waitcast' ),
	'track_artist' => __( 'The playing track\'s artist', 'waitcast' ),
	'track_album'  => __( 'The playing track\'s album', 'waitcast' ),
	'now_playing'  => __( '"Now playing" before the track', 'waitcast' ),
	'dots_media'   => __( 'Position dots on images, videos and web pages', 'waitcast' ),
	'dots_posts'   => __( 'Position dots on posts', 'waitcast' ),
);
?>
<div class="wc-section wc-devices wc-panel-settings">
	<h2 class="wc-admin-title wc-section-title">
		<?php echo $waitcast_icon( 'monitor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span>
			<?php
			/* translators: 1: the panel's name, 2: its location. */
			echo esc_html( sprintf( __( '%1$s · %2$s', 'waitcast' ), (string) $device['label'], $location ) );
			?>
		</span>
	</h2>
	<p><a href="<?php echo esc_url( DevicesPage::url() ); ?>"><?php esc_html_e( '← All devices', 'waitcast' ); ?></a></p>

	<?php require __DIR__ . '/partials/notices.php'; ?>

	<form id="waitcast-panel" class="wc-admin-layout" method="post" action="<?php echo esc_url( DevicesPage::url( array( 'panel' => $waitcast_id ) ) ); ?>">
		<?php wp_nonce_field( DevicesPage::NONCE ); ?>
		<input type="hidden" name="waitcast_action" value="save_panel">
		<input type="hidden" name="device" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">

		<div class="wc-admin-main">
			<?php
			$waitcast_form = 'panel';
			require __DIR__ . '/partials/device-location.php';
			?>
			<section class="wc-admin-card" aria-labelledby="waitcast-panel-layout-title">
				<h2 id="waitcast-panel-layout-title">
					<?php echo $waitcast_icon( 'layout' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Layout', 'waitcast' ); ?></span>
				</h2>
				<fieldset class="wc-panel-choices" <?php echo $waitcast_invalid( 'layout' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
					<legend class="screen-reader-text"><?php esc_html_e( 'Layout', 'waitcast' ); ?></legend>
					<?php foreach ( $layouts as $waitcast_layout => $waitcast_text ) : ?>
						<label>
							<input type="radio" name="layout" value="<?php echo esc_attr( $waitcast_layout ); ?>" <?php checked( $values['layout'], $waitcast_layout ); ?>>
							<?php echo esc_html( $waitcast_text ); ?>
						</label>
					<?php endforeach; ?>
				</fieldset>
				<?php $waitcast_reason( 'layout' ); ?>
				<div class="wc-admin-field">
					<label for="waitcast-panel-theme"><?php esc_html_e( 'Theme', 'waitcast' ); ?></label>
					<select id="waitcast-panel-theme" name="theme" <?php echo isset( $errors['theme'] ) ? 'aria-invalid="true" aria-describedby="waitcast-panel-theme-help waitcast-panel-theme-error"' : 'aria-describedby="waitcast-panel-theme-help"'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes. ?>>
						<?php foreach ( $themes as $waitcast_theme => $waitcast_text ) : ?>
							<option value="<?php echo esc_attr( $waitcast_theme ); ?>" <?php selected( $values['theme'], $waitcast_theme ); ?>><?php echo esc_html( $waitcast_text ); ?></option>
						<?php endforeach; ?>
					</select>
					<p id="waitcast-panel-theme-help" class="description"><?php esc_html_e( 'The panel\'s look: its fonts, corners and spacing. The accent and the background below always win.', 'waitcast' ); ?></p>
					<?php $waitcast_reason( 'theme' ); ?>
				</div>
				<div class="wc-admin-field">
					<label for="waitcast-panel-orientation"><?php esc_html_e( 'Orientation', 'waitcast' ); ?></label>
					<select id="waitcast-panel-orientation" name="orientation" <?php echo $waitcast_invalid( 'orientation' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<option value="landscape" <?php selected( $values['orientation'], 'landscape' ); ?>><?php esc_html_e( 'Landscape', 'waitcast' ); ?></option>
						<option value="portrait" <?php selected( $values['orientation'], 'portrait' ); ?>><?php esc_html_e( 'Portrait', 'waitcast' ); ?></option>
					</select>
					<?php $waitcast_reason( 'orientation' ); ?>
				</div>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-panel-shows-title">
				<h2 id="waitcast-panel-shows-title">
					<?php echo $waitcast_icon( 'eye' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'On the screen', 'waitcast' ); ?></span>
				</h2>
				<fieldset class="wc-panel-choices">
					<legend class="screen-reader-text"><?php esc_html_e( 'On the screen', 'waitcast' ); ?></legend>
					<?php foreach ( $waitcast_shows as $waitcast_key => $waitcast_text ) : ?>
						<label class="wc-toggle">
							<input type="checkbox" name="<?php echo esc_attr( $waitcast_key ); ?>" value="1" <?php checked( $values[ $waitcast_key ] ); ?>>
							<span class="wc-toggle-track" aria-hidden="true"></span>
							<span class="wc-toggle-label"><?php echo esc_html( $waitcast_text ); ?></span>
						</label>
					<?php endforeach; ?>
				</fieldset>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-panel-colors-title">
				<h2 id="waitcast-panel-colors-title">
					<?php echo $waitcast_icon( 'palette' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Colours', 'waitcast' ); ?></span>
				</h2>
				<p class="description">
					<?php
					/* translators: %s: the lowest contrast ratio, such as 3. */
					echo esc_html( sprintf( __( 'The call is drawn in the accent over the background, so the two must contrast at least %s:1. The text on each is black or white, whichever reads better.', 'waitcast' ), number_format_i18n( Config::GRAPHIC_RATIO ) ) );
					?>
				</p>
				<div class="wc-panel-colors">
					<div class="wc-admin-field">
						<label for="waitcast-panel-accent"><?php esc_html_e( 'Accent', 'waitcast' ); ?></label>
						<input id="waitcast-panel-accent" type="color" name="accent" value="<?php echo esc_attr( $values['accent'] ); ?>" <?php echo $waitcast_invalid( 'accent' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
					</div>
					<div class="wc-admin-field">
						<label for="waitcast-panel-background"><?php esc_html_e( 'Background', 'waitcast' ); ?></label>
						<input id="waitcast-panel-background" type="color" name="background" value="<?php echo esc_attr( $values['background'] ); ?>" <?php echo $waitcast_invalid( 'background' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
					</div>
				</div>
				<?php $waitcast_reason( 'accent' ); ?>
				<?php $waitcast_reason( 'background' ); ?>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-panel-tickets-title">
				<h2 id="waitcast-panel-tickets-title">
					<?php echo $waitcast_icon( 'ticket' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Tickets', 'waitcast' ); ?></span>
				</h2>
				<div class="wc-panel-numbers">
					<div class="wc-admin-field">
						<label for="waitcast-panel-next"><?php esc_html_e( 'Next tickets shown', 'waitcast' ); ?></label>
						<input id="waitcast-panel-next" class="small-text" type="number" name="next_count" min="0" max="<?php echo esc_attr( (string) Config::NEXT_MAX ); ?>" required value="<?php echo esc_attr( $values['next_count'] ); ?>" <?php echo $waitcast_invalid( 'next_count' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<?php $waitcast_reason( 'next_count' ); ?>
					</div>
					<div class="wc-admin-field">
						<label for="waitcast-panel-repeat"><?php esc_html_e( 'Times a call is repeated', 'waitcast' ); ?></label>
						<input id="waitcast-panel-repeat" class="small-text" type="number" name="repeat" min="0" max="<?php echo esc_attr( (string) Config::REPEAT_MAX ); ?>" required value="<?php echo esc_attr( $values['repeat'] ); ?>" <?php echo $waitcast_invalid( 'repeat' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<?php $waitcast_reason( 'repeat' ); ?>
					</div>
					<div class="wc-admin-field">
						<label for="waitcast-panel-highlight"><?php esc_html_e( 'Seconds a call stays highlighted', 'waitcast' ); ?></label>
						<input id="waitcast-panel-highlight" class="small-text" type="number" name="highlight" min="<?php echo esc_attr( (string) Config::HIGHLIGHT_MIN ); ?>" max="<?php echo esc_attr( (string) Config::HIGHLIGHT_MAX ); ?>" required value="<?php echo esc_attr( $values['highlight'] ); ?>" <?php echo isset( $errors['highlight'] ) ? 'aria-invalid="true" aria-describedby="waitcast-panel-highlight-help waitcast-panel-highlight-error"' : 'aria-describedby="waitcast-panel-highlight-help"'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes. ?>>
						<p id="waitcast-panel-highlight-help" class="description"><?php esc_html_e( 'Then the call block turns dark and the ticket stays in the latest calls, so a still block does not mark the screen.', 'waitcast' ); ?></p>
						<?php $waitcast_reason( 'highlight' ); ?>
					</div>
					<div class="wc-admin-field">
						<label for="waitcast-panel-names"><?php esc_html_e( 'Names on the call', 'waitcast' ); ?></label>
						<select id="waitcast-panel-names" name="names" <?php echo isset( $errors['names'] ) ? 'aria-invalid="true" aria-describedby="waitcast-panel-names-help waitcast-panel-names-error"' : 'aria-describedby="waitcast-panel-names-help"'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes. ?>>
							<?php foreach ( $waitcast_names as $waitcast_value => $waitcast_text ) : ?>
								<option value="<?php echo esc_attr( $waitcast_value ); ?>" <?php selected( $values['names'], $waitcast_value ); ?>><?php echo esc_html( $waitcast_text ); ?></option>
							<?php endforeach; ?>
						</select>
						<p id="waitcast-panel-names-help" class="description"><?php esc_html_e( 'The default is set in Devices → Panel defaults.', 'waitcast' ); ?></p>
						<?php $waitcast_reason( 'names' ); ?>
					</div>
				</div>
				<fieldset class="wc-panel-choices">
					<legend class="screen-reader-text"><?php esc_html_e( 'Priority badge', 'waitcast' ); ?></legend>
					<label class="wc-toggle">
						<input type="checkbox" name="priority_badge" value="1" aria-describedby="waitcast-panel-priority-badge-help" <?php checked( $values['priority_badge'] ); ?>>
						<span class="wc-toggle-track" aria-hidden="true"></span>
						<span class="wc-toggle-label"><?php esc_html_e( 'Priority badge', 'waitcast' ); ?></span>
					</label>
				</fieldset>
				<p id="waitcast-panel-priority-badge-help" class="description"><?php esc_html_e( 'A priority call, and a priority ticket in the next and previous lists, carries one mark in its level\'s colour: "80+" for the level of people aged 80 or over alone, the priority icon for the others. Turned off, a priority ticket is told apart only by its code.', 'waitcast' ); ?></p>
				<?php $waitcast_reason( 'priority_badge' ); ?>
				<fieldset class="wc-panel-choices">
					<legend class="screen-reader-text"><?php esc_html_e( 'On the call', 'waitcast' ); ?></legend>
					<label class="wc-toggle">
						<input type="checkbox" name="show_service" value="1" aria-describedby="waitcast-panel-show-service-help" <?php checked( $values['show_service'] ); ?>>
						<span class="wc-toggle-track" aria-hidden="true"></span>
						<span class="wc-toggle-label"><?php esc_html_e( 'Service name', 'waitcast' ); ?></span>
					</label>
					<label class="wc-toggle">
						<input type="checkbox" name="show_place" value="1" aria-describedby="waitcast-panel-show-place-help" <?php checked( $values['show_place'] ); ?>>
						<span class="wc-toggle-track" aria-hidden="true"></span>
						<span class="wc-toggle-label"><?php esc_html_e( 'Where it is', 'waitcast' ); ?></span>
					</label>
				</fieldset>
				<p id="waitcast-panel-show-service-help" class="description"><?php esc_html_e( 'The service\'s name on the call and in the next tickets. The call keeps its service\'s colour, and the general or priority kind always shows.', 'waitcast' ); ?></p>
				<p id="waitcast-panel-show-place-help" class="description"><?php esc_html_e( 'On a panel that shows several queues, the call says where the ticket\'s queue is, as written in the queue\'s "Where it is". It is never spoken, and a panel of one queue never shows it.', 'waitcast' ); ?></p>
				<?php $waitcast_reason( 'show_service' ); ?>
				<?php $waitcast_reason( 'show_place' ); ?>
				<fieldset <?php echo $waitcast_invalid( 'queues' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
					<legend><?php echo esc_html( $waitcast_term( 'shown' ) ); ?></legend>
					<p class="description"><?php echo esc_html( $waitcast_term( 'panelAll' ) ); ?></p>
					<?php if ( array() === $queues ) : ?>
						<p><?php echo esc_html( $waitcast_term( 'panelNone' ) ); ?></p>
					<?php else : ?>
						<?php
						// The same two columns as an issuer's queues (#801).
						$waitcast_items = array();
						foreach ( $queues as $waitcast_queue => $waitcast_name ) {
							$waitcast_items[] = array(
								'id'   => $waitcast_queue,
								'name' => $waitcast_name,
							);
						}
						$waitcast_transfer = TransferList::html(
							array(
								'name'      => 'queues[]',
								'label'     => $waitcast_term( 'shown' ),
								'available' => __( 'Available', 'waitcast' ),
								'selected'  => __( 'This panel', 'waitcast' ),
								'items'     => $waitcast_items,
								'chosen'    => $values['queues'],
							)
						);
						echo $waitcast_transfer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- TransferList::html() escapes every value it prints.
						?>
					<?php endif; ?>
				</fieldset>
				<?php $waitcast_reason( 'queues' ); ?>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-panel-idle-title">
				<h2 id="waitcast-panel-idle-title">
					<?php echo $waitcast_icon( 'text' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Texts when nobody waits', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'While the location is open and no ticket waits, the call block invites people to take one. Leave a field empty to keep the text shown here in grey.', 'waitcast' ); ?></p>
				<div class="wc-admin-field">
					<label for="waitcast-panel-idle_title"><?php esc_html_e( 'Title', 'waitcast' ); ?></label>
					<input id="waitcast-panel-idle_title" class="regular-text" type="text" name="idle_title" maxlength="<?php echo esc_attr( (string) Config::TEXTS['idle_title'] ); ?>" placeholder="<?php esc_attr_e( 'Take a ticket', 'waitcast' ); ?>" value="<?php echo esc_attr( $values['idle_title'] ); ?>" <?php echo $waitcast_invalid( 'idle_title' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
					<?php $waitcast_reason( 'idle_title' ); ?>
				</div>
				<div class="wc-admin-field">
					<label for="waitcast-panel-idle_text"><?php esc_html_e( 'Where to go', 'waitcast' ); ?></label>
					<input id="waitcast-panel-idle_text" class="large-text" type="text" name="idle_text" maxlength="<?php echo esc_attr( (string) Config::TEXTS['idle_text'] ); ?>" placeholder="<?php esc_attr_e( 'at the issuer nearby to be served', 'waitcast' ); ?>" value="<?php echo esc_attr( $values['idle_text'] ); ?>" <?php echo $waitcast_invalid( 'idle_text' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
					<?php $waitcast_reason( 'idle_text' ); ?>
				</div>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-panel-protection-title">
				<h2 id="waitcast-panel-protection-title">
					<?php echo $waitcast_icon( 'shield' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Screen protection', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'A screen left on the same image for hours can keep a shadow of it. The panel always shifts its layout by a pixel now and then, inside a thin margin, so no edge stays on the same pixels.', 'waitcast' ); ?></p>
				<fieldset class="wc-panel-choices">
					<legend class="screen-reader-text"><?php esc_html_e( 'Screen protection', 'waitcast' ); ?></legend>
					<label class="wc-toggle">
						<input type="checkbox" name="dark_closed" value="1" aria-describedby="waitcast-panel-dark-closed-help" <?php checked( $values['dark_closed'] ); ?>>
						<span class="wc-toggle-track" aria-hidden="true"></span>
						<span class="wc-toggle-label"><?php esc_html_e( 'Turn off outside opening hours', 'waitcast' ); ?></span>
					</label>
				</fieldset>
				<p id="waitcast-panel-dark-closed-help" class="description"><?php esc_html_e( 'While the location is closed, the screen turns black with a small clock that moves around, and only items marked "Outside opening hours" play; it outranks "Always". The hour before opening and the hour after closing play as usual, and a message, an emergency notice or a call still light the panel. Turned off, the panel keeps its layout on all night: fine for a content-only panel, whose content keeps changing, but on a panel with tickets the still layout can mark the screen.', 'waitcast' ); ?></p>
				<?php $waitcast_reason( 'dark_closed' ); ?>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-panel-wake-title">
				<h2 id="waitcast-panel-wake-title">
					<?php echo $waitcast_icon( 'bell' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'New-ticket alert', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'After a while with no movement in this panel\'s queues, the next ticket that arrives from the issuer, a booking or a forward to an idle queue lights a card with its own sound and the text set in Devices → Panel defaults, to draw the desks\' attention. A ticket an operator creates in the console counts as movement and lights nothing.', 'waitcast' ); ?></p>
				<fieldset class="wc-panel-choices">
					<legend class="screen-reader-text"><?php esc_html_e( 'New-ticket alert', 'waitcast' ); ?></legend>
					<label class="wc-toggle">
						<input type="checkbox" name="wake" value="1" <?php checked( $values['wake'] ); ?>>
						<span class="wc-toggle-track" aria-hidden="true"></span>
						<span class="wc-toggle-label"><?php esc_html_e( 'Alert when a ticket arrives after the queues were idle', 'waitcast' ); ?></span>
					</label>
					<label class="wc-toggle">
						<input type="checkbox" name="wake_first" value="1" aria-describedby="waitcast-panel-wake-first-help" <?php checked( $values['wake_first'] ); ?>>
						<span class="wc-toggle-track" aria-hidden="true"></span>
						<span class="wc-toggle-label"><?php esc_html_e( 'Alert the day\'s first ticket too', 'waitcast' ); ?></span>
					</label>
				</fieldset>
				<p id="waitcast-panel-wake-first-help" class="description"><?php esc_html_e( 'Never on a day that carried tickets from the day before.', 'waitcast' ); ?></p>
				<?php $waitcast_reason( 'wake' ); ?>
				<?php $waitcast_reason( 'wake_first' ); ?>
				<div class="wc-admin-field">
					<label for="waitcast-panel-wake-idle"><?php esc_html_e( 'Minutes without movement', 'waitcast' ); ?></label>
					<input id="waitcast-panel-wake-idle" class="small-text" type="number" name="wake_idle" min="<?php echo esc_attr( (string) Config::WAKE_IDLE_MIN ); ?>" max="<?php echo esc_attr( (string) Config::WAKE_IDLE_MAX ); ?>" step="<?php echo esc_attr( (string) Config::WAKE_IDLE_STEP ); ?>" required value="<?php echo esc_attr( $values['wake_idle'] ); ?>" <?php echo isset( $errors['wake_idle'] ) ? 'aria-invalid="true" aria-describedby="waitcast-panel-wake-idle-help waitcast-panel-wake_idle-error"' : 'aria-describedby="waitcast-panel-wake-idle-help"'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes. ?>>
					<p id="waitcast-panel-wake-idle-help" class="description"><?php esc_html_e( 'From 10 to 120, in steps of 5. Issuing, returning, forwarding, calling, finishing and marking absent are movement; while someone waits or is being served the panel is never idle.', 'waitcast' ); ?></p>
					<?php $waitcast_reason( 'wake_idle' ); ?>
				</div>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-panel-volumes-title" data-wc-sound data-wc-sound-gap="<?php echo esc_attr( (string) Settings::CONTENT_GAP ); ?>">
				<h2 id="waitcast-panel-volumes-title">
					<?php echo $waitcast_icon( 'megaphone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Volumes', 'waitcast' ); ?></span>
				</h2>
				<p class="description">
					<?php
					/* translators: %d: how many points the content stays below the chime. */
					echo esc_html( sprintf( __( 'Off, a volume follows Devices → Panel defaults → Sound, whose value its slider shows; on, this panel plays at its own. The content and the streams stay at least %d points below the chime. The panel takes a change within seconds, and each Test plays its sound on this panel at the level its row shows now, saved or not.', 'waitcast' ), Settings::CONTENT_GAP ) );
					?>
				</p>
				<input type="hidden" data-wc-sound-target value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
				<p class="wc-sound-status" data-wc-sound-status role="status" aria-live="polite" hidden
					data-sent="<?php esc_attr_e( 'Sent. The panel plays it at its next request; if it shows its sound button, tap the screen once.', 'waitcast' ); ?>"
					data-failed="<?php esc_attr_e( 'The test could not be sent. Reload the page and try again.', 'waitcast' ); ?>"></p>
				<?php
				foreach ( $waitcast_volumes as $waitcast_key => $waitcast_volume ) :
					$waitcast_own = '' !== $values[ $waitcast_key ];
					$waitcast_at  = $waitcast_own ? (int) $values[ $waitcast_key ] : $waitcast_volume['shown'];
					?>
					<div class="wc-admin-field">
						<span class="wc-sound-label" id="waitcast-panel-<?php echo esc_attr( $waitcast_key ); ?>-label"><?php echo esc_html( $waitcast_volume['label'] ); ?></span>
						<label class="wc-toggle">
							<input type="checkbox" name="<?php echo esc_attr( $waitcast_key ); ?>_own" value="1" data-wc-sound-own="<?php echo esc_attr( $waitcast_key ); ?>" <?php checked( $waitcast_own ); ?>>
							<span class="wc-toggle-track" aria-hidden="true"></span>
							<span class="wc-toggle-label"><?php esc_html_e( 'This panel\'s own volume', 'waitcast' ); ?></span>
						</label>
						<input id="waitcast-panel-<?php echo esc_attr( $waitcast_key ); ?>" class="wc-sound-range" type="range" name="<?php echo esc_attr( $waitcast_key ); ?>" <?php echo $waitcast_volume['hook']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute name. ?> value="<?php echo esc_attr( (string) $waitcast_at ); ?>" min="<?php echo esc_attr( (string) Config::VOLUMES[ $waitcast_key ][0] ); ?>" max="<?php echo esc_attr( (string) Config::VOLUMES[ $waitcast_key ][1] ); ?>" step="1" data-wc-sound-site="<?php echo esc_attr( (string) $waitcast_volume['site'] ); ?>" aria-labelledby="waitcast-panel-<?php echo esc_attr( $waitcast_key ); ?>-label" <?php disabled( ! $waitcast_own ); ?> <?php echo $waitcast_invalid( $waitcast_key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
						<output class="wc-sound-value" for="waitcast-panel-<?php echo esc_attr( $waitcast_key ); ?>" data-wc-sound-show="<?php echo esc_attr( $waitcast_volume['show'] ); ?>"><?php echo esc_html( $waitcast_at . '%' ); ?></output>
						<?php if ( '' !== $waitcast_volume['test'] ) : ?>
							<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline wc-sound-test" data-wc-sound-test="<?php echo esc_attr( $waitcast_volume['test'] ); ?>">
								<?php echo $waitcast_icon( 'bell' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<span><?php esc_html_e( 'Test', 'waitcast' ); ?></span>
							</button>
						<?php endif; ?>
						<p class="description">
							<?php
							if ( 'chime_volume' === $waitcast_key ) {
								/* translators: 1: lowest value, 2: highest value, both in percent. */
								echo esc_html( sprintf( __( 'From %1$d%% to %2$d%%.', 'waitcast' ), Config::VOLUMES[ $waitcast_key ][0], Config::VOLUMES[ $waitcast_key ][1] ) );
							} else {
								/* translators: 1: lowest value in percent, 2: the highest value the chime volume allows now, in percent, 3: the points between the chime and the content. */
								$waitcast_cap = __( 'From %1$d%% up to %2$s%% now: the chime volume minus %3$d.', 'waitcast' );
								echo wp_kses(
									sprintf( esc_html( $waitcast_cap ), Config::VOLUMES[ $waitcast_key ][0], '<span data-wc-sound-show="cap">' . esc_html( (string) $waitcast_top ) . '</span>', Settings::CONTENT_GAP ),
									array( 'span' => array( 'data-wc-sound-show' => true ) )
								);
							}
							?>
						</p>
						<?php $waitcast_reason( $waitcast_key ); ?>
					</div>
				<?php endforeach; ?>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-panel-diagnostic-title">
				<h2 id="waitcast-panel-diagnostic-title">
					<?php echo $waitcast_icon( 'gauge' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Diagnostics', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'Shows a card in a corner of the panel with what it knows about itself: its clock, its connection, its media and its sound. It never covers a call, a message or an emergency notice.', 'waitcast' ); ?></p>
				<?php if ( null !== $card ) : ?>
					<p>
						<?php
						/* translators: %d: minutes left. */
						echo esc_html( sprintf( _n( 'Showing, for about %d more minute.', 'Showing, for about %d more minutes.', max( 1, (int) ceil( $card['seconds'] / 60 ) ), 'waitcast' ), max( 1, (int) ceil( $card['seconds'] / 60 ) ) ) );
						?>
					</p>
					<button type="submit" class="wc-btn wc-btn-caution" form="waitcast-panel-diagnostic">
						<?php echo $waitcast_icon( 'eye-off' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Hide diagnostics', 'waitcast' ); ?></span>
					</button>
				<?php else : ?>
					<p>
						<label for="waitcast-panel-diagnostic-minutes"><?php esc_html_e( 'For how long', 'waitcast' ); ?></label>
						<select id="waitcast-panel-diagnostic-minutes" name="minutes" form="waitcast-panel-diagnostic">
							<?php for ( $waitcast_minute = Diagnostics::MINUTES_MIN; $waitcast_minute <= Diagnostics::MINUTES_MAX; $waitcast_minute++ ) : ?>
								<option value="<?php echo esc_attr( (string) $waitcast_minute ); ?>" <?php selected( Diagnostics::MINUTES_DEFAULT, $waitcast_minute ); ?>>
									<?php
									/* translators: %d: minutes. */
									echo esc_html( sprintf( _n( '%d minute', '%d minutes', $waitcast_minute, 'waitcast' ), $waitcast_minute ) );
									?>
								</option>
							<?php endfor; ?>
						</select>
					</p>
					<button type="submit" class="wc-btn wc-btn-neutral" form="waitcast-panel-diagnostic">
						<?php echo $waitcast_icon( 'gauge' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Show diagnostics', 'waitcast' ); ?></span>
					</button>
				<?php endif; ?>
			</section>
			<section class="wc-admin-card" aria-labelledby="waitcast-panel-copy-title">
				<h2 id="waitcast-panel-copy-title">
					<?php echo $waitcast_icon( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Apply to other panels', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'Copies this panel\'s saved configuration to the panels ticked below: layout, orientation, what shows on the screen, colours, tickets, the texts when nobody waits and screen protection. Their names, locations and pairing stay as they are. The queues shown belong to a location, so they are copied only to panels of this panel\'s location; the others keep theirs. Save this panel first if you changed something above.', 'waitcast' ); ?></p>
				<?php if ( array() === $others ) : ?>
					<p><?php esc_html_e( 'There is no other active panel yet.', 'waitcast' ); ?></p>
				<?php else : ?>
					<?php foreach ( $others as $waitcast_group ) : ?>
						<fieldset class="wc-panel-choices" <?php echo $waitcast_invalid( 'targets' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
							<legend>
								<?php
								echo esc_html(
									$waitcast_group['same']
										/* translators: %s: a location's name. */
										? sprintf( __( '%s (this panel\'s location, queues included)', 'waitcast' ), $waitcast_group['location'] )
										: $waitcast_group['location']
								);
								?>
							</legend>
							<?php foreach ( $waitcast_group['panels'] as $waitcast_other => $waitcast_label ) : ?>
								<label>
									<input type="checkbox" name="targets[]" value="<?php echo esc_attr( (string) $waitcast_other ); ?>" form="waitcast-panel-copy">
									<?php echo esc_html( $waitcast_label ); ?>
								</label>
							<?php endforeach; ?>
						</fieldset>
					<?php endforeach; ?>
					<?php $waitcast_reason( 'targets' ); ?>
					<button type="submit" class="wc-btn wc-btn-caution" form="waitcast-panel-copy">
						<?php echo $waitcast_icon( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Apply to the ticked panels', 'waitcast' ); ?></span>
					</button>
				<?php endif; ?>
			</section>
		</div>

		<aside class="wc-admin-side">
			<div class="wc-admin-card">
				<button type="submit" class="wc-btn wc-btn-primary">
					<?php echo $waitcast_icon( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Save panel', 'waitcast' ); ?></span>
				</button>
			</div>
		</aside>
	</form>
	<form id="waitcast-panel-copy" method="post" action="<?php echo esc_url( DevicesPage::url( array( 'panel' => $waitcast_id ) ) ); ?>">
		<?php wp_nonce_field( DevicesPage::NONCE, '_wpnonce', false ); ?>
		<input type="hidden" name="waitcast_action" value="copy_panel">
		<input type="hidden" name="device" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
	</form>
	<form id="waitcast-panel-diagnostic" method="post" action="<?php echo esc_url( DevicesPage::url( array( 'panel' => $waitcast_id ) ) ); ?>">
		<?php wp_nonce_field( DevicesPage::NONCE, '_wpnonce', false ); ?>
		<input type="hidden" name="waitcast_action" value="diagnostic">
		<input type="hidden" name="device" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
		<input type="hidden" name="back" value="panel">
		<?php if ( null !== $card ) : ?>
			<input type="hidden" name="hide" value="1">
		<?php endif; ?>
	</form>
</div>
