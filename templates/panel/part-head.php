<?php
/**
 * The logo, then the weather and the clock (#225). A part the layouts
 * include; layout A puts the two on lines of their own.
 *
 * Right of the clock, the device's own state (#238), each glyph hidden
 * until `panel.js` shows it: a connection that failed, media still
 * downloading (its ring is `--wc-p-progress`) and media that does not fit
 * the storage limit. They are for whoever looks after the panel, so they
 * carry no words.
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
	<span class="wc-panel-status" aria-hidden="true">
		<span class="wc-panel-status-net" data-waitcast-status="net" hidden>
			<span class="wc-panel-status-low"><?php echo WaitCast\Icons::svg( 'wifi' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?><?php echo WaitCast\Icons::svg( 'wifi' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?></span>
			<span class="wc-panel-status-lost"><?php echo WaitCast\Icons::svg( 'wifi' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?><?php echo WaitCast\Icons::svg( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?></span>
		</span>
		<span class="wc-panel-status-download" data-waitcast-status="download" hidden><?php echo WaitCast\Icons::svg( 'download' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?></span>
		<span class="wc-panel-status-storage" data-waitcast-status="storage" hidden><span class="wc-panel-status-fill"></span><?php echo WaitCast\Icons::svg( 'database' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?><span class="wc-panel-status-mark">!</span></span>
	</span>
</div>
