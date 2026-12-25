<?php
/**
 * The rules of a music track that no other kind takes, in an item's rules
 * form (`templates/admin/content.php`, #751).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Content\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<fieldset class="wc-content-choices" data-wc-for="music">
	<legend><?php esc_html_e( 'The track', 'waitcast' ); ?></legend>
	<div class="wc-content-grid">
		<label>
			<span><?php esc_html_e( 'Name', 'waitcast' ); ?></span>
			<input type="text" class="regular-text" name="track_title" required maxlength="<?php echo esc_attr( (string) Media::TRACK_MAX ); ?>">
		</label>
		<label>
			<span><?php esc_html_e( 'Artist', 'waitcast' ); ?></span>
			<input type="text" class="regular-text" name="track_artist" maxlength="<?php echo esc_attr( (string) Media::TRACK_MAX ); ?>">
		</label>
		<label>
			<span><?php esc_html_e( 'Album', 'waitcast' ); ?></span>
			<input type="text" class="regular-text" name="track_album" maxlength="<?php echo esc_attr( (string) Media::TRACK_MAX ); ?>">
		</label>
	</div>
	<p class="description"><?php esc_html_e( 'Saved in the Media Library, so the file shows the corrected details wherever it is used. Each panel chooses which of them it shows, in Devices → Configure.', 'waitcast' ); ?></p>
</fieldset>
