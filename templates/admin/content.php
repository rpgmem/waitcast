<?php
/**
 * WaitCast → Content.
 *
 * Printed by Admin\ContentPage::render(), which hands it `$weekdays` (bit =>
 * the site's abbreviation, in the site's week order) and the Message on
 * panels card's `$panel_messages` and `$panel_feedback`. It holds no item and
 * every string: `assets/js/admin-content.js` fills the lists from the REST
 * routes and clones the `<template>` below for each item.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Content\Media;
use WaitCast\Icons;
use WaitCast\Model\ContentItems;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array<int, string> $weekdays
 * @var list<array{id: int, label: string, location: string, message: array{title: string, until: int}|null}> $panel_messages
 * @var array{notice: string, error: string} $panel_feedback
 */
$waitcast_icon  = static fn( string $name ): string => Icons::svg( $name );
$waitcast_kinds = array(
	ContentItems::KIND_IMAGE => array( 'logo', __( 'Image', 'waitcast' ) ),
	ContentItems::KIND_VIDEO => array( 'monitor', __( 'Video', 'waitcast' ) ),
	ContentItems::KIND_PAGE  => array( 'globe', __( 'Web page', 'waitcast' ) ),
	ContentItems::KIND_MUSIC => array( 'list', __( 'Music', 'waitcast' ) ),
);
?>
<div class="wrap waitcast-admin wc-content" data-wc-content>
	<h1 class="wc-admin-title">
		<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Content', 'waitcast' ); ?></span>
	</h1>

	<div class="wc-admin-state is-warning wc-content-message" data-wc-error role="alert" hidden>
		<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<p data-wc-error-text></p>
	</div>

	<div class="wc-admin-card wc-content-none" data-wc-none hidden>
		<p><?php esc_html_e( 'There is no location yet. Content belongs to a location and plays on its panels; once a location exists, its content is set here.', 'waitcast' ); ?></p>
	</div>

	<div class="wc-admin-layout" data-wc-screen hidden>
		<div class="wc-admin-main">
			<section class="wc-admin-card" aria-labelledby="waitcast-screen-title">
				<h2 id="waitcast-screen-title">
					<?php echo $waitcast_icon( 'monitor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'On screen', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'Images, videos and web pages play in this order on every panel of the location, every day, all day. Open an item\'s rules to narrow it by date, weekday, time or panel.', 'waitcast' ); ?></p>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: the largest image file, such as "15 MB", 2: the largest version a panel downloads, such as "2 MB". */
							__( 'Images: JPG, PNG or WebP of up to %1$s. WordPress makes smaller versions of each image, and each panel downloads only the one that fits its screen, which must be %2$s or less.', 'waitcast' ),
							size_format( Media::IMAGE_UPLOAD_BYTES ),
							size_format( Media::IMAGE_BYTES )
						)
					);
					?>
				</p>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: the largest video file, such as "50 MB", 2: the longest video, in seconds. */
							__( 'Videos: MP4 with H.264 of up to %1$s, %2$d seconds and 1080p. A panel downloads the file as it is.', 'waitcast' ),
							size_format( Media::VIDEO_BYTES ),
							Media::VIDEO_SECONDS
						)
					);
					?>
				</p>
				<ol class="wc-content-list" data-wc-list="screen"></ol>
				<p class="wc-content-empty" data-wc-empty="screen"><?php esc_html_e( 'Nothing plays on screen yet.', 'waitcast' ); ?></p>
				<div class="wc-admin-actions">
					<button type="button" class="wc-btn wc-btn-create" data-wc-add="screen" data-wc-frame-title="<?php esc_attr_e( 'Images and videos for the screen', 'waitcast' ); ?>" data-wc-frame-button="<?php esc_attr_e( 'Add to the screen', 'waitcast' ); ?>">
						<?php echo $waitcast_icon( 'image-plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add images or videos', 'waitcast' ); ?></span>
					</button>
				</div>
				<form class="wc-content-page-form" data-wc-page-form>
					<label>
						<span><?php esc_html_e( 'Web page address', 'waitcast' ); ?></span>
						<input type="url" class="regular-text" name="url" required placeholder="https://" maxlength="500">
					</label>
					<button type="submit" class="wc-btn wc-btn-create">
						<?php echo $waitcast_icon( 'globe' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add web page', 'waitcast' ); ?></span>
					</button>
				</form>
				<p class="description"><?php esc_html_e( 'A web page shows live, so a panel skips it while it has no connection. Some sites do not allow being shown inside another page.', 'waitcast' ); ?></p>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-music-title">
				<h2 id="waitcast-music-title">
					<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Music', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'The tracks play one after another while the screen plays, and pause while a ticket is called.', 'waitcast' ); ?></p>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: the largest music file, such as "20 MB". */
							__( 'Music: MP3 or M4A of up to %s.', 'waitcast' ),
							size_format( Media::MUSIC_BYTES )
						)
					);
					?>
				</p>
				<ol class="wc-content-list" data-wc-list="music"></ol>
				<p class="wc-content-empty" data-wc-empty="music"><?php esc_html_e( 'No music.', 'waitcast' ); ?></p>
				<div class="wc-admin-actions">
					<button type="button" class="wc-btn wc-btn-create" data-wc-add="music" data-wc-frame-title="<?php esc_attr_e( 'Music', 'waitcast' ); ?>" data-wc-frame-button="<?php esc_attr_e( 'Add music', 'waitcast' ); ?>">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add music', 'waitcast' ); ?></span>
					</button>
				</div>
			</section>
		</div>

		<aside class="wc-admin-side">
			<div class="wc-admin-card">
				<div class="wc-admin-field" data-wc-location-field>
					<label for="waitcast-content-location"><?php esc_html_e( 'Location', 'waitcast' ); ?></label>
					<select id="waitcast-content-location" data-wc-location></select>
				</div>
				<h2>
					<?php echo $waitcast_icon( 'database' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Space on a panel', 'waitcast' ); ?></span>
				</h2>
				<p data-wc-usage>
					<?php
					/* translators: 1: the size of the files, such as "120 MB", 2: the limit, such as "1,024 MB". */
					echo esc_html( sprintf( __( '%1$s of %2$s', 'waitcast' ), '{{used}}', '{{limit}}' ) );
					?>
				</p>
				<div class="wc-content-meter"><span data-wc-meter></span></div>
				<p class="description"><?php esc_html_e( 'Each panel downloads its files before it plays them, so they play without delay and without a connection.', 'waitcast' ); ?></p>
				<div class="wc-admin-state is-warning" data-wc-over hidden>
					<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<p><?php esc_html_e( 'This is more than a panel keeps. The files past the limit will not play: remove some, or narrow them by panel or date.', 'waitcast' ); ?></p>
				</div>
			</div>
		</aside>
	</div>

	<?php require __DIR__ . '/panel-messages.php'; ?>

	<span class="screen-reader-text" data-wc-status role="status"></span>
	<span hidden data-wc-string="saved"><?php esc_html_e( 'Saved.', 'waitcast' ); ?></span>
	<span hidden data-wc-string="removed"><?php esc_html_e( 'Removed. The file stays in the Media Library.', 'waitcast' ); ?></span>
	<span hidden data-wc-string="framing"><?php esc_html_e( 'Saved, but this site refuses to show the page inside a frame, and the refusal comes from the web server or a CDN, where WaitCast cannot lift it. Allow framing by this site (SAMEORIGIN) there, or the panel shows the page blank.', 'waitcast' ); ?></span>
	<span hidden data-wc-string="failed"><?php esc_html_e( 'The site did not answer. Try again.', 'waitcast' ); ?></span>

	<template data-wc-item>
		<li class="wc-content-item">
			<div class="wc-content-row">
				<?php foreach ( $waitcast_kinds as $waitcast_kind => $waitcast_info ) : ?>
					<span class="wc-content-kind" data-wc-kind="<?php echo esc_attr( $waitcast_kind ); ?>" title="<?php echo esc_attr( $waitcast_info[1] ); ?>" hidden>
						<?php echo $waitcast_icon( $waitcast_info[0] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span class="screen-reader-text"><?php echo esc_html( $waitcast_info[1] ); ?></span>
					</span>
				<?php endforeach; ?>
				<div class="wc-content-what">
					<strong class="wc-content-title" data-wc-title></strong>
					<span class="wc-content-meta">
						<span data-wc-seconds>
							<?php
							/* translators: %s: a number of seconds. */
							echo esc_html( sprintf( __( '%s s', 'waitcast' ), '{{seconds}}' ) );
							?>
						</span>
						<span data-wc-size></span>
						<span class="wc-content-ruled" data-wc-ruled hidden><?php esc_html_e( 'With rules', 'waitcast' ); ?></span>
					</span>
				</div>
				<div class="wc-content-tools">
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-icon" data-wc-move="-1">
						<?php echo $waitcast_icon( 'chevron-up' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span class="screen-reader-text"><?php esc_html_e( 'Move up', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-icon" data-wc-move="1">
						<?php echo $waitcast_icon( 'chevron-down' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span class="screen-reader-text"><?php esc_html_e( 'Move down', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-neutral" data-wc-toggle aria-expanded="false">
						<?php echo $waitcast_icon( 'advanced' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Rules', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-danger wc-btn-icon" data-wc-remove>
						<?php echo $waitcast_icon( 'trash' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span class="screen-reader-text"><?php esc_html_e( 'Remove', 'waitcast' ); ?></span>
					</button>
				</div>
			</div>
			<form class="wc-content-rules" data-wc-rules hidden>
				<div class="wc-content-grid">
					<label data-wc-for="image page">
						<span><?php esc_html_e( 'Seconds on screen', 'waitcast' ); ?></span>
						<input type="number" class="small-text" name="duration" min="1" max="<?php echo esc_attr( (string) ContentItems::DURATION_MAX ); ?>" step="1">
					</label>
					<label data-wc-for="page">
						<span><?php esc_html_e( 'Reload every (seconds, 0 for never)', 'waitcast' ); ?></span>
						<input type="number" class="small-text" name="reload" required min="0" max="<?php echo esc_attr( (string) ContentItems::RELOAD_MAX ); ?>" step="1">
					</label>
					<label>
						<span><?php esc_html_e( 'From the date', 'waitcast' ); ?></span>
						<input type="date" name="starts_on">
					</label>
					<label>
						<span><?php esc_html_e( 'Until the date', 'waitcast' ); ?></span>
						<input type="date" name="ends_on">
					</label>
					<label>
						<span><?php esc_html_e( 'From the time', 'waitcast' ); ?></span>
						<input type="time" name="time_from">
					</label>
					<label>
						<span><?php esc_html_e( 'Until the time', 'waitcast' ); ?></span>
						<input type="time" name="time_to">
					</label>
				</div>
				<fieldset class="wc-content-choices">
					<legend><?php esc_html_e( 'Weekdays', 'waitcast' ); ?></legend>
					<?php foreach ( $weekdays as $waitcast_bit => $waitcast_day ) : ?>
						<label><input type="checkbox" name="weekdays" value="<?php echo esc_attr( (string) $waitcast_bit ); ?>"> <?php echo esc_html( $waitcast_day ); ?></label>
					<?php endforeach; ?>
				</fieldset>
				<fieldset class="wc-content-choices" data-wc-panels-field>
					<legend><?php esc_html_e( 'Panels', 'waitcast' ); ?></legend>
					<span data-wc-panels></span>
					<p class="description"><?php esc_html_e( 'None ticked: every panel of the location.', 'waitcast' ); ?></p>
				</fieldset>
				<p class="description"><?php esc_html_e( 'Empty fields mean no rule. A time window ends before its end time and does not cross midnight.', 'waitcast' ); ?></p>
				<div class="wc-admin-actions">
					<button type="submit" class="wc-btn wc-btn-primary wc-btn-inline">
						<?php echo $waitcast_icon( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Save rules', 'waitcast' ); ?></span>
					</button>
				</div>
			</form>
		</li>
	</template>
</div>
