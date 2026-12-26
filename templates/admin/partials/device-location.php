<?php
/**
 * A device's location on its configuration screen (#799): an issuer's or a
 * panel's. Required by templates/admin/issuer.php and templates/admin/panel.php,
 * which hand it `$device`, `$locations` (id => name), `$values['location']`,
 * `$waitcast_icon`, `$waitcast_invalid`, `$waitcast_reason` and
 * `$waitcast_form` (`issuer` or `panel`, the ids' prefix).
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
 * @var array<string, mixed> $device
 * @var array<int, string> $locations
 * @var array{location: int} $values
 * @var \Closure(string): string $waitcast_icon
 * @var \Closure(string): string $waitcast_invalid
 * @var \Closure(string): void $waitcast_reason
 * @var string $waitcast_form
 */
if ( count( $locations ) < 2 ) {
	return;
}
$waitcast_field = 'waitcast-' . $waitcast_form . '-location';
?>
<section class="wc-admin-card" aria-labelledby="<?php echo esc_attr( $waitcast_field ); ?>-title">
	<h2 id="<?php echo esc_attr( $waitcast_field ); ?>-title">
		<?php echo $waitcast_icon( 'map-pin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Location', 'waitcast' ); ?></span>
	</h2>
	<div class="wc-admin-field">
		<label for="<?php echo esc_attr( $waitcast_field ); ?>"><?php esc_html_e( 'Where this device works', 'waitcast' ); ?></label>
		<select id="<?php echo esc_attr( $waitcast_field ); ?>" name="location" <?php echo $waitcast_invalid( 'location' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes or nothing. ?>>
			<?php foreach ( $locations as $waitcast_location_id => $waitcast_location_name ) : ?>
				<option value="<?php echo esc_attr( (string) $waitcast_location_id ); ?>" <?php selected( $values['location'], $waitcast_location_id ); ?>><?php echo esc_html( $waitcast_location_name ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php $waitcast_reason( 'location' ); ?>
		<p class="description"><?php esc_html_e( 'Moving the device takes effect at its next request, with no new pairing. Its queue choice is cleared, because queues belong to a location, and a panel leaves its sync group; every other setting stays. Tickets and access records already issued stay at the location they were issued at.', 'waitcast' ); ?></p>
	</div>
</section>
