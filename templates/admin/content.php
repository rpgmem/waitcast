<?php
/**
 * WaitCast → Content.
 *
 * Printed by Admin\ContentPage::render(), which hands it `$weekdays` (bit =>
 * the site's abbreviation, in the site's week order) and the Message on
 * panels card's `$panel_messages` and `$panel_feedback`. It holds no item and
 * every string: `assets/js/admin-content.js` fills the lists from the REST
 * routes and clones the `<template>` below for each item.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Content\Kinds;
use WaitCast\Content\LocationCopy;
use WaitCast\Admin\SettingsPage;
use WaitCast\Content\Media;
use WaitCast\Content\PdfPages;
use WaitCast\Content\Posts;
use WaitCast\Icons;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WaitCast\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array<int, string> $weekdays
 * @var list<array{id: int, label: string, location: string, message: array{title: string, until: int}|null}> $panel_messages
 * @var array{notice: string, error: string} $panel_feedback
 * @var list<array{id: int, name: string}> $categories
 * @var int  $post_image The default post image's attachment, 0 for the built-in one (#106).
 * @var bool $can_save   Whether this account may change it (`options.php` asks `manage_options`).
 * @var array{schedules: list<array{id: int, name: string, spaces: list<array{id: int, name: string}>}>, audiences: list<array{id: int, name: string, parent_id: int}>}|null $agenda
 */
$waitcast_icon  = static fn( string $name ): string => Icons::svg( $name );
$waitcast_icons = array(
	ContentItems::KIND_IMAGE     => 'logo',
	ContentItems::KIND_VIDEO     => 'monitor',
	ContentItems::KIND_PDF       => 'file',
	ContentItems::KIND_PAGE      => 'globe',
	ContentItems::KIND_MUSIC     => 'music-track',
	ContentItems::KIND_POST      => 'file',
	ContentItems::KIND_LINK      => 'qr',
	ContentItems::KIND_FIGURES   => 'gauge',
	ContentItems::KIND_COUNTDOWN => 'clock',
	ContentItems::KIND_TEXT      => 'text',
	ContentItems::KIND_TICKER    => 'news',
	ContentItems::KIND_AGENDA    => 'calendar-check',
	ContentItems::KIND_STREAM    => 'monitor',
);
$waitcast_kinds = array();
foreach ( Kinds::titles() as $waitcast_kind => $waitcast_title ) {
	$waitcast_kinds[ $waitcast_kind ] = array( $waitcast_icons[ $waitcast_kind ] ?? 'file', $waitcast_title );
}$waitcast_countdown_shows = array(
	ContentItems::COUNTDOWN_DAYS    => __( 'Days', 'waitcast' ),
	ContentItems::COUNTDOWN_HOURS   => __( 'Days and hours', 'waitcast' ),
	ContentItems::COUNTDOWN_MINUTES => __( 'Days, hours and minutes', 'waitcast' ),
	ContentItems::COUNTDOWN_SECONDS => __( 'Days, hours, minutes and seconds', 'waitcast' ),
	ContentItems::COUNTDOWN_CLOCK   => __( 'Hours, minutes and seconds', 'waitcast' ),
);
$waitcast_countdown_fields = static function ( string $prefix ) use ( $waitcast_countdown_shows ): void {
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
$waitcast_text_fields      = static function ( string $prefix ): void {
	?>
	<label class="wc-content-wide">
		<span><?php esc_html_e( 'Title', 'waitcast' ); ?></span>
		<input type="text" class="regular-text" name="<?php echo esc_attr( $prefix ); ?>title" required maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
	</label>
	<label class="wc-content-wide">
		<span><?php esc_html_e( 'Text (optional)', 'waitcast' ); ?></span>
		<input type="text" class="large-text" name="<?php echo esc_attr( $prefix ); ?>text" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TEXT_MAX ); ?>">
	</label>
	<?php
};
/**
 * An agenda's fields (#477), for the add form and an item's rules: the
 * title, the calendars, their spaces (each shown only while its calendar is
 * ticked), the audiences indented under their parents, the days, the count
 * and what an event shows.
 */
$waitcast_agenda_fields = static function ( string $title ) use ( $agenda ): void {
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
/**
 * A ticker's source fields (#648), for the add form and an item's rules:
 * where the headlines come from, up to five feeds (each row is cloned from
 * `template[data-wc-feed-row]`), how often the site reads them, the name the
 * site's posts go by and what each headline shows. The categories and the
 * site's name matter only with posts (`data-wc-ticker-posts`), the feeds only
 * with feeds (`data-wc-ticker-feeds`).
 */
$waitcast_ticker_fields = static function (): void {
	$waitcast_site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	?>
	<div class="wc-content-setting">
		<span class="wc-content-label"><?php esc_html_e( 'Headlines from', 'waitcast' ); ?></span>
		<div class="wc-segmented" data-wc-ticker-source>
			<label class="wc-segmented-option"><input type="radio" name="ticker_source" value="<?php echo esc_attr( ContentItems::TICKER_POSTS ); ?>" checked><span class="wc-segmented-label"><?php esc_html_e( 'This site\'s posts', 'waitcast' ); ?></span></label>
			<label class="wc-segmented-option"><input type="radio" name="ticker_source" value="<?php echo esc_attr( ContentItems::TICKER_FEEDS ); ?>"><span class="wc-segmented-label"><?php esc_html_e( 'Feeds', 'waitcast' ); ?></span></label>
			<label class="wc-segmented-option"><input type="radio" name="ticker_source" value="<?php echo esc_attr( ContentItems::TICKER_BOTH ); ?>"><span class="wc-segmented-label"><?php esc_html_e( 'Both', 'waitcast' ); ?></span></label>
		</div>
	</div>
	<fieldset class="wc-content-choices wc-content-feeds" data-wc-ticker-feeds hidden>
		<legend><?php esc_html_e( 'Feeds (RSS or Atom)', 'waitcast' ); ?></legend>
		<ol class="wc-content-feed-list" data-wc-feeds></ol>
		<button type="button" class="wc-btn wc-btn-create wc-btn-inline" data-wc-feed-add data-max="<?php echo esc_attr( (string) ContentItems::FEEDS_MAX ); ?>">
			<?php echo Icons::svg( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Add a feed', 'waitcast' ); ?></span>
		</button>
		<label class="wc-content-every">
			<span><?php esc_html_e( 'Read the feeds every (minutes, 30 to 240)', 'waitcast' ); ?></span>
			<input type="number" class="small-text" name="ticker_every" required min="<?php echo esc_attr( (string) ContentItems::FEED_EVERY_RANGE[0] ); ?>" max="<?php echo esc_attr( (string) ContentItems::FEED_EVERY_RANGE[1] ); ?>" step="1" value="<?php echo esc_attr( (string) ContentItems::FEED_EVERY ); ?>">
		</label>
		<p class="description">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: how many feeds a ticker reads at most. */
					__( 'Up to %d feeds. The site reads them and keeps their headlines, so the panels never reach the feeds; a feed that fails keeps its last headlines on the panels and shows in Needs a look. Without a name, a feed goes by its own title.', 'waitcast' ),
					ContentItems::FEEDS_MAX
				)
			);
			?>
		</p>
	</fieldset>
	<div class="wc-content-grid" data-wc-ticker-posts>
		<label class="wc-content-wide">
			<span><?php esc_html_e( 'Name for this site\'s posts', 'waitcast' ); ?></span>
			<input type="text" class="regular-text" name="ticker_site" maxlength="<?php echo esc_attr( (string) ContentItems::FEED_NAME_MAX ); ?>" placeholder="<?php echo esc_attr( $waitcast_site ); ?>">
		</label>
	</div>
	<fieldset class="wc-content-choices">
		<legend><?php esc_html_e( 'Each headline shows', 'waitcast' ); ?></legend>
		<label class="wc-toggle"><input type="checkbox" name="ticker_show" value="<?php echo esc_attr( (string) ContentItems::TICKER_SOURCE ); ?>"><span class="wc-toggle-track" aria-hidden="true"></span><span class="wc-toggle-label"><?php esc_html_e( 'Where it comes from', 'waitcast' ); ?></span></label>
		<label class="wc-toggle"><input type="checkbox" name="ticker_show" value="<?php echo esc_attr( (string) ContentItems::TICKER_AGE ); ?>"><span class="wc-toggle-track" aria-hidden="true"></span><span class="wc-toggle-label"><?php esc_html_e( 'How long ago it was published', 'waitcast' ); ?></span></label>
		<p class="description"><?php esc_html_e( 'How long ago is counted by the panel, in its language, so it stays right between readings. A headline with no date shows none.', 'waitcast' ); ?></p>
	</fieldset>
	<div class="wc-content-setting" data-wc-ticker-order-field>
		<span class="wc-content-label"><?php esc_html_e( 'Order of the headlines', 'waitcast' ); ?></span>
		<div class="wc-segmented">
			<label class="wc-segmented-option"><input type="radio" name="ticker_order" value="<?php echo esc_attr( ContentItems::TICKER_BY_DATE ); ?>" checked><span class="wc-segmented-label"><?php esc_html_e( 'By date', 'waitcast' ); ?></span></label>
			<label class="wc-segmented-option"><input type="radio" name="ticker_order" value="<?php echo esc_attr( ContentItems::TICKER_ALTERNATE ); ?>"><span class="wc-segmented-label"><?php esc_html_e( 'Taking turns between sources', 'waitcast' ); ?></span></label>
			<label class="wc-segmented-option"><input type="radio" name="ticker_order" value="<?php echo esc_attr( ContentItems::TICKER_GROUPED ); ?>"><span class="wc-segmented-label"><?php esc_html_e( 'One source at a time', 'waitcast' ); ?></span></label>
		</div>
		<p class="description"><?php esc_html_e( 'Only matters with more than one source: the site\'s posts and each feed are a source. By date mixes them newest first; taking turns shows one headline of each source in turn; one source at a time shows all of a source\'s headlines before the next.', 'waitcast' ); ?></p>
	</div>
	<div class="wc-content-setting">
		<span class="wc-content-label"><?php esc_html_e( 'Shows under', 'waitcast' ); ?></span>
		<div class="wc-segmented">
			<label class="wc-segmented-option"><input type="radio" name="ticker_under" value="<?php echo esc_attr( ContentItems::UNDER_ALL ); ?>" checked><span class="wc-segmented-label"><?php esc_html_e( 'Every item', 'waitcast' ); ?></span></label>
			<label class="wc-segmented-option"><input type="radio" name="ticker_under" value="<?php echo esc_attr( ContentItems::UNDER_KINDS ); ?>"><span class="wc-segmented-label"><?php esc_html_e( 'Some kinds', 'waitcast' ); ?></span></label>
			<label class="wc-segmented-option"><input type="radio" name="ticker_under" value="<?php echo esc_attr( ContentItems::UNDER_ITEMS ); ?>"><span class="wc-segmented-label"><?php esc_html_e( 'Some items', 'waitcast' ); ?></span></label>
		</div>
	</div>
	<fieldset class="wc-content-choices" data-wc-ticker-under="<?php echo esc_attr( ContentItems::UNDER_KINDS ); ?>" hidden>
		<legend><?php esc_html_e( 'Under these kinds', 'waitcast' ); ?></legend>
		<?php
		$waitcast_titles = Kinds::titles();
		foreach ( Kinds::underHeadlines() as $waitcast_kind ) :
			?>
			<label><input type="checkbox" name="ticker_kinds" value="<?php echo esc_attr( $waitcast_kind ); ?>"> <?php echo esc_html( $waitcast_titles[ $waitcast_kind ] ?? $waitcast_kind ); ?></label>
		<?php endforeach; ?>
	</fieldset>
	<fieldset class="wc-content-choices" data-wc-ticker-under="<?php echo esc_attr( ContentItems::UNDER_ITEMS ); ?>" hidden>
		<legend><?php esc_html_e( 'Under these items', 'waitcast' ); ?></legend>
		<ul class="wc-content-under-items" data-wc-ticker-items></ul>
		<p class="description" data-wc-ticker-items-empty hidden><?php esc_html_e( 'Nothing plays on screen yet.', 'waitcast' ); ?></p>
		<p class="description"><?php esc_html_e( 'An item deleted later leaves this list. When none is left, the ticker never shows and appears in Needs a look.', 'waitcast' ); ?></p>
	</fieldset>
	<fieldset class="wc-content-choices">
		<legend><?php esc_html_e( 'Take turns with other tickers', 'waitcast' ); ?></legend>
		<label class="wc-toggle"><input type="checkbox" name="ticker_cycle" value="1"><span class="wc-toggle-track" aria-hidden="true"></span><span class="wc-toggle-label"><?php esc_html_e( 'On', 'waitcast' ); ?></span></label>
		<div class="wc-content-passes" data-wc-ticker-cycle hidden>
			<label>
				<span><?php esc_html_e( 'Shown for (passes)', 'waitcast' ); ?></span>
				<input type="number" class="small-text" name="ticker_on" required min="<?php echo esc_attr( (string) ContentItems::TICKER_PASSES[0] ); ?>" max="<?php echo esc_attr( (string) ContentItems::TICKER_PASSES[1] ); ?>" step="1" value="2">
			</label>
			<label>
				<span><?php esc_html_e( 'Then out for (passes)', 'waitcast' ); ?></span>
				<input type="number" class="small-text" name="ticker_off" required min="<?php echo esc_attr( (string) ContentItems::TICKER_PASSES[0] ); ?>" max="<?php echo esc_attr( (string) ContentItems::TICKER_PASSES[1] ); ?>" step="1" value="1">
			</label>
		</div>
		<p class="description"><?php esc_html_e( 'A pass is one full run of the headlines across the screen. The switch waits for the pass to end, also when the item on screen changes.', 'waitcast' ); ?></p>
	</fieldset>
	<?php
};
$waitcast_shows = array(
	ContentItems::SHOW_EXCERPT  => __( 'Excerpt', 'waitcast' ),
	ContentItems::SHOW_DATE     => __( 'Date', 'waitcast' ),
	ContentItems::SHOW_CATEGORY => __( 'Category', 'waitcast' ),
);
/**
 * The category boxes, for the add form and an item's rules.
 */
$waitcast_categories = static function () use ( $categories ): void {
	foreach ( $categories as $waitcast_category ) {
		printf(
			'<label><input type="checkbox" name="post_categories" value="%1$s"> %2$s</label>',
			esc_attr( (string) $waitcast_category['id'] ),
			esc_html( $waitcast_category['name'] )
		);
	}
};
/**
 * The boxes of what a card shows, ticked by the defaults when asked.
 */
$waitcast_show_boxes = static function ( bool $defaults ) use ( $waitcast_shows ): void {
	foreach ( $waitcast_shows as $waitcast_bit => $waitcast_label ) {
		printf(
			'<label class="wc-toggle"><input type="checkbox" name="post_show" value="%1$s"%2$s><span class="wc-toggle-track" aria-hidden="true"></span><span class="wc-toggle-label">%3$s</span></label>',
			esc_attr( (string) $waitcast_bit ),
			$defaults && ContentItems::SHOW_EXCERPT === $waitcast_bit ? ' checked' : '',
			esc_html( $waitcast_label )
		);
	}
};
?>
<div class="wc-section wc-content" data-wc-content>
	<h2 class="wc-admin-title wc-section-title">
		<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Content', 'waitcast' ); ?></span>
	</h2>

	<?php
	// The Default post image card saves through the Settings API (#566),
	// whose notices are the screen's to print outside the Settings menu.
	settings_errors();
	?>
	<div class="wc-admin-state is-warning wc-content-message" data-wc-error role="alert" hidden>
		<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<p data-wc-error-text></p>
	</div>

	<div class="wc-admin-card wc-content-none" data-wc-none hidden>
		<p><?php esc_html_e( 'There is no location yet. Content belongs to a location and plays on its panels; once a location exists, its content is set here.', 'waitcast' ); ?></p>
	</div>

	<div class="wc-admin-layout" data-wc-screen hidden>
		<div class="wc-admin-main">
			<div class="wc-admin-card" data-wc-location-field>
				<div class="wc-admin-field">
					<label for="waitcast-content-location"><?php esc_html_e( 'Location', 'waitcast' ); ?></label>
					<select id="waitcast-content-location" data-wc-location>
						<option value="" data-wc-location-none><?php esc_html_e( 'Choose a location', 'waitcast' ); ?></option>
					</select>
				</div>
				<p class="description" data-wc-location-prompt><?php esc_html_e( 'Choose the location whose panels you want to change. Nothing is shown or saved until you do.', 'waitcast' ); ?></p>
			</div>

			<section class="wc-admin-card" aria-labelledby="waitcast-screen-title" data-wc-needs-location>
				<h2 id="waitcast-screen-title">
					<?php echo $waitcast_icon( 'monitor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'On screen', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'Images, videos, web pages and posts play in this order on every panel of the location, every day, all day. Open an item\'s rules to narrow it by date, weekday, time or panel.', 'waitcast' ); ?></p>
				<div class="wc-admin-field wc-content-order">
					<label for="waitcast-content-order"><?php esc_html_e( 'Play order', 'waitcast' ); ?></label>
					<select id="waitcast-content-order" data-wc-play-order="screen">
						<option value="<?php echo esc_attr( Locations::ORDER_SEQUENTIAL ); ?>"><?php esc_html_e( 'In order', 'waitcast' ); ?></option>
						<option value="<?php echo esc_attr( Locations::ORDER_RANDOM ); ?>"><?php esc_html_e( 'Shuffled', 'waitcast' ); ?></option>
					</select>
					<p class="description"><?php esc_html_e( 'Shuffled draws the list anew each round: nothing plays twice before every item that can play has played once.', 'waitcast' ); ?></p>
				</div>
				<ol class="wc-content-list" data-wc-list="screen"></ol>
				<ol class="wc-content-list wc-content-drafts" data-wc-drafts></ol>
				<p class="wc-content-empty" data-wc-empty="screen"><?php esc_html_e( 'Nothing plays on screen yet.', 'waitcast' ); ?></p>
				<?php if ( ! PdfPages::available( time() ) ) : ?>
					<p class="description wc-content-no-pdf"><?php echo esc_html( PdfPages::unavailable() ); ?></p>
				<?php endif; ?>
				<div class="wc-admin-actions wc-content-add">
					<button type="button" class="wc-btn wc-btn-create" data-wc-add-menu aria-haspopup="true" aria-expanded="false" aria-controls="waitcast-add-options">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add', 'waitcast' ); ?></span>
					</button>
					<div class="wc-content-add-options" id="waitcast-add-options" data-wc-add-options hidden>
						<button type="button" class="wc-content-add-option" data-wc-add="screen" data-wc-frame-title="<?php esc_attr_e( 'Images, videos and PDFs for the screen', 'waitcast' ); ?>" data-wc-frame-button="<?php esc_attr_e( 'Add to the screen', 'waitcast' ); ?>">
							<?php echo $waitcast_icon( 'image-plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Images, videos or PDFs', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-content-add-option" data-wc-draft="page">
							<?php echo $waitcast_icon( 'globe' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Web page', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-content-add-option" data-wc-draft="stream">
							<?php echo $waitcast_icon( 'monitor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Online video', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-content-add-option" data-wc-draft="latest">
							<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'The latest posts', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-content-add-option" data-wc-draft="one">
							<?php echo $waitcast_icon( 'file' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'One post or page', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-content-add-option" data-wc-draft="link">
							<?php echo $waitcast_icon( 'qr' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Link card', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-content-add-option" data-wc-draft="figures">
							<?php echo $waitcast_icon( 'gauge' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Today\'s figures', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-content-add-option" data-wc-draft="countdown">
							<?php echo $waitcast_icon( 'clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Countdown', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-content-add-option" data-wc-draft="text">
							<?php echo $waitcast_icon( 'text' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Text only', 'waitcast' ); ?></span>
						</button>
						<?php if ( null !== $agenda ) : ?>
							<button type="button" class="wc-content-add-option" data-wc-draft="agenda">
								<?php echo $waitcast_icon( 'calendar-check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<span><?php esc_html_e( 'Agenda', 'waitcast' ); ?></span>
							</button>
						<?php endif; ?>
					</div>
				</div>
				<details class="wc-content-formats">
					<summary><?php esc_html_e( 'Accepted formats', 'waitcast' ); ?></summary>
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: the largest image file, such as "15 MB", 2: the largest version a panel downloads, such as "2 MB". */
								__( 'Images: JPG, PNG or WebP of up to %1$s. WordPress makes smaller versions of each image, and each panel downloads only the one that fits its screen, which must be %2$s or less.', 'waitcast' ),
								size_format( Media::IMAGE_UPLOAD_BYTES ),
								size_format( Media::IMAGE_BYTES )
							)
						);
						?>
					</p>
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: the largest video file, such as "50 MB", 2: the longest video, in seconds. */
								__( 'Videos: MP4 with H.264 of up to %1$s, %2$d seconds and 1080p. A panel downloads the file as it is.', 'waitcast' ),
								size_format( Media::VIDEO_BYTES ),
								Media::VIDEO_SECONDS
							)
						);
						?>
					</p>
					<p class="description"><?php esc_html_e( 'A web page shows live, so a panel skips it while it has no connection. Some sites do not allow being shown inside another page.', 'waitcast' ); ?></p>
					<p class="description"><?php esc_html_e( 'A post plays as a card with its featured image, title and a QR code of its short link, which a person reads with a phone to take the post along. Only a published post without a password plays; one taken back leaves the panels.', 'waitcast' ); ?></p>
					<p class="description"><?php esc_html_e( 'A link card shows a title, a short text and a QR code of any address, such as a survey or a form, with a picture of your own if you choose one.', 'waitcast' ); ?></p>
					<p class="description"><?php esc_html_e( 'Today\'s figures show the tickets served today at the location and the average wait, live, never a name. They are skipped until the first ticket is served.', 'waitcast' ); ?></p>
					<p class="description"><?php esc_html_e( 'A countdown counts to a date and time under its title, with a text under the count if you write one. The panel counts on its own clock, offline too, and the countdown leaves the list once its moment has passed.', 'waitcast' ); ?></p>
					<p class="description"><?php esc_html_e( 'Text only shows a title and a short text on the panel\'s colours, with no picture, offline too. On a wide strip only the title shows.', 'waitcast' ); ?></p>
					<?php if ( null !== $agenda ) : ?>
						<p class="description"><?php esc_html_e( 'An agenda lists the coming events of Free Form Certificate\'s public calendars, by day, and hides each one once it is over. On a wide strip up to three show side by side.', 'waitcast' ); ?></p>
					<?php endif; ?>
				</details>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-ticker-title" data-wc-needs-location>
				<h2 id="waitcast-ticker-title">
					<?php echo $waitcast_icon( 'news' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Headlines ticker', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'A strip along the bottom of the panel with the latest headlines, from this site\'s posts, from up to five feeds or from both, running while the screen plays, whatever plays and during a call. It steps aside while a post plays, which already shows its own. A ticker can show under every item, under some kinds or under some items. When several can play, the first in this list shows, unless they take turns.', 'waitcast' ); ?></p>
				<ol class="wc-content-list" data-wc-list="ticker"></ol>
				<ol class="wc-content-list wc-content-drafts" data-wc-ticker-drafts></ol>
				<p class="wc-content-empty" data-wc-empty="ticker"><?php esc_html_e( 'No headlines ticker.', 'waitcast' ); ?></p>
				<div class="wc-admin-actions">
					<button type="button" class="wc-btn wc-btn-create" data-wc-draft="ticker">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add a ticker', 'waitcast' ); ?></span>
					</button>
				</div>
			</section>

			<section class="wc-admin-card" aria-labelledby="waitcast-music-title" data-wc-needs-location>
				<h2 id="waitcast-music-title">
					<?php echo $waitcast_icon( 'music' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Music', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'The tracks play one after another while the screen plays, and pause while a ticket is called.', 'waitcast' ); ?></p>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: the largest music file, such as "20 MB". */
							__( 'Music: MP3 or M4A of up to %s.', 'waitcast' ),
							size_format( Media::MUSIC_BYTES )
						)
					);
					?>
				</p>
				<div class="wc-admin-field wc-content-order">
					<label for="waitcast-music-order"><?php esc_html_e( 'Play order', 'waitcast' ); ?></label>
					<select id="waitcast-music-order" data-wc-play-order="music">
						<option value="<?php echo esc_attr( Locations::ORDER_SEQUENTIAL ); ?>"><?php esc_html_e( 'In order', 'waitcast' ); ?></option>
						<option value="<?php echo esc_attr( Locations::ORDER_RANDOM ); ?>"><?php esc_html_e( 'Shuffled', 'waitcast' ); ?></option>
					</select>
				</div>
				<ol class="wc-content-list" data-wc-list="music"></ol>
				<p class="wc-content-empty" data-wc-empty="music"><?php esc_html_e( 'No music.', 'waitcast' ); ?></p>
				<div class="wc-admin-actions">
					<button type="button" class="wc-btn wc-btn-create" data-wc-add="music" data-wc-frame-title="<?php esc_attr_e( 'Music', 'waitcast' ); ?>" data-wc-frame-button="<?php esc_attr_e( 'Add music', 'waitcast' ); ?>">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add music', 'waitcast' ); ?></span>
					</button>
				</div>
			</section>

			<?php
			$waitcast_builtin = Posts::builtInUrl();
			$waitcast_chosen  = $post_image > 0 ? wp_get_attachment_image_url( $post_image, 'medium' ) : false;
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php
				if ( $can_save ) {
					settings_fields( SettingsPage::GROUP );
				}
				?>
				<section class="wc-admin-card" id="waitcast-post-image" data-wc-image-field="post_image">
					<h2>
						<?php echo $waitcast_icon( 'news' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Default post image', 'waitcast' ); ?></span>
					</h2>
					<p class="description"><?php esc_html_e( 'A post without a featured image shows this image on a panel. Choose one from the Media Library, or keep the built-in image.', 'waitcast' ); ?></p>
					<figure class="wc-admin-image">
						<img src="<?php echo esc_url( is_string( $waitcast_chosen ) ? $waitcast_chosen : $waitcast_builtin ); ?>" alt="" data-wc-image-preview>
						<figcaption data-wc-image-caption>
							<span data-wc-image-label="fallback" <?php echo $post_image > 0 ? 'hidden' : ''; ?>><?php esc_html_e( 'The built-in image', 'waitcast' ); ?></span>
							<span data-wc-image-label="chosen" <?php echo $post_image > 0 ? '' : 'hidden'; ?>><?php esc_html_e( 'An image from the Media Library', 'waitcast' ); ?></span>
						</figcaption>
					</figure>
					<input type="hidden" name="<?php echo esc_attr( Settings::OPTION ); ?>[post_image]" value="<?php echo esc_attr( (string) $post_image ); ?>" data-wc-image-input>
					<div class="wc-admin-actions">
						<button type="button" class="wc-btn wc-btn-neutral" <?php disabled( ! $can_save ); ?> data-wc-image-choose data-wc-frame-title="<?php esc_attr_e( 'Default post image', 'waitcast' ); ?>" data-wc-frame-button="<?php esc_attr_e( 'Use this image', 'waitcast' ); ?>">
							<?php echo $waitcast_icon( 'image-plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Choose an image', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-btn wc-btn-caution" <?php disabled( ! $can_save ); ?> data-wc-image-reset <?php echo $post_image > 0 ? '' : 'hidden'; ?>>
							<?php echo $waitcast_icon( 'restore' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Use the built-in image', 'waitcast' ); ?></span>
						</button>
					</div>
					<p class="description"><?php esc_html_e( 'A JPG, PNG or WebP. The change reaches the panels when you save.', 'waitcast' ); ?></p>
					<?php if ( $can_save ) : ?>
						<div class="wc-admin-actions">
							<button type="submit" class="wc-btn wc-btn-primary wc-btn-inline">
								<?php echo $waitcast_icon( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<span><?php esc_html_e( 'Save changes', 'waitcast' ); ?></span>
							</button>
						</div>
					<?php else : ?>
						<p class="description"><?php esc_html_e( 'Only an administrator can change this.', 'waitcast' ); ?></p>
					<?php endif; ?>
				</section>
			</form>
		</div>

		<aside class="wc-admin-side">
			<div class="wc-admin-card" data-wc-needs-location>
				<h2>
					<?php echo $waitcast_icon( 'database' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Space on a panel', 'waitcast' ); ?></span>
				</h2>
				<p data-wc-usage>
					<?php
					/* translators: 1: the size of the files, such as "120 MB", 2: the limit, such as "1,024 MB". */
					echo esc_html( sprintf( __( '%1$s of %2$s', 'waitcast' ), '{{used}}', '{{limit}}' ) );
					?>
				</p>
				<div class="wc-content-meter"><span data-wc-meter></span></div>
				<p class="description"><?php esc_html_e( 'Each panel downloads its files before it plays them, so they play without delay and without a connection.', 'waitcast' ); ?></p>
				<div class="wc-admin-state is-warning" data-wc-over hidden>
					<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<p><?php esc_html_e( 'This is more than a panel keeps. The files past the limit will not play: remove some, or narrow them by panel or date.', 'waitcast' ); ?></p>
				</div>
			</div>
			<div class="wc-admin-card wc-content-copy" data-wc-needs-location data-wc-copy hidden>
				<h2>
					<?php echo $waitcast_icon( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Copy to other locations', 'waitcast' ); ?></span>
				</h2>
				<p class="description"><?php esc_html_e( 'Repeats this location\'s content, with its rules and schedules, in other locations. The files are the same; a narrowing to some panels does not travel, so the copies play on every panel there.', 'waitcast' ); ?></p>
				<fieldset class="wc-content-choices" data-wc-copy-targets>
					<legend><?php esc_html_e( 'Copy to', 'waitcast' ); ?></legend>
				</fieldset>
				<div class="wc-segmented">
					<label class="wc-segmented-option">
						<input type="radio" name="copy_mode" value="<?php echo esc_attr( LocationCopy::MODE_ADD ); ?>" checked data-wc-copy-mode>
						<span class="wc-segmented-label"><?php esc_html_e( 'Add to what they have', 'waitcast' ); ?></span>
					</label>
					<label class="wc-segmented-option">
						<input type="radio" name="copy_mode" value="<?php echo esc_attr( LocationCopy::MODE_REPLACE ); ?>" data-wc-copy-mode>
						<span class="wc-segmented-label"><?php esc_html_e( 'Replace what they have', 'waitcast' ); ?></span>
					</label>
				</div>
				<label class="wc-toggle"><input type="checkbox" data-wc-copy-orders><span class="wc-toggle-track" aria-hidden="true"></span><span class="wc-toggle-label"><?php esc_html_e( 'Also copy how the lists play', 'waitcast' ); ?></span></label>
				<div class="wc-admin-actions">
					<button type="button" class="wc-btn wc-btn-neutral" data-wc-copy-go>
						<?php echo $waitcast_icon( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Copy', 'waitcast' ); ?></span>
					</button>
				</div>
				<div class="wc-admin-state is-warning" data-wc-copy-confirm hidden>
					<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<div>
						<p><?php esc_html_e( 'Replace removes everything the chosen locations play now and puts this location\'s content in its place.', 'waitcast' ); ?></p>
						<div class="wc-admin-actions">
							<button type="button" class="wc-btn wc-btn-danger wc-btn-inline" data-wc-copy-yes><?php echo $waitcast_icon( 'trash' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?><span><?php esc_html_e( 'Replace', 'waitcast' ); ?></span></button>
							<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-copy-no><?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?><span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span></button>
						</div>
					</div>
				</div>
			</div>
		</aside>
	</div>

	<span class="screen-reader-text" data-wc-status role="status"></span>
	<span hidden data-wc-string="saved"><?php esc_html_e( 'Saved.', 'waitcast' ); ?></span>
	<span hidden data-wc-string="removed"><?php esc_html_e( 'Removed. The file stays in the Media Library.', 'waitcast' ); ?></span>
	<span hidden data-wc-string="framing"><?php esc_html_e( 'Saved. This site does not let other sites show it inside a frame, so panels show its card instead: its title, picture and description, with a code to open it on a phone.', 'waitcast' ); ?></span>
	<span hidden data-wc-string="embedded"><?php esc_html_e( 'Saved. This site does not let other sites show the page inside a frame, but it offers an embeddable version, such as a video\'s player, so panels show that instead.', 'waitcast' ); ?></span>
	<span hidden data-wc-string="framing_here"><?php esc_html_e( 'Saved. This site refuses to show the page inside a frame, and the refusal comes from the web server or a CDN, where WaitCast cannot lift it, so panels show its card instead. Allow framing by this site (SAMEORIGIN) there to show the page itself.', 'waitcast' ); ?></span>
	<span hidden data-wc-string="captured"><?php esc_html_e( 'Captured. Save the rules to use it.', 'waitcast' ); ?></span>
	<span hidden data-wc-string="capture_failed"><?php esc_html_e( 'The capture did not work. Try again, or choose an image.', 'waitcast' ); ?></span>
	<span hidden data-wc-string="protected"><?php esc_html_e( 'The file is now for panels only. Its old address no longer works.', 'waitcast' ); ?></span>
	<span hidden data-wc-string="copied"><?php esc_html_e( 'Copied. The other locations\' panels pick it up on their next check.', 'waitcast' ); ?></span>
	<span hidden data-wc-string="copy_none"><?php esc_html_e( 'Choose at least one location to copy to.', 'waitcast' ); ?></span>
	<span hidden data-wc-string="failed"><?php esc_html_e( 'The site did not answer. Try again.', 'waitcast' ); ?></span>

	<template data-wc-draft-template="page">
		<li class="wc-content-item is-draft">
			<form class="wc-content-draft" data-wc-draft-form>
				<input type="hidden" name="kind" value="page">
				<p class="wc-content-draft-title">
					<?php echo $waitcast_icon( 'globe' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<strong><?php esc_html_e( 'New web page', 'waitcast' ); ?></strong>
				</p>
				<label>
					<span><?php esc_html_e( 'Web page address', 'waitcast' ); ?></span>
					<input type="url" class="regular-text" name="url" required placeholder="https://" maxlength="500">
				</label>
				<div class="wc-admin-actions">
					<button type="submit" class="wc-btn wc-btn-create wc-btn-inline">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-draft-cancel>
						<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span>
					</button>
				</div>
			</form>
		</li>
	</template>

	<template data-wc-draft-template="stream">
		<li class="wc-content-item is-draft">
			<form class="wc-content-draft" data-wc-draft-form>
				<input type="hidden" name="kind" value="stream">
				<p class="wc-content-draft-title">
					<?php echo $waitcast_icon( 'monitor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<strong><?php esc_html_e( 'New online video', 'waitcast' ); ?></strong>
				</p>
				<label>
					<span><?php esc_html_e( 'Video address', 'waitcast' ); ?></span>
					<input type="url" class="regular-text" name="url" required placeholder="https://" maxlength="500" data-wc-stream-check-url>
				</label>
				<div class="wc-admin-state wc-stream-check" data-wc-stream-check aria-live="polite" hidden><p data-wc-stream-check-text></p></div>
				<p class="description"><?php esc_html_e( 'A YouTube or Vimeo video, or an HLS stream (.m3u8). It plays from the network and is never kept offline. A camera\'s RTSP needs a gateway that publishes HLS; see the documentation.', 'waitcast' ); ?></p>
				<div class="wc-admin-actions">
					<button type="submit" class="wc-btn wc-btn-create wc-btn-inline">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-draft-cancel>
						<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span>
					</button>
				</div>
			</form>
		</li>
	</template>

	<template data-wc-draft-template="figures">
		<li class="wc-content-item is-draft">
			<form class="wc-content-draft" data-wc-draft-form>
				<input type="hidden" name="kind" value="figures">
				<p class="wc-content-draft-title">
					<?php echo $waitcast_icon( 'gauge' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<strong><?php esc_html_e( 'New today\'s figures', 'waitcast' ); ?></strong>
				</p>
				<div class="wc-content-grid">
					<label class="wc-content-wide">
						<span><?php esc_html_e( 'Title (empty for "Today at this reception")', 'waitcast' ); ?></span>
						<input type="text" class="regular-text" name="caption_title" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
					</label>
				</div>
				<div class="wc-admin-actions">
					<button type="submit" class="wc-btn wc-btn-create wc-btn-inline">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-draft-cancel>
						<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span>
					</button>
				</div>
			</form>
		</li>
	</template>

	<template data-wc-draft-template="text">
		<li class="wc-content-item is-draft">
			<form class="wc-content-draft" data-wc-draft-form>
				<input type="hidden" name="kind" value="text">
				<p class="wc-content-draft-title">
					<?php echo $waitcast_icon( 'text' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<strong><?php esc_html_e( 'New text', 'waitcast' ); ?></strong>
				</p>
				<div class="wc-content-grid">
					<?php $waitcast_text_fields( 'caption_' ); ?>
				</div>
				<div class="wc-admin-actions">
					<button type="submit" class="wc-btn wc-btn-create wc-btn-inline">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-draft-cancel>
						<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span>
					</button>
				</div>
			</form>
		</li>
	</template>

	<template data-wc-draft-template="ticker">
		<li class="wc-content-item is-draft">
			<form class="wc-content-draft" data-wc-draft-form>
				<input type="hidden" name="kind" value="ticker">
				<p class="wc-content-draft-title">
					<?php echo $waitcast_icon( 'news' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<strong><?php esc_html_e( 'New headlines ticker', 'waitcast' ); ?></strong>
				</p>
				<?php $waitcast_ticker_fields(); ?>
				<div class="wc-content-grid">
					<label>
						<span><?php esc_html_e( 'How many', 'waitcast' ); ?></span>
						<input type="number" class="small-text" name="post_count" required min="1" max="<?php echo esc_attr( (string) ContentItems::POST_COUNT_MAX ); ?>" step="1" value="5">
					</label>
					<label>
						<span><?php esc_html_e( 'Skip the newest', 'waitcast' ); ?></span>
						<input type="number" class="small-text" name="post_offset" required min="0" max="<?php echo esc_attr( (string) ContentItems::POST_OFFSET_MAX ); ?>" step="1" value="0">
					</label>
					<label>
						<span><?php esc_html_e( 'Only the last days (0 for any age)', 'waitcast' ); ?></span>
						<input type="number" class="small-text" name="post_days" required min="0" max="<?php echo esc_attr( (string) ContentItems::POST_DAYS_MAX ); ?>" step="1" value="0">
					</label>
				</div>
				<?php if ( array() !== $categories ) : ?>
					<fieldset class="wc-content-choices" data-wc-ticker-posts>
						<legend><?php esc_html_e( 'Categories', 'waitcast' ); ?></legend>
						<?php $waitcast_categories(); ?>
						<p class="description"><?php esc_html_e( 'None ticked: every category.', 'waitcast' ); ?></p>
					</fieldset>
				<?php endif; ?>
				<div class="wc-admin-actions">
					<button type="submit" class="wc-btn wc-btn-create wc-btn-inline">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-draft-cancel>
						<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span>
					</button>
				</div>
			</form>
		</li>
	</template>

	<?php if ( null !== $agenda ) : ?>
		<template data-wc-draft-template="agenda">
			<li class="wc-content-item is-draft">
				<form class="wc-content-draft" data-wc-draft-form>
					<input type="hidden" name="kind" value="agenda">
					<p class="wc-content-draft-title">
						<?php echo $waitcast_icon( 'calendar-check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<strong><?php esc_html_e( 'New agenda', 'waitcast' ); ?></strong>
					</p>
					<?php $waitcast_agenda_fields( 'caption_title' ); ?>
					<div class="wc-admin-actions">
						<button type="submit" class="wc-btn wc-btn-create wc-btn-inline">
							<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Add', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-draft-cancel>
							<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span>
						</button>
					</div>
				</form>
			</li>
		</template>
	<?php endif; ?>

	<template data-wc-draft-template="countdown">
		<li class="wc-content-item is-draft">
			<form class="wc-content-draft" data-wc-draft-form>
				<input type="hidden" name="kind" value="countdown">
				<p class="wc-content-draft-title">
					<?php echo $waitcast_icon( 'clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<strong><?php esc_html_e( 'New countdown', 'waitcast' ); ?></strong>
				</p>
				<div class="wc-content-grid">
					<?php $waitcast_countdown_fields( '' ); ?>
				</div>
				<div class="wc-admin-actions">
					<button type="submit" class="wc-btn wc-btn-create wc-btn-inline">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-draft-cancel>
						<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span>
					</button>
				</div>
			</form>
		</li>
	</template>

	<template data-wc-draft-template="link">
		<li class="wc-content-item is-draft">
			<form class="wc-content-draft" data-wc-draft-form>
				<input type="hidden" name="kind" value="link">
				<p class="wc-content-draft-title">
					<?php echo $waitcast_icon( 'qr' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<strong><?php esc_html_e( 'New link card', 'waitcast' ); ?></strong>
				</p>
				<div class="wc-content-grid">
					<label>
						<span><?php esc_html_e( 'Address for the QR code', 'waitcast' ); ?></span>
						<input type="url" class="regular-text" name="url" required placeholder="https://" maxlength="500">
					</label>
					<label>
						<span><?php esc_html_e( 'Title', 'waitcast' ); ?></span>
						<input type="text" class="regular-text" name="caption_title" required maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
					</label>
					<label class="wc-content-wide">
						<span><?php esc_html_e( 'Text', 'waitcast' ); ?></span>
						<input type="text" class="regular-text" name="caption_text" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TEXT_MAX ); ?>">
					</label>
				</div>
				<div class="wc-admin-actions">
					<button type="submit" class="wc-btn wc-btn-create wc-btn-inline">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-draft-cancel>
						<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span>
					</button>
				</div>
			</form>
		</li>
	</template>

	<template data-wc-draft-template="post">
		<li class="wc-content-item is-draft">
			<form class="wc-content-draft" data-wc-draft-form>
				<input type="hidden" name="kind" value="post">
				<input type="hidden" name="source" value="latest">
				<p class="wc-content-draft-title" data-wc-source="latest">
					<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<strong><?php esc_html_e( 'New: the latest posts', 'waitcast' ); ?></strong>
				</p>
				<p class="wc-content-draft-title" data-wc-source="one" hidden>
					<?php echo $waitcast_icon( 'file' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<strong><?php esc_html_e( 'New: one post or page', 'waitcast' ); ?></strong>
				</p>
				<div class="wc-content-grid" data-wc-source="latest">
					<label>
						<span><?php esc_html_e( 'How many', 'waitcast' ); ?></span>
						<input type="number" class="small-text" name="post_count" required min="1" max="<?php echo esc_attr( (string) ContentItems::POST_COUNT_MAX ); ?>" step="1" value="3">
					</label>
					<label>
						<span><?php esc_html_e( 'Skip the newest', 'waitcast' ); ?></span>
						<input type="number" class="small-text" name="post_offset" required min="0" max="<?php echo esc_attr( (string) ContentItems::POST_OFFSET_MAX ); ?>" step="1" value="0">
					</label>
					<label>
						<span><?php esc_html_e( 'Only the last days (0 for any age)', 'waitcast' ); ?></span>
						<input type="number" class="small-text" name="post_days" required min="0" max="<?php echo esc_attr( (string) ContentItems::POST_DAYS_MAX ); ?>" step="1" value="0">
					</label>
				</div>
				<?php if ( array() !== $categories ) : ?>
					<fieldset class="wc-content-choices" data-wc-source="latest">
						<legend><?php esc_html_e( 'Categories', 'waitcast' ); ?></legend>
						<?php $waitcast_categories(); ?>
						<p class="description"><?php esc_html_e( 'None ticked: every category.', 'waitcast' ); ?></p>
					</fieldset>
				<?php endif; ?>
				<div class="wc-content-grid" data-wc-source="one" hidden>
					<label>
						<span><?php esc_html_e( 'Search posts and pages', 'waitcast' ); ?></span>
						<input type="search" class="regular-text" data-wc-post-search maxlength="100" disabled>
					</label>
					<label>
						<span><?php esc_html_e( 'Post or page', 'waitcast' ); ?></span>
						<select name="post_id" data-wc-post-select required disabled></select>
					</label>
				</div>
				<p class="wc-content-empty" data-wc-post-none hidden><?php esc_html_e( 'Nothing found.', 'waitcast' ); ?></p>
				<fieldset class="wc-content-choices">
					<legend><?php esc_html_e( 'The card shows', 'waitcast' ); ?></legend>
					<?php $waitcast_show_boxes( true ); ?>
				</fieldset>
				<div class="wc-admin-actions">
					<button type="submit" class="wc-btn wc-btn-create wc-btn-inline">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-draft-cancel>
						<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span>
					</button>
				</div>
			</form>
		</li>
	</template>

	<template data-wc-feed-row>
		<li class="wc-content-feed">
			<label>
				<span><?php esc_html_e( 'Feed address', 'waitcast' ); ?></span>
				<input type="url" class="regular-text" name="ticker_feed_url" required maxlength="<?php echo esc_attr( (string) ContentItems::FEED_URL_MAX ); ?>" placeholder="https://">
			</label>
			<label>
				<span><?php esc_html_e( 'Name (optional)', 'waitcast' ); ?></span>
				<input type="text" class="regular-text" name="ticker_feed_name" maxlength="<?php echo esc_attr( (string) ContentItems::FEED_NAME_MAX ); ?>">
			</label>
			<button type="button" class="wc-btn wc-btn-danger wc-btn-inline" data-wc-feed-remove>
				<?php echo $waitcast_icon( 'trash' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Remove', 'waitcast' ); ?></span>
			</button>
			<p class="description" data-wc-feed-status hidden></p>
		</li>
	</template>

	<template data-wc-item>
		<li class="wc-content-item">
			<div class="wc-content-row">
				<?php foreach ( $waitcast_kinds as $waitcast_kind => $waitcast_info ) : ?>
					<span class="wc-content-kind" data-wc-kind="<?php echo esc_attr( $waitcast_kind ); ?>" title="<?php echo esc_attr( $waitcast_info[1] ); ?>" hidden>
						<?php echo $waitcast_icon( $waitcast_info[0] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span class="screen-reader-text"><?php echo esc_html( $waitcast_info[1] ); ?></span>
					</span>
				<?php endforeach; ?>
				<div class="wc-content-what">
					<strong class="wc-content-title" data-wc-title></strong>
					<span class="wc-content-meta">
						<span data-wc-seconds>
							<?php
							/* translators: %s: a number of seconds. */
							echo esc_html( sprintf( __( '%s s', 'waitcast' ), '{{seconds}}' ) );
							?>
						</span>
						<span data-wc-size></span>
						<span class="wc-content-ruled" data-wc-ruled hidden><?php esc_html_e( 'With rules', 'waitcast' ); ?></span>
						<span class="wc-content-ruled" data-wc-card hidden title="<?php esc_attr_e( 'The page refuses to be shown inside a frame, so panels show its card: its title, picture and description, with a code to open it on a phone.', 'waitcast' ); ?>"><?php esc_html_e( 'Shown as a card', 'waitcast' ); ?></span>
						<span class="wc-content-ruled" data-wc-embed hidden title="<?php esc_attr_e( 'The page refuses to be shown inside a frame, so panels show its embeddable version, such as a video\'s player, which the site that publishes it allows.', 'waitcast' ); ?>"><?php esc_html_e( 'Shown embedded', 'waitcast' ); ?></span>
						<span class="wc-content-private" data-wc-private hidden title="<?php esc_attr_e( 'The file is off the internet: only paired panels download it.', 'waitcast' ); ?>">
							<?php echo $waitcast_icon( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<?php esc_html_e( 'Panels only', 'waitcast' ); ?>
						</span>
						<span class="wc-content-public" data-wc-public hidden title="<?php esc_attr_e( 'The file has a public address in the Media Library.', 'waitcast' ); ?>"><?php esc_html_e( 'Public', 'waitcast' ); ?></span>
						<span class="wc-content-only" data-wc-only data-wc-removed="<?php esc_attr_e( 'a removed panel', 'waitcast' ); ?>" hidden>
							<?php
							/* translators: %s: the names of the panels an item plays on, separated by commas. */
							echo esc_html( sprintf( __( 'Only on: %s', 'waitcast' ), '{{panels}}' ) );
							?>
						</span>
						<?php
						/* translators: 1: how many of the group's panels the item is marked on, 2: how many panels the group has, 3: the group's name. */
						$waitcast_sync = sprintf( __( 'Marked on %1$s of %2$s panels of group %3$s: it plays on none of them while they are in the group. Mark every panel of the group or none.', 'waitcast' ), '{{marked}}', '{{count}}', '{{group}}' );
						?>
						<span class="wc-content-sync" data-wc-sync="<?php echo esc_attr( $waitcast_sync ); ?>" role="note" hidden></span>
					</span>
				</div>
				<div class="wc-content-tools">
					<?php require __DIR__ . '/partials/move.php'; ?>
					<button type="button" class="wc-btn wc-btn-neutral" data-wc-toggle aria-expanded="false">
						<?php echo $waitcast_icon( 'advanced' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span data-wc-label="rules"><?php esc_html_e( 'Rules', 'waitcast' ); ?></span>
						<span data-wc-label="music" hidden><?php esc_html_e( 'Details and rules', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-caution wc-btn-icon" data-wc-protect hidden aria-expanded="false" title="<?php esc_attr_e( 'Make panels only', 'waitcast' ); ?>">
						<?php echo $waitcast_icon( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span class="screen-reader-text"><?php esc_html_e( 'Make panels only', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-danger wc-btn-icon" data-wc-remove>
						<?php echo $waitcast_icon( 'trash' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span class="screen-reader-text"><?php esc_html_e( 'Remove', 'waitcast' ); ?></span>
					</button>
				</div>
			</div>
			<div class="wc-content-protect" data-wc-protect-ask hidden>
				<p><?php esc_html_e( 'The file moves off the internet and only paired panels download it. Its current address stops working wherever it is used, on posts and pages included. This cannot be undone here.', 'waitcast' ); ?></p>
				<button type="button" class="wc-btn wc-btn-caution" data-wc-protect-yes>
					<?php echo $waitcast_icon( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<?php esc_html_e( 'Make panels only', 'waitcast' ); ?>
				</button>
				<button type="button" class="wc-btn wc-btn-neutral" data-wc-protect-no>
					<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<?php esc_html_e( 'Cancel', 'waitcast' ); ?>
				</button>
			</div>
			<form class="wc-content-rules" data-wc-rules hidden>
				<fieldset class="wc-content-choices" data-wc-for="music">
					<legend><?php esc_html_e( 'The track', 'waitcast' ); ?></legend>
					<div class="wc-content-grid">
						<label>
							<span><?php esc_html_e( 'Name', 'waitcast' ); ?></span>
							<input type="text" class="regular-text" name="track_title" required maxlength="<?php echo esc_attr( (string) Media::TRACK_MAX ); ?>">
						</label>
						<label>
							<span><?php esc_html_e( 'Artist', 'waitcast' ); ?></span>
							<input type="text" class="regular-text" name="track_artist" maxlength="<?php echo esc_attr( (string) Media::TRACK_MAX ); ?>">
						</label>
						<label>
							<span><?php esc_html_e( 'Album', 'waitcast' ); ?></span>
							<input type="text" class="regular-text" name="track_album" maxlength="<?php echo esc_attr( (string) Media::TRACK_MAX ); ?>">
						</label>
					</div>
					<p class="description"><?php esc_html_e( 'Saved in the Media Library, so the file shows the corrected details wherever it is used. Each panel chooses which of them it shows, in Devices → Configure.', 'waitcast' ); ?></p>
				</fieldset>
				<div class="wc-admin-state is-warning" data-wc-for="page" data-wc-stream-address>
					<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<p><?php esc_html_e( 'This address is a video. It still plays as a web page, which never ends with the video: add it again as an Online video and delete this item.', 'waitcast' ); ?></p>
				</div>
				<div class="wc-content-grid" data-wc-for="stream">
					<label class="wc-content-wide">
						<span><?php esc_html_e( 'Video address', 'waitcast' ); ?></span>
						<input type="url" class="regular-text" name="stream_url" required placeholder="https://" maxlength="500" data-wc-stream-check-url>
					</label>
					<div class="wc-admin-state wc-stream-check" data-wc-stream-check aria-live="polite" hidden><p data-wc-stream-check-text></p></div>
				</div>
				<fieldset class="wc-content-choices" data-wc-for="stream">
					<legend><?php esc_html_e( 'Ends', 'waitcast' ); ?></legend>
					<div class="wc-segmented">
						<label class="wc-segmented-option"><input type="radio" name="stream_end" value="<?php echo esc_attr( ContentItems::STREAM_END_VIDEO ); ?>"><span class="wc-segmented-label"><?php esc_html_e( 'With the video', 'waitcast' ); ?></span></label>
						<label class="wc-segmented-option"><input type="radio" name="stream_end" value="<?php echo esc_attr( ContentItems::STREAM_END_TIME ); ?>"><span class="wc-segmented-label"><?php esc_html_e( 'After its seconds', 'waitcast' ); ?></span></label>
					</div>
					<p class="description"><?php esc_html_e( 'With the video, it ends when the video does, and at its seconds at most. After its seconds, it plays again until they pass. A live stream always plays for its seconds. In a playlist the seconds count for each video.', 'waitcast' ); ?></p>
				</fieldset>
				<fieldset class="wc-content-choices" data-wc-for="stream" data-wc-stream-turn hidden>
					<legend><?php esc_html_e( 'Each turn plays', 'waitcast' ); ?></legend>
					<div class="wc-segmented">
						<label class="wc-segmented-option"><input type="radio" name="stream_turn" value="<?php echo esc_attr( ContentItems::STREAM_TURN_WHOLE ); ?>"><span class="wc-segmented-label"><?php esc_html_e( 'The whole playlist', 'waitcast' ); ?></span></label>
						<label class="wc-segmented-option"><input type="radio" name="stream_turn" value="<?php echo esc_attr( ContentItems::STREAM_TURN_ONE ); ?>"><span class="wc-segmented-label"><?php esc_html_e( 'One video', 'waitcast' ); ?></span></label>
					</div>
					<p class="description"><?php esc_html_e( 'The whole playlist plays every video to the last, then the next item. One video plays the video after the one the panel played last, then the next item. After the last video the playlist starts again from the first. Each panel keeps its own place.', 'waitcast' ); ?></p>
				</fieldset>
				<fieldset class="wc-content-choices" data-wc-for="video stream">
					<legend><?php esc_html_e( 'Sound', 'waitcast' ); ?></legend>
					<label class="wc-toggle"><input type="checkbox" name="video_sound" value="1"><span class="wc-toggle-track" aria-hidden="true"></span><span class="wc-toggle-label"><?php esc_html_e( 'Play the video\'s sound', 'waitcast' ); ?></span></label>
					<p class="description" data-wc-for="video"><?php esc_html_e( 'The music pauses while the video plays and goes on after it. A call pauses both. Without this, the video plays muted under the music.', 'waitcast' ); ?></p>
					<p class="description" data-wc-for="stream"><?php esc_html_e( 'It starts muted and takes its sound once it plays, while the music pauses. A call mutes it and a message pauses it. In a sync group only the first panel plays the sound.', 'waitcast' ); ?></p>
				</fieldset>
				<fieldset class="wc-content-choices wc-content-caption" data-wc-for="video">
					<legend><?php esc_html_e( 'On screen', 'waitcast' ); ?></legend>
					<div class="wc-content-grid">
						<div class="wc-content-setting">
							<span class="wc-content-label"><?php esc_html_e( 'Fit', 'waitcast' ); ?></span>
							<div class="wc-segmented">
								<label class="wc-segmented-option"><input type="radio" name="video_fit" value="whole"><span class="wc-segmented-label"><?php esc_html_e( 'Show it whole', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="video_fit" value="cover"><span class="wc-segmented-label"><?php esc_html_e( 'Fill the screen', 'waitcast' ); ?></span></label>
							</div>
						</div>
						<div class="wc-content-setting" data-wc-video-blur>
							<span class="wc-content-label"><?php esc_html_e( 'Blurred background', 'waitcast' ); ?></span>
							<div class="wc-segmented">
								<label class="wc-segmented-option"><input type="radio" name="video_blur" value="contain"><span class="wc-segmented-label"><?php esc_html_e( 'Off', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="video_blur" value="frame"><span class="wc-segmented-label"><?php esc_html_e( 'Light', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="video_blur" value="blur"><span class="wc-segmented-label"><?php esc_html_e( 'In motion', 'waitcast' ); ?></span></label>
							</div>
						</div>
						<div class="wc-content-setting">
							<span class="wc-content-label"><?php esc_html_e( 'Show the text', 'waitcast' ); ?></span>
							<div class="wc-segmented">
								<label class="wc-segmented-option"><input type="radio" name="video_show" value="start"><span class="wc-segmented-label"><?php esc_html_e( 'First seconds', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="video_show" value="whole"><span class="wc-segmented-label"><?php esc_html_e( 'Whole video', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="video_show" value="card"><span class="wc-segmented-label"><?php esc_html_e( 'Opening card', 'waitcast' ); ?></span></label>
							</div>
						</div>
						<div class="wc-content-setting" data-wc-video-ground>
							<span class="wc-content-label"><?php esc_html_e( 'Text background', 'waitcast' ); ?></span>
							<div class="wc-segmented">
								<label class="wc-segmented-option"><input type="radio" name="video_ground" value="band"><span class="wc-segmented-label"><?php esc_html_e( 'Band', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="video_ground" value="fade"><span class="wc-segmented-label"><?php esc_html_e( 'Gradient', 'waitcast' ); ?></span></label>
							</div>
						</div>
						<label>
							<span><?php esc_html_e( 'Title over the video', 'waitcast' ); ?></span>
							<input type="text" class="regular-text" name="video_title" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
						</label>
						<label class="wc-content-wide">
							<span><?php esc_html_e( 'Text over the video', 'waitcast' ); ?></span>
							<input type="text" class="regular-text" name="video_text" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TEXT_MAX ); ?>">
						</label>
					</div>
					<p class="description"><?php esc_html_e( 'Empty for none. First seconds shows the text at the bottom for 8 seconds, then it fades; Whole video keeps it there. Opening card shows it for 5 seconds over the video\'s first frame, still, and then the video plays: those seconds add to the video\'s time.', 'waitcast' ); ?></p>
					<p class="description"><?php esc_html_e( 'For a video shaped unlike the screen, such as one recorded upright on a phone: Show it whole keeps all of it and Fill the screen crops it. Shown whole, the room left around it takes a blurred background: In motion plays a blurred copy of the video, Light shows a blurred still of it renewed every second, lighter for a weak panel, and Off leaves bars in the panel\'s background colour. A video shaped like the screen fills it either way.', 'waitcast' ); ?></p>
				</fieldset>
				<fieldset class="wc-content-choices wc-content-subtitles" data-wc-for="video" data-wc-subtitles>
					<legend><?php esc_html_e( 'Subtitles', 'waitcast' ); ?></legend>
					<input type="hidden" name="subtitle_id" value="">
					<p class="description" data-wc-subtitle-none><?php esc_html_e( 'No subtitles. A subtitle file named as the video (class.srt or class.vtt for class.mp4) is chosen by itself when the video is added.', 'waitcast' ); ?></p>
					<p data-wc-subtitle-chosen hidden><strong data-wc-subtitle-name></strong></p>
					<p class="description" data-wc-subtitle-match hidden><?php esc_html_e( 'Found by the video\'s name: nothing to do.', 'waitcast' ); ?></p>
					<div class="wc-admin-actions">
						<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-subtitle-choose>
							<?php echo $waitcast_icon( 'file' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Choose a subtitle file', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-btn wc-btn-caution wc-btn-inline" data-wc-subtitle-remove hidden>
							<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Remove the subtitles', 'waitcast' ); ?></span>
						</button>
					</div>
					<div class="wc-content-grid">
						<div class="wc-content-setting">
							<span class="wc-content-label"><?php esc_html_e( 'Colour', 'waitcast' ); ?></span>
							<div class="wc-segmented">
								<label class="wc-segmented-option"><input type="radio" name="subtitle_color" value="white"><span class="wc-segmented-label"><?php esc_html_e( 'White', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="subtitle_color" value="yellow"><span class="wc-segmented-label"><?php esc_html_e( 'Yellow', 'waitcast' ); ?></span></label>
							</div>
						</div>
						<div class="wc-content-setting">
							<span class="wc-content-label"><?php esc_html_e( 'Size', 'waitcast' ); ?></span>
							<div class="wc-segmented">
								<label class="wc-segmented-option"><input type="radio" name="subtitle_size" value="normal"><span class="wc-segmented-label"><?php esc_html_e( 'Normal', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="subtitle_size" value="large"><span class="wc-segmented-label"><?php esc_html_e( 'Large', 'waitcast' ); ?></span></label>
							</div>
						</div>
						<div class="wc-content-setting">
							<span class="wc-content-label"><?php esc_html_e( 'Show them', 'waitcast' ); ?></span>
							<div class="wc-segmented">
								<label class="wc-segmented-option"><input type="radio" name="subtitle_when" value="always"><span class="wc-segmented-label"><?php esc_html_e( 'Always', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="subtitle_when" value="muted"><span class="wc-segmented-label"><?php esc_html_e( 'Only without sound', 'waitcast' ); ?></span></label>
							</div>
						</div>
					</div>
					<p class="description"><?php esc_html_e( 'An .srt or .vtt file of the Media Library, kept as WebVTT. Only without sound hides them while the video plays its sound. A lower third moves them to the top.', 'waitcast' ); ?></p>
				</fieldset>
				<div class="wc-content-grid">
					<label data-wc-can="timed">
						<span><?php esc_html_e( 'Seconds on screen', 'waitcast' ); ?></span>
						<input type="number" class="small-text" name="duration" min="1" max="<?php echo esc_attr( (string) ContentItems::DURATION_MAX ); ?>" step="1">
					</label>
					<label data-wc-for="page">
						<span><?php esc_html_e( 'Reload every (seconds, 0 for never)', 'waitcast' ); ?></span>
						<input type="number" class="small-text" name="reload" required min="0" max="<?php echo esc_attr( (string) ContentItems::RELOAD_MAX ); ?>" step="1">
					</label>
					<label data-wc-can="latest" data-wc-latest>
						<span><?php esc_html_e( 'How many', 'waitcast' ); ?></span>
						<input type="number" class="small-text" name="post_count" required min="1" max="<?php echo esc_attr( (string) ContentItems::POST_COUNT_MAX ); ?>" step="1">
					</label>
					<label data-wc-can="latest" data-wc-latest>
						<span><?php esc_html_e( 'Skip the newest', 'waitcast' ); ?></span>
						<input type="number" class="small-text" name="post_offset" required min="0" max="<?php echo esc_attr( (string) ContentItems::POST_OFFSET_MAX ); ?>" step="1">
					</label>
					<label data-wc-can="latest" data-wc-latest>
						<span><?php esc_html_e( 'Only the last days (0 for any age)', 'waitcast' ); ?></span>
						<input type="number" class="small-text" name="post_days" required min="0" max="<?php echo esc_attr( (string) ContentItems::POST_DAYS_MAX ); ?>" step="1">
					</label>
					<label>
						<span><?php esc_html_e( 'From the date', 'waitcast' ); ?></span>
						<input type="date" name="starts_on">
					</label>
					<label>
						<span><?php esc_html_e( 'Until the date', 'waitcast' ); ?></span>
						<input type="date" name="ends_on">
					</label>
					<label>
						<span><?php esc_html_e( 'From the time', 'waitcast' ); ?></span>
						<input type="time" name="time_from">
					</label>
					<label>
						<span><?php esc_html_e( 'Until the time', 'waitcast' ); ?></span>
						<input type="time" name="time_to">
					</label>
					<label>
						<span><?php esc_html_e( 'Play when', 'waitcast' ); ?></span>
						<select name="play_when" data-wc-play-when>
							<option value="<?php echo esc_attr( ContentItems::PLAY_ALWAYS ); ?>"><?php esc_html_e( 'Always', 'waitcast' ); ?></option>
							<option value="<?php echo esc_attr( ContentItems::PLAY_OPEN ); ?>"><?php esc_html_e( 'During opening hours', 'waitcast' ); ?></option>
							<option value="<?php echo esc_attr( ContentItems::PLAY_EMPTY ); ?>"><?php esc_html_e( 'During opening hours, nobody waiting', 'waitcast' ); ?></option>
							<option value="<?php echo esc_attr( ContentItems::PLAY_BUSY ); ?>"><?php esc_html_e( 'During opening hours, at least N waiting', 'waitcast' ); ?></option>
							<option value="<?php echo esc_attr( ContentItems::PLAY_BEFORE ); ?>"><?php esc_html_e( 'Before opening (the hour before)', 'waitcast' ); ?></option>
							<option value="<?php echo esc_attr( ContentItems::PLAY_AFTER ); ?>"><?php esc_html_e( 'After closing (the hour after)', 'waitcast' ); ?></option>
							<option value="<?php echo esc_attr( ContentItems::PLAY_CLOSED ); ?>"><?php esc_html_e( 'Outside opening hours', 'waitcast' ); ?></option>
						</select>
					</label>
					<label data-wc-waiting-field hidden>
						<span><?php esc_html_e( 'N, people waiting', 'waitcast' ); ?></span>
						<input type="number" class="small-text" name="waiting_min" required min="1" max="<?php echo esc_attr( (string) ContentItems::WAITING_MAX ); ?>" step="1" disabled>
					</label>
				</div>
				<p class="description"><?php esc_html_e( 'Outside opening hours, items marked before opening or after closing replace those marked outside opening hours in their hour, and those replace the ones that always play.', 'waitcast' ); ?></p>
				<fieldset class="wc-content-choices" data-wc-can="frequency">
					<legend><?php esc_html_e( 'Frequency', 'waitcast' ); ?></legend>
					<div class="wc-content-grid">
						<label>
							<span><?php esc_html_e( 'Plays', 'waitcast' ); ?></span>
							<select name="frequency" data-wc-frequency>
								<option value="<?php echo esc_attr( ContentItems::FREQUENCY_NORMAL ); ?>"><?php esc_html_e( 'Once a round (normal)', 'waitcast' ); ?></option>
								<option value="<?php echo esc_attr( ContentItems::FREQUENCY_MORE ); ?>"><?php esc_html_e( 'More often, every N items', 'waitcast' ); ?></option>
								<option value="<?php echo esc_attr( ContentItems::FREQUENCY_LESS ); ?>"><?php esc_html_e( 'Less often, once every N rounds', 'waitcast' ); ?></option>
							</select>
						</label>
						<label data-wc-frequency-field hidden
							data-max-more="<?php echo esc_attr( (string) ContentItems::FREQUENCY_MORE_RANGE[1] ); ?>"
							data-max-less="<?php echo esc_attr( (string) ContentItems::FREQUENCY_LESS_RANGE[1] ); ?>">
							<span data-wc-frequency-label="more"><?php esc_html_e( 'N, other items between', 'waitcast' ); ?></span>
							<span data-wc-frequency-label="less"><?php esc_html_e( 'N, rounds', 'waitcast' ); ?></span>
							<input type="number" class="small-text" name="frequency_every" required min="2" max="<?php echo esc_attr( (string) ContentItems::FREQUENCY_MORE_RANGE[1] ); ?>" step="1" disabled>
						</label>
					</div>
					<p class="description"><?php esc_html_e( 'Recommended only when the screen list has at least four items: with fewer, every item already comes round about as often. More often brings the item back after every N other items (2 to 20), never twice in a row; less often plays it in one round out of N (2 to 10). Music always plays in its own order.', 'waitcast' ); ?></p>
				</fieldset>
				<fieldset class="wc-content-choices" data-wc-for="link">
					<legend><?php esc_html_e( 'The card', 'waitcast' ); ?></legend>
					<div class="wc-content-grid">
						<label>
							<span><?php esc_html_e( 'Address for the QR code', 'waitcast' ); ?></span>
							<input type="url" class="regular-text" name="link_url" required placeholder="https://" maxlength="500">
						</label>
						<label>
							<span><?php esc_html_e( 'Title', 'waitcast' ); ?></span>
							<input type="text" class="regular-text" name="link_title" required maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
						</label>
						<label class="wc-content-wide">
							<span><?php esc_html_e( 'Text', 'waitcast' ); ?></span>
							<input type="text" class="regular-text" name="link_text" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TEXT_MAX ); ?>">
						</label>
					</div>
				</fieldset>
				<fieldset class="wc-content-choices" data-wc-for="countdown">
					<legend><?php esc_html_e( 'On screen', 'waitcast' ); ?></legend>
					<div class="wc-content-grid">
						<?php $waitcast_countdown_fields( 'countdown_' ); ?>
					</div>
				</fieldset>
				<fieldset class="wc-content-choices" data-wc-for="text">
					<legend><?php esc_html_e( 'On screen', 'waitcast' ); ?></legend>
					<div class="wc-content-grid">
						<?php $waitcast_text_fields( 'text_' ); ?>
					</div>
				</fieldset>
				<fieldset class="wc-content-choices" data-wc-for="figures">
					<legend><?php esc_html_e( 'On screen', 'waitcast' ); ?></legend>
					<div class="wc-content-grid">
						<label class="wc-content-wide">
							<span><?php esc_html_e( 'Title (empty for "Today at this reception")', 'waitcast' ); ?></span>
							<input type="text" class="regular-text" name="figures_title" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
						</label>
					</div>
				</fieldset>
				<div class="wc-content-ticker" data-wc-for="ticker" data-wc-ticker-rules>
					<?php $waitcast_ticker_fields(); ?>
				</div>
				<?php if ( null !== $agenda ) : ?>
					<div class="wc-content-agenda" data-wc-for="agenda" data-wc-agenda-rules>
						<?php $waitcast_agenda_fields( 'agenda_title' ); ?>
					</div>
				<?php endif; ?>
				<fieldset class="wc-content-choices wc-content-caption" data-wc-for="image">
					<legend><?php esc_html_e( 'On screen', 'waitcast' ); ?></legend>
					<div class="wc-content-grid">
						<div class="wc-content-setting">
							<span class="wc-content-label"><?php esc_html_e( 'Fit', 'waitcast' ); ?></span>
							<div class="wc-segmented">
								<label class="wc-segmented-option"><input type="radio" name="image_fit" value="contain"><span class="wc-segmented-label"><?php esc_html_e( 'Whole image', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="image_fit" value="cover"><span class="wc-segmented-label"><?php esc_html_e( 'Fill the screen', 'waitcast' ); ?></span></label>
							</div>
						</div>
						<div class="wc-content-setting">
							<span class="wc-content-label"><?php esc_html_e( 'Text position', 'waitcast' ); ?></span>
							<div class="wc-segmented">
								<label class="wc-segmented-option"><input type="radio" name="caption_place" value="top"><span class="wc-segmented-label"><?php esc_html_e( 'Top', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="caption_place" value="middle"><span class="wc-segmented-label"><?php esc_html_e( 'Centre', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="caption_place" value="bottom"><span class="wc-segmented-label"><?php esc_html_e( 'Bottom', 'waitcast' ); ?></span></label>
							</div>
						</div>
						<div class="wc-content-setting">
							<span class="wc-content-label"><?php esc_html_e( 'Text background', 'waitcast' ); ?></span>
							<div class="wc-segmented">
								<label class="wc-segmented-option"><input type="radio" name="caption_ground" value="band"><span class="wc-segmented-label"><?php esc_html_e( 'Band', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="caption_ground" value="fade"><span class="wc-segmented-label"><?php esc_html_e( 'Gradient', 'waitcast' ); ?></span></label>
							</div>
						</div>
						<label>
							<span><?php esc_html_e( 'Title over the image', 'waitcast' ); ?></span>
							<input type="text" class="regular-text" name="caption_title" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
						</label>
						<label class="wc-content-wide">
							<span><?php esc_html_e( 'Text over the image', 'waitcast' ); ?></span>
							<input type="text" class="regular-text" name="caption_text" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TEXT_MAX ); ?>">
						</label>
					</div>
					<p class="description"><?php esc_html_e( 'Whole image keeps all of it, with bars where its shape differs from the screen; Fill the screen crops it. The title and the text are plain and lie on a band in the panel\'s colours or on a dark gradient, so the same picture can carry different messages.', 'waitcast' ); ?></p>
				</fieldset>
				<fieldset class="wc-content-choices wc-content-pages" data-wc-for="pdf" data-wc-pdf>
					<legend><?php esc_html_e( 'Pages', 'waitcast' ); ?></legend>
					<?php /* translators: %d: how many of a PDF's pages were converted. */ ?>
					<p class="wc-content-pages-count" data-wc-pages-count data-format="<?php esc_attr_e( 'Pages converted to images: %d', 'waitcast' ); ?>"></p>
					<?php /* translators: %d: a page's number in its PDF. */ ?>
					<ol class="wc-content-pages-strip" data-wc-pages data-alt="<?php esc_attr_e( 'Page %d', 'waitcast' ); ?>"></ol>
					<p class="description" data-wc-pages-none><?php esc_html_e( 'No page is converted yet: the pages are drawn when the file is added, or in the background after it changes.', 'waitcast' ); ?></p>
					<div class="wc-content-setting">
						<span class="wc-content-label"><?php esc_html_e( 'Fit', 'waitcast' ); ?></span>
						<div class="wc-segmented">
							<label class="wc-segmented-option"><input type="radio" name="pdf_fit" value="contain"><span class="wc-segmented-label"><?php esc_html_e( 'Whole page', 'waitcast' ); ?></span></label>
							<label class="wc-segmented-option"><input type="radio" name="pdf_fit" value="cover"><span class="wc-segmented-label"><?php esc_html_e( 'Fill the screen', 'waitcast' ); ?></span></label>
						</div>
					</div>
					<?php /* translators: %d: how many seconds a PDF stays on screen, all its pages together. */ ?>
					<p class="description" data-wc-pages-total data-format="<?php esc_attr_e( 'The seconds on screen are each page\'s: the whole PDF stays on screen for %d seconds.', 'waitcast' ); ?>"></p>
				</fieldset>
				<fieldset class="wc-content-choices wc-content-picture" data-wc-can="card_image" data-wc-picture>
					<legend><span data-wc-for="page link"><?php esc_html_e( 'Card picture', 'waitcast' ); ?></span><span data-wc-for="countdown"><?php esc_html_e( 'Background image', 'waitcast' ); ?></span></legend>
					<input type="hidden" name="card_image" value="">
					<img src="" alt="" data-wc-picture-preview hidden>
					<p class="description" data-wc-picture-label="page"><?php esc_html_e( 'The picture the page itself offers, or WaitCast\'s own when it offers none.', 'waitcast' ); ?></p>
					<p class="description" data-wc-picture-label="link"><?php esc_html_e( 'No picture: the card shows the text and the QR code alone.', 'waitcast' ); ?></p>
					<p class="description" data-wc-picture-label="countdown"><?php esc_html_e( 'No background: the count lies on the panel\'s colours.', 'waitcast' ); ?></p>
					<p class="description" data-wc-picture-label="chosen" hidden><?php esc_html_e( 'A picture of your own, from the Media Library.', 'waitcast' ); ?></p>
					<div class="wc-admin-actions">
						<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-picture-choose>
							<?php echo $waitcast_icon( 'image-plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Choose an image', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-picture-capture hidden>
							<?php echo $waitcast_icon( 'monitor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Capture the page', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-btn wc-btn-caution wc-btn-inline" data-wc-picture-reset hidden>
							<?php echo $waitcast_icon( 'restore' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span data-wc-for="page"><?php esc_html_e( 'Use the page\'s picture', 'waitcast' ); ?></span>
							<span data-wc-for="link countdown"><?php esc_html_e( 'Remove the picture', 'waitcast' ); ?></span>
						</button>
					</div>
					<p class="description" data-wc-for="page"><?php esc_html_e( 'Panels show the card when the page refuses their frame. To capture, open the page in another tab first, then pick that tab when the browser asks what to share. The picture is used once the rules are saved.', 'waitcast' ); ?></p>
				</fieldset>
				<fieldset class="wc-content-choices" data-wc-can="card">
					<legend><?php esc_html_e( 'Card style', 'waitcast' ); ?></legend>
					<div class="wc-content-grid">
						<div class="wc-content-setting">
							<span class="wc-content-label"><?php esc_html_e( 'Text', 'waitcast' ); ?></span>
							<div class="wc-segmented">
								<label class="wc-segmented-option"><input type="radio" name="card_style" value="card"><span class="wc-segmented-label"><?php esc_html_e( 'Beside the image', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="card_style" value="over"><span class="wc-segmented-label"><?php esc_html_e( 'Over the image', 'waitcast' ); ?></span></label>
							</div>
						</div>
						<div class="wc-content-setting" data-wc-card-fallback>
							<span class="wc-content-label"><?php esc_html_e( 'Without an image of its own', 'waitcast' ); ?></span>
							<div class="wc-segmented">
								<label class="wc-segmented-option"><input type="radio" name="card_fallback" value="plain"><span class="wc-segmented-label"><?php esc_html_e( 'Plain card', 'waitcast' ); ?></span></label>
								<label class="wc-segmented-option"><input type="radio" name="card_fallback" value="default"><span class="wc-segmented-label"><?php esc_html_e( 'Default image', 'waitcast' ); ?></span></label>
							</div>
						</div>
					</div>
					<p class="description"><?php esc_html_e( 'Over the image lays the title, the text and the QR code on the picture, on a dark gradient. Without an image of its own, the card can keep its plain look or lie over the default post image set in Settings.', 'waitcast' ); ?></p>
					<p class="description"><?php esc_html_e( 'On a short strip, such as layout C lying down, the card leaves the text out and keeps the title, the QR code and the address.', 'waitcast' ); ?></p>
					<p class="description" data-wc-for="page"><?php esc_html_e( 'The page itself plays unchanged; the style is for the card shown when it refuses the panel\'s frame.', 'waitcast' ); ?></p>
				</fieldset>
				<?php if ( array() !== $categories ) : ?>
					<fieldset class="wc-content-choices" data-wc-can="latest" data-wc-latest data-wc-ticker-posts>
						<legend><?php esc_html_e( 'Categories', 'waitcast' ); ?></legend>
						<?php $waitcast_categories(); ?>
						<p class="description"><?php esc_html_e( 'None ticked: every category.', 'waitcast' ); ?></p>
					</fieldset>
				<?php endif; ?>
				<fieldset class="wc-content-choices" data-wc-for="post">
					<legend><?php esc_html_e( 'The card shows', 'waitcast' ); ?></legend>
					<?php $waitcast_show_boxes( false ); ?>
				</fieldset>
				<fieldset class="wc-content-choices">
					<legend><?php esc_html_e( 'Weekdays', 'waitcast' ); ?></legend>
					<?php foreach ( $weekdays as $waitcast_bit => $waitcast_day ) : ?>
						<label><input type="checkbox" name="weekdays" value="<?php echo esc_attr( (string) $waitcast_bit ); ?>"> <?php echo esc_html( $waitcast_day ); ?></label>
					<?php endforeach; ?>
				</fieldset>
				<fieldset class="wc-content-choices" data-wc-panels-field>
					<legend><?php esc_html_e( 'Panels', 'waitcast' ); ?></legend>
					<span data-wc-panels></span>
					<p class="description"><?php esc_html_e( 'None ticked: every panel of the location.', 'waitcast' ); ?></p>
				</fieldset>
				<p class="description"><?php esc_html_e( 'Empty fields mean no rule. A time window ends before its end time and does not cross midnight.', 'waitcast' ); ?></p>
				<div class="wc-admin-actions">
					<button type="submit" class="wc-btn wc-btn-primary wc-btn-inline">
						<?php echo $waitcast_icon( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Save rules', 'waitcast' ); ?></span>
					</button>
				</div>
			</form>
		</li>
	</template>
</div>
