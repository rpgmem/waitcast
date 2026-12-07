<?php
/**
 * The logo, then the weather and the clock (#225). A part the layouts
 * include; layout A puts the two on lines of their own.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<div class="wc-panel-logo" data-waitcast-panel="logo"></div>
<div class="wc-panel-now">
	<div class="wc-panel-weather" data-waitcast-panel="weather" hidden>
		<?php foreach ( WaitCast\Panel\Weather::ICON_NAMES as $waitcast_weather_icon ) : ?>
		<span class="wc-panel-weather-icon" data-waitcast-weather="<?php echo esc_attr( $waitcast_weather_icon ); ?>" hidden><?php echo WaitCast\Icons::svg( $waitcast_weather_icon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?></span>
		<?php endforeach; ?>
		<span class="wc-panel-weather-now">{{temperature}}°</span>
		<span class="wc-panel-weather-range"><span>↑ {{high}}°</span><span>↓ {{low}}°</span></span>
	</div>
	<time class="wc-panel-clock" data-waitcast-panel="clock"></time>
</div>
