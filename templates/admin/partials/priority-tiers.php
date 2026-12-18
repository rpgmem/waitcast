<?php
/**
 * The priority levels (#502), inside the Priority tickets card of the call
 * order. On the general order they are edited, each ↑ / ↓, Remove and Add
 * a submit button of the enclosing form naming its operation in `op`; on a
 * location's own order they are listed only, because the levels are global.
 *
 * Included with `$waitcast_tiers` (the levels in order, or null outside the
 * general order), `$waitcast_tier_lock` (from `PriorityTiers::lock()`),
 * `$waitcast_tier_refused` (why an edit kept its saved setting, or empty)
 * and `$waitcast_icon`.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Queue\PriorityTiers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var list<array{id: string, name: string, letter: string, color: string, groups: list<string>, text: string}>|null $waitcast_tiers
 * @var array{desks: int, tickets: int} $waitcast_tier_lock
 * @var string $waitcast_tier_refused
 * @var Closure(string): string $waitcast_icon
 */
$waitcast_editing    = null !== $waitcast_tiers;
$waitcast_levels     = $waitcast_tiers ?? PriorityTiers::all();
$waitcast_tier_shut  = PriorityTiers::locked( $waitcast_tier_lock );
$waitcast_group_list = PriorityTiers::groups();
$waitcast_color_list = PriorityTiers::colorNames();
$waitcast_last_tier  = count( $waitcast_levels ) - 1;
?>
<div class="wc-tiers" data-wc-tiers>
	<h3><?php esc_html_e( 'Priority levels', 'waitcast' ); ?></h3>
	<p class="description"><?php esc_html_e( 'The highest level waiting is always called first; the rule above only decides between priority and general. A level\'s letter comes before the service\'s on its tickets (SA001).', 'waitcast' ); ?></p>
	<?php if ( '' !== $waitcast_tier_refused ) : ?>
		<div class="wc-admin-state is-warning" role="alert">
			<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<p><?php echo esc_html( $waitcast_tier_refused ); ?></p>
		</div>
	<?php endif; ?>
	<?php if ( $waitcast_editing && $waitcast_tier_shut ) : ?>
		<div class="wc-admin-state is-warning" data-wc-tiers-lock>
			<?php echo $waitcast_icon( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<p><?php echo esc_html( PriorityTiers::lockReason( $waitcast_tier_lock ) . ' ' . __( 'Names, colours, groups and texts can still change.', 'waitcast' ) ); ?></p>
		</div>
	<?php endif; ?>

	<?php if ( ! $waitcast_editing ) : ?>
		<ol class="wc-tiers-summary">
			<?php foreach ( $waitcast_levels as $waitcast_tier ) : ?>
				<li><span class="wc-tier-letter"><?php echo esc_html( $waitcast_tier['letter'] ); ?></span> <?php echo esc_html( $waitcast_tier['name'] ); ?></li>
			<?php endforeach; ?>
		</ol>
		<p class="description"><?php esc_html_e( 'The levels are the same in every location: change them in the general order.', 'waitcast' ); ?></p>
	<?php else : ?>
		<?php foreach ( $waitcast_levels as $waitcast_place => $waitcast_tier ) : ?>
			<?php
			$waitcast_tier_base = 'tiers[' . $waitcast_tier['id'] . ']';
			$waitcast_tier_id   = 'waitcast-tier-' . $waitcast_tier['id'];
			?>
			<fieldset id="<?php echo esc_attr( $waitcast_tier_id ); ?>" class="wc-tier">
				<legend>
					<span class="wc-call-step"><?php echo esc_html( (string) ( $waitcast_place + 1 ) ); ?></span>
					<span><?php echo esc_html( $waitcast_tier['name'] ); ?></span>
				</legend>
				<input type="hidden" name="tier_order[]" value="<?php echo esc_attr( $waitcast_tier['id'] ); ?>">
				<div class="wc-tier-row">
					<div class="wc-admin-field">
						<label for="<?php echo esc_attr( $waitcast_tier_id . '-name' ); ?>"><?php esc_html_e( 'Name', 'waitcast' ); ?></label>
						<input id="<?php echo esc_attr( $waitcast_tier_id . '-name' ); ?>" type="text" name="<?php echo esc_attr( $waitcast_tier_base ); ?>[name]" required maxlength="<?php echo esc_attr( (string) PriorityTiers::NAME_MAX ); ?>" value="<?php echo esc_attr( $waitcast_tier['name'] ); ?>">
					</div>
					<div class="wc-admin-field">
						<label for="<?php echo esc_attr( $waitcast_tier_id . '-letter' ); ?>"><?php esc_html_e( 'Letter', 'waitcast' ); ?></label>
						<input id="<?php echo esc_attr( $waitcast_tier_id . '-letter' ); ?>" class="wc-prefix" type="text" name="<?php echo esc_attr( $waitcast_tier_base ); ?>[letter]" required maxlength="1" pattern="[A-Za-z]" value="<?php echo esc_attr( $waitcast_tier['letter'] ); ?>" <?php disabled( $waitcast_tier_shut ); ?>>
					</div>
					<fieldset class="wc-admin-field">
						<legend><?php esc_html_e( 'Colour on the issuer', 'waitcast' ); ?></legend>
						<div class="wc-card-color">
							<?php foreach ( $waitcast_color_list as $waitcast_color => $waitcast_color_label ) : ?>
								<label class="wc-card-swatch is-tier-<?php echo esc_attr( $waitcast_color ); ?>" title="<?php echo esc_attr( $waitcast_color_label ); ?>">
									<input type="radio" name="<?php echo esc_attr( $waitcast_tier_base ); ?>[color]" value="<?php echo esc_attr( $waitcast_color ); ?>" <?php checked( $waitcast_tier['color'], $waitcast_color ); ?>>
									<span class="wc-card-dot" aria-hidden="true"></span>
									<span class="screen-reader-text"><?php echo esc_html( $waitcast_color_label ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
					</fieldset>
				</div>
				<fieldset class="wc-admin-field wc-tier-groups">
					<legend><?php esc_html_e( 'Groups', 'waitcast' ); ?></legend>
					<?php foreach ( $waitcast_group_list as $waitcast_group => $waitcast_group_label ) : ?>
						<label class="wc-tier-group">
							<input type="checkbox" name="<?php echo esc_attr( $waitcast_tier_base ); ?>[groups][]" value="<?php echo esc_attr( $waitcast_group ); ?>" <?php checked( in_array( $waitcast_group, $waitcast_tier['groups'], true ) ); ?>>
							<?php echo $waitcast_icon( PriorityTiers::GROUPS[ $waitcast_group ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php echo esc_html( $waitcast_group_label ); ?></span>
						</label>
					<?php endforeach; ?>
					<p class="description"><?php esc_html_e( 'A group belongs to one level: ticking it here takes it from the level that had it.', 'waitcast' ); ?></p>
				</fieldset>
				<div class="wc-admin-field">
					<label for="<?php echo esc_attr( $waitcast_tier_id . '-text' ); ?>"><?php esc_html_e( 'Explanation on the issuer', 'waitcast' ); ?></label>
					<textarea id="<?php echo esc_attr( $waitcast_tier_id . '-text' ); ?>" name="<?php echo esc_attr( $waitcast_tier_base ); ?>[text]" rows="2" maxlength="<?php echo esc_attr( (string) PriorityTiers::TEXT_MAX ); ?>"><?php echo esc_textarea( $waitcast_tier['text'] ); ?></textarea>
				</div>
				<div class="wc-admin-actions wc-call-actions">
					<button type="submit" class="wc-btn wc-btn-neutral wc-btn-icon" name="op" value="<?php echo esc_attr( 'tier-up:' . $waitcast_tier['id'] ); ?>" <?php disabled( $waitcast_tier_shut || 0 === $waitcast_place ); ?>>
						<?php echo $waitcast_icon( 'chevron-up' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span class="screen-reader-text"><?php esc_html_e( 'Move up', 'waitcast' ); ?></span>
					</button>
					<button type="submit" class="wc-btn wc-btn-neutral wc-btn-icon" name="op" value="<?php echo esc_attr( 'tier-down:' . $waitcast_tier['id'] ); ?>" <?php disabled( $waitcast_tier_shut || $waitcast_place >= $waitcast_last_tier ); ?>>
						<?php echo $waitcast_icon( 'chevron-down' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span class="screen-reader-text"><?php esc_html_e( 'Move down', 'waitcast' ); ?></span>
					</button>
					<button type="submit" class="wc-btn wc-btn-danger" name="op" value="<?php echo esc_attr( 'tier-remove:' . $waitcast_tier['id'] ); ?>" <?php disabled( $waitcast_tier_shut || 0 === $waitcast_last_tier ); ?>>
						<?php echo $waitcast_icon( 'minus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Remove level', 'waitcast' ); ?></span>
					</button>
				</div>
			</fieldset>
		<?php endforeach; ?>
		<?php if ( count( $waitcast_levels ) < PriorityTiers::MAX ) : ?>
			<div class="wc-admin-actions">
				<button type="submit" class="wc-btn wc-btn-create" name="op" value="tier-add">
					<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Add level', 'waitcast' ); ?></span>
				</button>
			</div>
		<?php endif; ?>
	<?php endif; ?>
</div>
