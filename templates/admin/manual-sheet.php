<?php
/**
 * The sheet of blank tickets (#498): one A4 page, each ticket a Sector and
 * a Where it is line, a Ticket box and a Name line to fill in by hand
 * (#591), with cut lines.
 *
 * Printed by Admin\ManualSheet::document(), which defines `$name` (the
 * location's name, in the title only, so a saved PDF is named after it)
 * and `$count`.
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
 * @var string $name
 * @var int    $count
 */

?><!doctype html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex, nofollow">
<title>
<?php
/* translators: %s: the location's name. */
echo esc_html( sprintf( __( 'Manual tickets - %s', 'waitcast' ), $name ) );
?>
</title>
<?php
// This page's sheet and script alone: admin-post.php runs no enqueue hook,
// and nothing else belongs on a page that is printed.
wp_styles()->do_items( array( 'waitcast-manual-sheet' ) );
?>
</head>
<body class="waitcast-sheet">
<main class="wc-sheet">
	<?php for ( $waitcast_ticket = 0; $waitcast_ticket < $count; $waitcast_ticket++ ) : ?>
		<div class="wc-sheet-ticket">
			<div class="wc-sheet-line"><?php esc_html_e( 'Sector', 'waitcast' ); ?></div>
			<div class="wc-sheet-line"><?php echo Icons::svg( 'map-pin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?><?php esc_html_e( 'Where it is', 'waitcast' ); ?></div>
			<div class="wc-sheet-code"><?php esc_html_e( 'Ticket', 'waitcast' ); ?></div>
			<div class="wc-sheet-name"><?php esc_html_e( 'Name', 'waitcast' ); ?></div>
		</div>
	<?php endfor; ?>
</main>
<?php wp_scripts()->do_items( array( 'waitcast-manual-sheet' ) ); ?>
</body>
</html>
