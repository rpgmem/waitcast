<?php
/**
 * An agenda's fields (#477), for the add form and an item's rules: the
 * title, the calendars, their spaces (each shown only while its calendar is
 * ticked), the audiences indented under their parents, the days, the count
 * and what an event shows.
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

/**
 * Template variables.
 *
 * @var array{schedules: list<array{id: int, name: string, spaces: list<array{id: int, name: string}>}>, audiences: list<array{id: int, name: string, parent_id: int}>}|null $agenda
 */
return static function ( string $title ) use ( $agenda ): void {
	if ( null === $agenda ) {
		return;
	}
	$waitcast_children = array();
	foreach ( $agenda['audiences'] as $waitcast_audience ) {
		$waitcast_children[ $waitcast_audience['parent_id'] ][] = $waitcast_audience;
	}
	$waitcast_tree = array();
	$waitcast_walk = static function ( int $waitcast_parent, int $depth ) use ( &$waitcast_walk, &$waitcast_tree, $waitcast_children ): void {
		foreach ( $waitcast_children[ $waitcast_parent ] ?? array() as $waitcast_audience ) {
			$waitcast_tree[] = array( $waitcast_audience, $depth );
			if ( $depth < 5 ) {
				$waitcast_walk( $waitcast_audience['id'], $depth + 1 );
			}
		}
	};
	$waitcast_walk( 0, 0 );
	?>
	<div class="wc-content-grid">
		<label class="wc-content-wide">
			<span><?php esc_html_e( 'Title', 'waitcast' ); ?></span>
			<input type="text" class="regular-text" name="<?php echo esc_attr( $title ); ?>" required maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
		</label>
		<label>
			<span><?php esc_html_e( 'Days ahead, today included', 'waitcast' ); ?></span>
			<input type="number" class="small-text" name="agenda_days" required min="1" max="<?php echo esc_attr( (string) ContentItems::AGENDA_DAYS_MAX ); ?>" step="1" value="7">
		</label>
		<label>
			<span><?php esc_html_e( 'Events at most', 'waitcast' ); ?></span>
			<input type="number" class="small-text" name="agenda_count" required min="1" max="<?php echo esc_attr( (string) ContentItems::AGENDA_COUNT_MAX ); ?>" step="1" value="5">
		</label>
	</div>
	<fieldset class="wc-content-choices">
		<legend><?php esc_html_e( 'Calendars', 'waitcast' ); ?></legend>
		<?php foreach ( $agenda['schedules'] as $waitcast_schedule ) : ?>
			<label><input type="checkbox" name="agenda_schedules" value="<?php echo esc_attr( (string) $waitcast_schedule['id'] ); ?>" data-wc-agenda-schedule> <?php echo esc_html( $waitcast_schedule['name'] ); ?></label>
		<?php endforeach; ?>
		<?php if ( array() === $agenda['schedules'] ) : ?>
			<p class="description"><?php esc_html_e( 'Free Form Certificate has no public calendar yet.', 'waitcast' ); ?></p>
		<?php endif; ?>
		<p class="description"><?php esc_html_e( 'Tick at least one. Only public calendars are offered.', 'waitcast' ); ?></p>
	</fieldset>
	<fieldset class="wc-content-choices" data-wc-agenda-spaces>
		<legend><?php esc_html_e( 'Spaces', 'waitcast' ); ?></legend>
		<?php foreach ( $agenda['schedules'] as $waitcast_schedule ) : ?>
			<?php foreach ( $waitcast_schedule['spaces'] as $waitcast_space ) : ?>
				<label data-wc-agenda-of="<?php echo esc_attr( (string) $waitcast_schedule['id'] ); ?>"><input type="checkbox" name="agenda_spaces" value="<?php echo esc_attr( (string) $waitcast_space['id'] ); ?>"> <?php echo esc_html( $waitcast_space['name'] ); ?></label>
			<?php endforeach; ?>
		<?php endforeach; ?>
		<p class="description"><?php esc_html_e( 'The spaces of the ticked calendars. None ticked: every space.', 'waitcast' ); ?></p>
	</fieldset>
	<?php if ( array() !== $waitcast_tree ) : ?>
		<fieldset class="wc-content-choices">
			<legend><?php esc_html_e( 'Audiences', 'waitcast' ); ?></legend>
			<?php foreach ( $waitcast_tree as list( $waitcast_audience, $waitcast_depth ) ) : ?>
				<label class="wc-content-depth-<?php echo esc_attr( (string) $waitcast_depth ); ?>"><input type="checkbox" name="agenda_audiences" value="<?php echo esc_attr( (string) $waitcast_audience['id'] ); ?>"> <?php echo esc_html( $waitcast_audience['name'] ); ?></label>
			<?php endforeach; ?>
			<p class="description"><?php esc_html_e( 'An audience includes the ones under it. None ticked: every audience.', 'waitcast' ); ?></p>
		</fieldset>
	<?php endif; ?>
	<fieldset class="wc-content-choices">
		<legend><?php esc_html_e( 'Each event shows', 'waitcast' ); ?></legend>
		<label class="wc-toggle"><input type="checkbox" name="agenda_show" value="<?php echo esc_attr( (string) ContentItems::AGENDA_SPACE ); ?>" checked><span class="wc-toggle-track" aria-hidden="true"></span><span class="wc-toggle-label"><?php esc_html_e( 'Space', 'waitcast' ); ?></span></label>
		<label class="wc-toggle"><input type="checkbox" name="agenda_show" value="<?php echo esc_attr( (string) ContentItems::AGENDA_AUDIENCE ); ?>" checked><span class="wc-toggle-track" aria-hidden="true"></span><span class="wc-toggle-label"><?php esc_html_e( 'Audiences', 'waitcast' ); ?></span></label>
	</fieldset>
	<?php
};
