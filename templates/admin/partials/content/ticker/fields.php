<?php
/**
 * A ticker's source fields (#648), for the add form and an item's rules:
 * where the headlines come from, up to five feeds (each row is cloned from
 * `template[data-wc-feed-row]`), how often the site reads them, the name the
 * site's posts go by and what each headline shows. The categories and the
 * site's name matter only with posts (`data-wc-ticker-posts`), the feeds only
 * with feeds (`data-wc-ticker-feeds`).
 *
 * The closure `templates/admin/content.php` calls for both (#751).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Content\Kinds;
use WaitCast\Icons;
use WaitCast\Model\ContentItems;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return static function (): void {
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
	<div class="wc-admin-state is-warning" data-wc-ticker-behind hidden>
		<?php echo Icons::svg( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<p><?php esc_html_e( 'An earlier ticker of this location does not take turns, so this one shows only when that one cannot. To show their headlines together, put the feeds in one ticker, or turn on Take turns with other tickers on the earlier one.', 'waitcast' ); ?></p>
	</div>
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
