<?php
/**
 * The rules of a PDF that no other kind takes, in an item's rules
 * form (`templates/admin/content.php`, #751).
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<fieldset class="wc-content-choices wc-content-pages" data-wc-for="pdf" data-wc-pdf>
	<legend><?php esc_html_e( 'Pages', 'waitcast' ); ?></legend>
	<?php /* translators: %d: how many of a PDF's pages were converted. */ ?>
	<p class="wc-content-pages-count" data-wc-pages-count data-format="<?php esc_attr_e( 'Pages converted to images: %d', 'waitcast' ); ?>"></p>
	<?php /* translators: %d: a page's number in its PDF. */ ?>
	<ol class="wc-content-pages-strip" data-wc-pages data-alt="<?php esc_attr_e( 'Page %d', 'waitcast' ); ?>"></ol>
	<p class="description" data-wc-pages-none><?php esc_html_e( 'No page is converted yet: the pages are drawn when the file is added, or in the background after it changes.', 'waitcast' ); ?></p>
	<div class="wc-content-setting">
		<span class="wc-content-label"><?php esc_html_e( 'Fit', 'waitcast' ); ?></span>
		<div class="wc-segmented">
			<label class="wc-segmented-option"><input type="radio" name="pdf_fit" value="contain"><span class="wc-segmented-label"><?php esc_html_e( 'Whole page', 'waitcast' ); ?></span></label>
			<label class="wc-segmented-option"><input type="radio" name="pdf_fit" value="cover"><span class="wc-segmented-label"><?php esc_html_e( 'Fill the screen', 'waitcast' ); ?></span></label>
		</div>
	</div>
	<?php /* translators: %d: how many seconds a PDF stays on screen, all its pages together. */ ?>
	<p class="description" data-wc-pages-total data-format="<?php esc_attr_e( 'The seconds on screen are each page\'s: the whole PDF stays on screen for %d seconds.', 'waitcast' ); ?>"></p>
</fieldset>
