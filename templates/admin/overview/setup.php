<?php
/**
 * WaitCast → Overview → the Getting started card (#288).
 *
 * Printed by Admin\OverviewPage::setupHtml(), when the screen opens and on
 * each refresh, with the `$steps` of Admin\Documentation::steps() and how
 * many are `$left`. It prints nothing once every step is done, so the card
 * leaves the Overview on its own.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array<string, array{title: string, help: string, done: bool, screen: string}> $steps
 * @var int $left
 */
if ( 0 === $left ) {
	return;
}
?>
<section class="wc-admin-card" aria-labelledby="waitcast-setup-title">
	<h2 id="waitcast-setup-title">
		<?php echo Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Getting started', 'waitcast' ); ?></span>
	</h2>
	<p class="wc-admin-note">
		<?php
		/* translators: %d: how many setup steps are still to do. */
		echo esc_html( sprintf( _n( '%d step to go. Each is read from the site as it is now, and this card leaves once every step is done.', '%d steps to go. Each is read from the site as it is now, and this card leaves once every step is done.', $left, 'waitcast' ), $left ) );
		?>
	</p>
	<?php require dirname( __DIR__ ) . '/partials/steps.php'; ?>
</section>
