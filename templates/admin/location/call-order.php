<?php
/**
 * WaitCast → Locations → a location → Call order (#367, #564).
 *
 * Included by templates/admin/location.php, which defines `$call_order`
 * ({@see WaitCast\Admin\CallOrderPage::locationView()}), `$order_notes`
 * ({@see WaitCast\Admin\CallOrderPage::locationNotes()}), `$waitcast_id`,
 * `$waitcast_icon`, `$waitcast_marking`, `$waitcast_full_names` and `$errors`.
 *
 * The tab's one form, posting `save_call_order` with the Save changes
 * button beside it; the Absent and returned card saves with it
 * ({@see WaitCast\Admin\LocationsPage}). The card shows what the order does
 * with an absent ticket, read from its Returned block. Use the general order on,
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
 * @var array{own: bool, leftover: string, returned: list<string>} $order_notes
 * @var int $waitcast_id
 * @var Closure(string): string $waitcast_icon
 * @var bool $waitcast_marking
 * @var bool $waitcast_full_names
 * @var array<string, string> $errors
 */
$waitcast_labels    = CallOrderPage::labels();
$waitcast_inherited = array_values( array_filter( $call_order['order']['blocks'], static fn( array $block ): bool => $block['enabled'] ) );
$waitcast_block_ico = CallOrderPage::icons();
?>
<form id="waitcast-location-call-order" class="wc-location-call-order wc-admin-stack" method="post" action="<?php echo esc_url( LocationsPage::url( $waitcast_id, LocationsPage::TAB_CALL ) ); ?>">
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

	<section class="wc-admin-card">
		<h2>
			<?php echo $waitcast_icon( 'restore' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Absent and returned', 'waitcast' ); ?></span>
		</h2>
		<div class="wc-admin-field">
			<input type="hidden" name="absent_marking" value="0">
			<label class="wc-toggle" for="waitcast-location-absent-marking">
				<input id="waitcast-location-absent-marking" type="checkbox" name="absent_marking" value="1" <?php checked( $waitcast_marking ); ?>>
				<span class="wc-toggle-track" aria-hidden="true"></span>
				<span class="wc-toggle-label"><?php esc_html_e( 'Operator may mark absent', 'waitcast' ); ?></span>
			</label>
			<p class="description"><?php esc_html_e( 'On, the console has an Absent button; marked absent, the ticket leaves the queue and is listed among the console\'s absent tickets for the rest of the day. Off, the console has no Absent button. Whether it may go back to the queue is shown below.', 'waitcast' ); ?></p>
		</div>
		<div class="wc-admin-field" data-wc-shown-by="waitcast-location-absent-marking" <?php echo $waitcast_marking ? '' : 'hidden'; ?>>
			<input type="hidden" name="absent_full_names" value="0">
			<label class="wc-toggle" for="waitcast-location-absent-full-names">
				<input id="waitcast-location-absent-full-names" type="checkbox" name="absent_full_names" value="1" <?php checked( $waitcast_full_names ); ?>>
				<span class="wc-toggle-track" aria-hidden="true"></span>
				<span class="wc-toggle-label"><?php esc_html_e( 'Full names in the console\'s Absent tab', 'waitcast' ); ?></span>
			</label>
			<p class="description"><?php esc_html_e( 'On, the operator sees each absent person\'s whole name, to call them out loud. Off, the name is abbreviated, as in the queue. The ticket being served always shows the whole name; panels and the follow page are not affected.', 'waitcast' ); ?></p>
		</div>
		<div class="wc-admin-field" data-wc-shown-by="waitcast-location-absent-marking" <?php echo $waitcast_marking ? '' : 'hidden'; ?>>
			<p>
				<strong><?php esc_html_e( 'Going back to the queue:', 'waitcast' ); ?></strong>
				<?php echo esc_html( array() === $order_notes['returned'] ? __( 'never, the call order leaves Returned out.', 'waitcast' ) : implode( ' · ', $order_notes['returned'] ) ); ?>
			</p>
			<p class="description">
				<?php
				echo esc_html(
					$order_notes['own']
						? __( 'Set in the Returned block of this location\'s own call order, above.', 'waitcast' )
						: __( 'Set in the Returned block of the general call order, which this location follows. Turn Use the general order off and save to set it for this location alone.', 'waitcast' )
				);
				?>
			</p>
		</div>
	</section>

	<section class="wc-admin-card">
		<h2>
			<?php echo $waitcast_icon( 'bell' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Follow page notifications', 'waitcast' ); ?></span>
		</h2>
		<div class="wc-admin-field">
			<label for="waitcast-location-follow-alert-ahead"><?php esc_html_e( 'Notify when this many tickets are ahead', 'waitcast' ); ?></label>
			<select id="waitcast-location-follow-alert-ahead" name="follow_alert_ahead" aria-describedby="waitcast-location-follow-alert-ahead-help">
				<?php for ( $waitcast_n = 1; $waitcast_n <= WaitCast\Push\TicketAlerts::AHEAD_MAX; $waitcast_n++ ) : ?>
					<option value="<?php echo esc_attr( (string) $waitcast_n ); ?>" <?php selected( $waitcast_alert_ahead, $waitcast_n ); ?>><?php echo esc_html( (string) $waitcast_n ); ?></option>
				<?php endfor; ?>
			</select>
			<p id="waitcast-location-follow-alert-ahead-help" class="description"><?php esc_html_e( 'A person following a ticket may turn on notifications on its page, where the site has Site PWA\'s push open to everyone. They get one when this many tickets or fewer are ahead of theirs, and one when they are called. A notification carries the ticket\'s code and the desk, never a name.', 'waitcast' ); ?></p>
		</div>
	</section>
</form>
