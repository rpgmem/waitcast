<?php
/**
 * The rules of a text that no other kind takes, in an item's rules
 * form (`templates/admin/content.php`, #751).
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var callable(string): void $waitcast_text_fields A text's fields.
 */
?>
<fieldset class="wc-content-choices" data-wc-for="text">
	<legend><?php esc_html_e( 'On screen', 'waitcast' ); ?></legend>
	<div class="wc-content-grid">
		<?php $waitcast_text_fields( 'text_' ); ?>
	</div>
</fieldset>
