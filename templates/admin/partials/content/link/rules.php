<?php
/**
 * The rules of a link card that no other kind takes, in an item's rules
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
<fieldset class="wc-content-choices" data-wc-for="link">
	<legend><?php esc_html_e( 'The card', 'waitcast' ); ?></legend>
	<div class="wc-content-grid">
		<label>
			<span><?php esc_html_e( 'Address for the QR code', 'waitcast' ); ?></span>
			<input type="url" class="regular-text" name="link_url" required placeholder="https://" maxlength="500">
		</label>
		<label>
			<span><?php esc_html_e( 'Title', 'waitcast' ); ?></span>
			<input type="text" class="regular-text" name="link_title" required maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
		</label>
		<label class="wc-content-wide">
			<span><?php esc_html_e( 'Text', 'waitcast' ); ?></span>
			<input type="text" class="regular-text" name="link_text" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TEXT_MAX ); ?>">
		</label>
	</div>
</fieldset>
