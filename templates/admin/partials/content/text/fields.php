<?php
/**
 * A text's fields (#475), for the add form and an item's rules (#751).
 *
 * The closure `templates/admin/content.php` calls for both (#751).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Model\ContentItems;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return static function ( string $prefix ): void {
	?>
	<label class="wc-content-wide">
		<span><?php esc_html_e( 'Title', 'waitcast' ); ?></span>
		<input type="text" class="regular-text" name="<?php echo esc_attr( $prefix ); ?>title" required maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
	</label>
	<label class="wc-content-wide">
		<span><?php esc_html_e( 'Text (optional)', 'waitcast' ); ?></span>
		<input type="text" class="large-text" name="<?php echo esc_attr( $prefix ); ?>text" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TEXT_MAX ); ?>">
	</label>
	<?php
};
