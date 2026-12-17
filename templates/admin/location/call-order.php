<?php
/**
 * WaitCast → Locations → a location → General → Call order (#367).
 *
 * Included by templates/admin/location.php, which defines `$call_order`
 * ({@see WaitCast\Admin\CallOrderPage::locationView()}), `$waitcast_id`,
 * `$waitcast_icon` and `$errors`.
 *
 * A form of its own, posting `save_call_order`. Use the general order on,
 * the location shows the general order read-only, with a link to it; off and
 * saved, the location keeps an order of its own, a copy of the general one,
 * edited with the same block cards as Settings → Priorities and order
 * (`partials/call-order-blocks.php`), each block marked where it differs
 * from the general order. Turning the toggle back on shows the confirmation
 * of Back to the general order, which deletes the location's own order; the
 * server refuses it without the confirmation ticked.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\CallOrderPage;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\Menu;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array{inherit: bool, own: bool, order: array{priority: string, ratio: int, blocks: list<array{id: string, enabled: bool, position?: string, nth?: int, max_returns?: int, window?: int, caller?: string, leftover?: string}>}, general: array{priority: string, ratio: int, blocks: list<array{id: string, enabled: bool}>}, warnings: array<string, string>, notes: array<string, list<string>>, rule_note: string, summary: string, strip: list<string>} $call_order
 * @var int $waitcast_id
 * @var Closure(string): string $waitcast_icon
 * @var array<string, string> $errors
 */
$waitcast_labels    = CallOrderPage::labels();
$waitcast_inherited = array_values( array_filter( $call_order['order']['blocks'], static fn( array $block ): bool => $block['enabled'] ) );
$waitcast_block_ico = CallOrderPage::icons();
?>
<form id="waitcast-location-call-order" class="wc-location-call-order wc-admin-stack" method="post" action="<?php echo esc_url( LocationsPage::url( $waitcast_id, LocationsPage::TAB_GENERAL ) ); ?>">
	<?php wp_nonce_field( LocationsPage::NONCE ); ?>
	<input type="hidden" name="waitcast_action" value="<?php echo esc_attr( CallOrderPage::LOCATION_ACTION ); ?>">
	<input type="hidden" name="location" value="<?php echo esc_attr( (string) $waitcast_id ); ?>">
	<button type="submit" name="op" value="save" class="screen-reader-text" tabindex="-1" aria-hidden="true"><?php esc_html_e( 'Save changes', 'waitcast' ); ?></button>

	<section class="wc-admin-card" aria-labelledby="waitcast-location-call-order-title">
		<h2 id="waitcast-location-call-order-title">
			<?php echo $waitcast_icon( 'priority' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Call order', 'waitcast' ); ?></span>
		</h2>
		<?php if ( isset( $errors['call_order'] ) ) : ?>
			<p id="waitcast-location-call-order-error" class="wc-field-error"><?php echo esc_html( $errors['call_order'] ); ?></p>
		<?php endif; ?>
		<div class="wc-admin-field">
			<input type="hidden" name="inherit" value="0">
			<label class="wc-toggle" for="waitcast-location-inherit">
				<input id="waitcast-location-inherit" type="checkbox" name="inherit" value="1" <?php checked( $call_order['inherit'] ); ?>>
				<span class="wc-toggle-track" aria-hidden="true"></span>
				<span class="wc-toggle-label"><?php esc_html_e( 'Use the general order', 'waitcast' ); ?></span>
			</label>
			<p class="description"><?php esc_html_e( 'On, this location calls by the general order and follows every change to it at once. Off and saved, it keeps an order of its own, which starts as a copy of the general one; changes to the general order no longer reach it, and editing it never changes the general order.', 'waitcast' ); ?></p>
		</div>

		<?php if ( $call_order['own'] ) : ?>
			<div class="wc-call-back" data-wc-shown-by="waitcast-location-inherit" <?php echo $call_order['inherit'] ? '' : 'hidden'; ?>>
				<p><strong><?php esc_html_e( 'Back to the general order?', 'waitcast' ); ?></strong></p>
				<p class="description"><?php esc_html_e( 'This location\'s own order is deleted, and the location calls by the general order from the next call. This cannot be undone.', 'waitcast' ); ?></p>
				<label for="waitcast-location-inherit-confirm">
					<input id="waitcast-location-inherit-confirm" type="checkbox" name="confirm_inherit" value="1">
					<?php esc_html_e( 'I understand that this location\'s own order is deleted.', 'waitcast' ); ?>
				</label>
				<div class="wc-admin-actions">
					<button type="submit" name="op" value="inherit" class="wc-btn wc-btn-caution">
						<?php echo $waitcast_icon( 'restore' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Back to the general order', 'waitcast' ); ?></span>
					</button>
				</div>
			</div>
			<p class="wc-call-summary"><?php echo esc_html( $call_order['summary'] ); ?></p>
		<?php else : ?>
			<p class="wc-call-summary"><?php echo esc_html( $call_order['summary'] ); ?></p>
			<ol class="wc-call-inherited" aria-label="<?php esc_attr_e( 'The general order\'s blocks, in order', 'waitcast' ); ?>">
				<?php foreach ( $waitcast_inherited as $waitcast_step => $waitcast_inherited_block ) : ?>
					<li>
						<span class="wc-call-step"><?php echo esc_html( (string) ( $waitcast_step + 1 ) ); ?></span>
						<?php echo $waitcast_icon( $waitcast_block_ico[ $waitcast_inherited_block['id'] ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span class="wc-call-inherited-text">
							<strong><?php echo esc_html( $waitcast_labels[ $waitcast_inherited_block['id'] ] ); ?></strong>
							<?php $waitcast_inherited_chips = CallOrderPage::chips( $waitcast_inherited_block ); ?>
							<?php if ( array() !== $waitcast_inherited_chips ) : ?>
								<span class="description"><?php echo esc_html( implode( ' · ', $waitcast_inherited_chips ) ); ?></span>
							<?php endif; ?>
						</span>
					</li>
				<?php endforeach; ?>
			</ol>
			<p class="description"><?php esc_html_e( 'Turn Use the general order off and save to give this location an order of its own, starting from a copy of this one.', 'waitcast' ); ?></p>
		<?php endif; ?>

		<div class="wc-admin-actions">
			<button type="submit" name="op" value="save" class="wc-btn wc-btn-primary">
				<?php echo $waitcast_icon( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Save call order', 'waitcast' ); ?></span>
			</button>
			<a class="wc-btn wc-btn-neutral" href="<?php echo esc_url( Menu::url( Menu::CALL_ORDER ) ); ?>">
				<?php echo $waitcast_icon( 'priority' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Open the general order', 'waitcast' ); ?></span>
			</a>
		</div>
	</section>

	<?php
	if ( $call_order['own'] ) {
		$waitcast_order        = $call_order['order'];
		$waitcast_warnings     = $call_order['warnings'];
		$waitcast_strip        = $call_order['strip'];
		$waitcast_notes        = $call_order['notes'];
		$waitcast_rule_note    = $call_order['rule_note'];
		$waitcast_tiers        = null;
		$waitcast_tier_lock    = array(
			'desks'   => 0,
			'tickets' => 0,
		);
		$waitcast_tier_refused = '';
		require dirname( __DIR__ ) . '/partials/call-order-blocks.php';
	}
	?>
</form>
