<?php
/**
 * The rules of an image that no other kind takes, in an item's rules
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
<fieldset class="wc-content-choices wc-content-caption" data-wc-for="image">
	<legend><?php esc_html_e( 'On screen', 'waitcast' ); ?></legend>
	<div class="wc-content-grid">
		<div class="wc-content-setting">
			<span class="wc-content-label"><?php esc_html_e( 'Fit', 'waitcast' ); ?></span>
			<div class="wc-segmented">
				<label class="wc-segmented-option"><input type="radio" name="image_fit" value="contain"><span class="wc-segmented-label"><?php esc_html_e( 'Whole image', 'waitcast' ); ?></span></label>
				<label class="wc-segmented-option"><input type="radio" name="image_fit" value="cover"><span class="wc-segmented-label"><?php esc_html_e( 'Fill the screen', 'waitcast' ); ?></span></label>
			</div>
		</div>
		<div class="wc-content-setting">
			<span class="wc-content-label"><?php esc_html_e( 'Text position', 'waitcast' ); ?></span>
			<div class="wc-segmented">
				<label class="wc-segmented-option"><input type="radio" name="caption_place" value="top"><span class="wc-segmented-label"><?php esc_html_e( 'Top', 'waitcast' ); ?></span></label>
				<label class="wc-segmented-option"><input type="radio" name="caption_place" value="middle"><span class="wc-segmented-label"><?php esc_html_e( 'Centre', 'waitcast' ); ?></span></label>
				<label class="wc-segmented-option"><input type="radio" name="caption_place" value="bottom"><span class="wc-segmented-label"><?php esc_html_e( 'Bottom', 'waitcast' ); ?></span></label>
			</div>
		</div>
		<div class="wc-content-setting">
			<span class="wc-content-label"><?php esc_html_e( 'Text background', 'waitcast' ); ?></span>
			<div class="wc-segmented">
				<label class="wc-segmented-option"><input type="radio" name="caption_ground" value="band"><span class="wc-segmented-label"><?php esc_html_e( 'Band', 'waitcast' ); ?></span></label>
				<label class="wc-segmented-option"><input type="radio" name="caption_ground" value="fade"><span class="wc-segmented-label"><?php esc_html_e( 'Gradient', 'waitcast' ); ?></span></label>
			</div>
		</div>
		<label>
			<span><?php esc_html_e( 'Title over the image', 'waitcast' ); ?></span>
			<input type="text" class="regular-text" name="caption_title" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
		</label>
		<label class="wc-content-wide">
			<span><?php esc_html_e( 'Text over the image', 'waitcast' ); ?></span>
			<input type="text" class="regular-text" name="caption_text" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TEXT_MAX ); ?>">
		</label>
	</div>
	<p class="description"><?php esc_html_e( 'Whole image keeps all of it, with bars where its shape differs from the screen; Fill the screen crops it. The title and the text are plain and lie on a band in the panel\'s colours or on a dark gradient, so the same picture can carry different messages.', 'waitcast' ); ?></p>
</fieldset>
