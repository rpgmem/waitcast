<?php
/**
 * The rules of today's figures that no other kind takes, in an item's rules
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
<fieldset class="wc-content-choices" data-wc-for="figures">
	<legend><?php esc_html_e( 'On screen', 'waitcast' ); ?></legend>
	<div class="wc-content-grid">
		<label class="wc-content-wide">
			<span><?php esc_html_e( 'Title (empty for "Today at this reception")', 'waitcast' ); ?></span>
			<input type="text" class="regular-text" name="figures_title" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
		</label>
	</div>
</fieldset>
