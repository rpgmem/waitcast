<?php
/**
 * The rules of an agenda that no other kind takes, in an item's rules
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
 * @var callable(string): void $waitcast_agenda_fields An agenda's fields.
 */
?>
<div class="wc-content-agenda" data-wc-for="agenda" data-wc-agenda-rules>
	<?php $waitcast_agenda_fields( 'agenda_title' ); ?>
</div>
