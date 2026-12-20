<?php
/**
 * The tabs of a section that has them (#562): Devices, Panel defaults,
 * Device rules and Sync groups. A tab the user may not open is not listed,
 * and nothing prints when only one is left.
 *
 * Required by a section's template, which hands it `$waitcast_tab_of` (the
 * open section).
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
 * @var string $waitcast_tab_of
 */
$waitcast_section_tabs = Menu::tabs( $waitcast_tab_of );
if ( array() === $waitcast_section_tabs ) {
	return;
}
?>
<nav class="wc-admin-subtabs" aria-label="<?php echo esc_attr( Menu::sections()[ Menu::lit( $waitcast_tab_of ) ]['label'] ); ?>">
	<?php foreach ( $waitcast_section_tabs as $waitcast_key => $waitcast_entry ) : ?>
		<a href="<?php echo esc_url( Menu::url( $waitcast_key ) ); ?>" class="<?php echo $waitcast_tab_of === $waitcast_key ? 'is-current' : ''; ?>" <?php echo $waitcast_tab_of === $waitcast_key ? 'aria-current="page"' : ''; ?>>
			<?php echo Icons::svg( $waitcast_entry['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php echo esc_html( $waitcast_entry['label'] ); ?></span>
		</a>
	<?php endforeach; ?>
</nav>
