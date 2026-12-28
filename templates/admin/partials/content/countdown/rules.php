<?php
/**
 * The rules of a countdown that no other kind takes, in an item's rules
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
 * @var callable(string): void $waitcast_countdown_fields A countdown's fields.
 */
?>
<fieldset class="wc-content-choices" data-wc-for="countdown">
	<legend><?php esc_html_e( 'On screen', 'waitcast' ); ?></legend>
	<div class="wc-content-grid">
		<?php $waitcast_countdown_fields( 'countdown_' ); ?>
	</div>
</fieldset>
