<?php
/**
 * The rules of a post card that no other kind takes, in an item's rules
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
 * @var callable(bool): void $waitcast_show_boxes The boxes of what a card shows.
 */
?>
<fieldset class="wc-content-choices" data-wc-for="post">
	<legend><?php esc_html_e( 'The card shows', 'waitcast' ); ?></legend>
	<?php $waitcast_show_boxes( false ); ?>
</fieldset>
