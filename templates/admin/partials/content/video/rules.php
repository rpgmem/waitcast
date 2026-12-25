<?php
/**
 * The rules of a video that no other kind takes, in an item's rules
 * form (`templates/admin/content.php`, #751).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Model\ContentItems;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var callable(string): string $waitcast_icon An icon's markup, from the registry.
 */
?>
<fieldset class="wc-content-choices wc-content-caption" data-wc-for="video">
	<legend><?php esc_html_e( 'On screen', 'waitcast' ); ?></legend>
	<div class="wc-content-grid">
		<div class="wc-content-setting">
			<span class="wc-content-label"><?php esc_html_e( 'Fit', 'waitcast' ); ?></span>
			<div class="wc-segmented">
				<label class="wc-segmented-option"><input type="radio" name="video_fit" value="whole"><span class="wc-segmented-label"><?php esc_html_e( 'Show it whole', 'waitcast' ); ?></span></label>
				<label class="wc-segmented-option"><input type="radio" name="video_fit" value="cover"><span class="wc-segmented-label"><?php esc_html_e( 'Fill the screen', 'waitcast' ); ?></span></label>
			</div>
		</div>
		<div class="wc-content-setting" data-wc-video-blur>
			<span class="wc-content-label"><?php esc_html_e( 'Blurred background', 'waitcast' ); ?></span>
			<div class="wc-segmented">
				<label class="wc-segmented-option"><input type="radio" name="video_blur" value="contain"><span class="wc-segmented-label"><?php esc_html_e( 'Off', 'waitcast' ); ?></span></label>
				<label class="wc-segmented-option"><input type="radio" name="video_blur" value="frame"><span class="wc-segmented-label"><?php esc_html_e( 'Light', 'waitcast' ); ?></span></label>
				<label class="wc-segmented-option"><input type="radio" name="video_blur" value="blur"><span class="wc-segmented-label"><?php esc_html_e( 'In motion', 'waitcast' ); ?></span></label>
			</div>
		</div>
		<div class="wc-content-setting">
			<span class="wc-content-label"><?php esc_html_e( 'Show the text', 'waitcast' ); ?></span>
			<div class="wc-segmented">
				<label class="wc-segmented-option"><input type="radio" name="video_show" value="start"><span class="wc-segmented-label"><?php esc_html_e( 'First seconds', 'waitcast' ); ?></span></label>
				<label class="wc-segmented-option"><input type="radio" name="video_show" value="whole"><span class="wc-segmented-label"><?php esc_html_e( 'Whole video', 'waitcast' ); ?></span></label>
				<label class="wc-segmented-option"><input type="radio" name="video_show" value="card"><span class="wc-segmented-label"><?php esc_html_e( 'Opening card', 'waitcast' ); ?></span></label>
			</div>
		</div>
		<div class="wc-content-setting" data-wc-video-ground>
			<span class="wc-content-label"><?php esc_html_e( 'Text background', 'waitcast' ); ?></span>
			<div class="wc-segmented">
				<label class="wc-segmented-option"><input type="radio" name="video_ground" value="band"><span class="wc-segmented-label"><?php esc_html_e( 'Band', 'waitcast' ); ?></span></label>
				<label class="wc-segmented-option"><input type="radio" name="video_ground" value="fade"><span class="wc-segmented-label"><?php esc_html_e( 'Gradient', 'waitcast' ); ?></span></label>
			</div>
		</div>
		<label>
			<span><?php esc_html_e( 'Title over the video', 'waitcast' ); ?></span>
			<input type="text" class="regular-text" name="video_title" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
		</label>
		<label class="wc-content-wide">
			<span><?php esc_html_e( 'Text over the video', 'waitcast' ); ?></span>
			<input type="text" class="regular-text" name="video_text" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TEXT_MAX ); ?>">
		</label>
	</div>
	<p class="description"><?php esc_html_e( 'Empty for none. First seconds shows the text at the bottom for 8 seconds, then it fades; Whole video keeps it there. Opening card shows it for 5 seconds over the video\'s first frame, still, and then the video plays: those seconds add to the video\'s time.', 'waitcast' ); ?></p>
	<p class="description"><?php esc_html_e( 'For a video shaped unlike the screen, such as one recorded upright on a phone: Show it whole keeps all of it and Fill the screen crops it. Shown whole, the room left around it takes a blurred background: In motion plays a blurred copy of the video, Light shows a blurred still of it renewed every second, lighter for a weak panel, and Off leaves bars in the panel\'s background colour. A video shaped like the screen fills it either way.', 'waitcast' ); ?></p>
</fieldset>
<fieldset class="wc-content-choices wc-content-subtitles" data-wc-for="video" data-wc-subtitles>
	<legend><?php esc_html_e( 'Subtitles', 'waitcast' ); ?></legend>
	<input type="hidden" name="subtitle_id" value="">
	<p class="description" data-wc-subtitle-none><?php esc_html_e( 'No subtitles. A subtitle file named as the video (class.srt or class.vtt for class.mp4) is chosen by itself when the video is added.', 'waitcast' ); ?></p>
	<p data-wc-subtitle-chosen hidden><strong data-wc-subtitle-name></strong></p>
	<p class="description" data-wc-subtitle-match hidden><?php esc_html_e( 'Found by the video\'s name: nothing to do.', 'waitcast' ); ?></p>
	<div class="wc-admin-actions">
		<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-subtitle-choose>
			<?php echo $waitcast_icon( 'file' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Choose a subtitle file', 'waitcast' ); ?></span>
		</button>
		<button type="button" class="wc-btn wc-btn-caution wc-btn-inline" data-wc-subtitle-remove hidden>
			<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Remove the subtitles', 'waitcast' ); ?></span>
		</button>
	</div>
	<div class="wc-content-grid">
		<div class="wc-content-setting">
			<span class="wc-content-label"><?php esc_html_e( 'Colour', 'waitcast' ); ?></span>
			<div class="wc-segmented">
				<label class="wc-segmented-option"><input type="radio" name="subtitle_color" value="white"><span class="wc-segmented-label"><?php esc_html_e( 'White', 'waitcast' ); ?></span></label>
				<label class="wc-segmented-option"><input type="radio" name="subtitle_color" value="yellow"><span class="wc-segmented-label"><?php esc_html_e( 'Yellow', 'waitcast' ); ?></span></label>
			</div>
		</div>
		<div class="wc-content-setting">
			<span class="wc-content-label"><?php esc_html_e( 'Size', 'waitcast' ); ?></span>
			<div class="wc-segmented">
				<label class="wc-segmented-option"><input type="radio" name="subtitle_size" value="normal"><span class="wc-segmented-label"><?php esc_html_e( 'Normal', 'waitcast' ); ?></span></label>
				<label class="wc-segmented-option"><input type="radio" name="subtitle_size" value="large"><span class="wc-segmented-label"><?php esc_html_e( 'Large', 'waitcast' ); ?></span></label>
			</div>
		</div>
		<div class="wc-content-setting">
			<span class="wc-content-label"><?php esc_html_e( 'Show them', 'waitcast' ); ?></span>
			<div class="wc-segmented">
				<label class="wc-segmented-option"><input type="radio" name="subtitle_when" value="always"><span class="wc-segmented-label"><?php esc_html_e( 'Always', 'waitcast' ); ?></span></label>
				<label class="wc-segmented-option"><input type="radio" name="subtitle_when" value="muted"><span class="wc-segmented-label"><?php esc_html_e( 'Only without sound', 'waitcast' ); ?></span></label>
			</div>
		</div>
	</div>
	<p class="description"><?php esc_html_e( 'An .srt or .vtt file of the Media Library, kept as WebVTT. Only without sound hides them while the video plays its sound. A lower third moves them to the top.', 'waitcast' ); ?></p>
</fieldset>
