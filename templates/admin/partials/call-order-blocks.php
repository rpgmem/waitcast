<?php
/**
 * The call order's editor (#366, #367): the priority rule, the blocks in
 * order with their settings, and the blocks taken out. One markup for the
 * general order at Settings → Priorities and order and a location's own order on its
 * Call order tab, each inside its screen's one form.
 *
 * Included with `$waitcast_order` (the order edited), `$waitcast_labels` (block id =>
 * name), `$waitcast_warnings` (block id => why it never offers a ticket),
 * `$waitcast_notes` (block id => how it differs from the general order,
 * empty for the general order itself), `$waitcast_rule_note` (how the
 * rule differs, or empty), `$waitcast_strip` (the rule drawn as P and G) and
 * `$waitcast_icon`, plus what `priority-tiers.php` reads. Each ↑ / ↓, Remove and Add
 * to order is a submit button of the enclosing form naming its operation in
 * `op`, so a move saves at once together with what was typed.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\CallOrderPage;
use WaitCast\Model\Locations;
use WaitCast\Queue\CallOrder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array{priority: string, ratio: int, blocks: list<array{id: string, enabled: bool, position?: string, nth?: int, max_returns?: int, window?: int, caller?: string, leftover?: string}>} $waitcast_order
 * @var array<string, string> $waitcast_labels
 * @var array<string, string> $waitcast_warnings
 * @var array<string, list<string>> $waitcast_notes
 * @var string $waitcast_rule_note
 * @var list<string> $waitcast_strip
 * @var Closure(string): string $waitcast_icon
 */
$waitcast_descriptions = CallOrderPage::descriptions();
$waitcast_icons        = CallOrderPage::icons();
$waitcast_enabled      = array_values( array_filter( $waitcast_order['blocks'], static fn( array $block ): bool => $block['enabled'] ) );
$waitcast_available    = array_values( array_filter( $waitcast_order['blocks'], static fn( array $block ): bool => ! $block['enabled'] ) );
$waitcast_movable      = count( $waitcast_enabled ) - 1;
$waitcast_positions    = array(
	CallOrder::RETURN_FIRST  => __( '1st', 'waitcast' ),
	CallOrder::RETURN_SECOND => __( '2nd', 'waitcast' ),
	CallOrder::RETURN_NTH    => __( 'Another position…', 'waitcast' ),
	CallOrder::RETURN_END    => __( 'To the end of the queue', 'waitcast' ),
);
$waitcast_callers      = array(
	CallOrder::CALLER_ANY  => __( 'Any desk serving the queue', 'waitcast' ),
	CallOrder::CALLER_DESK => __( 'Only the desk that marked it absent', 'waitcast' ),
);
$waitcast_leftovers    = array(
	Locations::LEFTOVER_DISCARD => __( 'Mark them unattended', 'waitcast' ),
	Locations::LEFTOVER_CARRY   => __( 'Carry them to the next day', 'waitcast' ),
);
?>
<section class="wc-admin-card" aria-labelledby="waitcast-call-rule">
	<h2 id="waitcast-call-rule">
		<?php echo $waitcast_icon( 'priority' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Priority tickets', 'waitcast' ); ?></span>
	</h2>
	<?php if ( '' !== $waitcast_rule_note ) : ?>
		<ul class="wc-call-chips wc-call-diff" data-wc-call-diff="rule">
			<li><?php echo esc_html( $waitcast_rule_note ); ?></li>
		</ul>
	<?php endif; ?>
	<fieldset class="wc-admin-field">
		<legend class="screen-reader-text"><?php esc_html_e( 'Priority tickets', 'waitcast' ); ?></legend>
		<div class="wc-segmented">
			<label class="wc-segmented-option">
				<input type="radio" name="priority" value="<?php echo esc_attr( CallOrder::PRIORITY_ALWAYS ); ?>" <?php checked( $waitcast_order['priority'], CallOrder::PRIORITY_ALWAYS ); ?>>
				<span class="wc-segmented-label"><?php esc_html_e( 'Always first', 'waitcast' ); ?></span>
			</label>
			<label class="wc-segmented-option">
				<input type="radio" name="priority" value="<?php echo esc_attr( CallOrder::PRIORITY_RATIO ); ?>" <?php checked( $waitcast_order['priority'], CallOrder::PRIORITY_RATIO ); ?>>
				<span class="wc-segmented-label"><?php esc_html_e( '1 every N general', 'waitcast' ); ?></span>
			</label>
		</div>
	</fieldset>
	<div class="wc-admin-field">
		<label for="waitcast-call-ratio"><?php esc_html_e( 'General calls between two priority ones (N)', 'waitcast' ); ?></label>
		<input id="waitcast-call-ratio" class="small-text" type="number" name="ratio" required min="<?php echo esc_attr( (string) CallOrder::RATIO_MIN ); ?>" max="<?php echo esc_attr( (string) CallOrder::RATIO_MAX ); ?>" value="<?php echo esc_attr( (string) $waitcast_order['ratio'] ); ?>">
		<p class="description"><?php esc_html_e( 'Used with 1 every N general. Counted per queue and per day over every call of the queue, whatever block it came from. Either way, when no ticket of the chosen kind waits for a desk, it calls one of the other kind.', 'waitcast' ); ?></p>
	</div>
	<div class="wc-call-looks">
		<span class="wc-call-looks-label"><?php esc_html_e( 'Looks like', 'waitcast' ); ?></span>
		<ol class="wc-call-strip" aria-label="<?php esc_attr_e( 'The next calls of a queue where both kinds wait: P priority, G general', 'waitcast' ); ?>">
			<?php foreach ( $waitcast_strip as $waitcast_kind ) : ?>
				<li class="<?php echo esc_attr( 'P' === $waitcast_kind ? 'is-priority' : ( 'G' === $waitcast_kind ? 'is-general' : 'is-gap' ) ); ?>"><?php echo esc_html( $waitcast_kind ); ?></li>
			<?php endforeach; ?>
		</ol>
	</div>
	<p class="description"><?php esc_html_e( 'The rule applies to the whole order: the blocks below only decide which ticket of that kind comes next.', 'waitcast' ); ?></p>
	<?php require __DIR__ . '/priority-tiers.php'; ?>
</section>

<?php foreach ( $waitcast_enabled as $waitcast_index => $waitcast_block ) : ?>
	<?php
	$waitcast_block_id = $waitcast_block['id'];
	$waitcast_normal   = CallOrder::NORMAL === $waitcast_block_id;
	$waitcast_base     = 'blocks[' . $waitcast_block_id . ']';
	$waitcast_chips    = CallOrderPage::chips( $waitcast_block );
	$waitcast_fields   = 'waitcast-block-' . $waitcast_block_id . '-';
	?>
	<section id="<?php echo esc_attr( 'waitcast-block-' . $waitcast_block_id ); ?>" class="wc-admin-card wc-call-block" aria-labelledby="<?php echo esc_attr( $waitcast_fields . 'title' ); ?>">
		<?php if ( ! $waitcast_normal ) : ?>
			<input type="hidden" name="order[]" value="<?php echo esc_attr( $waitcast_block_id ); ?>">
		<?php endif; ?>
		<h2 id="<?php echo esc_attr( $waitcast_fields . 'title' ); ?>">
			<span class="wc-call-step"><?php echo esc_html( (string) ( $waitcast_index + 1 ) ); ?></span>
			<?php echo $waitcast_icon( $waitcast_icons[ $waitcast_block_id ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php echo esc_html( $waitcast_labels[ $waitcast_block_id ] ); ?></span>
		</h2>
		<p class="description"><?php echo esc_html( $waitcast_descriptions[ $waitcast_block_id ] ); ?></p>
		<?php if ( array() !== ( $waitcast_notes[ $waitcast_block_id ] ?? array() ) ) : ?>
			<ul class="wc-call-chips wc-call-diff" data-wc-call-diff="<?php echo esc_attr( $waitcast_block_id ); ?>">
				<?php foreach ( $waitcast_notes[ $waitcast_block_id ] as $waitcast_note ) : ?>
					<li><?php echo esc_html( $waitcast_note ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php if ( array() !== $waitcast_chips ) : ?>
			<ul class="wc-call-chips">
				<?php foreach ( $waitcast_chips as $waitcast_chip ) : ?>
					<li><?php echo esc_html( $waitcast_chip ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php if ( isset( $waitcast_warnings[ $waitcast_block_id ] ) ) : ?>
			<div class="wc-admin-state is-warning" data-wc-call-warning="<?php echo esc_attr( $waitcast_block_id ); ?>">
				<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<p><?php echo esc_html( $waitcast_warnings[ $waitcast_block_id ] ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( ! $waitcast_normal ) : ?>
			<div class="wc-admin-actions wc-call-actions">
				<button type="submit" class="wc-btn wc-btn-neutral wc-btn-icon" name="op" value="<?php echo esc_attr( 'up:' . $waitcast_block_id ); ?>" <?php disabled( 0 === $waitcast_index ); ?>>
					<?php echo $waitcast_icon( 'chevron-up' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span class="screen-reader-text"><?php esc_html_e( 'Move up', 'waitcast' ); ?></span>
				</button>
				<button type="submit" class="wc-btn wc-btn-neutral wc-btn-icon" name="op" value="<?php echo esc_attr( 'down:' . $waitcast_block_id ); ?>" <?php disabled( $waitcast_index >= $waitcast_movable - 1 ); ?>>
					<?php echo $waitcast_icon( 'chevron-down' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span class="screen-reader-text"><?php esc_html_e( 'Move down', 'waitcast' ); ?></span>
				</button>
				<button type="submit" class="wc-btn wc-btn-caution" name="op" value="<?php echo esc_attr( 'remove:' . $waitcast_block_id ); ?>">
					<?php echo $waitcast_icon( 'minus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Remove', 'waitcast' ); ?></span>
				</button>
			</div>
		<?php endif; ?>
		<?php if ( CallOrder::RETURNED === $waitcast_block_id ) : ?>
			<details class="wc-call-settings">
				<summary><?php esc_html_e( 'Settings', 'waitcast' ); ?></summary>
				<fieldset class="wc-admin-field">
					<legend><?php esc_html_e( 'When the operator returns the ticket, it goes', 'waitcast' ); ?></legend>
					<div class="wc-segmented">
						<?php foreach ( $waitcast_positions as $waitcast_choice => $waitcast_choice_label ) : ?>
							<label class="wc-segmented-option">
								<input type="radio" name="<?php echo esc_attr( $waitcast_base ); ?>[position]" value="<?php echo esc_attr( $waitcast_choice ); ?>" <?php checked( $waitcast_block['position'] ?? '', $waitcast_choice ); ?>>
								<span class="wc-segmented-label"><?php echo esc_html( $waitcast_choice_label ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
					<p class="description"><?php esc_html_e( 'A position in the queue, not a number of calls: 2nd means one ticket waiting at the moment of the return is called before it. A ticket issued later never passes it.', 'waitcast' ); ?></p>
				</fieldset>
				<div class="wc-admin-field">
					<label for="<?php echo esc_attr( $waitcast_fields . 'nth' ); ?>"><?php esc_html_e( 'Another position', 'waitcast' ); ?></label>
					<input id="<?php echo esc_attr( $waitcast_fields . 'nth' ); ?>" class="small-text" type="number" name="<?php echo esc_attr( $waitcast_base ); ?>[nth]" required min="<?php echo esc_attr( (string) CallOrder::NTH_MIN ); ?>" max="<?php echo esc_attr( (string) CallOrder::NTH_MAX ); ?>" value="<?php echo esc_attr( (string) ( $waitcast_block['nth'] ?? CallOrder::NTH_DEFAULT ) ); ?>">
					<p class="description"><?php esc_html_e( 'Used with Another position…: the place the ticket takes, from 2 to 30.', 'waitcast' ); ?></p>
				</div>
				<div class="wc-admin-field">
					<label for="<?php echo esc_attr( $waitcast_fields . 'max' ); ?>"><?php esc_html_e( 'May be returned up to (times)', 'waitcast' ); ?></label>
					<input id="<?php echo esc_attr( $waitcast_fields . 'max' ); ?>" class="small-text" type="number" name="<?php echo esc_attr( $waitcast_base ); ?>[max_returns]" required min="1" max="<?php echo esc_attr( (string) CallOrder::RETURNS_MAX ); ?>" value="<?php echo esc_attr( (string) ( $waitcast_block['max_returns'] ?? 1 ) ); ?>">
					<p class="description"><?php esc_html_e( 'Marked absent again, the ticket counts against them, and the last absence is final.', 'waitcast' ); ?></p>
				</div>
				<div class="wc-admin-field">
					<label for="<?php echo esc_attr( $waitcast_fields . 'window' ); ?>"><?php esc_html_e( 'Within (minutes)', 'waitcast' ); ?></label>
					<input id="<?php echo esc_attr( $waitcast_fields . 'window' ); ?>" class="small-text" type="number" name="<?php echo esc_attr( $waitcast_base ); ?>[window]" required min="0" max="<?php echo esc_attr( (string) CallOrder::WINDOW_MAX ); ?>" value="<?php echo esc_attr( (string) ( $waitcast_block['window'] ?? 0 ) ); ?>">
					<p class="description"><?php esc_html_e( 'Minutes after the absence during which the ticket may return; 0 is until the end of the day.', 'waitcast' ); ?></p>
				</div>
				<fieldset class="wc-admin-field">
					<legend><?php esc_html_e( 'Who calls', 'waitcast' ); ?></legend>
					<div class="wc-segmented">
						<?php foreach ( $waitcast_callers as $waitcast_choice => $waitcast_choice_label ) : ?>
							<label class="wc-segmented-option">
								<input type="radio" name="<?php echo esc_attr( $waitcast_base ); ?>[caller]" value="<?php echo esc_attr( $waitcast_choice ); ?>" <?php checked( $waitcast_block['caller'] ?? '', $waitcast_choice ); ?>>
								<span class="wc-segmented-label"><?php echo esc_html( $waitcast_choice_label ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
					<p class="description"><?php esc_html_e( 'With only the desk that marked it absent, any desk may call it once that desk is not open.', 'waitcast' ); ?></p>
				</fieldset>
			</details>
		<?php elseif ( $waitcast_normal ) : ?>
			<details class="wc-call-settings">
				<summary><?php esc_html_e( 'Settings', 'waitcast' ); ?></summary>
				<fieldset class="wc-admin-field">
					<legend><?php esc_html_e( 'Tickets left at the end of the day', 'waitcast' ); ?></legend>
					<div class="wc-segmented">
						<?php foreach ( $waitcast_leftovers as $waitcast_choice => $waitcast_choice_label ) : ?>
							<label class="wc-segmented-option">
								<input type="radio" name="<?php echo esc_attr( $waitcast_base ); ?>[leftover]" value="<?php echo esc_attr( $waitcast_choice ); ?>" <?php checked( $waitcast_block['leftover'] ?? '', $waitcast_choice ); ?>>
								<span class="wc-segmented-label"><?php echo esc_html( $waitcast_choice_label ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
					<p class="description"><?php esc_html_e( 'What closing the day preselects, and what the daily job does with the tickets of a day nobody closed.', 'waitcast' ); ?></p>
				</fieldset>
			</details>
		<?php endif; ?>
	</section>
<?php endforeach; ?>

<section class="wc-admin-card" aria-labelledby="waitcast-call-available">
	<h2 id="waitcast-call-available">
		<?php echo $waitcast_icon( 'stack-plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Available blocks', 'waitcast' ); ?></span>
	</h2>
	<?php if ( array() === $waitcast_available ) : ?>
		<p class="wc-admin-note"><?php esc_html_e( 'Every block is in the order.', 'waitcast' ); ?></p>
	<?php else : ?>
		<p class="description"><?php esc_html_e( 'A removed block keeps its settings; Add to order puts it back before Normal queue with them.', 'waitcast' ); ?></p>
		<ul class="wc-call-available">
			<?php foreach ( $waitcast_available as $waitcast_block ) : ?>
				<li>
					<?php echo $waitcast_icon( $waitcast_icons[ $waitcast_block['id'] ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span class="wc-call-available-text">
						<strong><?php echo esc_html( $waitcast_labels[ $waitcast_block['id'] ] ); ?></strong>
						<span class="description"><?php echo esc_html( $waitcast_descriptions[ $waitcast_block['id'] ] ); ?></span>
					</span>
					<button type="submit" class="wc-btn wc-btn-create" name="op" value="<?php echo esc_attr( 'add:' . $waitcast_block['id'] ); ?>">
						<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Add to order', 'waitcast' ); ?></span>
					</button>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</section>
