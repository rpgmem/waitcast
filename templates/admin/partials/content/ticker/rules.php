<?php
/**
 * The rules of a headlines ticker that no other kind takes, in an item's rules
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
 * @var callable(): void $waitcast_ticker_fields A ticker's source fields.
 */
?>
<div class="wc-content-ticker" data-wc-for="ticker" data-wc-ticker-rules>
	<?php $waitcast_ticker_fields(); ?>
</div>
