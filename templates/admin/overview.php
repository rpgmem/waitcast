<?php
/**
 * WaitCast → Overview (#84).
 *
 * Printed by Admin\OverviewPage::render(), which hands it the `$partials`
 * of the live cards (OverviewPage::partials(): Getting started, #288, while a
 * step is left, Today and Needs a look), the `$links` to the
 * other screens and the `$live` refresh: the REST address, its nonce and the
 * interval (#213).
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
 * @var array{setup: string, today: string, attention: string} $partials
 * @var array{url: string, nonce: string, seconds: int} $live
 * @var list<array{title: string, icon: string, url: string}> $links
 */
$waitcast_icon = static fn( string $name ): string => Icons::svg( $name );
?>
<div class="wc-section wc-overview" data-waitcast-live-url="<?php echo esc_url( $live['url'] ); ?>" data-waitcast-live-nonce="<?php echo esc_attr( $live['nonce'] ); ?>" data-waitcast-live-seconds="<?php echo esc_attr( (string) $live['seconds'] ); ?>">
	<h2 class="wc-admin-title wc-section-title">
		<?php echo $waitcast_icon( 'home' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Overview', 'waitcast' ); ?></span>
	</h2>

	<?php require __DIR__ . '/partials/insecure.php'; ?>

	<div class="wc-admin-layout">
		<div class="wc-admin-main">
			<div data-waitcast-live="setup">
				<?php echo $partials['setup']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- printed by the setup partial, which escapes every value. ?>
			</div>
			<section class="wc-admin-card" aria-labelledby="waitcast-today-title">
				<h2 id="waitcast-today-title">
					<?php echo $waitcast_icon( 'clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Today', 'waitcast' ); ?></span>
				</h2>
				<div data-waitcast-live="today">
					<?php echo $partials['today']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- printed by the today partial, which escapes every value. ?>
				</div>
			</section>
		</div>

		<aside class="wc-admin-side">
			<section class="wc-admin-card" aria-labelledby="waitcast-attention-title">
				<h2 id="waitcast-attention-title">
					<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Needs a look', 'waitcast' ); ?></span>
				</h2>
				<div data-waitcast-live="attention">
					<?php echo $partials['attention']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- printed by the attention partial, which escapes every value. ?>
				</div>
			</section>

			<?php if ( array() !== $links ) : ?>
				<nav class="wc-admin-card" aria-labelledby="waitcast-links-title">
					<h2 id="waitcast-links-title">
						<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Go to', 'waitcast' ); ?></span>
					</h2>
					<ul class="wc-overview-links">
						<?php foreach ( $links as $waitcast_link ) : ?>
							<li>
								<a class="wc-btn wc-btn-neutral" href="<?php echo esc_url( $waitcast_link['url'] ); ?>">
									<?php echo $waitcast_icon( $waitcast_link['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
									<span><?php echo esc_html( $waitcast_link['title'] ); ?></span>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				</nav>
			<?php endif; ?>
		</aside>
	</div>
</div>
