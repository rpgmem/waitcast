<?php
/**
 * The form that adds a post card to a location's list, a template the
 * script clones (`templates/admin/content.php`, #751).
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
 * @var callable(string): string $waitcast_icon An icon's markup, from the registry.
 * @var list<array{id: int, name: string}> $categories
 * @var callable(): void $waitcast_categories The category boxes.
 * @var callable(bool): void $waitcast_show_boxes The boxes of what a card shows.
 */
?>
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
