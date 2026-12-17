<?php
/**
 * WaitCast → Settings → Priorities and order (#366).
 *
 * Printed by Admin\CallOrderPage::render(), which hands it `$order` (the
 * general order), `$labels` (block id => name), `$warnings` (block id => why
 * it never offers a ticket), `$summary`, `$strip` (the rule drawn as P and
 * G), `$desks` (by location, for the simulation), `$simulated` (null before a
 * desk is chosen, else the codes it would call), `$desk` (the chosen desk),
 * `$own` (the locations with an order of their own), `$mixed` (those whose
 * queues disagreed when the order moved off them), `$notice` and `$errors`.
 *
 * One form holds the rule and every block, drawn by
 * `partials/call-order-blocks.php`, which a location's own order shares
 * (#367). Each ↑ / ↓, Remove and Add to
 * order is a submit button of that form naming its operation in `op`, so a
 * move saves at once together with what was typed; the first button of the
 * form is a plain save, the one Enter in a field presses.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\CallOrderPage;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\Menu;
use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array{priority: string, ratio: int, blocks: list<array{id: string, enabled: bool, position?: string, nth?: int, max_returns?: int, window?: int, caller?: string, leftover?: string}>} $order
 * @var array<string, string> $labels
 * @var array<string, string> $warnings
 * @var string $summary
 * @var list<string> $strip
 * @var list<array{location: string, desks: list<array{id: int, label: string}>}> $desks
 * @var list<array{code: string, block: string}>|null $simulated
 * @var int $desk
 * @var list<array{id: int, name: string}> $own
 * @var list<array{id: int, name: string}> $mixed
 * @var string $notice
 * @var array<string, string> $errors
 * @var list<array{id: string, name: string, letter: string, color: string, groups: list<string>, text: string}> $tiers
 * @var array{desks: int, tickets: int} $tier_lock
 * @var string $tier_refused
 */
$waitcast_icon = static fn( string $name ): string => Icons::svg( $name );
$waitcast_url  = Menu::url( Menu::CALL_ORDER );
?>
<div class="wc-section wc-call-order">
	<h2 class="wc-admin-title wc-section-title">
		<?php echo $waitcast_icon( 'priority' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Priorities and order', 'waitcast' ); ?></span>
	</h2>
	<p class="wc-call-summary"><?php echo esc_html( $summary ); ?></p>

	<?php require __DIR__ . '/partials/notices.php'; ?>

	<div class="wc-admin-layout">
		<form id="waitcast-call-order" class="wc-admin-main" method="post" action="<?php echo esc_url( $waitcast_url ); ?>">
			<?php wp_nonce_field( CallOrderPage::NONCE ); ?>
			<button type="submit" name="op" value="save" class="screen-reader-text" tabindex="-1" aria-hidden="true"><?php esc_html_e( 'Save changes', 'waitcast' ); ?></button>

			<?php
			$waitcast_order        = $order;
			$waitcast_labels       = $labels;
			$waitcast_warnings     = $warnings;
			$waitcast_strip        = $strip;
			$waitcast_notes        = array();
			$waitcast_rule_note    = '';
			$waitcast_tiers        = $tiers;
			$waitcast_tier_lock    = $tier_lock;
			$waitcast_tier_refused = $tier_refused;
			require __DIR__ . '/partials/call-order-blocks.php';
			?>
		</form>

		<aside class="wc-admin-side wc-admin-stack">
			<div class="wc-admin-card">
				<button type="submit" form="waitcast-call-order" name="op" value="save" class="wc-btn wc-btn-primary">
					<?php echo $waitcast_icon( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Save changes', 'waitcast' ); ?></span>
				</button>
				<p class="description"><?php esc_html_e( 'Every location without an order of its own follows this one at once.', 'waitcast' ); ?></p>
			</div>

			<form class="wc-admin-card wc-call-simulate" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( Menu::SLUG ); ?>">
				<input type="hidden" name="section" value="<?php echo esc_attr( Menu::CALL_ORDER ); ?>">
				<h2>
					<?php echo $waitcast_icon( 'eye' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Simulate now', 'waitcast' ); ?></span>
				</h2>
				<?php if ( array() === $desks ) : ?>
					<p class="wc-admin-note"><?php esc_html_e( 'No desk yet. Add one on a location\'s Desks and operators tab.', 'waitcast' ); ?></p>
				<?php else : ?>
					<div class="wc-admin-field">
						<label for="waitcast-call-desk"><?php esc_html_e( 'Location and desk', 'waitcast' ); ?></label>
						<select id="waitcast-call-desk" name="desk" required>
							<option value=""><?php esc_html_e( 'Choose a desk', 'waitcast' ); ?></option>
							<?php foreach ( $desks as $waitcast_group ) : ?>
								<optgroup label="<?php echo esc_attr( $waitcast_group['location'] ); ?>">
									<?php foreach ( $waitcast_group['desks'] as $waitcast_option ) : ?>
										<option value="<?php echo esc_attr( (string) $waitcast_option['id'] ); ?>" <?php selected( $desk, $waitcast_option['id'] ); ?>><?php echo esc_html( $waitcast_option['label'] ); ?></option>
									<?php endforeach; ?>
								</optgroup>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="wc-admin-actions">
						<button type="submit" class="wc-btn wc-btn-neutral">
							<?php echo $waitcast_icon( 'eye' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Simulate', 'waitcast' ); ?></span>
						</button>
					</div>
					<?php if ( null !== $simulated ) : ?>
						<?php if ( array() === $simulated ) : ?>
							<p class="wc-call-simulated-none" role="status"><?php esc_html_e( 'Nothing waits for this desk now.', 'waitcast' ); ?></p>
						<?php else : ?>
							<ol class="wc-call-simulated" aria-label="<?php esc_attr_e( 'The next tickets this desk would call', 'waitcast' ); ?>">
								<?php foreach ( $simulated as $waitcast_call ) : ?>
									<li><span class="wc-tickets-code"><?php echo esc_html( $waitcast_call['code'] ); ?></span> <span class="description"><?php echo esc_html( $labels[ $waitcast_call['block'] ] ?? '' ); ?></span></li>
								<?php endforeach; ?>
							</ol>
						<?php endif; ?>
					<?php endif; ?>
					<p class="description">
						<?php
						/* translators: %d: how many tickets the simulation shows. */
						echo esc_html( sprintf( __( 'The next %d tickets the desk would call now by its location\'s order, if nobody else called and nothing new arrived. Codes only; nothing is called or changed.', 'waitcast' ), CallOrderPage::SIMULATE ) );
						?>
					</p>
				<?php endif; ?>
			</form>

			<div class="wc-admin-card">
				<h2>
					<?php echo $waitcast_icon( 'building' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Locations with their own order', 'waitcast' ); ?></span>
				</h2>
				<?php if ( array() === $own ) : ?>
					<p class="wc-admin-note"><?php esc_html_e( 'None: every location follows this order.', 'waitcast' ); ?></p>
				<?php else : ?>
					<ul class="wc-call-locations">
						<?php foreach ( $own as $waitcast_location ) : ?>
							<li><a href="<?php echo esc_url( LocationsPage::url( $waitcast_location['id'], LocationsPage::TAB_CALL ) . '#waitcast-location-call-order' ); ?>"><?php echo esc_html( $waitcast_location['name'] ); ?></a></li>
						<?php endforeach; ?>
					</ul>
					<p class="description"><?php esc_html_e( 'These locations call by an order of their own, which this screen does not change.', 'waitcast' ); ?></p>
				<?php endif; ?>
				<?php if ( array() !== $mixed ) : ?>
					<h3><?php esc_html_e( 'Check these locations', 'waitcast' ); ?></h3>
					<ul class="wc-call-locations" data-wc-call-mixed>
						<?php foreach ( $mixed as $waitcast_location ) : ?>
							<li><a href="<?php echo esc_url( LocationsPage::url( $waitcast_location['id'], LocationsPage::TAB_CALL ) . '#waitcast-location-call-order' ); ?>"><?php echo esc_html( $waitcast_location['name'] ); ?></a></li>
						<?php endforeach; ?>
					</ul>
					<p class="description"><?php esc_html_e( 'Their queues had different settings when the call order moved off the queues; each took its first queue\'s.', 'waitcast' ); ?></p>
				<?php endif; ?>
			</div>
		</aside>
	</div>
</div>
