<?php
/**
 * The WaitCast page: its menu, then the open section (#125).
 *
 * Printed by Admin\Menu::render(), which hands it `$section` (the open
 * section), `$page` (the class that prints it) and `$groups` (the sections
 * the user may open, by group, in menu order).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\Menu;
use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var string $section
 * @var class-string $page
 * @var array<string, array<string, array{group: string, label: string, icon: string, cap: string, page: class-string}>> $groups
 */
$waitcast_titles = Menu::groups();
?>
<div class="wrap waitcast-admin wc-admin-page">
	<h1 class="wc-admin-title">
		<?php echo Icons::svg( 'ticket' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'WaitCast', 'waitcast' ); ?></span>
	</h1>
	<hr class="wp-header-end">

	<div class="wc-admin-frame">
		<nav class="wc-admin-card wc-admin-menu" aria-label="<?php esc_attr_e( 'WaitCast sections', 'waitcast' ); ?>">
			<?php foreach ( $waitcast_titles as $waitcast_group => $waitcast_title ) : ?>
				<?php if ( empty( $groups[ $waitcast_group ] ) ) : ?>
					<?php continue; ?>
				<?php endif; ?>
				<p class="wc-admin-menu-group"><?php echo esc_html( $waitcast_title ); ?></p>
				<?php foreach ( $groups[ $waitcast_group ] as $waitcast_key => $waitcast_entry ) : ?>
					<a href="<?php echo esc_url( Menu::url( $waitcast_key ) ); ?>" class="<?php echo $section === $waitcast_key ? 'is-current' : ''; ?>" <?php echo $section === $waitcast_key ? 'aria-current="page"' : ''; ?>>
						<?php echo Icons::svg( $waitcast_entry['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php echo esc_html( $waitcast_entry['label'] ); ?></span>
					</a>
				<?php endforeach; ?>
			<?php endforeach; ?>
		</nav>

		<div class="wc-admin-section">
			<?php $page::render(); ?>
		</div>
	</div>
</div>
