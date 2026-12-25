<?php
/**
 * The rules of an online video that no other kind takes, in an item's rules
 * form (`templates/admin/content.php`, #751).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Model\ContentItems;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wc-content-grid" data-wc-for="stream">
	<label class="wc-content-wide">
		<span><?php esc_html_e( 'Video address', 'waitcast' ); ?></span>
		<input type="url" class="regular-text" name="stream_url" required placeholder="https://" maxlength="500" data-wc-stream-check-url>
	</label>
	<div class="wc-admin-state wc-stream-check" data-wc-stream-check aria-live="polite" hidden><p data-wc-stream-check-text></p></div>
</div>
<fieldset class="wc-content-choices" data-wc-for="stream">
	<legend><?php esc_html_e( 'Ends', 'waitcast' ); ?></legend>
	<div class="wc-segmented">
		<label class="wc-segmented-option"><input type="radio" name="stream_end" value="<?php echo esc_attr( ContentItems::STREAM_END_VIDEO ); ?>"><span class="wc-segmented-label"><?php esc_html_e( 'With the video', 'waitcast' ); ?></span></label>
		<label class="wc-segmented-option"><input type="radio" name="stream_end" value="<?php echo esc_attr( ContentItems::STREAM_END_TIME ); ?>"><span class="wc-segmented-label"><?php esc_html_e( 'After its seconds', 'waitcast' ); ?></span></label>
	</div>
	<p class="description"><?php esc_html_e( 'With the video, it ends when the video does, and at its seconds at most. After its seconds, it plays again until they pass. A live stream always plays for its seconds. In a playlist the seconds count for each video.', 'waitcast' ); ?></p>
</fieldset>
<fieldset class="wc-content-choices" data-wc-for="stream" data-wc-stream-turn hidden>
	<legend><?php esc_html_e( 'Each turn plays', 'waitcast' ); ?></legend>
	<div class="wc-segmented">
		<label class="wc-segmented-option"><input type="radio" name="stream_turn" value="<?php echo esc_attr( ContentItems::STREAM_TURN_WHOLE ); ?>"><span class="wc-segmented-label"><?php esc_html_e( 'The whole playlist', 'waitcast' ); ?></span></label>
		<label class="wc-segmented-option"><input type="radio" name="stream_turn" value="<?php echo esc_attr( ContentItems::STREAM_TURN_ONE ); ?>"><span class="wc-segmented-label"><?php esc_html_e( 'One video', 'waitcast' ); ?></span></label>
	</div>
	<p class="description"><?php esc_html_e( 'The whole playlist plays every video to the last, then the next item. One video plays the video after the one the panel played last, then the next item. After the last video the playlist starts again from the first. Each panel keeps its own place.', 'waitcast' ); ?></p>
</fieldset>
