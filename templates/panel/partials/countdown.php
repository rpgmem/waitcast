<?php
/**
 * A countdown (#196), printed once beside the layouts. The content player
 * clones it, puts the item's title and text in it and fills the parts list
 * every second with a number and a unit; the units' names, one and many,
 * travel in the list's data attributes, so the script holds no string.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<article class="wc-countdown">
	<h2 class="wc-countdown-title" data-wc-countdown="title"></h2>
	<ol class="wc-countdown-parts" data-wc-countdown="parts"
		data-unit-day="<?php echo esc_attr_x( 'day', 'countdown unit, one', 'waitcast' ); ?>"
		data-unit-days="<?php echo esc_attr_x( 'days', 'countdown unit, many', 'waitcast' ); ?>"
		data-unit-hour="<?php echo esc_attr_x( 'hour', 'countdown unit, one', 'waitcast' ); ?>"
		data-unit-hours="<?php echo esc_attr_x( 'hours', 'countdown unit, many', 'waitcast' ); ?>"
		data-unit-minute="<?php echo esc_attr_x( 'minute', 'countdown unit, one', 'waitcast' ); ?>"
		data-unit-minutes="<?php echo esc_attr_x( 'minutes', 'countdown unit, many', 'waitcast' ); ?>"
		data-unit-second="<?php echo esc_attr_x( 'second', 'countdown unit, one', 'waitcast' ); ?>"
		data-unit-seconds="<?php echo esc_attr_x( 'seconds', 'countdown unit, many', 'waitcast' ); ?>"></ol>
	<p class="wc-countdown-text" data-wc-countdown="text" hidden></p>
</article>
