<?php
/**
 * A countdown's fields, for the add form and an item's rules: its
 * title, its text, its moment and what it shows (#196, #751).
 *
 * The closure `templates/admin/content.php` calls for both (#751).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Model\ContentItems;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$waitcast_countdown_shows = array(
	ContentItems::COUNTDOWN_DAYS    => __( 'Days', 'waitcast' ),
	ContentItems::COUNTDOWN_HOURS   => __( 'Days and hours', 'waitcast' ),
	ContentItems::COUNTDOWN_MINUTES => __( 'Days, hours and minutes', 'waitcast' ),
	ContentItems::COUNTDOWN_SECONDS => __( 'Days, hours, minutes and seconds', 'waitcast' ),
	ContentItems::COUNTDOWN_CLOCK   => __( 'Hours, minutes and seconds', 'waitcast' ),
);
return static function ( string $prefix ) use ( $waitcast_countdown_shows ): void {
	?>
	<label>
		<span><?php esc_html_e( 'Title', 'waitcast' ); ?></span>
		<input type="text" class="regular-text" name="<?php echo esc_attr( $prefix ); ?>caption_title" required maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
	</label>
	<label>
		<span><?php esc_html_e( 'Count down to', 'waitcast' ); ?></span>
		<input type="datetime-local" name="countdown_at" required step="60">
	</label>
	<label>
		<span><?php esc_html_e( 'Show', 'waitcast' ); ?></span>
		<select name="countdown_show">
			<?php foreach ( $waitcast_countdown_shows as $waitcast_value => $waitcast_label ) : ?>
				<option value="<?php echo esc_attr( $waitcast_value ); ?>"><?php echo esc_html( $waitcast_label ); ?></option>
			<?php endforeach; ?>
		</select>
	</label>
	<label class="wc-content-wide">
		<span><?php esc_html_e( 'Text under the count (optional)', 'waitcast' ); ?></span>
		<input type="text" class="regular-text" name="<?php echo esc_attr( $prefix ); ?>caption_text" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TEXT_MAX ); ?>">
	</label>
	<?php
};
